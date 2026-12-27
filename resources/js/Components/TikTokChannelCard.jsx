import React, { useEffect, useState } from 'react';
import { Link, router } from '@inertiajs/react';
import { t } from '@/lib/i18n';
import { confirmDialog } from '@/lib/confirm';

const csrf = () => document.querySelector('meta[name="csrf-token"]')?.content || '';

/**
 * Steps 4 & 5: Clean seller TikTok channel card (Settings > API Connection > Messaging Channels).
 * Strictly zero internal transport names and zero clutter; reuses existing Settings card/pill/btn classes.
 */
export default function TikTokChannelCard({ tiktok = null, readOnly = false }) {
    const [busy, setBusy] = useState(false);
    const [err, setErr] = useState('');
    const [autoReply, setAutoReply] = useState(Boolean(tiktok?.comment_auto_reply));

    useEffect(() => {
        setAutoReply(Boolean(tiktok?.comment_auto_reply));
    }, [tiktok?.comment_auto_reply]);

    if (!tiktok || (!tiktok.enabled && !tiktok.connection && !tiktok.connect_enabled)) {
        return null;
    }

    const conn = tiktok.connection;
    const isExpired = Boolean(conn?.is_expired);
    const isExpiringSoon = Boolean(conn?.is_expiring_soon);
    const isConnected = Boolean(conn?.is_connected) && !isExpired;
    const needsReconnect = Boolean(conn?.needs_reconnect) || isExpired;
    const connectEnabled = Boolean(tiktok?.connect_enabled || tiktok?.enabled);
    const blocked = Boolean(tiktok?.billing_blocked) || (Boolean(tiktok?.cap_reached) && !isConnected);

    const startConnect = async () => {
        if (busy || readOnly || !connectEnabled || blocked) return;
        setBusy(true);
        setErr('');
        try {
            const res = await fetch('/settings/channels/tiktok/connect', {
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
                setErr(data.error || t('Could not start TikTok connection. Please try again.'));
                setBusy(false);
                return;
            }
            window.location.href = data.auth_url;
        } catch {
            setErr(t('Network error while connecting TikTok. Please try again.'));
            setBusy(false);
        }
    };

    const toggleAutoReply = () => {
        if (busy || readOnly) return;
        const next = !autoReply;
        setAutoReply(next);
        router.post('/settings/channels/tiktok/preferences', {
            tiktok_comment_auto_reply: next,
        }, { preserveScroll: true });
    };

    const disconnect = async () => {
        if (busy || readOnly) return;
        const ok = await confirmDialog({
            title: t('Disconnect TikTok account?'),
            message: t('TikTok DM and comment replies will pause for this shop.'),
            confirmText: t('Disconnect'),
            danger: true,
        });
        if (!ok) return;
        setBusy(true);
        router.post('/settings/channels/tiktok/disconnect', {}, {
            preserveScroll: true,
            onFinish: () => setBusy(false),
        });
    };

    return (
        <div id="seller-tiktok-channel-card" className="card setx-card" data-testid="seller-tiktok-channel-card">
            <div style={{ display: 'flex', alignItems: 'center', justifyContent: 'space-between', gap: 10, flexWrap: 'wrap' }}>
                <h3 style={{ margin: 0 }}>{t('TikTok (DM & Comments)')}</h3>
                <div style={{ display: 'flex', alignItems: 'center', gap: 8, flexWrap: 'wrap' }}>
                    <Link href="/help/tiktok-setup" className="btn">{t('Setup Guide')}</Link>
                    {isExpired ? (
                        <span className="pill red">{t('Expired — reconnect needed')}</span>
                    ) : isConnected ? (
                        <>
                            <span className="pill green">{t('Connected')}</span>
                            {isExpiringSoon && <span className="pill amber">{t('Expires soon')}</span>}
                        </>
                    ) : conn ? (
                        <span className="pill">{t('Disconnected')}</span>
                    ) : (
                        <span className="pill">{t('Not connected')}</span>
                    )}
                </div>
            </div>

            {isExpired && (
                <div className="sm" role="alert" style={{ color: 'var(--bad)', marginTop: 10 }}>
                    {t('Your TikTok connection token has expired. Please reconnect your TikTok account to resume replies.')}
                    {conn?.token_expires_at_label ? ` (${t('Token expired')}: ${conn.token_expires_at_label})` : ''}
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
                        <span className="conn-ic"><b>{(conn.display_name || 'T')[0]}</b></span>
                    )}
                    <div style={{ minWidth: 0 }}>
                        <div className="b">{conn.display_name || t('TikTok Account')}</div>
                        <div className="sm mut">
                            {conn.username ? `@${conn.username}` : ''}
                            {conn.token_expires_at_label ? `${conn.username ? ' · ' : ''}${t('Token expires')}: ${conn.token_expires_at_label}` : ''}
                        </div>
                    </div>
                </div>
            )}

            {!isConnected && !connectEnabled && (
                <div
                    className="sm mut"
                    style={{ marginTop: 12, padding: '10px 12px', border: '1px solid var(--line)', borderRadius: 8 }}
                    data-testid="tiktok-connect-disabled-note"
                >
                    {t('1-click TikTok connect is currently disabled for your shop. Ask Platform Admin to enable 1-click connect access.')}
                </div>
            )}

            {tiktok.billing_blocked && (
                <div className="sm" style={{ marginTop: 10, color: 'var(--bad)' }}>
                    {t('TikTok connection is temporarily paused by the platform. Please contact support.')}
                </div>
            )}
            {!tiktok.billing_blocked && tiktok.cap_reached && !isConnected && (
                <div className="sm" style={{ marginTop: 10, color: 'var(--bad)' }}>
                    {t('Platform connected account limit has been reached. Please contact support.')}
                </div>
            )}
            {err && (
                <div className="sm" style={{ marginTop: 10, color: 'var(--bad)' }} data-testid="tiktok-connect-error">
                    {err}
                </div>
            )}

            <div className="flex mt16" style={{ gap: 8, alignItems: 'center', flexWrap: 'wrap' }}>
                <label className="sm" style={{ display: 'inline-flex', alignItems: 'center', gap: 6, cursor: readOnly ? 'default' : 'pointer' }}>
                    <input
                        type="checkbox"
                        checked={autoReply}
                        disabled={readOnly || busy}
                        onChange={toggleAutoReply}
                    />
                    <span>{t('Auto-reply to TikTok comments')}</span>
                </label>
                <span className="spacer" />
                {!isConnected && !readOnly && (
                    <button
                        type="button"
                        className="btn pri"
                        disabled={busy || !connectEnabled || blocked}
                        onClick={startConnect}
                        data-testid="seller-connect-tiktok-btn"
                    >
                        {busy
                            ? t('Redirecting...')
                            : (needsReconnect || conn ? t('Reconnect TikTok') : t('Connect TikTok'))}
                    </button>
                )}
                {isConnected && !readOnly && (
                    <button type="button" className="btn" disabled={busy} onClick={disconnect} data-testid="seller-disconnect-tiktok-btn">
                        {t('Disconnect')}
                    </button>
                )}
            </div>
        </div>
    );
}
