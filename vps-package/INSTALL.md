# Scalenow Bd — VPS PBX Package Installation, Proof & Rollback Guide (Task 1)

Target VPS: `pbx.scalenowbd.com` (`Ubuntu 24.04`, `Asterisk 20.6.0`, `systemd: scalenow-bridge`)
Zero secrets are stored in this package. All real credentials already on `/etc/scalenow-bridge/config.json`, `/etc/asterisk/ari.conf`, `/etc/asterisk/pjsip_trunk.conf`, and `/etc/asterisk/pjsip_seats.conf` remain untouched on the VPS.

---

## 1. Pre-Install Safety Backup (Mandatory — Run First on VPS)

```bash
TS=$(date +%Y%m%d-%H%M%S)
mkdir -p /root/pbx-backups/$TS

cp -a /opt/scalenow-bridge/scalenow_bridge.py /root/pbx-backups/$TS/scalenow_bridge.py.bak
cp -a /etc/asterisk/extensions_trunk.conf /root/pbx-backups/$TS/extensions_trunk.conf.bak
cp -a /etc/asterisk/pjsip_seats.conf /root/pbx-backups/$TS/pjsip_seats.conf.bak
cp -a /etc/scalenow-bridge/config.json /root/pbx-backups/$TS/config.json.bak

ls -la /root/pbx-backups/$TS
```

Check that no live call is currently bridged before restarting:

```bash
asterisk -rx "core show channels concise"
```

---

## 2. Run the Automated Bridge Proof Suite on the VPS Before Activating

Copy `vps-package/` to `/tmp/vps-package` on the VPS, then run the self-contained incoming concurrency & stale-contact test suite:

```bash
python3 /tmp/vps-package/test_bridge_incoming.py
```

Expected output: `Ran 4 tests ... OK`. If any test fails, STOP and do not install.

---

## 3. Install ONLY the Updated Bridge & Dialplan (2 Files Only)

> **STRICT GUARDRAIL — DO NOT TOUCH OR OVERWRITE ANY OTHER FILE ON THE LIVE VPS:**
> - **NEVER overwrite** `/etc/asterisk/pjsip.conf`, `/etc/asterisk/pjsip_trunk.conf`, `/etc/asterisk/pjsip_engine.conf`, `/etc/asterisk/pjsip_seats.conf`, `/etc/asterisk/ari.conf`, `/etc/asterisk/http.conf`, `/etc/asterisk/certs/*`, `/etc/scalenow-bridge/config.json`, or `/var/lib/scalenow-bridge/*`.
> - The other template files in `vps-package/` (`pjsip_engine.conf`, `http.conf`, `ari.conf`, `config.example.json`, `scalenow-bridge.service`) are reference templates for disaster recovery only — **do not copy them over the live VPS**.
> - On the live VPS, copy **ONLY** the 2 files below:

```bash
# 1. Install full updated bridge
install -o root -g root -m 0755 /tmp/vps-package/bridge/scalenow_bridge.py /opt/scalenow-bridge/scalenow_bridge.py

# 2. Install updated dialplan (ONLY explicit 09639224864 / 8809639224864 / +8809639224864 + local [scalenow-probe])
install -o asterisk -g asterisk -m 0640 /tmp/vps-package/asterisk/extensions_trunk.conf /etc/asterisk/extensions_trunk.conf

# 3. Reload Asterisk dialplan (zero downtime, keeps trunk registration and seat-4 intact)
asterisk -rx "dialplan reload"

# 4. Restart scalenow-bridge
systemctl restart scalenow-bridge
sleep 2
systemctl status scalenow-bridge --no-pager
```

---

## 4. Server-Side Verification (Before Any Human SIM Test)

### 4.1 Verify Asterisk Trunk, Dialplan & Seat Codecs

```bash
# Trunk must still show Registered:
asterisk -rx "pjsip show registrations"

# Dialplan must show 09639224864 in [from-trunk] and hold in [scalenow-probe]:
asterisk -rx "dialplan show from-trunk"
asterisk -rx "dialplan show scalenow-probe"

# Seat-4 codec check — MUST show (opus|ulaw|alaw), NEVER G.711-only:
asterisk -rx "pjsip show endpoint seat-4" | grep -E "allow|direct_media|webrtc"
asterisk -rx "pjsip show aor seat-4"

# Optional cleanup of leftover junk seats seat-0 / seat-1 if still present:
# Only seat-4 (Sitara) should remain for active shops.
```

### 4.2 Verify Bridge Health & Live Seat Registration API

Read the existing secret from `/etc/scalenow-bridge/config.json` in a shell variable (never print it):

```bash
SECRET=$(python3 -c 'import json; print(json.load(open("/etc/scalenow-bridge/config.json"))["secret"])')

curl -sk -H "X-Pbx-Secret: $SECRET" https://127.0.0.1/v1/health
echo ""
curl -sk -H "X-Pbx-Secret: $SECRET" "https://127.0.0.1/v1/seat-status?endpoint=seat-4"
echo ""
unset SECRET
```

