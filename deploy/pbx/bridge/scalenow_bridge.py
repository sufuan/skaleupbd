#!/usr/bin/env python3
"""
Scalenow Bd call bridge: the small service that lives on the PBX VPS and
joins the Laravel app to Asterisk.

Two faces:
  * an HTTPS API the app calls (BridgeClient): auto-call origination,
    hangup, seat endpoint management, announcement upload, health,
    recording download, the event outbox pull and the incoming-call
    directory sync;
  * an ARI (Asterisk) client that runs the actual calls.

Resilience model (2026-12-02): the shared host's firewall
intermittently cuts HTTPS connections FROM this VPS to the app, so
nothing a live call needs may depend on asking the app mid-call.
Seat calls carry a signed authorisation token the bridge verifies
itself; auto calls carry their key actions with them; incoming
calls are matched against a directory the app keeps synced here.
Every event is written to a durable outbox FIRST and also pushed
live; the app pulls whatever the push could not deliver.

Every money fact stays in the app. This service only moves audio and
reports what happened on the line, exactly once per event (the app
claims events by asterisk id + type).

Config: /etc/scalenow-bridge/config.json (see config.example.json).
Logs: stdout (journald under systemd) - verbose on purpose.
"""

import base64
import hashlib
import hmac
import json
import os
try:
    import pwd
except ImportError:  # Windows local test runner; Linux VPS always has pwd
    pwd = None
import re
import select
import shutil
import socket
import ssl
import subprocess
import sys
import threading
import time
from datetime import date
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from urllib.parse import parse_qs, urlparse

import requests
import websocket

CFG_PATH = os.environ.get("SCALENOW_BRIDGE_CONFIG", "/etc/scalenow-bridge/config.json")
with open(CFG_PATH) as f:
    CFG = json.load(f)

APP_URL = CFG["app_url"].rstrip("/")
SECRET = CFG["secret"]
ARI = CFG.get("ari_url", "http://127.0.0.1:8088")
ARI_USER = CFG["ari_user"]
ARI_PASS = CFG["ari_password"]
TRUNK = CFG.get("trunk_endpoint", "hostserverbd")
SOUNDS_DIR = CFG.get("sounds_dir", "/usr/share/asterisk/sounds")
REC_DIR = CFG.get("recordings_dir", "/var/lib/asterisk/recordings")
SPOOL_REC = CFG.get("spool_recordings", "/var/spool/asterisk/recording")
SEATS_FILE = CFG.get("seats_file", "/etc/asterisk/pjsip_seats.conf")
SEATS_STATE = CFG.get("seats_state", "/var/lib/scalenow-bridge/seats.json")
OUTBOX_FILE = CFG.get("outbox_file", "/var/lib/scalenow-bridge/events.jsonl")
TOKENS_FILE = CFG.get("tokens_file", "/var/lib/scalenow-bridge/tokens.json")
DIRECTORY_FILE = CFG.get("directory_file", "/var/lib/scalenow-bridge/directory.json")
ANN_DIR = os.path.join(SOUNDS_DIR)
TTS_DIR = os.path.join(SOUNDS_DIR, "tts")
DISK_WARN_PCT = int(CFG.get("disk_warn_pct", 70))

ARI_AUTH = (ARI_USER, ARI_PASS)
ARI_WS = ARI.replace("http://", "ws://").replace("https://", "wss://") + \
    f"/ari/events?api_key={ARI_USER}:{ARI_PASS}&app=scalenow"

log_lock = threading.Lock()


def log(*parts):
    with log_lock:
        print(time.strftime("%Y-%m-%d %H:%M:%S"), *parts, flush=True)


# ------------------------------------------------- resilience pieces
# The classes in this block (Outbox, verify_seat_token, TokenLedger,
# normalize_bd, Directory) were delivered as paste-in sections and are
# covered by their own self-test; the wiring around them is ours.
# Standard library only.

class Outbox:
    """Append-only JSONL outbox. Every event gets a monotonic integer id that survives restarts."""

    def __init__(self, path, keep=20000):
        self.path = path
        self.meta = path + ".meta"
        self.keep = keep
        self.lock = threading.Lock()
        self.last_id = self._recover()

    def _recover(self):
        last = 0
        try:
            with open(self.meta, "r", encoding="utf-8") as f:
                last = int((f.read() or "0").strip() or 0)
        except (FileNotFoundError, ValueError):
            pass
        try:
            with open(self.path, "rb") as f:
                data = f.read()
            for line in reversed(data.splitlines()):
                try:
                    last = max(last, int(json.loads(line)["id"]))
                    break
                except (ValueError, KeyError, TypeError):
                    continue
            if data and not data.endswith(b"\n"):
                # A crash left a torn last line: close it so the next record starts clean.
                with open(self.path, "ab") as f:
                    f.write(b"\n")
        except FileNotFoundError:
            pass
        return last

    def append(self, payload):
        """Durably record the event FIRST. Returns its id."""
        with self.lock:
            self.last_id += 1
            rec = {"id": self.last_id, "payload": payload}
            line = json.dumps(rec, separators=(",", ":"), ensure_ascii=False) + "\n"
            with open(self.path, "a", encoding="utf-8") as f:
                f.write(line)
                f.flush()
                os.fsync(f.fileno())
            return rec["id"]

    def read_since(self, since, limit=500):
        """Body of GET /v1/events. 'last_id' is the id of the last event returned (or `since` when none)."""
        since = max(0, int(since))
        events, more = [], False
        with self.lock:
            try:
                with open(self.path, "r", encoding="utf-8") as f:
                    for line in f:
                        try:
                            rec = json.loads(line)
                            rid = int(rec["id"])
                        except (ValueError, KeyError, TypeError):
                            continue  # torn or damaged line
                        if rid <= since:
                            continue
                        if len(events) >= limit:
                            more = True
                            break
                        events.append({"id": rid, "payload": rec["payload"]})
            except FileNotFoundError:
                pass
        return {"events": events, "last_id": events[-1]["id"] if events else since, "more": more}

    def compact(self):
        """Keep the newest `keep` events (call from the watchdog about once an hour)."""
        with self.lock:
            try:
                with open(self.path, "r", encoding="utf-8") as f:
                    lines = f.readlines()
            except FileNotFoundError:
                return 0
            if len(lines) <= self.keep:
                return 0
            tail = lines[-self.keep:]
            tmp = self.path + ".tmp"
            with open(tmp, "w", encoding="utf-8") as f:
                f.writelines(tail)
                f.flush()
                os.fsync(f.fileno())
            with open(self.meta, "w", encoding="utf-8") as f:
                f.write(str(self.last_id))
            os.replace(tmp, self.path)
            return len(lines) - len(tail)


def _b64u_decode(s):
    return base64.urlsafe_b64decode(s + "=" * (-len(s) % 4))


def normalize_bd(raw):
    """01XXXXXXXXX, +8801XXXXXXXXX and 8801XXXXXXXXX all become 01XXXXXXXXX. None if not a BD mobile."""
    d = re.sub(r"\D", "", str(raw or ""))
    if d.startswith("880"):
        d = "0" + d[3:]
    return d if re.fullmatch(r"01\d{9}", d) else None


def normalize_did(raw):
    """096XXXXXXXX, +88096XXXXXXXX and 88096XXXXXXXX all become 096XXXXXXXX (else raw digits)."""
    d = re.sub(r"\D", "", str(raw or ""))
    if d.startswith("88096") and len(d) == 13:
        return "0" + d[3:]
    return d or None


def verify_seat_token(token, secret, *, call_log_id, endpoint, exten, now=None, skew=30):
    """
    Verify the app's signed token: base64url(claims_json) + "." + base64url(HMAC-SHA256(claims_json, secret)).
    The signature is checked over the EXACT bytes that were signed, never over a re-serialised copy.
    Returns (True, claims) or (False, reason).
    """
    now = time.time() if now is None else now
    try:
        if not token or not secret:
            return False, "missing"
        parts = str(token).split(".")
        if len(parts) != 2:
            return False, "malformed"
        claims_bytes, sig = _b64u_decode(parts[0]), _b64u_decode(parts[1])
        expected = hmac.new(secret.encode("utf-8"), claims_bytes, hashlib.sha256).digest()
        if not hmac.compare_digest(expected, sig):
            return False, "bad_signature"
        c = json.loads(claims_bytes.decode("utf-8"))
        if c.get("kind") != "seat":
            return False, "wrong_kind"
        if now > float(c.get("exp", 0)) + skew:
            return False, "expired"
        if int(c.get("call_log_id", -1)) != int(call_log_id):
            return False, "call_mismatch"
        if str(c.get("endpoint")) != str(endpoint):
            return False, "endpoint_mismatch"
        if normalize_bd(c.get("dest")) is None or normalize_bd(c.get("dest")) != normalize_bd(exten):
            return False, "dest_mismatch"
        return True, c
    except (ValueError, TypeError, UnicodeDecodeError):
        return False, "malformed"


