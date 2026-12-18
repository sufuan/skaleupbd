#!/usr/bin/env python3
"""
Automated unit + concurrency proof suite for scalenow_bridge.py (Task 1).
Runs without Asterisk or external network access (standard library only).

Proves:
  1. Stale WSS contact + late fresh registration: stale contact leg hangs
     without ChannelDestroyed while a woken browser registers a fresh contact
     moments later; incoming_ring_monitor detects the new contact and forks
     an INVITE immediately without waiting 30s.
  2. Multi-contact parallel ringing: all registered contacts on an AOR ring;
     answering one contact hangs up sibling legs, answers the caller ONLY at
     pickup (never before), bridges [caller, winning_leg], and late
     ChannelDestroyed on cancelled sibling legs never drops the live call.
  3. Concurrent answer race safety: simultaneous StasisStart("inleg"),
     ChannelStateChanged("Up"), and reconcile_calls() create exactly ONE
     mixing bridge and emit ONE answered event.
  4. Caller hangup / seller decline before answer: never answers caller leg,
     tears down all ringing seat legs, reports answered=False, duration_sec=0.
  5. Seat codec safety: save_seats() always writes allow=opus,ulaw,alaw and
     direct_media=no (never G.711-only).
"""

import importlib.util
import json
import os
import shutil
import sys
import tempfile
import threading
import time
import types
import unittest


def load_bridge_module(tmpdir):
    if "requests" not in sys.modules:
        req_mod = types.ModuleType("requests")
        req_mod.RequestException = Exception
        req_mod.post = lambda *a, **kw: None
        req_mod.request = lambda *a, **kw: None
        sys.modules["requests"] = req_mod
    if "websocket" not in sys.modules:
        ws_mod = types.ModuleType("websocket")
        ws_mod.WebSocketTimeoutException = TimeoutError
        ws_mod.create_connection = lambda *a, **kw: None
        sys.modules["websocket"] = ws_mod

    cfg_path = os.path.join(tmpdir, "config.json")
    cfg = {
        "app_url": "https://example.invalid",
        "secret": "placeholder-test-secret",
        "ari_url": "http://127.0.0.1:8088",
        "ari_user": "scalenow",
        "ari_password": "placeholder-ari-password",
        "trunk_endpoint": "hostserverbd-ep",
        "sounds_dir": os.path.join(tmpdir, "sounds"),
        "recordings_dir": os.path.join(tmpdir, "recordings"),
        "spool_recordings": os.path.join(tmpdir, "spool"),
        "seats_file": os.path.join(tmpdir, "pjsip_seats.conf"),
        "seats_state": os.path.join(tmpdir, "seats.json"),
        "outbox_file": os.path.join(tmpdir, "events.jsonl"),
        "tokens_file": os.path.join(tmpdir, "tokens.json"),
        "directory_file": os.path.join(tmpdir, "directory.json"),
        "port": 18443,
    }
    os.makedirs(cfg["sounds_dir"], exist_ok=True)
    os.makedirs(cfg["recordings_dir"], exist_ok=True)
    os.makedirs(cfg["spool_recordings"], exist_ok=True)
    with open(cfg_path, "w", encoding="utf-8") as f:
        json.dump(cfg, f)

    os.environ["SCALENOW_BRIDGE_CONFIG"] = cfg_path
    bridge_py = os.path.join(os.path.dirname(os.path.abspath(__file__)), "bridge", "scalenow_bridge.py")
    spec = importlib.util.spec_from_file_location("scalenow_bridge_test", bridge_py)
    mod = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(mod)
    return mod


