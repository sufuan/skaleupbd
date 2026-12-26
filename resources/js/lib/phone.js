import JsSIP from 'jssip';

/**
 * The browser phone (Call Center engine): one SIP seat per shop, registered
 * from the seat holder's browser over WSS. The app stays in charge of the
 * money and the records - a call only exists after POST /call-center/call/start
 * has created its CallLog row and held the balance; the INVITE carries that
 * row's id + one-time token so the PBX bridge can ask the app for permission
 * before anything reaches the trunk.
 *
 * State is a small observable store; CallPanel (order calls) and PhoneHost
 * (dial pad + incoming popup) both render from it.
 */

const csrf = () => document.querySelector('meta[name="csrf-token"]')?.content || '';

async function api(path, options = {}) {
    const res = await fetch(path, {
        credentials: 'same-origin',
        headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf(), 'X-Requested-With': 'XMLHttpRequest' },
        ...options,
    });
    let body = null;
    try { body = await res.json(); } catch { /* non-JSON */ }
    return { ok: res.ok, status: res.status, body };
}

const idle = () => ({
    ready: false, registered: false, phase: 'idle', direction: null,
    phone: '', name: '', callLogId: null, answeredAt: null, muted: false,
    incomingInfo: null, error: '', lastResult: null, micInfo: null, extension: '',
    // Ringing incoming call known from the app row before the SIP
    // INVITE lands (seat registration dropped while minimized):
    // the popup shows from this alone, Answer queues until the
    // bridge's seat-leg retry INVITE arrives.
    pendingIncoming: null, answerQueued: false,
});

/**
 * The mic's real processing settings are read back into state
 * (micInfo) at every acquisition and shown on the call surfaces -
 * a diagnostic readout only. The constraints themselves stay the
 * plain browser defaults: explicitly requesting echoCancellation /
 * noiseSuppression / autoGainControl made the owner's phone hand
 * back a much quieter, gated track (call 37, 2026-12-03: peak
 * level roughly halved vs the default-behaviour calls), so the
 * explicit request was reverted the same day.
 */
export function micInfoText(info) {
    if (!info) return '';
    const v = (b) => (b === null || b === undefined ? '?' : b ? 'On' : 'Off');
    return `Echo: ${v(info.echo)} · Noise: ${v(info.noise)} · Gain: ${v(info.gain)}`;
}

function reportMicSettings(stream) {
    try {
        const track = stream.getAudioTracks()[0];
        const s = track?.getSettings ? track.getSettings() : {};
        const bool = (v) => (typeof v === 'boolean' ? v : null);
        setState({ micInfo: { echo: bool(s.echoCancellation), noise: bool(s.noiseSuppression), gain: bool(s.autoGainControl) } });
    } catch { /* diagnostics only */ }
}

let state = idle();
let ua = null;
let session = null;
let config = null;
let initPromise = null;
let audioEl = null;
let pollTimer = null;
const listeners = new Set();

function setState(patch) {
    state = { ...state, ...patch };
    listeners.forEach((fn) => fn(state));
}

export function subscribePhone(fn) {
    listeners.add(fn);
    fn(state);
    return () => listeners.delete(fn);
}

export function getPhoneState() { return state; }

export function setPhoneAudio(el) {
    if (el === audioEl) return;
    audioEl = el || null;
    if (el && session) attachRemote(session);
}

// Sessions whose peerconnection already carries our track listeners.
// attachRemote must be idempotent: PhoneHost re-renders every 500ms
// for the call timer, and an inline ref callback re-registered the
// audio element on every render - each time this added another pair
// of listeners AND replaced audioEl.srcObject with a fresh
// MediaStream, so the element restarted loading twice a second and
// the answered incoming call stayed silent (2026-12-16).
const attachedSessions = new WeakSet();

function playRemote(stream) {
    if (!audioEl || !stream) return;
    try {
        const current = audioEl.srcObject;
        const sameTracks = current
            && current.getTracks().length === stream.getTracks().length
            && stream.getTracks().every((tr) => current.getTracks().includes(tr));
        // Never reset srcObject to the same tracks: that restarts
        // the element and can mute a live call. Just keep it playing.
        if (!sameTracks) audioEl.srcObject = stream;
        audioEl.play().catch(() => {});
    } catch { /* autoplay policies */ }
}

