import { t } from '@/lib/i18n';
import { toLocaleDigits } from '@/lib/money';
import { confirmDialog } from '@/lib/confirm';
import { Link, router } from '@inertiajs/react';
import { useState } from 'react';
import { ExternalLink } from 'lucide-react';
import PasswordInput from '@/Components/PasswordInput';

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

// Same direct-link shape as Ads/ConnectHelp.jsx, coloured from the app
// theme (--acc-ink) because --ads-brand only exists inside .adsx-shell.
const Ext = ({ href, children }) => (
    <a href={href} target="_blank" rel="noreferrer"
        style={{ color: 'var(--acc-ink)', fontWeight: 700, textDecoration: 'underline', textUnderlineOffset: 2, display: 'inline-flex', alignItems: 'center', gap: 3 }}>
        <span>{children}</span>
        <ExternalLink size={12} strokeWidth={2.2} aria-hidden="true" />
    </a>
);

// pages_manage_metadata is NOT optional: without it Meta refuses
// /{page}/subscribed_apps, so no message or comment webhook ever flows
// (proved on the first real Page connect, 2026-12-21).
const PERMISSIONS = 'pages_show_list, pages_read_engagement, pages_manage_engagement, pages_manage_metadata, pages_messaging';
const WEBHOOK_FIELDS = 'messages, messaging_postbacks, message_echoes, message_deliveries, message_reads, message_reactions, feed';