class TokenLedger:
    """A verified token works once. The app cannot burn it any more, so the bridge does."""

    def __init__(self, path):
        self.path = path
        self.lock = threading.Lock()
        self.used = {}
        try:
            with open(path, "r", encoding="utf-8") as f:
                self.used = {str(k): float(v) for k, v in json.load(f).items()}
        except (FileNotFoundError, ValueError, TypeError):
            pass

    def consume(self, call_log_id, exp, now=None):
        """True the first time, False on a replay."""
        now = time.time() if now is None else now
        key = str(int(call_log_id))
        with self.lock:
            self.used = {k: v for k, v in self.used.items() if v > now}
            if key in self.used:
                return False
            self.used[key] = float(exp) + 60
            tmp = self.path + ".tmp"
            with open(tmp, "w", encoding="utf-8") as f:
                json.dump(self.used, f)
                f.flush()
                os.fsync(f.fileno())
            os.replace(tmp, self.path)
            return True


class Directory:
    """phone -> {"business_id", "seat_endpoint"} for incoming calls when the app is unreachable."""

    def __init__(self, path):
        self.path = path
        self.lock = threading.Lock()
        self.entries = {}
        try:
            with open(path, "r", encoding="utf-8") as f:
                self.entries = self._clean(json.load(f))
        except (FileNotFoundError, ValueError, TypeError):
            pass

    @staticmethod
    def _clean(entries):
        out = {}
        for phone, e in (entries or {}).items():
            # "*" = sole-seat-shop fallback for unknown callers; the
            # app only sends it while exactly one shop can ring.
            p = phone if phone == "*" or str(phone).startswith("did:") else normalize_bd(phone)
            if p and isinstance(e, dict) and e.get("seat_endpoint") and e.get("business_id") is not None:
                out[p] = {"business_id": int(e["business_id"]), "seat_endpoint": str(e["seat_endpoint"])}
        return out

    def replace(self, entries):
        clean = self._clean(entries)
        with self.lock:
            tmp = self.path + ".tmp"
            with open(tmp, "w", encoding="utf-8") as f:
                json.dump(clean, f)
                f.flush()
                os.fsync(f.fileno())
            os.replace(tmp, self.path)
            self.entries = clean
        return len(clean)

    def lookup(self, raw_phone, did=None, shared_did=None):
        p = normalize_bd(raw_phone)
        did_clean = normalize_did(did)
        shared_clean = normalize_did(shared_did)
        with self.lock:
            if did_clean:
                if ("did:" + did_clean) in self.entries:
                    return (p or str(raw_phone or ""), self.entries["did:" + did_clean])
                # Unknown non-shared DID must NEVER fall back to the live seller (*).
                if shared_clean and did_clean != shared_clean:
                    return (p, None)
            if not p:
                return (None, None)
            return (p, self.entries.get(p) or self.entries.get("*"))


outbox = Outbox(OUTBOX_FILE)
token_ledger = TokenLedger(TOKENS_FILE)
directory = Directory(DIRECTORY_FILE)


# ---------------------------------------------------------------- app side

# The app host's cPGuard blocks scripting User-Agents (python-requests),
# which silently killed /api/pbx/events pushes. Send browser-like headers
# on every app request; all app traffic goes through app_post below.
APP_HEADERS = {
    "User-Agent": ("Mozilla/5.0 (Windows NT 10.0; Win64; x64) "
                   "AppleWebKit/537.36 (KHTML, like Gecko) "
                   "Chrome/131.0.0.0 Safari/537.36"),
    "Accept": "application/json, text/plain, */*",
    "Accept-Language": "en-US,en;q=0.9",
}


def app_post(path, payload, timeout=20):
    # One retry: the app host's cPGuard intermittently resets this
    # server's POSTs (connection reset by peer), and a single reset
    # used to kill the incoming lookup outright. Every app endpoint
    # is safe to re-send: events are claim-first by (asterisk_id,
    # type), incoming is idempotent by asterisk_id, and authorize
    # re-checks the same seat token. Retry only transport failures
    # and firewall-ish HTTP answers, never a real app refusal.
    for attempt in (1, 2):
        try:
            r = requests.post(APP_URL + path, json=payload,
                              headers={**APP_HEADERS, "X-Pbx-Secret": SECRET},
                              timeout=timeout)
            try:
                body = r.json()
            except ValueError:
                body = {}
            if r.status_code >= 400:
                log("APP", path, "HTTP", r.status_code, str(body)[:200])
                if attempt == 1 and (r.status_code in (403, 429)
                                     or r.status_code >= 500):
                    time.sleep(0.5)
                    continue
            return r.status_code, body
        except requests.RequestException as e:
            log("APP", path, "UNREACHABLE", e,
                "(retrying once)" if attempt == 1 else "(giving up)")
            if attempt == 1:
                time.sleep(0.5)
                continue
            return 0, {}


def app_event(payload):
    """Record the event in the durable outbox FIRST, then push it live.

    The push is a fast path, never the only path: when the host
    firewall is cutting this server's calls to the app, the push
    fails, the event stays in the outbox, and the app's per-minute
    pull (GET /v1/events) delivers it instead. Callers that need the
    app's answer (DTMF) still get the push result exactly as before.
    """
    outbox.append(payload)
    return app_post("/api/pbx/events", payload)


# ---------------------------------------------------------------- ARI REST

def ari(method, path, **kw):
    r = requests.request(method, ARI + "/ari" + path, auth=ARI_AUTH, timeout=20, **kw)
    if r.status_code >= 400:
        raise RuntimeError(f"ARI {method} {path} -> {r.status_code}: {r.text[:200]}")
    return r.json() if r.text else {}


def ari_hangup(channel_id):
    try:
        ari("DELETE", f"/channels/{channel_id}")
    except Exception as e:
        log("hangup", channel_id, "failed:", e)


def ari_play(channel_id, media):
    return ari("POST", f"/channels/{channel_id}/playbacks", params={"media": media})


def ari_answer(channel_id):
    try:
        ari("POST", f"/channels/{channel_id}/answer")
    except Exception as e:
        log("answer", channel_id, "failed:", e)


def ari_ring(channel_id):
    # 180 Ringing to the browser seat WITHOUT answering it: answering
    # here made JsSIP fire 'confirmed' at dial time, so the call timer
    # counted while the customer phone was still ringing (owner,
    # 2026-12-13). The seat is answered in on_leg_up instead.
    try:
        ari("POST", f"/channels/{channel_id}/ring")
    except Exception as e:
        log("ring", channel_id, "failed:", e)


def ari_variable(channel_id, name):
    try:
        out = ari("GET", f"/channels/{channel_id}/variable", params={"variable": name})
        return out.get("value", "")
    except Exception:
        return ""


def ari_global_variable(name):
    try:
        out = ari("GET", "/asterisk/variable", params={"variable": name})
        return out.get("value", "")
    except Exception:
        return ""


def pjsip_seat_contacts(seat_endpoint):
    """Return every live registered contact dial-string on a seat's AOR.

    Unlike ARI endpoint.state (which lies 'offline' for WebRTC WSS seats),
    PJSIP_DIAL_CONTACTS reads Asterisk's live AOR contact container and
    returns '&'-joined dial strings such as:
      PJSIP/seat-4/sip:abc@127.0.0.1:51234;transport=ws
    Dialing each contact individually lets us fork across multiple open
    tabs AND immediately INVITE a newly registered contact when a push or
    poll wakes a sleeping tab while an older stale contact is still timing out.
    """
    raw = ari_global_variable(f"PJSIP_DIAL_CONTACTS({seat_endpoint})")
    if not raw:
        return []
    seen = []
    for part in str(raw).split("&"):
        t = part.strip()
        if t and t not in seen:
            seen.append(t)
    return seen


def pjsip_seat_codecs(seat_endpoint):
    """Read the real live 'allow' codecs for a seat endpoint from Asterisk (fallback: SEATS_FILE). Never hardcode."""
    try:
        res = subprocess.run(
            ["asterisk", "-rx", f"pjsip show endpoint {seat_endpoint}"],
            capture_output=True, text=True, timeout=5,
        )
        if res is not None and getattr(res, "returncode", 1) == 0 and getattr(res, "stdout", ""):
            for line in res.stdout.splitlines():
                m = re.match(r"^\s*allow\s*:\s*\(([^)]+)\)", line)
                if m:
                    return ",".join(c.strip() for c in m.group(1).split("|") if c.strip())
    except Exception:
        pass
    try:
        in_section = False
        with open(SEATS_FILE, "r", encoding="utf-8") as f:
            for line in f:
                s = line.strip()
                if s.startswith("[") and s.endswith("]"):
                    in_section = (s[1:-1] == seat_endpoint)
                elif in_section and s.startswith("allow="):
                    return s.split("=", 1)[1].strip()
    except Exception:
        pass
    return None


def ari_originate(endpoint, app_args, variables=None, caller_id=None, timeout=45):
    params = {"endpoint": endpoint, "app": "scalenow", "appArgs": app_args, "timeout": timeout}
    if caller_id:
        params["callerId"] = caller_id
    # ARI takes channel variables in the JSON body, not the query string.
    kw = {"json": {"variables": variables}} if variables else {}
    return ari("POST", "/channels", params=params, **kw)


