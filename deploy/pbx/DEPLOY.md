# Call Center engine — deploy runbook

Everything the calling engine needs, in order. App side first (the engine
fails closed without it), then the VPS. All secrets are generated during
the deploy and never travel through chat or git.

## 0. What talks to what

- Seller browser → `wss://pbx.scalenowbd.com:8089/ws` (Asterisk WebRTC) — the seat phone.
- App (cPanel) → `https://pbx.scalenowbd.com/v1/*` (bridge API, `X-Pbx-Secret`).
- Bridge (VPS) → `https://scalenowbd.com/api/pbx/*` (app API, same secret).
- Bridge → Asterisk ARI on `127.0.0.1:8088` (local only).
- Recordings: `/var/lib/asterisk/recordings/<biz>/<date>/<asterisk_id>.wav`, never deleted by the system.

## 1. App settings (platform admin → Settings, or tinker on the server)

- `pbx.bridge_url` = `https://pbx.scalenowbd.com`
- `pbx.bridge_secret` = generate 48 random chars; save the SAME value into the bridge config (step 5). Stored encrypted by the app.
- `pbx.wss_url` = `wss://pbx.scalenowbd.com:8089/ws` (this is the default; set only if different)
- `autocall.rate` = 1.00 (the per-minute rate sellers are charged; platform setting)

## 2. VPS packages

```bash
apt-get update && apt-get install -y python3-pip ffmpeg certbot
pip3 install -r /opt/scalenow-bridge/requirements.txt
ufw allow 8089/tcp   # WebRTC signalling
ufw allow 443/tcp     # bridge API for the app (the cPanel host blocks outbound 8443)
```

## 3. Bridge files

```bash
mkdir -p /opt/scalenow-bridge /etc/scalenow-bridge /var/lib/scalenow-bridge /var/lib/asterisk/recordings
cp deploy/pbx/bridge/scalenow_bridge.py deploy/pbx/bridge/requirements.txt /opt/scalenow-bridge/
cp deploy/pbx/bridge/config.example.json /etc/scalenow-bridge/config.json
chmod 600 /etc/scalenow-bridge/config.json
cp deploy/pbx/bridge/scalenow-bridge.service /etc/systemd/system/
```

Fill `config.json`: `secret` (from step 1), `ari_password` (generate 32
random chars; the same value goes into `ari.conf`, step 4), cert/key
paths (step 4), `trunk_endpoint` — verify against the endpoint name in
`/etc/asterisk/pjsip_trunk.conf` (`asterisk -rx 'pjsip show endpoints'`).

## 4. Asterisk

```bash
mkdir -p /etc/asterisk/certs
certbot certonly --standalone -d pbx.scalenowbd.com   # port 80 must be free during issuance
cp /etc/letsencrypt/live/pbx.scalenowbd.com/fullchain.pem /etc/asterisk/certs/pbx.crt
cp /etc/letsencrypt/live/pbx.scalenowbd.com/privkey.pem /etc/asterisk/certs/pbx.key
chown asterisk:asterisk /etc/asterisk/certs/pbx.key && chmod 640 /etc/asterisk/certs/pbx.key

cp deploy/pbx/asterisk/ari.conf /etc/asterisk/ari.conf          # set the generated password first
# merge deploy/pbx/asterisk/http.conf [general] into /etc/asterisk/http.conf
cp deploy/pbx/asterisk/pjsip_engine.conf /etc/asterisk/
echo '#include pjsip_engine.conf' >> /etc/asterisk/pjsip.conf   # only if not already included
touch /etc/asterisk/pjsip_seats.conf && chown asterisk:asterisk /etc/asterisk/pjsip_seats.conf
cp /etc/asterisk/extensions_trunk.conf /etc/asterisk/extensions_trunk.conf.phase0.bak
cp deploy/pbx/asterisk/extensions_trunk.conf /etc/asterisk/extensions_trunk.conf
chown asterisk:asterisk /etc/asterisk/extensions_trunk.conf && chmod 640 /etc/asterisk/extensions_trunk.conf

python3 deploy/pbx/sounds/generate_sounds.py /usr/share/asterisk/sounds
asterisk -rx 'core reload'
asterisk -rx 'pjsip show transports'   # transport-wss must be listed
```

