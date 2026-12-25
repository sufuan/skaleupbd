import { Head, Link, router } from '@inertiajs/react';
import { useState } from 'react';
import {
    AlertCircle,
    ArrowLeft,
    CheckCircle2,
    MessageSquare,
    Phone,
    Send,
    Sparkles,
    User,
    X,
} from 'lucide-react';
import AppLayout from '@/Layouts/AppLayout';
import MarketingStudioNav from '@/Components/MarketingStudioNav';
import { fmt, fmtNum } from './parts';
import { t } from '@/lib/i18n';
import { calculateSmsParts } from '@/lib/smsPartCalculator';

const TABS = [
    ['bought', 'Bought (Delivered)'],
    ['bought_other', 'Bought via other SMS'],
    ['pending', 'Order in progress'],
    ['cancel_return', 'Cancelled / Returned'],
    ['not_bought', 'Did not buy'],
    ['failed', 'Failed to send'],
    ['skipped', 'Skipped (Blocked / Cap)'],
];

export default function CampaignShow({
    campaign,
    summary,
    buckets = {},
    failed_rows = [],
    skipped_rows = [],
    coupon_outside = [],
    control = null,
    reasons = {},
}) {
    const [tab, setTab] = useState('not_bought');
    const [reasonModal, setReasonModal] = useState(null);
    const [reasonCode, setReasonCode] = useState('price_high');
    const [reasonNote, setReasonNote] = useState('');
    const [aiSuggested, setAiSuggested] = useState(false);
    const [aiEvidence, setAiEvidence] = useState('');
    const [suggesting, setSuggesting] = useState(false);

    const [followModal, setFollowModal] = useState(false);
    const [followMsg, setFollowMsg] = useState('');
    const [followCoupon, setFollowCoupon] = useState(campaign?.coupon || '');

    const activeRows = tab === 'failed'
        ? failed_rows
        : tab === 'skipped'
            ? skipped_rows
            : (buckets[tab] || []);

    const followStats = calculateSmsParts(followMsg);

    const openReason = (row) => {
        setReasonModal(row);
        setReasonCode(row.reason_code || 'price_high');
        setReasonNote(row.reason_note || '');
        setAiSuggested(Boolean(row.ai_suggested));
        setAiEvidence('');
    };

    const runSuggest = async () => {
        if (!reasonModal) return;
        setSuggesting(true);
        const token = document.querySelector('meta[name="csrf-token"]')?.content || '';
        try {
            const res = await fetch(`/marketing/campaigns/${campaign.id}/reasons/suggest`, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': token,
                    'X-Requested-With': 'XMLHttpRequest',
                },
                body: JSON.stringify({ phone: reasonModal.phone }),
            });
            const json = await res.json();
            if (json.reason_code) {
                setReasonCode(json.reason_code);
                setAiSuggested(true);
                setAiEvidence(json.evidence || '');
            }
        } finally {
            setSuggesting(false);
        }
    };

    const saveReason = () => {
        if (!reasonModal) return;
        router.post(
            `/marketing/campaigns/${campaign.id}/reasons`,
            { phone: reasonModal.phone, reason_code: reasonCode, note: reasonNote, ai_suggested: aiSuggested },
            { preserveScroll: true, onSuccess: () => setReasonModal(null) },
        );
    };

    const sendFollowUp = () => {
        router.post(
            `/marketing/campaigns/${campaign.id}/follow-up`,
            { message: followMsg, coupon: followCoupon || null },
            { preserveScroll: true, onSuccess: () => { setFollowModal(false); setFollowMsg(''); } },
        );
    };

    const countForTab = (key) => {
        if (key === 'failed') return summary.failed;
        if (key === 'skipped') return summary.skipped;
        return summary[key] ?? 0;
    };

    return (
        <AppLayout title={t('Campaign Details')}>
            <Head title={`${t('Campaign Details')} - ${campaign.name}`} />
            <div className="sn-page mkt-page">
                <div className="sn-page-head">
                    <div>
                        <div style={{ marginBottom: 8 }}>
                            <Link href="/marketing/sms" className="sn-btn sn-btn-secondary sn-btn-sm">
                                <ArrowLeft size={14} /> {t('Back to Send SMS')}
                            </Link>
                        </div>
                        <h1 className="sn-page-title">{campaign.name}</h1>
                        <p className="sn-page-sub">
                            {campaign.date} · {t(campaign.audience_label)} · {campaign.mode === 'platform' ? t('Scalenow SMS') : t('Own Provider')}
                            {campaign.coupon ? ` · ${t('Coupon')}: ${campaign.coupon}` : ''}
                        </p>
                    </div>
                    {summary.not_bought > 0 && (
                        <button type="button" className="sn-btn sn-btn-primary" onClick={() => setFollowModal(true)}>
                            <Send size={15} /> {t('Follow-up Non-buyers (:count)', { count: fmtNum(summary.not_bought) })}
                        </button>
                    )}
                </div>

                <MarketingStudioNav active="campaigns" />

                <div className="mkt-kpi-grid" style={{ gridTemplateColumns: 'repeat(auto-fit, minmax(160px, 1fr))' }}>
                    <div className="sn-card hrm-kpi">
                        <div className="hrm-kpi-lbl">{t('Total Sent')}</div>
                        <div className="hrm-kpi-val sn-mono">{fmtNum(summary.sent)}</div>
                        <div className="hrm-kpi-sub">
                            {summary.sum_matches_sent && (
                                <span style={{ color: 'var(--ok)', display: 'inline-flex', alignItems: 'center', gap: 4 }}>
                                    <CheckCircle2 size={12} /> {t('Exact count')}
                                </span>
                            )}
                        </div>
                    </div>
                    <div className="sn-card hrm-kpi">
                        <div className="hrm-kpi-lbl">{t('Bought (Delivered)')}</div>
                        <div className="hrm-kpi-val green sn-mono">{fmtNum(summary.bought)}</div>
                        <div className="hrm-kpi-sub">{fmt(summary.delivered_sales)}</div>
                    </div>
                    <div className="sn-card hrm-kpi">
                        <div className="hrm-kpi-lbl">{t('Bought via other SMS')}</div>
                        <div className="hrm-kpi-val sn-mono">{fmtNum(summary.bought_other)}</div>
                    </div>
                    <div className="sn-card hrm-kpi">
                        <div className="hrm-kpi-lbl">{t('Order in progress')}</div>
                        <div className="hrm-kpi-val sn-mono">{fmtNum(summary.pending)}</div>
                    </div>
                    <div className="sn-card hrm-kpi">
                        <div className="hrm-kpi-lbl">{t('Cancelled / Returned')}</div>
                        <div className="hrm-kpi-val sn-mono">{fmtNum(summary.cancel_return)}</div>
                    </div>
                    <div className="sn-card hrm-kpi">
                        <div className="hrm-kpi-lbl">{t('Did not buy')}</div>
                        <div className="hrm-kpi-val sn-mono">{fmtNum(summary.not_bought)}</div>
                    </div>
                </div>

                <div className="sn-card mkt-step-card">
                    <b>{t('Message sent')}:</b> {campaign.message}
                    <div className="hrm-muted" style={{ marginTop: 6 }}>
                        {t('Counting rule')}: {campaign.window_days} {t('days')} · {t('Failed to send')}: {fmtNum(summary.failed)} · {t('Skipped')}: {fmtNum(summary.skipped)}
                    </div>
                </div>

                {control && control.enabled && (
                    <div className="sn-card mkt-step-card">
                        <b>{t('Comparison Group')}:</b>{' '}
                        {control.reliable ? (
                            <span className="hrm-chip green">
                                {control.lift_pct > 0 ? '+' : ''}{control.lift_pct}% ({t('Sent')}: {control.sent_rate}% vs {t('Held back')}: {control.control_rate}%)
                            </span>
                        ) : (
                            <span className="hrm-chip amber">{t('Not enough customers yet for reliable lift comparison')}</span>
                        )}
                    </div>
                )}

                {coupon_outside.length > 0 && (
                    <div className="sn-card mkt-step-card">
                        <b>{t('Coupon orders from other phone numbers')} ({coupon_outside.length}):</b>
                        <div style={{ marginTop: 8, display: 'flex', flexWrap: 'wrap', gap: 8 }}>
                            {coupon_outside.map((co) => (
                                <Link key={co.order_id} href={`/orders/${co.order_id}`} className="sn-btn sn-btn-secondary sn-btn-sm">
                                    {co.invoice_no} · {co.phone} · {fmt(co.total)} ({co.status})
                                </Link>
                            ))}
                        </div>
                    </div>
                )}

                <div className="hrm-tabs" role="tablist">
                    {TABS.map(([key, label]) => (
                        <button
                            key={key}
                            type="button"
                            role="tab"
                            aria-selected={tab === key}
                            className={`hrm-tab${tab === key ? ' act' : ''}`}
                            onClick={() => setTab(key)}
                        >
                            {t(label)}
                            <span className="hrm-tab-count sn-mono">{fmtNum(countForTab(key))}</span>
                        </button>
                    ))}
                </div>

                <div className="sn-card cust-list-card">
                    <div className="cust-tbl-desktop sn-table-wrap">
                        <table className="sn-table cust-table">
                            <thead>
                                <tr>
                                    <th>{t('Customer')}</th>
                                    <th>{t('Phone')}</th>
                                    <th>{tab === 'failed' || tab === 'skipped' ? t('Status / Reason') : t('Order / Reason')}</th>
                                    <th>{t('Actions')}</th>
                                </tr>
                            </thead>
                            <tbody>
                                {activeRows.map((row) => (
                                    <tr key={`${tab}:${row.phone}`}>
                                        <td style={{ fontWeight: 600 }}>{row.name}</td>
                                        <td className="sn-mono">{row.phone}</td>
                                        <td>
                                            {tab === 'failed' ? (
                                                <span className="hrm-chip red">{row.status}: {row.error || t('Send failed')}</span>
                                            ) : tab === 'skipped' ? (
                                                <span className="hrm-chip grey">{row.skip_reason || row.status}</span>
                                            ) : row.invoice_no ? (
                                                <Link href={`/orders/${row.order_id}`} className="sn-btn sn-btn-secondary sn-btn-sm">
                                                    {row.invoice_no} · {fmt(row.order_total)} · {row.order_status}
                                                </Link>
                                            ) : row.reason_label ? (
                                                <span className="hrm-chip amber">
                                                    {row.reason_label}
                                                    {row.ai_suggested ? ' (AI)' : ''}
                                                </span>
                                            ) : (
                                                <span className="hrm-muted">{t('No reason recorded yet')}</span>
                                            )}
                                        </td>
                                        <td>
                                            <div className="hrm-row-actions">
                                                <a href={`tel:+${row.phone}`} className="sn-btn sn-btn-sm" title={t('Call')}>
                                                    <Phone size={13} /> {t('Call')}
                                                </a>
                                                {row.customer_id && (
                                                    <Link href={`/customers/${row.customer_id}`} className="sn-btn sn-btn-secondary sn-btn-sm" title={t('Customer profile')}>
                                                        <User size={13} /> {t('Profile')}
                                                    </Link>
                                                )}
                                                {row.conversation_id && (
                                                    <Link href={`/messages/inbox?conversation=${row.conversation_id}`} className="sn-btn sn-btn-secondary sn-btn-sm" title={t('Open chat')}>
                                                        <MessageSquare size={13} /> {t('Chat')}
                                                    </Link>
                                                )}
                                                {tab === 'not_bought' && (
                                                    <button type="button" className="sn-btn sn-btn-primary sn-btn-sm" onClick={() => openReason(row)}>
                                                        {row.reason_code ? t('Edit reason') : t('Set reason')}
                                                    </button>
                                                )}
                                            </div>
                                        </td>
                                    </tr>
                                ))}
                                {activeRows.length === 0 && (
                                    <tr>
                                        <td colSpan={4} className="hrm-empty-cell">{t('No recipients in this category.')}</td>
                                    </tr>
                                )}
                            </tbody>
                        </table>
                    </div>

                    <div className="cust-mob-list">
                        {activeRows.map((row) => (
                            <div key={`m:${tab}:${row.phone}`} className="cust-mob-card">
                                <div className="cust-mob-top">
                                    <div>
                                        <b>{row.name}</b>
                                        <div className="hrm-person-sub sn-mono">{row.phone}</div>
                                    </div>
                                    <a href={`tel:+${row.phone}`} className="sn-btn sn-btn-secondary sn-btn-sm">
                                        <Phone size={13} /> {t('Call')}
                                    </a>
                                </div>
                                <div className="cust-mob-foot">
                                    {row.invoice_no ? (
                                        <Link href={`/orders/${row.order_id}`} className="sn-btn sn-btn-secondary sn-btn-sm">
                                            {row.invoice_no} · {fmt(row.order_total)}
                                        </Link>
                                    ) : row.reason_label ? (
                                        <span className="hrm-chip amber">{row.reason_label}</span>
                                    ) : tab === 'failed' ? (
                                        <span className="hrm-chip red">{row.error || row.status}</span>
                                    ) : tab === 'skipped' ? (
                                        <span className="hrm-chip grey">{row.skip_reason || row.status}</span>
                                    ) : (
                                        <button type="button" className="sn-btn sn-btn-primary sn-btn-sm" onClick={() => openReason(row)}>
                                            {t('Set reason')}
                                        </button>
                                    )}
                                </div>
                            </div>
                        ))}
                        {activeRows.length === 0 && (
                            <div className="cust-empty-inline">{t('No recipients in this category.')}</div>
                        )}
                    </div>
                </div>
            </div>

            {reasonModal && (
                <div className="hrm-modal-overlay" role="presentation" onClick={() => setReasonModal(null)}>
                    <div className="cust-modal" role="dialog" aria-modal="true" style={{ maxWidth: 460 }} onClick={(e) => e.stopPropagation()}>
                        <div className="cust-modal-head">
                            <h3>{t('Why did they not buy?')} - {reasonModal.name}</h3>
                            <button type="button" className="sn-btn sn-btn-sm" onClick={() => setReasonModal(null)}><X size={15} /></button>
                        </div>
                        <div className="cust-modal-form">
                            <div style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'center', gap: 8 }}>
                                <span className="sn-mono hrm-muted">{reasonModal.phone}</span>
                                <button type="button" className="sn-btn sn-btn-secondary sn-btn-sm" disabled={suggesting} onClick={runSuggest}>
                                    <Sparkles size={13} /> {suggesting ? t('Checking...') : t('Suggest from history')}
                                </button>
                            </div>
                            {aiEvidence && (
                                <div className="hrm-policy-banner warn" style={{ marginTop: 0 }}>
                                    <AlertCircle size={14} /> <span>{aiEvidence}</span>
                                </div>
                            )}
                            <div className="hrm-fld">
                                <label>{t('Reason')}</label>
                                <select className="sn-input" value={reasonCode} onChange={(e) => { setReasonCode(e.target.value); setAiSuggested(false); }}>
                                    {Object.entries(reasons).map(([code, label]) => (
                                        <option key={code} value={code}>{label}</option>
                                    ))}
                                </select>
                            </div>
                            <div className="hrm-fld">
                                <label>{t('Note (optional)')}</label>
                                <input className="sn-input" value={reasonNote} onChange={(e) => setReasonNote(e.target.value)} maxLength={300} />
                            </div>
                            <div className="hrm-form-actions">
                                <button type="button" className="sn-btn" onClick={() => setReasonModal(null)}>{t('Cancel')}</button>
                                <button type="button" className="sn-btn sn-btn-primary" onClick={saveReason}>{t('Save Reason')}</button>
                            </div>
                        </div>
                    </div>
                </div>
            )}

            {followModal && (
                <div className="hrm-modal-overlay" role="presentation" onClick={() => setFollowModal(false)}>
                    <div className="cust-modal" role="dialog" aria-modal="true" style={{ maxWidth: 480 }} onClick={(e) => e.stopPropagation()}>
                        <div className="cust-modal-head">
                            <h3>{t('Follow-up Non-buyers')}</h3>
                            <button type="button" className="sn-btn sn-btn-sm" onClick={() => setFollowModal(false)}><X size={15} /></button>
                        </div>
                        <div className="cust-modal-form">
                            <p className="hrm-muted" style={{ fontSize: 13, margin: 0 }}>
                                {t('Customers who ordered after this campaign started will be excluded automatically right before sending.')}
                            </p>
                            <div className="hrm-fld">
                                <label>{t('Message')}</label>
                                <textarea className="sn-input hrm-textarea" rows={4} value={followMsg} onChange={(e) => setFollowMsg(e.target.value)} placeholder={t('Write a short reminder. Use {name} for personalization.')} />
                                <div className="hrm-muted sn-mono" style={{ fontSize: 12, marginTop: 4 }}>
                                    {followStats.encoding.toUpperCase()} · {followStats.units} {t('units')} · {Math.max(1, followStats.parts)} {t('part')}
                                </div>
                            </div>
                            <div className="hrm-fld">
                                <label>{t('Coupon code (optional)')}</label>
                                <input className="sn-input" value={followCoupon} onChange={(e) => setFollowCoupon(e.target.value)} placeholder="EID10" />
                            </div>
                            <div className="hrm-form-actions">
                                <button type="button" className="sn-btn" onClick={() => setFollowModal(false)}>{t('Cancel')}</button>
                                <button type="button" className="sn-btn sn-btn-primary" disabled={!followMsg.trim()} onClick={sendFollowUp}>
                                    <Send size={14} /> {t('Send Follow-up')}
                                </button>
                            </div>
                        </div>
                    </div>
                </div>
            )}
        </AppLayout>
    );
}
