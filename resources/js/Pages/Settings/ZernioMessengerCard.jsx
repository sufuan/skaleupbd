import { useState } from 'react';
import { Link, router, usePage } from '@inertiajs/react';
import { AlertTriangle } from 'lucide-react';
import { t } from '@/lib/i18n';
import { confirmDialog } from '@/lib/confirm';

const csrf = () => document.querySelector('meta[name="csrf-token"]')?.content || '';

const FALLBACK_NOTICE_BN = 'পরবর্তী ধাপে Facebook-এর অনুমতির পর্দায় অ্যাপের নাম হিসেবে "Marketing Connector" দেখাবে — এতে চিন্তার কিছু নেই, এটি আমাদের অনুমোদিত মেসেঞ্জার সংযোগ মাধ্যম। সেখান থেকে আপনার দোকানের Facebook Page নির্বাচন করুন। আমরা কখনোই আপনার বিজ্ঞাপন বা Ads চালানোর কোনো অনুমতি চাই না — শুধু Messenger মেসেজের অনুমতি নেওয়া হয়।';
const FALLBACK_NOTICE_EN = "On the next screen Facebook will show the app name 'Marketing Connector'. This is our approved Messenger connection tool. Select your shop's Facebook Page. We never ask for any Ads permission, only Messenger permission.";
const FALLBACK_RECONNECT_BN = 'পুনরায় সংযোগ করার সময় Facebook-এ "Marketing Connector" দেখাবে — আপনার দোকানের Page নির্বাচন করুন। কোনো Ads অনুমতি চাওয়া হয় না।';
const FALLBACK_RECONNECT_EN = "When reconnecting, Facebook will show 'Marketing Connector' — select your shop's Page. We never ask for Ads permission.";

/**
 * Seller Facebook Page (Messenger) self-connect card via Zernio.
 * Rendered ONLY when the platform admin has enabled Zernio self-connect for
 * this shop (or when an existing Zernio connection/reconnect notice exists).
 * Uses strictly existing Settings card/button/pill classes — zero redesign.
 */
export default function ZernioMessengerCard({ messengerOauth = null, zernio = null, readOnly = false, highlighted = false }) {
    const channelData = messengerOauth || zernio;
    const [busy, setBusy] = useState(false);
    const [err, setErr] = useState('');
    const locale = usePage().props?.locale === 'en' ? 'en' : 'bn';

    if (!channelData || (!channelData.enabled && !channelData.connection)) {
        return null;
    }

    const conn = channelData.connection;
    const isExpired = !!conn?.is_expired;
    const isExpiringSoon = !!conn?.is_expiring_soon;
    const isConnected = !!conn?.is_connected && !isExpired;
    const needsReconnect = !!conn?.needs_reconnect || isExpired;
    const blocked = !!channelData.billing_blocked || (!!channelData.cap_reached && !isConnected);

    const noticeBn = channelData.notice_bn || FALLBACK_NOTICE_BN;
    const noticeEn = channelData.notice_en || FALLBACK_NOTICE_EN;
    const reconnectBn = channelData.reconnect_notice_bn || FALLBACK_RECONNECT_BN;
    const reconnectEn = channelData.reconnect_notice_en || FALLBACK_RECONNECT_EN;

    // Show both Bangla and English directly on the card (never hidden behind a
    // click or modal), ordering the active app locale first with the companion
    // language right underneath.
    const primaryNotice = needsReconnect
        ? (locale === 'en' ? reconnectEn : reconnectBn)
        : (locale === 'en' ? noticeEn : noticeBn);
    const secondaryNotice = needsReconnect
        ? (locale === 'en' ? reconnectBn : reconnectEn)
        : (locale === 'en' ? noticeBn : noticeEn);

    const startConnect = async () => {
        if (busy || readOnly || !channelData.enabled) return;
        setBusy(true);
        setErr('');
        try {
            const res = await fetch('/settings/channels/messenger/connect', {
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
        router.post('/settings/channels/messenger/disconnect', { connection_id: conn?.id }, {
            preserveScroll: true,
            onFinish: () => setBusy(false),
        });
    };

    return (
        <div
            id="seller-messenger-connect-card"
            className="card setx-card"
            style={{
                scrollMarginTop: 88,
                transition: 'box-shadow 0.25s ease, outline-color 0.25s ease',
                ...(highlighted
                    ? {
                        outline: '2px solid var(--acc)',
                        outlineOffset: 2,
                        boxShadow: '0 0 0 5px color-mix(in srgb, var(--acc) 28%, transparent)',
                    }
                    : {}),
            }}
        >
            <div style={{ display: 'flex', alignItems: 'center', justifyContent: 'space-between', gap: 10, flexWrap: 'wrap' }}>
                <h3 style={{ margin: 0 }}>{t('Facebook Page (Messenger)')}</h3>
                <div style={{ display: 'flex', alignItems: 'center', gap: 8, flexWrap: 'wrap' }}>
                    <Link href="/help/facebook-setup" className="btn">{t('Setup Guide')}</Link>
                    {isExpired ? (
                        <span className="pill red">{t('Expired — reconnect needed')}</span>
                    ) : isConnected ? (
                        <>
                            <span className="pill green">{t('Connected')}</span>
                            {isExpiringSoon && <span className="pill amber">{t('Expires soon')}</span>}
                        </>
                    ) : needsReconnect ? (
                        <span className="pill amber">{t('Reconnect required')}</span>
                    ) : conn ? (
                        <span className="pill">{t('Disconnected')}</span>
                    ) : (
                        <span className="pill">{t('Not connected')}</span>
                    )}
                </div>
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
                            {conn.token_expires_at_label ? `${conn.page_id ? ' · ' : ''}${t('Token expires')}: ${conn.token_expires_at_label}` : ''}
                            {conn.delete_after_at ? ` · ${t('Scheduled removal after 7-day grace window')}` : ''}
                        </div>
                    </div>
                </div>
            )}

            {!isConnected && (
                <div
                    data-testid="marketing-connector-notice"
                    className="sm"
                    style={{ marginTop: 12, padding: '10px 12px', border: '1px solid var(--line)', borderRadius: 8 }}
                >
                    <div>{primaryNotice}</div>
                    <div className="mut" style={{ marginTop: 6 }}>{secondaryNotice}</div>
                </div>
            )}

            {channelData.billing_blocked && (
                <div className="sm" style={{ marginTop: 10, color: 'var(--bad)' }}>
                    {t('Messenger connection is temporarily paused by the platform. Please contact support.')}
                </div>
            )}
            {!channelData.billing_blocked && channelData.cap_reached && !isConnected && (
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
                {channelData.enabled && !isConnected && (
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
