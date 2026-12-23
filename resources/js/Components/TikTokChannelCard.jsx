import React, { useState } from 'react';
import { Link, router } from '@inertiajs/react';
import { t } from '@/lib/i18n';
import { confirmDialog } from '@/lib/confirm';

/**
 * Step 5: Clean seller TikTok channel card (Settings > API Connection > Messaging Channels).
 * Strictly zero internal transport names and zero clutter; reuses existing Settings card/pill/btn classes.
 */
export default function TikTokChannelCard({ tiktok = null, readOnly = false }) {
    const [busy, setBusy] = useState(false);
    const [autoReply, setAutoReply] = useState(Boolean(tiktok?.comment_auto_reply));

    if (!tiktok || (!tiktok.enabled && !tiktok.connection)) {
        return null;
    }

    const conn = tiktok.connection;
    const isConnected = Boolean(conn?.is_connected);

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
        <div id="seller-tiktok-channel-card" className="card setx-card">
            <div style={{ display: 'flex', alignItems: 'center', justifyContent: 'space-between', gap: 10, flexWrap: 'wrap' }}>
                <h3 style={{ margin: 0 }}>{t('TikTok (DM & Comments)')}</h3>
                <div style={{ display: 'flex', alignItems: 'center', gap: 8, flexWrap: 'wrap' }}>
                    <Link href="/help/tiktok-setup" className="btn">{t('Setup Guide')}</Link>
                    {isConnected ? (
                        <span className="pill green">{t('Connected')}</span>
                    ) : (
                        <span className="pill">{t('Not connected')}</span>
                    )}
                </div>
            </div>

            {conn && (
                <div style={{ display: 'flex', gap: 10, alignItems: 'center', marginTop: 12 }}>
                    <span className="conn-ic"><b>{(conn.display_name || 'T')[0]}</b></span>
                    <div style={{ minWidth: 0 }}>
                        <div className="b">{conn.display_name || t('TikTok Account')}</div>
                        {conn.username ? <div className="sm mut">@{conn.username}</div> : null}
                    </div>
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
                {isConnected && !readOnly && (
                    <button type="button" className="btn" disabled={busy} onClick={disconnect}>
                        {t('Disconnect')}
                    </button>
                )}
            </div>
        </div>
    );
}
