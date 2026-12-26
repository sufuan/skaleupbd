import { Head, router, useForm } from '@inertiajs/react';
import {
    AlertTriangle,
    CheckCircle2,
    Eye,
    Flag,
    Globe,
    Layers,
    RotateCcw,
    Search,
    ShieldAlert,
    Store,
    X,
} from 'lucide-react';
import { useMemo, useState } from 'react';
import { CustomerShopModal } from '@/Components/Storefront/StorefrontBuilderFrame';
import AppLayout from '@/Layouts/AppLayout';
import { t } from '@/lib/i18n';
import { toLocaleDigits } from '@/lib/money';
import {
    BUILDER_THEMES,
    classifyStorefrontStatus,
    computeDomainCapacity,
    filterAdminStorefronts,
    filterStorefrontReports,
    summarizeAdminStorefronts,
} from '@/lib/storefrontAdmin';

export default function Storefronts({
    storefronts = [],
    reports = [],
    activeDomains = 0,
    domainCap = 50,
    domainWarnAt = 40,
}) {
    const [query, setQuery] = useState('');
    const [statusTab, setStatusTab] = useState('all');
    const [reportTab, setReportTab] = useState('all');
    const [takedown, setTakedown] = useState(null);
    const [previewStore, setPreviewStore] = useState(null);

    // Exact contract form fields preserved
    const takedownForm = useForm({ note: '' });
    const reportForm = useForm({ status: 'resolved', note: '' });

    const cap = useMemo(
        () => computeDomainCapacity(activeDomains, domainCap, domainWarnAt),
        [activeDomains, domainCap, domainWarnAt],
    );
    const summary = useMemo(
        () => summarizeAdminStorefronts(storefronts, reports),
        [storefronts, reports],
    );
    const filteredStores = useMemo(
        () => filterAdminStorefronts(storefronts, { query, tab: statusTab }),
        [storefronts, query, statusTab],
    );
    const filteredReports = useMemo(
        () => filterStorefrontReports(reports, reportTab),
        [reports, reportTab],
    );

    const submitTakedown = (e) => {
        e.preventDefault();
        if (!takedown) return;
        const targetId = takedown.id;
        takedownForm.post(`/admin/storefronts/${targetId}/takedown`, {
            preserveScroll: true,
            onSuccess: () => {
                takedownForm.reset();
                setTakedown(null);
            },
        });
    };

    const markDomainAdded = (s) => {
        router.post(`/admin/storefronts/${s.id}/domain-added`, {}, { preserveScroll: true });
    };

    const restoreStore = (s) => {
        router.post(`/admin/storefronts/${s.id}/restore`, {}, { preserveScroll: true });
    };

    const resolveReport = (r, nextStatus) => {
        reportForm.setData('status', nextStatus);
        router.post(
            `/admin/storefronts/reports/${r.id}/resolve`,
            { status: nextStatus, note: reportForm.data.note },
            { preserveScroll: true },
        );
    };

    const statusMeta = (row) => {
        const cls = classifyStorefrontStatus(row);
        if (cls === 'published') return { cls: 'sf-badge-ok', label: t('Live') };
        if (cls === 'taken_down') return { cls: 'sf-badge-danger', label: t('Taken down') };
        if (cls === 'lapsed') return { cls: 'sf-badge-warn', label: t('Lapsed') };
        return { cls: 'sf-badge-neutral', label: t('Draft') };
    };

    const domainMeta = (raw) => {
        const st = String(raw || '').toLowerCase();
        if (st === 'active') return { cls: 'sf-badge-ok', label: t('Active') };
        if (st === 'verified') return { cls: 'sf-badge-info', label: t('Verified · Add SSL') };
        if (st === 'pending') return { cls: 'sf-badge-warn', label: t('Pending DNS') };
        return null;
    };

    const filterTabs = [
        { key: 'all', label: t('All'), count: summary.total },
        { key: 'published', label: t('Live'), count: summary.live },
        { key: 'draft', label: t('Draft'), count: summary.draft },
        { key: 'taken_down', label: t('Taken down'), count: summary.takenDown },
        { key: 'lapsed', label: t('Lapsed'), count: summary.lapsed },
        { key: 'domain_pending', label: t('Domain queue'), count: summary.domainPending },
        { key: 'reported', label: t('Reported'), count: summary.openReports },
    ];

    return (
        <AppLayout>
            <Head title={t('All Storefronts')} />

            <div className="sf-page">
                <div className="sf-head">
                    <div>
                        <h1 className="sf-title">{t('All Storefronts')}</h1>
                        <p className="sf-sub">
                            {t('Platform oversight for seller storefronts, custom domain verification, capacity limits, and abuse takedown queue.')}
                        </p>
                    </div>
                </div>

                {/* Custom Domain Capacity Indicator */}
                <section className={`sn-card sf-cap-card sf-cap-${cap.level}`}>
                    <div className="sf-cap-top">
                        <div className="sf-cap-title-group">
                            <Globe size={18} strokeWidth={1.9} aria-hidden="true" />
                            <div>
                                <strong>{t('Custom Domain Capacity')}</strong>
                                <div className="sf-muted sf-sm">
                                    {cap.level === 'full'
                                        ? t('Custom domain cap reached — new requests are paused until capacity increases.')
                                        : cap.level === 'warn'
                                            ? t('Approaching custom domain cap. :left slot(s) remaining before warning threshold.', { left: toLocaleDigits(cap.remaining) })
                                            : t(':left custom domain slots available across the platform.', { left: toLocaleDigits(cap.remaining) })}
                                </div>
                            </div>
                        </div>
                        <div className="sf-cap-num">
                            <strong>{toLocaleDigits(cap.active)}</strong>
                            <span>/ {toLocaleDigits(cap.cap)}</span>
                        </div>
                    </div>
                    <div className="sf-progress-track" role="progressbar" aria-valuenow={cap.pct} aria-valuemin={0} aria-valuemax={100}>
                        <span style={{ width: `${cap.pct}%` }} />
                    </div>
                </section>

                {/* Oversight KPI Strip */}
                <div className="sf-admin-kpi-grid">
                    <div className="sn-card sf-mini-kpi">
                        <span className="sf-kpi-lbl">{t('Total stores')}</span>
                        <strong className="sf-kpi-val">{toLocaleDigits(summary.total)}</strong>
                    </div>
                    <div className="sn-card sf-mini-kpi">
                        <span className="sf-kpi-lbl">{t('Live')}</span>
                        <strong className="sf-kpi-val sf-txt-ok">{toLocaleDigits(summary.live)}</strong>
                    </div>
                    <div className="sn-card sf-mini-kpi">
                        <span className="sf-kpi-lbl">{t('Draft')}</span>
                        <strong className="sf-kpi-val">{toLocaleDigits(summary.draft)}</strong>
                    </div>
                    <div className="sn-card sf-mini-kpi">
                        <span className="sf-kpi-lbl">{t('Taken down')}</span>
                        <strong className="sf-kpi-val sf-txt-danger">{toLocaleDigits(summary.takenDown)}</strong>
                    </div>
                    <div className="sn-card sf-mini-kpi">
                        <span className="sf-kpi-lbl">{t('Lapsed / Expiring')}</span>
                        <strong className="sf-kpi-val sf-txt-warn">{toLocaleDigits(summary.lapsed)}</strong>
                    </div>
                    <div className="sn-card sf-mini-kpi">
                        <span className="sf-kpi-lbl">{t('Open reports')}</span>
                        <strong className="sf-kpi-val sf-txt-warn">{toLocaleDigits(summary.openReports)}</strong>
                    </div>
                </div>

                {/* Stores Directory */}
                <section className="sn-card sf-table-card">
                    <div className="sf-toolbar">
                        <div className="sf-tabs" role="tablist" aria-label={t('Filter storefronts')}>
                            {filterTabs.map((ft) => (
                                <button
                                    key={ft.key}
                                    type="button"
                                    role="tab"
                                    aria-selected={statusTab === ft.key}
                                    className={`sf-tab ${statusTab === ft.key ? 'active' : ''}`}
                                    onClick={() => setStatusTab(ft.key)}
                                >
                                    <span>{ft.label}</span>
                                    <span className="sf-tab-cnt">{toLocaleDigits(ft.count)}</span>
                                </button>
                            ))}
                        </div>
                        <div className="sf-search-wrap">
                            <Search size={15} strokeWidth={1.9} aria-hidden="true" />
                            <input
                                className="sn-input sf-search-inp"
                                type="search"
                                value={query}
                                onChange={(e) => setQuery(e.target.value)}
                                placeholder={t('Search shop, seller, subdomain, or domain...')}
                                aria-label={t('Search storefronts')}
                            />
                        </div>
                    </div>

                    {filteredStores.length === 0 ? (
                        <div className="sf-empty-inline">
                            <Store size={24} strokeWidth={1.7} aria-hidden="true" />
                            <strong>{t('No storefronts match this view')}</strong>
                            <span className="sf-muted sf-sm">
                                {storefronts.length === 0
                                    ? t('Seller storefronts will appear here once shops publish or create a draft.')
                                    : t('Try clearing the search box or switching to All.')}
                            </span>
                        </div>
                    ) : (
                        <>
                            <div className="sf-table-wrap sf-desktop-only">
                                <table className="sf-table">
                                    <thead>
                                        <tr>
                                            <th>{t('Shop & Seller')}</th>
                                            <th>{t('Shop Address & Domain')}</th>
                                            <th>{t('Status')}</th>
                                            <th className="num">{t('Catalog & Orders')}</th>
                                            <th className="num">{t('Reports')}</th>
                                            <th className="act">{t('Actions')}</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        {filteredStores.map((s) => {
                                            const st = statusMeta(s);
                                            const dom = s.customDomain ? domainMeta(s.domainStatus) : null;
                                            const isDown = classifyStorefrontStatus(s) === 'taken_down';
                                            return (
                                                <tr key={s.id}>
                                                    <td>
                                                        <div className="sf-cell-main">
                                                            <strong>{s.shop}</strong>
                                                        </div>
                                                        <div className="sf-cell-sub">
                                                            {s.sellerName || s.adminNote || `ID #${s.id}`}
                                                            {s.createdAt ? ` · ${s.createdAt}` : ''}
                                                        </div>
                                                    </td>
                                                    <td>
                                                        <button
                                                            type="button"
                                                            className="sf-link-btn"
                                                            dir="ltr"
                                                            onClick={() => setPreviewStore(s)}
                                                        >
                                                            {s.subdomain ? `${s.subdomain}.scalenowbd.com` : '—'}
                                                        </button>
                                                        {s.customDomain && (
                                                            <div className="sf-domain-cell" style={{ marginTop: 4 }}>
                                                                <span className="sf-cell-sub" dir="ltr" style={{ marginTop: 0 }}>{s.customDomain}</span>
                                                                {dom && <span className={`sf-badge ${dom.cls}`}>{dom.label}</span>}
                                                            </div>
                                                        )}
                                                    </td>
                                                    <td>
                                                        <span className={`sf-badge ${st.cls}`}>{st.label}</span>
                                                        {isDown && s.adminNote && (
                                                            <div className="sf-cell-sub sf-txt-danger">{s.adminNote}</div>
                                                        )}
                                                    </td>
                                                    <td className="num">
                                                        <div>
                                                            <strong>{toLocaleDigits(Number(s.orders || 0).toLocaleString('en-IN'))}</strong>{' '}
                                                            <span className="sf-muted sf-sm">{t('orders')}</span>
                                                        </div>
                                                        <div className="sf-cell-sub">
                                                            {s.products != null ? `${toLocaleDigits(s.products)} ${t('products')}` : '—'}
                                                        </div>
                                                    </td>
                                                    <td className="num">
                                                        {Number(s.openReports) > 0 ? (
                                                            <span className="sf-badge sf-badge-danger">{toLocaleDigits(s.openReports)}</span>
                                                        ) : (
                                                            <span className="sf-muted">{toLocaleDigits(0)}</span>
                                                        )}
                                                    </td>
                                                    <td className="act">
                                                        <div className="sf-row-actions">
                                                            <button
                                                                type="button"
                                                                className="sn-btn sn-btn-ghost sn-btn-xs"
                                                                onClick={() => setPreviewStore(s)}
                                                                title={t('Open store')}
                                                            >
                                                                <Eye size={13} strokeWidth={2} aria-hidden="true" />
                                                                <span>{t('Open')}</span>
                                                            </button>
                                                            {String(s.domainStatus || '').toLowerCase() === 'verified' && (
                                                                <button
                                                                    type="button"
                                                                    className="sn-btn sn-btn-secondary sn-btn-xs"
                                                                    onClick={() => markDomainAdded(s)}
                                                                >
                                                                    <CheckCircle2 size={13} strokeWidth={2} aria-hidden="true" />
                                                                    <span>{t('Mark domain added')}</span>
                                                                </button>
                                                            )}
                                                            {isDown ? (
                                                                <button
                                                                    type="button"
                                                                    className="sn-btn sn-btn-primary sn-btn-xs"
                                                                    onClick={() => restoreStore(s)}
                                                                >
                                                                    <RotateCcw size={13} strokeWidth={2} aria-hidden="true" />
                                                                    <span>{t('Restore')}</span>
                                                                </button>
                                                            ) : (
                                                                <button
                                                                    type="button"
                                                                    className="sn-btn sn-btn-ghost sn-btn-xs sf-danger-icon"
                                                                    onClick={() => {
                                                                        takedownForm.reset();
                                                                        setTakedown(s);
                                                                    }}
                                                                >
                                                                    <ShieldAlert size={13} strokeWidth={2} aria-hidden="true" />
                                                                    <span>{t('Take down')}</span>
                                                                </button>
                                                            )}
                                                        </div>
                                                    </td>
                                                </tr>
                                            );
                                        })}
                                    </tbody>
                                </table>
                            </div>

                            {/* Mobile Cards */}
                            <div className="sf-mobile-only sf-card-stack" style={{ padding: 12 }}>
                                {filteredStores.map((s) => {
                                    const st = statusMeta(s);
                                    const dom = s.customDomain ? domainMeta(s.domainStatus) : null;
                                    const isDown = classifyStorefrontStatus(s) === 'taken_down';
                                    return (
                                        <article key={s.id} className="sf-mobile-card sf-mobile-subcard">
                                            <div className="sf-mobile-card-top">
                                                <div>
                                                    <strong>{s.shop}</strong>
                                                    <div className="sf-cell-sub" dir="ltr">
                                                        {s.subdomainUrl ? s.subdomainUrl.replace(/^https?:\/\//, '') : (s.subdomain ? `${s.subdomain}.scalenowbd.com` : t('Draft (no address yet)'))}
                                                    </div>
                                                </div>
                                                <span className={`sf-badge ${st.cls}`}>{st.label}</span>
                                            </div>
                                            {s.customDomain && (
                                                <div className="sf-domain-cell" style={{ marginTop: 6 }}>
                                                    <span className="sf-sm" dir="ltr">{s.customDomain}</span>
                                                    {dom && <span className={`sf-badge ${dom.cls}`}>{dom.label}</span>}
                                                </div>
                                            )}
                                            <div className="sf-mobile-meta">
                                                <span>{t('Orders')}: <strong>{toLocaleDigits(s.orders || 0)}</strong></span>
                                                <span>{t('Reports')}: <strong>{toLocaleDigits(s.openReports || 0)}</strong></span>
                                                {s.createdAt && <span>{s.createdAt}</span>}
                                            </div>
                                            <div className="sf-row-actions" style={{ marginTop: 10 }}>
                                                <button type="button" className="sn-btn sn-btn-secondary sn-btn-xs" onClick={() => setPreviewStore(s)}>
                                                    {t('Open store')}
                                                </button>
                                                {String(s.domainStatus || '').toLowerCase() === 'verified' && (
                                                    <button type="button" className="sn-btn sn-btn-secondary sn-btn-xs" onClick={() => markDomainAdded(s)}>
                                                        {t('Mark domain added')}
                                                    </button>
                                                )}
                                                {isDown ? (
                                                    <button type="button" className="sn-btn sn-btn-primary sn-btn-xs" onClick={() => restoreStore(s)}>
                                                        {t('Restore')}
                                                    </button>
                                                ) : (
                                                    <button
                                                        type="button"
                                                        className="sn-btn sn-btn-ghost sn-btn-xs sf-danger-icon"
                                                        onClick={() => {
                                                            takedownForm.reset();
                                                            setTakedown(s);
                                                        }}
                                                    >
                                                        {t('Take down')}
                                                    </button>
                                                )}
                                            </div>
                                        </article>
                                    );
                                })}
                            </div>
                        </>
                    )}
                </section>

                {/* Report & Takedown Queue */}
                <section className="sn-card sf-table-card" style={{ marginTop: 16 }}>
                    <div className="sf-toolbar">
                        <div className="sf-sec-head" style={{ margin: 0 }}>
                            <Flag size={16} strokeWidth={1.9} aria-hidden="true" />
                            <h2 className="sf-card-title">{t('Report & Takedown Queue')}</h2>
                        </div>
                        <div className="sf-tabs" role="tablist" aria-label={t('Filter reports')}>
                            {['all', 'open', 'resolved', 'dismissed'].map((st) => (
                                <button
                                    key={st}
                                    type="button"
                                    role="tab"
                                    aria-selected={reportTab === st}
                                    className={`sf-tab ${reportTab === st ? 'active' : ''}`}
                                    onClick={() => setReportTab(st)}
                                >
                                    {t(st === 'all' ? 'All' : st === 'open' ? 'Open' : st === 'resolved' ? 'Resolved' : 'Dismissed')}
                                </button>
                            ))}
                        </div>
                    </div>

                    {filteredReports.length === 0 ? (
                        <div className="sf-empty-inline">
                            <CheckCircle2 size={22} strokeWidth={1.8} aria-hidden="true" />
                            <strong>{t('No reports in this queue')}</strong>
                            <span className="sf-muted sf-sm">{t('Customer complaints and takedown flags will appear here for review.')}</span>
                        </div>
                    ) : (
                        <div className="sf-table-wrap">
                            <table className="sf-table">
                                <thead>
                                    <tr>
                                        <th>{t('Shop')}</th>
                                        <th>{t('Reason')}</th>
                                        <th>{t('Reporter contact')}</th>
                                        <th>{t('Reported')}</th>
                                        <th>{t('Status')}</th>
                                        <th className="act">{t('Actions')}</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {filteredReports.map((r) => {
                                        const isOpen = String(r.status || '').toLowerCase() === 'open';
                                        return (
                                            <tr key={r.id}>
                                                <td>
                                                    <strong>{r.shop}</strong>
                                                    <div className="sf-cell-sub" dir="ltr">{r.subdomain ? `${r.subdomain}.scalenowbd.com` : '—'}</div>
                                                </td>
                                                <td>
                                                    <div>{r.reason}</div>
                                                    {r.pageUrl && <div className="sf-cell-sub" dir="ltr">{r.pageUrl}</div>}
                                                </td>
                                                <td dir="ltr">{r.contact || '—'}</td>
                                                <td className="sf-muted sf-sm">{r.when || '—'}</td>
                                                <td>
                                                    <span className={`sf-badge ${isOpen ? 'sf-badge-warn' : r.status === 'resolved' ? 'sf-badge-ok' : 'sf-badge-neutral'}`}>
                                                        {t(r.status || 'open')}
                                                    </span>
                                                </td>
                                                <td className="act">
                                                    {isOpen ? (
                                                        <div className="sf-row-actions">
                                                            <button
                                                                type="button"
                                                                className="sn-btn sn-btn-primary sn-btn-xs"
                                                                onClick={() => resolveReport(r, 'resolved')}
                                                            >
                                                                {t('Resolve')}
                                                            </button>
                                                            <button
                                                                type="button"
                                                                className="sn-btn sn-btn-ghost sn-btn-xs"
                                                                onClick={() => resolveReport(r, 'dismissed')}
                                                            >
                                                                {t('Dismiss')}
                                                            </button>
                                                        </div>
                                                    ) : (
                                                        <span className="sf-muted sf-sm">{t('Closed')}</span>
                                                    )}
                                                </td>
                                            </tr>
                                        );
                                    })}
                                </tbody>
                            </table>
                        </div>
                    )}
                </section>

                {/* Read-only Platform Themes Summary (Oversight Only — No Designer) */}
                <section className="sn-card sf-section-card" style={{ marginTop: 16 }}>
                    <div className="sf-sec-head">
                        <Layers size={16} strokeWidth={1.9} aria-hidden="true" />
                        <h2 className="sf-card-title">{t('Available Storefront Themes')}</h2>
                    </div>
                    <div className="sf-theme-oversight-grid">
                        {BUILDER_THEMES.map((tpl) => (
                            <div key={tpl.id} className="sf-theme-oversight-card">
                                <div className="sf-cell-main">
                                    <strong>{tpl.label}</strong>
                                    <span className="sf-badge sf-badge-ok">{t('Active')}</span>
                                </div>
                                <p className="sf-muted sf-sm" style={{ margin: '6px 0 0' }}>{t(tpl.desc)}</p>
                            </div>
                        ))}
                    </div>
                </section>
            </div>

            {/* Takedown Modal */}
            {takedown && (
                <div className="sf-modal-backdrop" role="presentation" onClick={() => setTakedown(null)}>
                    <div className="sf-dialog" role="dialog" aria-modal="true" aria-label={t('Take down storefront')} onClick={(e) => e.stopPropagation()}>
                        <div className="sf-dialog-head">
                            <div className="sf-cell-main">
                                <AlertTriangle size={18} strokeWidth={2} className="sf-txt-danger" aria-hidden="true" />
                                <h2>{t('Take down storefront')}</h2>
                            </div>
                            <button type="button" className="sn-btn sn-btn-ghost sn-btn-sm" onClick={() => setTakedown(null)} aria-label={t('Close')}>
                                <X size={16} strokeWidth={2} aria-hidden="true" />
                            </button>
                        </div>
                        <form onSubmit={submitTakedown}>
                            <div className="sf-dialog-body">
                                <p className="sf-muted" style={{ marginTop: 0 }}>
                                    {t('Taking down ":shop" immediately hides it from customers. You can restore it later.', { shop: takedown.shop })}
                                </p>
                                <div className="sf-field">
                                    <label className="sf-lbl" htmlFor="td-note">{t('Reason for takedown (shown to seller)')}</label>
                                    <textarea
                                        id="td-note"
                                        className="sn-input"
                                        rows={3}
                                        required
                                        value={takedownForm.data.note}
                                        onChange={(e) => takedownForm.setData('note', e.target.value)}
                                        placeholder={t('e.g. Prohibited items reported, counterfeit listing, or policy violation')}
                                    />
                                </div>
                            </div>
                            <div className="sf-dialog-foot">
                                <button type="button" className="sn-btn sn-btn-ghost" onClick={() => setTakedown(null)}>
                                    {t('Cancel')}
                                </button>
                                <button type="submit" className="sn-btn sn-btn-danger" disabled={takedownForm.processing || !takedownForm.data.note.trim()}>
                                    {t('Confirm take down')}
                                </button>
                            </div>
                        </form>
                    </div>
                </div>
            )}

            <CustomerShopModal
                open={Boolean(previewStore)}
                onClose={() => setPreviewStore(null)}
                storeName={previewStore?.shop || 'Storefront'}
                storeUrl={previewStore?.subdomainUrl || (previewStore?.subdomain ? `https://${previewStore.subdomain}.scalenowbd.com` : '')}
                slug={previewStore?.subdomain || ''}
            />
        </AppLayout>
    );
}
