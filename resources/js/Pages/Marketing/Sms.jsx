import { Head, Link, router } from '@inertiajs/react';
import { useMemo, useState } from 'react';
import {
    AlertTriangle,
    CheckCircle2,
    Info,
    MessageSquareText,
    Pause,
    Play,
    Send,
    ShieldBan,
    ShieldCheck,
    Smartphone,
    Sparkles,
    Tag,
    Trash2,
    UserPlus,
    Wallet,
    X,
    XCircle,
} from 'lucide-react';
import AppLayout from '@/Layouts/AppLayout';
import MarketingStudioNav from '@/Components/MarketingStudioNav';
import ModuleSettingsShortcut from '@/Components/ModuleSettingsShortcut';
import { confirmDialog } from '@/lib/confirm';
import { Verdict, fmt, fmtNum } from './parts';
import { t } from '@/lib/i18n';
import { buildSmsPreview, calculateSmsMetrics } from '@/lib/step10Modules';

function makeIdempotencyKey() {
    return `camp-${Date.now()}-${Math.random().toString(36).slice(2, 10)}`;
}

export default function Sms({
    balance = 0,
    rate = 0,
    channel_mode = 'own',
    platform_rate_configured = false,
    wallet_summary = null,
    success_rate = null,
    audiences = [],
    selected_audience = '',
    dnd_count = 0,
    opt_outs = [],
    templates = [],
    coupons = [],
    campaigns = [],
}) {
    const isPlatformMode = channel_mode === 'platform';
    const defaultAudKey = selected_audience && audiences.some((a) => a.key === selected_audience)
        ? selected_audience
        : (audiences.find((a) => a.key === 'dormant_60d')?.key || audiences[0]?.key || '');

    const [audKey, setAudKey] = useState(defaultAudKey);
    const [message, setMessage] = useState('');
    const [coupon, setCoupon] = useState('');
    const [sentNotice, setSentNotice] = useState('');
    const [idemKey, setIdemKey] = useState(() => makeIdempotencyKey());
    const [sending, setSending] = useState(false);

    const [suggestions, setSuggestions] = useState([]);
    const [suggestBusy, setSuggestBusy] = useState(false);
    const [suggestGoal, setSuggestGoal] = useState('promo');
    const [suggestProduct, setSuggestProduct] = useState('');

    const [blockModal, setBlockModal] = useState(false);
    const [blockPhone, setBlockPhone] = useState('');
    const [blockReason, setBlockReason] = useState('');

    const aud = audiences.find((a) => a.key === audKey) || { count: 0, sendable: 0, label: '' };
    const selectedCoupon = coupons.find((c) => c.code === coupon) || null;
    const preview = useMemo(
        () => buildSmsPreview(message, coupon, selectedCoupon?.discount_label || ''),
        [message, coupon, selectedCoupon],
    );
    const metrics = useMemo(
        () => calculateSmsMetrics(preview, isPlatformMode ? rate : 0, aud.sendable, isPlatformMode ? balance : Number.MAX_SAFE_INTEGER),
        [preview, rate, isPlatformMode, aud.sendable, balance],
    );

    const pickTemplate = (id) => {
        const tpl = templates.find((x) => String(x.id) === String(id));
        if (tpl) {
            setMessage(tpl.body);
            setIdemKey(makeIdempotencyKey());
        }
    };

    const runSuggestCopy = async () => {
        setSuggestBusy(true);
        const token = document.querySelector('meta[name="csrf-token"]')?.content || '';
        try {
            const res = await fetch('/marketing/sms/suggest-copy', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': token,
                    'X-Requested-With': 'XMLHttpRequest',
                },
                body: JSON.stringify({
                    goal: suggestGoal,
                    product_name: suggestProduct,
                    coupon_code: coupon || '',
                }),
            });
            const json = await res.json();
            setSuggestions(json.options || []);
        } finally {
            setSuggestBusy(false);
        }
    };

    const loadFestivalDrafts = () => {
        router.post('/marketing/sms/festival-drafts', {}, { preserveScroll: true });
    };

    const addBlock = (e) => {
        e.preventDefault();
        if (!blockPhone.trim()) return;
        router.post('/marketing/opt-out', { phone: blockPhone, reason: blockReason }, {
            preserveScroll: true,
            onSuccess: () => { setBlockPhone(''); setBlockReason(''); },
        });
    };

    const removeBlock = async (id) => {
        if (await confirmDialog(t('Allow this number to receive SMS again?'))) {
            router.delete(`/marketing/opt-out/${id}`, { preserveScroll: true });
        }
    };

    const cannotSendPlatform = isPlatformMode && !platform_rate_configured;
    const walletInsufficient = isPlatformMode && metrics.insufficientBalance;

    const send = () => {
        if (sending || cannotSendPlatform || walletInsufficient) return;
        setSending(true);
        router.post(
            '/marketing/sms/send',
            {
                audience_key: audKey,
                message,
                coupon: coupon || null,
                idempotency_key: idemKey,
            },
            {
                preserveScroll: true,
                onSuccess: () => {
                    setSentNotice(t('Campaign submitted for :count people.', { count: fmtNum(aud.sendable) }));
                    setIdemKey(makeIdempotencyKey());
                },
                onFinish: () => setSending(false),
            },
        );
    };

    const campaignAction = (id, action) => {
        router.post(`/marketing/campaigns/${id}/${action}`, {}, { preserveScroll: true });
    };

    const fillPct = Math.min(100, Math.round((metrics.chars / Math.max(1, metrics.currentPartLimit)) * 100));

    const statusBadge = (c) => {
        if (c.status === 'draft') return <span className="hrm-chip grey">{t('Draft')}</span>;
        if (c.status === 'queued') return <span className="hrm-chip blue">{t('Queued')}</span>;
        if (c.status === 'sending') return <span className="hrm-chip amber">{t('Sending')}</span>;
        if (c.status === 'paused') return <span className="hrm-chip amber">{t('Paused')}</span>;
        if (c.status === 'cancelled') return <span className="hrm-chip grey">{t('Cancelled')}</span>;
        if (c.status === 'not_sent' || c.recipients === 0) return <span className="hrm-chip grey">{t('No SMS sent')}</span>;
        return <Verdict profit={c.profit} />;
    };

    return (
        <AppLayout title={t('Send SMS')}>
            <Head title={t('Marketing - Send SMS')} />
            <div className="sn-page mkt-page">
                <div className="sn-page-head">
                    <div>
                        <h1 className="sn-page-title">{t('Send SMS')}</h1>
                        <p className="sn-page-sub">
                            {t('Send an offer or update in 3 simple steps. Reports automatically track who bought after reading your SMS.')}
                        </p>
                    </div>
                    <div className="hrm-head-actions">
                        <Link href="/marketing/coupons" className="sn-btn sn-btn-secondary">
                            <Tag size={14} /> {t('Coupons')} ({fmtNum(coupons.length)})
                        </Link>
                        <button type="button" className="sn-btn sn-btn-secondary" onClick={() => setBlockModal(true)}>
                            <ShieldBan size={14} /> {t('Blocked SMS List')} ({fmtNum(dnd_count)})
                        </button>
                        <ModuleSettingsShortcut href="/settings?group=api&tab=sms" label={t('SMS Settings')} />
                    </div>
                </div>

                <MarketingStudioNav active="campaigns" />

                <div className="mkt-gateway-banner">
                    <ShieldCheck size={16} strokeWidth={2} />
                    <span>
                        {isPlatformMode ? (
                            <>
                                <b>{t('Scalenow SMS mode')}</b>{' - '}
                                {platform_rate_configured
                                    ? t('Charged from your prepaid Scalenow SMS wallet at ৳:rate per part. Failed SMS refund automatically.', { rate: Number(rate || 0).toFixed(2) })
                                    : t('Admin price is not set yet. Sending is disabled until Admin sets the price.')}
                            </>
                        ) : (
                            <>
                                <b>{t('Own Provider mode')}</b>{' - '}
                                {t('SMS charges go directly to your own SMS gateway account. Scalenow Bd never deducts from your wallet in this mode.')}
                            </>
                        )}
                    </span>
                </div>

                <div className="mkt-kpi-grid">
                    <div className="sn-card hrm-kpi">
                        <div className="hrm-kpi-top">
                            <span className="hrm-kpi-lbl">{t('SMS balance')}</span>
                            <span className="hrm-kpi-ic violet"><Wallet size={16} /></span>
                        </div>
                        <div className="hrm-kpi-val sn-mono">{fmt(balance)}</div>
                        <div className="hrm-kpi-sub">
                            {isPlatformMode && Number(wallet_summary?.active_reserve_paisa || 0) > 0
                                ? t('Reserved: :amt', { amt: fmt(Number(wallet_summary.active_reserve_paisa) / 100) })
                                : (isPlatformMode ? t('Available prepaid balance') : t('Untouched in Own Provider mode'))}
                        </div>
                    </div>

                    <div className="sn-card hrm-kpi">
                        <div className="hrm-kpi-top">
                            <span className="hrm-kpi-lbl">{t('Per SMS part rate')}</span>
                            <span className="hrm-kpi-ic blue"><MessageSquareText size={16} /></span>
                        </div>
                        <div className="hrm-kpi-val sn-mono">
                            {isPlatformMode
                                ? (platform_rate_configured ? `৳${Number(rate || 0).toFixed(2)}` : t('Not set'))
                                : t('Own bill')}
                        </div>
                        <div className="hrm-kpi-sub">
                            {isPlatformMode ? t('Set by Platform Admin') : t('Billed directly by your gateway')}
                        </div>
                    </div>

                    <div className="sn-card hrm-kpi">
                        <div className="hrm-kpi-top">
                            <span className="hrm-kpi-lbl">{t('Delivery success')}</span>
                            <span className="hrm-kpi-ic green"><CheckCircle2 size={16} /></span>
                        </div>
                        <div className="hrm-kpi-val green sn-mono">
                            {success_rate === null ? '-' : `${success_rate}%`}
                        </div>
                        <div className="hrm-kpi-sub">{t('of SMS sent last month went successfully')}</div>
                    </div>
                </div>

                {sentNotice && <div className="hrm-inline-ok">{sentNotice}</div>}

                {/* Step 1: Audience */}
                <div className="sn-card mkt-step-card">
                    <div className="mkt-step-head">
                        <span className="mkt-step-num sn-mono">1</span>
                        <div>
                            <h4>{t('Step 1 · Who will you send to?')}</h4>
                            <p>
                                {t(':count blocked numbers are skipped automatically.', { count: fmtNum(dnd_count) })}
                            </p>
                        </div>
                    </div>
                    <div className="mkt-aud-grid">
                        {audiences.map((a) => {
                            const sel = a.key === audKey;
                            return (
                                <button
                                    key={a.key}
                                    type="button"
                                    className={`mkt-aud-btn${sel ? ' sel' : ''}`}
                                    onClick={() => {
                                        setAudKey(a.key);
                                        setIdemKey(makeIdempotencyKey());
                                    }}
                                >
                                    <span className="mkt-aud-lbl">{t(a.label)}</span>
                                    <span className="mkt-aud-cnt sn-mono">
                                        {t(':count sendable', { count: fmtNum(a.sendable) })}
                                        {a.sendable !== a.count ? ` / ${fmtNum(a.count)}` : ''}
                                    </span>
                                </button>
                            );
                        })}
                    </div>
                </div>

                {/* Step 2: Message */}
                <div className="sn-card mkt-step-card">
                    <div className="mkt-step-head">
                        <span className="mkt-step-num sn-mono">2</span>
                        <div>
                            <h4>{t('Step 2 · What will you write?')}</h4>
                            <p>{t('Bangla uses 70 chars first (67/part after); English uses 145 chars per part.')}</p>
                        </div>
                    </div>

                    <div className="mkt-composer-grid">
                        <div className="mkt-composer-left">
                            <div className="hrm-fld">
                                <label>{t('Ready templates')}</label>
                                <select className="sn-input" defaultValue="" onChange={(e) => pickTemplate(e.target.value)}>
                                    <option value="">{t('Pick a ready template, or write your own below')}</option>
                                    {templates.map((tpl) => (
                                        <option key={tpl.id} value={tpl.id}>{tpl.name}</option>
                                    ))}
                                </select>
                            </div>

                            <div className="hrm-fld" style={{ marginTop: 12 }}>
                                <label>{t('SMS message')}</label>
                                <textarea
                                    className="sn-input hrm-textarea"
                                    rows={4}
                                    value={message}
                                    onChange={(e) => {
                                        setMessage(e.target.value);
                                        setIdemKey(makeIdempotencyKey());
                                    }}
                                    placeholder={t('Write here. Use {name} to automatically insert the customer name.')}
                                />
                            </div>

                            <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap', alignItems: 'center', marginTop: 10 }}>
                                <select className="sn-input" style={{ maxWidth: 145 }} value={suggestGoal} onChange={(e) => setSuggestGoal(e.target.value)}>
                                    <option value="promo">{t('Promo')}</option>
                                    <option value="new_arrival">{t('New Arrival')}</option>
                                    <option value="winback">{t('Win-back')}</option>
                                    <option value="reminder">{t('Reminder')}</option>
                                </select>
                                <input className="sn-input" style={{ maxWidth: 185 }} value={suggestProduct} onChange={(e) => setSuggestProduct(e.target.value)} placeholder={t('Product name (optional)')} />
                                <button type="button" className="sn-btn sn-btn-secondary" disabled={suggestBusy} onClick={runSuggestCopy}>
                                    <Sparkles size={14} /> {suggestBusy ? t('Generating...') : t('Suggest copy')}
                                </button>
                                <button type="button" className="sn-btn sn-btn-secondary" onClick={loadFestivalDrafts}>
                                    {t('Festival drafts')}
                                </button>
                            </div>

                            {suggestions.length > 0 && (
                                <div style={{ display: 'grid', gap: 6, marginTop: 10 }}>
                                    {suggestions.map((opt, idx) => (
                                        <button
                                            key={idx}
                                            type="button"
                                            className="mkt-aud-btn"
                                            style={{ flexDirection: 'row', justifyContent: 'space-between', alignItems: 'center', gap: 10 }}
                                            onClick={() => { setMessage(opt.text); setIdemKey(makeIdempotencyKey()); }}
                                        >
                                            <span style={{ fontSize: 13 }}>{opt.text}</span>
                                            <span className="hrm-chip blue sn-mono">{opt.parts} {t('part')}</span>
                                        </button>
                                    ))}
                                </div>
                            )}

                            <div className={`mkt-meter-box${metrics.isUnicode ? ' unicode' : ''}`} style={{ marginTop: 12 }}>
                                <div className="mkt-meter-top">
                                    <span className={`hrm-chip ${metrics.isUnicode ? 'amber' : 'blue'}`}>
                                        {metrics.isUnicode ? t('Bangla / Unicode (70/67 chars)') : t('English / GSM-7 (145 chars/part)')}
                                    </span>
                                    <span className="sn-mono mkt-meter-counts">
                                        <b>{t(':chars chars · :parts part', { chars: metrics.chars, parts: metrics.parts })}</b>
                                        {' · '}
                                        {t(':left left in this part', { left: metrics.remainingInPart })}
                                    </span>
                                </div>
                                <div className="mkt-meter-bar">
                                    <i
                                        style={{
                                            width: `${fillPct}%`,
                                            background: metrics.parts > 2 ? 'var(--bad)' : metrics.parts > 1 ? 'var(--warn)' : 'var(--ok)',
                                        }}
                                    />
                                </div>
                                {metrics.isUnicode && metrics.parts > 1 && (
                                    <div className="mkt-meter-note">
                                        <Info size={13} strokeWidth={2} />
                                        <span>{t('Longer than 70 chars uses :parts SMS parts. Shorten to reduce cost.', { parts: metrics.parts })}</span>
                                    </div>
                                )}
                            </div>

                            <div className="mkt-coupon-row">
                                <label className="mkt-coupon-lbl">
                                    <Tag size={14} /> {t('Add Coupon:')}
                                </label>
                                <select
                                    className="sn-input"
                                    style={{ maxWidth: 230 }}
                                    value={coupon}
                                    onChange={(e) => {
                                        setCoupon(e.target.value);
                                        setIdemKey(makeIdempotencyKey());
                                    }}
                                >
                                    <option value="">{t('No coupon')}</option>
                                    {coupons.map((cp) => (
                                        <option key={cp.id} value={cp.code}>
                                            {cp.code} - {cp.discount_label}
                                        </option>
                                    ))}
                                </select>
                                <Link href="/marketing/coupons" className="sn-btn sn-btn-secondary sn-btn-sm">
                                    <Tag size={13} /> {t('Create / Manage Coupons')}
                                </Link>
                            </div>
                        </div>

                        <div className="mkt-phone-wrap">
                            <div className="mkt-phone-frame">
                                <div className="mkt-phone-bar">
                                    <Smartphone size={13} />
                                    <span>{t("How it will go to the customer's phone")}</span>
                                </div>
                                <div className="mkt-phone-body">
                                    <div className="mkt-sms-bubble">
                                        {preview || t('It will show here as you write...')}
                                    </div>
                                    <div className="mkt-phone-meta sn-mono">
                                        {metrics.isUnicode ? t('Unicode') : 'GSM-7'} · {metrics.chars}/{metrics.currentPartLimit} · {metrics.parts} {t('SMS')}
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                {/* Step 3: Cost & Launch */}
                <div className="sn-card mkt-step-card">
                    <div className="mkt-step-head">
                        <span className="mkt-step-num sn-mono">3</span>
                        <div>
                            <h4>{t('Step 3 · Review & Send')}</h4>
                            <p>{t('Check recipient count and parts before sending.')}</p>
                        </div>
                    </div>

                    <div className="mkt-cost-row">
                        <div className="mkt-cost-item">
                            <span>{t('Recipients')}</span>
                            <b className="sn-mono">{t(':count people', { count: fmtNum(aud.sendable) })}</b>
                        </div>
                        <div className="mkt-cost-item">
                            <span>{t('Per person')}</span>
                            <b className="sn-mono">
                                {isPlatformMode ? `${metrics.parts} ${t('part')} (${fmt(metrics.costPerRecipient)})` : `${metrics.parts} ${t('part')}`}
                            </b>
                        </div>
                        <div className="mkt-cost-item highlight">
                            <span>{t('Total')}</span>
                            <b className="sn-mono">
                                {isPlatformMode ? fmt(metrics.totalCost) : `${fmtNum(metrics.parts * aud.sendable)} ${t('parts')}`}
                            </b>
                        </div>
                        {isPlatformMode && (
                            <div className="mkt-cost-item">
                                <span>{t('Balance left after sending')}</span>
                                <b className="sn-mono" style={{ color: walletInsufficient ? 'var(--bad)' : undefined }}>
                                    {fmt(metrics.balanceAfter)}
                                </b>
                            </div>
                        )}
                        <button
                            type="button"
                            className="sn-btn sn-btn-primary mkt-send-btn"
                            disabled={sending || !message.trim() || aud.sendable === 0 || cannotSendPlatform || walletInsufficient}
                            onClick={send}
                        >
                            <Send size={15} strokeWidth={2} /> {sending ? t('Sending...') : t('Send Campaign')}
                        </button>
                    </div>

                    {cannotSendPlatform && (
                        <div className="hrm-policy-banner red">
                            <AlertTriangle size={16} strokeWidth={2} />
                            <div>{t('Admin price not set. Switch to Own Provider in SMS Settings or wait for Admin to configure the rate.')}</div>
                        </div>
                    )}

                    {walletInsufficient && (
                        <div className="hrm-policy-banner red">
                            <AlertTriangle size={16} strokeWidth={2} />
                            <div>
                                {t('Not enough balance (short by :amount). Shorten the message or choose a smaller group.', { amount: fmt(metrics.shortfall) })}
                            </div>
                        </div>
                    )}
                </div>

                {/* Previous Campaigns */}
                <div className="sn-card cust-list-card">
                    <div className="hrm-payroll-head">
                        <div>
                            <h4>{t('Previous Campaigns')}</h4>
                            <p>{t('Click any campaign to see who bought and who did not.')}</p>
                        </div>
                    </div>

                    <div className="cust-tbl-desktop sn-table-wrap">
                        <table className="sn-table cust-table">
                            <thead>
                                <tr>
                                    <th>{t('Campaign')}</th>
                                    <th>{t('Sent to')}</th>
                                    <th className="num">{t('Cost')}</th>
                                    <th className="num">{t('Orders')}</th>
                                    <th>{t('Result')}</th>
                                </tr>
                            </thead>
                            <tbody>
                                {campaigns.map((c) => (
                                    <tr key={c.id}>
                                        <td>
                                            <Link href={`/marketing/campaigns/${c.id}`} style={{ fontWeight: 600, color: 'var(--sn-acc)', textDecoration: 'none' }}>
                                                {c.name}
                                            </Link>
                                            <div className="hrm-person-sub sn-mono">{c.date} · {t(c.audience_label)}</div>
                                        </td>
                                        <td>
                                            <div>{t(':count people', { count: fmtNum(c.sent_count ?? c.recipients) })}</div>
                                            {(c.failed_count > 0 || c.skipped_optout > 0 || c.skipped_cap > 0) && (
                                                <div className="hrm-person-sub sn-mono">
                                                    {c.failed_count > 0 ? `${t('Failed')}: ${c.failed_count} · ` : ''}
                                                    {c.skipped_optout > 0 ? `${t('Blocked')}: ${c.skipped_optout} · ` : ''}
                                                    {c.skipped_cap > 0 ? `${t('Limit')}: ${c.skipped_cap}` : ''}
                                                </div>
                                            )}
                                        </td>
                                        <td className="num sn-mono">{c.mode === 'platform' ? fmt(c.total_cost) : t('Own bill')}</td>
                                        <td className="num sn-mono">
                                            <b>{fmtNum(c.orders)}</b> · {fmt(c.sales)}
                                        </td>
                                        <td>
                                            <div className="hrm-row-actions">
                                                {statusBadge(c)}
                                                <Link href={`/marketing/campaigns/${c.id}`} className="sn-btn sn-btn-secondary sn-btn-sm">
                                                    {t('Who bought')}
                                                </Link>
                                                {(c.status === 'queued' || c.status === 'sending') && (
                                                    <>
                                                        <button type="button" className="sn-btn sn-btn-sm" title={t('Pause')} onClick={() => campaignAction(c.id, 'pause')}>
                                                            <Pause size={13} />
                                                        </button>
                                                        <button type="button" className="sn-btn sn-btn-sm hrm-btn-bad" title={t('Cancel')} onClick={() => campaignAction(c.id, 'cancel')}>
                                                            <XCircle size={13} />
                                                        </button>
                                                    </>
                                                )}
                                                {c.status === 'paused' && (
                                                    <>
                                                        <button type="button" className="sn-btn sn-btn-sm sn-btn-publish" title={t('Resume')} onClick={() => campaignAction(c.id, 'resume')}>
                                                            <Play size={13} />
                                                        </button>
                                                        <button type="button" className="sn-btn sn-btn-sm hrm-btn-bad" title={t('Cancel')} onClick={() => campaignAction(c.id, 'cancel')}>
                                                            <XCircle size={13} />
                                                        </button>
                                                    </>
                                                )}
                                            </div>
                                        </td>
                                    </tr>
                                ))}
                                {campaigns.length === 0 && (
                                    <tr>
                                        <td colSpan={5} className="hrm-empty-cell">{t('No campaign has been sent yet.')}</td>
                                    </tr>
                                )}
                            </tbody>
                        </table>
                    </div>

                    <div className="cust-mob-list">
                        {campaigns.map((c) => (
                            <div key={c.id} className="cust-mob-card">
                                <div className="cust-mob-top">
                                    <div>
                                        <Link href={`/marketing/campaigns/${c.id}`} style={{ fontWeight: 700, color: 'var(--sn-acc)', textDecoration: 'none' }}>
                                            {c.name}
                                        </Link>
                                        <div className="hrm-person-sub sn-mono">{c.date} · {fmtNum(c.sent_count ?? c.recipients)} {t('people')}</div>
                                    </div>
                                    <b className="sn-mono">{c.mode === 'platform' ? fmt(c.total_cost) : t('Own bill')}</b>
                                </div>
                                <div className="cust-mob-foot">
                                    <span className="sn-mono">{fmtNum(c.orders)} {t('orders')} · {fmt(c.sales)}</span>
                                    <Link href={`/marketing/campaigns/${c.id}`} className="sn-btn sn-btn-secondary sn-btn-sm">{t('Who bought')}</Link>
                                </div>
                            </div>
                        ))}
                        {campaigns.length === 0 && (
                            <div className="cust-empty-inline">{t('No campaign has been sent yet.')}</div>
                        )}
                    </div>
                </div>
            </div>

            {blockModal && (
                <div className="hrm-modal-overlay" role="presentation" onClick={() => setBlockModal(false)}>
                    <div className="cust-modal" role="dialog" aria-modal="true" style={{ maxWidth: 540 }} onClick={(e) => e.stopPropagation()}>
                        <div className="cust-modal-head">
                            <h3>{t('Blocked SMS List')}</h3>
                            <button type="button" className="sn-btn sn-btn-sm" onClick={() => setBlockModal(false)}><X size={15} /></button>
                        </div>
                        <div className="cust-modal-form">
                            <p className="hrm-muted" style={{ fontSize: 13, margin: 0 }}>
                                {t('Add numbers of customers who asked not to receive offer SMS.')}
                            </p>
                            <form style={{ display: 'flex', gap: 8, flexWrap: 'wrap' }} onSubmit={addBlock}>
                                <input className="sn-input" style={{ maxWidth: 180 }} value={blockPhone} onChange={(e) => setBlockPhone(e.target.value)} placeholder="01... / 8801..." required />
                                <input className="sn-input" style={{ flex: 1, minWidth: 140 }} value={blockReason} onChange={(e) => setBlockReason(e.target.value)} placeholder={t('Reason (optional)')} />
                                <button type="submit" className="sn-btn sn-btn-primary">
                                    <UserPlus size={14} /> {t('Add')}
                                </button>
                            </form>

                            <div style={{ maxHeight: 280, overflowY: 'auto', display: 'grid', gap: 6 }}>
                                {opt_outs.map((o) => (
                                    <div key={o.id} className="mkt-drawer-cu" style={{ flexDirection: 'row', alignItems: 'center', justifyContent: 'space-between' }}>
                                        <div>
                                            <div className="sn-mono" style={{ fontWeight: 600 }}>{o.phone}</div>
                                            {o.reason && <div className="hrm-muted" style={{ fontSize: 12 }}>{o.reason}</div>}
                                        </div>
                                        <button type="button" className="sn-btn sn-btn-sm hrm-btn-bad" onClick={() => removeBlock(o.id)}>
                                            <Trash2 size={13} /> {t('Remove')}
                                        </button>
                                    </div>
                                ))}
                                {opt_outs.length === 0 && (
                                    <div className="cust-empty-inline">{t('No numbers on the blocked list yet.')}</div>
                                )}
                            </div>
                        </div>
                    </div>
                </div>
            )}
        </AppLayout>
    );
}
