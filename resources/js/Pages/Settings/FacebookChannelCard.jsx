import { t } from '@/lib/i18n';
import { toLocaleDigits } from '@/lib/money';
import { confirmDialog } from '@/lib/confirm';
import { router } from '@inertiajs/react';
import { useState } from 'react';

/**
 * Facebook Page connect, token-only (the same shape as the Ads account
 * picker): the seller pastes ONLY the token, Meta itself says which
 * Page(s) it belongs to - photo, name, ID, category, followers - and
 * nothing is saved until the seller confirms "this is my Page". The
 * Page token never comes back to the browser; confirming sends only
 * the server-side lookup id. Typing a Page ID by hand stays as a
 * collapsed fallback. Existing settings cards/fields/buttons only -
 * the design does not change.
 */

const csrf = () => document.querySelector('meta[name="csrf-token"]')?.content || '';

function CopyRow({ label, value }) {
    const [done, setDone] = useState(false);
    const copy = async () => {
        try { await navigator.clipboard.writeText(value || ''); }
        catch {
            const el = document.createElement('textarea');
            el.value = value || ''; document.body.appendChild(el); el.select();
            document.execCommand('copy'); el.remove();
        }
        setDone(true); setTimeout(() => setDone(false), 2000);
    };
    return (
        <div className="frow">
            <label className="fl">{t(label)}</label>
            <span style={{ display: 'flex', gap: 8, alignItems: 'center', flexWrap: 'wrap' }}>
                <input className="inp" readOnly value={value || ''} onFocus={(e) => e.target.select()} style={{ flex: 1, minWidth: 220 }} />
                <button type="button" className="btn" onClick={copy}>{done ? t('Copied') : t('Copy')}</button>
            </span>
        </div>
    );
}

function PageLine({ page }) {
    return (
        <span style={{ display: 'flex', gap: 10, alignItems: 'center', flex: 1, minWidth: 0 }}>
            {page.picture_url
                ? <img src={page.picture_url} alt="" width="40" height="40" style={{ borderRadius: '50%', objectFit: 'cover', flexShrink: 0 }} />
                : <span className="conn-ic"><b>{(page.name || 'F')[0]}</b></span>}
            <span style={{ minWidth: 0 }}>
                <span className="b" style={{ display: 'block' }}>{page.name || page.id}</span>
                <span className="sm mut" style={{ display: 'block' }}>
                    {t('Page ID')}: {page.id}
                    {page.category ? ` · ${page.category}` : ''}
                    {page.followers != null ? ` · ${toLocaleDigits(page.followers)} ${t('followers')}` : ''}
                </span>
            </span>
        </span>
    );
}

