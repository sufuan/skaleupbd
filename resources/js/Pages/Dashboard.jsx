import AppLayout from '@/Layouts/AppLayout';
import { getLocale, t } from '@/lib/i18n';
import { tk, toLocaleDigits } from '@/lib/money';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/Components/shadcn/card';
import { Badge } from '@/Components/shadcn/badge';
import { Button } from '@/Components/shadcn/button';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/Components/shadcn/table';
import {
    buildMorningTriage,
    buildOrderStageBreakdown,
    buildSellerSetupChecklist,
    computeSellerHeroMetrics,
    hasModulePermission,
    pickChartDateTicks,
    reconcileHourlySeries,
    reconcileSourcesSum,
    shouldShowFirstTimeCreateStorefront,
} from '@/lib/step15Modules';
import { Head, Link, router, usePage } from '@inertiajs/react';
import {
    AlertTriangle,
    ArrowUpRight,
    Bot,
    Calendar,
    CheckCircle2,
    ChevronLeft,
    ChevronRight,
    Circle,
    Code2,
    Coins,
    Inbox,
    Layers,
    Package,
    PhoneMissed,
    RefreshCw,
    ShoppingBag,
    Store,
    TrendingDown,
    TrendingUp,
    Truck,
    Wallet,
} from 'lucide-react';
import { useEffect, useMemo, useRef, useState } from 'react';
import SellerDashboardHome from '@/Components/Dashboard/SellerDashboardHome';
import './Dashboard.css';

const VIEWS = [
    'My Dashboard',
    'Overview',
    'Operations',
    'Products',
    'Marketing',
    'Customers & Team',
    'Activity',
    'Decision',
];

const SRC_PALETTE = ['#411550', '#2563EB', '#12805C', '#D97706', '#DC2626', '#7C3AED', '#0891B2'];
const HOURS = [
    '12 AM', '1 AM', '2 AM', '3 AM', '4 AM', '5 AM',
    '6 AM', '7 AM', '8 AM', '9 AM', '10 AM', '11 AM',
    '12 PM', '1 PM', '2 PM', '3 PM', '4 PM', '5 PM',
    '6 PM', '7 PM', '8 PM', '9 PM', '10 PM', '11 PM',
];
const BASIS_LABELS = {
    approved: 'Approved date',
    created: 'Web order date',
    courier: 'Courier date',
};

const fmtNum = (n) => toLocaleDigits(Math.round(Number(n) || 0).toLocaleString('en-IN'));
const fmtMoney = (n) => {
    const val = Math.round(Number(n) || 0);
    if (val < 0) return `-${tk(Math.abs(val))}`;
    return tk(val);
};

function Donut({ size = 160, stroke = 24, parts }) {
    const r = (size - stroke) / 2;
    const c = 2 * Math.PI * r;
    const total = parts.reduce((a, p) => a + Math.max(0, Number(p.v) || 0), 0);
    let off = 0;
    return (
        <svg width={size} height={size} viewBox={`0 0 ${size} ${size}`} style={{ transform: 'rotate(-90deg)', flexShrink: 0 }}>
            <circle cx={size / 2} cy={size / 2} r={r} fill="none" stroke="var(--donut-track)" strokeWidth={stroke} />
            {total > 0 && parts.map((p, i) => {
                const v = Math.max(0, Number(p.v) || 0);
                if (v <= 0) return null;
                const frac = v / total;
                const el = (
                    <circle
                        key={i}
                        cx={size / 2}
                        cy={size / 2}
                        r={r}
                        fill="none"
                        stroke={p.color}
                        strokeWidth={stroke}
                        strokeDasharray={`${Math.max(0, frac * c - 1)} ${c}`}
                        strokeDashoffset={-off * c}
                    />
                );
                off += frac;
                return el;
            })}
        </svg>
    );
}

function RadialGauge({ pct, label, tone = 'var(--ok)' }) {
    const size = 96;
    const stroke = 9;
    const r = (size - stroke) / 2;
    const c = 2 * Math.PI * r;
    const safePct = pct === null || pct === undefined ? 0 : Math.max(0, Math.min(100, Number(pct)));
    const dash = (safePct / 100) * c;

    return (
        <div className="sdx-ring-wrap">
            <svg width={size} height={size} viewBox={`0 0 ${size} ${size}`} style={{ transform: 'rotate(-90deg)' }}>
                <circle cx={size / 2} cy={size / 2} r={r} fill="none" stroke="var(--donut-track)" strokeWidth={stroke} />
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
            <div className="sdx-ring-center">
                <span className="sdx-ring-pct sdx-num">
                    {pct === null || pct === undefined ? '—' : toLocaleDigits(`${safePct.toFixed(0)}%`)}
                </span>
                <span className="sdx-ring-lbl">{t(label)}</span>
            </div>
        </div>
    );
}

function DeltaText({ k, money }) {
    if (!k) return null;
    if (k.pct === null || k.pct === undefined) {
        return (
            <span className="sdx-num">
                {t('Previous')} {money ? fmtMoney(k.prev) : fmtNum(k.prev)}
            </span>
        );
    }
    const up = Number(k.pct) >= 0;
    return (
        <span className="sdx-num">
            <span className={up ? 'pos' : 'neg'}>
                {up ? '↗' : '↘'} {toLocaleDigits(Math.abs(Number(k.pct)).toFixed(1))}%
            </span>{' '}
            {t('vs prev')} {money ? fmtMoney(k.prev) : fmtNum(k.prev)}
        </span>
    );
}

function BasisSelect({ basis, onBasis }) {
    return (
        <select
            className="sdx-select"
            value={basis}
            onChange={(e) => onBasis(e.target.value)}
            title={t('Counted on')}
            aria-label={t('Counted on')}
        >
            <option value="approved">{t('Approved date')}</option>
            <option value="created">{t('Web order date')}</option>
            <option value="courier">{t('Courier date')}</option>
        </select>
    );
}

function FirstTimeNoStoreView({ businessName }) {
    return (
        <div className="sdx-shell">
            <section className="sdx-onboard" aria-label={t('Create Storefront')}>
                <div className="sdx-onboard-head">
                    <div className="sdx-onboard-kicker">
                        {businessName ? `${businessName} · ` : ''}
                        {t('Store Setup')}
                    </div>
                    <h1 className="sdx-onboard-title">{t('Create Storefront to start taking orders')}</h1>
                    <p className="sdx-onboard-sub">
                        {t('Your shop is ready, but no store is connected yet. Launch your free Scalenow Bd storefront or connect your existing website to unlock orders, courier tracking, and live profit reports.')}
                    </p>
                </div>

                <div className="sdx-onboard-grid">
                    <Link href="/storefront/wizard" className="sdx-onboard-card is-primary">
                        <span className="sdx-onboard-ic">
                            <Store size={20} strokeWidth={2} aria-hidden="true" />
                        </span>
                        <h3>{t('Create Storefront')}</h3>
                        <p>{t('Launch a mobile-ready Bangladeshi COD storefront with your own subdomain in 3 minutes.')}</p>
                        <span className="sdx-onboard-go">
                            <span>{t('Start Storefront Wizard')}</span>
                            <ArrowUpRight size={15} aria-hidden="true" />
                        </span>
                    </Link>

                    <Link href="/storefront/setup" className="sdx-onboard-card">
                        <span className="sdx-onboard-ic">
                            <Layers size={20} strokeWidth={2} aria-hidden="true" />
                        </span>
                        <h3>{t('Choose How You Sell')}</h3>
                        <p>{t('Compare hosted storefront, WooCommerce 1-click plugin, or custom domain setup.')}</p>
                        <span className="sdx-onboard-go">
                            <span>{t('Open Store Setup')}</span>
                            <ArrowUpRight size={15} aria-hidden="true" />
                        </span>
                    </Link>

                    <Link href="/storefront/connect" className="sdx-onboard-card">
                        <span className="sdx-onboard-ic">
                            <Code2 size={20} strokeWidth={2} aria-hidden="true" />
                        </span>
                        <h3>{t('Connect Existing Website')}</h3>
                        <p>{t('Already run WordPress / WooCommerce or Laravel? Sync live orders directly into Scalenow Bd.')}</p>
                        <span className="sdx-onboard-go">
                            <span>{t('Connect Store')}</span>
                            <ArrowUpRight size={15} aria-hidden="true" />
                        </span>
                    </Link>
                </div>
            </section>
        </div>
    );
}

function TriageIcon({ id }) {
    if (id === 'calls') return <PhoneMissed size={16} strokeWidth={2} aria-hidden="true" />;
    if (id === 'dispatch') return <Truck size={16} strokeWidth={2} aria-hidden="true" />;
    if (id === 'ai') return <Bot size={16} strokeWidth={2} aria-hidden="true" />;
    if (id === 'stock') return <Package size={16} strokeWidth={2} aria-hidden="true" />;
    return <Inbox size={16} strokeWidth={2} aria-hidden="true" />;
}

function HourlySplineCard({ my, onHourlyToday }) {
    const [hMode, setHMode] = useState('combined');
    const [hDay, setHDay] = useState('day');
    const [hoverHour, setHoverHour] = useState(null);

    const hourlyObj = hDay === 'day' ? my?.hourly_day : my?.hourly_prev;
    const series = useMemo(() => reconcileHourlySeries(hourlyObj, hMode), [hourlyObj, hMode]);

    const W = 560;
    const H = 138;
    const padX = 14;
    const padTop = 14;
    const baseY = 114;
    const chartH = baseY - padTop;
    const stepX = (W - padX * 2) / 23;

    const coords = series.values.map((v, idx) => ({
        h: idx,
        v,
        x: padX + idx * stepX,
        y: baseY - (v / series.max) * chartH,
    }));

    const linePoints = coords.map((c) => `${c.x.toFixed(1)},${c.y.toFixed(1)}`).join(' ');
    const areaPoints = `${padX},${baseY} ${linePoints} ${padX + 23 * stepX},${baseY}`;

    const activeIdx = hoverHour !== null ? hoverHour : series.peakHour;
    const activePoint = activeIdx !== null && activeIdx !== undefined ? coords[activeIdx] : null;

    return (
        <section className="sdx-card" aria-label={t('Hourly Combined')}>
            <div className="sdx-card-head">
                <div>
                    <h3>{t('Hourly Sales Velocity')}</h3>
                    <p className="sdx-card-sub">
                        {hDay === 'day' ? `${toLocaleDigits(my.from)} – ${toLocaleDigits(my.to)}` : `${toLocaleDigits(my.prev_from)} – ${toLocaleDigits(my.prev_to)}`}
                        {' · '}
                        {t('Total')} <strong className="sdx-num">{fmtNum(series.total)}</strong>
                        {series.peakHour !== null && (
                            <>
                                {' · '}
                                {t('Peak')}: <strong className="sdx-num">{toLocaleDigits(series.peakLabel)} ({fmtNum(series.peakCount)})</strong>
                            </>
                        )}
                    </p>
                </div>
                <div style={{ display: 'flex', gap: 6, flexWrap: 'wrap', alignItems: 'center' }}>
                    <select
                        className="sdx-select"
                        style={{ height: 32, fontSize: 12 }}
                        value={hMode}
                        onChange={(e) => setHMode(e.target.value)}
                        aria-label={t('Hourly stream')}
                    >
                        <option value="combined">{t('Combined')}</option>
                        <option value="web">{t('Web Orders')}</option>
                        <option value="inc">{t('Incomplete Orders')}</option>
                    </select>
                    <div className="sdx-preset-group">
                        <button
                            type="button"
                            className={`sdx-preset-btn ${hDay === 'day' ? 'is-active' : ''}`}
                            style={{ padding: '4px 9px', minHeight: 26, fontSize: 11.5 }}
                            onClick={() => { setHDay('day'); onHourlyToday(); }}
                        >
                            {my?.is_today && my?.from === my?.to ? t('Today') : t(my?.range_short)}
                        </button>
                        <button
                            type="button"
                            className={`sdx-preset-btn ${hDay === 'prev' ? 'is-active' : ''}`}
                            style={{ padding: '4px 9px', minHeight: 26, fontSize: 11.5 }}
                            onClick={() => setHDay('prev')}
                        >
                            {my?.is_today && my?.from === my?.to ? t('Yesterday') : t(my?.prev_short)}
                        </button>
                    </div>
                </div>
            </div>

            {!series.hasData ? (
                <div className="dashed-empty" style={{ marginTop: 10 }}>
                    <b>{t('No hourly orders yet')}</b>
                    <br />
                    {t('Hourly order velocity will appear here as orders enter.')}
                </div>
            ) : (
                <div className="sdx-hourly-wrap">
                    <svg className="sdx-hourly-svg" viewBox={`0 0 ${W} ${H}`} role="img" aria-label={t('Hourly Sales Velocity')}>
                        <defs>
                            <linearGradient id="sdxHourlyGrad" x1="0" y1="0" x2="0" y2="1">
                                <stop offset="0%" stopColor="var(--acc)" stopOpacity="0.26" />
                                <stop offset="100%" stopColor="var(--acc)" stopOpacity="0.02" />
                            </linearGradient>
                        </defs>
                        {[0.25, 0.5, 0.75, 1].map((f) => {
                            const y = baseY - f * chartH;
                            return (
                                <line
                                    key={f}
                                    x1={padX}
                                    y1={y}
                                    x2={W - padX}
                                    y2={y}
                                    stroke="var(--line)"
                                    strokeDasharray="3 4"
                                />
                            );
                        })}
                        <line x1={padX} y1={baseY} x2={W - padX} y2={baseY} stroke="var(--line-strong)" />
                        <polygon points={areaPoints} fill="url(#sdxHourlyGrad)" />
                        <polyline points={linePoints} fill="none" stroke="var(--acc)" strokeWidth="2.5" strokeLinejoin="round" />

                        {coords.map((c) => (
                            <g
                                key={c.h}
                                style={{ cursor: 'pointer' }}
                                onMouseEnter={() => setHoverHour(c.h)}
                                onClick={() => setHoverHour(c.h)}
                            >
                                <rect
                                    x={c.x - stepX / 2}
                                    y={padTop}
                                    width={stepX}
                                    height={chartH + 10}
                                    fill="transparent"
                                />
                                {activePoint?.h === c.h && (
                                    <>
                                        <line x1={c.x} y1={padTop} x2={c.x} y2={baseY} stroke="var(--acc)" strokeOpacity="0.45" />
                                        <circle cx={c.x} cy={c.y} r="4.5" fill="var(--card)" stroke="var(--acc)" strokeWidth="2.5" />
                                    </>
                                )}
                                {c.h % 4 === 0 && (
                                    <text x={c.x} y={H - 5} textAnchor="middle" fontSize="10" fill="var(--mut2)">
                                        {toLocaleDigits(HOURS[c.h])}
                                    </text>
                                )}
                            </g>
                        ))}
                    </svg>

                    {activePoint && (
                        <div style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'center', fontSize: 12, color: 'var(--mut)', marginTop: 6 }}>
                            <span>
                                {t('Selected hour')}: <strong style={{ color: 'var(--ink)' }}>{toLocaleDigits(HOURS[activePoint.h])}</strong>
                            </span>
                            <span className="sdx-num">
                                <strong style={{ color: 'var(--ink)' }}>{fmtNum(activePoint.v)}</strong> {t('orders')}
                            </span>
                        </div>
                    )}

                    <div className="sdx-daypart-row">
                        {series.dayparts.map((dp) => (
                            <div key={dp.key} className="sdx-daypart-cell">
                                <div className="sdx-daypart-lbl">{toLocaleDigits(dp.label)}</div>
                                <div className="sdx-daypart-val sdx-num">{fmtNum(dp.count)}</div>
                            </div>
                        ))}
                    </div>
                </div>
            )}
        </section>
    );
}