def ari_bridge(channel_ids):
    b = ari("POST", "/bridges", params={"type": "mixing"})
    for cid in channel_ids:
        ari("POST", f"/bridges/{b['id']}/addChannel", params={"channel": cid})
    return b["id"]


def ari_record(channel_id, name):
    return ari("POST", f"/channels/{channel_id}/record",
               params={"name": name, "format": "wav", "beep": "false", "ifExists": "overwrite"})


# ---------------------------------------------------------------- call state

CAUSE_MAP = {16: "normal", 17: "busy", 19: "no_answer", 20: "no_answer",
             21: "rejected", 1: "cancelled", 102: "cancelled", 3: "no_answer",
             18: "no_answer", 27: "failed", 34: "failed", 38: "failed"}


class Call:
    """One app-visible call, however many Asterisk channels it spans."""

    def __init__(self, kind, main_id):
        self.kind = kind                # seat | incoming | auto
        self.main_id = main_id          # the asterisk_id the app knows
        self.biz = None
        self.leg_id = None              # the customer/trunk channel
        self.bridge_id = None
        self.answered = False
        self.started = time.time()
        self.answered_at = None
        self.max_sec = None
        self.deadline = None
        self.rec_name = None
        self.snoop_id = None
        self.reported_end = False
        self.dtmf_wait = False
        self.playback_action = None     # callable run when a playback finishes
        self.cause = "normal"
        self.call_log_id = None         # the app's row, when known
        self.key1_action = None         # auto calls: what key 1 means
        self.key2_action = None         # auto calls: what key 2 means
        # Incoming seat-leg retry (owner 2026-12-14: push arrived but
        # the browser never rang - the seat registration had dropped
        # while the tab was minimized, so the first INVITE went
        # nowhere and the caller was cut). While the caller is still
        # ringing we keep re-originating the seat leg for up to 25s:
        # the push wakes the tab, it re-registers, and a later retry
        # INVITE is the one that actually rings.
        self.seat_endpoint = None
        self.caller_number = ""
        self.did = ""
        self.is_probe = False
        self.ring_deadline = None       # caller ring budget end
        self.retry_deadline = None      # stop re-originating after this
        self.retry_active = False
        # Multi-contact + live-forking state:leg_channel_id -> target_dial_string
        self.seat_legs = {}
        self.dialled_targets = {}       # target_dial_string -> last attempt ts


calls = {}          # main_id -> Call
leg_owner = {}      # leg channel id -> main_id
playbacks = {}      # playback id -> Call
probe_results = {}  # probe asterisk_id -> diagnostic status dict (in-memory only, never written to app DB)
calls_lock = threading.Lock()
INCOMING_POLL_INTERVAL = 1.5
SHARED_DID = normalize_did(CFG.get("shared_did", "09639224864")) or "09639224864"


def register(call):
    with calls_lock:
        calls[call.main_id] = call
        if call.leg_id:
            leg_owner[call.leg_id] = call.main_id
        for lid in list(call.seat_legs.keys()):
            leg_owner[lid] = call.main_id


def find_call(channel_id):
    with calls_lock:
        if channel_id in calls:
            return calls[channel_id]
        main = leg_owner.get(channel_id)
        return calls.get(main) if main else None


def drop_call(call):
    with calls_lock:
        calls.pop(call.main_id, None)
        if call.leg_id:
            leg_owner.pop(call.leg_id, None)
        for lid in list(call.seat_legs.keys()):
            leg_owner.pop(lid, None)
        call.seat_legs.clear()


def pop_other_seat_legs(call, keep_leg_id=None):
    """Remove all tracked seat legs except keep_leg_id and return their channel IDs to hang up."""
    to_hangup = []
    with calls_lock:
        for lid in list(call.seat_legs.keys()):
            if lid == keep_leg_id:
                continue
            call.seat_legs.pop(lid, None)
            leg_owner.pop(lid, None)
            to_hangup.append(lid)
        if call.leg_id and call.leg_id != keep_leg_id:
            if call.leg_id not in to_hangup:
                to_hangup.append(call.leg_id)
            leg_owner.pop(call.leg_id, None)
            call.leg_id = keep_leg_id
    return to_hangup


def rec_name_for(biz, main_id):
    return f"{biz}/{date.today().isoformat()}/{main_id}"


def start_recording(call, channel_id):
    if not call.biz:
        return
    call.rec_name = rec_name_for(call.biz, call.main_id)
    try:
        # Asterisk will not create the biz/date folders inside its
        # recording spool: a name with slashes fails with HTTP 500
        # unless they already exist (found live 2026-12-02). And the
        # folders must belong to the asterisk user: this bridge runs
        # as root, so folders it creates would otherwise leave
        # Asterisk with "Permission denied" on the recording file.
        spool_dir = os.path.join(SPOOL_REC, os.path.dirname(call.rec_name))
        os.makedirs(spool_dir, exist_ok=True)
        try:
            if pwd is not None:
                pw = pwd.getpwnam("asterisk")
                os.chown(os.path.join(SPOOL_REC, call.rec_name.split("/")[0]), pw.pw_uid, pw.pw_gid)
                os.chown(spool_dir, pw.pw_uid, pw.pw_gid)
        except Exception:
            pass
        # Record a SNOOP channel on the leg, never the leg itself:
        # Asterisk refuses to record a channel that is in a bridge,
        # and refuses to bridge a channel that is recording (both
        # proven live 2026-12-02). A snoop follows its channel
        # anywhere and can always be recorded.
        snoop = ari("POST", f"/channels/{channel_id}/snoop",
                    params={"spy": "both", "app": "scalenow", "appArgs": "snoop"})
        call.snoop_id = snoop["id"]
        ari_record(call.snoop_id, call.rec_name)
        log("REC start", call.rec_name)
    except Exception as e:
        log("REC start failed", call.main_id, e)


def finish_recording(call):
    """Move the finished spool file into the recordings tree, then tell the app."""
    if not call.rec_name:
        return
    src = os.path.join(SPOOL_REC, call.rec_name + ".wav")
    dst = os.path.join(REC_DIR, call.rec_name + ".wav")
    for _ in range(10):
        if os.path.exists(src):
            break
        time.sleep(0.5)
    try:
        os.makedirs(os.path.dirname(dst), exist_ok=True)
        if os.path.exists(src):
            shutil.move(src, dst)
        if os.path.exists(dst):
            app_event({"type": "recording_ready", "asterisk_id": call.main_id, "path": dst})
            log("REC ready", dst)
    except Exception as e:
        log("REC finish failed", call.main_id, e)


def report_end(call, cause=None):
    if call.reported_end:
        return
    call.reported_end = True
    dur = 0
    if call.answered and call.answered_at:
        dur = max(0, int(time.time() - call.answered_at))
    cause_str = CAUSE_MAP.get(cause, call.cause if call.cause else "normal")
    if call.is_probe:
        # Probe calls stay strictly isolated on the VPS: never write CallLog,
        # CallEvidence, MissedCallback, outbox events, or recordings to the seller.
        with calls_lock:
            probe_results[call.main_id] = {
                **(probe_results.get(call.main_id) or {}),
                "asterisk_id": call.main_id,
                "state": "done",
                "answered": bool(call.answered),
                "duration_sec": dur,
                "cause": cause_str,
                "ended_at": int(time.time()),
            }
        log("PROBE ended", call.main_id, "answered", bool(call.answered), "dur", dur, "cause", cause_str)
        drop_call(call)
        return
    payload = {"type": "ended", "asterisk_id": call.main_id,
               "answered": bool(call.answered), "duration_sec": dur,
               "cause": cause_str}
    if call.call_log_id:
        # Lets the app bind the row even when no authorisation call
        # ever reached it (locally verified seat calls).
        payload["call_log_id"] = call.call_log_id
    log("EVENT ended", call.main_id, payload)
    app_event(payload)
    threading.Thread(target=finish_recording, args=(call,), daemon=True).start()
    drop_call(call)


# ---------------------------------------------------------------- seat calls