export default function FacebookChannelCard({ conn, webhook, readOnly = false }) {
    const [token, setToken] = useState('');
    const [finding, setFinding] = useState(false);
    const [err, setErr] = useState('');
    const [found, setFound] = useState(null); // { pages, lookup_id }
    const [picked, setPicked] = useState(null);
    const [busy, setBusy] = useState(false);
    const [manual, setManual] = useState(false);
    const [manualId, setManualId] = useState('');
    const [changing, setChanging] = useState(false);
    const [showHelp, setShowHelp] = useState(!conn); // open until connected
    const [appId, setAppId] = useState(conn?.app_id || '');
    const [appSecret, setAppSecret] = useState('');
    const [checkMsg, setCheckMsg] = useState('');
    const broken = conn?.status === 'error';

    const find = async () => {
        setErr(''); setFound(null); setPicked(null);
        const value = token.trim();
        if (!value) { setErr(t('Paste your Page token first.')); return; }
        if (value.length < 20) { setErr(t('That token looks incomplete. Meta tokens are usually over 100 characters long.')); return; }
        setFinding(true);
        try {
            const res = await fetch('/settings/my-channels/pages', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': csrf(), 'X-Requested-With': 'XMLHttpRequest' },
                body: JSON.stringify({ token: value }),
            });
            const data = await res.json().catch(() => null);
            if (!res.ok || !data?.ok) setErr(data?.error || t('Meta could not be reached. Check the internet connection and try again - nothing was saved.'));
            else {
                setFound(data);
                const usable = (data.pages || []).filter((p) => !p.already_connected);
                if (usable.length === 1) setPicked(usable[0].id);
            }
        } catch { setErr(t('Meta could not be reached. Check the internet connection and try again - nothing was saved.')); }
        setFinding(false);
    };

    const post = (payload, after) => {
        setBusy(true);
        router.post('/settings/my-channels', { channel: 'facebook', app_id: appId.trim(), app_secret: appSecret.trim(), ...payload }, {
            preserveScroll: true,
            onSuccess: () => { setToken(''); setAppSecret(''); setFound(null); setPicked(null); setChanging(false); if (after) after(); },
            onFinish: () => setBusy(false),
        });
    };

    const check = async () => {
        setCheckMsg(t('Checking...'));
        try {
            const res = await fetch('/settings/my-channels/check', { method: 'POST', headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf(), Accept: 'application/json' }, body: JSON.stringify({ channel: 'facebook' }) });
            const j = await res.json();
            setCheckMsg(j.detail || (j.ok ? t('Connected') : t('Not connected')));
            router.reload({ preserveScroll: true });
        } catch { setCheckMsg(t('Check failed - try again')); }
    };
    const disconnect = async () => { if (await confirmDialog(t('Disconnect this channel?'))) router.post('/settings/my-channels/disconnect', { channel: 'facebook' }, { preserveScroll: true }); };

    const appFields = (
        <>
            <div className="b" style={{ marginTop: 16 }}>{t('Meta app details (our team fills this in)')}</div>
            <div className="sm mut" style={{ marginBottom: 8 }}>{t('You do not need to touch this. Our team makes the Meta app for your Page and puts its App ID and App Secret here, so we can be sure every message really came from Meta. The secret is stored encrypted and never shown again.')}</div>
            <div className="frow"><label className="fl">{t('App ID')}</label><input className="inp" value={appId} onChange={(e) => setAppId(e.target.value)} placeholder={t('Optional')} /></div>
            <div className="frow">
                <label className="fl">{t('App Secret')}</label>
                <input className="inp" type="password" autoComplete="new-password" value={appSecret} onChange={(e) => setAppSecret(e.target.value)}
                    placeholder={conn?.app_secret_set ? t('Saved - leave blank to keep it') : t('Optional')} />
            </div>
            {conn?.app_secret_set ? <div className="sm mut">{t('App Secret saved')}{conn.app_secret_last4 ? ` (••••${conn.app_secret_last4})` : ''}</div> : null}
        </>
    );

    const connectFlow = (
        <>
            <div className="frow">
                <label className="fl">{t('Page Access Token')}</label>
                <input className="inp" type="password" autoComplete="new-password" value={token} placeholder="EAAB..."
                    onChange={(e) => { setToken(e.target.value); setFound(null); setPicked(null); setErr(''); }} />
            </div>
            {err ? <div className="sm" style={{ color: 'var(--bad)', marginBottom: 8 }}>{err}</div> : null}
            {!manual && !found && (
                <button type="button" className="btn pri" disabled={finding} onClick={find}>
                    {finding ? t('Asking Meta which Page this is...') : t('Find my Page')}
                </button>
            )}
            {found && (
                <div style={{ marginTop: 8 }}>
                    <div className="sm mut" style={{ marginBottom: 8 }}>
                        {found.pages.length > 1
                            ? t('This token can use these Pages. Pick the Page for this shop - nothing is saved until you confirm.')
                            : t('Meta says this token belongs to this Page. Check the photo and name - nothing is saved until you confirm.')}
                    </div>
                    {found.pages.map((p) => (
                        <div className="conn-row" key={p.id}>
                            <PageLine page={p} />
                            {p.already_connected
                                ? <span className="pill red">{t('Already connected to another shop')}</span>
                                : (
                                    <button type="button" className={`btn ${picked === p.id ? 'pri' : ''}`} onClick={() => setPicked(p.id)}>
                                        {picked === p.id ? t('Picked') : t('This is my Page')}
                                    </button>
                                )}
                        </div>
                    ))}
                    {appFields}
                    <div className="flex mt16">
                        <button type="button" className="btn" onClick={() => { setFound(null); setPicked(null); }}>{t('Use a different token')}</button>
                        <span className="spacer" />
                        <button type="button" className="btn pri" disabled={!picked || busy}
                            onClick={() => post({ external_id: picked, lookup_id: found.lookup_id })}>
                            {busy ? t('Connecting...') : `${t('Yes, connect')} ${found.pages.find((p) => p.id === picked)?.name || ''}`.trim()}
                        </button>
                    </div>
                </div>
            )}
            {!found && (
                <div className="flex mt16">
                    <button type="button" className="btn" onClick={() => setManual((v) => !v)}>
                        {manual ? t('Back to token-only connect') : t('Enter the Page ID myself instead')}
                    </button>
                </div>
            )}
            {manual && !found && (
                <>
                    <div className="frow" style={{ marginTop: 12 }}><label className="fl">{t('Page ID')}</label><input className="inp" value={manualId} onChange={(e) => setManualId(e.target.value)} placeholder="1234567890" /></div>
                    {appFields}
                    <div className="flex mt16"><span className="spacer" />
                        <button type="button" className="btn pri" disabled={busy || !manualId.trim() || !token.trim()}
                            onClick={() => post({ external_id: manualId.trim(), token: token.trim() })}>
                            {busy ? t('Connecting...') : t('Connect')}
                        </button>
                    </div>
                </>
            )}
        </>
    );

    const firstSteps = [
        'You do not need to do any technical work, and you do not need to struggle with Meta at all. Tell our team, and we will make the Meta app for your Facebook Page and connect it for you. That is the normal way - most sellers do exactly that.',
        'The token comes from that Meta app: our team makes it for your Page and gives it to you. It is one long line of letters and numbers, and it works like a key to your Page messages.',
        'If you want to do it yourself, paste only that token in the box above and press "Find my Page". You do not need to know your Page ID.',
    ];
    const moreSteps = [
        'We ask Meta and show the Page photo, name and ID. Check that it is really your Page. If the token can use more than one Page, pick yours.',
        'Press the connect button. Only then is anything saved, and the token is stored encrypted - nobody can see it again.',
        'Our team pastes the Webhook URL and Verify Token below into your Meta app, and fills in the App ID and App Secret. You do not need to touch those.',
        'Send a message to your own Page from another phone to test. If it does not arrive in the Inbox, press "Test connection" here and tell our team what it says.',
        'If a token stops working one day, do not worry and do not delete anything. Our team will give you a new token - paste it here the same way, and everything carries on.',
    ];
    const afterConnect = [
        'Every message a customer sends to your Page, and every comment on your posts, comes to your Inbox here by itself. You do not need to keep Facebook open.',
        'AI reads the message and prepares the reply. Depending on your setting it either waits as a draft for you to check and send, or it replies by itself. You can change that any time in the AI settings, and you can always write the reply yourself.',
        'Price, stock and delivery charge always come from your own shop here, so the AI does not invent a price.',
        'One Meta rule to know: after a customer messages you, we can reply freely for 24 hours. After 24 hours Meta may stop a normal reply until the customer messages again. That is Meta\'s rule for every shop, not a fault in your shop - so answering the same day is best.',
        'Connecting does not change your Page, your posts or your ads. Customers see no difference; you just answer from one place.',
    ];
    const doNot = [
        'Do not share your Page token, Verify Token or App Secret with anyone else - not in a Facebook group, not in a screenshot, not with another shop. Whoever has the token can read your Page messages.',
        'Do not give your Facebook password to anyone for this. We never need your password to connect your Page.',
        'Do not connect another shop\'s Page here, and do not paste a token you found somewhere. If the photo and name are not your Page, stop and tell our team.',
        'Do not press Disconnect to fix a problem. Press "Test connection" first and tell our team what it says - disconnecting stops your messages until it is connected again.',
    ];

    return (
        <div className="card setx-card" style={{ marginBottom: 12 }}>
            <div style={{ display: 'flex', alignItems: 'center', gap: 8, flexWrap: 'wrap' }}>
                <h3 style={{ margin: 0 }}>{t('Connect with Page token')}</h3>
                <span style={{ marginLeft: 'auto', display: 'flex', gap: 8, alignItems: 'center', flexWrap: 'wrap' }}>
                    {checkMsg ? <span style={{ fontSize: 12.5 }}>{checkMsg}</span> : null}
                    {conn && !readOnly ? <button type="button" className="btn" onClick={check}>{t('Test connection')}</button> : null}
                    {conn ? (broken ? <span className="pill red">{t('Not working')}</span> : <span className="pill green">{t('Connected')}</span>) : <span className="pill amber">{t('Not connected')}</span>}
                </span>
            </div>
            <div className="card-sub">{t('Paste only your Page token - we will show your Page from Meta and you confirm it. Messages and comments will come to your Inbox, and AI replies will go out from here.')}</div>

            {conn && (
                <>
                    <div className="conn-row">
                        <PageLine page={{ id: conn.external_id, name: conn.display_name, picture_url: conn.picture_url, category: conn.category, followers: conn.followers }} />
                    </div>
                    {broken && conn.last_error ? <div className="sm" style={{ color: 'var(--bad)', marginBottom: 8 }}>{t('Not working')} - {t('Meta said:')} {conn.last_error}</div> : null}
                    <div className="sm mut" style={{ marginBottom: 8 }}>
                        {conn.token_set ? `${t('Token saved')}${conn.token_last4 ? ` (••••${conn.token_last4})` : ''}` : t('Not saved yet')}
                        {conn.last_checked_at ? ` · ${t('Last checked')} ${conn.last_checked_at}` : ''}
                    </div>
                </>
            )}

            {!readOnly && (!conn || changing ? connectFlow : (
                <>
                    {appFields}
                    <div className="flex mt16" style={{ flexWrap: 'wrap', gap: 8 }}>
                        <button type="button" className="btn" onClick={disconnect}>{t('Disconnect')}</button>
                        <button type="button" className="btn" onClick={() => setChanging(true)}>{broken ? t('Reconnect with a new token') : t('Change Page or token')}</button>
                        <span className="spacer" />
                        <button type="button" className="btn pri" disabled={busy} onClick={() => post({ external_id: conn.external_id })}>{t('Save Changes')}</button>
                    </div>
                </>
            ))}
            {!readOnly && conn && changing && (
                <div className="flex mt16"><button type="button" className="btn" onClick={() => setChanging(false)}>{t('Cancel')}</button></div>
            )}

            {webhook && !readOnly && (
                <>
                    <div className="b" style={{ marginTop: 18 }}>{t('Webhook - for our team')}</div>
                    <div className="sm mut" style={{ marginBottom: 8 }}>{t('Our team pastes these two into your Meta app so your Page messages reach this shop. The Verify Token is only for your shop - do not share it.')}</div>
                    <CopyRow label="Webhook URL (Callback URL)" value={webhook.url} />
                    <CopyRow label="Verify Token" value={webhook.verify_token} />
                </>
            )}

            <div className="b" style={{ marginTop: 18 }}>{t('How this works')}</div>
            <div className="sm mut" style={{ marginBottom: 8 }}>{t('Your Facebook Page and this shop are joined with one key, called a Page token. Once they are joined, Meta sends your Page messages and comments here by itself, and your replies go back to the customer from here.')}</div>
            <ol style={{ margin: '0 0 4px', paddingLeft: 20, lineHeight: 1.7 }}>
                {firstSteps.map((step) => <li key={step} className="sm">{t(step)}</li>)}
            </ol>
            <div className="flex mt16">
                <button type="button" className="btn" onClick={() => setShowHelp((v) => !v)}>
                    {showHelp ? t('Hide the steps') : t('Show the rest - after connecting, and what not to do')}
                </button>
            </div>
            {showHelp && (
                <>
                    <ol start={firstSteps.length + 1} style={{ margin: '10px 0 0', paddingLeft: 20, lineHeight: 1.7 }}>
                        {moreSteps.map((step) => <li key={step} className="sm">{t(step)}</li>)}
                    </ol>
                    <div className="b" style={{ marginTop: 14 }}>{t('What happens after you connect')}</div>
                    <ul style={{ margin: '6px 0 0', paddingLeft: 20, lineHeight: 1.7 }}>
                        {afterConnect.map((step) => <li key={step} className="sm">{t(step)}</li>)}
                    </ul>
                    <div className="b" style={{ marginTop: 14 }}>{t('What you should not do')}</div>
                    <ul style={{ margin: '6px 0 0', paddingLeft: 20, lineHeight: 1.7 }}>
                        {doNot.map((step) => <li key={step} className="sm">{t(step)}</li>)}
                    </ul>
                </>
            )}
        </div>
    );
}