function DashboardPnlCard({ dashboardPnl }) {
    const [dayKey, setDayKey] = useState('today');
    const isBn = getLocale() === 'bn';
    const current = dashboardPnl?.[dayKey] || dashboardPnl?.today || null;
    if (!current) return null;

    const visibleTiers = (current.tiers || []).filter(
        (r) =>
            r.kind === 'subtotal'
            || r.kind === 'total'
            || Math.abs(Number(r.amount || 0)) > 0.001
            || ['revenue', 'cogs', 'courier'].includes(r.key),
    );

    return (
        <section className="fin-ui" aria-label={t('Multi-tier Profit & Loss statement')} data-testid="dashboard-pnl-card">
            <Card>
                <CardHeader className="pb-3">
                    <div className="flex flex-wrap items-start justify-between gap-3">
                        <div>
                            <CardTitle className="text-base font-extrabold">
                                {t('Multi-tier Profit & Loss statement')}
                            </CardTitle>
                            <CardDescription className="mt-0.5">
                                {toLocaleDigits(current.label)} · {fmtNum(current.orders_count)} {t('delivered orders')} · {fmtNum(current.units_count)} {t('pcs sold')}
                            </CardDescription>
                        </div>
                        <div className="flex flex-wrap items-center gap-2">
                            <div className="inline-flex items-center gap-1 rounded-lg border border-border bg-muted p-0.5" role="tablist">
                                <button
                                    type="button"
                                    role="tab"
                                    aria-selected={dayKey === 'today'}
                                    onClick={() => setDayKey('today')}
                                    data-testid="dash-pnl-today"
                                    className={`px-3 py-1 rounded-md text-xs font-bold transition-colors cursor-pointer ${
                                        dayKey === 'today' ? 'bg-primary text-primary-foreground shadow-sm' : 'text-muted-foreground hover:text-foreground'
                                    }`}
                                >
                                    {t('Today')}
                                </button>
                                <button
                                    type="button"
                                    role="tab"
                                    aria-selected={dayKey === 'yesterday'}
                                    onClick={() => setDayKey('yesterday')}
                                    data-testid="dash-pnl-yesterday"
                                    className={`px-3 py-1 rounded-md text-xs font-bold transition-colors cursor-pointer ${
                                        dayKey === 'yesterday' ? 'bg-primary text-primary-foreground shadow-sm' : 'text-muted-foreground hover:text-foreground'
                                    }`}
                                >
                                    {t('Yesterday')}
                                </button>
                            </div>
                            <Link href="/reports" data-testid="dash-pnl-full-reports">
                                <Button variant="outline" size="sm">
                                    <span>{t('Full Reports')}</span>
                                    <ArrowUpRight className="h-3.5 w-3.5" />
                                </Button>
                            </Link>
                        </div>
                    </div>
                </CardHeader>
                <CardContent>
                    <div className="overflow-x-auto">
                        <Table>
                            <TableHeader>
                                <TableRow>
                                    <TableHead>{t('Line item & Quantity details')}</TableHead>
                                    <TableHead className="text-right">{t('Amount')}</TableHead>
                                    <TableHead className="text-right">{t('Source')}</TableHead>
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {visibleTiers.map((r) => {
                                    const amt = Number(r.amount || 0);
                                    const isSub = r.kind === 'subtotal';
                                    const isTot = r.kind === 'total';
                                    const sourceHref = `/dashboard/ledger?section=${encodeURIComponent(r.ledger_section || 'sales')}&preset=${encodeURIComponent(current.preset)}`;
                                    return (
                                        <TableRow
                                            key={r.key}
                                            className={
                                                isTot
                                                    ? 'bg-secondary font-bold border-t-2 border-primary/30'
                                                    : isSub
                                                        ? 'bg-muted/50 font-semibold'
                                                        : ''
                                            }
                                        >
                                            <TableCell className={r.kind === 'opex' ? 'pl-7 text-muted-foreground' : ''}>
                                                <div>{isTot || isSub ? <strong>{t(r.label)}</strong> : t(r.label)}</div>
                                                {r.key === 'revenue' && Number(r.units_count || 0) > 0 && (
                                                    <div className="text-[11px] text-muted-foreground sdx-num mt-0.5 space-y-0.5">
                                                        <div>
                                                            {fmtNum(r.orders_count)} {isBn ? 'টি ডেলিভার্ড অর্ডার' : t('delivered orders')} · {fmtNum(r.units_count)} {isBn ? 'পিস বিক্রি' : t('pcs sold')} · {isBn ? 'গড় দাম' : t('avg')} {fmtMoney(r.avg_unit_amount)}/{isBn ? 'পিস' : t('pc')}
                                                        </div>
                                                        {Array.isArray(r.top_items) && r.top_items.length > 0 && (
                                                            <div className="flex flex-wrap gap-1.5 pt-0.5">
                                                                {r.top_items.map((it, idx) => (
                                                                    <span key={idx} className="inline-flex items-center rounded bg-muted px-1.5 py-0.5 text-[10.5px] font-medium text-foreground">
                                                                        {it.name} ×{fmtNum(it.qty)} @ {fmtMoney(it.unit_price)}
                                                                    </span>
                                                                ))}
                                                            </div>
                                                        )}
                                                    </div>
                                                )}
                                                {r.key === 'cogs' && Number(r.units_count || 0) > 0 && (
                                                    <div className="text-[11px] text-muted-foreground sdx-num mt-0.5">
                                                        {fmtNum(r.units_count)} {isBn ? 'পিস পণ্যের কেনা খরচ' : t('pcs cost')} · {isBn ? 'গড় কেনা দাম' : t('avg cost')} {fmtMoney(r.avg_unit_amount)}/{isBn ? 'পিস' : t('pc')}
                                                    </div>
                                                )}
                                                {r.key === 'courier' && Number(r.orders_count || 0) > 0 && (
                                                    <div className="text-[11px] text-muted-foreground sdx-num mt-0.5">
                                                        {fmtNum(r.orders_count)} {isBn ? 'টি কুরিয়ার পার্সেল' : t('courier parcels')}
                                                    </div>
                                                )}
                                            </TableCell>
                                            <TableCell
                                                className={`text-right font-semibold sdx-num whitespace-nowrap ${
                                                    amt < 0
                                                        ? 'text-destructive'
                                                        : (isTot || isSub || r.kind === 'in')
                                                            ? 'text-emerald-700'
                                                            : 'text-foreground'
                                                }`}
                                            >
                                                {amt > 0 && (isTot || isSub) ? `+${fmtMoney(amt)}` : fmtMoney(amt)}
                                            </TableCell>
                                            <TableCell className="text-right whitespace-nowrap">
                                                {isTot || isSub ? (
                                                    <Badge variant={isTot ? 'default' : 'secondary'}>
                                                        {isTot ? t('Reconciled total') : t('Subtotal')}
                                                    </Badge>
                                                ) : (
                                                    <Link
                                                        href={sourceHref}
                                                        className="text-xs text-primary font-semibold hover:underline inline-flex items-center gap-1"
                                                        data-testid={`dash-pnl-source-${r.key}`}
                                                    >
                                                        <span>{t('Details')}</span>
                                                        <ArrowUpRight className="h-3 w-3" />
                                                    </Link>
                                                )}
                                            </TableCell>
                                        </TableRow>
                                    );
                                })}
                            </TableBody>
                        </Table>
                    </div>
                </CardContent>
            </Card>
        </section>
    );
}