function attachRemote(sess) {
    const pc = sess.connection;
    if (!pc) return;
    if (!attachedSessions.has(sess)) {
        attachedSessions.add(sess);
        pc.addEventListener('addstream', (e) => playRemote(e.stream));
        pc.addEventListener('track', (e) => {
            if (e.streams && e.streams[0]) playRemote(e.streams[0]);
            else if (e.track) playRemote(new MediaStream([e.track]));
        });
    }
    // The listeners may be attached after the remote track already
    // arrived (element re-registered mid-call) - play what is there.
    try {
        const tracks = pc.getReceivers().map((r) => r.track).filter((tr) => tr && tr.readyState === 'live');
        if (tracks.length) playRemote(new MediaStream(tracks));
    } catch { /* older engines */ }
}

let keepaliveTimer = null;
function startKeepalive(myUa) {
    if (keepaliveTimer) clearInterval(keepaliveTimer);
    // Belt and braces with the 120s expiry: a REGISTER refresh every
    // 45s keeps mobile NAT/WSS from idling out. Runs in hidden tabs
    // too (owner 2026-12-14: tab open but minimized / other app in
    // front must still receive calls) - the browser throttles hidden
    // timers to about once a minute, still inside the 120s expiry.
    keepaliveTimer = setInterval(() => {
        if (ua !== myUa || session) return;
        try { myUa.register(); } catch { /* reconnect path handles it */ }
    }, 45000);
}

let reconnectTimer = null;
let reconnectDelay = 1000;
let wakeHooked = false;

function scheduleReconnect(forceFreshConfig = false) {
    if (session) return;
    if (reconnectTimer) return;
    // Jitter: many sellers reconnecting after a PBX restart must not
    // stampede the bridge in the same second.
    const delay = reconnectDelay + Math.random() * 1000;
    reconnectDelay = Math.min(reconnectDelay * 2, 30000);
    reconnectTimer = setTimeout(() => {
        reconnectTimer = null;
        reconnectPhone(forceFreshConfig);
    }, delay);
}

/** Tear down a dead UA and build a fresh one (fresh config optional). */
export function reconnectPhone(forceFreshConfig = false) {
    if (session) return Promise.resolve(true);
    const old = ua;
    ua = null;
    initPromise = null;
    if (forceFreshConfig) config = null;
    setState({ registered: false });
    try { old?.stop(); } catch { /* ignore */ }
    return ensurePhone();
}

let lastWakeRegisterAt = 0;
/**
 * Re-register NOW (owner 2026-12-14: push notification arrived but
 * the browser never rang - the seat registration had dropped while
 * the tab was minimized, so the SIP INVITE had nowhere to go).
 * The bridge now retries the seat leg for up to 25s while the
 * caller rings; this is the other half: the moment the tab wakes
 * (visible / focus / push / notification click) the seat must be
 * registered again so a retry INVITE lands. If the UA looks alive
 * but unregistered, rebuild it; if registered, a REGISTER refresh
 * re-asserts the contact Asterisk should ring.
 */
export function wakeRegister(force = false) {
    if (session) return;
    const now = Date.now();
    if (!force && now - lastWakeRegisterAt < 3000) return;
    lastWakeRegisterAt = now;
    if (!ua || !initPromise) { ensurePhone(); return; }
    if (!state.registered) {
        reconnectDelay = 1000;
        if (reconnectTimer) { clearTimeout(reconnectTimer); reconnectTimer = null; }
        reconnectPhone();
        return;
    }
    try { ua.register(); } catch { reconnectPhone(); }
}

