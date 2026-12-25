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
import { fmt, fmtNum } from './parts';
import { t } from '@/lib/i18n';
import { calculateSmsParts } from '@/lib/smsPartCalculator';

const TABS = [
    ['bought', 'কিনেছেন (Delivered)'],
    ['bought_other', 'অন্য SMS থেকে কিনেছেন'],
    ['pending', 'অর্ডার চলছে (Pending)'],
    ['cancel_return', 'বাতিল / রিটার্ন'],
    ['not_bought', 'কেনেননি'],
    ['failed', 'Failed / Unknown'],
    ['skipped', 'Skipped'],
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
                        <Link href="/marketing/sms" style={{ display: 'inline-flex', alignItems: 'center', gap: 6, fontSize: 13, color: 'var(--sn-acc, #411550)', textDecoration: 'none', marginBottom: 6 }}>
                            <ArrowLeft size={14} /> {t('Back to SMS Marketing')}
                        </Link>
                        <h1 className="sn-page-title">{campaign.name}</h1>
                        <p className="sn-page-sub">
                            {campaign.date} · {campaign.audience_label} · {campaign.mode === 'platform' ? t('Scalenow SMS') : t('Own Provider')}
                            {campaign.coupon ? ` · Coupon: ${campaign.coupon}` : ''}
                        </p>
                    </div>
                    {summary.not_bought > 0 && (
                        <button type="button" className="sn-btn sn-btn-primary" onClick={() => setFollowModal(true)}>
                            <Send size={15} /> {t('Follow-up Non-buyers (:count)', { count: fmtNum(summary.not_bought) })}
                        </button>
                    )}
                </div>

                {/* Exact reconciliation strip */}
                <div className="mkt-kpi-grid" style={{ gridTemplateColumns: 'repeat(auto-fit, minmax(150px, 1fr))' }}>
                    <div className="sn-card hrm-kpi">
                        <div className="hrm-kpi-lbl">{t('Total Sent')}</div>
                        <div className="hrm-kpi-val sn-mono">{fmtNum(summary.sent)}</div>
                        <div className="hrm-kpi-sub">
                            {summary.sum_matches_sent ? (
                                <span style={{ color: '#15803D', display: 'inline-flex', alignItems: 'center', gap: 4 }}>
                                    <CheckCircle2 size={12} /> {t('Exact reconciliation')}
                                </span>
                            ) : (
                                <span style={{ color: '#B91C1C' }}>{t('Check mismatch')}</span>
                            )}
                        </div>
                    </div>
                    <div className="sn-card hrm-kpi">
                        <div className="hrm-kpi-lbl">{t('Delivered (This)')}</div>
                        <div className="hrm-kpi-val green sn-mono">{fmtNum(summary.bought)}</div>
                        <div className="hrm-kpi-sub">{fmt(summary.delivered_sales)}</div>
                    </div>
                    <div className="sn-card hrm-kpi">
                        <div className="hrm-kpi-lbl">{t('Other SMS')}</div>
                        <div className="hrm-kpi-val sn-mono">{fmtNum(summary.bought_other)}</div>
                    </div>
                    <div className="sn-card hrm-kpi">
                        <div className="hrm-kpi-lbl">{t('Pending')}</div>
                        <div className="hrm-kpi-val sn-mono">{fmtNum(summary.pending)}</div>
                    </div>
                    <div className="sn-card hrm-kpi">
                        <div className="hrm-kpi-lbl">{t('Cancel / Return')}</div>
                        <div className="hrm-kpi-val sn-mono">{fmtNum(summary.cancel_return)}</div>
                    </div>
                    <div className="sn-card hrm-kpi">
                        <div className="hrm-kpi-lbl">{t('Not Bought')}</div>
                        <div className="hrm-kpi-val sn-mono">{fmtNum(summary.not_bought)}</div>
                    </div>
                </div>

                <div className="sn-card" style={{ padding: '12px 16px', marginBottom: 14, fontSize: 13 }}>
                    <b>{t('Message sent')}:</b> {campaign.message}
                    <div className="hrm-muted" style={{ marginTop: 4 }}>
                        {t('Attribution window')}: {campaign.window_days} {t('days')} · {t('Failed/Unknown')}: {fmtNum(summary.failed)} · {t('Skipped')}: {fmtNum(summary.skipped)}
                    </div>
                </div>

                {control && control.enabled && (
                    <div className="sn-card" style={{ padding: '12px 16px', marginBottom: 14, fontSize: 13 }}>
                        <b>{t('Control Group Lift')}:</b>{' '}
                        {control.reliable ? (
                            <span className="hrm-chip green">
                                {control.lift_pct > 0 ? '+' : ''}{control.lift_pct}% ({t('Sent')}: {control.sent_rate}% vs {t('Control')}: {control.control_rate}%)
                            </span>
                        ) : (
                            <span className="hrm-chip amber">ফল ভরসাযোগ্য হওয়ার মতো যথেষ্ট customer নেই</span>
                        )}
                    </div>
                )}

                {coupon_outside.length > 0 && (
                    <div className="sn-card" style={{ padding: '12px 16px', marginBottom: 14, fontSize: 13 }}>
                        <b>{t('Coupon orders from outside recipient list')} ({coupon_outside.length}):</b>
                        <div style={{ marginTop: 6, display: 'flex', flexWrap: 'wrap', gap: 8 }}>
                            {coupon_outside.map((co) => (
                                <Link key={co.order_id} href={`/orders/${co.order_id}`} className="hrm-chip blue" style={{ textDecoration: 'none' }}>
                                    {co.invoice_no} · {co.phone} · {fmt(co.total)} ({co.status})
                                </Link>
                            ))}
                        </div>
                    </div>
                )}

                <div className="hrm-tabs" role="tablist" style={{ flexWrap: 'wrap' }}>
                    {TABS.map(([key, label]) => (
                        <button
                            key={key}
                            type="button"
                            role="tab"
                            aria-selected={tab === key}
                            className={`hrm-tab${tab === key ? ' act' : ''}`}
                            onClick={() => setTab(key)}
                        >
                            {label}
                            <span className="hrm-tab-count sn-mono">{fmtNum(countForTab(key))}</span>
                        </button>
                    ))}
                </div>

                <div className="sn-card cust-list-card">
                    <div className="cust-tbl-desktop">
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
                                                <Link href={`/orders/${row.order_id}`} className="hrm-chip green" style={{ textDecoration: 'none' }}>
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
                                            <div style={{ display: 'flex', gap: 6, flexWrap: 'wrap' }}>
                                                <a href={`tel:+${row.phone}`} className="sn-btn sn-btn-ghost" title={t('Call')}>
                                                    <Phone size={13} />
                                                </a>
                                                {row.customer_id && (
                                                    <Link href={`/customers/${row.customer_id}`} className="sn-btn sn-btn-ghost" title={t('Customer profile')}>
                                                        <User size={13} />
                                                    </Link>
                                                )}
                                                {row.conversation_id && (
                                                    <Link href={`/messages/inbox?conversation=${row.conversation_id}`} className="sn-btn sn-btn-ghost" title={t('Open chat')}>
                                                        <MessageSquare size={13} />
                                                    </Link>
                                                )}
                                                {tab === 'not_bought' && (
                                                    <button type="button" className="sn-btn sn-btn-ghost" onClick={() => openReason(row)}>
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
                                    <a href={`tel:+${row.phone}`} className="sn-btn sn-btn-ghost">
                                        <Phone size={14} />
                                    </a>
                                </div>
                                <div className="cust-mob-foot">
                                    {row.invoice_no ? (
                                        <span className="hrm-chip green">{row.invoice_no} · {fmt(row.order_total)}</span>
                                    ) : row.reason_label ? (
                                        <span className="hrm-chip amber">{row.reason_label}</span>
                                    ) : tab === 'failed' ? (
                                        <span className="hrm-chip red">{row.error || row.status}</span>
                                    ) : tab === 'skipped' ? (
                                        <span className="hrm-chip grey">{row.skip_reason || row.status}</span>
                                    ) : (
                                        <button type="button" className="sn-btn sn-btn-ghost" onClick={() => openReason(row)}>
                                            {t('Set reason')}
                                        </button>
                                    )}
                                </div>
                            </div>
                        ))}
                    </div>
                </div>
            </div>

            {reasonModal && (
                <div className="sn-modal-bg" role="dialog" aria-modal="true">
                    <div className="sn-modal" style={{ maxWidth: 460 }}>
                        <div className="sn-modal-head">
                            <h4>{t('Why did they not buy?')} - {reasonModal.name}</h4>
                            <button type="button" className="sn-btn sn-btn-ghost" onClick={() => setReasonModal(null)}><X size={16} /></button>
                        </div>
                        <div className="sn-modal-body" style={{ display: 'grid', gap: 12 }}>
                            <div style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'center' }}>
                                <span className="sn-mono hrm-muted">{reasonModal.phone}</span>
                                <button type="button" className="sn-btn sn-btn-ghost" disabled={suggesting} onClick={runSuggest}>
                                    <Sparkles size={14} /> {suggesting ? t('Checking...') : t('Suggest from history')}
                                </button>
                            </div>
                            {aiEvidence && (
                                <div style={{ fontSize: 12.5, padding: '8px 10px', borderRadius: 8, background: '#F5F3FF', color: '#411550' }}>
                                    <AlertCircle size={13} style={{ display: 'inline', marginRight: 5 }} /> {aiEvidence}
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
                        </div>
                        <div className="sn-modal-foot">
                            <button type="button" className="sn-btn sn-btn-ghost" onClick={() => setReasonModal(null)}>{t('Cancel')}</button>
                            <button type="button" className="sn-btn sn-btn-primary" onClick={saveReason}>{t('Save Reason')}</button>
                        </div>
                    </div>
                </div>
            )}

            {followModal && (
                <div className="sn-modal-bg" role="dialog" aria-modal="true">
                    <div className="sn-modal" style={{ maxWidth: 480 }}>
                        <div className="sn-modal-head">
                            <h4>{t('Follow-up Non-buyers')}</h4>
                            <button type="button" className="sn-btn sn-btn-ghost" onClick={() => setFollowModal(false)}><X size={16} /></button>
                        </div>
                        <div className="sn-modal-body" style={{ display: 'grid', gap: 12 }}>
                            <div className="hrm-muted" style={{ fontSize: 13 }}>
                                {t('Customers who ordered after this campaign started will be excluded automatically right before sending.')}
                            </div>
                            <div className="hrm-fld">
                                <label>{t('Message')}</label>
                                <textarea className="sn-input hrm-textarea" rows={4} value={followMsg} onChange={(e) => setFollowMsg(e.target.value)} placeholder={t('Write a short reminder. Use {name} for personalization.')} />
                                <div className="hrm-muted sn-mono" style={{ fontSize: 12, marginTop: 4 }}>
                                    {followStats.encoding.toUpperCase()} · {followStats.units} units · {Math.max(1, followStats.parts)} part
                                </div>
                            </div>
                            <div className="hrm-fld">
                                <label>{t('Coupon code (optional)')}</label>
                                <input className="sn-input" value={followCoupon} onChange={(e) => setFollowCoupon(e.target.value)} placeholder="FEST10" />
                            </div>
                        </div>
                        <div className="sn-modal-foot">
                            <button type="button" className="sn-btn sn-btn-ghost" onClick={() => setFollowModal(false)}>{t('Cancel')}</button>
                            <button type="button" className="sn-btn sn-btn-primary" disabled={!followMsg.trim()} onClick={sendFollowUp}>
                                <Send size={14} /> {t('Send Follow-up')}
                            </button>
                        </div>
                    </div>
                </div>
            )}
        </AppLayout>
    );
}
