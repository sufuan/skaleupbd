import { useMemo, useState } from 'react';
import { Head, Link } from '@inertiajs/react';
import {
    AlertTriangle,
    ArrowUpRight,
    CheckCircle2,
    Clock,
    CreditCard,
    Layers,
    Package,
    Receipt,
    ShieldAlert,
    Store,
    TrendingUp,
    Users,
} from 'lucide-react';
import AppLayout from '@/Layouts/AppLayout';
import { EmptyState, PageHeader, Skeleton } from '@/Components/UI/DesignSystem';
import { t } from '@/lib/i18n';
import { tk, toLocaleDigits } from '@/lib/money';

const PKG_COLORS = ['#7C3AED', '#2563EB', '#12805C', '#D97706', '#0891B2', '#D12053'];
const METHOD_COLORS = {
    bKash: '#D12053',
    Nagad: '#EA580C',
    'Bank Transfer': '#2563EB',
    Bank: '#2563EB',
    Rocket: '#7C3AED',
    Cash: '#12805C',
    Manual: '#0891B2',
};

function fmtNum(val) {
    return toLocaleDigits(Number(val || 0).toLocaleString('en-IN'));
}

function fmtPct(part, whole) {
    if (!whole || whole <= 0) return toLocaleDigits('0%');
    return toLocaleDigits(`${Math.round((part / whole) * 100)}%`);
}

function PackageDonut({ items, activeIdx, onHover, totalSellers }) {
    const size = 152;
    const stroke = 22;
    const r = (size - stroke) / 2;
    const c = 2 * Math.PI * r;
    const sum = items.reduce((acc, p) => acc + (Number(p.sellers) || 0), 0);
    let offset = 0;

    return (
        <div className="padm-donut-wrap">
            <svg
                width={size}
                height={size}
                viewBox={`0 0 ${size} ${size}`}
                className="padm-donut-svg"
                role="img"
                aria-label={t('Sellers by package')}
            >
                <circle
                    cx={size / 2}
                    cy={size / 2}
                    r={r}
                    fill="none"
                    stroke="var(--donut-track)"
                    strokeWidth={stroke}
                />
                {sum > 0 &&
                    items.map((p, idx) => {
                        const val = Number(p.sellers) || 0;
                        if (val <= 0) return null;
                        const frac = val / sum;
                        const segLen = Math.max(0, frac * c - 1.5);
                        const seg = (
                            <circle
                                key={p.name}
                                cx={size / 2}
                                cy={size / 2}
                                r={r}
                                fill="none"
                                stroke={PKG_COLORS[idx % PKG_COLORS.length]}
                                strokeWidth={activeIdx === idx ? stroke + 4 : stroke}
                                strokeDasharray={`${segLen} ${c}`}
                                strokeDashoffset={-offset * c}
                                opacity={activeIdx === null || activeIdx === idx ? 1 : 0.45}
                                style={{ transition: 'opacity .16s ease, stroke-width .16s ease', cursor: 'pointer' }}
                                onMouseEnter={() => onHover(idx)}
                                onMouseLeave={() => onHover(null)}
                            />
                        );
                        offset += frac;
                        return seg;
                    })}
            </svg>
            <div className="padm-donut-center">
                <span className="padm-donut-val sn-num">
                    {activeIdx !== null && items[activeIdx]
                        ? fmtNum(items[activeIdx].sellers)
                        : fmtNum(totalSellers)}
                </span>
                <span className="padm-donut-lbl">
                    {activeIdx !== null && items[activeIdx]
                        ? items[activeIdx].name
                        : t('sellers')}
                </span>
            </div>
        </div>
    );
}

function LoadingSkeleton() {
    return (
        <div className="padm-pg" aria-busy="true" aria-label={t('Loading')}>
            <div className="padm-head-skel">
                <div>
                    <div className="sn-skel" style={{ height: 24, width: 210 }} />
                    <div className="sn-skel" style={{ height: 14, width: 320, marginTop: 8 }} />
                </div>
                <div className="flex gap-2">
                    <div className="sn-skel" style={{ height: 38, width: 96 }} />
                    <div className="sn-skel" style={{ height: 38, width: 112 }} />
                </div>
            </div>

            <div className="sn-card" style={{ marginBottom: 16 }}>
                <div className="sn-skel" style={{ height: 16, width: 170, marginBottom: 12 }} />
                <div className="padm-attn-grid">
                    {[0, 1, 2].map((i) => (
                        <div key={i} className="sn-skel" style={{ height: 64, borderRadius: 10 }} />
                    ))}
                </div>
            </div>

            <div className="padm-kpis">
                {[0, 1, 2, 3].map((i) => (
                    <div key={i} className="padm-kpi">
                        <div className="sn-skel" style={{ height: 12, width: '55%' }} />
                        <div className="sn-skel" style={{ height: 30, width: '48%', marginTop: 12 }} />
                        <div className="sn-skel" style={{ height: 12, width: '80%', marginTop: 10 }} />
                    </div>
                ))}
            </div>

            <div className="padm-pulse">
                {[0, 1, 2, 3].map((i) => (
                    <div key={i} className="padm-pulse-item">
                        <div className="sn-skel" style={{ height: 11, width: '50%' }} />
                        <div className="sn-skel" style={{ height: 22, width: '65%', marginTop: 8 }} />
                        <div className="sn-skel" style={{ height: 11, width: '75%', marginTop: 6 }} />
                    </div>
                ))}
            </div>

            <div className="padm-2col">
                <div className="sn-card"><Skeleton rows={5} height={18} /></div>
                <div className="sn-card"><Skeleton rows={5} height={18} /></div>
            </div>

            <div className="padm-2col">
                <div className="sn-card"><Skeleton rows={5} height={18} /></div>
                <div className="sn-card"><Skeleton rows={5} height={18} /></div>
            </div>
        </div>
    );
}