def on_seat_start(channel):
    cid = channel["id"]
    name = channel["name"]  # PJSIP/seat-1-0000000a
    endpoint = name.replace("PJSIP/", "").rsplit("-", 1)[0]
    dest = channel.get("dialplan", {}).get("exten", "")
    call_log_id = ari_variable(cid, "SC_CALL_ID")
    token = ari_variable(cid, "SC_TOKEN")
    log("SEAT start", cid, endpoint, "->", dest, "call_log", call_log_id)
    body = None
    if call_log_id.isdigit():
        # First try: the app's signed authorisation, verified here.
        # The app already held the funds and checked the seat before
        # issuing it, so a valid token IS the permission - no live
        # question to the app, and a firewall cut cannot kill the
        # call one second in (the 2026-12-02 failure).
        ok, claims = verify_seat_token(token, SECRET, call_log_id=int(call_log_id),
                                       endpoint=endpoint, exten=dest)
        if ok and token_ledger.consume(int(call_log_id), claims.get("exp", 0)):
            body = {"allow": True, "business_id": claims.get("business_id"),
                    "max_sec": claims.get("max_sec"), "caller_id": claims.get("caller_id")}
            log("SEAT authorised locally", cid, "call_log", call_log_id)
        elif ok:
            log("SEAT token replay refused locally", cid, "call_log", call_log_id)
    if body is None:
        # Fallback (older app versions, or a token this bridge could
        # not verify): ask the app, exactly as the first build did.
        status, body = app_post("/api/pbx/authorize", {
            "endpoint": endpoint, "asterisk_id": cid, "dest": dest,
            "token": token, "call_log_id": int(call_log_id) if call_log_id.isdigit() else None,
        })
    if not body.get("allow"):
        log("SEAT refused", cid, body.get("reason"))
        app_event({"type": "ended", "asterisk_id": cid, "answered": False,
                   "duration_sec": 0, "cause": "rejected",
                   "call_log_id": int(call_log_id) if call_log_id.isdigit() else None})
        ari_hangup(cid)
        return
    call = Call("seat", cid)
    call.biz = body.get("business_id")
    call.call_log_id = int(call_log_id) if call_log_id.isdigit() else None
    call.max_sec = int(body.get("max_sec") or 1800)
    register(call)
    ari_ring(cid)
    try:
        leg = ari_originate(f"PJSIP/{dest}@{TRUNK}", "leg",
                            caller_id=body.get("caller_id"))
    except Exception as e:
        log("SEAT leg originate failed", cid, e)
        report_end(call, 27)
        ari_hangup(cid)
        return
    call.leg_id = leg["id"]
    register(call)
    ev = {"type": "ringing", "asterisk_id": cid}
    if call.call_log_id:
        ev["call_log_id"] = call.call_log_id
    app_event(ev)


def on_leg_up(call, channel_id):
    """The customer side (outgoing) or winning seat contact (incoming) answered."""
    other_legs = []
    should_hangup = False
    with calls_lock:
        if call.reported_end:
            # Call already ended (e.g. seller hung up an outgoing call right as
            # the customer answered): always hang up the orphan leg for EVERY kind.
            should_hangup = True
            already = True
        elif call.answered:
            # Duplicate answer event on the winning leg is a no-op; any other
            # sibling leg that answered late must be hung up.
            should_hangup = (channel_id != call.leg_id)
            already = True
        else:
            already = False
            call.answered = True
            call.answered_at = time.time()
            if call.max_sec:
                call.deadline = call.answered_at + call.max_sec
            for lid in list(call.seat_legs.keys()):
                if lid != channel_id:
                    call.seat_legs.pop(lid, None)
                    leg_owner.pop(lid, None)
                    other_legs.append(lid)
            if call.kind == "incoming":
                call.seat_legs = {channel_id: call.seat_legs.get(channel_id, "")}
            call.leg_id = channel_id
            leg_owner[channel_id] = call.main_id
    if already:
        if should_hangup:
            ari_hangup(channel_id)
        return
    for lid in other_legs:
        ari_hangup(lid)
    # Answer the waiting side only now that the other side picked up,
    # so the browser timer and carrier billing start at answer, not at dial.
    if not call.is_probe:
        ari_answer(call.main_id)
    try:
        call.bridge_id = ari_bridge([call.main_id, channel_id])
    except Exception as e:
        log("bridge failed", call.main_id, e)
        report_end(call, 27)
        ari_hangup(call.main_id)
        ari_hangup(channel_id)
        return
    if call.is_probe:
        if call.bridge_id:
            try:
                ari("POST", f"/bridges/{call.bridge_id}/play", params={"media": "sound:hello-world"})
            except Exception as e:
                log("PROBE bridge playback failed", call.main_id, e)
        leg_read = ari_variable(channel_id, "CHANNEL(audioreadformat)")
        leg_write = ari_variable(channel_id, "CHANNEL(audiowriteformat)")
        with calls_lock:
            probe_results[call.main_id] = {
                **(probe_results.get(call.main_id) or {}),
                "asterisk_id": call.main_id,
                "state": "in_call",
                "answered": True,
                "answered_at": int(call.answered_at),
                "winning_leg": channel_id,
                "leg_read_fmt": leg_read,
                "leg_write_fmt": leg_write,
            }
        log("PROBE ANSWERED", call.main_id, "leg", channel_id, "leg_read", leg_read, "leg_write", leg_write)
        return
    start_recording(call, channel_id)
    ev = {"type": "answered", "asterisk_id": call.main_id}
    if call.call_log_id:
        ev["call_log_id"] = call.call_log_id
    app_event(ev)
    log("ANSWERED", call.main_id, "kind", call.kind, "leg", channel_id,
        "main_read", ari_variable(call.main_id, "CHANNEL(audioreadformat)"),
        "main_write", ari_variable(call.main_id, "CHANNEL(audiowriteformat)"),
        "leg_read", ari_variable(channel_id, "CHANNEL(audioreadformat)"),
        "leg_write", ari_variable(channel_id, "CHANNEL(audiowriteformat)"))


# ---------------------------------------------------------------- incoming

def local_incoming(cid, caller, did=None):
    """The app could not be asked: answer from the synced directory.

    The "incoming" event is recorded first, so the app creates the
    call's row when it next pulls (or when the push inside app_event
    lands), and the caller's shop is rung from the directory entry
    the app keeps fresh on this server. The returned dict has the
    same shape as the app's own answer.
    """
    did_clean = normalize_did(did)
    phone, entry = directory.lookup(caller, did=did_clean, shared_did=SHARED_DID)
    app_event({"type": "incoming", "asterisk_id": cid, "phone": phone or caller, "did": did_clean or did})
    if entry:
        log("INCOMING matched locally", cid, phone or caller, "did", did_clean, "->", entry["seat_endpoint"])
        return {
            "ring": True,
            "business_id": entry.get("business_id"),
            "seat_endpoint": entry["seat_endpoint"],
            "ring_sec": 30,
        }
    log("INCOMING unmatched locally", cid, caller, "did", did_clean)
    # Never answer to play an announcement: answering charges the
    # caller (owner, 2026-12-14, charged 10s for an unmatched call).
    # Ring briefly, then hang up unanswered.
    return {"ring_then_hangup": True}


# Causes where re-ringing the seat is pointless: the seat holder
# actively declined (21) or is busy (17). Everything else - absent
# subscriber (20), no route (3), no answer (19), network failure -
# can mean the browser was unregistered at that instant and may be
# back a few seconds later once the push wakes the tab.
SEAT_RETRY_STOP_CAUSES = {17, 21}


def ring_seat_contacts(call):
    """Ensure every currently registered contact on the seat's AOR has a live ringing leg.

    Fixes the 2026-12-16 'Connecting... no timer, no audio' defect:
      1. A stale WSS contact (from an idle/minimized tab) used to hold a single
         PJSIP/seat-X originate open for 30s, preventing retries from ever
         firing while a fresh browser registration sat idle in the AOR.
      2. Here we query PJSIP_DIAL_CONTACTS(seat_endpoint) and originate an
         independent 'inleg' to every contact URI not yet ringing — including
         new contacts that register 1-15s AFTER the incoming call arrived.
    Returns total number of currently tracked ringing seat legs.
    """
    if call.answered or call.reported_end or not call.seat_endpoint:
        return 0
    now = time.time()
    remaining = int((call.ring_deadline or (now + 30)) - now)
    if remaining <= 1:
        return 0

    contacts = pjsip_seat_contacts(call.seat_endpoint)
    with calls_lock:
        active_targets = set(call.seat_legs.values())
        active_count = len(call.seat_legs)

    targets_to_dial = []
    if contacts:
        for target in contacts:
            if target not in active_targets:
                # Throttle re-dialing the exact same dead contact URI every 1.5s
                if now - call.dialled_targets.get(target, 0) >= 2.5:
                    targets_to_dial.append(target)
    elif active_count == 0:
        # No contact URIs returned by PJSIP_DIAL_CONTACTS (seat offline or
        # re-registering right now): try bare PJSIP/<endpoint> periodically.
        fallback = f"PJSIP/{call.seat_endpoint}"
        if now - call.dialled_targets.get(fallback, 0) >= 2.5:
            targets_to_dial.append(fallback)

    for target in targets_to_dial:
        if call.answered or call.reported_end:
            break
        call.dialled_targets[target] = time.time()
        try:
            leg = ari_originate(target, "inleg",
                                caller_id=call.caller_number or None,
                                timeout=max(5, remaining))
        except Exception as e:
            log("INCOMING seat originate failed", call.main_id, target, e)
            continue
        lid = leg["id"]
        with calls_lock:
            if call.answered or call.reported_end:
                must_kill = True
            else:
                must_kill = False
                call.seat_legs[lid] = target
                if not call.leg_id:
                    call.leg_id = lid
                calls[call.main_id] = call
                leg_owner[lid] = call.main_id
        if must_kill:
            ari_hangup(lid)
        else:
            log("INCOMING seat leg ringing", call.main_id, call.seat_endpoint, lid, target)

    with calls_lock:
        return len(call.seat_legs)


