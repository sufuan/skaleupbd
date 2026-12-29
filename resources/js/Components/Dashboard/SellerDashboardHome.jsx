import { Link } from '@inertiajs/react';
import {
    AlertTriangle,
    ArrowRight,
    ArrowUpRight,
    BarChart3,
    Bot,
    CheckCircle2,
    Circle,
    Clock,
    Globe,
    Inbox,
    MessageSquare,
    Package,
    PhoneMissed,
    PieChart,
    Receipt,
    Search,
    ShoppingBag,
    Smartphone,
    TrendingUp,
    Truck,
    Wallet,
} from 'lucide-react';
import { useEffect, useMemo, useRef, useState } from 'react';
import { getLocale, t } from '@/lib/i18n';
import { tk, toLocaleDigits } from '@/lib/money';
import './SellerDashboardHome.css';

const fmtNum = (n) => toLocaleDigits(Math.round(Number(n) || 0).toLocaleString('en-IN'));
const fmtMoney = (n) => {
    const val = Math.round(Number(n) || 0);
    if (val < 0) return `-${tk(Math.abs(val))}`;
    return tk(val);
};

/** Dynamic SVG Sparkline built directly from live hourly/daily backend points. */
function DynamicSparkline({ points = [], color = '#10b981', id = 'spark' }) {
    const safe = Array.isArray(points) && points.length > 0
        ? points
        : [{ label: '', value: 0 }, { label: '', value: 0 }];

    const W = 180;
    const H = 30;
    const padY = 4;
    const vals = safe.map((p) => Number(p?.value) || 0);
    const min = Math.min(0, ...vals);
    const max = Math.max(0, ...vals);
    const span = max - min;
    const hasMotion = span > 0.001;

    const coords = safe.map((p, idx) => {
        const x = safe.length === 1 ? W : (idx / (safe.length - 1)) * W;
        const v = Number(p?.value) || 0;
        const y = hasMotion
            ? H - padY - ((v - min) / span) * (H - padY * 2)
            : H - 6; // Flat baseline when there are zero sales
        return { x, y, label: p?.label || '', value: v };
    });

    const linePts = coords.map((c) => `${c.x.toFixed(1)},${c.y.toFixed(1)}`).join(' ');
    const areaPts = `0,${H} ${linePts} ${W},${H}`;

    return (
        <div className="sbd-spark-wrap">
            <svg
                className="sbd-spark-svg"
                viewBox={`0 0 ${W} ${H}`}
                preserveAspectRatio="none"
                role="img"
                aria-label={id}
            >
                <defs>
                    <linearGradient id={id} x1="0" y1="0" x2="0" y2="1">
                        <stop offset="0%" stopColor={color} stopOpacity={hasMotion ? '0.35' : '0.12'} />
                        <stop offset="100%" stopColor={color} stopOpacity="0.0" />
                    </linearGradient>
                </defs>
                <polygon points={areaPts} fill={`url(#${id})`} />
                <polyline
                    points={linePts}
                    fill="none"
                    stroke={color}
                    strokeWidth="2"
                    strokeLinecap="round"
                    strokeLinejoin="round"
                />
            </svg>
        </div>
    );
}

/** Single-channel Donut Ring for Section 4 (POS Sales & Web Sales). */
function ChannelRing({ pct = 0, color = '#4f46e5', track = '#ede9fe', title, primaryText, subText }) {
    const size = 142;
    const stroke = 16;
    const r = (size - stroke) / 2;
    const c = 2 * Math.PI * r;
    const clamped = Math.max(0, Math.min(100, Number(pct) || 0));
    const dash = (clamped / 100) * c;

    return (
        <div className="sbd-donut-box">
            <svg width={size} height={size} viewBox={`0 0 ${size} ${size}`} style={{ transform: 'rotate(-90deg)' }}>
                <circle cx={size / 2} cy={size / 2} r={r} fill="none" stroke={track} strokeWidth={stroke} />
                {clamped > 0 && (
                    <circle
                        cx={size / 2}
                        cy={size / 2}
                        r={r}
                        fill="none"
                        stroke={color}
                        strokeWidth={stroke}
                        strokeLinecap="round"
                        strokeDasharray={`${dash} ${c}`}
                    />
                )}
            </svg>
            <div className="sbd-donut-center">
                <span className="sbd-donut-lbl">{title}</span>
                <span className="sbd-donut-val sbd-num">{primaryText}</span>
                <span className="sbd-donut-sub sbd-num">{subText}</span>
            </div>
        </div>
    );
}

function CourierRing({ pct }) {
    const size = 94;
    const stroke = 9;
    const r = (size - stroke) / 2;
    const c = 2 * Math.PI * r;
    const safePct = pct === null || pct === undefined ? 0 : Math.max(0, Math.min(100, Number(pct)));
    const dash = (safePct / 100) * c;
    const tone = pct !== null && pct !== undefined && Number(pct) < 75 ? '#f59e0b' : '#10b981';

    return (
        <div style={{ position: 'relative', width: size, height: size, flexShrink: 0 }}>
            <svg width={size} height={size} viewBox={`0 0 ${size} ${size}`} style={{ transform: 'rotate(-90deg)' }}>
                <circle cx={size / 2} cy={size / 2} r={r} fill="none" stroke="#e2e8f0" strokeWidth={stroke} />
                {pct !== null && pct !== undefined && (
                    <circle
                        cx={size / 2}
                        cy={size / 2}
                        r={r}
                        fill="none"
                        stroke={tone}
                        strokeWidth={stroke}
                        strokeLinecap="round"
                        strokeDasharray={`${dash} ${c}`}
                    />
                )}
            </svg>
            <div style={{ position: 'absolute', inset: 0, display: 'flex', flexDirection: 'column', alignItems: 'center', justifyContent: 'center' }}>
                <span className="sbd-num" style={{ fontSize: 17, fontWeight: 800, color: '#0f172a' }}>
                    {pct === null || pct === undefined ? '—' : toLocaleDigits(`${safePct.toFixed(0)}%`)}
                </span>
                <span style={{ fontSize: 10, color: '#64748b', fontWeight: 600 }}>{t('Success')}</span>
            </div>
        </div>
    );
}

function TriageIcon({ id }) {
    if (id === 'calls') return <PhoneMissed size={15} strokeWidth={2} aria-hidden="true" />;
    if (id === 'dispatch') return <Truck size={15} strokeWidth={2} aria-hidden="true" />;
    if (id === 'ai') return <Bot size={15} strokeWidth={2} aria-hidden="true" />;
    return <Inbox size={15} strokeWidth={2} aria-hidden="true" />;
}