export default function SellerDashboard({
    stats,
    sellers = [],
    recentPayments = [],
    topSellers = [],
    expiring = [],
    packages = [],
    loading = false,
}) {
    const [hoverPkg, setHoverPkg] = useState(null);
    const [chartTab, setChartTab] = useState('status');
    const [methodFilter, setMethodFilter] = useState('All');

    const safeStats = useMemo(() => ({
        sellers: Number(stats?.sellers || 0),
        active: Number(stats?.active || 0),
        expired: Number(stats?.expired || 0),
        income_total: Number(stats?.income_total || 0),
        income_month: Number(stats?.income_month || 0),
        expiring_soon: Number(stats?.expiring_soon || 0),
        pending_approvals: Number(stats?.pending_approvals || 0),
        new_today: Number(stats?.new_today || 0),
        orders_total: Number(stats?.orders_total || 0),
        sales_total: Number(stats?.sales_total || 0),
        points_sold: Number(stats?.points_sold || 0),
    }), [stats]);

    const safeSellers = Array.isArray(sellers) ? sellers : [];
    const safePayments = Array.isArray(recentPayments) ? recentPayments : [];
    const safeTopSellers = Array.isArray(topSellers) ? topSellers : [];
    const safeExpiring = Array.isArray(expiring) ? expiring : [];
    const safePackages = Array.isArray(packages) ? packages : [];

    const pendingSellerRows = useMemo(
        () => safeSellers.filter((s) => s.approval_status === 'pending').slice(0, 3),
        [safeSellers],
    );

    const paymentMethods = useMemo(() => {
        const map = new Map();
        for (const p of safePayments) {
            const key = p.method || t('Other');
            const prev = map.get(key) || { method: key, count: 0, amount: 0 };
            prev.count += 1;
            prev.amount += Number(p.amount || 0);
            map.set(key, prev);
        }
        return Array.from(map.values()).sort((a, b) => b.amount - a.amount);
    }, [safePayments]);

    const filteredPayments = useMemo(() => {
        if (methodFilter === 'All') return safePayments;
        return safePayments.filter((p) => (p.method || t('Other')) === methodFilter);
    }, [safePayments, methodFilter]);

    const totalRecentPaymentAmt = useMemo(
        () => safePayments.reduce((acc, p) => acc + Number(p.amount || 0), 0),
        [safePayments],
    );

    const totalPkgSellers = useMemo(
        () => safePackages.reduce((acc, p) => acc + Number(p.sellers || 0), 0),
        [safePackages],
    );
    const maxPkgSellers = Math.max(1, ...safePackages.map((p) => Number(p.sellers || 0)));
    const maxTopRevenue = Math.max(1, ...safeTopSellers.map((s) => Number(s.revenue || 0)));

    const suspendedCount = Number(safeStats.suspended || 0);
    const otherSellersCount = Math.max(
        0,
        safeStats.sellers - safeStats.active - safeStats.expired - safeStats.pending_approvals - suspendedCount,
    );

    const statusBreakdown = useMemo(() => {
        const list = [
            { key: 'active', label: t('Active'), count: safeStats.active, color: 'var(--ok)' },
            { key: 'pending', label: t('Pending verification'), count: safeStats.pending_approvals, color: 'var(--warn)' },
            { key: 'expired', label: t('Expired'), count: safeStats.expired, color: 'var(--bad)' },
        ];
        if (suspendedCount > 0) {
            list.push({ key: 'suspended', label: t('Suspended'), count: suspendedCount, color: '#991b1b' });
        }
        if (otherSellersCount > 0) {
            list.push({ key: 'other', label: t('No package'), count: otherSellersCount, color: 'var(--mut2)' });
        }
        return list;
    }, [safeStats.active, safeStats.pending_approvals, safeStats.expired, suspendedCount, otherSellersCount]);

    const attentionCount = safeStats.pending_approvals + safeStats.expiring_soon + safeStats.expired;
    const isZeroPlatform =
        !loading &&
        stats &&
        safeStats.sellers === 0 &&
        safeStats.orders_total === 0 &&
        safeStats.income_total === 0 &&
        safePayments.length === 0 &&
        safeTopSellers.length === 0;

    if (loading || !stats) {
        return (
            <AppLayout title={t('Admin Dashboard')}>
                <Head title={t('Admin Dashboard')} />
                <LoadingSkeleton />
            </AppLayout>
        );
    }

    const monthIncomeShare =
        safeStats.income_total > 0
            ? Math.min(100, Math.round((safeStats.income_month / safeStats.income_total) * 100))
            : 0;

    return (
        <AppLayout title={t('Admin Dashboard')}>
            <Head title={t('Admin Dashboard')} />
            <div className="padm-pg">
                <PageHeader
                    title={t('Admin Dashboard')}
                    subtitle={t('Platform overview across all sellers, packages, and payments')}
                    action={
                        <>
                            <Link className="sn-btn" href="/settings?group=packages">
                                <Package size={15} strokeWidth={1.75} aria-hidden="true" />
                                <span>{t('Packages')}</span>
                            </Link>
                            <Link className="sn-btn sn-btn-pri" href="/admin/sellers">
                                <Store size={15} strokeWidth={1.75} aria-hidden="true" />
                                <span>{t('All Sellers')}</span>
                            </Link>
                        </>
                    }
                />

                {isZeroPlatform && (
                    <section className="padm-zero-banner" aria-label={t('Getting started')}>
                        <div className="padm-zero-copy">
                            <h2 className="padm-zero-title">{t('No sellers on the platform yet')}</h2>
                            <p className="padm-zero-desc">
                                {t('Once shops register and choose a points pack, live seller counts, verifications, payments, and package renewals will appear here.')}
                            </p>
                        </div>
                        <div className="padm-zero-actions">
                            <Link className="sn-btn" href="/settings?group=packages">
                                {t('Configure packages')}
                            </Link>
                            <Link className="sn-btn sn-btn-pri" href="/admin/sellers">
                                {t('Open sellers directory')}
                            </Link>
                        </div>
                    </section>
                )}

                {/* Things needing attention */}
                <section className="sn-card padm-attn-card" aria-label={t('Needs attention')}>
                    <div className="padm-sec-head">
                        <div className="padm-sec-title-wrap">
                            <h2 className="padm-sec-title">{t('Needs attention')}</h2>
                            <span className="padm-sec-meta">
                                {attentionCount > 0
                                    ? `${fmtNum(attentionCount)} ${t('items requiring action')}`
                                    : t('All clear right now')}
                            </span>
                        </div>
                        <Link className="padm-inline-link" href="/admin/sellers">
                            <span>{t('Open sellers')}</span>
                            <ArrowUpRight size={14} strokeWidth={2} aria-hidden="true" />
                        </Link>
                    </div>

                    {attentionCount === 0 ? (
                        <div className="padm-all-clear">
                            <CheckCircle2 size={18} strokeWidth={2} aria-hidden="true" />
                            <span>
                                {t('All caught up — no pending verifications, expiring packages, or expired sellers.')}
                            </span>
                        </div>
                    ) : (
                        <>
                            <div className="padm-attn-grid">
                                <Link
                                    href="/admin/sellers?approval=pending"
                                    className={`padm-attn-item ${safeStats.pending_approvals > 0 ? 'warn' : 'ok'}`}
                                >
                                    <div className="padm-attn-ic" aria-hidden="true">
                                        <ShieldAlert size={17} strokeWidth={1.9} />
                                    </div>
                                    <div className="padm-attn-body">
                                        <div className="padm-attn-top">
                                            <span className="padm-attn-lbl">{t('Pending verification')}</span>
                                            <span className="padm-attn-cnt sn-num">{fmtNum(safeStats.pending_approvals)}</span>
                                        </div>
                                        <div className="padm-attn-sub">
                                            {safeStats.pending_approvals > 0
                                                ? t('Shops waiting for owner approval')
                                                : t('No shops waiting for approval')}
                                        </div>
                                    </div>
                                    <ArrowUpRight size={15} className="padm-attn-arrow" aria-hidden="true" />
                                </Link>

                                <a
                                    href="#expiring-packages"
                                    className={`padm-attn-item ${safeStats.expiring_soon > 0 ? 'warn' : 'ok'}`}
                                >
                                    <div className="padm-attn-ic" aria-hidden="true">
                                        <Clock size={17} strokeWidth={1.9} />
                                    </div>
                                    <div className="padm-attn-body">
                                        <div className="padm-attn-top">
                                            <span className="padm-attn-lbl">{t('Packages expiring soon')}</span>
                                            <span className="padm-attn-cnt sn-num">{fmtNum(safeStats.expiring_soon)}</span>
                                        </div>
                                        <div className="padm-attn-sub">
                                            {safeStats.expiring_soon > 0
                                                ? t('Active packs ending within 7 days')
                                                : t('No packages expiring within 7 days')}
                                        </div>
                                    </div>
                                    <ArrowUpRight size={15} className="padm-attn-arrow" aria-hidden="true" />
                                </a>

                                <Link
                                    href="/admin/sellers?approval=expired"
                                    className={`padm-attn-item ${safeStats.expired > 0 ? 'bad' : 'ok'}`}
                                >
                                    <div className="padm-attn-ic" aria-hidden="true">
                                        <AlertTriangle size={17} strokeWidth={1.9} />
                                    </div>
                                    <div className="padm-attn-body">
                                        <div className="padm-attn-top">
                                            <span className="padm-attn-lbl">{t('Expired sellers')}</span>
                                            <span className="padm-attn-cnt sn-num">{fmtNum(safeStats.expired)}</span>
                                        </div>
                                        <div className="padm-attn-sub">
                                            {safeStats.expired > 0
                                                ? t('View-only until points top-up')
                                                : t('No expired accounts')}
                                        </div>
                                    </div>
                                    <ArrowUpRight size={15} className="padm-attn-arrow" aria-hidden="true" />
                                </Link>
                            </div>

                            {pendingSellerRows.length > 0 && (
                                <div className="padm-quick-queue">
                                    <span className="padm-quick-lbl">{t('Waiting verification')}:</span>
                                    <div className="padm-quick-links">
                                        {pendingSellerRows.map((s) => (
                                            <Link key={s.id} href={`/admin/sellers/${s.id}`} className="padm-quick-link">
                                                <span>{s.name}</span>
                                                <ArrowUpRight size={12} strokeWidth={2} aria-hidden="true" />
                                            </Link>
                                        ))}
                                    </div>
                                </div>
                            )}
                        </>
                    )}
                </section>

                {/* Primary 4 Executive KPI Cards */}
                <section className="padm-kpis" aria-label={t('Key metrics')}>
                    <div className="padm-kpi">
                        <div className="padm-kpi-top">
                            <span className="padm-kpi-lbl">{t('Total sellers')}</span>
                            <Users size={16} strokeWidth={1.75} className="padm-kpi-ic" aria-hidden="true" />
                        </div>
                        <div className="padm-kpi-val sn-num">{fmtNum(safeStats.sellers)}</div>
                        <div className="padm-kpi-meta">
                            <span>{fmtNum(safeStats.active)} {t('active')}</span>
                            <span aria-hidden="true">·</span>
                            <span>{fmtNum(safeStats.expired)} {t('expired')}</span>
                            <span aria-hidden="true">·</span>
                            <span>+{fmtNum(safeStats.new_today)} {t('today')}</span>
                        </div>
                    </div>

                    <div className="padm-kpi">
                        <div className="padm-kpi-top">
                            <span className="padm-kpi-lbl">{t('Income this month')}</span>
                            <TrendingUp size={16} strokeWidth={1.75} className="padm-kpi-ic" aria-hidden="true" />
                        </div>
                        <div className="padm-kpi-val sn-num">{tk(safeStats.income_month)}</div>
                        <div className="padm-kpi-meta">
                            <span>{t('Package income')}</span>
                            <span aria-hidden="true">·</span>
                            <span>{t('All time')} {tk(safeStats.income_total)}</span>
                        </div>
                    </div>

                    <Link href="/admin/sellers?approval=pending" className="padm-kpi padm-kpi-link">
                        <div className="padm-kpi-top">
                            <span className="padm-kpi-lbl">{t('Pending verification')}</span>
                            <ArrowUpRight size={16} strokeWidth={1.9} className="padm-kpi-go" aria-hidden="true" />
                        </div>
                        <div
                            className={`padm-kpi-val sn-num ${safeStats.pending_approvals > 0 ? 'tone-warn' : ''}`}
                        >
                            {fmtNum(safeStats.pending_approvals)}
                        </div>
                        <div className="padm-kpi-meta">
                            <span>{t('Shops waiting for approval')}</span>
                        </div>
                    </Link>

                    <a href="#expiring-packages" className="padm-kpi padm-kpi-link">
                        <div className="padm-kpi-top">
                            <span className="padm-kpi-lbl">{t('Expiring soon')}</span>
                            <ArrowUpRight size={16} strokeWidth={1.9} className="padm-kpi-go" aria-hidden="true" />
                        </div>
                        <div
                            className={`padm-kpi-val sn-num ${safeStats.expiring_soon > 0 ? 'tone-warn' : ''}`}
                        >
                            {fmtNum(safeStats.expiring_soon)}
                        </div>
                        <div className="padm-kpi-meta">
                            <span>{t('Within 7 days')}</span>
                            <span aria-hidden="true">·</span>
                            <span>{t('Review sellers')}</span>
                        </div>
                    </a>
                </section>

                {/* Secondary 4-Metric Platform Pulse Strip */}
                <section className="padm-pulse" aria-label={t('Platform activity')}>
                    <div className="padm-pulse-item">
                        <div className="padm-pulse-lbl">{t('Active sellers')}</div>
                        <div className="padm-pulse-val sn-num">
                            {fmtNum(safeStats.active)}
                            <span className="padm-pulse-share">{fmtPct(safeStats.active, safeStats.sellers)}</span>
                        </div>
                        <div className="padm-pulse-sub">
                            {fmtNum(safeStats.expired)} {t('expired')} · {fmtNum(safeStats.new_today)} {t('joined today')}
                        </div>
                    </div>

                    <div className="padm-pulse-item">
                        <div className="padm-pulse-lbl">{t('Total orders')}</div>
                        <div className="padm-pulse-val sn-num">{fmtNum(safeStats.orders_total)}</div>
                        <div className="padm-pulse-sub">{t('Across all shops')}</div>
                    </div>

                    <div className="padm-pulse-item">
                        <div className="padm-pulse-lbl">{t('Total booked order value')}</div>
                        <div className="padm-pulse-val sn-num">{tk(safeStats.sales_total)}</div>
                        <div className="padm-pulse-sub">{t('Across all shops')}</div>
                    </div>

                    <div className="padm-pulse-item">
                        <div className="padm-pulse-lbl">{t('Points sold')}</div>
                        <div className="padm-pulse-val sn-num">{fmtNum(safeStats.points_sold)}</div>
                        <div className="padm-pulse-sub">{t('Points bought by sellers')}</div>
                    </div>
                </section>

                {/* Charts Row */}
                <div className="padm-2col">
                    {/* Chart 1: Sellers by Package */}
                    <section className="sn-card padm-chart-card">
                        <div className="padm-sec-head">
                            <div className="padm-sec-title-wrap">
                                <h2 className="padm-sec-title">{t('Sellers by package')}</h2>
                                <span className="padm-sec-meta">
                                    {fmtNum(totalPkgSellers)} {t('assigned across')} {fmtNum(safePackages.length)} {t('packages')}
                                </span>
                            </div>
                            <Link className="padm-inline-link" href="/settings?group=packages">
                                <span>{t('Manage')}</span>
                                <ArrowUpRight size={14} strokeWidth={2} aria-hidden="true" />
                            </Link>
                        </div>

                        {safePackages.length === 0 ? (
                            <EmptyState
                                icon={Layers}
                                title={t('No packages yet')}
                                description={t('Set up point packages in Settings so sellers can subscribe.')}
                                action={
                                    <Link className="sn-btn" href="/settings?group=packages">
                                        {t('Packages')}
                                    </Link>
                                }
                            />
                        ) : (
                            <div className="padm-pkg-layout">
                                <PackageDonut
                                    items={safePackages}
                                    activeIdx={hoverPkg}
                                    onHover={setHoverPkg}
                                    totalSellers={totalPkgSellers}
                                />
                                <div className="padm-pkg-bars">
                                    {safePackages.map((p, idx) => {
                                        const count = Number(p.sellers || 0);
                                        const pct = Math.round((count / maxPkgSellers) * 100);
                                        const share = fmtPct(count, totalPkgSellers);
                                        const color = PKG_COLORS[idx % PKG_COLORS.length];
                                        return (
                                            <div
                                                key={p.name}
                                                className={`padm-pkg-row ${hoverPkg === idx ? 'is-hot' : ''}`}
                                                onMouseEnter={() => setHoverPkg(idx)}
                                                onMouseLeave={() => setHoverPkg(null)}
                                            >
                                                <div className="padm-pkg-row-head">
                                                    <span className="padm-pkg-name">
                                                        <span
                                                            className="padm-swatch"
                                                            style={{ background: color }}
                                                            aria-hidden="true"
                                                        />
                                                        <span>{p.name}</span>
                                                    </span>
                                                    <span className="padm-pkg-nums sn-num">
                                                        <strong>{fmtNum(count)}</strong>
                                                        <span className="padm-dim"> ({share}) · {tk(p.price)}</span>
                                                    </span>
                                                </div>
                                                <div className="padm-bar-track">
                                                    <div
                                                        className="padm-bar-fill"
                                                        style={{
                                                            width: `${count > 0 ? Math.max(4, pct) : 0}%`,
                                                            background: color,
                                                        }}
                                                    />
                                                </div>
                                            </div>
                                        );
                                    })}
                                </div>
                            </div>
                        )}
                    </section>

                    {/* Chart 2: Seller Status & Payment Mix */}
                    <section className="sn-card padm-chart-card">
                        <div className="padm-sec-head">
                            <div className="padm-sec-title-wrap">
                                <h2 className="padm-sec-title">
                                    {chartTab === 'status' ? t('Seller health & income') : t('Recent payment mix')}
                                </h2>
                                <span className="padm-sec-meta">
                                    {chartTab === 'status'
                                        ? `${fmtNum(safeStats.sellers)} ${t('total sellers')}`
                                        : `${fmtNum(safePayments.length)} ${t('recent payments')} · ${tk(totalRecentPaymentAmt)}`}
                                </span>
                            </div>
                            <div className="padm-seg" role="tablist" aria-label={t('Chart view')}>
                                <button
                                    type="button"
                                    role="tab"
                                    aria-selected={chartTab === 'status'}
                                    className={chartTab === 'status' ? 'on' : ''}
                                    onClick={() => setChartTab('status')}
                                >
                                    {t('Status')}
                                </button>
                                <button
                                    type="button"
                                    role="tab"
                                    aria-selected={chartTab === 'payments'}
                                    className={chartTab === 'payments' ? 'on' : ''}
                                    onClick={() => setChartTab('payments')}
                                >
                                    {t('Payments')}
                                </button>
                            </div>
                        </div>

                        {chartTab === 'status' ? (
                            safeStats.sellers === 0 && safeStats.income_total === 0 ? (
                                <EmptyState
                                    icon={TrendingUp}
                                    title={t('No seller activity yet')}
                                    description={t('Active, pending, and expired seller ratios will chart here as shops join.')}
                                />
                            ) : (
                                <div className="padm-health-body">
                                    {/* Stacked composition bar */}
                                    <div className="padm-stack-track" role="img" aria-label={t('Seller status distribution')}>
                                        {statusBreakdown.map((item) => {
                                            if (item.count <= 0 || safeStats.sellers <= 0) return null;
                                            const w = (item.count / safeStats.sellers) * 100;
                                            return (
                                                <div
                                                    key={item.key}
                                                    className="padm-stack-seg"
                                                    style={{ width: `${w}%`, background: item.color }}
                                                    title={`${item.label}: ${fmtNum(item.count)} (${fmtPct(item.count, safeStats.sellers)})`}
                                                />
                                            );
                                        })}
                                    </div>

                                    <div className="padm-status-list">
                                        {statusBreakdown.map((item) => (
                                            <div key={item.key} className="padm-status-row">
                                                <span className="padm-pkg-name">
                                                    <span
                                                        className="padm-swatch"
                                                        style={{ background: item.color }}
                                                        aria-hidden="true"
                                                    />
                                                    <span>{item.label}</span>
                                                </span>
                                                <span className="padm-pkg-nums sn-num">
                                                    <strong>{fmtNum(item.count)}</strong>
                                                    <span className="padm-dim">
                                                        {' '}({fmtPct(item.count, safeStats.sellers)})
                                                    </span>
                                                </span>
                                            </div>
                                        ))}
                                    </div>

                                    <div className="padm-income-box">
                                        <div className="padm-pkg-row-head">
                                            <span className="padm-income-lbl">{t('Monthly share of package income')}</span>
                                            <span className="padm-pkg-nums sn-num">
                                                <strong>{tk(safeStats.income_month)}</strong>
                                                <span className="padm-dim"> / {tk(safeStats.income_total)}</span>
                                            </span>
                                        </div>
                                        <div className="padm-bar-track">
                                            <div
                                                className="padm-bar-fill"
                                                style={{
                                                    width: `${safeStats.income_month > 0 ? Math.max(4, monthIncomeShare) : 0}%`,
                                                    background: 'var(--sn-acc)',
                                                }}
                                            />
                                        </div>
                                        <div className="padm-income-foot">
                                            <span>{toLocaleDigits(`${monthIncomeShare}%`)} {t('collected this month')}</span>
                                            <span>{fmtNum(safeStats.points_sold)} {t('points sold')}</span>
                                        </div>
                                    </div>
                                </div>
                            )
                        ) : paymentMethods.length === 0 ? (
                            <EmptyState
                                icon={CreditCard}
                                title={t('No payments yet')}
                                description={t('Manual bKash, Nagad, and bank payment totals will appear here once approved.')}
                            />
                        ) : (
                            <div className="padm-paymix-body">
                                {paymentMethods.map((m, idx) => {
                                    const pct =
                                        totalRecentPaymentAmt > 0
                                            ? Math.round((m.amount / totalRecentPaymentAmt) * 100)
                                            : 0;
                                    const color = METHOD_COLORS[m.method] || PKG_COLORS[idx % PKG_COLORS.length];
                                    return (
                                        <div key={m.method} className="padm-pkg-row">
                                            <div className="padm-pkg-row-head">
                                                <span className="padm-pkg-name">
                                                    <span
                                                        className="padm-swatch"
                                                        style={{ background: color }}
                                                        aria-hidden="true"
                                                    />
                                                    <span>{m.method}</span>
                                                    <span className="padm-dim">
                                                        · {fmtNum(m.count)} {m.count === 1 ? t('payment') : t('payments')}
                                                    </span>
                                                </span>
                                                <span className="padm-pkg-nums sn-num">
                                                    <strong>{tk(m.amount)}</strong>
                                                    <span className="padm-dim"> ({toLocaleDigits(`${pct}%`)})</span>
                                                </span>
                                            </div>
                                            <div className="padm-bar-track">
                                                <div
                                                    className="padm-bar-fill"
                                                    style={{
                                                        width: `${m.amount > 0 ? Math.max(5, pct) : 0}%`,
                                                        background: color,
                                                    }}
                                                />
                                            </div>
                                        </div>
                                    );
                                })}
                            </div>
                        )}
                    </section>
                </div>

                {/* Operational Tables Row: Expiring Soon + Recent Payments */}
                <div className="padm-2col">
                    {/* Expiring within 7 days */}
                    <section id="expiring-packages" className="sn-card padm-tbl-card">
                        <div className="padm-sec-head padm-sec-head-pad">
                            <div className="padm-sec-title-wrap">
                                <h2 className="padm-sec-title">{t('Expiring within 7 days')}</h2>
                                <span className="padm-sec-meta">
                                    {fmtNum(safeExpiring.length)} {t('sellers')}
                                </span>
                            </div>
                            <Link className="padm-inline-link" href="/admin/sellers">
                                <span>{t('All Sellers')}</span>
                                <ArrowUpRight size={14} strokeWidth={2} aria-hidden="true" />
                            </Link>
                        </div>

                        {safeExpiring.length === 0 ? (
                            <div className="padm-empty-pad">
                                <EmptyState
                                    icon={CheckCircle2}
                                    title={t('Nobody is expiring soon')}
                                    description={t('All active seller packages have more than 7 days remaining.')}
                                />
                            </div>
                        ) : (
                            <>
                                <div className="padm-desk-tbl tbl-wrap">
                                    <table className="tbl">
                                        <thead>
                                            <tr>
                                                <th>{t('Seller')}</th>
                                                <th>{t('Package')}</th>
                                                <th>{t('Expires')}</th>
                                                <th style={{ textAlign: 'right' }}>{t('Days left')}</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            {safeExpiring.map((s) => {
                                                const days = Number(s.days_left ?? 0);
                                                const urgent = days <= 2;
                                                return (
                                                    <tr key={s.id}>
                                                        <td>
                                                            <Link href={`/admin/sellers/${s.id}`} className="padm-row-link">
                                                                <span>{s.name}</span>
                                                                <ArrowUpRight size={13} className="padm-row-ic" aria-hidden="true" />
                                                            </Link>
                                                        </td>
                                                        <td>{s.package || '—'}</td>
                                                        <td className="sn-num">{toLocaleDigits(s.expires_at)}</td>
                                                        <td style={{ textAlign: 'right' }}>
                                                            <span className={`padm-days ${urgent ? 'bad' : 'warn'} sn-num`}>
                                                                {fmtNum(days)} {days === 1 ? t('day') : t('days')}
                                                            </span>
                                                        </td>
                                                    </tr>
                                                );
                                            })}
                                        </tbody>
                                    </table>
                                </div>

                                <div className="padm-mob-list">
                                    {safeExpiring.map((s) => {
                                        const days = Number(s.days_left ?? 0);
                                        const urgent = days <= 2;
                                        return (
                                            <Link key={s.id} href={`/admin/sellers/${s.id}`} className="padm-mob-row">
                                                <div className="padm-mob-top">
                                                    <span className="padm-mob-name">{s.name}</span>
                                                    <span className={`padm-days ${urgent ? 'bad' : 'warn'} sn-num`}>
                                                        {fmtNum(days)} {days === 1 ? t('day') : t('days')}
                                                    </span>
                                                </div>
                                                <div className="padm-mob-meta">
                                                    <span>{s.package || '—'}</span>
                                                    <span aria-hidden="true">·</span>
                                                    <span className="sn-num">{t('Expires')} {toLocaleDigits(s.expires_at)}</span>
                                                </div>
                                            </Link>
                                        );
                                    })}
                                </div>
                            </>
                        )}
                    </section>

                    {/* Recent payments from sellers */}
                    <section className="sn-card padm-tbl-card">
                        <div className="padm-sec-head padm-sec-head-pad">
                            <div className="padm-sec-title-wrap">
                                <h2 className="padm-sec-title">{t('Recent payments from sellers')}</h2>
                                <span className="padm-sec-meta">
                                    {fmtNum(filteredPayments.length)} {t('records')}
                                </span>
                            </div>
                            <Link className="padm-inline-link" href="/admin/claims">
                                <span>{t('Claims')}</span>
                                <ArrowUpRight size={14} strokeWidth={2} aria-hidden="true" />
                            </Link>
                        </div>

                        {paymentMethods.length > 1 && (
                            <div className="padm-filter-bar" role="group" aria-label={t('Filter by method')}>
                                <button
                                    type="button"
                                    className={`padm-filter-btn ${methodFilter === 'All' ? 'on' : ''}`}
                                    onClick={() => setMethodFilter('All')}
                                >
                                    {t('All')} ({fmtNum(safePayments.length)})
                                </button>
                                {paymentMethods.map((m) => (
                                    <button
                                        key={m.method}
                                        type="button"
                                        className={`padm-filter-btn ${methodFilter === m.method ? 'on' : ''}`}
                                        onClick={() => setMethodFilter(m.method)}
                                    >
                                        {m.method} ({fmtNum(m.count)})
                                    </button>
                                ))}
                            </div>
                        )}

                        {filteredPayments.length === 0 ? (
                            <div className="padm-empty-pad">
                                <EmptyState
                                    icon={Receipt}
                                    title={t('No payments yet')}
                                    description={t('Approved seller top-ups and onboarding payments will show here.')}
                                    action={
                                        <Link className="sn-btn" href="/admin/claims">
                                            {t('Review claims')}
                                        </Link>
                                    }
                                />
                            </div>
                        ) : (
                            <>
                                <div className="padm-desk-tbl tbl-wrap">
                                    <table className="tbl">
                                        <thead>
                                            <tr>
                                                <th>{t('Seller')}</th>
                                                <th>{t('Method')}</th>
                                                <th>{t('When')}</th>
                                                <th style={{ textAlign: 'right' }}>{t('Amount')}</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            {filteredPayments.map((p) => (
                                                <tr key={p.id}>
                                                    <td style={{ fontWeight: 600 }}>{p.seller}</td>
                                                    <td>
                                                        <span className="padm-method-txt">
                                                            <span
                                                                className="padm-swatch"
                                                                style={{
                                                                    background: METHOD_COLORS[p.method] || 'var(--sn-acc)',
                                                                }}
                                                                aria-hidden="true"
                                                            />
                                                            <span>{p.method}</span>
                                                        </span>
                                                    </td>
                                                    <td className="padm-dim">{toLocaleDigits(t(p.when))}</td>
                                                    <td style={{ textAlign: 'right', fontWeight: 700 }} className="sn-num">
                                                        {tk(p.amount)}
                                                    </td>
                                                </tr>
                                            ))}
                                        </tbody>
                                    </table>
                                </div>

                                <div className="padm-mob-list">
                                    {filteredPayments.map((p) => (
                                        <div key={p.id} className="padm-mob-row static">
                                            <div className="padm-mob-top">
                                                <span className="padm-mob-name">{p.seller}</span>
                                                <span className="padm-mob-amt sn-num">{tk(p.amount)}</span>
                                            </div>
                                            <div className="padm-mob-meta">
                                                <span className="padm-method-txt">
                                                    <span
                                                        className="padm-swatch"
                                                        style={{
                                                            background: METHOD_COLORS[p.method] || 'var(--sn-acc)',
                                                        }}
                                                        aria-hidden="true"
                                                    />
                                                    <span>{p.method}</span>
                                                </span>
                                                <span aria-hidden="true">·</span>
                                                <span>{toLocaleDigits(t(p.when))}</span>
                                            </div>
                                        </div>
                                    ))}
                                </div>
                            </>
                        )}
                    </section>
                </div>

                {/* Top Sellers Full-Width Table */}
                <section className="sn-card padm-tbl-card">
                    <div className="padm-sec-head padm-sec-head-pad">
                        <div className="padm-sec-title-wrap">
                            <h2 className="padm-sec-title">{t('Top sellers by sales')}</h2>
                            <span className="padm-sec-meta">
                                {t('Ranked by booked order value')}
                            </span>
                        </div>
                        <Link className="padm-inline-link" href="/admin/sellers">
                            <span>{t('All Sellers')}</span>
                            <ArrowUpRight size={14} strokeWidth={2} aria-hidden="true" />
                        </Link>
                    </div>

                    {safeTopSellers.length === 0 ? (
                        <div className="padm-empty-pad">
                            <EmptyState
                                icon={Store}
                                title={t('No sellers yet')}
                                description={t('Top performing shops will appear here as orders are booked.')}
                                action={
                                    <Link className="sn-btn" href="/admin/sellers">
                                        {t('All Sellers')}
                                    </Link>
                                }
                            />
                        </div>
                    ) : (
                        <>
                            <div className="padm-desk-tbl tbl-wrap">
                                <table className="tbl">
                                    <thead>
                                        <tr>
                                            <th style={{ width: 44 }}>#</th>
                                            <th>{t('Seller')}</th>
                                            <th>{t('Package')}</th>
                                            <th style={{ textAlign: 'right' }}>{t('Orders')}</th>
                                            <th style={{ textAlign: 'right', minWidth: 210 }}>{t('Booked order value')}</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        {safeTopSellers.map((s, idx) => {
                                            const rev = Number(s.revenue || 0);
                                            const barPct = Math.round((rev / maxTopRevenue) * 100);
                                            const showOwner = s.owner_name && s.owner_name !== s.name;
                                            return (
                                                <tr key={s.id}>
                                                    <td className="padm-dim sn-num">{toLocaleDigits(idx + 1)}</td>
                                                    <td>
                                                        <Link href={`/admin/sellers/${s.id}`} className="padm-row-link">
                                                            <span>{s.name}</span>
                                                            <ArrowUpRight size={13} className="padm-row-ic" aria-hidden="true" />
                                                        </Link>
                                                        {showOwner && (
                                                            <div className="padm-row-sub">
                                                                {s.owner_name}
                                                                {s.public_id ? ` · ${s.public_id}` : ''}
                                                            </div>
                                                        )}
                                                    </td>
                                                    <td>{s.package || '—'}</td>
                                                    <td style={{ textAlign: 'right' }} className="sn-num">
                                                        {fmtNum(s.orders)}
                                                    </td>
                                                    <td style={{ textAlign: 'right' }}>
                                                        <div className="padm-rev-cell">
                                                            <span className="sn-num" style={{ fontWeight: 700 }}>
                                                                {tk(rev)}
                                                            </span>
                                                            <div className="padm-rev-track" aria-hidden="true">
                                                                <div
                                                                    className="padm-rev-fill"
                                                                    style={{ width: `${rev > 0 ? Math.max(6, barPct) : 0}%` }}
                                                                />
                                                            </div>
                                                        </div>
                                                    </td>
                                                </tr>
                                            );
                                        })}
                                    </tbody>
                                </table>
                            </div>

                            <div className="padm-mob-list">
                                {safeTopSellers.map((s, idx) => {
                                    const rev = Number(s.revenue || 0);
                                    const barPct = Math.round((rev / maxTopRevenue) * 100);
                                    return (
                                        <Link key={s.id} href={`/admin/sellers/${s.id}`} className="padm-mob-row">
                                            <div className="padm-mob-top">
                                                <span className="padm-mob-name">
                                                    <span className="padm-dim sn-num" style={{ marginRight: 6 }}>
                                                        {toLocaleDigits(idx + 1)}.
                                                    </span>
                                                    {s.name}
                                                </span>
                                                <span className="padm-mob-amt sn-num">{tk(rev)}</span>
                                            </div>
                                            <div className="padm-mob-meta">
                                                <span>{s.package || '—'}</span>
                                                <span aria-hidden="true">·</span>
                                                <span className="sn-num">{fmtNum(s.orders)} {t('orders')}</span>
                                            </div>
                                            <div className="padm-bar-track" style={{ marginTop: 6 }} aria-hidden="true">
                                                <div
                                                    className="padm-bar-fill"
                                                    style={{
                                                        width: `${rev > 0 ? Math.max(6, barPct) : 0}%`,
                                                        background: 'var(--sn-acc)',
                                                    }}
                                                />
                                            </div>
                                        </Link>
                                    );
                                })}
                            </div>
                        </>
                    )}
                </section>
            </div>
        </AppLayout>
    );
}
