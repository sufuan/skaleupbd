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
    incomingInfo: null, error: '', lastResult: null,
});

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
    audioEl = el;
    if (el && session) attachRemote(session);
}

function attachRemote(sess) {
    if (!audioEl) return;
    const pc = sess.connection;
    if (!pc) return;
    const play = (stream) => { try { audioEl.srcObject = stream; audioEl.play().catch(() => {}); } catch { /* autoplay policies */ } };
    pc.addEventListener('addstream', (e) => play(e.stream));
    pc.addEventListener('track', (e) => { if (e.streams && e.streams[0]) play(e.streams[0]); });
}

/** Fetch the seat config once and register the UA. Safe to call repeatedly. */
export function ensurePhone() {
    if (initPromise) return initPromise;
    initPromise = (async () => {
        const { ok, body } = await api('/call-center/phone-config');
        if (!ok || !body?.enabled || !body.config) { setState({ ready: false }); return false; }
        config = body.config;
        try {
            const socket = new JsSIP.WebSocketInterface(config.wss_url);
            ua = new JsSIP.UA({
                sockets: [socket],
                uri: `sip:${config.username}@${config.sip_domain}`,
                password: config.password,
                display_name: config.display_name || config.username,
                register: true,
                register_expires: 600,
                session_timers: false,
            });
            ua.on('registered', () => setState({ registered: true }));
            ua.on('unregistered', () => setState({ registered: false }));
            ua.on('registrationFailed', () => setState({ registered: false }));
            ua.on('newRTCSession', (e) => {
                if (e.originator === 'remote') bindIncoming(e.session);
            });
            ua.start();
            setState({ ready: true });
            return true;
        } catch {
            setState({ ready: false });
            return false;
        }
    })();
    return initPromise;
}

function bindSession(sess, direction) {
    session = sess;
    sess.on('progress', () => { if (session === sess) setState({ phase: 'ringing' }); });
    sess.on('confirmed', () => { if (session === sess) setState({ phase: 'in_call', answeredAt: Date.now() }); });
    sess.on('peerconnection', () => attachRemote(sess));
    const finish = () => {
        if (session !== sess) return;
        session = null;
        stopPoll();
        setState({ phase: 'ended' });
        // A session that dies before it ever reached the PBX (browser
        // media/transport failure) produces no bridge event, so nothing
        // would ever close its CallLog row: the hold would sit and the
        // next dial would be refused as "already on a call" until the
        // server reaper noticed (owner hit exactly this, 2026-12-02).
        // Close it from here - the endpoint finalises rows that never
        // bound an Asterisk channel and is a no-op for finished rows.
        if (!state.answeredAt && state.callLogId) {
            api(`/call-center/call/${state.callLogId}/hangup`, { method: 'POST' })
                .then(() => refreshResult())
                .catch(() => refreshResult());
        } else {
            refreshResult();
        }
    };
    sess.on('ended', finish);
    sess.on('failed', finish);
}

function bindIncoming(sess) {
    const phone = sess.remote_identity?.uri?.user || '';
    bindSession(sess, 'in');
    setState({ direction: 'in', phone, phase: 'ringing', incomingInfo: null, callLogId: null });
    api(`/call-center/incoming?phone=${encodeURIComponent(phone)}`)
        .then(({ ok, body }) => { if (ok && session === sess) setState({ incomingInfo: body, name: body?.name || '' }); })
        .catch(() => {});
}

/** Ask the app first (money + record), then place the SIP call. */
export async function dialWithApp({ phone, orderId = null, name = '' }) {
    const ready = await ensurePhone();
    if (!ready || !ua) return { ok: false, message: 'The browser phone is not ready.' };
    if (!state.registered) return { ok: false, message: 'The phone is still connecting. Please wait a few seconds and try again.' };
    if (session) return { ok: false, message: 'Another call is already running.' };
    const { ok, body } = await api('/call-center/call/start', {
        method: 'POST',
        body: JSON.stringify({ phone, order_id: orderId }),
    });
    if (!ok || !body?.ok) return { ok: false, message: body?.message || 'The call could not be started.' };
    setState({ direction: 'out', phone: body.dest, name, callLogId: body.call_log_id, phase: 'dialing', error: '', lastResult: null, answeredAt: null });
    const sess = ua.call(`sip:${body.dest}@${config.sip_domain}`, {
        mediaConstraints: { audio: true, video: false },
        extraHeaders: [`X-Sc-Call-Id: ${body.call_log_id}`, `X-Sc-Token: ${body.token}`],
        pcConfig: config.stun ? { iceServers: [{ urls: config.stun }] } : undefined,
    });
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

export function answerIncoming() {
    if (session && state.direction === 'in') {
        session.answer({ mediaConstraints: { audio: true, video: false } });
        setState({ phase: 'in_call', answeredAt: Date.now() });
    }
}

export function hangupPhone() {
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
    stopPoll();
    setState({ phase: 'idle', direction: null, phone: '', name: '', callLogId: null, answeredAt: null, muted: false, incomingInfo: null, error: '', lastResult: null });
}