export default function SellerDashboardHome({
    summaryData,
    my,
    hero,
    triage,
    checklist,
    history,
    showFinance = true,
    showOrders = true,
    showReports = true,
    showInventory = true,
}) {
    const isBn = getLocale() === 'bn';
    const meta = summaryData?.meta || {};
    const sum = summaryData?.summary || {};
    const posSection = summaryData?.pos_orders || { count: 0, total: 0, pcs: 0, rows: [] };
    const webSection = summaryData?.web_orders || { count: 0, total: 0, pcs: 0, rows: [], stages: {} };
    const stockSection = summaryData?.live_stock || { stats: {}, table: { rows: [] } };
    const smsCall = summaryData?.sms_call || {};
    const channelData = summaryData?.sales_by_channel || {};
    const pnlCashflow = summaryData?.pnl_cashflow || {};

    const fromStr = meta.from || my?.from || '';
    const toStr = meta.to || my?.to || '';
    const ledgerRangeParams = meta.is_today
        ? 'preset=today'
        : meta.is_yesterday
            ? 'preset=yesterday'
            : meta.is_last_7_days
                ? 'preset=7d'
                : `preset=custom&from=${encodeURIComponent(fromStr)}&to=${encodeURIComponent(toStr)}`;
    const ledgerUrl = (section) => `/dashboard/ledger?section=${section}&${ledgerRangeParams}`;

    // ---- Server-side Live Stock Search, Filter & Pagination ----
    const [stockSearch, setStockSearch] = useState('');
    const [stockFilter, setStockFilter] = useState('all');
    const [stockState, setStockState] = useState(stockSection.table || { rows: [], total_matching: 0, page: 1, last_page: 1 });
    const [stockLoading, setStockLoading] = useState(false);
    const lastSearchRef = useRef('');

    // Sync initial stock state whenever parent date range updates
    useEffect(() => {
        setStockState(stockSection.table || { rows: [], total_matching: 0, page: 1, last_page: 1 });
        setStockSearch('');
        setStockFilter('all');
        lastSearchRef.current = '';
    }, [fromStr, toStr, stockSection.table]);

    const fetchStockPage = async (nextSearch, nextFilter, nextPage = 1) => {
        setStockLoading(true);
        try {
            const params = new URLSearchParams({
                from: fromStr,
                to: toStr,
                search: nextSearch,
                filter: nextFilter,
                page: String(nextPage),
                per_page: '10',
            });
            const res = await fetch(`/dashboard/stock?${params.toString()}`, {
                headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            });
            if (res.ok) {
                const payload = await res.json();
                setStockState(payload);
            }
        } catch {
            // Keep existing table rows if transient fetch fails
        } finally {
            setStockLoading(false);
        }
    };

    const handleStockFilterClick = (nextFilter) => {
        setStockFilter(nextFilter);
        fetchStockPage(stockSearch, nextFilter, 1);
    };

    useEffect(() => {
        if (stockSearch === lastSearchRef.current) {
            return;
        }
        const timer = setTimeout(() => {
            lastSearchRef.current = stockSearch;
            fetchStockPage(stockSearch, stockFilter, 1);
        }, 220);
        return () => clearTimeout(timer);
    }, [stockSearch, stockFilter]);

    // Section 1 formatted labels
    const sales = sum.sales || {};
    const cash = sum.cash_received || {};
    const due = sum.customer_due || {};
    const exp = sum.expenses || {};
    const profit = sum.net_profit || {};
    const bottom = sum.bottom_strip || {};

    const isLoss = Number(profit.total || 0) < 0;
    const cashMethodsText = Array.isArray(cash.methods) && cash.methods.length > 0
        ? cash.methods.join(', ')
        : (isBn ? 'POS, bKash, Nagad' : 'POS, bKash, Nagad');

    const dueSubText = Number(due.customers_count || 0) > 0
        ? `${fmtNum(due.customers_count)} জন কাস্টমার${due.order_invoices?.length ? ` (${due.order_invoices.slice(0, 2).join(', ')})` : ''}`
        : 'কোনো বাকি নেই';

    // Section 4: Channel & SMS/Call formatting
    const posCh = channelData.pos || { sales: 0, pcs: 0, orders: 0, pct: 0 };
    const webCh = channelData.web || { sales: 0, pcs: 0, orders: 0, pct: 0 };
    const otherCh = channelData.other || { sales: 0, pcs: 0, orders: 0, pct: 0 };

    // Section 5: P&L Statement + Where Every Taka Went
    const stmt = pnlCashflow.statement || {};
    const takaItems = Array.isArray(pnlCashflow.where_every_taka_went) ? pnlCashflow.where_every_taka_went : [];

    // Section 6: Unique non-duplicate items from existing dashboard
    const uniqueTriage = useMemo(
        () => (triage?.items || []).filter((it) => it.id !== 'stock'), // Low Stock already covered by Section 3!
        [triage]
    );
    const [orderRange, setOrderRange] = useState(30);
    const counts30 = Array.isArray(my?.counts30) ? my.counts30 : [];
    const orderSlice = orderRange === 30 ? counts30 : counts30.slice(-orderRange);
    const orderMax = Math.max(1, ...orderSlice.map((d) => Math.max(Number(d.created) || 0, Number(d.sent) || 0)));
    const orderCreatedSum = orderSlice.reduce((a, d) => a + Number(d.created || 0), 0);
    const orderSentSum = orderSlice.reduce((a, d) => a + Number(d.sent || 0), 0);
    const [checklistOpen, setChecklistOpen] = useState(!checklist?.allDone);

    const periodPrefix = meta.is_today
        ? 'আজকের'
        : meta.is_yesterday
            ? 'গতকালের'
            : `${toLocaleDigits(meta.range_label || '')}-এর`;

    return (
        <div className="sbd-root" data-testid="seller-dashboard-redesign">
            {/* ==================== 1. TODAY'S SUMMARY (DARK NAVY FULL-WIDTH PANEL) ==================== */}
            <section className="sbd-hero-panel" aria-label={t("Today's Summary")} data-testid="sbd-section-summary">
                <div className="sbd-hero-head">
                    <div>
                        <h2 className="sbd-hero-title">
                            {meta.is_today
                                ? "আজকের সারসংক্ষেপ · Today's Summary"
                                : `সারসংক্ষেপ · Summary (${toLocaleDigits(meta.range_label || '')})`}
                        </h2>
                        <p className="sbd-hero-sub">
                            রিয়েল-টাইম লাইভ ট্র্যাকিং · ক্লিক করে বিস্তারিত দেখুন
                        </p>
                    </div>
                </div>

                <div className="sbd-kpi-grid">
                    {/* Card 1: Sales + Dynamic Sparkline */}
                    <Link href={showFinance ? ledgerUrl('sales') : '/orders'} className="sbd-kpi-card" data-testid="sbd-card-sales">
                        <div>
                            <div className="sbd-kpi-top">
                                <span className="sbd-kpi-ic is-sales">
                                    <ShoppingBag size={15} strokeWidth={2.2} aria-hidden="true" />
                                </span>
                                <ArrowUpRight size={15} className="sbd-kpi-arrow" aria-hidden="true" />
                            </div>
                            <div className="sbd-kpi-lbl">{periodPrefix} বিক্রি (Sales)</div>
                            <div className="sbd-kpi-val sbd-num">{fmtMoney(sales.total)}</div>
                            <div className="sbd-kpi-sub sbd-num">
                                {fmtNum(sales.orders_count)}টি অর্ডার · {fmtNum(sales.pcs_count)}টি প্রোডাক্ট
                            </div>
                        </div>
                        <DynamicSparkline points={sales.sparkline} color="#10b981" id="sbdSalesSpark" />
                    </Link>

                    {/* Card 2: Cash Received */}
                    <Link href={showFinance ? ledgerUrl('cash_in') : '/finance'} className="sbd-kpi-card" data-testid="sbd-card-cash">
                        <div>
                            <div className="sbd-kpi-top">
                                <span className="sbd-kpi-ic is-cash">
                                    <Wallet size={15} strokeWidth={2.2} aria-hidden="true" />
                                </span>
                                <ArrowUpRight size={14} style={{ opacity: 0.45 }} aria-hidden="true" />
                            </div>
                            <div className="sbd-kpi-lbl">নগদ আদায় (Cash Received)</div>
                            <div className="sbd-kpi-val sbd-num">{fmtMoney(cash.total)}</div>
                            <div className="sbd-kpi-sub">{cashMethodsText}</div>
                        </div>
                    </Link>

                    {/* Card 3: Customer Due */}
                    <Link href={showFinance ? ledgerUrl('customer_due') : '/orders/pos?status=due'} className="sbd-kpi-card" data-testid="sbd-card-due">
                        <div>
                            <div className="sbd-kpi-top">
                                <span className="sbd-kpi-ic is-due">
                                    <Clock size={15} strokeWidth={2.2} aria-hidden="true" />
                                </span>
                                <ArrowUpRight size={14} style={{ opacity: 0.45 }} aria-hidden="true" />
                            </div>
                            <div className="sbd-kpi-lbl">কাস্টমার বাকি (Customer Due)</div>
                            <div className="sbd-kpi-val is-due sbd-num">{fmtMoney(due.total)}</div>
                            <div className="sbd-kpi-sub" title={dueSubText}>{dueSubText}</div>
                        </div>
                    </Link>

                    {/* Card 4: Expenses */}
                    <Link href={showFinance ? ledgerUrl('expenses') : '/finance'} className="sbd-kpi-card" data-testid="sbd-card-expenses">
                        <div>
                            <div className="sbd-kpi-top">
                                <span className="sbd-kpi-ic is-exp">
                                    <Receipt size={15} strokeWidth={2.2} aria-hidden="true" />
                                </span>
                                <ArrowUpRight size={14} style={{ opacity: 0.45 }} aria-hidden="true" />
                            </div>
                            <div className="sbd-kpi-lbl">{periodPrefix} খরচ (Expenses)</div>
                            <div className="sbd-kpi-val sbd-num">{fmtMoney(exp.total)}</div>
                            <div className="sbd-kpi-sub">
                                পণ্যের কেনা দাম + ডেলিভারি{Number(exp.operating_expenses || 0) > 0 ? ' + অন্যান্য' : ''}
                            </div>
                        </div>
                    </Link>

                    {/* Card 5: Net Profit (Green Highlight) + Dynamic Sparkline */}
                    <Link
                        href={showFinance ? ledgerUrl('profit') : '/reports/pl'}
                        className={`sbd-kpi-card ${isLoss ? 'is-loss' : 'is-profit'}`}
                        data-testid="sbd-card-profit"
                    >
                        <div>
                            <div className="sbd-kpi-top">
                                <span className="sbd-kpi-ic is-profit">
                                    <TrendingUp size={15} strokeWidth={2.2} aria-hidden="true" />
                                </span>
                                <ArrowUpRight size={15} className="sbd-kpi-arrow" aria-hidden="true" />
                            </div>
                            <div className="sbd-kpi-lbl">{periodPrefix} লাভ (Net Profit)</div>
                            <div className={`sbd-kpi-val sbd-num ${isLoss ? 'is-loss' : 'is-profit'}`}>
                                {fmtMoney(profit.total)}
                            </div>
                            <div className="sbd-kpi-sub sbd-num">
                                {toLocaleDigits(Number(profit.margin_pct || 0).toFixed(1))}% প্রফিট মার্জিন
                            </div>
                        </div>
                        <DynamicSparkline
                            points={profit.sparkline}
                            color={isLoss ? '#f87171' : '#34d399'}
                            id="sbdProfitSpark"
                        />
                    </Link>
                </div>

                {/* Bottom Line Strip */}
                <div className="sbd-hero-footer sbd-num" data-testid="sbd-hero-bottom-strip">
                    <Link href={showOrders ? ledgerUrl('orders') : '#'} className="sbd-hero-foot-item">
                        <span>মোট অর্ডার:</span>
                        <strong>{fmtNum(bottom.total_orders)}</strong>
                    </Link>
                    <span className="sbd-hero-foot-sep">|</span>
                    <Link href={showOrders ? '/orders' : '#'} className="sbd-hero-foot-item">
                        <span>ওয়েব অর্ডার:</span>
                        <strong>{fmtNum(bottom.web_orders)}</strong>
                    </Link>
                    <span className="sbd-hero-foot-sep">|</span>
                    <Link href={showOrders ? '/orders?status=Delivered' : '#'} className="sbd-hero-foot-item">
                        <span>ডেলিভারি:</span>
                        <strong>{fmtNum(bottom.delivered_orders)}</strong>
                    </Link>
                    <span className="sbd-hero-foot-sep">|</span>
                    <Link href="/billing" className="sbd-hero-foot-item">
                        <span>পয়েন্ট বাকি:</span>
                        <strong>{fmtNum(bottom.points_left)}</strong>
                    </Link>
                </div>
            </section>

            {/* ==================== 2. TODAY'S POS ORDERS + TODAY'S WEB ORDERS ==================== */}
            <section className="sbd-2col" aria-label={t('POS and Web Orders')} data-testid="sbd-section-orders">
                {/* Left: POS Orders */}
                <div className="sbd-card" data-testid="sbd-card-pos-orders">
                    <div className="sbd-card-head">
                        <div className="sbd-card-title-wrap">
                            <span className="sbd-card-ic is-indigo">
                                <Smartphone size={17} strokeWidth={2} aria-hidden="true" />
                            </span>
                            <div>
                                <h3 className="sbd-card-title">{periodPrefix} POS Orders</h3>
                                <p className="sbd-card-sub sbd-num">
                                    মোট {fmtNum(posSection.count)}টি অর্ডার · {fmtMoney(posSection.total)}
                                </p>
                            </div>
                        </div>
                    </div>

                    {posSection.rows?.length > 0 ? (
                        <div className="sbd-table-wrap">
                            <table className="sbd-table">
                                <thead>
                                    <tr>
                                        <th>ORDER ID</th>
                                        <th>PRODUCT</th>
                                        <th>TOTAL</th>
                                        <th>PAID/DUE</th>
                                        <th>STATUS</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {posSection.rows.map((r) => (
                                        <tr key={r.id}>
                                            <td>
                                                <Link href={`/orders/${r.id}`} className="sbd-order-link sbd-num">
                                                    #{r.invoice}
                                                </Link>
                                                <span className="sbd-order-time sbd-num">{toLocaleDigits(r.time || '')}</span>
                                            </td>
                                            <td className="sbd-num">{fmtNum(r.pcs)} pcs</td>
                                            <td className="sbd-num" style={{ fontWeight: 700 }}>{fmtMoney(r.total)}</td>
                                            <td className="sbd-num">
                                                <span>{fmtMoney(r.paid)} / </span>
                                                <span className={r.due > 0 ? 'sbd-due-amt' : ''}>{fmtMoney(r.due)}</span>
                                            </td>
                                            <td>
                                                {r.pay_status === 'due' ? (
                                                    <span className="sbd-badge is-warn">বাকি আছে</span>
                                                ) : r.pay_status === 'returned' ? (
                                                    <span className="sbd-badge is-danger">রিটার্ন</span>
                                                ) : r.pay_status === 'cancelled' ? (
                                                    <span className="sbd-badge is-muted">বাতিল</span>
                                                ) : (
                                                    <span className="sbd-badge is-ok">পুরো পাওয়া</span>
                                                )}
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    ) : (
                        <div className="sbd-empty-box">
                            <div>আজ এখনো কোনো POS অর্ডার হয়নি।</div>
                            <div>কাউন্টারে বিক্রি করলেই এখানে লাইভ দেখাবে।</div>
                        </div>
                    )}

                    <div className="sbd-card-foot">
                        <span className="sbd-foot-note">সব POS অর্ডার দেখুন</span>
                        <Link href="/orders/pos" className="sbd-dark-btn" data-testid="sbd-all-pos-orders-btn">
                            <span>সব POS অর্ডার দেখুন</span>
                            <ArrowRight size={13} aria-hidden="true" />
                        </Link>
                    </div>
                </div>

                {/* Right: Web Orders + Order Stages */}
                <div className="sbd-card" data-testid="sbd-card-web-orders">
                    <div className="sbd-card-head">
                        <div className="sbd-card-title-wrap">
                            <span className="sbd-card-ic is-emerald">
                                <Globe size={17} strokeWidth={2} aria-hidden="true" />
                            </span>
                            <div>
                                <h3 className="sbd-card-title">{periodPrefix} Web Orders</h3>
                                <p className="sbd-card-sub">
                                    Website থেকে অর্ডার এলেই এখানে লাইভ দেখাবে
                                </p>
                            </div>
                        </div>
                    </div>

                    {webSection.rows?.length > 0 ? (
                        <div className="sbd-table-wrap">
                            <table className="sbd-table">
                                <thead>
                                    <tr>
                                        <th>ORDER ID</th>
                                        <th>PRODUCT</th>
                                        <th>TOTAL</th>
                                        <th>ADVANCE/COD</th>
                                        <th>STATUS</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {webSection.rows.map((r) => (
                                        <tr key={r.id}>
                                            <td>
                                                <Link href={`/orders/${r.id}`} className="sbd-order-link sbd-num">
                                                    #{r.invoice}
                                                </Link>
                                                <span className="sbd-order-time sbd-num">
                                                    {toLocaleDigits(r.time || '')}
                                                    {r.is_woo ? ` · Woo #${r.woo_order_id}` : r.source ? ` · ${r.source}` : ''}
                                                </span>
                                            </td>
                                            <td className="sbd-num">{fmtNum(r.pcs)} pcs</td>
                                            <td className="sbd-num" style={{ fontWeight: 700 }}>{fmtMoney(r.total)}</td>
                                            <td className="sbd-num">
                                                <span>{fmtMoney(r.advance)} / </span>
                                                <span style={{ color: '#64748b' }}>{fmtMoney(r.cod)}</span>
                                            </td>
                                            <td>
                                                <span className={`sbd-badge ${
                                                    r.status === 'Delivered' ? 'is-ok'
                                                        : r.status === 'Cancelled' || r.status === 'Returned' ? 'is-danger'
                                                            : r.status === 'Shipped' ? 'is-info'
                                                                : r.status === 'Processing' ? 'is-purple'
                                                                    : 'is-warn'
                                                }`}>
                                                    {t(r.status)}
                                                </span>
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    ) : (
                        <div className="sbd-empty-box" data-testid="sbd-web-orders-empty">
                            <div>আজ এখনো কোনো Web Order আসেনি।</div>
                            <div>Order এলেই এখানে লাইভ দেখাবে।</div>
                        </div>
                    )}

                    <div style={{ display: 'flex', justifyContent: 'flex-end', marginTop: 12 }}>
                        <Link href="/orders" className="sbd-dark-btn" data-testid="sbd-all-web-orders-btn">
                            <span>সব Web Order দেখুন</span>
                            <ArrowRight size={13} aria-hidden="true" />
                        </Link>
                    </div>

                    {/* Order Stages (Explicitly inside Web Orders card, NEVER inside SMS & Call) */}
                    <div className="sbd-stages-box" data-testid="sbd-order-stages">
                        <div className="sbd-stages-lbl">Order Stages · কোন অর্ডার কোথায় আছে</div>
                        <div className="sbd-stages-pills sbd-num">
                            <Link href="/orders?status=Pending" className="sbd-stage-pill is-pending">
                                Pending {fmtNum(webSection.stages?.pending ?? 0)}
                            </Link>
                            <Link href="/orders?status=Processing" className="sbd-stage-pill is-processing">
                                Processing {fmtNum(webSection.stages?.processing ?? 0)}
                            </Link>
                            <Link href="/orders?status=Shipped" className="sbd-stage-pill is-shipped">
                                Shipped {fmtNum(webSection.stages?.shipped ?? 0)}
                            </Link>
                            <Link href="/orders?status=Delivered" className="sbd-stage-pill is-delivered">
                                Delivered {fmtNum(webSection.stages?.delivered ?? 0)}
                            </Link>
                            <Link href="/orders?status=Cancelled" className="sbd-stage-pill is-cancelled">
                                Cancelled {fmtNum(webSection.stages?.cancelled ?? 0)}
                            </Link>
                        </div>
                    </div>
                </div>
            </section>

            {/* ==================== 3. LIVE STOCK & PRODUCT (FULL WIDTH) ==================== */}
            {showInventory && (
                <section className="sbd-card" aria-label={t('Live Stock & Product')} data-testid="sbd-section-stock">
                    <div className="sbd-card-head">
                        <div className="sbd-card-title-wrap">
                            <span className="sbd-card-ic is-amber">
                                <Package size={17} strokeWidth={2} aria-hidden="true" />
                            </span>
                            <div>
                                <h3 className="sbd-card-title">লাইভ স্টক ও প্রোডাক্ট · Live Stock &amp; Product</h3>
                                <p className="sbd-card-sub">সব প্রোডাক্টের লাইভ স্টক এক নজরে</p>
                            </div>
                        </div>
                    </div>

                    {/* 4 Pastel Stat Cards */}
                    <div className="sbd-stock-stats sbd-num">
                        <Link href="/inventory/products" className="sbd-stock-stat is-blue" data-testid="sbd-stat-total-products">
                            <div className="sbd-stock-stat-k">মোট Product</div>
                            <div className="sbd-stock-stat-v">{fmtNum(stockSection.stats?.total_products ?? 0)}</div>
                        </Link>
                        <Link href="/inventory/products" className="sbd-stock-stat is-green" data-testid="sbd-stat-total-pcs">
                            <div className="sbd-stock-stat-k">স্টকে আছে</div>
                            <div className="sbd-stock-stat-v">{fmtNum(stockSection.stats?.total_pcs ?? 0)} pcs</div>
                        </Link>
                        <Link href={showReports ? '/reports/valuation' : '/inventory/dashboard'} className="sbd-stock-stat is-purple" data-testid="sbd-stat-stock-value">
                            <div className="sbd-stock-stat-k">স্টকের দাম</div>
                            <div className="sbd-stock-stat-v">{fmtMoney(stockSection.stats?.stock_value ?? 0)}</div>
                        </Link>
                        <button
                            type="button"
                            onClick={() => handleStockFilterClick('low')}
                            className="sbd-stock-stat is-peach"
                            style={{ textAlign: 'left', border: 'none', cursor: 'pointer' }}
                            data-testid="sbd-stat-low-out"
                        >
                            <div className="sbd-stock-stat-k">স্টক কম / শেষ</div>
                            <div className="sbd-stock-stat-v">
                                {fmtNum(stockSection.stats?.low_count ?? 0)} / {fmtNum(stockSection.stats?.out_count ?? 0)}
                            </div>
                        </button>
                    </div>

                    {/* Server-Side Search + Filter Buttons */}
                    <div className="sbd-stock-toolbar">
                        <div className="sbd-stock-search">
                            <Search size={14} className="sbd-stock-search-ic" aria-hidden="true" />
                            <input
                                type="search"
                                value={stockSearch}
                                onChange={(e) => setStockSearch(e.target.value)}
                                placeholder="Search products..."
                                aria-label="Search products"
                                data-testid="sbd-stock-search-input"
                            />
                        </div>

                        <div className="sbd-filter-pills" role="group" aria-label="Stock filters">
                            {[
                                ['all', 'সব প্রোডাক্ট'],
                                ['low', 'স্টক কম'],
                                ['out', 'স্টক শেষ'],
                                ['sold', 'বিক্রি হয়েছে'],
                            ].map(([key, label]) => (
                                <button
                                    key={key}
                                    type="button"
                                    className={`sbd-filter-btn ${stockFilter === key ? 'is-active' : ''}`}
                                    onClick={() => handleStockFilterClick(key)}
                                    data-testid={`sbd-stock-filter-${key}`}
                                >
                                    {label}
                                </button>
                            ))}
                        </div>
                    </div>

                    {/* Product Table */}
                    <div className="sbd-table-wrap" style={{ opacity: stockLoading ? 0.6 : 1, transition: 'opacity 0.15s ease' }}>
                        <table className="sbd-table" data-testid="sbd-stock-table">
                            <thead>
                                <tr>
                                    <th>PRODUCT</th>
                                    <th>STOCK ছিল</th>
                                    <th>আজ POS</th>
                                    <th>আজ WEB</th>
                                    <th>মোট বিক্রি</th>
                                    <th>বাকি আছে</th>
                                    <th>অবস্থা</th>
                                </tr>
                            </thead>
                            <tbody>
                                {(stockState.rows || []).length === 0 ? (
                                    <tr>
                                        <td colSpan={7} style={{ textAlign: 'center', padding: '26px 12px', color: '#64748b' }}>
                                            কোনো প্রোডাক্ট পাওয়া যায়নি।
                                        </td>
                                    </tr>
                                ) : (
                                    stockState.rows.map((p) => (
                                        <tr key={p.id}>
                                            <td>
                                                <div className="sbd-prod-cell">
                                                    <span className="sbd-prod-name">{p.name}</span>
                                                    <div className="sbd-bar-track" title={`${p.remaining} pcs বাকি`}>
                                                        <div
                                                            className={`sbd-bar-fill is-${p.status}`}
                                                            style={{ width: `${p.bar_pct}%` }}
                                                        />
                                                    </div>
                                                </div>
                                            </td>
                                            <td className="sbd-num">{fmtNum(p.opening_stock)} pcs</td>
                                            <td className="sbd-num">{fmtNum(p.pos_sold)} pcs</td>
                                            <td className="sbd-num">{fmtNum(p.web_sold)} pcs</td>
                                            <td className="sbd-num" style={{ fontWeight: 700 }}>{fmtNum(p.total_sold)} pcs</td>
                                            <td className="sbd-num" style={{ fontWeight: 800, color: p.remaining <= 0 ? '#dc2626' : '#0f172a' }}>
                                                {fmtNum(p.remaining)} pcs
                                            </td>
                                            <td>
                                                {p.status === 'out' ? (
                                                    <span className="sbd-badge is-danger">স্টক শেষ</span>
                                                ) : p.status === 'low' ? (
                                                    <span className="sbd-badge is-warn">স্টক কম</span>
                                                ) : (
                                                    <span className="sbd-badge is-ok">ঠিক আছে</span>
                                                )}
                                            </td>
                                        </tr>
                                    ))
                                )}
                            </tbody>
                        </table>
                    </div>

                    <div className="sbd-card-foot">
                        <span className="sbd-foot-note sbd-num">
                            প্রথম ১০টা product দেখাচ্ছে, আজ বেশি বিক্রি হওয়াগুলো উপরে
                            {Number(stockState.total_matching || 0) > 10
                                ? ` · মোট ${fmtNum(stockState.total_matching)}টি`
                                : ''}
                        </span>

                        <div style={{ display: 'flex', alignItems: 'center', gap: 10, flexWrap: 'wrap' }}>
                            {Number(stockState.last_page || 1) > 1 && (
                                <div className="sbd-pager">
                                    <button
                                        type="button"
                                        className="sbd-pager-btn"
                                        disabled={(stockState.page || 1) <= 1 || stockLoading}
                                        onClick={() => fetchStockPage(stockSearch, stockFilter, (stockState.page || 1) - 1)}
                                    >
                                        আগের
                                    </button>
                                    <span className="sbd-foot-note sbd-num">
                                        {fmtNum(stockState.page || 1)} / {fmtNum(stockState.last_page || 1)}
                                    </span>
                                    <button
                                        type="button"
                                        className="sbd-pager-btn"
                                        disabled={(stockState.page || 1) >= (stockState.last_page || 1) || stockLoading}
                                        onClick={() => fetchStockPage(stockSearch, stockFilter, (stockState.page || 1) + 1)}
                                    >
                                        পরের
                                    </button>
                                </div>
                            )}
                            <Link href="/inventory/products" className="sbd-dark-btn" data-testid="sbd-all-products-btn">
                                <span>সব Product দেখুন</span>
                                <ArrowRight size={13} aria-hidden="true" />
                            </Link>
                        </div>
                    </div>
                </section>
            )}

            {/* ==================== 4. SMS & CALL + SALES BY CHANNEL ==================== */}
            <section className="sbd-2col" aria-label={t('SMS, Call and Sales by Channel')} data-testid="sbd-section-comms-channel">
                {/* Left: SMS & Call */}
                <div className="sbd-card" data-testid="sbd-card-sms-call">
                    <div className="sbd-card-head">
                        <div className="sbd-card-title-wrap">
                            <span className="sbd-card-ic is-emerald">
                                <MessageSquare size={17} strokeWidth={2} aria-hidden="true" />
                            </span>
                            <div>
                                <h3 className="sbd-card-title">
                                    <span>যোগাযোগ · SMS &amp; Call</span>
                                    <span className="sbd-live-pill">Live</span>
                                </h3>
                                <p className="sbd-card-sub">SMS balance আর আজকের call-এর হিসাব</p>
                            </div>
                        </div>
                    </div>

                    <div className="sbd-sms-grid sbd-num">
                        <Link href="/marketing/sms" className="sbd-sms-box" data-testid="sbd-sms-balance">
                            <span className="sbd-sms-k">SMS ব্যালেন্স</span>
                            <span className="sbd-sms-v">{fmtMoney(smsCall.sms_balance_bdt ?? 0)}</span>
                            <span className="sbd-sms-s">
                                {Number(smsCall.sms_balance_bdt || 0) > 0 && smsCall.sms_rate_configured
                                    ? `${fmtNum(smsCall.sms_remaining_count)} SMS বাকি আছে${smsCall.sms_validity ? `, মেয়াদ ${smsCall.sms_validity}` : ''}`
                                    : (Number(smsCall.sms_balance_bdt || 0) > 0
                                        ? 'SMS ব্যালেন্স সক্রিয় আছে'
                                        : '০ SMS বাকি · প্যাকেজ চালু হলে দেখাবে')}
                            </span>
                        </Link>

                        <Link href="/marketing/report" className="sbd-sms-box" data-testid="sbd-sms-sent">
                            <span className="sbd-sms-k">SMS পাঠানো হয়েছে</span>
                            <span className="sbd-sms-v">{fmtNum(smsCall.sms_sent_count ?? 0)}</span>
                            <span className="sbd-sms-s">
                                {Number(smsCall.sms_sent_count || 0) > 0
                                    ? `${periodPrefix} মোট পাঠানো SMS`
                                    : 'আজ কোনো SMS পাঠানো হয়নি'}
                            </span>
                        </Link>

                        <Link href="/call-center/dashboard" className="sbd-sms-box" data-testid="sbd-call-balance">
                            <span className="sbd-sms-k">Call ব্যালেন্স</span>
                            <span className="sbd-sms-v is-green">{fmtMoney(smsCall.call_balance_bdt ?? 0)}</span>
                            <span className="sbd-sms-s">
                                {Number(smsCall.call_minutes_left || 0) > 0
                                    ? `${fmtNum(smsCall.call_minutes_left)} মিনিট বাকি আছে`
                                    : `${fmtNum(smsCall.call_total_count ?? 0)}টি কল করা হয়েছে`}
                            </span>
                        </Link>

                        <Link href="/call-center/history" className="sbd-sms-box" data-testid="sbd-call-count">
                            <span className="sbd-sms-k">Call হয়েছে</span>
                            <span className="sbd-sms-v">{fmtNum(smsCall.call_total_count ?? 0)}</span>
                            <span className="sbd-sms-s">
                                Incoming {fmtNum(smsCall.call_incoming ?? 0)} · Outgoing {fmtNum(smsCall.call_outgoing ?? 0)} · Missed {fmtNum(smsCall.call_missed ?? 0)}
                            </span>
                        </Link>
                    </div>
                </div>

                {/* Right: Sales by Channel */}
                <div className="sbd-card" data-testid="sbd-card-sales-channel">
                    <div className="sbd-card-head">
                        <div className="sbd-card-title-wrap">
                            <span className="sbd-card-ic is-purple">
                                <PieChart size={17} strokeWidth={2} aria-hidden="true" />
                            </span>
                            <div>
                                <h3 className="sbd-card-title">চ্যানেল ভিত্তিক বিক্রি · Sales by Channel</h3>
                                <p className="sbd-card-sub">Summary of sales by POS vs Web</p>
                            </div>
                        </div>
                    </div>

                    <div className="sbd-donuts-row">
                        <ChannelRing
                            pct={posCh.pct}
                            color="#4f46e5"
                            track="#ede9fe"
                            title="POS Sales"
                            primaryText={posCh.sales > 0 ? fmtMoney(posCh.sales) : '0%'}
                            subText={`${fmtNum(posCh.pcs)} pcs, ${fmtNum(posCh.orders)} orders`}
                        />
                        <ChannelRing
                            pct={webCh.pct}
                            color="#10b981"
                            track="#ede9fe"
                            title="Web Sales"
                            primaryText={webCh.sales > 0 ? fmtMoney(webCh.sales) : '0%'}
                            subText={webCh.orders > 0 ? `${fmtNum(webCh.pcs)} pcs, ${fmtNum(webCh.orders)} orders` : '0 orders'}
                        />
                    </div>

                    <div className="sbd-chan-boxes sbd-num">
                        <Link href="/orders/pos" className="sbd-chan-box" style={{ textDecoration: 'none' }}>
                            <div className="sbd-chan-k">
                                <span className="sbd-chan-dot" style={{ background: '#4f46e5' }} />
                                <span>POS বিক্রি</span>
                            </div>
                            <div className="sbd-chan-v">
                                {fmtMoney(posCh.sales)} ({fmtNum(posCh.pcs)} পিস)
                            </div>
                        </Link>
                        <Link href="/orders" className="sbd-chan-box" style={{ textDecoration: 'none' }}>
                            <div className="sbd-chan-k">
                                <span className="sbd-chan-dot" style={{ background: '#10b981' }} />
                                <span>ওয়েব বিক্রি</span>
                            </div>
                            <div className="sbd-chan-v">
                                {fmtMoney(webCh.sales)} ({fmtNum(webCh.pcs)} পিস)
                            </div>
                        </Link>
                    </div>

                    {Number(otherCh.sales || 0) > 0 && (
                        <div className="sbd-chan-box sbd-num" style={{ marginTop: 10 }}>
                            <div className="sbd-chan-k">
                                <span className="sbd-chan-dot" style={{ background: '#f59e0b' }} />
                                <span>অন্যান্য (Facebook / Manual)</span>
                            </div>
                            <div className="sbd-chan-v">
                                {fmtMoney(otherCh.sales)} ({fmtNum(otherCh.pcs)} পিস · {fmtNum(otherCh.orders)} অর্ডার)
                            </div>
                        </div>
                    )}
                </div>
            </section>

            {/* ==================== 5. PROFIT, LOSS & CASH FLOW (FULL WIDTH) ==================== */}
            {showFinance && (
                <section className="sbd-card" aria-label={t('Profit, Loss & Cash Flow')} data-testid="sbd-section-pnl">
                    <div className="sbd-card-head">
                        <div className="sbd-card-title-wrap">
                            <span className="sbd-card-ic is-purple">
                                <BarChart3 size={17} strokeWidth={2} aria-hidden="true" />
                            </span>
                            <div>
                                <h3 className="sbd-card-title">লাভ-ক্ষতি ও অর্থ প্রবাহ · Profit, Loss &amp; Cash Flow</h3>
                                <p className="sbd-card-sub">{periodPrefix} লাভ-ক্ষতির ধাপে ধাপে হিসাব</p>
                            </div>
                        </div>
                        {showReports && (
                            <Link href="/reports/pl" className="sbd-dark-btn">
                                <span>পূর্ণ রিপোর্ট</span>
                                <ArrowUpRight size={13} aria-hidden="true" />
                            </Link>
                        )}
                    </div>

                    <div className="sbd-pnl-grid sbd-num">
                        {/* Left Box: Profit & Loss Statement */}
                        <div className="sbd-pnl-box" data-testid="sbd-pnl-statement">
                            <h4 className="sbd-pnl-box-title">
                                <span>লাভ-ক্ষতি বিবরণী (Profit &amp; Loss Statement)</span>
                            </h4>

                            <div className="sbd-pnl-row is-bold">
                                <span>মোট বিক্রি (Sales)</span>
                                <span className="sbd-pnl-amt">{fmtMoney(stmt.sales)}</span>
                            </div>
                            <div className="sbd-pnl-row">
                                <span>পণ্যের কেনা দাম (Cost of Goods)</span>
                                <span className="sbd-pnl-amt is-neg">− {fmtMoney(stmt.cogs)}</span>
                            </div>
                            <div className="sbd-pnl-row is-bold">
                                <span>Gross Profit</span>
                                <span className={`sbd-pnl-amt ${Number(stmt.gross_profit || 0) < 0 ? 'is-neg' : 'is-pos'}`}>
                                    {fmtMoney(stmt.gross_profit)}
                                </span>
                            </div>
                            <div className="sbd-pnl-row">
                                <span>ডেলিভারি ও অন্যান্য খরচ</span>
                                <span className="sbd-pnl-amt is-neg">− {fmtMoney(stmt.delivery_and_other)}</span>
                            </div>
                            {Number(stmt.other_income || 0) > 0 && (
                                <div className="sbd-pnl-row">
                                    <span>অন্যান্য আয় (Other Income)</span>
                                    <span className="sbd-pnl-amt is-pos">+ {fmtMoney(stmt.other_income)}</span>
                                </div>
                            )}
                            <div className="sbd-pnl-row is-bold" style={{ paddingTop: 12 }}>
                                <span>নিট লাভ (Net Profit)</span>
                                <span className={`sbd-net-badge ${Number(stmt.net_profit || 0) < 0 ? 'is-loss' : ''}`}>
                                    {fmtMoney(stmt.net_profit)}
                                </span>
                            </div>
                        </div>

                        {/* Right Box: Where Every Taka Went */}
                        <div className="sbd-pnl-box" data-testid="sbd-where-every-taka-went">
                            <h4 className="sbd-pnl-box-title">
                                <span>অর্থ প্রবাহ ও বণ্টন (Where Every Taka Went)</span>
                            </h4>

                            <div className="sbd-taka-list">
                                {takaItems.map((item) => {
                                    const barW = Math.min(100, Math.max(0, Number(item.pct) || 0));
                                    return (
                                        <div key={item.key}>
                                            <div className="sbd-taka-item-top">
                                                <span className="sbd-taka-lbl">{item.label}</span>
                                                <div className="sbd-taka-right">
                                                    <span className="sbd-taka-amt">{fmtMoney(item.amount)}</span>
                                                    <span className="sbd-taka-pct">{toLocaleDigits(Number(item.pct || 0).toFixed(1))}%</span>
                                                </div>
                                            </div>
                                            <div className="sbd-taka-track">
                                                <div
                                                    className="sbd-taka-bar"
                                                    style={{ width: `${barW}%`, background: item.color }}
                                                />
                                            </div>
                                        </div>
                                    );
                                })}
                            </div>
                        </div>
                    </div>
                </section>
            )}

            {/* ==================== 6. UNIQUE EXISTING SECTIONS (AT BOTTOM, ZERO DUPLICATES, MATCHING DESIGN) ==================== */}
            <div className="sbd-sec6-head">
                <span className="sbd-sec6-kicker">অতিরিক্ত তথ্য · Operations &amp; Trends</span>
            </div>

            {uniqueTriage.length > 0 && (
                <div className="sbd-triage-row" data-testid="sbd-section-triage">
                    {uniqueTriage.map((item) => (
                        <Link key={item.id} href={item.href} className="sbd-triage-tile">
                            <div style={{ display: 'flex', alignItems: 'center', justifyContent: 'space-between', fontSize: 12, fontWeight: 600, color: '#475569' }}>
                                <span>{t(item.title)}</span>
                                <TriageIcon id={item.id} />
                            </div>
                            <div className="sbd-num" style={{ fontSize: 20, fontWeight: 800, color: '#0f172a' }}>
                                {fmtNum(item.primaryValue)}
                            </div>
                            <div style={{ fontSize: 11.5, color: '#64748b' }}>{t(item.secondaryText)}</div>
                        </Link>
                    ))}
                </div>
            )}

            <section className="sbd-2col" data-testid="sbd-section-extra">
                {/* Courier Success Rate (Unique info — Order Stages already in Section 2) */}
                <div className="sbd-card">
                    <div className="sbd-card-head">
                        <div className="sbd-card-title-wrap">
                            <span className="sbd-card-ic is-emerald">
                                <Truck size={17} strokeWidth={2} aria-hidden="true" />
                            </span>
                            <div>
                                <h3 className="sbd-card-title">কুরিয়ার সাকসেস রেট · Courier Success</h3>
                                <p className="sbd-card-sub">Delivered বনাম Return ও Cancelled অনুপাত</p>
                            </div>
                        </div>
                        {showReports && (
                            <Link href="/reports/courier" className="sbd-dark-btn">
                                <span>Courier Report</span>
                                <ArrowUpRight size={13} aria-hidden="true" />
                            </Link>
                        )}
                    </div>

                    <div style={{ display: 'flex', alignItems: 'center', gap: 18, flexWrap: 'wrap' }}>
                        <CourierRing pct={hero?.successRate} />
                        <div style={{ flex: 1, minWidth: 160 }}>
                            <div className="sbd-num" style={{ fontSize: 13.5, fontWeight: 700, color: '#0f172a', marginBottom: 6 }}>
                                {hero?.successRate === null || hero?.successRate === undefined
                                    ? 'এই সময়ে এখনো কোনো ডেলিভারি বা রিটার্ন হয়নি।'
                                    : `${fmtNum(hero.delivered)} ডেলিভার্ড · ${fmtNum(hero.returned)} রিটার্ন · ${fmtNum(hero.cancelled)} বাতিল`}
                            </div>
                            <div className="sbd-num" style={{ fontSize: 12, color: '#64748b' }}>
                                কুরিয়ারে বাকি COD: <strong style={{ color: '#0f172a' }}>{fmtMoney(hero?.pendingCod ?? 0)}</strong>
                            </div>
                        </div>
                    </div>
                </div>

                {/* 30-Day Order Trend (Unique historical trend not in Sections 1-5) */}
                <div className="sbd-card">
                    <div className="sbd-card-head">
                        <div className="sbd-card-title-wrap">
                            <span className="sbd-card-ic is-indigo">
                                <BarChart3 size={17} strokeWidth={2} aria-hidden="true" />
                            </span>
                            <div>
                                <h3 className="sbd-card-title">অর্ডার ট্রেন্ড · Order Counts</h3>
                                <p className="sbd-card-sub sbd-num">
                                    তৈরি {fmtNum(orderCreatedSum)} · কুরিয়ারে পাঠানো {fmtNum(orderSentSum)}
                                </p>
                            </div>
                        </div>
                        <div className="sbd-filter-pills">
                            {[7, 14, 30].map((r) => (
                                <button
                                    key={r}
                                    type="button"
                                    className={`sbd-filter-btn ${orderRange === r ? 'is-active' : ''}`}
                                    style={{ padding: '4px 9px', fontSize: 11 }}
                                    onClick={() => setOrderRange(r)}
                                >
                                    {toLocaleDigits(r)}d
                                </button>
                            ))}
                        </div>
                    </div>

                    <div style={{ display: 'flex', alignItems: 'flex-end', gap: 4, height: 108, paddingTop: 8, borderBottom: '1px solid #f1f5f9' }}>
                        {orderSlice.map((d, idx) => {
                            const hC = Math.round(((Number(d.created) || 0) / orderMax) * 86);
                            const hS = Math.round(((Number(d.sent) || 0) / orderMax) * 86);
                            return (
                                <div
                                    key={idx}
                                    style={{ flex: 1, display: 'flex', alignItems: 'flex-end', justifyContent: 'center', gap: 2, height: '100%' }}
                                    title={`${d.date}: তৈরি ${d.created}, পাঠানো ${d.sent}`}
                                >
                                    <div style={{ width: '42%', minWidth: 3, height: Math.max(2, hC), borderRadius: '3px 3px 0 0', background: '#4f46e5' }} />
                                    <div style={{ width: '42%', minWidth: 3, height: Math.max(2, hS), borderRadius: '3px 3px 0 0', background: '#10b981' }} />
                                </div>
                            );
                        })}
                    </div>
                    <div style={{ display: 'flex', justifyContent: 'space-between', marginTop: 6, fontSize: 10.5, color: '#94a3b8' }}>
                        <span>{orderSlice[0]?.date || ''}</span>
                        <span>{orderSlice[orderSlice.length - 1]?.date || ''}</span>
                    </div>
                </div>
            </section>

            {/* Shop Setup Checklist (only shown when incomplete) */}
            {checklist && !checklist.allDone && (
                <section className="sbd-card" data-testid="sbd-section-checklist">
                    <div className="sbd-card-head" style={{ marginBottom: checklistOpen ? 12 : 0 }}>
                        <div>
                            <h3 className="sbd-card-title">
                                {t('Shop Setup Checklist')} · <span className="sbd-num">{toLocaleDigits(`${checklist.completed}/${checklist.total}`)}</span>
                            </h3>
                            <p className="sbd-card-sub">{t('Complete remaining items to run smoothly.')}</p>
                        </div>
                        <button
                            type="button"
                            className="sbd-filter-btn"
                            onClick={() => setChecklistOpen((v) => !v)}
                        >
                            {checklistOpen ? t('Hide') : t('Show')}
                        </button>
                    </div>
                    {checklistOpen && (
                        <div style={{ display: 'grid', gridTemplateColumns: 'repeat(auto-fit, minmax(220px, 1fr))', gap: 10 }}>
                            {checklist.items.map((step) => (
                                <Link
                                    key={step.key}
                                    href={step.href}
                                    style={{
                                        display: 'flex',
                                        alignItems: 'center',
                                        gap: 8,
                                        padding: '9px 12px',
                                        borderRadius: 10,
                                        border: '1px solid #eef2f7',
                                        background: step.done ? '#f0fdf4' : '#f8fafc',
                                        color: '#1e293b',
                                        textDecoration: 'none',
                                        fontSize: 12.5,
                                        fontWeight: 600,
                                    }}
                                >
                                    {step.done
                                        ? <CheckCircle2 size={15} color="#16a34a" aria-hidden="true" />
                                        : <Circle size={15} color="#94a3b8" aria-hidden="true" />}
                                    <span style={{ flex: 1 }}>{t(step.label)}</span>
                                    <ArrowUpRight size={13} color="#94a3b8" aria-hidden="true" />
                                </Link>
                            ))}
                        </div>
                    )}
                </section>
            )}

            {/* Pre-connect WooCommerce History (only shown if historical orders exist) */}
            {history && Number(history.orders || 0) > 0 && (
                <section className="sbd-card" data-testid="sbd-section-history">
                    <div className="sbd-card-head" style={{ marginBottom: 8 }}>
                        <div>
                            <h3 className="sbd-card-title">Scalenow Bd-এর আগের স্টোর ইতিহাস · Before Scalenow Bd</h3>
                            <p className="sbd-card-sub sbd-num">
                                মোট {fmtNum(history.orders)}টি পুরোনো অর্ডার · ডেলিভার্ড {fmtNum(history.delivered)} · বিক্রি {fmtMoney(history.revenue)}
                            </p>
                        </div>
                    </div>
                </section>
            )}
        </div>
    );
}