function CopyBtn({ label, value }) {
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
    return <button type="button" className="btn" style={{ marginLeft: 6 }} onClick={copy}>{done ? t('Copied') : t(label)}</button>;
}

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
    const isExpired = Boolean(conn?.is_expired || conn?.status === 'expired');
    const isExpiringSoon = Boolean(conn?.is_expiring_soon);
    const broken = conn?.status === 'error' || isExpired;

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
                <PasswordInput className="inp" autoComplete="new-password" value={appSecret} onChange={(e) => setAppSecret(e.target.value)}
                    placeholder={conn?.app_secret_set ? t('Saved - leave blank to keep it') : t('Optional')} />
            </div>
            {conn?.app_secret_set ? <div className="sm mut">{t('App Secret saved')}{conn.app_secret_last4 ? ` (••••${conn.app_secret_last4})` : ''}</div> : null}
        </>
    );

    const connectFlow = (
        <>
            <div className="frow">
                <label className="fl">{t('Page Access Token')}</label>
                <PasswordInput className="inp" autoComplete="new-password" value={token} placeholder="EAAB..."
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

    // Direct Meta pages, one click per step. When the App ID is filled in
    // above the app links open that exact app (and its Messenger Settings);
    // otherwise they open the app list. No Graph API Explorer link: its
    // documented URL parameters are only method/path/version (permissions
    // cannot be prefilled) and its tokens are short-lived, so the System
    // user route below stays the one route.
    const appBase = /^\d+$/.test(appId.trim()) ? `https://developers.facebook.com/apps/${appId.trim()}` : null;
    const appUrl = appBase ? `${appBase}/` : 'https://developers.facebook.com/apps';
    const messengerUrl = appBase ? `${appBase}/messenger/settings/` : 'https://developers.facebook.com/apps';
    const systemUsersUrl = 'https://business.facebook.com/settings/system-users';
    const stepList = { margin: '6px 0 4px', paddingLeft: 20, lineHeight: 1.7 };

    return (
        <div className="card setx-card" style={{ marginBottom: 12 }}>
            <div style={{ display: 'flex', alignItems: 'center', gap: 8, flexWrap: 'wrap' }}>
                <h3 style={{ margin: 0 }}>{t('Connect with Page token')}</h3>
                <span style={{ marginLeft: 'auto', display: 'flex', gap: 8, alignItems: 'center', flexWrap: 'wrap' }}>
                    {checkMsg ? <span style={{ fontSize: 12.5 }}>{checkMsg}</span> : null}
                    <Link href="/help/facebook-setup" className="btn">{t('Setup Guide')}</Link>
                    {conn && !readOnly ? <button type="button" className="btn" onClick={check}>{t('Test connection')}</button> : null}
                    {conn ? (isExpired ? <span className="pill red">{t('Expired — reconnect needed')}</span> : broken ? <span className="pill red">{t('Not working')}</span> : (
                        <>
                            <span className="pill green">{t('Connected')}</span>
                            {isExpiringSoon && <span className="pill amber">{t('Expires soon')}</span>}
                        </>
                    )) : <span className="pill amber">{t('Not connected')}</span>}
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
                        {conn.token_expires_at_label ? ` · ${t('Token expires')}: ${conn.token_expires_at_label}` : ''}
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
                    <div className="b" style={{ marginTop: 18 }}>{t('Your Webhook URL and Verify Token - ready to copy')}</div>
                    <CopyRow label="Webhook URL (Callback URL)" value={webhook.url} />
                    <CopyRow label="Verify Token" value={webhook.verify_token} />
                </>
            )}

            <div className="b" style={{ marginTop: 18 }}>{t('How to get your Page Access Token')}</div>
            <div className="sm mut" style={{ marginBottom: 8 }}>{t("By Facebook's rules a token is required - a link alone cannot connect your Page.")}</div>
            {showHelp && (
                <>
                    <ol style={stepList}>
                        <li className="sm"><Ext href="https://developers.facebook.com/apps/create/">{t('Meta for Developers - Create app')}</Ext> - {t('log in with the Facebook account of your Page, choose Business, give it a name, press Create app.')}</li>
                        <li className="sm"><Ext href={appUrl}>{t('Your app dashboard')}</Ext> - {t('Add product, then Messenger, Set up.')}</li>
                        <li className="sm"><Ext href={systemUsersUrl}>{t('Business Settings, System users')}</Ext> - {t('press Add and create a System user.')}</li>
                        <li className="sm"><Ext href={systemUsersUrl}>{t('System users')}</Ext> - {t('Assign assets: from Pages tick your Page, Full control, Save. Assign assets again: from Apps tick that app, Save.')}</li>
                        <li className="sm">
                            <Ext href={systemUsersUrl}>{t('System users')}</Ext> - {t('Generate new token, pick the app, tick these permissions:')}{' '}
                            <code>{PERMISSIONS}</code>
                            <CopyBtn label="Copy permissions" value={PERMISSIONS} />{' '}
                            {t('If Never expires is offered, pick it, then Generate token.')}
                        </li>
                        <li className="sm">{t('Copy the token, paste it in the Page Access Token box above, press "Find my Page".')}</li>
                        <li className="sm">{t('Check the Page photo and name, press "This is my Page", then connect.')}</li>
                    </ol>
                    <div className="b" style={{ marginTop: 14 }}>{t('Webhook - so messages come in')}</div>
                    <ol style={stepList}>
                        <li className="sm"><Ext href={appUrl}>{t('Your Meta app')}</Ext> - {t('Add product, then Webhooks, Set up.')}</li>
                        <li className="sm">{t('Pick Page, press Subscribe to this object.')}</li>
                        <li className="sm">{t('Copy the Webhook URL and Verify Token above (Copy buttons), paste them there, press Verify and save.')}</li>
                        <li className="sm">{t('Subscribe to these fields - feed is the one that brings comments:')}{' '}<code>{WEBHOOK_FIELDS}</code><CopyBtn label="Copy fields" value={WEBHOOK_FIELDS} /></li>
                        <li className="sm"><Ext href={messengerUrl}>{t('Messenger Settings')}</Ext> - {t('pick your Page.')}</li>
                    </ol>
                </>
            )}
            <div className="flex mt16">
                <button type="button" className="btn" onClick={() => setShowHelp((v) => !v)}>
                    {showHelp ? t('Hide the steps') : t('Show the steps')}
                </button>
            </div>
        </div>
    );
}