let lastFreshRegistrationAt = 0;
/**
 * Force a brand-new UA + registration, never a REGISTER refresh.
 * Owner 2026-12-16: dial pad outgoing perfect, incoming popup
 * rings, tap Answer -> stuck on "Connecting...", no timer, no
 * audio. That label only exists on the queued-answer popup, so
 * the SIP INVITE never landed in the answering tab: the seat
 * contact Asterisk held was stale (WSS died while the tab idled,
 * JsSIP still believed itself registered), and wakeRegister's
 * ua.register() refresh on that dead socket changed nothing -
 * the bridge's seat-leg retries kept INVITE-ing the dead
 * contact until the ring window expired. Rebuilding the UA
 * registers a fresh contact; the next bridge retry (every 3s,
 * 25s window) INVITEs it and the queued answer connects.
 * Throttled so poll + answer tap + watchdog cannot rebuild in a
 * loop; never runs while a session exists.
 */
export function forceFreshRegistration() {
    if (session) return;
    const now = Date.now();
    if (now - lastFreshRegistrationAt < 4000) return;
    lastFreshRegistrationAt = now;
    reconnectDelay = 1000;
    if (reconnectTimer) { clearTimeout(reconnectTimer); reconnectTimer = null; }
    reconnectPhone();
}

function hookWake() {
    if (wakeHooked || typeof document === 'undefined') return;
    wakeHooked = true;
    const wake = () => {
        if (document.visibilityState === 'hidden') return;
        // Opening the browser must show a ringing call at once
        // (owner 2026-12-14), without tapping the notification:
        // poll immediately on wake, not just on the 2s tick.
        pollPendingIncoming();
        if (session) return;
        wakeRegister();
    };
    document.addEventListener('visibilitychange', wake);
    // Unlock WebAudio on first tap so the incoming ringtone can
    // actually sound (AudioContext created without a gesture
    // stays suspended and the call rings silently).
    const unlockAudio = () => { try { ringCtx = ringCtx || new (window.AudioContext || window.webkitAudioContext)(); ringCtx.resume().catch(() => {}); } catch { /* ignore */ } };
    window.addEventListener('pointerdown', unlockAudio);
    window.addEventListener('keydown', unlockAudio);
    window.addEventListener('focus', wake);
    window.addEventListener('pageshow', wake);
    window.addEventListener('online', wake);
    // The service worker messages open tabs on push arrival and on
    // notification click: re-register immediately, even before the
    // tab is fully focused, so the bridge's seat-leg retry finds us.
    try {
        navigator.serviceWorker?.addEventListener('message', (e) => {
            if (e.data?.type === 'sc-wake-register') forceFreshRegistration();
        });
    } catch { /* no SW: visibility/focus hooks still apply */ }
}

let pendingPollTimer = null;
let pendingPollBusy = false;
/**
 * Poll for a ringing incoming call every 2s while the tab is
 * visible. The SIP INVITE alone is not enough: registration drops
 * while minimized, so on reopening the browser the caller may
 * already be ringing with no INVITE in hand. The app row is the
 * truth - show the popup from it, re-register so the bridge's
 * 25s seat-leg retry lands here, and let Answer queue.
 */
export async function pollPendingIncoming() {
    if (pendingPollBusy || typeof document === 'undefined') return;
    if (document.visibilityState === 'hidden') return;
    if (session) {
        if (state.pendingIncoming) setState({ pendingIncoming: null });
        return;
    }
    pendingPollBusy = true;
    try {
        const { ok, status, body } = await api('/call-center/incoming/pending');
        if (status === 401 || status === 403) {
            if (pendingPollTimer) {
                clearInterval(pendingPollTimer);
                pendingPollTimer = null;
            }
            return;
        }
        if (!ok || session) return;
        const call = body?.call || null;
        if (call) {
            const isNew = state.pendingIncoming?.id !== call.id;
            if (isNew) {
                setState({ pendingIncoming: call, answerQueued: false });
                startRingtone(call.phone || '');
                // Fresh contact, not a refresh: if the INVITE had
                // somewhere live to go, this tab would have a
                // session already and never see the pending popup.
                forceFreshRegistration();
            }
        } else if (state.pendingIncoming) {
            // Caller gave up / call ended elsewhere: popup down.
            setState({ pendingIncoming: null, answerQueued: false });
            stopRingtone();
            dropMic();
        }
    } catch { /* next tick retries */ } finally {
        pendingPollBusy = false;
    }
}

function startPendingPoll() {
    if (pendingPollTimer) return;
    pollPendingIncoming();
    pendingPollTimer = setInterval(pollPendingIncoming, 2000);
}

