import { useState } from 'react';
import { router } from '@inertiajs/react';
import { AlertTriangle } from 'lucide-react';
import { t } from '@/lib/i18n';
import { confirmDialog } from '@/lib/confirm';

const csrf = () => document.querySelector('meta[name="csrf-token"]')?.content || '';

/**
 * Seller Facebook Page (Messenger) self-connect card via Zernio.
 * Rendered ONLY when the platform admin has enabled Zernio self-connect for
 * this shop (or when an existing Zernio connection/reconnect notice exists).
 * Uses strictly existing Settings card/button/pill classes — zero redesign.
 */
export default function ZernioMessengerCard({ zernio = null, readOnly = false }) {
    const [busy, setBusy] = useState(false);
    const [err, setErr] = useState('');

    if (!zernio || (!zernio.enabled && !zernio.connection)) {
        return null;
    }

    const conn = zernio.connection;
    const isConnected = !!conn?.is_connected;
    const needsReconnect = !!conn?.needs_reconnect;
    const blocked = !!zernio.billing_blocked || (!!zernio.cap_reached && !isConnected);

    const startConnect = async () => {
        if (busy || readOnly || !zernio.enabled) return;
        setBusy(true);
        setErr('');
        try {
            const res = await fetch('/settings/zernio/connect', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    Accept: 'application/json',
                    'X-CSRF-TOKEN': csrf(),
                },
                body: JSON.stringify({}),
            });
            const data = await res.json().catch(() => ({}));
            if (!res.ok || !data.auth_url) {
                setErr(data.error || t('Could not start Facebook Page connection. Please try again.'));
                setBusy(false);
                return;
            }
            window.location.href = data.auth_url;
        } catch {
            setErr(t('Network error while connecting Facebook Page. Please try again.'));
            setBusy(false);
        }
    };

    const disconnect = async () => {
        if (busy || readOnly) return;
        const ok = await confirmDialog({
            title: t('Disconnect Facebook Page?'),
            message: t('Messenger replies through this connection will pause. You can reconnect within 7 days before the remote account is removed.'),
            confirmText: t('Disconnect'),
            danger: true,
        });
        if (!ok) return;
        setBusy(true);
        router.post('/settings/zernio/disconnect', { connection_id: conn?.id }, {
            preserveScroll: true,
            onFinish: () => setBusy(false),
        });
    };

    return (
        <div className="card setx-card">
            <div style={{ display: 'flex', alignItems: 'center', justifyContent: 'space-between', gap: 10, flexWrap: 'wrap' }}>
                <h3 style={{ margin: 0 }}>{t('Facebook Page (Messenger)')}</h3>
                {isConnected ? (
                    <span className="pill green">{t('Connected')}</span>
                ) : needsReconnect ? (
                    <span className="pill amber">{t('Reconnect required')}</span>
                ) : conn ? (
                    <span className="pill">{t('Disconnected')}</span>
                ) : (
                    <span className="pill">{t('Not connected')}</span>
                )}
            </div>

            {needsReconnect && (
                <div className="msg-window-bar" role="status" style={{ marginTop: 12 }}>
                    <AlertTriangle size={15} aria-hidden="true" style={{ flexShrink: 0 }} />
                    <span>
                        {t('Your Facebook Page Messenger connection expired or was disconnected. Please reconnect to resume replies.')}
                        {conn?.last_error ? ` (${conn.last_error})` : ''}
                    </span>
                </div>
            )}

            {conn && (
                <div style={{ display: 'flex', gap: 10, alignItems: 'center', marginTop: 12 }}>
                    {conn.picture_url ? (
                        <img
                            src={conn.picture_url}
                            alt=""
                            width="40"
                            height="40"
                            style={{ borderRadius: '50%', objectFit: 'cover', flexShrink: 0 }}
                        />
                    ) : (
                        <span className="conn-ic"><b>{(conn.display_name || 'F')[0]}</b></span>
                    )}
                    <div style={{ minWidth: 0 }}>
                        <div className="b">{conn.display_name || t('Facebook Page')}</div>
                        <div className="sm mut">
                            {conn.page_id ? `${t('Page ID')}: ${conn.page_id}` : ''}
                            {conn.delete_after_at ? ` · ${t('Scheduled removal after 7-day grace window')}` : ''}
                        </div>
                    </div>
                </div>
            )}

            {!isConnected && zernio.notice_bn && (
                <div className="sm" style={{ marginTop: 12, padding: '10px 12px', border: '1px solid var(--line)', borderRadius: 8 }}>
                    {zernio.notice_bn}
                </div>
            )}

            {zernio.billing_blocked && (
                <div className="sm" style={{ marginTop: 10, color: 'var(--bad)' }}>
                    {t('Messenger connection is temporarily paused by the platform. Please contact support.')}
                </div>
            )}
            {!zernio.billing_blocked && zernio.cap_reached && !isConnected && (
                <div className="sm" style={{ marginTop: 10, color: 'var(--bad)' }}>
                    {t('Platform Messenger account limit has been reached. Please contact support.')}
                </div>
            )}
            {err && (
                <div className="sm" style={{ marginTop: 10, color: 'var(--bad)' }}>{err}</div>
            )}

            <div className="flex mt16" style={{ gap: 8, alignItems: 'center' }}>
                {isConnected && (
                    <button type="button" className="btn" disabled={busy || readOnly} onClick={disconnect}>
                        {t('Disconnect')}
                    </button>
                )}
                <span className="spacer" />
                {zernio.enabled && !isConnected && (
                    <button
                        type="button"
                        className="btn pri"
                        disabled={busy || readOnly || blocked}
                        onClick={startConnect}
                    >
                        {busy
                            ? t('Redirecting...')
                            : (needsReconnect || conn ? t('Reconnect Facebook Page') : t('Connect Facebook Page'))}
                    </button>
                )}
            </div>
        </div>
    );
}