Expected:
- `/v1/health`: `{"ok": true, "ari": true, "disk": {"pct": ...}}`
- `/v1/seat-status`: `"codecs": "opus,ulaw,alaw"`, and once the seller/admin browser opens `/orders` or `/dashboard`, `"registered": true, "contact_count": 1` (or more).

### 4.3 Run Automated End-to-End Server-Originated Incoming Probe (Zero SIM Cost)

From the **Laravel app server** (after pulling the Laravel commit), run:

```bash
# Step A: Passive readiness + routing + directory + live seat AOR contact check
php artisan pbx:prove-incoming --business=4 --phone=01700000000

# Step B: Live server-originated incoming call probe (rings browser via WSS, plays "Hello World" on answer, 0 trunk cost)
php artisan pbx:prove-incoming --business=4 --phone=01700000000 --probe --ring=20
```

Watch the VPS journal in parallel during `--probe`:

```bash
journalctl -u scalenow-bridge -f
```

Expected journal lines during `--probe` (**100% isolated**: creates **zero** `CallLog`, **zero** `MissedCallback`, **zero** Web Push, and **zero** recordings in Sitara Fashion's shop):
1. `PROBE incoming originated ... seat seat-4 caller 01700000000`
2. `PROBE incoming start ... seat seat-4`
3. `INCOMING seat leg ringing ... PJSIP/seat-4/sip:...`
4. If answered in browser:
   - Browser hears `"Hello World"` immediately, timer starts at `0:00` -> `0:01` **only after Answer**.
   - Journal logs: `PROBE ANSWERED ... leg ... leg_read opus`
   - `GET /v1/probe-status?id=<asterisk_id>` reports `state=done, answered=true` with **0** rows written to the seller's database.
5. If left unanswered / browser closed:
   - Journal logs: `PROBE ended ... answered False ... cause no_answer` with **0** rows written to the seller's database.

---

## 5. Exact Owner SIM Retest Script (Run Only After Section 4 Passes)

> **Important Note Before SIM Test**: Because the `/call-center/*` pages are currently waiting for the AI Studio frontend redesign (`CallCenterShell` has incomplete SIP incoming bar state, Section 10 Gap #2), run the SIM retest while sitting on **`/orders`** or **`/dashboard`**, where the full `PhoneHost` global phone bar is active.

1. **Test A — Open Tab (Ring, Answer, Timer, Two-Way Audio, Zero Pre-Answer Charge)**:
   - Log in as the seat holder for Business 4 (or Platform Admin in View-As Business 4) and open `https://scalenowbd.com/orders`.
   - Click the green floating phone button bottom-right and confirm it says **`Ready to receive · Extension seat-4`**.
   - Dial `09639224864` from your mobile SIM and **let it ring for 8 seconds without clicking Answer yet**:
     - Confirm your mobile hears normal ringback (NOT answered yet, mobile call timer has NOT started).
     - Confirm the browser bottom bar shows `Incoming PBX Call`, caller number `01XXXXXXXXX`, and timer fixed at **`0:00`**.
   - Now tap **Answer** in the browser:
     - Confirm timer starts counting `0:01, 0:02...` **only now**.
     - Speak from mobile -> confirm clear audio in browser speaker/headset.
     - Speak into browser mic -> confirm clear audio on mobile SIM.
   - Hang up after ~10 seconds. Confirm shop call balance did **not** decrease (incoming is free) and recording appears on the call record.

2. **Test B — Minimized / Idle Tab (Stale Socket Recovery — Previously Stuck on "Connecting...")**:
   - Keep `https://scalenowbd.com/orders` open, minimize the browser (or switch to another app for 2–3 minutes).
   - Dial `09639224864` from your mobile SIM.
   - Confirm Web Push notification arrives. Tap the notification (or bring the browser back to front).
   - Tap **Answer**:
     - Confirm it connects within 1–3 seconds (does **NOT** hang on `"Connecting..."`), timer counts from `0:01`, and two-way audio works.

3. **Test C — Browser Completely Closed (Missed Call & Zero Caller Charge)**:
   - Close all `scalenowbd.com` browser tabs completely.
   - Dial `09639224864` from your mobile SIM, let it ring ~15 seconds, then hang up from the SIM (or wait 30s for auto-timeout).
   - Confirm your mobile SIM was **NOT** answered and **0 Tk** was cut from your SIM balance.
   - Re-open `https://scalenowbd.com/call-center/missed` and confirm the caller number appears in **Missed Calls**.

---

## 6. Instant Rollback (Under 30 Seconds)

If anything unexpected happens on the VPS:

```bash
# Find the backup timestamp created in Step 1:
LATEST_BAK=$(ls -1dt /root/pbx-backups/* | head -n1)
echo "Restoring from $LATEST_BAK"

cp -a "$LATEST_BAK/scalenow_bridge.py.bak" /opt/scalenow-bridge/scalenow_bridge.py
cp -a "$LATEST_BAK/extensions_trunk.conf.bak" /etc/asterisk/extensions_trunk.conf
chown asterisk:asterisk /etc/asterisk/extensions_trunk.conf && chmod 640 /etc/asterisk/extensions_trunk.conf

asterisk -rx "dialplan reload"
systemctl restart scalenow-bridge
systemctl status scalenow-bridge --no-pager
```
