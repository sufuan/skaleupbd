import { Head, Link, router } from '@inertiajs/react';
import { useMemo, useState } from 'react';
import {
    BarChart3,
    Download,
    Info,
    Send,
    ShoppingBag,
    TrendingUp,
    Users,
    Wallet,
    X,
} from 'lucide-react';
import AppLayout from '@/Layouts/AppLayout';
import MarketingStudioNav from '@/Components/MarketingStudioNav';
import ModuleSettingsShortcut from '@/Components/ModuleSettingsShortcut';
import { Verdict, fmt, fmtNum } from './parts';

const PRESETS = [['today', 'আজ'], ['7d', '৭ দিন'], ['month', 'এই মাস'], ['custom', 'তারিখ বেছে নিন']];

function fmtSignedMoney(val) {
    const num = Number(val ?? 0);
    return num < 0 ? `−${fmt(Math.abs(num))}` : fmt(num);
}

export default function Report({
    rows = [],
    totals = {
        sent: 0,
        orders: 0,
        pending_orders: 0,
        cancelled_returned_orders: 0,
        sales: 0,
        sms_cost: 0,
        sales_minus_sms: 0,
        has_complete_cost: true,
        profit: 0,
    },
    window_days = 7,
    preset = 'month',
    from = '',
    to = '',
}) {
    const [win, setWin] = useState(window_days);
    const [cFrom, setCFrom] = useState(from);
    const [cTo, setCTo] = useState(to);
    const [buyerModalRow, setBuyerModalRow] = useState(null);

    const go = (p, f = cFrom, tt = cTo) =>
        router.get('/marketing/report', p === 'custom' ? { preset: p, from: f, to: tt } : { preset: p }, {
            preserveScroll: true,
        });

    const saveWin = () => {
        if (Number(win) !== window_days) {
            router.post('/marketing/report/window', { days: Number(win) }, { preserveScroll: true });
        }
    };

    const maxSales = useMemo(
        () => Math.max(1, ...rows.map((r) => Math.max(0, Number(r.sales) || 0))),
        [rows],
    );

    const controlRows = useMemo(() => rows.filter((r) => r.control && r.control.enabled), [rows]);
    const showProfit = Boolean(totals.has_complete_cost) && totals.profit !== null;
    const headlineValue = showProfit ? totals.profit : totals.sales_minus_sms;

    return (
        <AppLayout title="রিপোর্ট">
            <Head title="মার্কেটিং - রিপোর্ট" />
            <div className="sn-page mkt-page">
                <div className="sn-page-head">
                    <div>
                        <h1 className="sn-page-title">SMS রিপোর্ট</h1>
                        <p className="sn-page-sub">
                            কোন SMS দেখে কে অর্ডার কিনেছে, কত বিক্রি হয়েছে আর কত লাভ হয়েছে। যেকোনো সারির পাশেই সরাসরি SMS পাঠানোর বাটন আছে।
                        </p>
                    </div>
                    <div style={{ display: 'flex', gap: 8, alignItems: 'center', flexWrap: 'wrap' }}>
                        <a
                            href={`/marketing/report/export?preset=${encodeURIComponent(preset)}${preset === 'custom' ? `&from=${encodeURIComponent(from)}&to=${encodeURIComponent(to)}` : ''}`}
                            className="sn-btn sn-btn-ghost"
                        >
                            <Download size={14} /> Excel / CSV নামান
                        </a>
                        <ModuleSettingsShortcut href="/settings?group=api&tab=sms" label="SMS সেটিংস" />
                    </div>
                </div>

                <MarketingStudioNav active="report" />

                <div className="sn-card mkt-filter-strip">
                    <div className="hrm-tabs" style={{ marginBottom: 0 }}>
                        {PRESETS.map(([p, label]) => (
                            <button key={p} type="button" className={`hrm-tab${preset === p ? ' act' : ''}`} onClick={() => go(p)}>
                                {label}
                            </button>
                        ))}
                    </div>

                    {preset === 'custom' && (
                        <div className="mkt-date-range">
                            <input className="sn-input" type="date" value={cFrom} onChange={(e) => setCFrom(e.target.value)} />
                            <input className="sn-input" type="date" value={cTo} onChange={(e) => setCTo(e.target.value)} />
                            <button type="button" className="sn-btn sn-btn-primary sn-btn-sm" onClick={() => go('custom')}>দেখুন</button>
                        </div>
                    )}

                    <div className="mkt-win-rule">
                        SMS পাঠানোর
                        <input
                            type="number"
                            className="mkt-ft-in sn-mono"
                            min="1"
                            max="90"
                            value={win}
                            onChange={(e) => setWin(e.target.value)}
                            onBlur={saveWin}
                        />
                        দিনের মধ্যে অর্ডার করলে ওই SMS-এর হিসাবে গুনবে
                    </div>
                </div>

                <div className="mkt-kpi-grid">
                    <div className="sn-card hrm-kpi">
                        <div className="hrm-kpi-top">
                            <span className="hrm-kpi-lbl">মোট SMS খরচ</span>
                            <span className="hrm-kpi-ic violet"><Wallet size={16} /></span>
                        </div>
                        <div className="hrm-kpi-val sn-mono">{fmt(totals.sms_cost)}</div>
                        <div className="hrm-kpi-sub">পাঠানো হয়েছে {fmtNum(totals.sent)} টি</div>
                    </div>

                    <div className="sn-card hrm-kpi">
                        <div className="hrm-kpi-top">
                            <span className="hrm-kpi-lbl">SMS দেখে ডেলিভারি বিক্রি</span>
                            <span className="hrm-kpi-ic blue"><ShoppingBag size={16} /></span>
                        </div>
                        <div className="hrm-kpi-val sn-mono">{fmt(totals.sales)}</div>
                        <div className="hrm-kpi-sub">
                            {fmtNum(totals.orders)} টি ডেলিভারি
                            {Number(totals.pending_orders || 0) > 0 ? ` · ${fmtNum(totals.pending_orders)} চলমান` : ''}
                            {Number(totals.cancelled_returned_orders || 0) > 0 ? ` · ${fmtNum(totals.cancelled_returned_orders)} বাতিল/রিটার্ন` : ''}
                        </div>
                    </div>

                    <div className="sn-card hrm-kpi">
                        <div className="hrm-kpi-top">
                            <span className="hrm-kpi-lbl">{showProfit ? 'মোট লাভ' : 'SMS খরচ বাদে বিক্রি'}</span>
                            <span className={`hrm-kpi-ic ${Number(headlineValue) >= 0 ? 'green' : 'red'}`}>
                                <TrendingUp size={16} />
                            </span>
                        </div>
                        <div className={`hrm-kpi-val sn-mono ${Number(headlineValue) >= 0 ? 'green' : 'red'}`}>
                            {fmtSignedMoney(headlineValue)}
                        </div>
                        <div className="hrm-kpi-sub">
                            {showProfit ? 'পণ্যের খরচ ও ডেলিভারি বাদ দিয়ে' : 'পণ্যের কেনা দাম না থাকায় বিক্রি থেকে SMS খরচ বাদ দিয়ে দেখানো হচ্ছে'}
                        </div>
                    </div>
                </div>

                {controlRows.length > 0 && (
                    <div className="sn-card hrm-section-card">
                        <div className="hrm-card-head">
                            <div className="hrm-dept-title-wrap">
                                <span className="hrm-dept-ic"><Users size={16} /></span>
                                <div>
                                    <h4>তুলনা গ্রুপের ফলাফল</h4>
                                    <p>যাদের SMS পাঠানো হয়েছিল বনাম যাদের পাঠানো হয়নি।</p>
                                </div>
                            </div>
                        </div>
                        <div className="mkt-roi-bars">
                            {controlRows.map((r) => (
                                <div key={`ctrl:${r.type}:${r.key}`} className="mkt-roi-row">
                                    <div className="mkt-roi-top">
                                        <span className="mkt-roi-lbl">
                                            <b>{r.label}</b>
                                            <span className={`hrm-chip ${r.control.reliable ? 'green' : 'amber'}`}>
                                                {r.control.reliable
                                                    ? `${r.control.lift_pct > 0 ? '+' : ''}${r.control.lift_pct}% বাড়তি`
                                                    : 'ফল ভরসাযোগ্য হওয়ার মতো যথেষ্ট customer নেই'}
                                            </span>
                                        </span>
                                    </div>
                                </div>
                            ))}
                        </div>
                    </div>
                )}

                {rows.length > 0 && (
                    <div className="sn-card hrm-section-card">
                        <div className="hrm-card-head">
                            <div className="hrm-dept-title-wrap">
                                <span className="hrm-dept-ic"><BarChart3 size={16} /></span>
                                <div>
                                    <h4>কোন SMS-এ কত বিক্রি হয়েছে</h4>
                                    <p>শুধু ডেলিভারি হওয়া অর্ডার ধরা হয়েছে।</p>
                                </div>
                            </div>
                        </div>
                        <div className="mkt-roi-bars">
                            {rows.map((r) => {
                                const w = Math.max(4, Math.round(((Number(r.sales) || 0) / maxSales) * 100));
                                const rowOk = r.has_complete_cost && r.profit !== null ? Number(r.profit) > 0 : Number(r.sales_minus_sms) > 0;
                                return (
                                    <div key={`bar:${r.type}:${r.key}`} className="mkt-roi-row">
                                        <div className="mkt-roi-top">
                                            <span className="mkt-roi-lbl">
                                                <b>{r.label}</b>
                                                <span className="hrm-chip grey">{r.type === 'campaign' ? 'ক্যাম্পেইন' : 'অটো/সাজেশন'}</span>
                                            </span>
                                            <span className="sn-mono mkt-roi-val">
                                                {fmt(r.sales)} · <span className="hrm-muted">খরচ {fmt(r.sms_cost)}</span>
                                            </span>
                                        </div>
                                        <div className="mkt-roi-track">
                                            <i style={{ width: `${w}%`, background: rowOk ? 'var(--ok)' : 'var(--bad)' }} />
                                        </div>
                                    </div>
                                );
                            })}
                        </div>
                    </div>
                )}

                <div className="sn-card cust-list-card">
                    <div className="hrm-payroll-head">
                        <div>
                            <h4>বিস্তারিত তালিকা ও সরাসরি অ্যাকশন</h4>
                            <p>এখান থেকেই দেখুন কারা মেসেজ দেখে কিনেছে, আর সরাসরি SMS পাঠান।</p>
                        </div>
                    </div>

                    <div className="cust-tbl-desktop">
                        <table className="sn-table cust-table">
                            <thead>
                                <tr>
                                    <th>SMS / অফার</th>
                                    <th className="num">পাঠানো</th>
                                    <th className="num">ডেলিভারি</th>
                                    <th className="num">বিক্রি</th>
                                    <th className="num">লাভ / নিট</th>
                                    <th>কাজ</th>
                                </tr>
                            </thead>
                            <tbody>
                                {rows.map((r) => {
                                    const rowHasProfit = r.has_complete_cost && r.profit !== null;
                                    const rowVal = rowHasProfit ? r.profit : r.sales_minus_sms;
                                    const buyerCount = Array.isArray(r.buyers) ? r.buyers.length : 0;
                                    return (
                                        <tr key={`${r.type}:${r.key}`}>
                                            <td>
                                                {r.type === 'campaign' ? (
                                                    <Link href={`/marketing/campaigns/${r.key}`} style={{ fontWeight: 600, color: '#411550', textDecoration: 'none' }}>
                                                        {r.label}
                                                    </Link>
                                                ) : (
                                                    <div style={{ fontWeight: 600 }}>{r.label}</div>
                                                )}
                                                <div className="hrm-person-sub">
                                                    {r.type === 'campaign' ? 'ক্যাম্পেইন' : 'অটোমেটিক / সাজেশন'}
                                                    {r.coupon_orders > 0 ? ` · কুপন অর্ডার: ${r.coupon_orders}` : ''}
                                                </div>
                                            </td>
                                            <td className="num sn-mono">{fmtNum(r.sent)} জন</td>
                                            <td className="num sn-mono">
                                                <b>{fmtNum(r.orders)}</b>
                                                {(Number(r.pending_orders || 0) > 0 || Number(r.cancelled_returned_orders || 0) > 0) && (
                                                    <div className="hrm-person-sub">
                                                        {r.pending_orders > 0 ? `${r.pending_orders} চলমান ` : ''}
                                                        {r.cancelled_returned_orders > 0 ? `${r.cancelled_returned_orders} বাতিল/রিটার্ন` : ''}
                                                    </div>
                                                )}
                                            </td>
                                            <td className="num sn-mono">{fmt(r.sales)}</td>
                                            <td className="num sn-mono" style={{ fontWeight: 700, color: Number(rowVal) < 0 ? 'var(--bad)' : 'var(--ok)' }}>
                                                <div>{fmtSignedMoney(rowVal)}</div>
                                                {!rowHasProfit && <div className="hrm-person-sub">SMS খরচ বাদে বিক্রি</div>}
                                            </td>
                                            <td>
                                                <div style={{ display: 'flex', gap: 6, flexWrap: 'wrap', alignItems: 'center' }}>
                                                    {buyerCount > 0 && (
                                                        <button type="button" className="sn-btn sn-btn-ghost sn-btn-sm" onClick={() => setBuyerModalRow(r)}>
                                                            কারা কিনল ({buyerCount})
                                                        </button>
                                                    )}
                                                    {r.type === 'campaign' && (
                                                        <Link href={`/marketing/campaigns/${r.key}`} className="sn-btn sn-btn-ghost sn-btn-sm">
                                                            বিস্তারিত
                                                        </Link>
                                                    )}
                                                    <Link href={r.send_url || '/marketing/sms'} className="sn-btn sn-btn-primary sn-btn-sm">
                                                        <Send size={12} /> SMS পাঠান
                                                    </Link>
                                                    {rowHasProfit && <Verdict profit={r.profit} />}
                                                </div>
                                            </td>
                                        </tr>
                                    );
                                })}
                                {rows.length === 0 && (
                                    <tr>
                                        <td colSpan={6} className="hrm-empty-cell">
                                            এই সময়ে কোনো মার্কেটিং SMS পাঠানো হয়নি। <Link href="/marketing/sms" style={{ color: '#411550', fontWeight: 600 }}>এখনই পাঠান</Link>
                                        </td>
                                    </tr>
                                )}
                            </tbody>
                        </table>
                    </div>

                    <div className="cust-mob-list">
                        {rows.map((r) => {
                            const rowHasProfit = r.has_complete_cost && r.profit !== null;
                            const rowVal = rowHasProfit ? r.profit : r.sales_minus_sms;
                            const buyerCount = Array.isArray(r.buyers) ? r.buyers.length : 0;
                            return (
                                <div key={`m:${r.type}:${r.key}`} className="cust-mob-card">
                                    <div className="cust-mob-top">
                                        <div>
                                            <b>{r.label}</b>
                                            <div className="hrm-person-sub">{fmtNum(r.sent)} জন · {fmtNum(r.orders)} ডেলিভারি</div>
                                        </div>
                                        <b className="sn-mono" style={{ color: Number(rowVal) < 0 ? 'var(--bad)' : 'var(--ok)' }}>
                                            {fmtSignedMoney(rowVal)}
                                        </b>
                                    </div>
                                    <div className="cust-mob-foot" style={{ flexWrap: 'wrap', gap: 6 }}>
                                        {buyerCount > 0 && (
                                            <button type="button" className="sn-btn sn-btn-ghost sn-btn-sm" onClick={() => setBuyerModalRow(r)}>
                                                কারা কিনল ({buyerCount})
                                            </button>
                                        )}
                                        <Link href={r.send_url || '/marketing/sms'} className="sn-btn sn-btn-primary sn-btn-sm">
                                            <Send size={12} /> SMS পাঠান
                                        </Link>
                                    </div>
                                </div>
                            );
                        })}
                    </div>
                </div>

                <div className="mkt-rule-footnote">
                    <Info size={15} strokeWidth={2} />
                    <span>
                        নিয়ম: কুপন ব্যবহার করলে অন্য নম্বর থেকে অর্ডার হলেও ওই কুপনের SMS-ই ক্রেডিট পায়। নাহলে অর্ডারের আগে {fmtNum(window_days)} দিনের মধ্যে সর্বশেষ যে মার্কেটিং SMS গিয়েছিল সেটা ক্রেডিট পায়। শুধু ডেলিভারি হওয়া অর্ডার বিক্রিতে যোগ হয়।
                    </span>
                </div>
            </div>

            {buyerModalRow && (
                <div className="hrm-modal-overlay" role="presentation" onClick={() => setBuyerModalRow(null)}>
                    <div className="cust-modal" role="dialog" aria-modal="true" style={{ maxWidth: 600 }} onClick={(e) => e.stopPropagation()}>
                        <div className="cust-modal-head">
                            <h3>কারা এই SMS দেখে অর্ডার করেছেন</h3>
                            <button type="button" className="sn-btn sn-btn-sm" onClick={() => setBuyerModalRow(null)}><X size={15} /></button>
                        </div>
                        <div className="cust-modal-form">
                            <p className="hrm-muted" style={{ fontSize: 13, marginTop: 0 }}>
                                <b>{buyerModalRow.label}</b> দেখে আসা অর্ডারগুলো:
                            </p>
                            <div style={{ maxHeight: 340, overflowY: 'auto', display: 'grid', gap: 8 }}>
                                {(buyerModalRow.buyers || []).map((b) => (
                                    <div key={b.order_id} style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'center', gap: 10, padding: '10px 12px', borderRadius: 10, border: '1px solid #E5E7EB' }}>
                                        <div>
                                            <div style={{ fontWeight: 700 }}>{b.customer_name}</div>
                                            <div className="hrm-person-sub sn-mono">
                                                {b.phone} · {b.rule === 'coupon' ? 'কুপন দিয়ে' : 'SMS দেখে'}
                                            </div>
                                        </div>
                                        <div style={{ textAlign: 'right' }}>
                                            <Link href={`/orders/${b.order_id}`} style={{ fontWeight: 700, color: '#411550', textDecoration: 'none' }}>
                                                {b.invoice_no} · {fmt(b.total)}
                                            </Link>
                                            <div>
                                                <span className={`hrm-chip ${b.status === 'Delivered' ? 'green' : b.status === 'Returned' || b.status === 'Cancelled' ? 'red' : 'amber'}`}>
                                                    {b.status}
                                                </span>
                                            </div>
                                        </div>
                                    </div>
                                ))}
                            </div>
                        </div>
                    </div>
                </div>
            )}
        </AppLayout>
    );
}
