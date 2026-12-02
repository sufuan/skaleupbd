#!/usr/bin/env python3
"""
Scalenow Bd call bridge: the small service that lives on the PBX VPS and
joins the Laravel app to Asterisk.

Two faces:
  * an HTTPS API the app calls (BridgeClient): auto-call origination,
    hangup, seat endpoint management, announcement upload, health,
    recording download;
  * an ARI (Asterisk) client that runs the actual calls: browser-seat
    calls are authorised by the app before they may touch the trunk,
    incoming calls are matched by the app, auto calls play the
    announcement and report DTMF back.

Every money fact stays in the app. This service only moves audio and
reports what happened on the line, exactly once per event (the app
claims events by asterisk id + type).

Config: /etc/scalenow-bridge/config.json (see config.example.json).
Logs: stdout (journald under systemd) - verbose on purpose.
"""

import json
import os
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


# ---------------------------------------------------------------- app side

def app_post(path, payload, timeout=20):
    try:
        r = requests.post(APP_URL + path, json=payload,
                          headers={"X-Pbx-Secret": SECRET}, timeout=timeout)
        try:
            body = r.json()
        except ValueError:
            body = {}
        if r.status_code >= 400:
            log("APP", path, "HTTP", r.status_code, str(body)[:200])
        return r.status_code, body
    except requests.RequestException as e:
        log("APP", path, "UNREACHABLE", e)
        return 0, {}


def app_event(payload):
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


def ari_variable(channel_id, name):
    try:
        out = ari("GET", f"/channels/{channel_id}/variable", params={"variable": name})
        return out.get("value", "")
    except Exception:
        return ""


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
        self.reported_end = False
        self.dtmf_wait = False
        self.playback_action = None     # callable run when a playback finishes
        self.cause = "normal"


calls = {}          # main_id -> Call
leg_owner = {}      # leg channel id -> main_id
playbacks = {}      # playback id -> Call
calls_lock = threading.Lock()


def register(call):
    with calls_lock:
        calls[call.main_id] = call
        if call.leg_id:
            leg_owner[call.leg_id] = call.main_id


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


def rec_name_for(biz, main_id):
    return f"{biz}/{date.today().isoformat()}/{main_id}"


def start_recording(call, channel_id):
    if not call.biz:
        return
    call.rec_name = rec_name_for(call.biz, call.main_id)
    try:
        ari_record(channel_id, call.rec_name)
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
    payload = {"type": "ended", "asterisk_id": call.main_id,
               "answered": bool(call.answered), "duration_sec": dur,
               "cause": CAUSE_MAP.get(cause, call.cause if call.cause else "normal")}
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
    call.max_sec = int(body.get("max_sec") or 1800)
    register(call)
    ari_answer(cid)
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
    app_event({"type": "ringing", "asterisk_id": cid})


def on_leg_up(call, channel_id):
    """The customer side answered (seat or auto or incoming leg)."""
    if call.answered:
        return
    call.answered = True
    call.answered_at = time.time()
    if call.max_sec:
        call.deadline = time.time() + call.max_sec
    try:
        call.bridge_id = ari_bridge([call.main_id, channel_id])
    except Exception as e:
        log("bridge failed", call.main_id, e)
        report_end(call, 27)
        ari_hangup(call.main_id)
        ari_hangup(channel_id)
        return
    start_recording(call, channel_id)
    app_event({"type": "answered", "asterisk_id": call.main_id})
    log("ANSWERED", call.main_id)


# ---------------------------------------------------------------- incoming

