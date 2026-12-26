import { useMemo, useState } from 'react';
import { Head, Link, router, usePage } from '@inertiajs/react';
import { AlertTriangle, Eye, Search } from 'lucide-react';
import AppLayout from '@/Layouts/AppLayout';
import {
    classifySellerFilterBucket,
    countSellerBuckets,
    filterPlatformSellers,
} from '@/lib/finalStepModules';
import { t } from '@/lib/i18n';
import { tk, toLocaleDigits } from '@/lib/money';
import './PlatformAdmin.css';

const FILTER_TABS = [
    { key: 'all', label: 'All' },
    { key: 'pending', label: 'Pending approval' },
    { key: 'active', label: 'Active' },
    { key: 'expired', label: 'Expired' },
    { key: 'suspended', label: 'Suspended' },
];

export default function Sellers({ sellers = [], q = '', pendingApprovals = 0, approval }) {
    const page = usePage();
    const pageUrl = page?.url || '';
    const isPlatformAdmin = Boolean(page?.props?.auth?.user?.is_platform_admin);
    const urlApproval = useMemo(() => {
        if (approval) return approval;
        try {
            const qs = pageUrl.includes('?')
                ? pageUrl.split('?')[1]
                : (typeof window !== 'undefined' ? window.location.search.slice(1) : '');
            return new URLSearchParams(qs).get('approval') || '';
        } catch {
            return '';
        }
    }, [approval, pageUrl]);

    const initialTab = FILTER_TABS.some((tab) => tab.key === urlApproval) ? urlApproval : 'all';
    const [search, setSearch] = useState(q || '');
    const [activeFilter, setActiveFilter] = useState(initialTab);

    const list = Array.isArray(sellers) ? sellers : [];
    const counts = useMemo(() => countSellerBuckets(list), [list]);
    const pendingCount = counts.pending > 0 ? counts.pending : Number(pendingApprovals || 0);

    const visibleSellers = useMemo(
        () => filterPlatformSellers(list, { filter: activeFilter, query: search }),
        [list, activeFilter, search],
    );

    const syncFilterUrl = (nextFilter, nextSearch) => {
        if (typeof window === 'undefined' || !window.history?.replaceState) return;
        const params = new URLSearchParams();
        if (String(nextSearch || '').trim()) params.set('q', String(nextSearch).trim());
        if (nextFilter && nextFilter !== 'all') params.set('approval', nextFilter);
        const qs = params.toString();
        window.history.replaceState(window.history.state, '', qs ? `/admin/sellers?${qs}` : '/admin/sellers');
    };

    const submit = (e) => {
        e.preventDefault();
        syncFilterUrl(activeFilter, search);
    };

    const setFilter = (next) => {
        setActiveFilter(next);
        syncFilterUrl(next, search);
    };

    const statusPill = (s) => {
        const bucket = classifySellerFilterBucket(s);
        if (bucket === 'suspended') return <span className="pill red">{t('Suspended')}</span>;
        if (s.status === 'active') return <span className="pill green">{t('Active')}</span>;
        if (s.status === 'expired') return <span className="pill red">{t('Expired')}</span>;
        if (s.status === 'cancelled') return <span className="pill">{t('Cancelled')}</span>;
        return <span className="pill amber">{t('No package')}</span>;
    };

    const approvalPill = (s) => (
        <>
            {s.approval_status === 'pending'
                ? <span className="pill amber">{t('Pending approval')}</span>
                : s.approval_status === 'rejected'
                    ? <span className="pill red">{t('Rejected')}</span>
                    : <span className="pill green">{t('Approved')}</span>}
            {s.previously_rejected && (
                <div style={{ marginTop: 4 }}>
                    <span className="pill red">{t('Previously rejected')}</span>
                </div>
            )}
        </>
    );

    return (
        <AppLayout>
            <Head title={t('Sellers')} />
            <div className="pa-page">
                <div className="pa-head">
                    <div className="pa-head-left">
                        <div className="pa-title-row">
                            <h1 className="pa-title">{t('Sellers')}</h1>
                            <span className="pill">{toLocaleDigits(list.length)} {t('shops')}</span>
                        </div>
                        <p className="pa-sub">
                            {t('These are the shops that buy the Scalenow Bd service - our customers.')}
                        </p>
                    </div>
                </div>

                <div className="pa-kpi-grid">
                    <button type="button" className="pa-kpi" style={{ textAlign: 'left', cursor: 'pointer' }} onClick={() => setFilter('pending')}>
                        <div className="pa-kpi-lbl">{t('Pending approval')}</div>
                        <div className="pa-kpi-val" style={{ color: pendingCount > 0 ? 'var(--warn)' : 'var(--ink)' }}>
                            {toLocaleDigits(pendingCount)}
                        </div>
                        <div className="pa-kpi-sub">{t('1-click approve credits registration package points')}</div>
                    </button>
                    <button type="button" className="pa-kpi" style={{ textAlign: 'left', cursor: 'pointer' }} onClick={() => setFilter('active')}>
                        <div className="pa-kpi-lbl">{t('Active')}</div>
                        <div className="pa-kpi-val" style={{ color: 'var(--ok)' }}>{toLocaleDigits(counts.active)}</div>
                        <div className="pa-kpi-sub">{t('Running shops with active package')}</div>
                    </button>
                    <button type="button" className="pa-kpi" style={{ textAlign: 'left', cursor: 'pointer' }} onClick={() => setFilter('expired')}>
                        <div className="pa-kpi-lbl">{t('Expired')}</div>
                        <div className="pa-kpi-val" style={{ color: counts.expired > 0 ? 'var(--warn)' : 'var(--ink)' }}>
                            {toLocaleDigits(counts.expired)}
                        </div>
                        <div className="pa-kpi-sub">{t('Need package renewal or top-up')}</div>
                    </button>
                    <button type="button" className="pa-kpi" style={{ textAlign: 'left', cursor: 'pointer' }} onClick={() => setFilter('suspended')}>
                        <div className="pa-kpi-lbl">{t('Suspended')}</div>
                        <div className="pa-kpi-val" style={{ color: counts.suspended > 0 ? 'var(--bad)' : 'var(--ink)' }}>
                            {toLocaleDigits(counts.suspended)}
                        </div>
                        <div className="pa-kpi-sub">{t('Paused or rejected seller accounts')}</div>
                    </button>
                </div>

                {pendingCount > 0 && (
                    <div className="pa-alert is-warn">
                        <div className="pa-alert-main">
                            <AlertTriangle size={17} className="pa-alert-ic" aria-hidden="true" style={{ flexShrink: 0, marginTop: 2 }} />
                            <div>
                                <strong className="sn-num">{toLocaleDigits(pendingCount)}</strong>{' '}
                                {pendingCount === 1
                                    ? t('seller is waiting for approval. Open the seller and use Approve or Reject.')
                                    : t('sellers are waiting for approval. Open a seller and use Approve or Reject.')}
                            </div>
                        </div>
                        {activeFilter !== 'pending' ? (
                            <button type="button" className="sn-btn sn-btn-sm" onClick={() => setFilter('pending')}>
                                {t('Show pending only')}
                            </button>
                        ) : (
                            <button type="button" className="sn-btn sn-btn-sm" onClick={() => setFilter('all')}>
                                {t('Show all sellers')}
                            </button>
                        )}
                    </div>
                )}

                <section className="pa-card">
                    <div className="pa-toolbar">
                        <div className="pa-tabs" role="tablist" aria-label={t('Approval filter')}>
                            {FILTER_TABS.map((tab) => (
                                <button
                                    key={tab.key}
                                    type="button"
                                    role="tab"
                                    aria-selected={activeFilter === tab.key}
                                    className={`pa-tab ${activeFilter === tab.key ? 'active' : ''}`}
                                    onClick={() => setFilter(tab.key)}
                                >
                                    <span>{t(tab.label)}</span>
                                    <span className="pa-tab-cnt">{toLocaleDigits(counts[tab.key] ?? 0)}</span>
                                </button>
                            ))}
                        </div>
                        <form onSubmit={submit} className="pa-search">
                            <Search size={15} className="pa-search-ic" aria-hidden="true" />
                            <input
                                type="search"
                                className="pa-search-inp"
                                placeholder={t('Search shop, owner or phone...')}
                                aria-label={t('Search sellers')}
                                value={search}
                                onChange={(e) => setSearch(e.target.value)}
                            />
                        </form>
                    </div>

                    {visibleSellers.length === 0 ? (
                        <div className="pa-empty">{t('No sellers found')}</div>
                    ) : (
                        <>
                            <div className="pa-desk-only">
                                <div className="pa-table-wrap">
                                    <table className="pa-table">
                                        <thead>
                                            <tr>
                                                <th>{t('Seller (Shop)')}</th>
                                                <th>{t('Owner / Contact')}</th>
                                                <th>{t('Package')}</th>
                                                <th>{t('Points')}</th>
                                                <th>{t('Status')}</th>
                                                <th>{t('Paid to us')}</th>
                                                <th>{t('Orders / Value')}</th>
                                                <th style={{ textAlign: 'right' }}>{t('Actions')}</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            {visibleSellers.map((s) => (
                                                <tr key={s.id}>
                                                    <td>
                                                        <div style={{ fontWeight: 700 }}>{s.name}</div>
                                                        <div className="pa-muted">{t('Joined')} {s.joined || '—'}</div>
                                                    </td>
                                                    <td>
                                                        <div>{s.owner_name || '—'}</div>
                                                        <div className="pa-muted sn-num" dir="ltr">{s.phone || ''}</div>
                                                    </td>
                                                    <td>
                                                        {(s.token_pack || s.package || s.registration_package) ? (
                                                            <>
                                                                <div style={{ fontWeight: 700 }}>{s.token_pack || s.package || s.registration_package}</div>
                                                                <div className="pa-muted">
                                                                    {s.token_until ? `${t('until')} ${s.token_until}` : t('Starts on approval')}
                                                                </div>
                                                            </>
                                                        ) : '—'}
                                                    </td>
                                                    <td className="sn-num" style={{ fontWeight: 800 }}>
                                                        {toLocaleDigits(Number(s.token_balance || 0).toLocaleString('en-IN'))}
                                                    </td>
                                                    <td>
                                                        <div style={{ display: 'flex', flexDirection: 'column', alignItems: 'flex-start', gap: 4 }}>
                                                            {statusPill(s)}
                                                            {approvalPill(s)}
                                                        </div>
                                                    </td>
                                                    <td className="sn-num" style={{ fontWeight: 700 }}>{tk(s.paid_total)}</td>
                                                    <td className="sn-num">
                                                        <div style={{ fontWeight: 700 }}>{tk(s.revenue)}</div>
                                                        <div className="pa-muted">
                                                            {toLocaleDigits(s.orders)} {t('orders')} · {toLocaleDigits(s.customers)} {t('cust.')}
                                                        </div>
                                                    </td>
                                                    <td style={{ whiteSpace: 'nowrap', textAlign: 'right' }}>
                                                        <div style={{ display: 'inline-flex', gap: 6, alignItems: 'center' }}>
                                                            <Link className="sn-btn sn-btn-sm" href={`/admin/sellers/${s.id}`}>{t('View')}</Link>
                                                            {isPlatformAdmin && (
                                                                <button
                                                                    type="button"
                                                                    className="sn-btn sn-btn-sm"
                                                                    onClick={() => router.post(`/admin/sellers/${s.id}/view`, {}, { preserveState: false })}
                                                                >
                                                                    <Eye size={13} aria-hidden="true" style={{ marginRight: 4, verticalAlign: '-2px' }} />
                                                                    {t('View shop')}
                                                                </button>
                                                            )}
                                                        </div>
                                                    </td>
                                                </tr>
                                            ))}
                                        </tbody>
                                    </table>
                                </div>
                            </div>

                            <div className="pa-mob-only">
                                <div className="pa-mob-list">
                                    {visibleSellers.map((s) => {
                                        const bucket = classifySellerFilterBucket(s);
                                        return (
                                            <article
                                                key={s.id}
                                                className={`pa-mob-card ${bucket === 'pending' ? 'is-warn' : bucket === 'suspended' ? 'is-bad' : ''}`}
                                            >
                                                <div className="pa-mob-top">
                                                    <div style={{ minWidth: 0 }}>
                                                        <div style={{ fontWeight: 800, color: 'var(--ink)' }}>{s.name}</div>
                                                        <div className="pa-muted">{s.owner_name || '—'} · <span dir="ltr">{s.phone || ''}</span></div>
                                                    </div>
                                                    <div style={{ display: 'flex', flexDirection: 'column', alignItems: 'flex-end', gap: 4 }}>
                                                        {statusPill(s)}
                                                        {approvalPill(s)}
                                                    </div>
                                                </div>
                                                <div className="pa-mob-grid">
                                                    <div>
                                                        <div className="pa-mob-lbl">{t('Package')}</div>
                                                        <strong>{s.token_pack || s.package || s.registration_package || '—'}</strong>
                                                    </div>
                                                    <div>
                                                        <div className="pa-mob-lbl">{t('Points')}</div>
                                                        <strong className="sn-num">{toLocaleDigits(Number(s.token_balance || 0).toLocaleString('en-IN'))}</strong>
                                                    </div>
                                                    <div>
                                                        <div className="pa-mob-lbl">{t('Orders')}</div>
                                                        <strong className="sn-num">{toLocaleDigits(s.orders)}</strong>
                                                    </div>
                                                    <div>
                                                        <div className="pa-mob-lbl">{t('Joined')}</div>
                                                        <strong>{s.joined || '—'}</strong>
                                                    </div>
                                                </div>
                                                <div className="pa-mob-actions">
                                                    <Link className="sn-btn sn-btn-sm" href={`/admin/sellers/${s.id}`}>{t('View')}</Link>
                                                    {isPlatformAdmin && (
                                                        <button
                                                            type="button"
                                                            className="sn-btn sn-btn-sm pri"
                                                            onClick={() => router.post(`/admin/sellers/${s.id}/view`, {}, { preserveState: false })}
                                                        >
                                                            {t('View shop')}
                                                        </button>
                                                    )}
                                                </div>
                                            </article>
                                        );
                                    })}
                                </div>
                            </div>
                        </>
                    )}
                </section>
            </div>
        </AppLayout>
    );
}