/** Fetch the seat config and register the UA. Safe to call repeatedly;
 *  a failed init is never cached, so the next call retries. */
export function ensurePhone() {
    hookWake();
    if (initPromise) return initPromise;
    initPromise = (async () => {
        try {
            const { ok, status, body } = await api('/call-center/phone-config');
            if (status === 401 || status === 403) {
                setState({ ready: false });
                initPromise = null;
                return false;
            }
            if (!ok || !body?.enabled || !body.config) {
                setState({ ready: false });
                initPromise = null;
                scheduleReconnect();
                return false;
            }
            startPendingPoll();
            config = body.config;
            const socket = new JsSIP.WebSocketInterface(config.wss_url);
            const myUa = new JsSIP.UA({
                sockets: [socket],
                uri: `sip:${config.username}@${config.sip_domain}`,
                password: config.password,
                display_name: config.display_name || config.username,
                register: true,
                // Short expiry: JsSIP re-REGISTERs at half-life (60s),
                // which keeps the WSS socket + NAT mapping alive instead
                // of silently dying during idle (permanent fix,
                // 2026-12-14). A dead registration is also detected
                // within ~2 minutes, not 10.
                register_expires: 120,
                session_timers: false,
                connection_recovery_min_interval: 2,
                connection_recovery_max_interval: 30,
            });
            ua = myUa;
            myUa.on('registered', () => { reconnectDelay = 1000; setState({ registered: true }); startKeepalive(myUa); });
            myUa.on('unregistered', () => { setState({ registered: false }); scheduleReconnect(); });
            myUa.on('disconnected', () => { setState({ registered: false }); scheduleReconnect(); });
            myUa.on('registrationFailed', () => {
                setState({ registered: false });
                // Seat password may have rotated: fresh config, backoff.
                scheduleReconnect(true);
            });
            myUa.on('newRTCSession', (e) => {
                if (e.originator === 'remote') bindIncoming(e.session);
            });
            myUa.start();
            setState({ ready: true, extension: config.username || '' });
            return true;
        } catch {
            setState({ ready: false });
            initPromise = null;
            scheduleReconnect();
            return false;
        }
    })();
    return initPromise;
}

/** Wait until registered, force-reconnecting dead sockets instead of
 *  passively refusing. Resolves true when registered. */
export async function waitRegistered(timeoutMs = 20000) {
    const deadline = Date.now() + timeoutMs;
    let forcedAt = 0;
    while (Date.now() < deadline) {
        if (state.registered && ua) return true;
        if (!ua || !initPromise) await ensurePhone();
        // Socket looks dead (no registration after 4s): rebuild UA.
        if (!state.registered && Date.now() - forcedAt > 4000) {
            forcedAt = Date.now();
            reconnectDelay = 1000;
            if (reconnectTimer) { clearTimeout(reconnectTimer); reconnectTimer = null; }
            await reconnectPhone();
        }
        await new Promise((r) => setTimeout(r, 400));
    }
    return state.registered;
}

let micStream = null;
function dropMic() {
    if (micStream) { try { micStream.getTracks().forEach((t) => t.stop()); } catch { /* ignore */ } micStream = null; }
}

/**
 * Get the microphone FIRST, before any call state exists. JsSIP asks
 * for it internally while creating a session, and when that request
 * hangs or is refused the session sits on "Dialing" forever and no
 * INVITE is ever sent - with nothing on screen to explain it (the
 * owner's phone, 2026-12-02: registered fine, dials produced no
 * INVITE at the PBX at all). A preflight with a hard timeout turns
 * that silent stall into a clear message, and the acquired stream is
 * handed to JsSIP so it never asks twice.
 */