function MorningCommandDesk({
    my,
    dailySummary,
    dashboardPnl,
    ov,
    dc,
    ops,
    prod,
    billing,
    history,
    hero,
    triage,
    stages,
    checklist,
    showFinance,
    showOrders,
    showReports,
    showInventory,
    onBasis,
    onHourlyToday,
}) {
    const isBn = getLocale() === 'bn';
    const pill = (my?.is_today && my?.from === my?.to) ? t('Today') : t(my?.range_short || my?.day_short);
    const ds = dailySummary || {};
    const ledgerRangeParams = ds.is_today
        ? 'preset=today'
        : `preset=custom&from=${encodeURIComponent(ds.from || my?.from || '')}&to=${encodeURIComponent(ds.to || my?.to || '')}`;
    const ledgerUrl = (sec) => `/dashboard/ledger?section=${sec}&${ledgerRangeParams}`;

    // Build clear plain-language subtitles matching Note 26 & the attached reference
    const salesSub = ds.sales_orders_count > 0
        ? (isBn
            ? `${fmtNum(ds.sales_orders_count)}টা order${ds.sales_units_count > 0 ? ` (${fmtNum(ds.sales_units_count)} পিস)` : ''}, সব Delivered`
            : `${fmtNum(ds.sales_orders_count)} ${ds.sales_orders_count === 1 ? 'order' : 'orders'}${ds.sales_units_count > 0 ? ` (${fmtNum(ds.sales_units_count)} pcs)` : ''}, Delivered`)
        : (isBn ? 'এখনো কোনো ডেলিভার্ড বিক্রি নেই' : t('No delivered sales yet'));

    const cashInParts = [];
    if (Number(ds.pos_received || 0) > 0) cashInParts.push(`POS ${fmtMoney(ds.pos_received)}`);
    if (Number(ds.web_received || 0) > 0) cashInParts.push(`${isBn ? 'Web order' : 'Web'} ${fmtMoney(ds.web_received)}`);
    if (Number(ds.other_received || 0) > 0) cashInParts.push(`${isBn ? 'অন্যান্য' : 'Other'} ${fmtMoney(ds.other_received)}`);
    const cashInSub = cashInParts.length > 0
        ? cashInParts.join(' + ')
        : (isBn ? 'এখনো কোনো টাকা আসেনি' : t('No cash collected yet'));

    const dueOrders = Array.isArray(ds.due_orders) ? ds.due_orders : [];
    const dueSub = Number(ds.customer_due || 0) > 0 && dueOrders.length > 0
        ? (isBn
            ? `${dueOrders.slice(0, 2).map((d) => `${d.channel} #${d.invoice}`).join(', ')}-এর বাকি`
            : `${dueOrders.slice(0, 2).map((d) => `${d.channel} #${d.invoice}`).join(', ')} due`)
        : (isBn ? 'কোনো বাকি নেই' : t('No customer due'));

    const supAmts = Array.isArray(ds.supplier_amounts) ? ds.supplier_amounts : [];
    const outParts = [];
    if (Number(ds.supplier_paid || 0) > 0) {
        const breakdown = supAmts.length > 1
            ? ` (${supAmts.map((a) => fmtNum(a)).join('+')})`
            : '';
        outParts.push(isBn ? `Supplier-কে দেওয়া${breakdown}` : `Supplier paid${breakdown}`);
    }
    if (Number(ds.opex_paid || 0) > 0) {
        outParts.push(isBn ? `অন্যান্য খরচ ${fmtMoney(ds.opex_paid)}` : `OpEx ${fmtMoney(ds.opex_paid)}`);
    }
    const outSub = outParts.length > 0
        ? outParts.join(' · ')
        : (isBn ? 'আজ কোনো খরচ হয়নি' : t('No expenses recorded'));

    const totalCostDisplay = Math.round(Number(ds.cogs || 0) + Number(ds.courier_cost || 0) + Number(ds.opex_pnl || 0));
    const profitSub = Number(ds.sales_total || 0) > 0 || totalCostDisplay > 0
        ? (isBn
            ? `বিক্রি ${fmtNum(ds.sales_total)} − খরচ ${fmtNum(totalCostDisplay)}`
            : `Sales ${fmtNum(ds.sales_total)} − Cost ${fmtNum(totalCostDisplay)}`)
        : (isBn ? 'ডেলিভার্ড অর্ডার থেকে লাভ হিসাব হয়' : t('Calculated on delivered orders'));

    const netHandSub = isBn
        ? `ঢুকেছে ${fmtNum(ds.cash_in)} − খরচ ${fmtNum(ds.cash_out)} = ${fmtNum(ds.net_cash_hand)}`
        : `In ${fmtNum(ds.cash_in)} − Out ${fmtNum(ds.cash_out)} = ${fmtNum(ds.net_cash_hand)}`;

    const [srcMode, setSrcMode] = useState('Source');
    const [srcView, setSrcView] = useState('chart');
    const srcRows = srcMode === 'Source' ? (my.sources || []) : (my.channels || []);
    const srcTotals = useMemo(() => reconcileSourcesSum(srcRows), [srcRows]);

    const [range, setRange] = useState(30);
    const counts30 = Array.isArray(my.counts30) ? my.counts30 : [];
    const slice = range === 30 ? counts30 : counts30.slice(-range);
    const cMax = Math.max(1, ...slice.map((d) => Math.max(Number(d.created) || 0, Number(d.sent) || 0)));
    const cSum = slice.reduce((a, d) => a + Number(d.created || 0), 0);
    const sSum = slice.reduce((a, d) => a + Number(d.sent || 0), 0);

    const topProducts = Array.isArray(my.top_products) ? my.top_products : [];
    const topMax = Math.max(1, ...topProducts.map((p) => Number(p.qty) || 0));
    const lowRows = Array.isArray(prod?.low_rows) ? prod.low_rows : [];

    const [checklistExpanded, setChecklistExpanded] = useState(!checklist.allDone);

    return (
        <>
            {/* 1. Bento Morning Cockpit: Note 26 "আজকের হিসাব" (Base Plum Gradient) + Courier Success & Order Pipeline */}
            <section className="sdx-hero" aria-label={t('Morning overview')}>
                <div className={`sdx-hero-money ${hero.isLoss && showFinance ? 'is-loss' : ''}`} data-testid="sdx-daily-summary-hero">
                    {showFinance ? (
                        <>
                            <div className="sdx-daily-head">
                                <div>
                                    <h2 className="sdx-daily-title">
                                        {ds.is_today
                                            ? (isBn ? 'আজকের হিসাব' : t("Today's Summary"))
                                            : (isBn ? `হিসাব · ${toLocaleDigits(ds.range_label || pill)}` : `${t('Summary')} · ${toLocaleDigits(ds.range_label || pill)}`)}
                                    </h2>
                                    <p className="sdx-daily-sub">
                                        {isBn
                                            ? 'দিনের পুরো হিসাব এক নজরে — কোনো report ঘাঁটতে হবে না'
                                            : t('Complete daily sales, cash, dues & profit at a glance — click any card for full details')}
                                    </p>
                                </div>
                            </div>

                            {/* 6 Clickable Cards (Exact Note 26 & Reference Layout on Base Plum Theme) */}
                            <div className="sdx-daily-grid">
                                <Link href={ledgerUrl('sales')} className="sdx-daily-box" data-testid="daily-card-sales">
                                    <span className="sdx-daily-box-k">
                                        <span>{isBn ? 'আজকে বিক্রি' : t("Today's Sales")}</span>
                                        <ArrowUpRight size={13} aria-hidden="true" />
                                    </span>
                                    <span className="sdx-daily-box-v sdx-num">{fmtMoney(ds.sales_total)}</span>
                                    <span className="sdx-daily-box-s" title={salesSub}>{salesSub}</span>
                                </Link>

                                <Link href={ledgerUrl('cash_in')} className="sdx-daily-box" data-testid="daily-card-cash-in">
                                    <span className="sdx-daily-box-k">
                                        <span>{isBn ? 'টাকা হাতে এসেছে' : t('Cash Received')}</span>
                                        <ArrowUpRight size={13} aria-hidden="true" />
                                    </span>
                                    <span className="sdx-daily-box-v sdx-num">{fmtMoney(ds.cash_in)}</span>
                                    <span className="sdx-daily-box-s" title={cashInSub}>{cashInSub}</span>
                                </Link>

                                <Link href={ledgerUrl('customer_due')} className="sdx-daily-box" data-testid="daily-card-due">
                                    <span className="sdx-daily-box-k">
                                        <span>{isBn ? 'বাকি আছে customer-এর কাছে' : t('Customer Due')}</span>
                                        <ArrowUpRight size={13} aria-hidden="true" />
                                    </span>
                                    <span className="sdx-daily-box-v sdx-num">{fmtMoney(ds.customer_due)}</span>
                                    <span className="sdx-daily-box-s" title={dueSub}>{dueSub}</span>
                                </Link>

                                <Link href={ledgerUrl('expenses')} className="sdx-daily-box" data-testid="daily-card-expenses">
                                    <span className="sdx-daily-box-k">
                                        <span>{isBn ? 'আজকে খরচ গেছে' : t("Today's Expenses")}</span>
                                        <ArrowUpRight size={13} aria-hidden="true" />
                                    </span>
                                    <span className="sdx-daily-box-v sdx-num">{fmtMoney(ds.cash_out)}</span>
                                    <span className="sdx-daily-box-s" title={outSub}>{outSub}</span>
                                </Link>

                                <Link href={ledgerUrl('profit')} className="sdx-daily-box" data-testid="daily-card-profit">
                                    <span className="sdx-daily-box-k">
                                        <span>{isBn ? 'আজকের লাভ' : t("Today's Profit")}</span>
                                        <ArrowUpRight size={13} aria-hidden="true" />
                                    </span>
                                    <span className="sdx-daily-box-v sdx-num">{fmtMoney(ds.profit)}</span>
                                    <span className="sdx-daily-box-s" title={profitSub}>{profitSub}</span>
                                </Link>

                                <Link href={ledgerUrl('cash_hand')} className="sdx-daily-box is-highlight" data-testid="daily-card-cash-hand">
                                    <span className="sdx-daily-box-k">
                                        <span>{isBn ? 'এখন হাতে টাকা' : t('Cash in Hand')}</span>
                                        <ArrowUpRight size={13} aria-hidden="true" />
                                    </span>
                                    <span className={`sdx-daily-box-v sdx-num ${Number(ds.net_cash_hand || 0) < 0 ? 'is-neg' : ''}`}>
                                        {fmtMoney(ds.net_cash_hand)}
                                    </span>
                                    <span className="sdx-daily-box-s" title={netHandSub}>{netHandSub}</span>
                                </Link>
                            </div>

                            {/* One-line Plain-Language Recap Formula */}
                            <div className="sdx-daily-formula sdx-num" data-testid="daily-formula-recap">
                                {isBn ? (
                                    <>
                                        বিক্রি {fmtMoney(ds.sales_total)}, হাতে এসেছে {fmtMoney(ds.cash_in)}, বাকি {fmtMoney(ds.customer_due)} customer-এর কাছে,{' '}
                                        <strong>খরচ {fmtMoney(ds.cash_out)} বাদ দিয়ে এখন হাতে {fmtMoney(ds.net_cash_hand)}</strong>
                                    </>
                                ) : (
                                    <>
                                        Sales {fmtMoney(ds.sales_total)}, Received {fmtMoney(ds.cash_in)}, Customer Due {fmtMoney(ds.customer_due)} —{' '}
                                        <strong>After {fmtMoney(ds.cash_out)} expenses, Cash in Hand {fmtMoney(ds.net_cash_hand)}</strong>
                                    </>
                                )}
                            </div>
                        </>
                    ) : (
                        <div className="sdx-hero-top">
                            <div>
                                <span className="sdx-hero-label">{t('Total Orders')} · {pill}</span>
                                <Link href="/orders" className="sdx-hero-figure sdx-num">
                                    {fmtNum(hero.orders)}
                                </Link>
                                <div className="sdx-hero-delta">
                                    <DeltaText k={my.kpis?.orders} />
                                </div>
                            </div>
                        </div>
                    )}

                    <div className="sdx-hero-strip">
                        <Link href={showOrders ? ledgerUrl('orders') : '#'} className="sdx-hero-cell">
                            <span className="sdx-hero-cell-k">
                                <span>{t('Total Orders')}</span>
                                <ArrowUpRight size={12} aria-hidden="true" />
                            </span>
                            <span className="sdx-hero-cell-v sdx-num">{fmtNum(hero.orders)}</span>
                            <span className="sdx-hero-cell-s">
                                {my.kpis?.orders?.pct !== null && my.kpis?.orders?.pct !== undefined
                                    ? `${my.kpis.orders.pct >= 0 ? '+' : ''}${toLocaleDigits(my.kpis.orders.pct)}%`
                                    : t(BASIS_LABELS[my.basis] || 'Approved date')}
                            </span>
                        </Link>

                        <Link href={showOrders ? '/orders?status=Pending' : '#'} className="sdx-hero-cell">
                            <span className="sdx-hero-cell-k">
                                <span>{t('Pending Web Orders')}</span>
                                <ArrowUpRight size={12} aria-hidden="true" />
                            </span>
                            <span className="sdx-hero-cell-v sdx-num">{fmtNum(my.pending_web)}</span>
                            <span className="sdx-hero-cell-s">{t('Needs confirmation')}</span>
                        </Link>

                        {triage.pendingCodAllowed ? (
                            <Link href="/delivery/ledger" className="sdx-hero-cell">
                                <span className="sdx-hero-cell-k">
                                    <span>{t('Pending COD')}</span>
                                    <ArrowUpRight size={12} aria-hidden="true" />
                                </span>
                                <span className="sdx-hero-cell-v sdx-num">{fmtMoney(hero.pendingCod)}</span>
                                <span className="sdx-hero-cell-s">{t('Waiting with courier')}</span>
                            </Link>
                        ) : (
                            <Link href="/delivery/parcels" className="sdx-hero-cell">
                                <span className="sdx-hero-cell-k">
                                    <span>{t('Shipped')}</span>
                                    <ArrowUpRight size={12} aria-hidden="true" />
                                </span>
                                <span className="sdx-hero-cell-v sdx-num">{fmtNum(hero.shipped)}</span>
                                <span className="sdx-hero-cell-s">{t('In transit')}</span>
                            </Link>
                        )}

                        {triage.billingAllowed ? (
                            <Link href="/billing" className="sdx-hero-cell">
                                <span className="sdx-hero-cell-k">
                                    <span>{t('Points Left')}</span>
                                    <ArrowUpRight size={12} aria-hidden="true" />
                                </span>
                                <span className="sdx-hero-cell-v sdx-num">{fmtNum(hero.balance)}</span>
                                <span className="sdx-hero-cell-s">
                                    {hero.blocked
                                        ? t('Top up needed')
                                        : billing?.cycle_end
                                          ? toLocaleDigits(billing.cycle_end)
                                          : billing?.wallet_expires_at
                                            ? toLocaleDigits(billing.wallet_expires_at)
                                            : t('Active pack')}
                                </span>
                            </Link>
                        ) : (
                            <Link href="/orders?status=Delivered" className="sdx-hero-cell">
                                <span className="sdx-hero-cell-k">
                                    <span>{t('Delivered')}</span>
                                    <ArrowUpRight size={12} aria-hidden="true" />
                                </span>
                                <span className="sdx-hero-cell-v sdx-num">{fmtNum(hero.delivered)}</span>
                                <span className="sdx-hero-cell-s">{pill}</span>
                            </Link>
                        )}
                    </div>
                </div>

                <div className="sdx-hero-ops">
                    <div className="sdx-ops-top">
                        <RadialGauge
                            pct={hero.successRate}
                            label="Success"
                            tone={hero.successRate !== null && hero.successRate < 75 ? 'var(--warn)' : 'var(--ok)'}
                        />
                        <div className="sdx-ops-meta">
                            <h2>{t('Courier Success & Order Stages')}</h2>
                            <p>
                                {hero.successRate === null
                                    ? t('No delivered or returned orders in this range yet.')
                                    : `${fmtNum(hero.delivered)} ${t('Delivered')} · ${fmtNum(hero.returned)} ${t('Return')} · ${fmtNum(hero.cancelled)} ${t('Cancelled')}`}
                            </p>
                            {showReports && (
                                <Link href="/reports/courier" className="sdx-link-inline" style={{ marginTop: 6 }}>
                                    <span>{t('Courier Report')}</span>
                                    <ArrowUpRight size={13} aria-hidden="true" />
                                </Link>
                            )}
                        </div>
                    </div>

                    <div className="sdx-stage-bar" role="img" aria-label={t('Order status breakdown')}>
                        {stages.stages.map((st) => (
                            st.count > 0 && stages.total > 0 ? (
                                <div
                                    key={st.key}
                                    style={{ width: `${(st.count / stages.total) * 100}%`, background: st.color }}
                                    title={`${t(st.label)}: ${fmtNum(st.count)} (${toLocaleDigits(`${st.pct}%`)})`}
                                />
                            ) : null
                        ))}
                    </div>

                    <div className="sdx-stage-grid">
                        {stages.stages.map((st) => (
                            <Link
                                key={st.key}
                                href={showOrders ? st.href : '#'}
                                className="sdx-stage-link"
                            >
                                <span style={{ display: 'flex', alignItems: 'center', gap: 6, minWidth: 0 }}>
                                    <span className="sdx-stage-dot" style={{ background: st.color }} aria-hidden="true" />
                                    <span className="sdx-stage-name">{t(st.label)}</span>
                                </span>
                                <strong className="sdx-num">{fmtNum(st.count)}</strong>
                            </Link>
                        ))}
                    </div>
                </div>
            </section>

            {/* Note 27: Multi-tier Profit & Loss Statement Card on Seller Dashboard (Today / Yesterday + Full Reports + Source Drilldown) */}
            {showFinance && dashboardPnl && <DashboardPnlCard dashboardPnl={dashboardPnl} />}

            {/* 2. Morning Priority Triage — Phone-First Action Queue (every tile clickable to exact page) */}
            {triage.items.length > 0 && (
                <section aria-label={t('Morning action queue')}>
                    <div className="sdx-triage-grid">
                        {triage.items.map((item) => (
                            <Link key={item.id} href={item.href} className={`sdx-triage-card tone-${item.tone}`}>
                                <div className="sdx-triage-head">
                                    <span>{t(item.title)}</span>
                                    <TriageIcon id={item.id} />
                                </div>
                                <div className="sdx-triage-val sdx-num">{fmtNum(item.primaryValue)}</div>
                                <div className="sdx-triage-sub">{t(item.secondaryText)}</div>
                            </Link>
                        ))}
                    </div>
                </section>
            )}

            {/* 3. Package & Points + Setup Checklist */}
            {(triage.billingAllowed || !checklist.allDone || checklistExpanded) && (
                <section className="sdx-status-grid" aria-label={t('Package and setup status')}>
                    {triage.billingAllowed && (
                        <div className="sdx-card">
                            <div className="sdx-card-head">
                                <div>
                                    <h3>{t('Points & Package')}</h3>
                                    <p className="sdx-card-sub">
                                        {(billing?.points_per_order ?? 1) === 1
                                            ? t('1 point per unique order · never refunded')
                                            : `${toLocaleDigits(billing.points_per_order)} ${t('points per unique order · never refunded')}`}
                                    </p>
                                </div>
                                <Link href="/billing" className="sdx-link-inline">
                                    <span>{t('Top up')}</span>
                                    <ArrowUpRight size={14} aria-hidden="true" />
                                </Link>
                            </div>
                            <div style={{ display: 'flex', alignItems: 'baseline', gap: 16, flexWrap: 'wrap' }}>
                                <div>
                                    <div style={{ fontSize: 12, color: 'var(--mut)' }}>{t('Points left')}</div>
                                    <div className="sdx-num" style={{ fontSize: 28, fontWeight: 800, color: hero.blocked ? 'var(--bad)' : hero.lowPoints ? 'var(--warn)' : 'var(--ink)' }}>
                                        {fmtNum(billing?.balance ?? 0)}
                                    </div>
                                </div>
                                <div>
                                    <div style={{ fontSize: 12, color: 'var(--mut)' }}>{t('Status')}</div>
                                    <div style={{ fontSize: 14, fontWeight: 700, color: hero.blocked ? 'var(--bad)' : hero.lowPoints ? 'var(--warn)' : 'var(--ok)' }}>
                                        {hero.blocked ? t('Blocked (0 points)') : hero.lowPoints ? t('Low balance') : t('Active')}
                                    </div>
                                </div>
                                {billing?.cycle_end && (
                                    <div>
                                        <div style={{ fontSize: 12, color: 'var(--mut)' }}>{t('Pack resets')}</div>
                                        <div className="sdx-num" style={{ fontSize: 14, fontWeight: 600 }}>
                                            {toLocaleDigits(billing.cycle_end)}
                                        </div>
                                    </div>
                                )}
                                {billing?.wallet_expires_at && (
                                    <div>
                                        <div style={{ fontSize: 12, color: 'var(--mut)' }}>{t('Wallet expires')}</div>
                                        <div className="sdx-num" style={{ fontSize: 14, fontWeight: 600 }}>
                                            {toLocaleDigits(billing.wallet_expires_at)}
                                        </div>
                                    </div>
                                )}
                                {showFinance && (
                                    <div style={{ marginLeft: 'auto', textAlign: 'right' }}>
                                        <div style={{ fontSize: 12, color: 'var(--mut)' }}>{t('All-time Revenue')}</div>
                                        <div className="sdx-num" style={{ fontSize: 16, fontWeight: 700 }}>
                                            {fmtMoney(my.revenue_all_time)}
                                        </div>
                                    </div>
                                )}
                            </div>
                        </div>
                    )}

                    <div className="sdx-card" style={!triage.billingAllowed ? { gridColumn: '1 / -1' } : undefined}>
                        <div className="sdx-card-head">
                            <div>
                                <h3>
                                    {t('Shop Setup Checklist')} · <span className="sdx-num">{toLocaleDigits(`${checklist.completed}/${checklist.total}`)}</span>
                                </h3>
                                <p className="sdx-card-sub">
                                    {checklist.allDone
                                        ? t('Your store essentials are connected and ready.')
                                        : t('Complete remaining items to run smoothly.')}
                                </p>
                            </div>
                            <button
                                type="button"
                                className="sdx-ctl"
                                style={{ height: 30, fontSize: 12 }}
                                onClick={() => setChecklistExpanded((v) => !v)}
                            >
                                {checklistExpanded ? t('Hide') : t('Show')}
                            </button>
                        </div>

                        <div className="sdx-bar-track" style={{ marginBottom: checklistExpanded ? 12 : 0 }}>
                            <div
                                className="sdx-bar-fill"
                                style={{
                                    width: `${checklist.pct}%`,
                                    background: checklist.allDone ? 'var(--ok)' : 'var(--acc)',
                                }}
                            />
                        </div>

                        {checklistExpanded && (
                            <div className="sdx-checklist">
                                {checklist.items.map((step) => (
                                    <Link
                                        key={step.key}
                                        href={step.href}
                                        className={`sdx-check-item ${step.done ? 'is-done' : ''}`}
                                    >
                                        <span className="sdx-check-ic">
                                            {step.done
                                                ? <CheckCircle2 size={16} strokeWidth={2.2} aria-hidden="true" />
                                                : <Circle size={16} strokeWidth={2} aria-hidden="true" />}
                                        </span>
                                        <span style={{ flex: 1, minWidth: 0 }}>{t(step.label)}</span>
                                        <ArrowUpRight size={13} style={{ flexShrink: 0, color: 'var(--mut)' }} aria-hidden="true" />
                                    </Link>
                                ))}
                            </div>
                        )}
                    </div>
                </section>
            )}

            {/* 4. Hourly Velocity Spline + Order Sources & Channels */}
            <div className="sdx-2col">
                <HourlySplineCard my={my} onHourlyToday={onHourlyToday} />

                <section className="sdx-card" aria-label={t('Orders by Source')}>
                    <div className="sdx-card-head">
                        <div>
                            <h3>{t('Orders by Source')}</h3>
                            <p className="sdx-card-sub">
                                {t(BASIS_LABELS[my.basis] || 'Approved date')} · {pill}
                            </p>
                        </div>
                        <div style={{ display: 'flex', gap: 6, flexWrap: 'wrap' }}>
                            <div className="sdx-preset-group">
                                <button
                                    type="button"
                                    className={`sdx-preset-btn ${srcMode === 'Source' ? 'is-active' : ''}`}
                                    style={{ padding: '4px 9px', minHeight: 26, fontSize: 11.5 }}
                                    onClick={() => setSrcMode('Source')}
                                >
                                    {t('Source')}
                                </button>
                                <button
                                    type="button"
                                    className={`sdx-preset-btn ${srcMode === 'Channel' ? 'is-active' : ''}`}
                                    style={{ padding: '4px 9px', minHeight: 26, fontSize: 11.5 }}
                                    onClick={() => setSrcMode('Channel')}
                                >
                                    {t('Channel')}
                                </button>
                            </div>
                            <div className="sdx-preset-group">
                                <button
                                    type="button"
                                    className={`sdx-preset-btn ${srcView === 'chart' ? 'is-active' : ''}`}
                                    style={{ padding: '4px 9px', minHeight: 26, fontSize: 11.5 }}
                                    onClick={() => setSrcView('chart')}
                                >
                                    {t('Chart')}
                                </button>
                                <button
                                    type="button"
                                    className={`sdx-preset-btn ${srcView === 'table' ? 'is-active' : ''}`}
                                    style={{ padding: '4px 9px', minHeight: 26, fontSize: 11.5 }}
                                    onClick={() => setSrcView('table')}
                                >
                                    {t('Table')}
                                </button>
                            </div>
                        </div>
                    </div>

                    {srcRows.length === 0 || srcTotals.totalCount === 0 ? (
                        <div className="dashed-empty" style={{ marginTop: 10 }}>
                            <b>{t('No orders in this period')}</b>
                            <br />
                            {t('Source and channel breakdown will chart here once orders arrive.')}
                        </div>
                    ) : srcView === 'chart' ? (
                        <div className="sdx-src-layout">
                            <div style={{ textAlign: 'center' }}>
                                <Donut
                                    size={156}
                                    stroke={22}
                                    parts={srcRows.map((x, i) => ({
                                        v: x.count,
                                        color: SRC_PALETTE[i % SRC_PALETTE.length],
                                    }))}
                                />
                                <div style={{ marginTop: 8, fontSize: 12.5 }}>
                                    <div className="sdx-num" style={{ fontWeight: 700 }}>
                                        {t('Total')}: {fmtNum(srcTotals.totalCount)}
                                    </div>
                                    {showFinance && (
                                        <div className="sdx-num" style={{ color: 'var(--mut)' }}>
                                            {fmtMoney(srcTotals.totalValue)}
                                        </div>
                                    )}
                                </div>
                            </div>
                            <div className="sdx-src-list">
                                {srcRows.map((x, i) => (
                                    <div key={x.label} className="sdx-src-row">
                                        <span className="sdx-src-left">
                                            <span
                                                style={{
                                                    width: 10,
                                                    height: 10,
                                                    borderRadius: '50%',
                                                    background: SRC_PALETTE[i % SRC_PALETTE.length],
                                                    flexShrink: 0,
                                                }}
                                            />
                                            <span>{x.label}</span>
                                        </span>
                                        <span className="sdx-num" style={{ whiteSpace: 'nowrap' }}>
                                            <strong>{fmtNum(x.count)}</strong>
                                            {showFinance && (
                                                <span style={{ color: 'var(--mut)', marginLeft: 6, fontSize: 12 }}>
                                                    {fmtMoney(x.value)}
                                                </span>
                                            )}
                                        </span>
                                    </div>
                                ))}
                            </div>
                        </div>
                    ) : (
                        <div className="tbl-wrap">
                            <table className="tbl">
                                <thead>
                                    <tr>
                                        <th>{t('Source')}</th>
                                        <th style={{ textAlign: 'right' }}>{t('Orders')}</th>
                                        {showFinance && <th style={{ textAlign: 'right' }}>{t('Value')}</th>}
                                    </tr>
                                </thead>
                                <tbody>
                                    {srcRows.map((x) => (
                                        <tr key={x.label}>
                                            <td>{x.label}</td>
                                            <td style={{ textAlign: 'right' }} className="sdx-num">{fmtNum(x.count)}</td>
                                            {showFinance && <td style={{ textAlign: 'right' }} className="sdx-num">{fmtMoney(x.value)}</td>}
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    )}
                </section>
            </div>

            {/* 5. Top Selling Products + Low Stock Radar */}
            <div className="sdx-2col">
                <section className="sdx-card" aria-label={t('Top Selling Products')}>
                    <div className="sdx-card-head">
                        <div>
                            <h3>{t('Top Selling Products')}</h3>
                            <p className="sdx-card-sub">{t(BASIS_LABELS[my.basis] || 'Approved date')} · {pill}</p>
                        </div>
                        <Link href={showReports ? '/reports/product' : '/inventory/products'} className="sdx-link-inline">
                            <span>{t('Product Report')}</span>
                            <ArrowUpRight size={14} aria-hidden="true" />
                        </Link>
                    </div>
                    {topProducts.length === 0 ? (
                        <div className="dashed-empty">{t('No products sold in this period')}</div>
                    ) : (
                        <div className="sdx-prod-list">
                            {topProducts.slice(0, 5).map((p, i) => (
                                <Link
                                    key={`${p.sku}-${p.name}`}
                                    href={showInventory ? '/inventory/products' : '/reports/product'}
                                    className="sdx-prod-row"
                                >
                                    <div className="sdx-prod-top">
                                        <span className="sdx-prod-title">
                                            {toLocaleDigits(i + 1)}. {p.name}
                                        </span>
                                        <strong className="sdx-num" style={{ whiteSpace: 'nowrap', color: 'var(--acc)' }}>
                                            {fmtNum(p.qty)} {t('sold')}
                                        </strong>
                                    </div>
                                    <div className="sdx-prod-meta">
                                        <span>{String(p.sku || '').toUpperCase().startsWith('SKU') ? p.sku : `SKU ${p.sku}`}</span>
                                        <span aria-hidden="true"> · </span>
                                        <span>{t('Return')} {toLocaleDigits(`${Number(p.return_pct || 0).toFixed(1)}%`)}</span>
                                    </div>
                                    <div className="sdx-bar-track">
                                        <div
                                            className="sdx-bar-fill"
                                            style={{ width: `${Math.max(4, Math.round((Number(p.qty || 0) / topMax) * 100))}%` }}
                                        />
                                    </div>
                                </Link>
                            ))}
                        </div>
                    )}
                </section>

                <section className="sdx-card" aria-label={t('Low And Dead Stock')}>
                    <div className="sdx-card-head">
                        <div>
                            <h3>{t('Low Stock Alert')}</h3>
                            <p className="sdx-card-sub">
                                {fmtNum(prod?.low_count || 0)} {t('at or below alert level')} · {fmtNum(prod?.low_total_stock || 0)} {t('in stock')}
                            </p>
                        </div>
                        <Link href={showInventory ? '/inventory/dashboard' : '/orders'} className="sdx-link-inline">
                            <span>{t('Open Inventory')}</span>
                            <ArrowUpRight size={14} aria-hidden="true" />
                        </Link>
                    </div>
                    {lowRows.length === 0 ? (
                        <div className="dashed-empty">{t('No low stock products')}</div>
                    ) : (
                        <div className="sdx-prod-list">
                            {lowRows.slice(0, 5).map((r) => (
                                <Link
                                    key={r.name}
                                    href={showInventory ? '/inventory/products' : '#'}
                                    className="sdx-prod-row"
                                >
                                    <div className="sdx-prod-top">
                                        <span className="sdx-prod-title">{r.name}</span>
                                        <strong
                                            className="sdx-num"
                                            style={{
                                                whiteSpace: 'nowrap',
                                                color: Number(r.stock) <= 5 ? 'var(--bad)' : 'var(--warn)',
                                            }}
                                        >
                                            {fmtNum(r.stock)} {t('left')}
                                        </strong>
                                    </div>
                                    <div className="sdx-prod-meta">
                                        {t('Total sold')}: {fmtNum(r.sold)}
                                    </div>
                                </Link>
                            ))}
                        </div>
                    )}
                </section>
            </div>

            {/* 6. Created vs Sent to Courier (Reconciled Bar Chart) */}
            <section className="sdx-card" aria-label={t('Order Counts')}>
                <div className="sdx-card-head">
                    <div>
                        <h3>{t('Order Counts')}</h3>
                        <p className="sdx-card-sub">{t('Orders created vs sent to courier in the selected range')}</p>
                    </div>
                    <div style={{ display: 'flex', gap: 10, alignItems: 'center', flexWrap: 'wrap' }}>
                        <select
                            className="sdx-select"
                            style={{ height: 32, fontSize: 12 }}
                            value={range}
                            onChange={(e) => setRange(Number(e.target.value))}
                            aria-label={t('Order counts range')}
                        >
                            <option value={30}>{t('Last 30 days')}</option>
                            <option value={7}>{t('Last 7 days')}</option>
                            <option value={1}>{t('Today')}</option>
                        </select>
                        <span className="sdx-num" style={{ fontSize: 12.5, fontWeight: 700, color: '#2563EB' }}>
                            {t('Created')}: {fmtNum(cSum)}
                        </span>
                        <span className="sdx-num" style={{ fontSize: 12.5, fontWeight: 700, color: 'var(--ok)' }}>
                            {t('Sent to Courier')}: {fmtNum(sSum)}
                        </span>
                    </div>
                </div>
                {slice.length === 0 || (cSum === 0 && sSum === 0) ? (
                    <div className="dashed-empty">{t('No orders recorded in this range yet.')}</div>
                ) : (
                    <>
                        <div style={{ display: 'flex', alignItems: 'flex-end', gap: 3, height: 112, borderBottom: '1px solid var(--line)', marginTop: 8 }}>
                            {slice.map((d) => (
                                <div
                                    key={d.date}
                                    title={`${d.date} - ${t('Created')} ${d.created} · ${t('Sent to Courier')} ${d.sent}`}
                                    style={{ flex: 1, display: 'flex', alignItems: 'flex-end', gap: 1, height: '100%' }}
                                >
                                    <div
                                        style={{
                                            flex: 1,
                                            background: d.created ? '#2563EB' : 'transparent',
                                            height: d.created ? `${Math.max(4, (d.created / cMax) * 100)}%` : 0,
                                            borderRadius: '3px 3px 0 0',
                                        }}
                                    />
                                    <div
                                        style={{
                                            flex: 1,
                                            background: d.sent ? 'var(--ok)' : 'transparent',
                                            height: d.sent ? `${Math.max(4, (d.sent / cMax) * 100)}%` : 0,
                                            borderRadius: '3px 3px 0 0',
                                        }}
                                    />
                                </div>
                            ))}
                        </div>
                        <div style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'center', gap: 6, fontSize: 10.5, color: 'var(--mut2)', marginTop: 6 }}>
                            {pickChartDateTicks(slice, 5).map((label) => (
                                <span key={label} style={{ whiteSpace: 'nowrap', flexShrink: 0 }}>
                                    {toLocaleDigits(label)}
                                </span>
                            ))}
                        </div>
                    </>
                )}
            </section>

            {/* 7. Separate Historical Card (NEVER mixed into current profit/revenue) */}
            {history && (
                <section className="sdx-history-band" aria-label={t('Before Scalenow Bd')}>
                    <div style={{ display: 'flex', alignItems: 'baseline', gap: 10, flexWrap: 'wrap', justifyContent: 'space-between' }}>
                        <div>
                            <h3 style={{ margin: 0, fontSize: 15, fontWeight: 700 }}>{t('Before Scalenow Bd')}</h3>
                            <p className="sdx-card-sub" style={{ marginTop: 2 }}>
                                {t('Your store history from before connecting. Never mixed into profit or revenue above.')}
                            </p>
                        </div>
                        <span style={{ fontSize: 11.5, fontWeight: 700, color: 'var(--mut)' }}>
                            {t('Historical archive only')}
                        </span>
                    </div>
                    <div className="sdx-history-grid">
                        <div>
                            <div className="sdx-history-cell-lbl">{t('Total Orders')}</div>
                            <div className="sdx-history-cell-val sdx-num">{fmtNum(history.orders)}</div>
                        </div>
                        {showFinance && (
                            <div>
                                <div className="sdx-history-cell-lbl">{t('Order Value')}</div>
                                <div className="sdx-history-cell-val sdx-num">{fmtMoney(history.booked_value)}</div>
                            </div>
                        )}
                        <div>
                            <div className="sdx-history-cell-lbl">{t('Delivered')}</div>
                            <div className="sdx-history-cell-val sdx-num">{fmtNum(history.delivered)}</div>
                        </div>
                        {showFinance && (
                            <div>
                                <div className="sdx-history-cell-lbl">{t('Revenue')}</div>
                                <div className="sdx-history-cell-val sdx-num">{fmtMoney(history.revenue)}</div>
                            </div>
                        )}
                        <div>
                            <div className="sdx-history-cell-lbl">{t('Returned')}</div>
                            <div className="sdx-history-cell-val sdx-num">{fmtNum(history.returned)}</div>
                        </div>
                        <div>
                            <div className="sdx-history-cell-lbl">{t('Cancelled')}</div>
                            <div className="sdx-history-cell-val sdx-num">{fmtNum(history.cancelled)}</div>
                        </div>
                    </div>
                </section>
            )}
        </>
    );
}

function OverviewView({ ov, dayLabel, showFinance }) {
    const funnel = [
        { label: 'Web Orders', v: ov.web || 0, color: '#5b2a86' },
        { label: 'Incomplete', v: ov.incomplete || 0, color: '#a678d8' },
        { label: 'Processing', v: ov.processing || 0, color: '#2563EB' },
    ];
    const fMax = Math.max(1, ...funnel.map((f) => f.v));
    const counts = [
        { label: 'Created', v: ov.received || 0, color: '#2563eb' },
        { label: 'Sent to Courier', v: ov.sent || 0, color: '#16a34a' },
    ];
    const cMax = Math.max(1, ...counts.map((c) => c.v));

    const cards = [
        { label: 'Orders Received', val: fmtNum(ov.received), sub: dayLabel, href: '/orders' },
        { label: 'Approved Orders', val: fmtNum(ov.approved), sub: t('Processing + Shipped + Delivered'), href: '/orders' },
        { label: 'Processing', val: fmtNum(ov.processing), href: '/orders?status=Processing' },
        { label: 'Shipped', val: fmtNum(ov.shipped), href: '/delivery/parcels' },
        { label: 'Delivered', val: fmtNum(ov.delivered), href: '/orders?status=Delivered' },
        { label: 'Cancelled', val: fmtNum(ov.cancelled), sub: `${toLocaleDigits(ov.cancelled_pct || 0)}% ${t('of total')}`, href: '/orders?status=Cancelled' },
        { label: 'Return', val: fmtNum(ov.returned), href: '/orders?status=Returned' },
        ...(showFinance
            ? [
                { label: 'Revenue', val: fmtMoney(ov.revenue), sub: t('Delivered orders only'), href: '/reports/order' },
                { label: 'Profit', val: fmtMoney(ov.profit), sub: t('Estimated'), negative: Number(ov.profit || 0) < 0, href: '/reports' },
                { label: 'Ad Spend', val: fmtMoney(ov.ad_spend), href: '/ads' },
                { label: 'Courier Cost', val: fmtMoney(ov.courier_cost), sub: dayLabel, href: '/delivery/ledger' },
                { label: 'Pending COD', val: fmtMoney(ov.pending_cod), sub: t('COD receivable'), href: '/delivery/ledger' },
            ]
            : []),
    ];

    return (
        <>
            <div style={{ display: 'grid', gridTemplateColumns: 'repeat(auto-fill, minmax(195px, 1fr))', gap: 12 }}>
                {cards.map((c) => (
                    <Link
                        key={c.label}
                        href={c.href}
                        className="sdx-card"
                        style={{ textDecoration: 'none', color: 'var(--ink)', display: 'flex', flexDirection: 'column', gap: 4 }}
                    >
                        <span style={{ fontSize: 12, color: 'var(--mut)', display: 'flex', justifyContent: 'space-between' }}>
                            <span>{t(c.label)}</span>
                            <ArrowUpRight size={13} aria-hidden="true" />
                        </span>
                        <strong className="sdx-num" style={{ fontSize: 23, color: c.negative ? 'var(--bad)' : 'var(--ink)' }}>
                            {c.val}
                        </strong>
                        <span style={{ fontSize: 11.5, color: 'var(--mut)' }}>{c.sub || '\u00A0'}</span>
                    </Link>
                ))}
            </div>

            <div className="sdx-2col">
                <div className="sdx-card">
                    <h3 style={{ margin: '0 0 4px', fontSize: 15.5 }}>{t('Order Funnel')}</h3>
                    <p className="sdx-card-sub">{dayLabel} · {t('Web orders only')}</p>
                    <div style={{ marginTop: 12, display: 'flex', flexDirection: 'column', gap: 10 }}>
                        {funnel.map((f) => (
                            <div key={f.label} style={{ display: 'flex', alignItems: 'center', gap: 10, fontSize: 13 }}>
                                <span style={{ width: 110, flexShrink: 0 }}>{t(f.label)}</span>
                                <div className="sdx-bar-track" style={{ flex: 1, height: 10 }}>
                                    <div className="sdx-bar-fill" style={{ width: `${(f.v / fMax) * 100}%`, background: f.color }} />
                                </div>
                                <strong className="sdx-num">{fmtNum(f.v)}</strong>
                            </div>
                        ))}
                    </div>
                </div>

                <div className="sdx-card">
                    <h3 style={{ margin: '0 0 4px', fontSize: 15.5 }}>{t('Order Counts')}</h3>
                    <p className="sdx-card-sub">{dayLabel}</p>
                    <div style={{ marginTop: 12, display: 'flex', flexDirection: 'column', gap: 10 }}>
                        {counts.map((f) => (
                            <div key={f.label} style={{ display: 'flex', alignItems: 'center', gap: 10, fontSize: 13 }}>
                                <span style={{ width: 110, flexShrink: 0 }}>{t(f.label)}</span>
                                <div className="sdx-bar-track" style={{ flex: 1, height: 10 }}>
                                    <div className="sdx-bar-fill" style={{ width: `${(f.v / cMax) * 100}%`, background: f.color }} />
                                </div>
                                <strong className="sdx-num">{fmtNum(f.v)}</strong>
                            </div>
                        ))}
                    </div>
                </div>
            </div>
        </>
    );
}

function DecisionView({ dc }) {
    const verdict = dc?.verdict === 'major'
        ? 'Major rule breach: act now'
        : dc?.verdict === 'some'
            ? 'Some rules need attention'
            : 'No major rule breach';

    return (
        <div className="sdx-card" style={{ textAlign: 'center', padding: '32px 20px' }}>
            <h3 style={{ margin: '0 0 16px' }}>{t('Decision Box')}</h3>
            <div style={{ display: 'inline-block', position: 'relative' }}>
                <Donut
                    size={150}
                    stroke={16}
                    parts={[
                        { v: Number(dc?.confidence || 0), color: 'var(--sn-acc)' },
                        { v: Math.max(0, 100 - Number(dc?.confidence || 0)), color: 'var(--donut-track)' },
                    ]}
                />
                <div style={{ position: 'absolute', inset: 0, display: 'flex', flexDirection: 'column', alignItems: 'center', justifyContent: 'center' }}>
                    <span className="sdx-num" style={{ fontSize: 28, fontWeight: 800 }}>
                        {toLocaleDigits(`${dc?.confidence ?? 0}%`)}
                    </span>
                    <span style={{ fontSize: 11, color: 'var(--mut)', fontWeight: 700 }}>{t('Confidence')}</span>
                </div>
            </div>
            <p style={{ marginTop: 14, color: 'var(--mut)', fontSize: 13.5 }}>
                {t('How much of today\'s rules are working properly (orders, stock and courier together).')}
            </p>
            <div style={{ fontSize: 17, fontWeight: 700, margin: '8px 0 4px' }}>{t(verdict)}</div>
            <div style={{ fontSize: 13, color: 'var(--mut)' }} className="sdx-num">
                {fmtNum(dc?.breaching)} / {fmtNum(dc?.live_rules)} {t('rules need attention')} · {fmtNum(dc?.open_tasks)} {t('open tasks')} · {fmtNum(dc?.critical_open)} {t('critical')}
            </div>
            <div style={{ marginTop: 16 }}>
                <Link className="btn pri" href="/work-inbox/control">{t('Open Work Inbox')}</Link>
            </div>
        </div>
    );
}

function OperationsView({ ops }) {
    const stuck = Array.isArray(ops?.stuck) ? ops.stuck : [];
    const courierRows = Array.isArray(ops?.courier_rows) ? ops.courier_rows : [];
    const couriers = Array.isArray(ops?.couriers) ? ops.couriers : [];

    return (
        <>
            <div className="sdx-card">
                <div className="sdx-card-head">
                    <div>
                        <h3>{t('Stuck Orders')}</h3>
                        <p className="sdx-card-sub">{t('Open a box to see the work in Work Inbox')}</p>
                    </div>
                    <Link href="/work-inbox/control" className="sdx-link-inline">
                        <span>{t('Open Work Inbox')}</span>
                        <ArrowUpRight size={14} aria-hidden="true" />
                    </Link>
                </div>
                <div className="sdx-triage-grid">
                    {stuck.map((s) => {
                        const href = s.rules
                            ? `/work-inbox/control?rule=${s.rules.join(',')}`
                            : s.assignee
                                ? `/work-inbox/control?assignee=${s.assignee}`
                                : '/work-inbox/control';
                        return (
                            <Link key={s.label} className="sdx-triage-card tone-warn" href={href}>
                                <div className="sdx-triage-head">
                                    <span>{t(s.label)}</span>
                                    <ArrowUpRight size={14} aria-hidden="true" />
                                </div>
                                <div className="sdx-triage-val sdx-num">{fmtNum(s.count)}</div>
                            </Link>
                        );
                    })}
                </div>
            </div>

            <div className="sdx-card">
                <div className="sdx-card-head">
                    <div>
                        <h3>{t('Courier Table - Orders Not Sent To Courier')}</h3>
                        <p className="sdx-card-sub">
                            {fmtNum(ops?.not_sent_total)} {t('orders waiting')}
                            {couriers.length > 0 ? ` · ${couriers.join(', ')}` : ''}
                        </p>
                    </div>
                    <Link href="/delivery/ready" className="sdx-link-inline">
                        <span>{t('Ready to Ship')}</span>
                        <ArrowUpRight size={14} aria-hidden="true" />
                    </Link>
                </div>
                <div className="tbl-wrap">
                    <table className="tbl">
                        <thead>
                            <tr>
                                <th>{t('Invoice')}</th>
                                <th>{t('Customer')}</th>
                                <th>{t('Courier')}</th>
                                <th>{t('Status')}</th>
                            </tr>
                        </thead>
                        <tbody>
                            {courierRows.map((r) => (
                                <tr key={r.invoice}>
                                    <td className="b sdx-mono">{r.invoice}</td>
                                    <td>{r.name}</td>
                                    <td>{r.courier}</td>
                                    <td>{t(r.status)}</td>
                                </tr>
                            ))}
                            {courierRows.length === 0 && (
                                <tr>
                                    <td colSpan="4" className="mut">{t('No orders are waiting')}</td>
                                </tr>
                            )}
                        </tbody>
                    </table>
                </div>
            </div>
        </>
    );
}

function ProductsView({ prod, rangeLabel }) {
    const top = Array.isArray(prod?.top) ? prod.top : [];
    const lowRows = Array.isArray(prod?.low_rows) ? prod.low_rows : [];
    const max = Math.max(1, ...top.map((p) => Number(p.qty) || 0));

    return (
        <div className="sdx-2col">
            <div className="sdx-card">
                <div className="sdx-card-head">
                    <div>
                        <h3>{t('Top Selling Products')}</h3>
                        <p className="sdx-card-sub">{rangeLabel}</p>
                    </div>
                    <Link href="/reports/product" className="sdx-link-inline">
                        <span>{t('Product Report')}</span>
                        <ArrowUpRight size={14} aria-hidden="true" />
                    </Link>
                </div>
                <div style={{ display: 'flex', flexDirection: 'column', gap: 10 }}>
                    {top.map((p) => (
                        <div key={p.name} style={{ display: 'flex', alignItems: 'center', gap: 10, fontSize: 13 }}>
                            <span style={{ width: 150, overflow: 'hidden', textOverflow: 'ellipsis', whiteSpace: 'nowrap' }}>{p.name}</span>
                            <div className="sdx-bar-track" style={{ flex: 1, height: 9 }}>
                                <div className="sdx-bar-fill" style={{ width: `${Math.max(3, (Number(p.qty || 0) / max) * 100)}%` }} />
                            </div>
                            <strong className="sdx-num">{fmtNum(p.qty)}</strong>
                        </div>
                    ))}
                    {top.length === 0 && <div className="mut">{t('No products sold in this period')}</div>}
                </div>
            </div>

            <div className="sdx-card">
                <div className="sdx-card-head">
                    <div>
                        <h3>{t('Low And Dead Stock')}</h3>
                        <p className="sdx-card-sub">
                            {fmtNum(prod?.low_total_stock)} {t('in stock')} · {fmtNum(prod?.low_count)} {t('at or below alert level')} · {fmtNum(prod?.total_sold)} {t('sold all time')}
                        </p>
                    </div>
                    <Link href="/inventory/products" className="sdx-link-inline">
                        <span>{t('Products')}</span>
                        <ArrowUpRight size={14} aria-hidden="true" />
                    </Link>
                </div>
                <div className="tbl-wrap">
                    <table className="tbl">
                        <thead>
                            <tr>
                                <th>{t('Product')}</th>
                                <th style={{ textAlign: 'right' }}>{t('Stock')}</th>
                                <th style={{ textAlign: 'right' }}>{t('Sold')}</th>
                            </tr>
                        </thead>
                        <tbody>
                            {lowRows.map((r) => (
                                <tr key={r.name}>
                                    <td>{r.name}</td>
                                    <td style={{ textAlign: 'right', color: Number(r.stock) <= 5 ? 'var(--bad)' : 'inherit' }} className="sdx-num">{fmtNum(r.stock)}</td>
                                    <td style={{ textAlign: 'right' }} className="sdx-num">{fmtNum(r.sold)}</td>
                                </tr>
                            ))}
                            {lowRows.length === 0 && (
                                <tr>
                                    <td colSpan="3" className="mut">{t('No low stock products')}</td>
                                </tr>
                            )}
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    );
}

function MarketingView({ mkt, showFinance }) {
    const profitDays = Array.isArray(mkt?.profit_days) ? mkt.profit_days : [];
    const pMax = Math.max(1, ...profitDays.map((d) => Math.abs(Number(d.profit) || 0)));
    const heatmapHours = Array.isArray(mkt?.heatmap_hours) ? mkt.heatmap_hours : [];
    const hourLabel = (h) => `${((h + 11) % 12) + 1}${h < 12 ? 'a' : 'p'}`;

    return (
        <div className="sdx-2col">
            <div className="sdx-card">
                <div className="sdx-card-head">
                    <div>
                        <h3>{t('Ad Spend Vs Profit')}</h3>
                        <p className="sdx-card-sub">
                            {showFinance
                                ? `${t('Ad Spend')} ${fmtMoney(mkt?.ad_spend)} · ${t('Revenue from ads')} ${fmtMoney(mkt?.ad_revenue)}`
                                : t('Daily trend')}
                        </p>
                    </div>
                    <Link href="/ads/ad-profit" className="sdx-link-inline">
                        <span>{t('Ad Profit')}</span>
                        <ArrowUpRight size={14} aria-hidden="true" />
                    </Link>
                </div>
                <div style={{ display: 'flex', flexDirection: 'column', gap: 9 }}>
                    {profitDays.map((d) => {
                        const neg = Number(d.profit || 0) < 0;
                        return (
                            <div key={d.label} style={{ display: 'flex', alignItems: 'center', gap: 10, fontSize: 13 }}>
                                <span style={{ width: 64, flexShrink: 0 }}>{toLocaleDigits(d.label)}</span>
                                <div className="sdx-bar-track" style={{ flex: 1, height: 9 }}>
                                    <div
                                        className="sdx-bar-fill"
                                        style={{
                                            width: `${Math.max(3, (Math.abs(Number(d.profit || 0)) / pMax) * 100)}%`,
                                            background: neg ? 'var(--bad)' : 'var(--ok)',
                                        }}
                                    />
                                </div>
                                <strong className="sdx-num" style={{ color: neg ? 'var(--bad)' : 'var(--ink)' }}>
                                    {fmtMoney(d.profit)}
                                </strong>
                            </div>
                        );
                    })}
                    {profitDays.length === 0 && <div className="mut">{t('No campaign data')}</div>}
                </div>
            </div>

            <div className="sdx-card">
                <div className="sdx-card-head">
                    <div>
                        <h3>{t('Hourly Order Heatmap')}</h3>
                        <p className="sdx-card-sub">{t(mkt?.heatmap_weekday || 'Today')} · {t('orders per hour')}</p>
                    </div>
                </div>
                <div style={{ display: 'grid', gridTemplateColumns: 'repeat(6, 1fr)', gap: 6, marginTop: 8 }}>
                    {heatmapHours.map((n, h) => (
                        <div
                            key={h}
                            className="sdx-num"
                            style={{
                                borderRadius: 8,
                                padding: '8px 4px',
                                fontSize: 11,
                                textAlign: 'center',
                                border: '1px solid var(--line)',
                                background: n === 0 ? 'var(--track-bg)' : n <= 4 ? 'var(--chip)' : n <= 11 ? 'var(--sn-acc-soft)' : 'var(--sn-acc)',
                                color: n > 11 ? '#ffffff' : 'var(--ink)',
                                fontWeight: n > 0 ? 700 : 400,
                            }}
                        >
                            {toLocaleDigits(hourLabel(h))}
                            {n > 0 ? ` · ${fmtNum(n)}` : ''}
                        </div>
                    ))}
                </div>
            </div>
        </div>
    );
}

function TeamView({ team, rangeLabel, showFinance }) {
    const c = team?.customers || { repeat: 0, one: 0, none: 0, repeat_rate: 0, district_label: 'Unknown', district_count: 0 };
    const agents = Array.isArray(team?.agents) ? team.agents : [];

    return (
        <div className="sdx-2col">
            <div className="sdx-card">
                <div className="sdx-card-head">
                    <div>
                        <h3>{t('Agent Performance')}</h3>
                        <p className="sdx-card-sub">{rangeLabel}</p>
                    </div>
                    <Link href="/reports/employee" className="sdx-link-inline">
                        <span>{t('Employee Report')}</span>
                        <ArrowUpRight size={14} aria-hidden="true" />
                    </Link>
                </div>
                <div className="tbl-wrap">
                    <table className="tbl">
                        <thead>
                            <tr>
                                <th>#</th>
                                <th>{t('Agent')}</th>
                                <th style={{ textAlign: 'right' }}>{t('Processed')}</th>
                                <th style={{ textAlign: 'right' }}>{t('Processing')}</th>
                                {showFinance && <th style={{ textAlign: 'right' }}>{t('Revenue')}</th>}
                            </tr>
                        </thead>
                        <tbody>
                            {agents.map((a) => (
                                <tr key={`${a.rank}-${a.name}`}>
                                    <td className="sdx-num">{fmtNum(a.rank)}</td>
                                    <td>{a.name}</td>
                                    <td style={{ textAlign: 'right' }} className="sdx-num">{fmtNum(a.processed)}</td>
                                    <td style={{ textAlign: 'right' }} className="sdx-num">{toLocaleDigits(`${a.processing_pct}%`)}</td>
                                    {showFinance && <td style={{ textAlign: 'right' }} className="sdx-num">{fmtMoney(a.revenue)}</td>}
                                </tr>
                            ))}
                            {agents.length === 0 && (
                                <tr>
                                    <td colSpan={showFinance ? 5 : 4} className="mut">{t('No processed orders in this period')}</td>
                                </tr>
                            )}
                        </tbody>
                    </table>
                </div>
            </div>

            <div className="sdx-card">
                <div className="sdx-card-head">
                    <div>
                        <h3>{t('Customer Details')}</h3>
                        <p className="sdx-card-sub">{t('Repeat vs one-time buyers')}</p>
                    </div>
                    <Link href="/customers" className="sdx-link-inline">
                        <span>{t('Customer List')}</span>
                        <ArrowUpRight size={14} aria-hidden="true" />
                    </Link>
                </div>
                <div className="sdx-src-layout">
                    <Donut
                        size={156}
                        stroke={22}
                        parts={[
                            { v: c.repeat, color: '#411550' },
                            { v: c.one, color: '#a855f7' },
                            { v: c.none, color: 'var(--donut-track)' },
                        ]}
                    />
                    <div className="sdx-src-list">
                        <div className="sdx-src-row">
                            <span>{t('Repeat')}</span>
                            <strong className="sdx-num">{fmtNum(c.repeat)}</strong>
                        </div>
                        <div className="sdx-src-row">
                            <span>{t('One order')}</span>
                            <strong className="sdx-num">{fmtNum(c.one)}</strong>
                        </div>
                        <div className="sdx-src-row">
                            <span>{t('No orders yet')}</span>
                            <strong className="sdx-num">{fmtNum(c.none)}</strong>
                        </div>
                        <div className="sdx-src-row" style={{ borderTop: '1px solid var(--line)', paddingTop: 8 }}>
                            <span>{t('Repeat rate')}</span>
                            <strong className="sdx-num">{toLocaleDigits(`${c.repeat_rate}%`)}</strong>
                        </div>
                        <div className="sdx-src-row">
                            <span>{t('Top District')}</span>
                            <strong className="sdx-num">
                                {c.district_label === 'Unknown' ? t('Unknown') : c.district_label} ({fmtNum(c.district_count)})
                            </strong>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    );
}

function ActivityView({ act, my, showFinance }) {
    const [earn, setEarn] = useState(null);
    const [earnBusy, setEarnBusy] = useState(false);

    const loadEarn = () => {
        setEarnBusy(true);
        fetch('/dashboard/earnings', { headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' } })
            .then((r) => r.json())
            .then((j) => { setEarn(j); setEarnBusy(false); })
            .catch(() => setEarnBusy(false));
    };

    const feed = Array.isArray(act?.feed) ? act.feed : [];

    return (
        <div className="sdx-2col">
            <div className="sdx-card">
                <div className="sdx-card-head">
                    <div>
                        <h3>{t('Live Activity Feed')}</h3>
                        <p className="sdx-card-sub">{t('Latest shop events and notes')}</p>
                    </div>
                    <Link href="/orders" className="sdx-link-inline">
                        <span>{t('Order List')}</span>
                        <ArrowUpRight size={14} aria-hidden="true" />
                    </Link>
                </div>
                <div>
                    {feed.map((a, i) => (
                        <div key={i} style={{ padding: '10px 0', borderBottom: i === feed.length - 1 ? 'none' : '1px solid var(--line)', fontSize: 13.5 }}>
                            <div>{a.text}</div>
                            <div style={{ fontSize: 12, color: 'var(--mut)', marginTop: 2 }} className="sdx-mono">
                                {a.invoice} · {a.when}
                            </div>
                        </div>
                    ))}
                    {feed.length === 0 && <div className="mut">{t('No activity yet')}</div>}
                </div>
            </div>

            <div style={{ display: 'flex', flexDirection: 'column', gap: 16 }}>
                <div className="sdx-card">
                    <div className="sdx-card-head">
                        <div>
                            <h3>{t('Earning Reports')}</h3>
                            <p className="sdx-card-sub">{t('Monthly breakdown for this year')}</p>
                        </div>
                    </div>
                    {!earn ? (
                        <div className="dashed-empty">
                            <p style={{ margin: '0 0 12px' }}>
                                {t('This report is loaded only when you ask for it. Press the button to load this year\'s earnings.')}
                            </p>
                            <button
                                type="button"
                                className="btn pri"
                                onClick={loadEarn}
                                disabled={earnBusy}
                            >
                                {earnBusy ? t('Loading...') : t('Load Earning Reports')}
                            </button>
                        </div>
                    ) : (
                        <div className="tbl-wrap">
                            <table className="tbl">
                                <thead>
                                    <tr>
                                        <th>{t('Month')} {toLocaleDigits(earn.year)}</th>
                                        {showFinance && <th style={{ textAlign: 'right' }}>{t('Revenue')}</th>}
                                        {showFinance && <th style={{ textAlign: 'right' }}>{t('Profit')}</th>}
                                    </tr>
                                </thead>
                                <tbody>
                                    {(earn.months || []).filter((m) => m.revenue > 0 || m.profit !== 0).map((m) => (
                                        <tr key={m.label}>
                                            <td>{m.label}</td>
                                            {showFinance && <td style={{ textAlign: 'right' }} className="sdx-num">{fmtMoney(m.revenue)}</td>}
                                            {showFinance && (
                                                <td style={{ textAlign: 'right', color: Number(m.profit) < 0 ? 'var(--bad)' : 'inherit' }} className="sdx-num">
                                                    {fmtMoney(m.profit)}
                                                </td>
                                            )}
                                        </tr>
                                    ))}
                                    {(earn.months || []).every((m) => m.revenue === 0 && m.profit === 0) && (
                                        <tr><td colSpan={showFinance ? 3 : 1} className="mut">{t('No earnings recorded this year yet.')}</td></tr>
                                    )}
                                </tbody>
                            </table>
                        </div>
                    )}
                </div>

                <div className="sdx-card">
                    <h3 style={{ margin: '0 0 8px', fontSize: 15.5 }}>{t('Daily Snapshot')}</h3>
                    <div className="sdx-src-list">
                        <div className="sdx-src-row">
                            <span>{t('Web Orders')}</span>
                            <strong className="sdx-num">{fmtNum(act?.web_day || 0)}</strong>
                        </div>
                        <div className="sdx-src-row">
                            <span>{t('Incomplete Orders')}</span>
                            <strong className="sdx-num">{fmtNum(act?.inc_day || 0)}</strong>
                        </div>
                        <div className="sdx-src-row">
                            <span>{t('Created')}</span>
                            <strong className="sdx-num">{fmtNum(act?.created_day || 0)}</strong>
                        </div>
                        <div className="sdx-src-row">
                            <span>{t('Sent to Courier')}</span>
                            <strong className="sdx-num">{fmtNum(act?.sent_day || 0)}</strong>
                        </div>
                        <div className="sdx-src-row" style={{ borderTop: '1px solid var(--line)', paddingTop: 8 }}>
                            <span>{t('Total Orders')} ({t(BASIS_LABELS[my?.basis] || 'Approved date')})</span>
                            <strong className="sdx-num">{fmtNum(my?.kpis?.orders?.value || 0)}</strong>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    );
}

export default function Dashboard({
    my = {},
    history = null,
    ov = {},
    dc = {},
    ops = {},
    prod = {},
    mkt = {},
    team = {},
    act = {},
    billing = null,
    summary = null,
    dailySummary = null,
    dashboardPnl = null,
}) {
    const pageProps = usePage().props || {};
    const authUser = pageProps.auth?.user || {};
    const permissions = pageProps.auth?.permissions;
    const isOwnerOrAdmin = Boolean(authUser.is_owner || authUser.is_platform_admin || pageProps.viewAs);
    const showFinance = isOwnerOrAdmin || hasModulePermission(permissions, 'finance', false) || hasModulePermission(permissions, 'reports', false);
    const showOrders = isOwnerOrAdmin || hasModulePermission(permissions, 'orders', false);
    const showReports = isOwnerOrAdmin || hasModulePermission(permissions, 'reports', false);
    const showInventory = isOwnerOrAdmin || hasModulePermission(permissions, 'inventory', false);

    const noStoreYet = shouldShowFirstTimeCreateStorefront({
        sfMenu: pageProps.sfMenu,
        storeSetup: pageProps.storeSetup,
        isPlatformAdmin: Boolean(authUser.is_platform_admin),
        viewAs: pageProps.viewAs,
    });

    const [view, setView] = useState('My Dashboard');
    const [refreshing, setRefreshing] = useState(false);
    const [clock, setClock] = useState('--:--:--');
    const [dhakaHour, setDhakaHour] = useState(() => {
        const h = Number(new Intl.DateTimeFormat('en-GB', {
            timeZone: 'Asia/Dhaka',
            hour: '2-digit',
            hour12: false,
        }).format(new Date()));
        return Number.isFinite(h) ? (h % 24) : 12;
    });

    useEffect(() => {
        const updateClock = () => {
            const now = new Date();
            setClock(
                new Intl.DateTimeFormat('en-US', {
                    timeZone: 'Asia/Dhaka',
                    hour: 'numeric',
                    minute: '2-digit',
                    second: '2-digit',
                    hour12: true,
                }).format(now),
            );
            const h = Number(new Intl.DateTimeFormat('en-GB', {
                timeZone: 'Asia/Dhaka',
                hour: '2-digit',
                hour12: false,
            }).format(now));
            if (Number.isFinite(h)) setDhakaHour(h % 24);
        };
        updateClock();
        const id = setInterval(updateClock, 1000);
        return () => clearInterval(id);
    }, []);

    const greetingTitle = dhakaHour >= 5 && dhakaHour < 12
        ? t('Good morning')
        : dhakaHour >= 12 && dhakaHour < 17
            ? t('Good afternoon')
            : dhakaHour >= 17 && dhakaHour < 20
                ? t('Good evening')
                : t('Good night');

    const todayIso = new Intl.DateTimeFormat('en-CA', { timeZone: 'Asia/Dhaka' }).format(new Date());
    const safeFrom = my?.from || todayIso;
    const safeTo = my?.to || todayIso;

    const committedFrom = useRef(safeFrom);
    const committedTo = useRef(safeTo);
    const [pickerOpen, setPickerOpen] = useState(false);
    const [pickStart, setPickStart] = useState(null);
    const [calMonth, setCalMonth] = useState(safeTo.slice(0, 7));
    const pickerRef = useRef(null);

    useEffect(() => {
        committedFrom.current = safeFrom;
        committedTo.current = safeTo;
    }, [safeFrom, safeTo]);

    useEffect(() => {
        if (!pickerOpen) return undefined;
        const onDoc = (e) => { if (pickerRef.current && !pickerRef.current.contains(e.target)) setPickerOpen(false); };
        const onKey = (e) => { if (e.key === 'Escape') setPickerOpen(false); };
        document.addEventListener('mousedown', onDoc);
        document.addEventListener('keydown', onKey);
        return () => {
            document.removeEventListener('mousedown', onDoc);
            document.removeEventListener('keydown', onKey);
        };
    }, [pickerOpen]);

    const navRange = (f, toDate) => {
        committedFrom.current = f;
        committedTo.current = toDate;
        setPickStart(null);
        setPickerOpen(false);
        router.get('/dashboard', {
            from: f,
            to: toDate,
            ...(my?.basis && my.basis !== 'approved' ? { basis: my.basis } : {}),
        }, { preserveScroll: true });
    };

    const pickDay = (iso) => {
        if (!pickStart) {
            setPickStart(iso);
            return;
        }
        const [f, toDate] = pickStart <= iso ? [pickStart, iso] : [iso, pickStart];
        navRange(f, toDate);
    };

    const fmtDay = (iso) => new Intl.DateTimeFormat('en-GB', {
        day: 'numeric',
        month: 'short',
        year: 'numeric',
        timeZone: 'UTC',
    }).format(new Date(`${iso}T00:00:00Z`));

    const rangeLabel = safeFrom === safeTo ? fmtDay(safeFrom) : `${fmtDay(safeFrom)} – ${fmtDay(safeTo)}`;

    const calCells = () => {
        const [y, m] = calMonth.split('-').map(Number);
        const first = new Date(Date.UTC(y, m - 1, 1));
        const lead = (first.getUTCDay() + 6) % 7;
        const days = new Date(Date.UTC(y, m, 0)).getUTCDate();
        const cells = [];
        for (let i = 0; i < lead; i++) cells.push(null);
        for (let d = 1; d <= days; d++) cells.push(`${calMonth}-${String(d).padStart(2, '0')}`);
        return cells;
    };

    const shiftMonth = (n) => {
        const [y, m] = calMonth.split('-').map(Number);
        const dt = new Date(Date.UTC(y, m - 1 + n, 1));
        setCalMonth(dt.toISOString().slice(0, 7));
    };

    const addDaysIso = (iso, n) => {
        const dt = new Date(`${iso}T00:00:00Z`);
        dt.setUTCDate(dt.getUTCDate() + n);
        return dt.toISOString().slice(0, 10);
    };

    const shiftRange = (dir) => {
        const len = Number(my?.days || 1);
        let f = addDaysIso(committedFrom.current, dir * len);
        let toDate = addDaysIso(committedTo.current, dir * len);
        if (toDate > todayIso) {
            toDate = todayIso;
            f = addDaysIso(todayIso, -(len - 1));
        }
        if (f !== committedFrom.current || toDate !== committedTo.current) navRange(f, toDate);
    };

    const yesterdayIso = addDaysIso(todayIso, -1);
    const goToday = () => navRange(todayIso, todayIso);
    const goYesterday = () => navRange(yesterdayIso, yesterdayIso);
    const goLastDays = (n) => navRange(addDaysIso(todayIso, -(n - 1)), todayIso);
    const isTodayRange = safeFrom === todayIso && safeTo === todayIso;
    const isYesterdayRange = safeFrom === yesterdayIso && safeTo === yesterdayIso;
    const activePreset = isTodayRange
        ? '1d'
        : isYesterdayRange
            ? 'yesterday'
            : Number(my?.days) === 7 && safeTo === todayIso
                ? '7d'
                : Number(my?.days) >= 28 && safeTo === todayIso
                    ? '30d'
                    : 'custom';

    const navBasis = (b) => router.get('/dashboard', {
        ...(!isTodayRange ? { from: safeFrom, to: safeTo } : {}),
        ...(b !== 'approved' ? { basis: b } : {}),
    }, { preserveScroll: true });

    const hero = useMemo(() => computeSellerHeroMetrics({ my, ov, billing, prod }), [my, ov, billing, prod]);
    const stages = useMemo(() => buildOrderStageBreakdown(ov), [ov]);
    const triage = useMemo(() => buildMorningTriage({
        my,
        ov,
        dc,
        ops,
        prod,
        billing,
        sidebarCounts: pageProps.sidebarCounts || {},
        permissions,
        isOwnerOrAdmin,
    }), [my, ov, dc, ops, prod, billing, pageProps.sidebarCounts, permissions, isOwnerOrAdmin]);

    const checklist = useMemo(() => buildSellerSetupChecklist({
        sfMenu: pageProps.sfMenu,
        storeSetup: pageProps.storeSetup,
        ops,
        billing,
        ov,
    }), [pageProps.sfMenu, pageProps.storeSetup, ops, billing, ov]);

    const visibleViews = useMemo(() => {
        return VIEWS.filter((v) => {
            if (v === 'Marketing') return isOwnerOrAdmin || hasModulePermission(permissions, 'marketing', false) || hasModulePermission(permissions, 'ads', false);
            if (v === 'Products') return isOwnerOrAdmin || showInventory || showOrders;
            if (v === 'Customers & Team') return isOwnerOrAdmin || hasModulePermission(permissions, 'customers', false);
            return true;
        });
    }, [isOwnerOrAdmin, permissions, showInventory, showOrders]);

    return (
        <AppLayout title={t('Dashboard')}>
            <Head title={t('Dashboard')} />

            {noStoreYet ? (
                <FirstTimeNoStoreView businessName={pageProps.auth?.business?.name} />
            ) : (
                <div className="sdx-shell">
                    {billing && !billing.blocked && (billing.low || billing.ending_soon) && triage.billingAllowed && (
                        <div className="sdx-points-alert" role="status">
                            <span>
                                <AlertTriangle size={15} style={{ display: 'inline', verticalAlign: -2, marginRight: 6 }} aria-hidden="true" />
                                <strong>{t('Points are running low')}</strong>: {fmtNum(billing.balance)} {t('points left')}
                                {billing.cycle_end ? ` · ${t('pack resets')} ${toLocaleDigits(billing.cycle_end)}` : ''}
                                {billing.wallet_expires_at ? ` · ${t('wallet ends')} ${toLocaleDigits(billing.wallet_expires_at)}` : ''}
                            </span>
                            <Link href="/billing" className="sdx-points-alert-link">{t('Top up')}</Link>
                        </div>
                    )}

                    {/* Top Command Header */}
                    <header className="sdx-header">
                        <div className="sdx-greet-wrap">
                            <div className="sdx-eyebrow">
                                <span className="sdx-shop-name">{pageProps.auth?.business?.name || t('My Shop')}</span>
                                <span aria-hidden="true">·</span>
                                <span className="sdx-mono">{t('DHAKA')} {clock}</span>
                            </div>
                            <h1 className="sdx-title">
                                {greetingTitle}{pageProps.auth?.business?.name ? `, ${pageProps.auth.business.name}` : ''}
                            </h1>
                            <p style={{ margin: '3px 0 0', fontSize: 12.5, color: '#64748b' }}>
                                এখানে আজকের মোট বিক্রি, ক্যাশ, অর্ডার ও স্টকের রিয়েল-টাইম লাইভ বিবরণ
                            </p>
                        </div>

                        <div className="sdx-controls">
                            <div className="sdx-preset-group" role="group" aria-label={t('Date range presets')}>
                                <button
                                    type="button"
                                    className={`sdx-preset-btn ${activePreset === '1d' ? 'is-active' : ''}`}
                                    onClick={goToday}
                                    data-testid="dash-preset-today"
                                >
                                    {t('Today')}
                                </button>
                                <button
                                    type="button"
                                    className={`sdx-preset-btn ${activePreset === 'yesterday' ? 'is-active' : ''}`}
                                    onClick={goYesterday}
                                    data-testid="dash-preset-yesterday"
                                >
                                    {t('Yesterday')}
                                </button>
                                <button
                                    type="button"
                                    className={`sdx-preset-btn ${activePreset === '7d' ? 'is-active' : ''}`}
                                    onClick={() => goLastDays(7)}
                                    data-testid="dash-preset-7d"
                                >
                                    {t('Last 7 days')}
                                </button>
                            </div>

                            <button
                                type="button"
                                className="sdx-ctl"
                                title={t('Previous period')}
                                aria-label={t('Previous period')}
                                onClick={() => shiftRange(-1)}
                            >
                                <ChevronLeft size={15} aria-hidden="true" />
                            </button>

                            <span ref={pickerRef} style={{ position: 'relative', display: 'inline-flex' }}>
                                <button
                                    type="button"
                                    className="sdx-ctl"
                                    aria-label={t('Select date or date range')}
                                    onClick={() => { setCalMonth(safeTo.slice(0, 7)); setPickStart(null); setPickerOpen((o) => !o); }}
                                >
                                    <Calendar size={14} aria-hidden="true" />
                                    <span className="sdx-num">{toLocaleDigits(rangeLabel)}</span>
                                </button>

                                {pickerOpen && (
                                    <div className="sdx-picker-pop">
                                        <div style={{ display: 'flex', alignItems: 'center', marginBottom: 10, gap: 6 }}>
                                            <button type="button" className="sdx-ctl" style={{ height: 30, padding: '0 8px' }} onClick={() => shiftMonth(-1)}>
                                                <ChevronLeft size={14} />
                                            </button>
                                            <strong style={{ flex: 1, textAlign: 'center', fontSize: 13 }}>
                                                {new Intl.DateTimeFormat('en-GB', { month: 'long', year: 'numeric', timeZone: 'UTC' }).format(new Date(`${calMonth}-01T00:00:00Z`))}
                                            </strong>
                                            <button type="button" className="sdx-ctl" style={{ height: 30, padding: '0 8px' }} disabled={calMonth >= todayIso.slice(0, 7)} onClick={() => shiftMonth(1)}>
                                                <ChevronRight size={14} />
                                            </button>
                                        </div>
                                        <div className="sdx-cal-grid">
                                            {['Mo', 'Tu', 'We', 'Th', 'Fr', 'Sa', 'Su'].map((d) => (
                                                <span key={d} style={{ fontSize: 11, fontWeight: 700, color: 'var(--mut)', padding: '2px 0' }}>{d}</span>
                                            ))}
                                            {calCells().map((iso, i) => {
                                                if (!iso) return <span key={`x${i}`} />;
                                                const future = iso > todayIso;
                                                const inRange = pickStart ? iso === pickStart : (iso >= safeFrom && iso <= safeTo);
                                                const edge = pickStart ? iso === pickStart : (iso === safeFrom || iso === safeTo);
                                                return (
                                                    <button
                                                        key={iso}
                                                        type="button"
                                                        disabled={future}
                                                        onClick={() => pickDay(iso)}
                                                        className={`sdx-cal-day ${inRange ? 'in-range' : ''} ${edge ? 'is-edge' : ''}`}
                                                    >
                                                        {toLocaleDigits(Number(iso.slice(8)))}
                                                    </button>
                                                );
                                            })}
                                        </div>
                                        <p style={{ margin: '10px 0 0', textAlign: 'center', fontSize: 11.5, color: 'var(--mut)' }}>
                                            {pickStart
                                                ? `${t('From')} ${fmtDay(pickStart)} - ${t('now click the end day (same day = single date)')}`
                                                : t('Click a day, then another day for a range. Same day twice = single date.')}
                                        </p>
                                    </div>
                                )}
                            </span>

                            <button
                                type="button"
                                className="sdx-ctl"
                                title={t('Next period')}
                                aria-label={t('Next period')}
                                disabled={safeTo >= todayIso}
                                onClick={() => shiftRange(1)}
                            >
                                <ChevronRight size={15} aria-hidden="true" />
                            </button>

                            <BasisSelect basis={my?.basis || 'approved'} onBasis={navBasis} />

                            <button
                                type="button"
                                className="sdx-ctl"
                                title={t('Refresh')}
                                aria-label={t('Refresh')}
                                disabled={refreshing}
                                aria-busy={refreshing}
                                onClick={() => router.reload({ onStart: () => setRefreshing(true), onFinish: () => setRefreshing(false) })}
                            >
                                <RefreshCw size={14} className={refreshing ? 'spin' : ''} aria-hidden="true" />
                            </button>
                        </div>
                    </header>

                    {/* Workspace Tabs */}
                    <nav className="sdx-tabs" aria-label={t('Dashboard views')}>
                        {visibleViews.map((v) => (
                            <button
                                key={v}
                                type="button"
                                className={`sdx-tab ${view === v ? 'is-active' : ''}`}
                                onClick={() => setView(v)}
                            >
                                {t(v)}
                            </button>
                        ))}
                    </nav>

                    {/* Active View Content */}
                    {view === 'My Dashboard' && summary && (
                        <SellerDashboardHome
                            summaryData={summary}
                            my={my}
                            hero={hero}
                            triage={triage}
                            checklist={checklist}
                            history={history}
                            showFinance={showFinance}
                            showOrders={showOrders}
                            showReports={showReports}
                            showInventory={showInventory}
                        />
                    )}
                    {view === 'My Dashboard' && !summary && (
                        <MorningCommandDesk
                            my={my}
                            dailySummary={dailySummary}
                            dashboardPnl={dashboardPnl}
                            ov={ov}
                            dc={dc}
                            ops={ops}
                            prod={prod}
                            billing={billing}
                            history={history}
                            hero={hero}
                            triage={triage}
                            stages={stages}
                            checklist={checklist}
                            showFinance={showFinance}
                            showOrders={showOrders}
                            showReports={showReports}
                            showInventory={showInventory}
                            onBasis={navBasis}
                            onHourlyToday={() => { setPickStart(null); setPickerOpen(false); }}
                        />
                    )}
                    {view === 'Overview' && (
                        <OverviewView
                            ov={ov}
                            dayLabel={my?.is_today ? t('Today') : t(my?.range_label || rangeLabel)}
                            showFinance={showFinance}
                        />
                    )}
                    {view === 'Decision' && <DecisionView dc={dc} />}
                    {view === 'Operations' && <OperationsView ops={ops} />}
                    {view === 'Products' && (
                        <ProductsView
                            prod={prod}
                            rangeLabel={my?.is_today ? t('Today') : t(my?.range_label || rangeLabel)}
                        />
                    )}
                    {view === 'Marketing' && <MarketingView mkt={mkt} showFinance={showFinance} />}
                    {view === 'Customers & Team' && (
                        <TeamView
                            team={team}
                            rangeLabel={my?.is_today ? t('Today') : t(my?.range_label || rangeLabel)}
                            showFinance={showFinance}
                        />
                    )}
                    {view === 'Activity' && <ActivityView act={act} my={my} showFinance={showFinance} />}
                </div>
            )}
        </AppLayout>
    );
}
