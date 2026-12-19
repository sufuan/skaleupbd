import { useMemo, useState } from 'react';
import { Head, Link, router } from '@inertiajs/react';
import { Bell, Clock, PackageCheck, Search } from 'lucide-react';
import AppLayout from '@/Layouts/AppLayout';
import { EmptyState, PageHeader } from '@/Components/UI/DesignSystem';
import { t } from '@/lib/i18n';
import { toLocaleDigits } from '@/lib/money';
import { CopyButton, StatusPill, fmt, fmtInt } from './ui';

export default function Preorders({
    orders = [],
    counts = {},
    tab = 'all',
    reasons = [],
    filters = {},
}) {
    const [activeTab, setActiveTab] = useState(tab || 'all');
    const [reason, setReason] = useState(filters.reason || '');
    const [code, setCode] = useState(filters.code || '');

    const apply = (overrides = {}) => {
        const params = {
            tab: overrides.tab !== undefined ? overrides.tab : activeTab,
            reason: overrides.reason !== undefined ? overrides.reason : reason,
            code: overrides.code !== undefined ? overrides.code : code,
        };
        const clean = {};
        for (const [k, v] of Object.entries(params)) {
            if (v && !(k === 'tab' && v === 'all')) clean[k] = v;
        }
        router.get('/orders/preorders', clean, { preserveState: true });
    };

    const notifyCustomer = (o) => {
        router.post(`/orders/preorders/${o.id}/notify`, {}, { preserveScroll: true });
    };

    const visibleOrders = useMemo(() => {
        const list = Array.isArray(orders) ? orders : [];
        return list.filter((o) => {
            if (activeTab === 'notified' && !o.notified) return false;
            if (activeTab === 'pending' && o.notified) return false;
            if (reason && o.reason !== reason) return false;
            const term = code.trim().toLowerCase();
            if (term) {
                const hay = [o.invoice, o.name, o.phone, o.items_text, o.reason].filter(Boolean).join(' ').toLowerCase();
                if (!hay.includes(term)) return false;
            }
            return true;
        });
    }, [orders, activeTab, reason, code]);

    return (
        <AppLayout title={t('Preorders')}>
            <Head title={t('Preorders')} />
            <div className="ord-pg">
                <PageHeader
                    title={t('Preorders')}
                    subtitle={t('Track out-of-stock or scheduled preorders and notify customers as soon as stock is ready')}
                    action={
                        <Link href="/orders/create" className="sn-btn sn-btn-pri">
                            {t('New Pre-Order')}
                        </Link>
                    }
                />

                {/* Tabs */}
                <div className="ord-tabs" role="tablist" aria-label={t('Preorder status')}>
                    {[
                        { key: 'all', label: 'All Preorders', cnt: counts.all ?? orders.length },
                        { key: 'pending', label: 'Pending Notify', cnt: counts.pending ?? 0 },
                        { key: 'notified', label: 'Notified', cnt: counts.notified ?? 0 },
                    ].map((tb) => {
                        const active = activeTab === tb.key;
                        return (
                            <button
                                key={tb.key}
                                type="button"
                                role="tab"
                                aria-selected={active}
                                className={`ord-tab ${active ? 'is-act' : ''}`}
                                onClick={() => {
                                    setActiveTab(tb.key);
                                    apply({ tab: tb.key });
                                }}
                            >
                                <span>{t(tb.label)}</span>
                                <span className="ord-tab-cnt sn-num">{fmtInt(tb.cnt)}</span>
                            </button>
                        );
                    })}
                </div>

                {/* Filter Bar */}
                <form
                    className="ord-toolbar"
                    onSubmit={(e) => {
                        e.preventDefault();
                        apply();
                    }}
                >
                    <div className="ord-toolbar-row">
                        <div className="ord-search-wrap">
                            <Search size={15} className="ord-search-ic" aria-hidden="true" />
                            <input
                                type="search"
                                className="sn-input ord-search-inp"
                                value={code}
                                onChange={(e) => setCode(e.target.value)}
                                placeholder={t('Search invoice, product, customer, phone...')}
                            />
                        </div>
                        <select
                            className="sn-select"
                            style={{ width: 'auto', minWidth: 180 }}
                            aria-label={t('Filter by reason')}
                            value={reason}
                            onChange={(e) => {
                                setReason(e.target.value);
                                apply({ reason: e.target.value });
                            }}
                        >
                            <option value="">{t('All reasons')}</option>
                            {(reasons || []).map((rs) => (
                                <option key={rs} value={rs}>{t(rs)}</option>
                            ))}
                        </select>
                        <button type="submit" className="sn-btn sn-btn-pri">
                            {t('Filter')}
                        </button>
                    </div>
                </form>

                {/* Preorders Table + Mobile Cards */}
                <div className="ord-table-card">
                    {visibleOrders.length === 0 ? (
                        <EmptyState
                            icon={Clock}
                            title={t('No preorders found')}
                            description={t('Preorders created for out-of-stock items or future delivery dates appear here.')}
                        />
                    ) : (
                        <>
                            <div className="ord-table-wrap">
                                <table className="ord-tbl">
                                    <thead>
                                        <tr>
                                            <th>{t('Invoice')}</th>
                                            <th>{t('Customer')}</th>
                                            <th>{t('Items')}</th>
                                            <th>{t('Reason')}</th>
                                            <th>{t('Notify Date')}</th>
                                            <th>{t('Status')}</th>
                                            <th style={{ textAlign: 'right' }}>{t('Amount')}</th>
                                            <th style={{ textAlign: 'right' }}>{t('Actions')}</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        {visibleOrders.map((o) => (
                                            <tr key={o.id}>
                                                <td>
                                                    <div className="ord-inv-row">
                                                        <Link href={`/orders/${o.id}`} className="ord-inv-link sn-mono">
                                                            {o.invoice}
                                                        </Link>
                                                        <CopyButton value={o.invoice} label={t('Copy invoice')} />
                                                    </div>
                                                </td>
                                                <td>
                                                    <div className="ord-cust">
                                                        <span className="ord-cust-name">{o.name}</span>
                                                        {o.phone && (
                                                            <div className="ord-cust-phone">
                                                                <span className="sn-mono">{toLocaleDigits(o.phone)}</span>
                                                                <CopyButton value={o.phone} label={t('Copy phone')} />
                                                            </div>
                                                        )}
                                                    </div>
                                                </td>
                                                <td>{o.items_text || '—'}</td>
                                                <td><span className="ord-chip">{t(o.reason || 'Pre-Order')}</span></td>
                                                <td className="ord-sub sn-num">{toLocaleDigits(o.notify_date || '—')}</td>
                                                <td>
                                                    <div style={{ display: 'flex', flexDirection: 'column', gap: 4, alignItems: 'flex-start' }}>
                                                        <StatusPill status={o.status} />
                                                        {o.notified ? (
                                                            <span className="ord-chip is-ok">
                                                                <PackageCheck size={11} aria-hidden="true" />
                                                                <span>{t('Notified')}</span>
                                                            </span>
                                                        ) : (
                                                            <span className="ord-chip is-warn">{t('Waiting')}</span>
                                                        )}
                                                    </div>
                                                </td>
                                                <td style={{ textAlign: 'right' }}>
                                                    <strong className="sn-num">{fmt(o.total)}</strong>
                                                </td>
                                                <td>
                                                    <div className="ord-acts">
                                                        <Link href={`/orders/${o.id}`} className="ord-act-btn is-pri">
                                                            {t('Open')}
                                                        </Link>
                                                        {!o.notified && (
                                                            <button
                                                                type="button"
                                                                className="ord-act-btn"
                                                                onClick={() => notifyCustomer(o)}
                                                            >
                                                                <Bell size={12} aria-hidden="true" />
                                                                <span>{t('Notify')}</span>
                                                            </button>
                                                        )}
                                                    </div>
                                                </td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </div>

                            <div className="ord-mobile-list">
                                {visibleOrders.map((o) => (
                                    <article key={o.id} className="ord-mcard">
                                        <div className="ord-mcard-top">
                                            <div className="ord-inv-row">
                                                <Link href={`/orders/${o.id}`} className="ord-inv-link sn-mono">
                                                    {o.invoice}
                                                </Link>
                                                <CopyButton value={o.invoice} label={t('Copy invoice')} />
                                            </div>
                                            <strong className="sn-num">{fmt(o.total)}</strong>
                                        </div>
                                        <div style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'center', gap: 8 }}>
                                            <div>
                                                <div className="ord-cust-name">{o.name}</div>
                                                <div className="ord-sub sn-mono">{toLocaleDigits(o.phone || '')}</div>
                                            </div>
                                            <StatusPill status={o.status} />
                                        </div>
                                        <div className="ord-sub" style={{ color: 'var(--ink)' }}>{o.items_text}</div>
                                        <div className="ord-mcard-foot">
                                            <span className="ord-chip">{t(o.reason || 'Pre-Order')}</span>
                                            <div className="ord-acts">
                                                <Link href={`/orders/${o.id}`} className="ord-act-btn is-pri">
                                                    {t('Open')}
                                                </Link>
                                                {!o.notified && (
                                                    <button type="button" className="ord-act-btn" onClick={() => notifyCustomer(o)}>
                                                        <Bell size={12} aria-hidden="true" />
                                                        <span>{t('Notify')}</span>
                                                    </button>
                                                )}
                                            </div>
                                        </div>
                                    </article>
                                ))}
                            </div>
                        </>
                    )}
                </div>
            </div>
        </AppLayout>
    );
}