let micGrabPromise = null;
async function grabMic() {
    if (!navigator.mediaDevices?.getUserMedia) throw new Error('This browser cannot use a microphone.');
    // Reuse a live track; a stopped/disabled one (queued answer
    // grabbed it, then a poll dropped it) must never be handed to
    // JsSIP - that answers with a dead mic and the caller hears
    // silence.
    const live = micStream?.getAudioTracks()[0];
    if (live && live.readyState === 'live' && live.enabled) return micStream;
    // One grab at a time: the queued-answer path and the INVITE
    // path can both ask in the same second, and two racing grabs
    // overwrote micStream so the stream actually answered with was
    // not the one tracked (and later stopped).
    if (micGrabPromise) return micGrabPromise;
    micGrabPromise = (async () => {
        const timeout = new Promise((_, reject) => setTimeout(() => reject(new Error('Microphone did not respond.')), 6000));
        // Plain defaults, NOT explicit echo/noise/gain: requesting
        // them explicitly made the owner's phone hand back a much
        // quieter, gated track (see micInfo note above; reverted
        // 2026-12-03, regressed once since - keep it plain).
        micStream = await Promise.race([navigator.mediaDevices.getUserMedia({ audio: true }), timeout]);
        reportMicSettings(micStream);
        return micStream;
    })();
    try { return await micGrabPromise; } finally { micGrabPromise = null; }
}

function bindSession(sess, direction) {
    session = sess;
    // INVITE watchdog (outgoing): a healthy session reaches the PBX in
    // a second or two. If nothing has come back in 10s the INVITE
    // never left the browser - kill the session so finish() closes
    // the row and frees the seat instead of hanging on "Dialing".
    let watchdog = null;
    if (direction === 'out') {
        watchdog = setTimeout(() => { if (session === sess && !state.answeredAt) { try { sess.terminate(); } catch { /* ignore */ } } }, 10000);
    }
    const clearWatch = () => { if (watchdog) { clearTimeout(watchdog); watchdog = null; } };
    sess.on('progress', () => { clearWatch(); if (session === sess) setState({ phase: 'ringing' }); });
    sess.on('confirmed', () => { clearWatch(); attachRemote(sess); if (session === sess) setState({ phase: 'in_call', answeredAt: Date.now() }); });
    sess.on('peerconnection', () => attachRemote(sess));
    const finish = () => {
        clearWatch();
        if (answeringSession === sess) answeringSession = null;
        dropMic();
        if (session !== sess) return;
        session = null;
        stopPoll();
        setState({ phase: 'ended' });
        // Tell the app EVERY time a session ends, answered or not
        // (owner hit this, 2026-12-02): a session that dies before it
        // reaches the PBX produces no bridge event, and an answered
        // call whose other side hung up clears only when the bridge's
        // end event lands - with the push cut, that left the seat
        // "already on a call" for minutes. The endpoint parks the row
        // as ending (seat free at once, no-op for finished rows) and
        // the bridge's end event still settles the money exactly.
        if (state.callLogId) {
            api(`/call-center/call/${state.callLogId}/hangup`, { method: 'POST' })
                .then(() => refreshResult())
                .catch(() => refreshResult());
        } else {
            refreshResult();
        }
    };
    sess.on('ended', () => { stopRingtone(); finish(); });
    sess.on('failed', () => { stopRingtone(); finish(); });
}

// Incoming alert while the tab is minimized / another app is in
// front: a looping ringtone (WebAudio, no asset needed), vibration
// on mobile, and a flashing tab title. The Web Push sent by the
// server is the other half; this covers the already-open tab.
let ringCtx = null;
let ringTimer = null;
let savedTitle = null;
function ringBurst() {
    try {
        ringCtx = ringCtx || new (window.AudioContext || window.webkitAudioContext)();
        if (ringCtx.state === 'suspended') ringCtx.resume().catch(() => {});
        const t = ringCtx.currentTime;
        [0, 0.35].forEach((off) => {
            const osc = ringCtx.createOscillator();
            const gain = ringCtx.createGain();
            osc.frequency.value = 1046;
            gain.gain.setValueAtTime(0.0001, t + off);
            gain.gain.exponentialRampToValueAtTime(0.25, t + off + 0.03);
            gain.gain.exponentialRampToValueAtTime(0.0001, t + off + 0.3);
            osc.connect(gain).connect(ringCtx.destination);
            osc.start(t + off);
            osc.stop(t + off + 0.32);
        });
    } catch { /* autoplay policy: push + vibrate still alert */ }
    try { navigator.vibrate?.([300, 150, 300]); } catch { /* unsupported */ }
}
function startRingtone(phone) {
    stopRingtone();
    if (savedTitle === null) savedTitle = document.title;
    document.title = `Incoming call ${phone} - Scalenow Bd`;
    ringBurst();
    ringTimer = setInterval(ringBurst, 2000);
}
function stopRingtone() {
    if (ringTimer) { clearInterval(ringTimer); ringTimer = null; }
    try { navigator.vibrate?.(0); } catch { /* unsupported */ }
    if (savedTitle !== null) { document.title = savedTitle; savedTitle = null; }
}

