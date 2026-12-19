import { Head, router } from '@inertiajs/react';
import { useMemo, useState } from 'react';
import {
    AlertTriangle,
    CheckCircle2,
    Info,
    MessageSquareText,
    Send,
    ShieldCheck,
    Smartphone,
    Tag,
    Wallet,
} from 'lucide-react';
import AppLayout from '@/Layouts/AppLayout';
import { Verdict, fmt, fmtNum } from './parts';
import { t } from '@/lib/i18n';
import { buildSmsPreview, calculateSmsMetrics } from '@/lib/step10Modules';

export default function Sms({
    balance = 0,
    rate = 0.4,
    success_rate = null,
    audiences = [],
    dnd_count = 0,
    templates = [],
    campaigns = [],
}) {
    const [audKey, setAudKey] = useState(
        audiences.find((a) => a.key === 'bought_30d')?.key || audiences[0]?.key || '',
    );
    const [message, setMessage] = useState('');
    const [coupon, setCoupon] = useState('');
    const [sentNotice, setSentNotice] = useState('');

    const aud = audiences.find((a) => a.key === audKey) || { count: 0, sendable: 0, label: '' };

    const preview = useMemo(() => buildSmsPreview(message, coupon), [message, coupon]);
    const metrics = useMemo(
        () => calculateSmsMetrics(preview, rate, aud.sendable, balance),
        [preview, rate, aud.sendable, balance],
    );

    const pickTemplate = (id) => {
        const tpl = templates.find((x) => String(x.id) === String(id));
        if (tpl) setMessage(tpl.body);
    };

    const send = () => {
        router.post(
            '/marketing/sms/send',
            { audience_key: audKey, message, coupon: coupon || null },
            {
                preserveScroll: true,
                onSuccess: () => {
                    setSentNotice(
                        t('Campaign queued for :count people (:cost total).', {
                            count: fmtNum(aud.sendable),
                            cost: fmt(metrics.totalCost),
                        }),
                    );
                },
            },
        );
    };

    const fillPct = Math.min(100, Math.round((metrics.chars / Math.max(1, metrics.currentPartLimit)) * 100));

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
                </div>

                <div className="mkt-gateway-banner">
                    <ShieldCheck size={16} strokeWidth={2} />
                    <span>
                        <b>{t('Your own SMS gateway only')}</b> — {t('SMS charges are deducted directly from your connected SMS gateway balance. Scalenow Bd never pays for or charges extra on your SMS.')}
                    </span>
                </div>

                <div className="mkt-kpi-grid">
                    <div className="sn-card hrm-kpi">
                        <div className="hrm-kpi-top">
                            <span className="hrm-kpi-lbl">{t('SMS balance (you have)')}</span>
                            <span className="hrm-kpi-ic violet"><Wallet size={16} /></span>
                        </div>
                        <div className="hrm-kpi-val sn-mono">{fmt(balance)}</div>
                        <div className="hrm-kpi-sub">{t('From your connected SMS gateway')}</div>
                    </div>

                    <div className="sn-card hrm-kpi">
                        <div className="hrm-kpi-top">
                            <span className="hrm-kpi-lbl">{t('Per SMS part rate')}</span>
                            <span className="hrm-kpi-ic blue"><MessageSquareText size={16} /></span>
                        </div>
                        <div className="hrm-kpi-val sn-mono">{`৳${Number(rate || 0).toFixed(2)}`}</div>
                        <div className="hrm-kpi-sub">{t('The price of each SMS part starts from')}</div>
                    </div>

                    <div className="sn-card hrm-kpi">
                        <div className="hrm-kpi-top">
                            <span className="hrm-kpi-lbl">{t('Delivery success')}</span>
                            <span className="hrm-kpi-ic green"><CheckCircle2 size={16} /></span>
                        </div>
                        <div className="hrm-kpi-val green sn-mono">
                            {success_rate === null ? '—' : `${success_rate}%`}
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
                                    onClick={() => setAudKey(a.key)}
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

                {/* Step 2: Message + Bangla/Unicode Segment Meter + Live Phone Preview */}
                <div className="sn-card mkt-step-card">
                    <div className="mkt-step-head">
                        <span className="mkt-step-num sn-mono">2</span>
                        <div>
                            <h4>{t('Step 2 · What will you write?')}</h4>
                            <p>{t('Pick a template or write your own. Bangla uses 70 chars per SMS part; English uses 160 chars.')}</p>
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
                                    onChange={(e) => setMessage(e.target.value)}
                                    placeholder={t('Write here - as you write, you can see on the phone on the right how it will look')}
                                />
                            </div>

                            {/* Bangla Unicode vs GSM-7 live segment meter */}
                            <div className={`mkt-meter-box${metrics.isUnicode ? ' unicode' : ''}`}>
                                <div className="mkt-meter-top">
                                    <span className={`hrm-chip ${metrics.isUnicode ? 'amber' : 'blue'}`}>
                                        {metrics.isUnicode
                                            ? t('Bangla / Unicode (70 chars/SMS · 67/part)')
                                            : t('English / GSM-7 (160 chars/SMS · 153/part)')}
                                    </span>
                                    <span className="sn-mono mkt-meter-counts">
                                        <b>{t(':chars characters · :parts part', { chars: metrics.chars, parts: metrics.parts })}</b>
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
                                            {t('Bangla SMS uses 67 chars per part after 70 chars — this text will charge :parts SMS parts (:cost/customer). Shorten under 70 chars to cut cost.', {
                                                parts: metrics.parts,
                                                cost: fmt(metrics.costPerRecipient),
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
                                    style={{ maxWidth: 220 }}
                                    value={coupon}
                                    onChange={(e) => setCoupon(e.target.value)}
                                >
                                    <option value="">{t('No coupon')}</option>
                                    <option value="FEST10">{t('FEST10 - 10% off')}</option>
                                    <option value="RETURN50">{t('RETURN50 - ৳50 off')}</option>
                                </select>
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
                                        {preview || t('It will show here as you write…')}
                                    </div>
                                    <div className="mkt-phone-meta sn-mono">
                                        {metrics.isUnicode ? t('Unicode') : 'GSM-7'} · {metrics.chars}/{metrics.currentPartLimit} · {metrics.parts} {t('SMS')}
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                {/* Step 3: Exact Cost Before Sending */}
                <div className="sn-card mkt-step-card">
                    <div className="mkt-step-head">
                        <span className="mkt-step-num sn-mono">3</span>
                        <div>
                            <h4>{t('Step 3 · How much will it cost?')}</h4>
                            <p>{t('Exact total deducted from your SMS gateway balance before you confirm.')}</p>
                        </div>
                    </div>

                    <div className="mkt-cost-row">
                        <div className="mkt-cost-item">
                            <span>{t('Recipients')}</span>
                            <b className="sn-mono">{t(':count people', { count: fmtNum(aud.sendable) })}</b>
                        </div>
                        <div className="mkt-cost-item">
                            <span>{t('Per person')}</span>
                            <b className="sn-mono">{metrics.parts} {t('part')} ({fmt(metrics.costPerRecipient)})</b>
                        </div>
                        <div className="mkt-cost-item highlight">
                            <span>{t('Total cost')}</span>
                            <b className="sn-mono">{fmt(metrics.totalCost)}</b>
                        </div>
                        <div className="mkt-cost-item">
                            <span>{t('Balance left after sending')}</span>
                            <b className="sn-mono" style={{ color: metrics.insufficientBalance ? 'var(--bad)' : undefined }}>
                                {fmt(metrics.balanceAfter)}
                            </b>
                        </div>
                        <button
                            type="button"
                            className="sn-btn sn-btn-primary mkt-send-btn"
                            disabled={!message.trim() || aud.sendable === 0 || metrics.insufficientBalance}
                            onClick={send}
                        >
                            <Send size={15} strokeWidth={2} /> {t('Send Campaign')}
                        </button>
                    </div>

                    {metrics.insufficientBalance && (
                        <div className="hrm-policy-banner red" style={{ marginTop: 12 }}>
                            <AlertTriangle size={16} strokeWidth={2} />
                            <div>
                                {t('The balance will not cover it - either shrink the audience, or shorten the text, or fill the balance.')}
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
                            <p>{t('Honest cost vs orders attributed to each campaign.')}</p>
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
                                    <th>{t('Verdict')}</th>
                                </tr>
                            </thead>
                            <tbody>
                                {campaigns.map((c) => (
                                    <tr key={c.id}>
                                        <td>
                                            <div style={{ fontWeight: 600 }}>{c.name}</div>
                                            <div className="hrm-person-sub sn-mono">{c.date}</div>
                                        </td>
                                        <td>{t(':count people', { count: fmtNum(c.recipients) })} ({c.audience_label})</td>
                                        <td className="num sn-mono">{fmt(c.total_cost)}</td>
                                        <td className="num sn-mono">
                                            <b>{fmtNum(c.orders)}</b> · {fmt(c.sales)}
                                        </td>
                                        <td>
                                            {c.recipients > 0 ? (
                                                <Verdict profit={c.profit} />
                                            ) : (
                                                <span className="hrm-chip grey">{t('No SMS could be sent')}</span>
                                            )}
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
                                        <b>{c.name}</b>
                                        <div className="hrm-person-sub sn-mono">{c.date} · {c.audience_label}</div>
                                    </div>
                                    <b className="sn-mono">{fmt(c.total_cost)}</b>
                                </div>
                                <div className="cust-mob-foot">
                                    <span className="sn-mono">{fmtNum(c.orders)} {t('orders')} · {fmt(c.sales)}</span>
                                    {c.recipients > 0 ? <Verdict profit={c.profit} /> : <span className="hrm-chip grey">{t('No SMS')}</span>}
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