def originate_seat_leg(call):
    """Backward-compatible wrapper: true if at least one seat leg is ringing."""
    return ring_seat_contacts(call) > 0


def incoming_ring_monitor(call):
    """Continuously watch for newly registered browser contacts while the caller rings.

    Polls PJSIP_DIAL_CONTACTS every INCOMING_POLL_INTERVAL (1.5s) up to
    ring_deadline. The moment a sleeping/minimized tab wakes up and registers
    a fresh contact (forceFreshRegistration), this loop forks an INVITE to
    that fresh contact immediately — without waiting for any stale socket leg
    to time out. Never answers the caller leg; unanswered calls cost 0.
    """
    try:
        while not call.answered and not call.reported_end:
            now = time.time()
            if now >= (call.ring_deadline or 0):
                break
            time.sleep(INCOMING_POLL_INTERVAL)
            if call.answered or call.reported_end:
                return
            now = time.time()
            if now >= (call.ring_deadline or 0):
                break
            if now < (call.retry_deadline or 0):
                ring_seat_contacts(call)
        if not call.answered and not call.reported_end:
            stale_legs = pop_other_seat_legs(call, keep_leg_id=None)
            for lid in stale_legs:
                ari_hangup(lid)
            log("INCOMING ring window expired unanswered, missed", call.main_id)
            report_end(call, 19)
            ari_hangup(call.main_id)
    finally:
        call.retry_active = False


def schedule_seat_retry(call, cause=None):
    """Ensure the incoming ring monitor is running unless declined/expired."""
    if (call.kind != "incoming" or call.answered or call.reported_end
            or not call.seat_endpoint or cause in SEAT_RETRY_STOP_CAUSES
            or time.time() >= (call.retry_deadline or 0)):
        return False
    if not call.retry_active:
        call.retry_active = True
        threading.Thread(target=incoming_ring_monitor, args=(call,), daemon=True).start()
    return True


def on_incoming_start(channel, is_probe=False):
    cid = channel["id"]
    raw_caller = (channel.get("caller") or {}).get("number", "")
    caller = normalize_bd(raw_caller) or raw_caller
    if is_probe:
        # Isolated server-originated probe: NEVER calls /api/pbx/incoming,
        # NEVER creates CallLog/MissedCallback/Push in the seller's shop.
        seat_endpoint = ari_variable(cid, "SC_PROBE_SEAT").strip()
        probe_ring = ari_variable(cid, "SC_PROBE_RING_SEC")
        ring_sec = max(5, min(40, int(probe_ring) if str(probe_ring).isdigit() else 20))
        log("PROBE incoming start", cid, "seat", seat_endpoint or "-", "caller", caller, "ring_sec", ring_sec)
        call = Call("incoming", cid)
        call.is_probe = True
        call.seat_endpoint = seat_endpoint or None
        call.caller_number = caller
        call.ring_deadline = time.time() + ring_sec
        call.retry_deadline = time.time() + max(5, ring_sec - 2)
        register(call)
        with calls_lock:
            probe_results[cid] = {
                "asterisk_id": cid,
                "seat_endpoint": seat_endpoint,
                "caller": caller,
                "state": "ringing",
                "answered": False,
                "duration_sec": 0,
                "started_at": int(time.time()),
            }
        if not seat_endpoint:
            report_end(call, 19)
            ari_hangup(cid)
            return
        ring_seat_contacts(call)
        schedule_seat_retry(call)
        return
    raw_did = (
        (channel.get("dialplan") or {}).get("exten")
        or (channel.get("connected") or {}).get("number", "")
    )
    if raw_did == "s" or raw_did == "hold":
        raw_did = ""
    did = normalize_did(raw_did) or raw_did
    log("INCOMING", cid, "from", caller, "did", did or "-")
    # Ringback WITHOUT answering: answering here (the old code did
    # ari_answer before originating the seat leg) started charging
    # the caller the instant they dialled, while the browser phone
    # had not even rung - owner, 2026-12-14: "call received, money
    # cut, but no call came to my browser". The caller is answered
    # in on_leg_up, only when the seat actually picks up.
    ari_ring(cid)
    # Short timeout: app_post already retries once, and the caller is
    # hearing ringback - the lookup must not eat the whole ring time
    # before the directory fallback gets its chance.
    status, body = app_post("/api/pbx/incoming",
                            {"asterisk_id": cid, "phone": caller, "did": did}, timeout=8)
    if not status or status >= 400 or not body:
        body = local_incoming(cid, caller, did)
    elif not body.get("ring"):
        _, entry = directory.lookup(caller, did=did, shared_did=SHARED_DID)
        if entry:
            log("INCOMING app gave no seat, directory match wins", cid, caller, "did", did)
            body = local_incoming(cid, caller, did)
    call = Call("incoming", cid)
    call.did = did or ""
    if str(body.get("call_log_id") or "").isdigit():
        call.call_log_id = int(body["call_log_id"])
    register(call)
    seat_endpoint = body.get("seat_endpoint")
    if body.get("ring") and seat_endpoint:
        m = re.match(r"seat-(\d+)", seat_endpoint)
        call.biz = int(body["business_id"]) if body.get("business_id") else (int(m.group(1)) if m else None)
        call.seat_endpoint = seat_endpoint
        call.caller_number = caller
        ring_sec = max(5, min(60, int(body.get("ring_sec", 30))))
        call.ring_deadline = time.time() + ring_sec
        # Watch for newly registered contacts across the whole ring window
        # (up to ring_sec - 2s, minimum 5s) so a sleeping/minimized tab that
        # wakes up at any point during ringing receives an INVITE at once.
        call.retry_deadline = time.time() + max(5, ring_sec - 2)
        log("INCOMING ringing seat contacts", cid, seat_endpoint, "call_log", call.call_log_id, "ring_sec", ring_sec)
        ring_seat_contacts(call)
        schedule_seat_retry(call)
        return
    # Unmatched caller / seat missing / app said "play": do NOT
    # answer to play an announcement - answering starts charging
    # the caller for a call nobody picked up.
    log("INCOMING no seat to ring, hangup unanswered", cid,
        body.get("play") or "no-match")
    call.cause = "no_answer"
    time.sleep(5)
    report_end(call, 19)
    ari_hangup(cid)


# ---------------------------------------------------------------- auto calls

def tts_file(key, text):
    """Render announcement text to a cached 8kHz wav (gTTS + ffmpeg)."""
    os.makedirs(TTS_DIR, exist_ok=True)
    wav = os.path.join(TTS_DIR, key + ".wav")
    if os.path.exists(wav):
        return "tts/" + key
    mp3 = os.path.join(TTS_DIR, key + ".mp3")
    try:
        from gtts import gTTS
        gTTS(text=text, lang="bn").save(mp3)
        subprocess.run(["ffmpeg", "-y", "-i", mp3, "-ar", "8000", "-ac", "1", wav],
                       check=True, capture_output=True, timeout=60)
        return "tts/" + key
    except Exception as e:
        log("TTS failed for", key, e)
        return "scalenow/ac-default"


def originate_auto(payload):
    """Called from the HTTP API: create the outbound channel for an auto call."""
    variables = {
        "SC_KIND": "auto",
        "SC_CALL_LOG_ID": str(payload["call_log_id"]),
        "SC_BIZ": str(payload["business_id"]),
    }
    ch = ari_originate(f"PJSIP/{payload['dest']}@{TRUNK}", "auto",
                       variables=variables, caller_id=payload.get("caller_id"),
                       timeout=int(payload.get("ring_timeout", 30)))
    call = Call("auto", ch["id"])
    call.biz = int(payload["business_id"])
    call.call_log_id = int(payload["call_log_id"])
    call.leg_id = ch["id"]  # the auto channel IS the customer channel
    call.max_sec = int(payload.get("max_sec", 120))
    call.announcement = payload.get("announcement") or {}
    call.transfer_endpoint = payload.get("transfer_endpoint")
    # The key actions travel with the call, so a key press can be
    # acted on even when the app cannot be reached at that moment.
    call.key1_action = payload.get("key1_action")
    call.key2_action = payload.get("key2_action")
    with calls_lock:
        calls[call.main_id] = call
        auto_pending[call.main_id] = call
    log("AUTO originated", call.main_id, "->", payload["dest"])
    return ch["id"]


auto_pending = {}


def on_auto_up(call):
    call.answered = True
    call.answered_at = time.time()
    call.deadline = time.time() + (call.max_sec or 120)
    ev = {"type": "answered", "asterisk_id": call.main_id}
    if call.call_log_id:
        ev["call_log_id"] = call.call_log_id
    app_event(ev)
    start_recording(call, call.main_id)
    ann = getattr(call, "announcement", {}) or {}
    if ann.get("mode") == "file":
        media = "sound:" + ann.get("key", "scalenow/ac-default")
    elif ann.get("mode") == "tts" and ann.get("text"):
        media = "sound:" + tts_file(ann.get("key", "cl" + call.main_id), ann["text"])
    else:
        media = "sound:scalenow/ac-default"
    try:
        pb = ari_play(call.main_id, media)
        playbacks[pb["id"]] = call
        call.playback_action = lambda: setattr(call, "dtmf_wait", True)
        threading.Thread(target=dtmf_timeout, args=(call,), daemon=True).start()
    except Exception as e:
        log("AUTO playback failed", call.main_id, e)
        report_end(call, 27)
        ari_hangup(call.main_id)