Cert renewal: after each certbot renewal, re-copy the two files and
`asterisk -rx 'pjsip reload'` + restart the bridge (it uses the same
cert for its API). Add both copies to the renewal deploy hook.

## 5. Start and verify

```bash
systemctl daemon-reload && systemctl enable --now scalenow-bridge
journalctl -u scalenow-bridge -f    # expect: "ARI connected", "bridge API listening on :443"
curl -s -H "X-Pbx-Secret: <secret>" https://pbx.scalenowbd.com/v1/health
asterisk -rx 'pjsip show registrations'   # trunk still Registered
```

Then in the app: PBX Setup for the test shop (number + calling staff
saved) — the seat syncs to the VPS within a minute (`pbx:maintain`) or
immediately on save. Open the dashboard in the seat holder's browser:
the phone button (bottom right) must turn solid (registered). Make the
test calls from DEPLOY's test plan in the goal notes: browser → mobile,
mobile → platform number, auto call with key 1 and key 2.

## 5b. Resilience model (2026-12-02) — read before debugging "calls die in one second"

The shared host's firewall intermittently resets HTTPS connections
FROM the VPS to the app (the bridge's journal shows
`APP /api/pbx/... UNREACHABLE ... Connection reset by peer` while
the site itself is fine for everyone else). The engine no longer
depends on that direction mid-call:

- Seat calls: `CallService::startHuman` returns a signed token
  (PbxToken: base64url claims + HMAC-SHA256 with the bridge secret).
  The bridge verifies it locally (`verify_seat_token`) and burns it
  in its own one-time ledger (`tokens.json`). The old
  `/api/pbx/authorize` question remains only as a fallback.
- Events: the bridge appends every event to a durable outbox
  (`/var/lib/scalenow-bridge/events.jsonl`) BEFORE pushing it live;
  the app also pulls `GET /v1/events?since=` every minute
  (PbxSync, inside `pbx:maintain`) and processes through the same
  claim-first handler, so a cut push delays a record by at most a
  minute and never loses it. Outbox cursor: app setting
  `pbx.events_cursor`.
- Auto calls: `key1_action` / `key2_action` travel in the
  `/v1/auto-call` payload; if the app cannot answer the DTMF event
  push, the bridge acts on them locally and the app applies the
  order-side effects when the dtmf event is pulled.
- Incoming calls: the app pushes a phone → shop directory
  (`POST /v1/directory`, persisted as `directory.json`) on the same
  maintain run; if `/api/pbx/incoming` is unreachable the bridge
  matches locally and reports an `incoming` event, which creates
  the app's row whenever it is processed.

Debug order when a call fails: bridge journal first (look for
`SEAT authorised locally` vs `APP ... UNREACHABLE`), then the
outbox tail, then the app log for `PBX pulled event refused`.

## 6. Rollback

- App: clear `pbx.bridge_url` — every engine path fails closed, pages
  fall back to manual call logging.
- VPS: `systemctl stop scalenow-bridge`; restore
  `extensions_trunk.conf.phase0.bak`; `asterisk -rx 'core reload'`.

## Registration permanence (2026-12-14)
- Browser REGISTER expiry is 120s (refresh ~60s + 45s keepalive), AOR
  qualify_frequency=30 with expiration bounds 60-180s (bridge writes
  these into pjsip_seats.conf on every seat upsert).
- After updating the bridge on the VPS, re-push seats once (any seat
  upsert rewrites the whole file) or restart scalenow-bridge and let
  the next phone-config request self-heal the sync.
- Verify: asterisk -rx 'pjsip show aor seat-4' shows qualify + a
  registered contact while the seller tab is open.