function bindIncoming(sess) {
    // Already on a call: refuse busy instead of clobbering the live
    // session state (the bridge then ends the caller as missed).
    if (session) { try { sess.terminate({ status_code: 486, reason_phrase: 'Busy Here' }); } catch { /* ignore */ } return; }
    const phone = sess.remote_identity?.uri?.user || '';
    bindSession(sess, 'in');
    const queued = state.answerQueued;
    setState({ direction: 'in', phone, phase: 'ringing', muted: false, incomingInfo: null, callLogId: state.pendingIncoming?.id || null, pendingIncoming: null, answerQueued: false });
    if (queued) {
        // Owner already tapped Answer on the pending popup before
        // the INVITE landed: connect now, no second tap.
        answerIncoming();
    } else {
        startRingtone(phone);
    }
    api(`/call-center/incoming?phone=${encodeURIComponent(phone)}`)
        .then(({ ok, body }) => { if (ok && session === sess) setState({ incomingInfo: body, name: body?.name || '' }); })
        .catch(() => {});
}

/** Ask the app first (money + record), then place the SIP call. */
export async function dialWithApp({ phone, orderId = null, name = '' }) {
    await ensurePhone();
    // Registration drops on idle WSS / phone sleep: force-reconnect
    // and wait, instead of refusing with "still connecting".
    if (!state.registered) await waitRegistered(20000);
    if (!ua || !state.registered) return { ok: false, message: 'The phone could not connect. Check your internet and try again.' };
    if (session) return { ok: false, message: 'Another call is already running.' };
    try {
        await grabMic();
    } catch {
        return { ok: false, message: 'The microphone is not available. Please allow microphone access for this site, then try again.' };
    }
    const { ok, body } = await api('/call-center/call/start', {
        method: 'POST',
        body: JSON.stringify({ phone, order_id: orderId }),
    });
    if (!ok || !body?.ok) { dropMic(); return { ok: false, message: body?.message || 'The call could not be started.' }; }
    setState({ direction: 'out', phone: body.dest, name, callLogId: body.call_log_id, phase: 'dialing', error: '', lastResult: null, answeredAt: null });
    let sess;
    try {
        sess = ua.call(`sip:${body.dest}@${config.sip_domain}`, {
        mediaConstraints: { audio: true, video: false },
        mediaStream: micStream,
        extraHeaders: [`X-Sc-Call-Id: ${body.call_log_id}`, `X-Sc-Token: ${body.token}`],
        // No STUN: JsSIP holds the INVITE until ICE gathering ends,
        // and an unreachable STUN server (blocked UDP) stalls that
        // indefinitely - the call never leaves the browser. Host
        // candidates alone gather instantly; the PBX is ICE-lite on
        // a public address and latches onto the real media source.
        pcConfig: { iceServers: [] },
        });
    } catch {
        dropMic();
        api(`/call-center/call/${body.call_log_id}/hangup`, { method: 'POST' }).catch(() => {});
        setState({ phase: 'idle', callLogId: null });
        return { ok: false, message: 'The call could not be placed. Please try again.' };
    }
    bindSession(sess, 'out');
    startPoll(body.call_log_id);
    return { ok: true, callLogId: body.call_log_id };
}

function startPoll(callLogId) {
    stopPoll();
    pollTimer = setInterval(async () => {
        const { ok, body } = await api(`/call-center/call/${callLogId}/status`);
        if (ok && body?.done) {
            stopPoll();
            if (session) { try { session.terminate(); } catch { /* already gone */ } }
            setState({ phase: 'ended', lastResult: body });
        }
    }, 2500);
}