def dtmf_timeout(call):
    time.sleep(9)
    if call.dtmf_wait and not call.reported_end:
        log("AUTO no DTMF", call.main_id)
        report_end(call)
        ari_hangup(call.main_id)


def play_then_end(call, sound):
    """Play a closing announcement; when it finishes, end the call."""
    try:
        pb = ari_play(call.main_id, "sound:" + sound)
        playbacks[pb["id"]] = call
        call.playback_action = lambda: (report_end(call), ari_hangup(call.main_id))
        return
    except Exception as e:
        log("DTMF play failed", call.main_id, e)
    report_end(call)
    ari_hangup(call.main_id)


def transfer_to_seat(call, endpoint):
    """Ring the shop's browser phone and join it to this call."""
    try:
        leg = ari_originate(f"PJSIP/{endpoint}", "inleg", timeout=30)
        call.leg_id = leg["id"]
        register(call)
        # the customer channel becomes the main side of the bridge
        with calls_lock:
            leg_owner[leg["id"]] = call.main_id
        return True
    except Exception as e:
        log("DTMF transfer failed", call.main_id, e)
        return False


def on_dtmf(call, digit):
    if call.kind != "auto" or not call.dtmf_wait:
        return
    call.dtmf_wait = False
    ev = {"type": "dtmf", "asterisk_id": call.main_id, "digit": digit}
    if call.call_log_id:
        ev["call_log_id"] = call.call_log_id
    status, body = app_event(ev)
    log("DTMF", call.main_id, digit, "->", body)
    if status:
        # The app answered: its word is final (it also applied the
        # order-side effects just now). Its transfer endpoint comes
        # back under "transfer"; older replies used the long name.
        xfer = body.get("transfer_endpoint") or body.get("transfer")
        if xfer:
            if not transfer_to_seat(call, xfer):
                report_end(call)
                ari_hangup(call.main_id)
            return
        if body.get("play"):
            play_then_end(call, body["play"])
            return
        report_end(call)
        ari_hangup(call.main_id)
        return
    # The app could not be reached at the moment of the key press.
    # Act on the actions that travelled with the call; the dtmf
    # event is already in the outbox, so the app applies the
    # order-side effects when it pulls it (approve / tag / task).
    action = call.key1_action if digit == "1" else call.key2_action if digit == "2" else None
    log("DTMF local action", call.main_id, digit, "->", action)
    if action == "confirm":
        play_then_end(call, "scalenow/ac-thanks-confirm")
    elif action == "transfer" and call.transfer_endpoint:
        if not transfer_to_seat(call, call.transfer_endpoint):
            report_end(call)
            ari_hangup(call.main_id)
    elif action in ("tag", "none"):
        play_then_end(call, "scalenow/ac-thanks-tag")
    else:
        report_end(call)
        ari_hangup(call.main_id)


# ---------------------------------------------------------------- ARI events

def handle_event(ev):
    etype = ev.get("type")
    channel = ev.get("channel") or {}
    cid = channel.get("id")
    if etype == "StasisStart":
        args = ev.get("args") or []
        flow = args[0] if args else ""
        if flow == "seat":
            threading.Thread(target=on_seat_start, args=(channel,), daemon=True).start()
        elif flow == "incoming":
            is_probe = "probe" in args[1:]
            threading.Thread(target=on_incoming_start, args=(channel, is_probe), daemon=True).start()
        elif flow == "auto":
            call = auto_pending.pop(cid, None)
            if call:
                register(call)
                if not call.answered:
                    threading.Thread(target=on_auto_up, args=(call,), daemon=True).start()
        elif flow in ("leg", "inleg"):
            # An ARI-originated leg enters Stasis only when it
            # ANSWERS, so this event IS the answer. The leg's
            # ChannelStateChanged(Up) fires before the channel joins
            # the app and is never delivered here - relying on it
            # meant answered calls were never bridged, recorded or
            # charged (found live 2026-12-02: the owner answered and
            # talked, the bridge still showed answered=False).
            call = find_call(cid)
            if call and (cid == call.leg_id or cid in call.seat_legs):
                if call.kind == "auto" and call.answered and not call.bridge_id:
                    # A DTMF transfer leg answered: join it to the customer.
                    try:
                        call.bridge_id = ari_bridge([call.main_id, cid])
                        log("AUTO transfer bridged", call.main_id)
                    except Exception as e:
                        log("AUTO transfer bridge failed", call.main_id, e)
                else:
                    threading.Thread(target=on_leg_up, args=(call, cid), daemon=True).start()
        return
    if etype == "ChannelStateChanged" and channel.get("state") == "Up":
        call = find_call(cid)
        if call and (cid == call.leg_id or cid in call.seat_legs) and not call.answered:
            if call.kind == "auto" and cid == call.main_id:
                threading.Thread(target=on_auto_up, args=(call,), daemon=True).start()
            elif call.kind != "auto":
                threading.Thread(target=on_leg_up, args=(call, cid), daemon=True).start()
        elif call and call.kind == "auto" and cid == call.leg_id and call.answered and not call.bridge_id:
            # A DTMF transfer leg answered: join it to the customer channel.
            try:
                call.bridge_id = ari_bridge([call.main_id, cid])
                log("AUTO transfer bridged", call.main_id)
            except Exception as e:
                log("AUTO transfer bridge failed", call.main_id, e)
        return
    if etype == "ChannelDtmfReceived":
        call = find_call(cid)
        if call:
            on_dtmf(call, ev.get("digit", ""))
        return
    if etype == "PlaybackFinished":
        pb_id = (ev.get("playback") or {}).get("id")
        call = playbacks.pop(pb_id, None)
        if call and call.playback_action:
            action, call.playback_action = call.playback_action, None
            threading.Thread(target=action, daemon=True).start()
        return
    if etype == "ChannelDestroyed":
        call = find_call(cid)
        if not call:
            return
        cause = ev.get("cause")
        if cid == call.main_id and call.kind != "auto":
            call.retry_deadline = 0  # caller gone: stop re-ringing
            call.ring_deadline = 0
            other_legs = pop_other_seat_legs(call, keep_leg_id=None)
            report_end(call, cause)
            for lid in other_legs:
                ari_hangup(lid)
        elif call.kind == "incoming" and (cid in call.seat_legs or cid == call.leg_id):
            if call.answered:
                # Ignore late destruction of cancelled sibling legs that lost the answer race.
                if cid != call.leg_id:
                    return
                report_end(call, cause)
                ari_hangup(call.main_id)
                return
            with calls_lock:
                call.seat_legs.pop(cid, None)
                leg_owner.pop(cid, None)
                remaining_legs = list(call.seat_legs.keys())
                if call.leg_id == cid:
                    call.leg_id = remaining_legs[0] if remaining_legs else None
            # Explicit Decline (21) stops all contacts immediately; Busy (17) stops only if no other tab is ringing.
            if cause == 21 or (cause == 17 and not remaining_legs):
                call.retry_deadline = 0
                call.ring_deadline = 0
                other_legs = pop_other_seat_legs(call, keep_leg_id=None)
                for lid in other_legs:
                    ari_hangup(lid)
                report_end(call, cause)
                ari_hangup(call.main_id)
                return
            if remaining_legs or schedule_seat_retry(call, cause):
                log("INCOMING seat leg ended unanswered, monitor active", call.main_id, cid, "cause", cause)
                return
            report_end(call, cause or 19)
            ari_hangup(call.main_id)
        elif cid == call.leg_id:
            report_end(call, cause)
            if call.kind != "auto":
                ari_hangup(call.main_id)
        return


ari_connected = False


def ari_loop():
    global ari_connected
    while True:
        ws = None
        try:
            ws = websocket.create_connection(ARI_WS, timeout=30)
            ari_connected = True
            log("ARI connected")
            ws.settimeout(120)
            while True:
                try:
                    raw = ws.recv()
                except websocket.WebSocketTimeoutException:
                    # Asterisk sends no keepalives, so silence is
                    # normal - it must NOT trigger a reconnect (the
                    # old code reconnected on a 900s timeout and
                    # leaked the old socket: Asterisk kept delivering
                    # events to the dead connection, and hangups and
                    # even whole calls vanished into it, 2026-12-02).
                    # Just confirm ARI still answers over HTTP.
                    try:
                        ari("GET", "/asterisk/info")
                    except Exception:
                        break  # really gone: close and reconnect below
                    continue
                if not raw:
                    break
                handle_event(json.loads(raw))
        except Exception as e:
            ari_connected = False
            log("ARI loop error:", e, "- reconnecting in 3s")
            time.sleep(3)
        finally:
            # Exactly ONE events connection may exist. A leaked
            # second one silently eats events (see above).
            if ws is not None:
                try:
                    ws.close()
                except Exception:
                    pass