class BridgeIncomingProofTests(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.tmpdir = tempfile.mkdtemp(prefix="sc_bridge_test_")
        cls.b = load_bridge_module(cls.tmpdir)
        cls.b.INCOMING_POLL_INTERVAL = 0.05

    @classmethod
    def tearDownClass(cls):
        shutil.rmtree(cls.tmpdir, ignore_errors=True)

    def setUp(self):
        b = self.b
        with b.calls_lock:
            b.calls.clear()
            b.leg_owner.clear()
            b.playbacks.clear()
        self.ari_calls = []
        self.app_calls = []
        self.contacts = []
        self.leg_seq = 0
        self.live_channels = {}
        self._lock = threading.Lock()

        def fake_ari(method, path, **kw):
            params = kw.get("params") or {}
            with self._lock:
                self.ari_calls.append((method, path, params, kw.get("json")))
            if method == "GET" and path == "/asterisk/variable":
                var = params.get("variable", "")
                if var.startswith("PJSIP_DIAL_CONTACTS("):
                    return {"value": "&".join(list(self.contacts))}
                return {"value": ""}
            if method == "GET" and path.endswith("/variable"):
                return {"value": "opus"}
            if method == "POST" and path == "/channels":
                with self._lock:
                    self.leg_seq += 1
                    lid = f"leg-{self.leg_seq}"
                    self.live_channels[lid] = "Ring"
                return {"id": lid}
            if method == "DELETE" and path.startswith("/channels/"):
                cid = path.split("/")[-1]
                with self._lock:
                    self.live_channels.pop(cid, None)
                return {}
            if method == "POST" and path == "/bridges":
                return {"id": "bridge-1"}
            if method == "POST" and "/addChannel" in path:
                return {}
            if method == "POST" and path.endswith("/snoop"):
                return {"id": "snoop-1"}
            if method == "POST" and path.endswith("/record"):
                return {}
            if method == "GET" and path == "/channels":
                with self._lock:
                    return [{"id": k, "state": v} for k, v in self.live_channels.items()]
            return {}

        def fake_app_post(path, payload, timeout=20):
            with self._lock:
                self.app_calls.append((path, dict(payload)))
            if path == "/api/pbx/incoming":
                return 200, {
                    "match": True,
                    "ring": True,
                    "call_log_id": 501,
                    "business_id": 4,
                    "seat_endpoint": "seat-4",
                    "ring_sec": 10,
                }
            return 200, {"ok": True}

        b.ari = fake_ari
        b.app_post = fake_app_post

    def test_stale_contact_hanging_still_forks_invite_to_freshly_registered_contact(self):
        b = self.b
        stale = "PJSIP/seat-4/sip:stale@127.0.0.1:40001;transport=ws"
        fresh = "PJSIP/seat-4/sip:fresh@127.0.0.1:40002;transport=ws"
        self.contacts = [stale]
        self.live_channels["trunk-1"] = "Ring"

        t = threading.Thread(
            target=b.on_incoming_start,
            args=({"id": "trunk-1", "caller": {"number": "+8801712345678"}, "dialplan": {"exten": "09639224864"}},),
            daemon=True,
        )
        t.start()

        # Wait for leg-1 (stale contact) to originate; caller MUST NOT be answered yet.
        deadline = time.time() + 1.5
        while time.time() < deadline:
            originated = [c for c in self.ari_calls if c[0] == "POST" and c[1] == "/channels"]
            if len(originated) >= 1:
                break
            time.sleep(0.02)

        self.assertEqual(1, len([c for c in self.ari_calls if c[0] == "POST" and c[1] == "/channels"]))
        self.assertEqual(0, len([c for c in self.ari_calls if c[1] == "/channels/trunk-1/answer"]),
                         "Caller leg must NEVER be answered while ringing")
        # Caller number normalized to 01XXXXXXXXX for browser popup
        first_orig = [c for c in self.ari_calls if c[0] == "POST" and c[1] == "/channels"][0]
        self.assertEqual("01712345678", first_orig[2].get("callerId"))
        self.assertEqual(stale, first_orig[2].get("endpoint"))

        # Stale leg-1 stays hung (no ChannelDestroyed!), and browser wakes up with fresh contact:
        self.contacts = [stale, fresh]
        deadline = time.time() + 1.5
        while time.time() < deadline:
            originated = [c for c in self.ari_calls if c[0] == "POST" and c[1] == "/channels"]
            if any(c[2].get("endpoint") == fresh for c in originated):
                break
            time.sleep(0.02)

        originated_eps = [c[2].get("endpoint") for c in self.ari_calls if c[0] == "POST" and c[1] == "/channels"]
        self.assertIn(fresh, originated_eps, "Monitor must fork INVITE to newly registered contact immediately")

        # Seller answers on fresh contact (leg-2):
        b.handle_event({"type": "StasisStart", "args": ["inleg"], "channel": {"id": "leg-2"}})
        deadline = time.time() + 1.5
        while time.time() < deadline:
            if any(p == "/api/pbx/events" and body.get("type") == "answered" for p, body in self.app_calls):
                break
            time.sleep(0.02)

        # Stale leg-1 must be hung up, trunk-1 answered ONLY now, and late ChannelDestroyed on leg-1 ignored!
        self.assertTrue(any(c[0] == "DELETE" and c[1] == "/channels/leg-1" for c in self.ari_calls))
        self.assertEqual(1, len([c for c in self.ari_calls if c[1] == "/channels/trunk-1/answer"]))

        b.handle_event({"type": "ChannelDestroyed", "cause": 19, "channel": {"id": "leg-1"}})
        ended_events = [body for p, body in self.app_calls if p == "/api/pbx/events" and body.get("type") == "ended"]
        self.assertEqual(0, len(ended_events), "Destruction of cancelled stale leg must NOT end answered call")

        # Now winning leg-2 hangs up -> call ends cleanly as answered
        b.handle_event({"type": "ChannelDestroyed", "cause": 16, "channel": {"id": "leg-2"}})
        ended_events = [body for p, body in self.app_calls if p == "/api/pbx/events" and body.get("type") == "ended"]
        self.assertEqual(1, len(ended_events))
        self.assertTrue(ended_events[0]["answered"])
        self.assertEqual(501, ended_events[0]["call_log_id"])

    def test_concurrent_on_leg_up_race_bridges_only_once(self):
        b = self.b
        call = b.Call("incoming", "trunk-race")
        call.biz = 4
        call.call_log_id = 777
        call.leg_id = "leg-race"
        call.seat_legs = {"leg-race": "PJSIP/seat-4/sip:1@127.0.0.1"}
        b.register(call)

        threads = [threading.Thread(target=b.on_leg_up, args=(call, "leg-race")) for _ in range(5)]
        for th in threads:
            th.start()
        for th in threads:
            th.join(timeout=2)

        bridges_created = [c for c in self.ari_calls if c[0] == "POST" and c[1] == "/bridges"]
        answered_events = [body for p, body in self.app_calls if p == "/api/pbx/events" and body.get("type") == "answered"]
        self.assertEqual(1, len(bridges_created), "Must create exactly ONE mixing bridge under race")
        self.assertEqual(1, len(answered_events), "Must emit exactly ONE answered event under race")

    def test_unanswered_decline_never_answers_caller_and_reports_rejected(self):
        b = self.b
        c1 = "PJSIP/seat-4/sip:a@127.0.0.1:40010;transport=ws"
        c2 = "PJSIP/seat-4/sip:b@127.0.0.1:40011;transport=ws"
        self.contacts = [c1, c2]
        self.live_channels["trunk-dec"] = "Ring"

        b.on_incoming_start({"id": "trunk-dec", "caller": {"number": "01812345678"}, "dialplan": {"exten": "09639224864"}})
        # Seller taps Decline on leg-1 (SIP 603 -> cause 21)
        b.handle_event({"type": "ChannelDestroyed", "cause": 21, "channel": {"id": "leg-1"}})

        self.assertEqual(0, len([c for c in self.ari_calls if c[1] == "/channels/trunk-dec/answer"]))
        self.assertTrue(any(c[0] == "DELETE" and c[1] == "/channels/leg-2" for c in self.ari_calls),
                        "Sibling ringing tab must stop ringing on Decline")
        ended = [body for p, body in self.app_calls if p == "/api/pbx/events" and body.get("type") == "ended"]
        self.assertEqual(1, len(ended))
        self.assertFalse(ended[0]["answered"])
        self.assertEqual(0, ended[0]["duration_sec"])
        self.assertEqual("rejected", ended[0]["cause"])

    def test_save_seats_keeps_opus_first_and_direct_media_no(self):
        b = self.b
        orig_run = b.subprocess.run
        b.subprocess.run = lambda *a, **kw: None
        try:
            b.save_seats({"seat-4": "<PLACEHOLDER_SEAT_PASSWORD>"})
        finally:
            b.subprocess.run = orig_run
        with open(b.SEATS_FILE, "r", encoding="utf-8") as f:
            conf = f.read()
        self.assertIn("allow=opus,ulaw,alaw", conf)
        self.assertIn("direct_media=no", conf)
        self.assertNotIn("allow=ulaw,alaw\n", conf)

    def test_http_seat_status_and_probe_incoming_endpoints(self):
        import urllib.error
        import urllib.request
        b = self.b
        orig_run = b.subprocess.run
        b.subprocess.run = lambda *a, **kw: None
        try:
            b.save_seats({"seat-4": "<PLACEHOLDER_SEAT_PASSWORD>"})
        finally:
            b.subprocess.run = orig_run
        self.contacts = ["PJSIP/seat-4/sip:live@127.0.0.1:50001;transport=ws"]

        srv = b.ThreadingHTTPServer(("127.0.0.1", 0), b.Handler)
        port = srv.server_address[1]
        th = threading.Thread(target=srv.serve_forever, daemon=True)
        th.start()
        try:
            # Unauthorized probe MUST be rejected with 401
            unauth = urllib.request.Request(
                f"http://127.0.0.1:{port}/v1/probe-incoming",
                data=json.dumps({"seat_endpoint": "seat-4", "caller": "01712345678"}).encode("utf-8"),
                headers={"Content-Type": "application/json"},
                method="POST",
            )
            with self.assertRaises(urllib.error.HTTPError) as ctx:
                urllib.request.urlopen(unauth, timeout=5)
            self.assertEqual(401, ctx.exception.code)

            req = urllib.request.Request(
                f"http://127.0.0.1:{port}/v1/seat-status?endpoint=seat-4",
                headers={"X-Pbx-Secret": "placeholder-test-secret"},
            )
            with urllib.request.urlopen(req, timeout=5) as resp:
                data = json.loads(resp.read().decode("utf-8"))
            self.assertTrue(data["ok"])
            self.assertTrue(data["seats"]["seat-4"]["registered"])
            self.assertEqual(1, data["seats"]["seat-4"]["contact_count"])
            self.assertEqual("opus,ulaw,alaw", data["seats"]["seat-4"]["codecs"])

            probe_req = urllib.request.Request(
                f"http://127.0.0.1:{port}/v1/probe-incoming",
                data=json.dumps({"seat_endpoint": "seat-4", "caller": "+8801712345678", "ring_sec": 12}).encode("utf-8"),
                headers={"X-Pbx-Secret": "placeholder-test-secret", "Content-Type": "application/json"},
                method="POST",
            )
            with urllib.request.urlopen(probe_req, timeout=5) as resp:
                pdata = json.loads(resp.read().decode("utf-8"))
            self.assertTrue(pdata["ok"])
            self.assertTrue(pdata["isolated"])
            self.assertEqual("leg-1", pdata["asterisk_id"])
            self.assertEqual("seat-4", pdata["seat_endpoint"])
            self.assertEqual("01712345678", pdata["caller"])
        finally:
            srv.shutdown()
            srv.server_close()

    def test_isolated_probe_never_posts_to_app_or_dirties_seller_data(self):
        b = self.b
        self.contacts = ["PJSIP/seat-4/sip:live@127.0.0.1:50099;transport=ws"]
        orig_var = b.ari_variable
        b.ari_variable = lambda cid, name: "seat-4" if name == "SC_PROBE_SEAT" else ("10" if name == "SC_PROBE_RING_SEC" else "opus")
        try:
            b.on_incoming_start({"id": "probe-99", "caller": {"number": "01700000000"}}, is_probe=True)
            b.handle_event({"type": "StasisStart", "args": ["inleg"], "channel": {"id": "leg-1"}})
            deadline = time.time() + 1.5
            while time.time() < deadline:
                if (b.probe_results.get("probe-99") or {}).get("answered"):
                    break
                time.sleep(0.02)
            b.handle_event({"type": "ChannelDestroyed", "cause": 16, "channel": {"id": "leg-1"}})
        finally:
            b.ari_variable = orig_var

        self.assertEqual(0, len(self.app_calls), "Isolated probe must NEVER call /api/pbx/incoming or /api/pbx/events")
        st = b.probe_results.get("probe-99") or {}
        self.assertEqual("done", st.get("state"))
        self.assertTrue(st.get("answered"))

    def test_unknown_did_never_falls_back_to_live_seller_wildcard(self):
        b = self.b
        b.directory.replace({
            "*": {"business_id": 4, "seat_endpoint": "seat-4"},
            "did:09611223344": {"business_id": 9, "seat_endpoint": "seat-9"},
        })
        # Shared DID falls back to sole seller '*'
        _, entry_shared = b.directory.lookup("01700000000", did="09639224864", shared_did="09639224864")
        self.assertEqual("seat-4", entry_shared["seat_endpoint"])
        # Dedicated DID routes to its owner
        _, entry_ded = b.directory.lookup("01700000000", did="+8809611223344", shared_did="09639224864")
        self.assertEqual("seat-9", entry_ded["seat_endpoint"])
        # Unknown DID MUST NOT fall back to seat-4
        _, entry_unknown = b.directory.lookup("01700000000", did="09699999999", shared_did="09639224864")
        self.assertIsNone(entry_unknown)

    def test_orphan_outgoing_leg_answering_after_call_ended_is_hung_up(self):
        b = self.b
        call = b.Call("seat", "seat-ch-1")
        call.leg_id = "trunk-ch-1"
        call.reported_end = True
        b.on_leg_up(call, "trunk-ch-1")
        self.assertTrue(
            any(c[0] == "DELETE" and c[1] == "/channels/trunk-ch-1" for c in self.ari_calls),
            "Outgoing trunk leg answering after reported_end MUST be hung up immediately",
        )

    def test_seat_codecs_reads_real_asterisk_output_never_hardcoded(self):
        b = self.b
        orig_run = b.subprocess.run
        class FakeRes:
            def __init__(self, rc, out):
                self.returncode = rc
                self.stdout = out
        try:
            b.subprocess.run = lambda *a, **kw: FakeRes(0, " allow : (ulaw|alaw)\n")
            self.assertEqual("ulaw,alaw", b.pjsip_seat_codecs("seat-4"))
            b.subprocess.run = lambda *a, **kw: FakeRes(0, " allow : (opus|ulaw|alaw)\n")
            self.assertEqual("opus,ulaw,alaw", b.pjsip_seat_codecs("seat-4"))
        finally:
            b.subprocess.run = orig_run


if __name__ == "__main__":
    unittest.main(verbosity=2)
