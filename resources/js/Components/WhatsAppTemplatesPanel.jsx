import React, { useState, useEffect } from 'react';
import { t } from '../lib/i18n';

/**
 * Step 6 — WhatsApp Message Templates Management Panel (Settings > API Connection > Messaging Channels).
 *
 * Shown ONLY when whatsapp_direct_enabled is true and a WhatsApp account is saved.
 * Reuses existing Settings card/pill/button/form classes (zero visual redesign).
 * - Syncs templates from Meta WABA (templates are created in Meta WhatsApp Manager).
 * - Displays APPROVED / PENDING / REJECTED statuses, rejection reasons + link to fix.
 * - Blocks MARKETING-category templates from being mapped to AI/order replies.
 * - Maps purpose & ordered parameters ({{1}}..{{N}}) with live safe sample preview.
 */
export default function WhatsAppTemplatesPanel({ whatsappDirect }) {
    if (!whatsappDirect?.enabled || !whatsappDirect?.account) return null;

    const purposes = whatsappDirect.purposes || {};
    const paramSources = whatsappDirect.param_sources || {};
    const metaUrl = whatsappDirect.meta_templates_url || 'https://business.facebook.com/latest/whatsapp_manager/message_templates';

    const [templates, setTemplates] = useState(whatsappDirect.templates || []);
    const [syncing, setSyncing] = useState(false);
    const [syncMsg, setSyncMsg] = useState(null);
    const [savingId, setSavingId] = useState(null);
    const [rowMsg, setRowMsg] = useState({});
    const [drafts, setDrafts] = useState({});

    useEffect(() => {
        setTemplates(whatsappDirect.templates || []);
    }, [whatsappDirect.templates]);

    const csrf = () => document.querySelector('meta[name="csrf-token"]')?.content || '';

    const getDraft = (tpl) => {
        if (drafts[tpl.id]) return drafts[tpl.id];
        const count = tpl.placeholder_count || 0;
        const defaults = ['customer_name', 'order_number', 'order_status', 'grand_total', 'tracking_id', 'shop_name'];
        const existing = Array.isArray(tpl.param_map) && tpl.param_map.length > 0 ? tpl.param_map : [];
        const params = Array.from({ length: count }, (_, i) => existing[i] || defaults[i] || 'customer_name');
        return {
            purpose: tpl.purpose || '',
            param_map: params,
        };
    };

    const updateDraft = (tpl, patch) => {
        const cur = getDraft(tpl);
        setDrafts((prev) => ({ ...prev, [tpl.id]: { ...cur, ...patch } }));
    };

    const renderSamplePreview = (tpl, paramMap) => {
        const body = tpl.body_text || '';
        if (!body) return '';
        return body.replace(/\{\{(\d+)\}\}/g, (_, n) => {
            const idx = Math.max(0, parseInt(n, 10) - 1);
            const key = paramMap?.[idx];
            return (key && paramSources[key]?.sample) ? paramSources[key].sample : `[param ${n}]`;
        });
    };

    const syncTemplates = async () => {
        setSyncing(true);
        setSyncMsg(null);
        try {
            const res = await fetch('/settings/whatsapp/templates/sync', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    Accept: 'application/json',
                    'X-CSRF-TOKEN': csrf(),
                    'X-Requested-With': 'XMLHttpRequest',
                },
            });
            const json = await res.json();
            if (json.ok) {
                setTemplates(json.templates || []);
                setSyncMsg({
                    ok: true,
                    text: `সিঙ্ক সম্পন্ন: ${json.synced}টি টেমপ্লেট (${json.approved} অনুমোদিত, ${json.pending} অপেক্ষমাণ, ${json.rejected} বাতিল)।`,
                });
            } else {
                setSyncMsg({ ok: false, text: json.error || json.message || 'Template sync failed.' });
            }
        } catch {
            setSyncMsg({ ok: false, text: 'Could not reach server.' });
        } finally {
            setSyncing(false);
        }
    };

    const saveMapping = async (tpl) => {
        const d = getDraft(tpl);
        setSavingId(tpl.id);
        setRowMsg((prev) => ({ ...prev, [tpl.id]: null }));
        try {
            const res = await fetch(`/settings/whatsapp/templates/${tpl.id}/purpose`, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    Accept: 'application/json',
                    'X-CSRF-TOKEN': csrf(),
                    'X-Requested-With': 'XMLHttpRequest',
                },
                body: JSON.stringify({
                    purpose: d.purpose || null,
                    param_map: d.purpose ? d.param_map : [],
                }),
            });
            const json = await res.json();
            if (res.ok && json.ok) {
                setTemplates(json.templates || []);
                setRowMsg((prev) => ({ ...prev, [tpl.id]: { ok: true, text: 'ম্যাপিং সংরক্ষিত হয়েছে · Mapping saved.' } }));
            } else {
                const errText = json.errors
                    ? Object.values(json.errors).flat().join(' ')
                    : (json.message || 'Could not save mapping.');
                setRowMsg((prev) => ({ ...prev, [tpl.id]: { ok: false, text: errText } }));
            }
        } catch {
            setRowMsg((prev) => ({ ...prev, [tpl.id]: { ok: false, text: 'Network error.' } }));
        } finally {
            setSavingId(null);
        }
    };

    const statusPillClass = (status) => {
        if (status === 'APPROVED') return 'green';
        if (status === 'REJECTED' || status === 'DISABLED') return 'red';
        return 'amber';
    };

    return (
        <div className="card setx-card" id="whatsapp-templates-panel">
            <div className="flex" style={{ alignItems: 'center', justifyContent: 'space-between', gap: 10, flexWrap: 'wrap' }}>
                <div>
                    <h3>{t('WhatsApp Message Templates')}</h3>
                    <div className="card-sub">
                        Meta WhatsApp Manager থেকে অনুমোদিত Utility টেমপ্লেট সিঙ্ক করে অর্ডার আপডেটে ম্যাপ করুন। · Sync approved Utility templates from Meta and map them to order updates.
                    </div>
                </div>
                <div className="flex" style={{ gap: 8, flexWrap: 'wrap' }}>
                    <button type="button" className="btn primary" disabled={syncing} onClick={syncTemplates}>
                        {syncing ? 'Syncing...' : 'Sync Templates'}
                    </button>
                    <a className="btn" href={metaUrl} target="_blank" rel="noopener noreferrer">
                        Open Meta WhatsApp Manager
                    </a>
                </div>
            </div>

            <div className="rule-card" style={{ marginTop: 10 }}>
                <div className="sm">
                    নতুন টেমপ্লেট Meta WhatsApp Manager-এ তৈরি করে অনুমোদন নিতে হয়, তারপর এখানে <strong>Sync Templates</strong> চাপুন। শুধু <strong>APPROVED</strong> এবং <strong>UTILITY</strong> টেমপ্লেট অর্ডার আপডেটে ব্যবহার করা যাবে — <strong>MARKETING</strong> টেমপ্লেট এআই বা অর্ডার রিপ্লাইয়ে ব্লক করা থাকে।
                </div>
                <div className="sm mut" style={{ marginTop: 4 }}>
                    Create templates in Meta WhatsApp Manager and click Sync Templates here. Only APPROVED non-MARKETING templates can be mapped; Meta bills template messages directly to your WABA.
                </div>
            </div>

            {syncMsg && (
                <div className="sm" style={{ marginTop: 8, color: syncMsg.ok ? 'var(--ok)' : 'var(--bad)' }}>
                    {syncMsg.text}
                </div>
            )}

            {templates.length === 0 ? (
                <div className="sm mut" style={{ marginTop: 12 }}>
                    এখনো কোনো টেমপ্লেট সিঙ্ক করা হয়নি। ওপরে <strong>Sync Templates</strong> চাপুন। · No templates synced yet. Click Sync Templates above.
                </div>
            ) : (
                <div style={{ marginTop: 12, display: 'grid', gap: 10 }}>
                    {templates.map((tpl) => {
                        const d = getDraft(tpl);
                        const canMap = Boolean(tpl.usable);
                        const previewText = renderSamplePreview(tpl, d.param_map);

                        return (
                            <div key={tpl.id} className="rule-card">
                                <div className="flex" style={{ alignItems: 'center', justifyContent: 'space-between', gap: 8, flexWrap: 'wrap' }}>
                                    <div>
                                        <span className="b">{tpl.name}</span>{' '}
                                        <span className="sm mut">({tpl.language})</span>
                                    </div>
                                    <div className="flex" style={{ gap: 6, flexWrap: 'wrap' }}>
                                        <span className={`pill ${tpl.is_marketing ? 'red' : 'amber'}`}>{tpl.category}</span>
                                        <span className={`pill ${statusPillClass(tpl.status)}`}>{tpl.status}</span>
                                        {tpl.purpose && <span className="pill green">Mapped: {tpl.purpose}</span>}
                                    </div>
                                </div>

                                {tpl.status === 'REJECTED' && (
                                    <div className="sm" style={{ marginTop: 6, color: 'var(--bad)' }}>
                                        বাতিলের কারণ (Rejected reason): {tpl.rejected_reason || 'Not specified by Meta'}.{' '}
                                        <a href={metaUrl} target="_blank" rel="noopener noreferrer" style={{ textDecoration: 'underline' }}>
                                            Meta WhatsApp Manager-এ ঠিক করুন
                                        </a>
                                    </div>
                                )}

                                {tpl.is_marketing && (
                                    <div className="sm" style={{ marginTop: 6, color: 'var(--bad)' }}>
                                        মার্কেটিং ক্যাটাগরির টেমপ্লেট এআই বা অর্ডার আপডেটে ম্যাপ করা যাবে না। · Marketing-category templates cannot be mapped to AI or order replies.
                                    </div>
                                )}

                                {tpl.body_text && (
                                    <div className="sm mut" style={{ marginTop: 6, whiteSpace: 'pre-wrap' }}>
                                        <strong>Body:</strong> {tpl.body_text}
                                    </div>
                                )}

                                {canMap && (
                                    <div style={{ marginTop: 10 }}>
                                        <div className="setx-form2">
                                            <div className="frow">
                                                <label className="fl">Purpose (ব্যবহারের উদ্দেশ্য)</label>
                                                <select
                                                    className="inp"
                                                    value={d.purpose}
                                                    onChange={(e) => updateDraft(tpl, { purpose: e.target.value })}
                                                >
                                                    <option value="">-- Not mapped (ম্যাপ করা নেই) --</option>
                                                    {Object.entries(purposes).map(([k, label]) => (
                                                        <option key={k} value={k}>{label}</option>
                                                    ))}
                                                </select>
                                            </div>
                                            {d.purpose && tpl.placeholder_count > 0 && (
                                                <div className="frow">
                                                    <label className="fl">Parameter Order (প্যারামিটার ক্রম)</label>
                                                    <div style={{ display: 'grid', gap: 6 }}>
                                                        {Array.from({ length: tpl.placeholder_count }, (_, idx) => (
                                                            <div key={idx} className="flex" style={{ gap: 6, alignItems: 'center' }}>
                                                                <span className="sm b" style={{ minWidth: 42 }}>{`{{${idx + 1}}}`}</span>
                                                                <select
                                                                    className="inp"
                                                                    value={d.param_map[idx] || ''}
                                                                    onChange={(e) => {
                                                                        const next = [...d.param_map];
                                                                        next[idx] = e.target.value;
                                                                        updateDraft(tpl, { param_map: next });
                                                                    }}
                                                                >
                                                                    {Object.entries(paramSources).map(([pk, pinfo]) => (
                                                                        <option key={pk} value={pk}>{pinfo.label}</option>
                                                                    ))}
                                                                </select>
                                                            </div>
                                                        ))}
                                                    </div>
                                                </div>
                                            )}
                                        </div>

                                        {previewText && (
                                            <div className="sm" style={{ marginTop: 6, padding: '6px 8px', borderRadius: 6, background: 'var(--bg-soft, rgba(127,127,127,0.08))' }}>
                                                <strong>Sample Preview:</strong> {previewText}
                                            </div>
                                        )}

                                        <div className="flex" style={{ marginTop: 8, gap: 8, alignItems: 'center' }}>
                                            <button
                                                type="button"
                                                className="btn primary"
                                                disabled={savingId === tpl.id}
                                                onClick={() => saveMapping(tpl)}
                                            >
                                                {savingId === tpl.id ? 'Saving...' : 'Save Mapping'}
                                            </button>
                                            {rowMsg[tpl.id] && (
                                                <span className="sm" style={{ color: rowMsg[tpl.id].ok ? 'var(--ok)' : 'var(--bad)' }}>
                                                    {rowMsg[tpl.id].text}
                                                </span>
                                            )}
                                        </div>
                                    </div>
                                )}
                            </div>
                        );
                    })}
                </div>
            )}
        </div>
    );
}