# ---------------------------------------------------------------- watchdog

def reconcile_calls():
    """Never trust event delivery alone. If Asterisk says a call's
    channel is gone, the call is over: report it and tear down the
    other side. This is the guarantee that a hangup lands within
    seconds even when an ARI event was lost on the wire (the
    leaked-websocket incident of 2026-12-02, where a seat's BYE was
    processed by Asterisk but the bridge never heard of it and the
    customer's phone stayed connected)."""
    with calls_lock:
        snapshot = [c for c in calls.values() if not c.reported_end]
    if not snapshot:
        return
    try:
        live = {ch["id"]: ch.get("state") for ch in ari("GET", "/channels")}
    except Exception:
        return  # a bad read must never tear calls down
    for call in snapshot:
        if time.time() - call.started < 5:
            continue  # too young: its other leg may still be appearing
        # Answer detection, independent of event delivery: any leg
        # sitting in state Up IS an answered call (see the StasisStart
        # note - the Up event itself is not reliably delivered for
        # ARI-originated channels).
        if not call.answered:
            with calls_lock:
                candidate_legs = list(call.seat_legs.keys()) if call.kind == "incoming" else ([call.leg_id] if call.leg_id else [])
            up_leg = next((lid for lid in candidate_legs if lid and live.get(lid) == "Up"), None)
            if up_leg:
                if call.kind == "auto" and up_leg == call.main_id:
                    threading.Thread(target=on_auto_up, args=(call,), daemon=True).start()
                elif call.kind != "auto":
                    threading.Thread(target=on_leg_up, args=(call, up_leg), daemon=True).start()
                continue
        main_alive = call.main_id in live
        if call.kind == "incoming" and not call.answered:
            with calls_lock:
                for lid in list(call.seat_legs.keys()):
                    if lid not in live:
                        call.seat_legs.pop(lid, None)
                        leg_owner.pop(lid, None)
                remaining_legs = list(call.seat_legs.keys())
                call.leg_id = remaining_legs[0] if remaining_legs else None
            leg_alive = True if remaining_legs else (False if call.dialled_targets else None)
        else:
            leg_alive = (call.leg_id in live) if call.leg_id else None
        if call.kind == "auto":
            if not main_alive:
                log("RECONCILE auto channel gone", call.main_id)
                report_end(call)
            continue
        if not main_alive and leg_alive:
            log("RECONCILE main gone, killing the leg(s)", call.main_id, call.leg_id)
            other_legs = pop_other_seat_legs(call, keep_leg_id=None)
            report_end(call)
            for lid in other_legs:
                ari_hangup(lid)
        elif not main_alive and not leg_alive:
            log("RECONCILE both channels gone", call.main_id)
            report_end(call)
        elif (call.kind == "incoming" and not call.answered and main_alive
              and time.time() < (call.ring_deadline or 0)):
            if time.time() < (call.retry_deadline or 0):
                schedule_seat_retry(call)
            continue  # within caller ring window; monitor handles retries/timeout
        elif leg_alive is False and main_alive:
            if schedule_seat_retry(call):
                log("RECONCILE leg gone, retrying seat", call.main_id)
                continue
            log("RECONCILE leg gone, closing the main channel", call.main_id, call.leg_id)
            report_end(call, 19 if (call.kind == "incoming" and not call.answered) else None)
            ari_hangup(call.main_id)


def watchdog():
    last_disk_day = None
    last_compact = 0.0
    while True:
        time.sleep(2)
        now = time.time()
        if now - last_compact > 3600:
            last_compact = now
            try:
                dropped = outbox.compact()
                if dropped:
                    log("OUTBOX compacted, dropped", dropped, "old events")
            except Exception as e:
                log("outbox compact failed", e)
        try:
            reconcile_calls()
        except Exception as e:
            log("reconcile failed", e)
        with calls_lock:
            snapshot = list(calls.values())
        for call in snapshot:
            if call.deadline and now > call.deadline and not call.reported_end:
                log("WATCHDOG max duration", call.main_id)
                report_end(call)
                ari_hangup(call.main_id)
                if call.leg_id:
                    ari_hangup(call.leg_id)
        today = date.today().isoformat()
        if last_disk_day != today:
            last_disk_day = today
            try:
                usage = shutil.disk_usage(REC_DIR if os.path.exists(REC_DIR) else "/")
                pct = int(usage.used * 100 / usage.total)
                if pct >= DISK_WARN_PCT:
                    app_event({"type": "disk_usage", "asterisk_id": f"bridge-{today}", "pct": pct})
            except Exception as e:
                log("disk check failed", e)


# ---------------------------------------------------------------- HTTP API

def load_seats():
    try:
        with open(SEATS_STATE) as f:
            return json.load(f)
    except Exception:
        return {}


def save_seats(seats):
    os.makedirs(os.path.dirname(SEATS_STATE), exist_ok=True)
    with open(SEATS_STATE, "w") as f:
        json.dump(seats, f)
    # Seat codecs MUST stay opus-first with G.711 fallback (allow=opus,ulaw,alaw)
    # and direct_media=no. NEVER set G.711-only (allow=ulaw,alaw) — tried live on
    # 2026-12-16 and broke calls in both directions.
    blocks = []
    for endpoint, password in sorted(seats.items()):
        blocks.append(f"""[{endpoint}]
type=endpoint
transport=transport-wss
context=seat-out
disallow=all
allow=opus,ulaw,alaw
webrtc=yes
direct_media=no
auth={endpoint}-auth
aors={endpoint}
ice_support=yes
rtcp_mux=yes
use_avpf=yes
media_encryption=dtls
dtls_auto_generate_cert=yes

[{endpoint}-auth]
type=auth
auth_type=userpass
username={endpoint}
password={password}

[{endpoint}]
type=aor
max_contacts=5
remove_existing=yes
qualify_frequency=30
minimum_expiration=60
maximum_expiration=180
default_expiration=120
""")
    with open(SEATS_FILE, "w") as f:
        f.write("\n".join(blocks))
    subprocess.run(["asterisk", "-rx", "pjsip reload"], capture_output=True, timeout=30)
    log("SEATS reloaded:", ", ".join(sorted(seats)) or "none")