function stopPoll() { if (pollTimer) { clearInterval(pollTimer); pollTimer = null; } }

async function refreshResult() {
    const id = state.callLogId;
    if (!id) return;
    const { ok, body } = await api(`/call-center/call/${id}/status`);
    if (ok) setState({ lastResult: body });
}

let answeringSession = null;
export async function answerIncoming() {
    stopRingtone();
    // Answer is a user gesture: unlock the remote-audio element
    // inside it, so autoplay policy can never leave an answered
    // call silent on mobile Chrome.
    try { audioEl?.play().catch(() => {}); } catch { /* no element yet */ }
    if (!session && state.pendingIncoming) {
        // Popup came from the app row, INVITE not here yet: queue
        // the answer, grab the mic now (user gesture), and force
        // re-register so the bridge retry INVITE lands in seconds.
        setState({ answerQueued: true });
        forceFreshRegistration();
        const queuedFor = state.pendingIncoming.id;
        // Still no INVITE after 8s: the contact registered above
        // may have raced the bridge retry, or died again - register
        // fresh once more while the caller is still ringing.
        setTimeout(() => {
            if (!session && state.answerQueued && state.pendingIncoming?.id === queuedFor) {
                forceFreshRegistration();
            }
        }, 8000);
        // Never sit on "Connecting..." forever: if the INVITE
        // does not land within the bridge retry window, release
        // the queued answer so the popup can ring / be declined.
        setTimeout(() => {
            if (!session && state.answerQueued && state.pendingIncoming?.id === queuedFor) {
                setState({ answerQueued: false });
                dropMic();
            }
        }, 26000);
        try { await grabMic(); } catch { setState({ answerQueued: false }); }
        return;
    }
    if (session && state.direction === 'in') {
        // Queued answer + tap answer can both land here; answering
        // one session twice throws inside JsSIP and can leave the
        // SDP answer unsent - connected on screen, silent on wire.
        if (answeringSession === session) return;
        answeringSession = session;
        try {
            await grabMic();
        } catch {
            answeringSession = null;
            try { session.terminate(); } catch { /* ignore */ }
            return;
        }
        if (session !== answeringSession) return;
        // pcConfig iceServers []: same reason as dialWithApp - an
        // unreachable STUN server stalls ICE and the answer never
        // reaches the PBX, so the caller stays unanswered.
        try {
            session.answer({ mediaConstraints: { audio: true, video: false }, mediaStream: micStream, pcConfig: { iceServers: [] } });
        } catch {
            answeringSession = null;
            try { session.terminate(); } catch { /* ignore */ }
            setState({ phase: 'ended', error: 'The call could not connect. Please try again.' });
            return;
        }
        attachRemote(session);
        setState({ phase: 'in_call', answeredAt: Date.now(), muted: false });
    }
}

export function hangupPhone() {
    stopRingtone();
    if (!session && state.pendingIncoming) {
        // Decline before the INVITE landed: kill the caller leg
        // through the app so the bridge stops retrying.
        const pendingId = state.pendingIncoming.id;
        setState({ pendingIncoming: null, answerQueued: false });
        dropMic();
        api(`/call-center/call/${pendingId}/hangup`, { method: 'POST' }).catch(() => {});
        return;
    }
    const id = state.callLogId;
    if (session) { try { session.terminate(); } catch { /* ignore */ } }
    if (id) api(`/call-center/call/${id}/hangup`, { method: 'POST' }).catch(() => {});
    if (!session) setState({ phase: 'ended' });
}

export function toggleMutePhone() {
    if (!session) return;
    if (state.muted) { session.unmute({ audio: true }); setState({ muted: false }); }
    else { session.mute({ audio: true }); setState({ muted: true }); }
}

export function sendDtmfPhone(digit) {
    if (session && state.phase === 'in_call') { try { session.sendDTMF(digit); } catch { /* ignore */ } }
}

export function clearPhoneCall() {
    stopRingtone();
    stopPoll();
    setState({ phase: 'idle', direction: null, phone: '', name: '', callLogId: null, answeredAt: null, muted: false, incomingInfo: null, error: '', lastResult: null, pendingIncoming: null, answerQueued: false });
}
