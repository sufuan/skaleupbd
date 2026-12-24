import { Head, Link, router } from '@inertiajs/react';
import { useState } from 'react';
import { Plus, Receipt, Search, Zap } from 'lucide-react';
import AppLayout from '@/Layouts/AppLayout';
import ModuleSettingsShortcut from '@/Components/ModuleSettingsShortcut';
import { confirmDialog } from '@/lib/confirm';
import { EmptyState, Tabs } from '@/Components/UI/DesignSystem';
import { PageHead, PayModal, dhakaToday, fmt, fmtDate } from './shared';
import { t } from '@/lib/i18n';
import { toLocaleDigits } from '@/lib/money';

export default function Index({
    tab = 'all',
    q = '',
    counts = {},
    rows = [],
    lineRows = [],
    pager = { page: 1, pages: 1 },
    accounts = [],
}) {
    const [search, setSearch] = useState(q || '');
    const [payFor, setPayFor] = useState(null);
    const go = (patch) => router.get('/purchases', { tab, q: q || undefined, ...patch }, { preserveState: true, replace: true });

    const TABS = [
        { key: 'all', label: t('All'), count: counts.all || 0 },
        { key: 'receive', label: t('To receive'), count: counts.receive || 0 },
        { key: 'pay', label: `${t('To pay')} (${fmt(counts.payDue || 0)})`, count: counts.pay || 0 },
        { key: 'quick', label: t('Quick Stock'), count: counts.quick || 0 },
    ];

    const del = async (row) => {
        if (await confirmDialog(t('Delete this purchase?'))) {
            router.delete(`/purchases/${row.id}`, { preserveScroll: true });
        }
    };

    return (
        <AppLayout>
            <Head title={t('Purchase List')} />
            <div className="dlv-page pur-page">
                <PageHead
                    title={t('Purchase List')}
                    subtitle={t('Track purchase bills, partial deliveries, supplier dues, and quick stock additions')}
                >
                    <ModuleSettingsShortcut href="/settings?group=calls" label="Voucher Settings" className="sn-btn" />
                    <Link href="/purchases/quick" className="sn-btn">
                        <Zap size={14} aria-hidden="true" />
                        <span>{t('Quick Stock')}</span>
                    </Link>
                    <Link href="/purchases/create" className="sn-btn sn-btn-pri">
                        <Plus size={14} aria-hidden="true" />
                        <span>{t('New Purchase')}</span>
                    </Link>
                </PageHead>

                <Tabs
                    items={TABS}
                    active={tab}
                    onChange={(k) => go({ tab: k, page: undefined })}
                />

                <div className="ord-toolbar">
                    <form className="flex flex-wrap items-center gap-2 flex-1" onSubmit={(e) => { e.preventDefault(); go({ q: search || undefined, page: undefined }); }}>
                        <div className="ord-search-wrap">
                            <Search size={15} className="ord-search-ic" aria-hidden="true" />
                            <input
                                className="sn-input ord-search-inp"
                                placeholder={t('Search supplier, product or SKU')}
                                aria-label={t('Search purchases')}
                                value={search}
                                onChange={(e) => setSearch(e.target.value)}
                            />
                        </div>
                        <button type="submit" className="sn-btn">{t('Filter')}</button>
                    </form>
                </div>

                {tab === 'receive' ? (
                    lineRows.length === 0 ? (
                        <div className="sn-card p-6">
                            <EmptyState icon={Receipt} title={t('Nothing waiting to be received.')} description={t('All ordered stock lines have been received into inventory.')} />
                        </div>
                    ) : (
                        <>
                            <div className="ord-desk-wrap sn-card p-0 overflow-hidden">
                                <div className="sn-table-wrap">
                                    <table className="sn-table">
                                        <thead>
                                            <tr>
                                                <th>{t('Ordered on')}</th>
                                                <th>{t('Supplier')}</th>
                                                <th>{t('Items')}</th>
                                                <th>{t('Ordered')}</th>
                                                <th>{t('Received')}</th>
                                                <th>{t('Damaged / missing')}</th>
                                                <th>{t('Left')}</th>
                                                <th>{t('Status')}</th>
                                                <th>{t('Actions')}</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            {lineRows.map((r) => (
                                                <tr key={r.item_id}>
                                                    <td>
                                                        <div className="font-medium">{fmtDate(r.ordered_on)}</div>
                                                        <div className="text-xs" style={{ color: 'var(--mut)' }}>
                                                            {t('Waiting')} {toLocaleDigits(r.waiting_days)} {r.waiting_days === 1 ? t('day') : t('days')}
                                                        </div>
                                                    </td>
                                                    <td className="font-bold">{r.quick ? t('Quick Stock Increase') : r.supplier}</td>
                                                    <td className="font-medium">{r.product}</td>
                                                    <td className="sn-num">{toLocaleDigits(r.ordered)}</td>
                                                    <td className="sn-num">{toLocaleDigits(r.received)}</td>
                                                    <td className="sn-num" style={{ color: r.damaged > 0 ? 'var(--bad)' : 'var(--mut)' }}>{toLocaleDigits(r.damaged)}</td>
                                                    <td className="sn-num font-extrabold" style={{ color: 'var(--sn-acc)' }}>{toLocaleDigits(r.left)}</td>
                                                    <td><span className="sn-badge warn">{t(r.status)}</span></td>
                                                    <td>
                                                        <Link href={`/purchases/${r.purchase_id}/receive`} className="sn-btn sm pri">{t('Receive')}</Link>
                                                    </td>
                                                </tr>
                                            ))}
                                        </tbody>
                                    </table>
                                </div>
                            </div>

                            <div className="ord-mobile-list">
                                {lineRows.map((r) => (
                                    <div key={r.item_id} className="ord-mcard is-st-pending">
                                        <div className="ord-mcard-head">
                                            <div>
                                                <div className="font-bold text-sm">{r.product}</div>
                                                <div className="text-xs" style={{ color: 'var(--mut)' }}>{r.quick ? t('Quick Stock Increase') : r.supplier}</div>
                                            </div>
                                            <span className="sn-badge warn">{t(r.status)}</span>
                                        </div>
                                        <div className="ord-mcard-body">
                                            <div className="ord-mcard-grid">
                                                <div><div className="text-[11px]" style={{ color: 'var(--mut)' }}>{t('Ordered')}</div><b className="sn-num">{toLocaleDigits(r.ordered)}</b></div>
                                                <div><div className="text-[11px]" style={{ color: 'var(--mut)' }}>{t('Left')}</div><b className="sn-num" style={{ color: 'var(--sn-acc)' }}>{toLocaleDigits(r.left)}</b></div>
                                            </div>
                                        </div>
                                        <div className="ord-mcard-foot">
                                            <span className="text-xs" style={{ color: 'var(--mut)' }}>{fmtDate(r.ordered_on)}</span>
                                            <Link href={`/purchases/${r.purchase_id}/receive`} className="sn-btn sm pri">{t('Receive')}</Link>
                                        </div>
                                    </div>
                                ))}
                            </div>
                        </>
                    )
                ) : rows.length === 0 ? (
                    <div className="sn-card p-6">
                        <EmptyState
                            icon={Receipt}
                            title={t('No purchases found.')}
                            description={t('Create a supplier purchase bill or quick stock entry to start tracking costs.')}
                            action={<Link href="/purchases/create" className="sn-btn sn-btn-pri">{t('New Purchase')}</Link>}
                        />
                    </div>
                ) : (
                    <>
                        <div className="ord-desk-wrap sn-card p-0 overflow-hidden">
                            <div className="sn-table-wrap">
                                <table className="sn-table">
                                    <thead>
                                        <tr>
                                            <th>{t('Date')}</th>
                                            <th>{t('Supplier')}</th>
                                            <th>{t('Items')}</th>
                                            <th>{t('Amount')}</th>
                                            <th>{t('Due')}</th>
                                            <th>{t('Status')}</th>
                                            <th>{t('Actions')}</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        {rows.map((r) => (
                                            <tr key={r.id} className={r.due > 0 ? 'inv-row-low' : ''}>
                                                <td className="text-xs">{fmtDate(r.date)}</td>
                                                <td>
                                                    {r.kind === 'quick' ? (
                                                        <>
                                                            <div className="font-bold">{t('Quick Stock Increase')}</div>
                                                            <div className="text-xs" style={{ color: 'var(--mut)' }}>{t('No supplier bill')}</div>
                                                        </>
                                                    ) : (
                                                        <>
                                                            <div className="font-bold">{r.supplier?.name}</div>
                                                            {r.supplier?.phone && <div className="sn-num text-xs" style={{ color: 'var(--mut)' }}>{r.supplier.phone}</div>}
                                                        </>
                                                    )}
                                                </td>
                                                <td className="text-xs max-w-[260px]">{r.items}</td>
                                                <td className="sn-num font-bold">{fmt(r.amount)}</td>
                                                <td>
                                                    {r.kind === 'quick' || r.due <= 0 ? (
                                                        <span className="sn-badge ok">{t('Paid')}</span>
                                                    ) : (
                                                        <span className="sn-num font-extrabold" style={{ color: 'var(--bad)' }}>{fmt(r.due)}</span>
                                                    )}
                                                </td>
                                                <td>
                                                    <span className={`sn-badge ${r.status === 'Received' ? 'ok' : 'warn'}`}>{t(r.status)}</span>
                                                </td>
                                                <td>
                                                    <div className="flex flex-wrap gap-1.5">
                                                        <Link href={`/purchases/${r.id}`} className="sn-btn sm">{t('View')}</Link>
                                                        {r.can_receive && <Link href={`/purchases/${r.id}/receive`} className="sn-btn sm pri">{t('Receive')}</Link>}
                                                        {r.can_pay && <button type="button" className="sn-btn sm" onClick={() => setPayFor(r)}>{t('Pay')}</button>}
                                                        {r.can_delete && <button type="button" className="sn-btn sm is-danger" onClick={() => del(r)}>{t('Delete')}</button>}
                                                    </div>
                                                </td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </div>
                        </div>

                        <div className="ord-mobile-list">
                            {rows.map((r) => (
                                <div key={r.id} className={`ord-mcard ${r.due > 0 ? 'is-st-pending' : 'is-st-delivered'}`}>
                                    <div className="ord-mcard-head">
                                        <div>
                                            <div className="font-bold text-sm">
                                                {r.kind === 'quick' ? t('Quick Stock Increase') : r.supplier?.name}
                                            </div>
                                            <div className="text-xs" style={{ color: 'var(--mut)' }}>{fmtDate(r.date)}</div>
                                        </div>
                                        <span className={`sn-badge ${r.status === 'Received' ? 'ok' : 'warn'}`}>{t(r.status)}</span>
                                    </div>
                                    <div className="ord-mcard-body">
                                        <div className="text-xs">{r.items}</div>
                                        <div className="ord-mcard-grid">
                                            <div>
                                                <div className="text-[11px]" style={{ color: 'var(--mut)' }}>{t('Amount')}</div>
                                                <b className="sn-num">{fmt(r.amount)}</b>
                                            </div>
                                            <div>
                                                <div className="text-[11px]" style={{ color: 'var(--mut)' }}>{t('Due')}</div>
                                                {r.kind === 'quick' || r.due <= 0 ? (
                                                    <b className="text-xs" style={{ color: 'var(--ok)' }}>{t('Paid')}</b>
                                                ) : (
                                                    <b className="sn-num" style={{ color: 'var(--bad)' }}>{fmt(r.due)}</b>
                                                )}
                                            </div>
                                        </div>
                                    </div>
                                    <div className="ord-mcard-foot">
                                        <Link href={`/purchases/${r.id}`} className="sn-btn sm">{t('View')}</Link>
                                        <div className="flex gap-1.5">
                                            {r.can_receive && <Link href={`/purchases/${r.id}/receive`} className="sn-btn sm pri">{t('Receive')}</Link>}
                                            {r.can_pay && <button type="button" className="sn-btn sm" onClick={() => setPayFor(r)}>{t('Pay')}</button>}
                                        </div>
                                    </div>
                                </div>
                            ))}
                        </div>
                    </>
                )}

                {pager && pager.pages > 1 && (
                    <div className="flex items-center justify-between text-sm">
                        <span className="sn-num" style={{ color: 'var(--mut)' }}>
                            {t('Page')} {toLocaleDigits(pager.page)} {t('of')} {toLocaleDigits(pager.pages)}
                        </span>
                        <div className="flex gap-2">
                            {pager.page > 1 && <button type="button" className="sn-btn sm" onClick={() => go({ page: pager.page - 1 })}>{t('Prev')}</button>}
                            {pager.page < pager.pages && <button type="button" className="sn-btn sm" onClick={() => go({ page: pager.page + 1 })}>{t('Next')}</button>}
                        </div>
                    </div>
                )}

                {payFor && (
                    <PayModal
                        title={`${t('Pay')} - ${payFor.supplier?.name || ''}`}
                        due={payFor.due}
                        accounts={accounts}
                        today={dhakaToday()}
                        action={`/purchases/${payFor.id}/pay`}
                        onClose={() => setPayFor(null)}
                    />
                )}
            </div>
        </AppLayout>
    );
}