class Handler(BaseHTTPRequestHandler):
    protocol_version = "HTTP/1.1"

    def log_message(self, *a):
        pass

    def _secret_ok(self):
        return self.headers.get("X-Pbx-Secret") == SECRET

    def _json(self, code, obj):
        body = json.dumps(obj).encode()
        self.send_response(code)
        self.send_header("Content-Type", "application/json")
        self.send_header("Content-Length", str(len(body)))
        self.end_headers()
        self.wfile.write(body)

    def _body(self):
        n = int(self.headers.get("Content-Length") or 0)
        return self.rfile.read(n) if n else b""

    def _proxy_ws(self):
        """Serve the browser phone's WebSocket on this TLS port (443).

        Many networks (office firewalls, some ISPs, sandboxed browsers)
        refuse outbound port 8089, so the phone connects to
        wss://pbx.scalenowbd.com/ws on 443 instead and we pump the bytes
        to Asterisk's own WSS listener on 127.0.0.1:8089. SIP digest
        auth still happens end to end with Asterisk; this is a raw
        tunnel, it never sees the seat password in clear form.
        """
        self.close_connection = True
        try:
            ctx = ssl._create_unverified_context()
            up = ctx.wrap_socket(
                socket.create_connection(("127.0.0.1", 8089), timeout=10),
                server_hostname="pbx.scalenowbd.com")
            # create_connection LEAVES its 10s timeout on the socket:
            # every phone connection then died after ~10 idle seconds
            # (registrations cycled, INVITEs vanished mid-dial - the
            # 2026-12-02 "phone never connects" saga). Both tunnel ends
            # must block forever; the pumps end when a peer closes.
            up.settimeout(None)
            self.connection.settimeout(None)
            # Enable OS TCP keepalives so half-dead mobile/NAT WebSockets close
            # within ~55s instead of lingering 2h as zombie contacts in Asterisk.
            try:
                self.connection.setsockopt(socket.SOL_SOCKET, socket.SO_KEEPALIVE, 1)
                if hasattr(socket, "TCP_KEEPIDLE"):
                    self.connection.setsockopt(socket.IPPROTO_TCP, socket.TCP_KEEPIDLE, 25)
                if hasattr(socket, "TCP_KEEPINTVL"):
                    self.connection.setsockopt(socket.IPPROTO_TCP, socket.TCP_KEEPINTVL, 10)
                if hasattr(socket, "TCP_KEEPCNT"):
                    self.connection.setsockopt(socket.IPPROTO_TCP, socket.TCP_KEEPCNT, 3)
            except Exception:
                pass
            lines = [f"{self.command} {self.path} HTTP/1.1"]
            for k, v in self.headers.items():
                lines.append(f"{k}: {v}")
            up.sendall(("\r\n".join(lines) + "\r\n\r\n").encode())
            down = self.connection

            # Blocking sockets + one pump thread per direction: select()
            # on non-blocking TLS sockets dies on SSLWantRead and killed
            # every registration within seconds (seen in the journal as
            # "_ssl.c:2571" on every attempt). Blocking recv lets the
            # TLS layer reassemble records properly.
            def pump(src, dst):
                try:
                    while True:
                        data = src.recv(65536)
                        if not data:
                            break
                        dst.sendall(data)
                except Exception:
                    pass
                finally:
                    for s in (src, dst):
                        try:
                            s.shutdown(socket.SHUT_RDWR)
                        except Exception:
                            pass

            threading.Thread(target=pump, args=(down, up), daemon=True).start()
            pump(up, down)
        except Exception as e:
            log("WS proxy closed:", e)

    def do_GET(self):
        u = urlparse(self.path)
        if u.path == "/ws" and "websocket" in (self.headers.get("Upgrade") or "").lower():
            return self._proxy_ws()
        if not self._secret_ok():
            return self._json(401, {"ok": False, "reason": "unauthorized"})
        if u.path == "/v1/health":
            usage = shutil.disk_usage(REC_DIR if os.path.exists(REC_DIR) else "/")
            return self._json(200, {"ok": True, "ari": ari_connected,
                                    "disk": {"pct": int(usage.used * 100 / usage.total)}})
        if u.path == "/v1/seat-status":
            wanted = (parse_qs(u.query).get("endpoint", [""])[0] or "").strip()
            configured = load_seats()
            names = [wanted] if wanted else sorted(configured.keys())
            seats_out = {}
            for ep in names:
                if not ep or not re.fullmatch(r"[A-Za-z0-9_-]{1,64}", ep):
                    continue
                contacts = pjsip_seat_contacts(ep)
                seats_out[ep] = {
                    "configured": ep in configured,
                    "registered": len(contacts) > 0,
                    "contact_count": len(contacts),
                    "contacts": contacts,
                    "codecs": pjsip_seat_codecs(ep),
                }
            with calls_lock:
                active = len([c for c in calls.values() if not c.reported_end])
            return self._json(200, {
                "ok": True,
                "ari": ari_connected,
                "active_calls": active,
                "seats": seats_out,
            })
        if u.path == "/v1/probe-status":
            pid = (parse_qs(u.query).get("id", [""])[0] or "").strip()
            with calls_lock:
                st = dict(probe_results.get(pid) or {}) if pid else None
            if not st:
                return self._json(404, {"ok": False, "reason": "not_found"})
            return self._json(200, {"ok": True, "probe": st})
        if u.path == "/v1/events":
            # The app's dependable pull of everything the live push
            # could not deliver (see the outbox note at app_event).
            try:
                since = int(parse_qs(u.query).get("since", ["0"])[0])
            except ValueError:
                since = 0
            return self._json(200, {"ok": True, **outbox.read_since(since)})
        if u.path == "/v1/recording":
            return self._recording(parse_qs(u.query).get("path", [""])[0])
        return self._json(404, {"ok": False})

    def _recording(self, path):
        root = os.path.realpath(REC_DIR)
        full = os.path.realpath(path)
        if not full.startswith(root + os.sep) or not os.path.exists(full):
            return self._json(404, {"ok": False, "reason": "not_found"})
        size = os.path.getsize(full)
        start, end = 0, size - 1
        code = 200
        rng = self.headers.get("Range")
        if rng and rng.startswith("bytes="):
            try:
                a, b = rng[6:].split("-", 1)
                start = int(a) if a else 0
                end = int(b) if b else size - 1
                code = 206
            except ValueError:
                pass
        length = max(0, end - start + 1)
        self.send_response(code)
        self.send_header("Content-Type", "audio/wav")
        self.send_header("Accept-Ranges", "bytes")
        self.send_header("Content-Length", str(length))
        if code == 206:
            self.send_header("Content-Range", f"bytes {start}-{end}/{size}")
        self.end_headers()
        with open(full, "rb") as f:
            f.seek(start)
            remaining = length
            while remaining > 0:
                chunk = f.read(min(65536, remaining))
                if not chunk:
                    break
                self.wfile.write(chunk)
                remaining -= len(chunk)

    def do_POST(self):
        u = urlparse(self.path)
        if not self._secret_ok():
            return self._json(401, {"ok": False, "reason": "unauthorized"})
        try:
            payload = json.loads(self._body() or b"{}")
        except ValueError:
            return self._json(400, {"ok": False, "reason": "bad_json"})
        try:
            if u.path == "/v1/auto-call":
                return self._json(200, {"ok": True, "asterisk_id": originate_auto(payload)})
            if u.path == "/v1/directory":
                n = directory.replace(payload.get("entries") or {})
                log("DIRECTORY synced:", n, "entries")
                return self._json(200, {"ok": True, "entries": n})
            if u.path == "/v1/hangup":
                target = payload.get("asterisk_id", "")
                call = find_call(target)
                if call:
                    call.retry_deadline = 0
                    call.ring_deadline = 0
                    other_legs = pop_other_seat_legs(call, keep_leg_id=None)
                    end_cause = None
                    if not call.answered:
                        end_cause = 21 if call.kind == "incoming" else 1
                    report_end(call, end_cause)
                    ari_hangup(call.main_id)
                    for lid in other_legs:
                        ari_hangup(lid)
                else:
                    ari_hangup(target)
                return self._json(200, {"ok": True})
            if u.path == "/v1/probe-incoming":
                seat_endpoint = str(payload.get("seat_endpoint") or "").strip()
                if not seat_endpoint or not re.fullmatch(r"[A-Za-z0-9_-]{1,64}", seat_endpoint):
                    return self._json(400, {"ok": False, "reason": "bad_seat_endpoint"})
                caller = normalize_bd(payload.get("caller")) or str(payload.get("caller") or "01700000000")
                ring_sec = max(5, min(40, int(payload.get("ring_sec") or 20)))
                ch = ari_originate(
                    "Local/hold@scalenow-probe/n",
                    "incoming,probe",
                    variables={
                        "SC_PROBE_SEAT": seat_endpoint,
                        "SC_PROBE_RING_SEC": str(ring_sec),
                    },
                    caller_id=caller,
                    timeout=ring_sec + 10,
                )
                log("PROBE incoming originated", ch["id"], "seat", seat_endpoint, "caller", caller, "ring_sec", ring_sec)
                return self._json(200, {
                    "ok": True,
                    "asterisk_id": ch["id"],
                    "seat_endpoint": seat_endpoint,
                    "caller": caller,
                    "ring_sec": ring_sec,
                    "isolated": True,
                })
            if u.path == "/v1/seat":
                seats = load_seats()
                if payload.get("action") == "delete":
                    seats.pop(payload.get("endpoint", ""), None)
                else:
                    seats[payload["endpoint"]] = payload["password"]
                save_seats(seats)
                return self._json(200, {"ok": True})
        except Exception as e:
            log("API", u.path, "failed:", e)
            return self._json(502, {"ok": False, "reason": "bridge_error", "message": str(e)[:200]})
        return self._json(404, {"ok": False})

    def do_PUT(self):
        u = urlparse(self.path)
        if not self._secret_ok():
            return self._json(401, {"ok": False, "reason": "unauthorized"})
        m = re.match(r"^/v1/announcement/(\d+)$", u.path)
        if not m:
            return self._json(404, {"ok": False})
        biz = m.group(1)
        raw = self._body()
        src = f"/tmp/ann-{biz}.src"
        dst = os.path.join(ANN_DIR, f"ann-{biz}.wav")
        try:
            with open(src, "wb") as f:
                f.write(raw)
            subprocess.run(["ffmpeg", "-y", "-i", src, "-ar", "8000", "-ac", "1", dst],
                           check=True, capture_output=True, timeout=60)
            log("ANN stored", dst)
            return self._json(200, {"ok": True})
        except Exception as e:
            log("ANN failed", biz, e)
            return self._json(502, {"ok": False, "reason": "convert_failed"})


def main():
    os.makedirs(TTS_DIR, exist_ok=True)
    os.makedirs(REC_DIR, exist_ok=True)
    os.makedirs(os.path.dirname(OUTBOX_FILE), exist_ok=True)
    threading.Thread(target=ari_loop, daemon=True).start()
    threading.Thread(target=watchdog, daemon=True).start()
    port = int(CFG.get("port", 8443))
    server = ThreadingHTTPServer(("0.0.0.0", port), Handler)
    if CFG.get("cert_file") and CFG.get("key_file"):
        ctx = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
        ctx.load_cert_chain(CFG["cert_file"], CFG["key_file"])
        server.socket = ctx.wrap_socket(server.socket, server_side=True)
    log(f"bridge API listening on :{port} (TLS {'on' if server.socket.__class__.__name__ == 'SSLSocket' else 'off'})")
    server.serve_forever()


if __name__ == "__main__":
    main()