def on_incoming_start(channel):
    cid = channel["id"]
    caller = (channel.get("caller") or {}).get("number", "")
    log("INCOMING", cid, "from", caller)
    status, body = app_post("/api/pbx/incoming", {"asterisk_id": cid, "phone": caller})
    call = Call("incoming", cid)
    register(call)
    seat_endpoint = body.get("seat_endpoint")
    if body.get("ring") and seat_endpoint:
        m = re.match(r"seat-(\d+)", seat_endpoint)
        call.biz = int(m.group(1)) if m else None
        ari_answer(cid)
        try:
            leg = ari_originate(f"PJSIP/{seat_endpoint}", "inleg", timeout=int(body.get("ring_sec", 30)))
        except Exception as e:
            log("INCOMING seat originate failed", cid, e)
            report_end(call, 27)
            ari_hangup(cid)
            return
        call.leg_id = leg["id"]
        register(call)
        return
    if body.get("play"):
        ari_answer(cid)
        pb = ari_play(cid, "sound:" + body["play"])
        playbacks[pb["id"]] = call
        call.playback_action = lambda: (report_end(call), ari_hangup(cid))
        return
    report_end(call)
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
    call.leg_id = ch["id"]  # the auto channel IS the customer channel
    call.max_sec = int(payload.get("max_sec", 120))
    call.announcement = payload.get("announcement") or {}
    call.transfer_endpoint = payload.get("transfer_endpoint")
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
    app_event({"type": "answered", "asterisk_id": call.main_id})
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


def on_dtmf(call, digit):
    if call.kind != "auto" or not call.dtmf_wait:
        return
    call.dtmf_wait = False
    status, body = app_event({"type": "dtmf", "asterisk_id": call.main_id, "digit": digit})
    log("DTMF", call.main_id, digit, "->", body)
    if body.get("transfer_endpoint"):
        try:
            leg = ari_originate(f"PJSIP/{body['transfer_endpoint']}", "inleg", timeout=30)
            call.leg_id = leg["id"]
            register(call)
            # the customer channel becomes the main side of the bridge
            with calls_lock:
                leg_owner[leg["id"]] = call.main_id
        except Exception as e:
            log("DTMF transfer failed", call.main_id, e)
            report_end(call)
            ari_hangup(call.main_id)
        return
    if body.get("play"):
        try:
            pb = ari_play(call.main_id, "sound:" + body["play"])
            playbacks[pb["id"]] = call
            call.playback_action = lambda: (report_end(call), ari_hangup(call.main_id))
            return
        except Exception as e:
            log("DTMF play failed", call.main_id, e)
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
            threading.Thread(target=on_incoming_start, args=(channel,), daemon=True).start()
        elif flow == "auto":
            call = auto_pending.pop(cid, None)
            if call:
                register(call)
        elif flow in ("leg", "inleg"):
            pass  # handled on ChannelStateChanged Up
        return
    if etype == "ChannelStateChanged" and channel.get("state") == "Up":
        call = find_call(cid)
        if call and cid == call.leg_id and not call.answered:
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
            report_end(call, cause)
            if call.leg_id:
                ari_hangup(call.leg_id)
        elif cid == call.leg_id:
            report_end(call, cause)
            if call.kind != "auto":
                ari_hangup(call.main_id)
        return


ari_connected = False


def ari_loop():
    global ari_connected
    while True:
        try:
            ws = websocket.create_connection(ARI_WS, timeout=30)
            ari_connected = True
            log("ARI connected")
            ws.settimeout(900)
            while True:
                raw = ws.recv()
                if not raw:
                    break
                handle_event(json.loads(raw))
        except Exception as e:
            ari_connected = False
            log("ARI loop error:", e, "- reconnecting in 3s")
            time.sleep(3)


# ---------------------------------------------------------------- watchdog

def watchdog():
    last_disk_day = None
    while True:
        time.sleep(2)
        now = time.time()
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
    blocks = []
    for endpoint, password in sorted(seats.items()):
        blocks.append(f"""[{endpoint}]
type=endpoint
transport=transport-wss
context=seat-out
disallow=all
allow=opus,ulaw
webrtc=yes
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
            if u.path == "/v1/hangup":
                target = payload.get("asterisk_id", "")
                call = find_call(target)
                if call:
                    report_end(call)
                    ari_hangup(call.main_id)
                    if call.leg_id:
                        ari_hangup(call.leg_id)
                else:
                    ari_hangup(target)
                return self._json(200, {"ok": True})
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
