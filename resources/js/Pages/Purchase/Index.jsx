import { Head, Link, router } from '@inertiajs/react';
import { useState } from 'react';
import { Plus, Printer, Receipt, Search, Zap } from 'lucide-react';
import AppLayout from '@/Layouts/AppLayout';
import ModuleSettingsShortcut from '@/Components/ModuleSettingsShortcut';
import { confirmDialog } from '@/lib/confirm';
import { EmptyState } from '@/Components/UI/DesignSystem';
import { PageHead, PayModal, PaymentStatusPill, dhakaToday, fmt, fmtDate } from './shared';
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
        { key: 'all', label: t('All Bills'), count: counts.all || 0 },
        { key: 'receive', label: t('To Receive'), count: counts.receive || 0 },
        { key: 'pay', label: `${t('Unpaid / Due')} (${fmt(counts.payDue || 0)})`, count: counts.pay || 0 },
        { key: 'quick', label: t('Quick Stock'), count: counts.quick || 0 },
    ];

    const del = async (row) => {
        if (await confirmDialog(t('Delete this purchase?'))) {
            router.delete(`/purchases/${row.id}`, { preserveScroll: true });
        }
    };

    return (
        <AppLayout title={t('Purchase List')}>
            <Head title={t('Purchase List')} />
            <div className="pur-sh-page">
                <PageHead
                    title={t('Purchases')}
                    subtitle={t('Track supplier bills, payment status, stock receipts, and printable purchase invoices')}
                >
                    <ModuleSettingsShortcut href="/settings?group=calls&tab=templates" label="Voucher Template" className="sn-btn" />
                    <Link href="/purchases/quick" className="sn-btn">
                        <Zap size={14} aria-hidden="true" />
                        <span>{t('Quick Stock')}</span>
                    </Link>
                    <Link href="/purchases/create" className="sn-btn sn-btn-pri">
                        <Plus size={14} aria-hidden="true" />
                        <span>{t('New Purchase')}</span>
                    </Link>
                </PageHead>

                <div className="flex flex-wrap items-center justify-between gap-3">
                    <div className="pur-sh-tabs" role="tablist" aria-label={t('Purchase views')}>
                        {TABS.map((item) => (
                            <button
                                key={item.key}
                                type="button"
                                role="tab"
                                aria-selected={tab === item.key}
                                className={`pur-sh-tab ${tab === item.key ? 'is-act' : ''}`}
                                onClick={() => go({ tab: item.key, page: undefined })}
                            >
                                <span>{item.label}</span>
                                <span className="pur-sh-tab-cnt sn-num">{toLocaleDigits(item.count)}</span>
                            </button>
                        ))}
                    </div>

                    <form
                        className="flex items-center gap-2"
                        style={{ minWidth: 260, flex: '0 1 360px' }}
                        onSubmit={(e) => { e.preventDefault(); go({ q: search || undefined, page: undefined }); }}
                    >
                        <div className="pur-sh-search-box">
                            <Search size={14} className="pur-sh-search-ic" aria-hidden="true" />
                            <input
                                className="pur-sh-search-inp"
                                placeholder={t('Search supplier, product, or SKU...')}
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
                        <div className="pur-sh-card p-8">
                            <EmptyState icon={Receipt} title={t('Nothing waiting to be received.')} description={t('All ordered stock lines have been received into inventory.')} />
                        </div>
                    ) : (
                        <>
                            <div className="ord-desk-wrap pur-sh-card">
                                <div className="sn-table-wrap">
                                    <table className="sn-table">
                                        <thead>
                                            <tr>
                                                <th>{t('Ordered On')}</th>
                                                <th>{t('Supplier')}</th>
                                                <th>{t('Item')}</th>
                                                <th>{t('Ordered')}</th>
                                                <th>{t('Received')}</th>
                                                <th>{t('Damaged')}</th>
                                                <th>{t('Left')}</th>
                                                <th>{t('Status')}</th>
                                                <th>{t('Actions')}</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            {lineRows.map((r) => (
                                                <tr key={r.item_id}>
                                                    <td>
                                                        <div className="font-medium text-xs">{fmtDate(r.ordered_on)}</div>
                                                        <div className="text-[11px]" style={{ color: 'var(--mut)' }}>
                                                            {t('Waiting')} {toLocaleDigits(r.waiting_days)} {r.waiting_days === 1 ? t('day') : t('days')}
                                                        </div>
                                                    </td>
                                                    <td className="font-semibold text-[13px]">{r.quick ? t('Quick Stock Increase') : r.supplier}</td>
                                                    <td className="text-[13px]">{r.product}</td>
                                                    <td className="sn-num">{toLocaleDigits(r.ordered)}</td>
                                                    <td className="sn-num">{toLocaleDigits(r.received)}</td>
                                                    <td className="sn-num" style={{ color: r.damaged > 0 ? '#be123c' : 'var(--mut)' }}>{toLocaleDigits(r.damaged)}</td>
                                                    <td className="sn-num font-bold" style={{ color: '#411550' }}>{toLocaleDigits(r.left)}</td>
                                                    <td><span className="pur-sh-pill is-partial">{t(r.status)}</span></td>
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
                                    <div key={r.item_id} className="pur-sh-card p-3.5 space-y-2.5">
                                        <div className="flex items-start justify-between gap-2">
                                            <div>
                                                <div className="font-semibold text-sm">{r.product}</div>
                                                <div className="text-xs" style={{ color: 'var(--mut)' }}>{r.quick ? t('Quick Stock Increase') : r.supplier}</div>
                                            </div>
                                            <span className="pur-sh-pill is-partial">{t(r.status)}</span>
                                        </div>
                                        <div className="flex items-center justify-between text-xs pt-2 border-t" style={{ borderColor: 'var(--line)' }}>
                                            <span className="sn-num">{t('Left')}: <b>{toLocaleDigits(r.left)}</b> / {toLocaleDigits(r.ordered)}</span>
                                            <Link href={`/purchases/${r.purchase_id}/receive`} className="sn-btn sm pri">{t('Receive')}</Link>
                                        </div>
                                    </div>
                                ))}
                            </div>
                        </>
                    )
                ) : rows.length === 0 ? (
                    <div className="pur-sh-card p-8">
                        <EmptyState
                            icon={Receipt}
                            title={t('No purchases found.')}
                            description={t('Create a supplier purchase bill or quick stock entry to start tracking costs.')}
                            action={<Link href="/purchases/create" className="sn-btn sn-btn-pri">{t('New Purchase')}</Link>}
                        />
                    </div>
                ) : (
                    <>
                        <div className="ord-desk-wrap pur-sh-card">
                            <div className="sn-table-wrap">
                                <table className="sn-table">
                                    <thead>
                                        <tr>
                                            <th>{t('Date')}</th>
                                            <th>{t('Supplier')}</th>
                                            <th>{t('Items')}</th>
                                            <th>{t('Bill Total')}</th>
                                            <th>{t('Payment')}</th>
                                            <th>{t('Stock Status')}</th>
                                            <th>{t('Actions')}</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        {rows.map((r) => {
                                            const total = Number(r.amount) || 0;
                                            const due = r.kind === 'quick' ? 0 : Math.max(0, Number(r.due) || 0);
                                            const paid = Math.max(0, total - due);
                                            return (
                                                <tr key={r.id}>
                                                    <td className="text-xs sn-num">{fmtDate(r.date)}</td>
                                                    <td>
                                                        {r.kind === 'quick' ? (
                                                            <>
                                                                <div className="font-semibold text-[13px]">{t('Quick Stock Increase')}</div>
                                                                <div className="text-[11px]" style={{ color: 'var(--mut)' }}>{t('No supplier bill')}</div>
                                                            </>
                                                        ) : (
                                                            <>
                                                                <div className="font-semibold text-[13px]">{r.supplier?.name}</div>
                                                                {r.supplier?.phone && <div className="sn-num text-[11px]" style={{ color: 'var(--mut)' }}>{r.supplier.phone}</div>}
                                                            </>
                                                        )}
                                                    </td>
                                                    <td className="text-xs max-w-[260px]" style={{ color: 'var(--mut)' }}>{r.items}</td>
                                                    <td className="sn-num font-bold text-[13px]">{fmt(total)}</td>
                                                    <td>
                                                        <div className="space-y-1">
                                                            <PaymentStatusPill total={total} paid={paid} due={due} />
                                                            {due > 0 && (
                                                                <div className="text-[11px] sn-num font-semibold" style={{ color: '#be123c' }}>
                                                                    {t('Due')}: {fmt(due)}
                                                                </div>
                                                            )}
                                                        </div>
                                                    </td>
                                                    <td>
                                                        <span className={`pur-sh-pill ${r.status === 'Received' ? 'is-full' : 'is-partial'}`}>
                                                            {t(r.status)}
                                                        </span>
                                                    </td>
                                                    <td>
                                                        <div className="flex flex-wrap items-center gap-1.5">
                                                            <Link href={`/purchases/${r.id}`} className="sn-btn sm">{t('View')}</Link>
                                                            <Link href={`/purchases/${r.id}/voucher`} className="sn-btn sm" title={t('Purchase Invoice')}>
                                                                <Printer size={12} aria-hidden="true" />
                                                            </Link>
                                                            {r.can_receive && <Link href={`/purchases/${r.id}/receive`} className="sn-btn sm pri">{t('Receive')}</Link>}
                                                            {r.can_pay && <button type="button" className="sn-btn sm" onClick={() => setPayFor(r)}>{t('Pay')}</button>}
                                                            {r.can_delete && <button type="button" className="sn-btn sm is-danger" onClick={() => del(r)}>{t('Delete')}</button>}
                                                        </div>
                                                    </td>
                                                </tr>
                                            );
                                        })}
                                    </tbody>
                                </table>
                            </div>
                        </div>

                        <div className="ord-mobile-list">
                            {rows.map((r) => {
                                const total = Number(r.amount) || 0;
                                const due = r.kind === 'quick' ? 0 : Math.max(0, Number(r.due) || 0);
                                const paid = Math.max(0, total - due);
                                return (
                                    <div key={r.id} className="pur-sh-card p-3.5 space-y-2.5">
                                        <div className="flex items-start justify-between gap-2">
                                            <div>
                                                <div className="font-semibold text-sm">
                                                    {r.kind === 'quick' ? t('Quick Stock Increase') : r.supplier?.name}
                                                </div>
                                                <div className="text-xs" style={{ color: 'var(--mut)' }}>{fmtDate(r.date)}</div>
                                            </div>
                                            <PaymentStatusPill total={total} paid={paid} due={due} />
                                        </div>
                                        <div className="text-xs" style={{ color: 'var(--mut)' }}>{r.items}</div>
                                        <div className="flex items-center justify-between text-xs pt-2 border-t" style={{ borderColor: 'var(--line)' }}>
                                            <div className="sn-num">
                                                <b>{fmt(total)}</b>
                                                {due > 0 && <span style={{ color: '#be123c' }}> · {t('Due')}: {fmt(due)}</span>}
                                            </div>
                                            <div className="flex gap-1.5">
                                                <Link href={`/purchases/${r.id}/voucher`} className="sn-btn sm"><Printer size={12} /></Link>
                                                <Link href={`/purchases/${r.id}`} className="sn-btn sm">{t('View')}</Link>
                                                {r.can_pay && <button type="button" className="sn-btn sm pri" onClick={() => setPayFor(r)}>{t('Pay')}</button>}
                                            </div>
                                        </div>
                                    </div>
                                );
                            })}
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
