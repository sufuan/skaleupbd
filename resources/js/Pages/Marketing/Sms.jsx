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
    ShieldCheck,
    Smartphone,
    Sparkles,
    Tag,
    Wallet,
    XCircle,
} from 'lucide-react';
import AppLayout from '@/Layouts/AppLayout';
import MarketingStudioNav from '@/Components/MarketingStudioNav';
import ModuleSettingsShortcut from '@/Components/ModuleSettingsShortcut';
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
    dnd_count = 0,
    templates = [],
    coupons = [],
    campaigns = [],
}) {
    const isPlatformMode = channel_mode === 'platform';
    const [audKey, setAudKey] = useState(
        audiences.find((a) => a.key === 'bought_30d')?.key || audiences[0]?.key || '',
    );
    const [message, setMessage] = useState('');
    const [coupon, setCoupon] = useState('');
    const [controlEnabled, setControlEnabled] = useState(false);
    const [controlPct, setControlPct] = useState(10);
    const [sentNotice, setSentNotice] = useState('');
    const [idemKey, setIdemKey] = useState(() => makeIdempotencyKey());
    const [sending, setSending] = useState(false);
    const [suggestions, setSuggestions] = useState([]);
    const [suggestBusy, setSuggestBusy] = useState(false);
    const [suggestGoal, setSuggestGoal] = useState('promo');
    const [suggestProduct, setSuggestProduct] = useState('');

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
                control_enabled: controlEnabled,
                control_pct: Number(controlPct) || 10,
            },
            {
                preserveScroll: true,
                onSuccess: () => {
                    setSentNotice(
                        t('Campaign submitted for :count people.', { count: fmtNum(aud.sendable) }),
                    );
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
        if (c.status === 'queued') return <span className="hrm-chip blue">{t('Queued')}</span>;
        if (c.status === 'sending') return <span className="hrm-chip amber">{t('Sending')}</span>;
        if (c.status === 'paused') return <span className="hrm-chip amber">{t('Paused')}</span>;
        if (c.status === 'cancelled') return <span className="hrm-chip grey">{t('Cancelled')}</span>;
        if (c.status === 'not_sent' || c.recipients === 0) return <span className="hrm-chip grey">{t('No SMS sent')}</span>;
        return <Verdict profit={c.profit} />;
    };

    return (
        <AppLayout title={t('SMS Marketing')}>
            <Head title={t('Marketing - SMS Marketing')} />
            <div className="sn-page mkt-page">
                <div className="sn-page-head">
                    <div>
                        <h1 className="sn-page-title">{t('SMS Marketing')}</h1>
                        <p className="sn-page-sub">
                            {t('Send a campaign in 3 steps - who you will send to, what you will write, how much it will cost. All the accounts are in front of your eyes before sending.')}
                        </p>
                    </div>
                    <ModuleSettingsShortcut href="/settings?group=api&tab=sms" label={t('SMS Settings')} />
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
                            <span className="hrm-kpi-lbl">{isPlatformMode ? t('Scalenow SMS wallet') : t('Wallet balance')}</span>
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
                                {t(':count people who said "do not send again" are removed on their own - it will never go to them.', {
                                    count: fmtNum(dnd_count),
                                })}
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
                                        {t(':count people', { count: fmtNum(a.count) })}
                                        {a.sendable !== a.count ? ` · ${fmtNum(a.sendable)} ${t('sendable')}` : ''}
                                    </span>
                                </button>
                            );
                        })}
                        {audiences.length === 0 && (
                            <span className="hrm-muted" style={{ fontSize: 13.5 }}>
                                {t('No customer audiences available yet.')}
                            </span>
                        )}
                    </div>
                </div>

                {/* Step 2: Message + 145 GSM-7 / 70-67 Unicode Meter */}
                <div className="sn-card mkt-step-card">
                    <div className="mkt-step-head">
                        <span className="mkt-step-num sn-mono">2</span>
                        <div>
                            <h4>{t('Step 2 · What will you write?')}</h4>
                            <p>{t('Pick a template or write your own. Bangla uses 70 chars first (67/part after); English GSM-7 uses 145 units per part.')}</p>
                        </div>
                    </div>

                    <div className="mkt-composer-grid">
                        <div className="mkt-composer-left">
                            <div className="hrm-fld">
                                <label>{t('Ready templates')}</label>
                                <select
                                    className="sn-input"
                                    defaultValue=""
                                    onChange={(e) => pickTemplate(e.target.value)}
                                >
                                    <option value="">{t('- Pick a ready template, or write your own below -')}</option>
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
                                    placeholder={t('Write here - as you write, you can see on the phone on the right how it will look. Use {name} to personalize.')}
                                />
                            </div>

                            <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap', alignItems: 'center', marginTop: 10 }}>
                                <select className="sn-input" style={{ maxWidth: 150 }} value={suggestGoal} onChange={(e) => setSuggestGoal(e.target.value)}>
                                    <option value="promo">{t('Promo')}</option>
                                    <option value="new_arrival">{t('New Arrival')}</option>
                                    <option value="winback">{t('Win-back')}</option>
                                    <option value="reminder">{t('Reminder')}</option>
                                </select>
                                <input className="sn-input" style={{ maxWidth: 190 }} value={suggestProduct} onChange={(e) => setSuggestProduct(e.target.value)} placeholder={t('Product name (optional)')} />
                                <button type="button" className="sn-btn sn-btn-ghost" disabled={suggestBusy} onClick={runSuggestCopy}>
                                    <Sparkles size={14} /> {suggestBusy ? t('Generating...') : t('Suggest copy')}
                                </button>
                                <button type="button" className="sn-btn sn-btn-ghost" onClick={loadFestivalDrafts}>
                                    {t('Festival drafts')}
                                </button>
                            </div>
                            {suggestions.length > 0 && (
                                <div style={{ display: 'grid', gap: 6, marginTop: 8 }}>
                                    {suggestions.map((opt, idx) => (
                                        <button
                                            key={idx}
                                            type="button"
                                            className="sn-card"
                                            style={{ padding: '8px 12px', textAlign: 'left', cursor: 'pointer', fontSize: 12.5, display: 'flex', justifyContent: 'space-between', gap: 8, alignItems: 'center' }}
                                            onClick={() => { setMessage(opt.text); setIdemKey(makeIdempotencyKey()); }}
                                        >
                                            <span>{opt.text}</span>
                                            <span className="hrm-chip grey sn-mono">{opt.parts}p</span>
                                        </button>
                                    ))}
                                </div>
                            )}

                            <div className={`mkt-meter-box${metrics.isUnicode ? ' unicode' : ''}`}>
                                <div className="mkt-meter-top">
                                    <span className={`hrm-chip ${metrics.isUnicode ? 'amber' : 'blue'}`}>
                                        {metrics.isUnicode
                                            ? t('Bangla / Unicode (70 chars/SMS · 67/part)')
                                            : t('English / GSM-7 (145 units/part)')}
                                    </span>
                                    <span className="sn-mono mkt-meter-counts">
                                        <b>{t(':chars units · :parts part', { chars: metrics.chars, parts: metrics.parts })}</b>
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
                                        <span>
                                            {t('Bangla SMS uses 67 units per part after 70 units - this text will charge :parts SMS parts. Shorten under 70 units to cut cost.', {
                                                parts: metrics.parts,
                                            })}
                                        </span>
                                    </div>
                                )}
                            </div>

                            <div className="mkt-coupon-row">
                                <label className="mkt-coupon-lbl">
                                    <Tag size={14} /> {t('Add a Coupon:')}
                                </label>
                                <select
                                    className="sn-input"
                                    style={{ maxWidth: 260 }}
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
                                {coupons.length === 0 && (
                                    <Link href="/marketing/coupons" style={{ fontSize: 12.5, color: '#411550', marginLeft: 8 }}>
                                        {t('Create coupon')}
                                    </Link>
                                )}
                            </div>

                            <div className="mkt-coupon-row" style={{ marginTop: 10 }}>
                                <label style={{ display: 'inline-flex', alignItems: 'center', gap: 8, cursor: 'pointer', fontSize: 13 }}>
                                    <input
                                        type="checkbox"
                                        checked={controlEnabled}
                                        onChange={(e) => setControlEnabled(e.target.checked)}
                                    />
                                    <span><b>{t('Control Group (optional)')}</b> - {t('hold back a small share to measure real SMS lift')}</span>
                                </label>
                                {controlEnabled && (
                                    <span style={{ display: 'inline-flex', alignItems: 'center', gap: 6, marginLeft: 8 }}>
                                        <input
                                            type="number"
                                            className="sn-input sn-mono"
                                            min="5"
                                            max="30"
                                            style={{ width: 70 }}
                                            value={controlPct}
                                            onChange={(e) => setControlPct(e.target.value)}
                                        />
                                        <span className="hrm-muted">%</span>
                                    </span>
                                )}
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
                            <h4>{t('Step 3 · How much will it cost?')}</h4>
                            <p>
                                {isPlatformMode
                                    ? t('Estimated total reserved from your Scalenow SMS wallet before sending. Exact part count is computed per recipient.')
                                    : t('Estimated SMS parts sent through your own provider account.')}
                            </p>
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
                                {isPlatformMode
                                    ? `${metrics.parts} ${t('part')} (${fmt(metrics.costPerRecipient)})`
                                    : `${metrics.parts} ${t('part')}`}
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
                        <div className="hrm-policy-banner red" style={{ marginTop: 12 }}>
                            <AlertTriangle size={16} strokeWidth={2} />
                            <div>{t('Admin price not set. Switch to Own Provider in SMS Settings or wait for Admin to configure the rate.')}</div>
                        </div>
                    )}

                    {walletInsufficient && (
                        <div className="hrm-policy-banner red" style={{ marginTop: 12 }}>
                            <AlertTriangle size={16} strokeWidth={2} />
                            <div>
                                {t('The balance will not cover it - either shrink the audience, or shorten the text, or request a recharge.')}
                                {' '}
                                <b className="sn-mono">({t('Short by :amount', { amount: fmt(metrics.shortfall) })})</b>
                            </div>
                        </div>
                    )}
                </div>

                {/* Previous Campaigns */}
                <div className="sn-card cust-list-card">
                    <div className="hrm-payroll-head">
                        <div>
                            <h4>{t('Previous Campaigns - results')}</h4>
                            <p>{t('Honest delivery status, skips, and orders attributed to each campaign.')}</p>
                        </div>
                    </div>

                    <div className="cust-tbl-desktop">
                        <table className="sn-table cust-table">
                            <thead>
                                <tr>
                                    <th>{t('Campaign')}</th>
                                    <th>{t('Who it was sent to')}</th>
                                    <th className="num">{t('Cost')}</th>
                                    <th className="num">{t('Orders came')}</th>
                                    <th>{t('Status / Verdict')}</th>
                                </tr>
                            </thead>
                            <tbody>
                                {campaigns.map((c) => (
                                    <tr key={c.id}>
                                        <td>
                                            <Link href={`/marketing/campaigns/${c.id}`} style={{ fontWeight: 600, color: 'var(--sn-acc, #411550)', textDecoration: 'none' }}>
                                                {c.name}
                                            </Link>
                                            <div className="hrm-person-sub sn-mono">
                                                {c.date} · {c.mode === 'platform' ? t('Scalenow SMS') : t('Own Provider')}
                                            </div>
                                        </td>
                                        <td>
                                            <div>{t(':count people', { count: fmtNum(c.sent_count ?? c.recipients) })} ({c.audience_label})</div>
                                            {(c.failed_count > 0 || c.unknown_count > 0 || c.skipped_optout > 0 || c.skipped_cap > 0) && (
                                                <div className="hrm-person-sub sn-mono">
                                                    {c.failed_count > 0 ? `${t('Failed')}: ${c.failed_count} · ` : ''}
                                                    {c.unknown_count > 0 ? `${t('Unknown')}: ${c.unknown_count} · ` : ''}
                                                    {c.skipped_optout > 0 ? `${t('Opt-out')}: ${c.skipped_optout} · ` : ''}
                                                    {c.skipped_cap > 0 ? `${t('Cap')}: ${c.skipped_cap}` : ''}
                                                </div>
                                            )}
                                        </td>
                                        <td className="num sn-mono">{c.mode === 'platform' ? fmt(c.total_cost) : t('Own bill')}</td>
                                        <td className="num sn-mono">
                                            <b>{fmtNum(c.orders)}</b> · {fmt(c.sales)}
                                        </td>
                                        <td>
                                            <div style={{ display: 'flex', alignItems: 'center', gap: 6, flexWrap: 'wrap' }}>
                                                {statusBadge(c)}
                                                {(c.status === 'queued' || c.status === 'sending') && (
                                                    <>
                                                        <button type="button" className="sn-btn sn-btn-ghost" title={t('Pause')} onClick={() => campaignAction(c.id, 'pause')}>
                                                            <Pause size={13} />
                                                        </button>
                                                        <button type="button" className="sn-btn sn-btn-ghost" title={t('Cancel')} onClick={() => campaignAction(c.id, 'cancel')}>
                                                            <XCircle size={13} />
                                                        </button>
                                                    </>
                                                )}
                                                {c.status === 'paused' && (
                                                    <>
                                                        <button type="button" className="sn-btn sn-btn-ghost" title={t('Resume')} onClick={() => campaignAction(c.id, 'resume')}>
                                                            <Play size={13} />
                                                        </button>
                                                        <button type="button" className="sn-btn sn-btn-ghost" title={t('Cancel')} onClick={() => campaignAction(c.id, 'cancel')}>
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
                                        <Link href={`/marketing/campaigns/${c.id}`} style={{ fontWeight: 700, color: 'var(--sn-acc, #411550)', textDecoration: 'none' }}>
                                            {c.name}
                                        </Link>
                                        <div className="hrm-person-sub sn-mono">
                                            {c.date} · {c.audience_label} · {c.mode === 'platform' ? t('Scalenow SMS') : t('Own Provider')}
                                        </div>
                                    </div>
                                    <b className="sn-mono">{c.mode === 'platform' ? fmt(c.total_cost) : t('Own bill')}</b>
                                </div>
                                <div className="cust-mob-foot">
                                    <span className="sn-mono">{fmtNum(c.orders)} {t('orders')} · {fmt(c.sales)}</span>
                                    <div style={{ display: 'flex', alignItems: 'center', gap: 6 }}>
                                        {statusBadge(c)}
                                        {(c.status === 'queued' || c.status === 'sending') && (
                                            <button type="button" className="sn-btn sn-btn-ghost" onClick={() => campaignAction(c.id, 'pause')}>
                                                <Pause size={13} />
                                            </button>
                                        )}
                                        {c.status === 'paused' && (
                                            <button type="button" className="sn-btn sn-btn-ghost" onClick={() => campaignAction(c.id, 'resume')}>
                                                <Play size={13} />
                                            </button>
                                        )}
                                        {(c.status === 'queued' || c.status === 'sending' || c.status === 'paused') && (
                                            <button type="button" className="sn-btn sn-btn-ghost" onClick={() => campaignAction(c.id, 'cancel')}>
                                                <XCircle size={13} />
                                            </button>
                                        )}
                                    </div>
                                </div>
                            </div>
                        ))}
                        {campaigns.length === 0 && (
                            <div className="cust-empty-inline">{t('No campaign has been sent yet.')}</div>
                        )}
                    </div>
                </div>
            </div>
        </AppLayout>
    );
}
