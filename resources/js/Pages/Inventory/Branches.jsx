import { useState } from 'react';
import { Head, router } from '@inertiajs/react';
import { ArrowLeftRight, Building2, MapPin, Phone, Plus, Warehouse, X } from 'lucide-react';
import AppLayout from '@/Layouts/AppLayout';
import { confirmDialog } from '@/lib/confirm';
import { EmptyState, PageHeader, StatCard, Tabs } from '@/Components/UI/DesignSystem';
import { fmtInt } from '@/Pages/Orders/ui';
import { t } from '@/lib/i18n';
import { toLocaleDigits } from '@/lib/money';

const TYPE_LABEL = { store: 'Retail Store', warehouse: 'Warehouse', central: 'Central' };

export default function Branches({
    branches = [],
    stats = {},
    branchStockEnabled = false,
    cartonsEnabled = false,
    transfers = [],
    products = [],
}) {
    const [tab, setTab] = useState('Branches');
    const [addOpen, setAddOpen] = useState(false);
    const [editFor, setEditFor] = useState(null);
    const branchName = (id) => branches.find((b) => String(b.id) === String(id))?.name || ('#' + id);
    const productName = (id) => products.find((p) => String(p.id) === String(id))?.name || ('#' + id);

    return (
        <AppLayout title={t('Branches')}>
            <Head title={t('Branches')} />
            <div className="dlv-page inv-page">
                <PageHeader
                    title={t('Branches')}
                    subtitle={t('Stores, central hubs, and warehouses that hold your stock')}
                    action={(
                        <button type="button" className="sn-btn sn-btn-pri" onClick={() => setAddOpen(true)}>
                            <Plus size={14} aria-hidden="true" />
                            <span>{t('Add Branch')}</span>
                        </button>
                    )}
                />

                <Tabs
                    items={[
                        { key: 'Branches', label: t('Branches'), count: branches.length },
                        { key: 'Stock Transfer', label: t('Stock Transfer'), count: transfers.length },
                    ]}
                    active={tab}
                    onChange={setTab}
                />

                {tab === 'Branches' && (
                    <div className="space-y-4">
                        <div className="dlv-kpi-grid">
                            <StatCard label={t('Branches')} value={fmtInt(stats.branches || 0)} tone="plum" />
                            <StatCard label={t('Stores')} value={fmtInt(stats.stores || 0)} tone="ok" />
                            <StatCard label={t('Warehouses')} value={fmtInt(stats.warehouses || 0)} tone="warn" />
                            <StatCard label={t('Central')} value={fmtInt(stats.central || 0)} tone="plum" />
                        </div>

                        <div className="sn-card p-4 flex flex-wrap items-center justify-between gap-3">
                            <div>
                                <div className="font-bold text-sm" style={{ color: 'var(--ink)' }}>{t('Set up Branch Stock')}</div>
                                <div className="text-xs" style={{ color: 'var(--mut)' }}>
                                    {t('When branch stock is on, every branch keeps its own stock count and transfers move stock between branches.')}
                                </div>
                            </div>
                            <button
                                type="button"
                                role="switch"
                                aria-checked={branchStockEnabled}
                                aria-label={t('Branch Stock')}
                                onClick={() => router.post('/inventory/branches/toggle-stock', {}, { preserveScroll: true })}
                                className={`inv-switch ${branchStockEnabled ? 'is-on' : ''}`}
                            >
                                <span className="inv-switch-knob" />
                            </button>
                        </div>

                        {branches.length === 0 ? (
                            <div className="sn-card p-6">
                                <EmptyState
                                    icon={Warehouse}
                                    title={t('No branches yet')}
                                    description={t('Add your first central warehouse or retail store to track multi-location stock.')}
                                    action={<button type="button" className="sn-btn sn-btn-pri" onClick={() => setAddOpen(true)}>{t('Add Branch')}</button>}
                                />
                            </div>
                        ) : (
                            <div className="grid gap-3 sm:grid-cols-2 xl:grid-cols-3">
                                {branches.map((b) => (
                                    <div key={b.id} className={`ord-mcard ${b.type === 'central' ? 'is-st-shipped' : b.type === 'store' ? 'is-st-delivered' : 'is-st-processing'}`}>
                                        <div className="ord-mcard-head">
                                            <div className="flex items-center gap-2 min-w-0">
                                                <Building2 size={16} style={{ color: 'var(--sn-acc)', flexShrink: 0 }} aria-hidden="true" />
                                                <div className="font-bold text-sm truncate">{b.name}</div>
                                            </div>
                                            <span className={`sn-badge ${b.type === 'central' ? 'info' : b.type === 'store' ? 'ok' : 'neutral'}`}>
                                                {t(TYPE_LABEL[b.type] || b.type)}
                                            </span>
                                        </div>
                                        <div className="ord-mcard-body">
                                            <div className="space-y-1 text-xs" style={{ color: 'var(--mut)' }}>
                                                <div className="flex items-center gap-1.5">
                                                    <MapPin size={12} aria-hidden="true" />
                                                    <span>{b.address || '—'}</span>
                                                </div>
                                                <div className="flex items-center gap-1.5">
                                                    <Phone size={12} aria-hidden="true" />
                                                    <span className="sn-num">{b.phone || '—'}</span>
                                                </div>
                                            </div>
                                            <div className="ord-mcard-grid">
                                                <div>
                                                    <div className="text-[11px]" style={{ color: 'var(--mut)' }}>{t('Products')}</div>
                                                    <b className="sn-num">{fmtInt(b.products_count || 0)}</b>
                                                </div>
                                                <div>
                                                    <div className="text-[11px]" style={{ color: 'var(--mut)' }}>{t('Total Qty')}</div>
                                                    <b className="sn-num">{fmtInt(b.total_qty || 0)}</b>
                                                </div>
                                            </div>
                                            {!b.is_active && <span className="sn-badge bad">{t('Inactive')}</span>}
                                        </div>
                                        <div className="ord-mcard-foot">
                                            <button type="button" className="sn-btn sm" onClick={() => setEditFor(b)}>{t('Edit')}</button>
                                            <button
                                                type="button"
                                                className="sn-btn sm"
                                                onClick={() => router.patch(`/inventory/branches/${b.id}`, { name: b.name, type: b.type, address: b.address, phone: b.phone, is_active: !b.is_active }, { preserveScroll: true })}
                                            >
                                                {b.is_active ? t('Deactivate') : t('Activate')}
                                            </button>
                                            {b.type !== 'central' && (
                                                <button
                                                    type="button"
                                                    className="sn-btn sm"
                                                    onClick={() => router.patch(`/inventory/branches/${b.id}`, { name: b.name, type: 'central', address: b.address, phone: b.phone, is_active: b.is_active }, { preserveScroll: true })}
                                                >
                                                    {t('Set as Central')}
                                                </button>
                                            )}
                                            <button
                                                type="button"
                                                className="sn-btn sm is-danger"
                                                onClick={async () => {
                                                    if (await confirmDialog(t('Delete this branch?'))) {
                                                        router.delete(`/inventory/branches/${b.id}`, { preserveScroll: true });
                                                    }
                                                }}
                                            >
                                                {t('Delete')}
                                            </button>
                                        </div>
                                    </div>
                                ))}
                            </div>
                        )}
                    </div>
                )}

                {tab === 'Stock Transfer' && (
                    <TransferForm
                        branches={branches}
                        products={products}
                        transfers={transfers}
                        branchName={branchName}
                        productName={productName}
                        cartonsEnabled={cartonsEnabled}
                    />
                )}
            </div>

            {addOpen && <BranchForm close={() => setAddOpen(false)} />}
            {editFor && <BranchForm branch={editFor} close={() => setEditFor(null)} />}
        </AppLayout>
    );
}

function BranchForm({ branch, close }) {
    const [form, setForm] = useState({
        name: branch?.name || '',
        type: branch?.type || 'store',
        address: branch?.address || '',
        phone: branch?.phone || '',
        is_active: branch?.is_active ?? true,
    });
    const set = (k, v) => setForm({ ...form, [k]: v });
    const save = () => {
        if (!form.name.trim()) return;
        if (branch) router.patch(`/inventory/branches/${branch.id}`, form, { preserveScroll: true, onSuccess: close });
        else router.post('/inventory/branches', form, { preserveScroll: true, onSuccess: close });
    };

    return (
        <div className="overlay" onClick={close}>
            <div className="modal sn-modal" style={{ maxWidth: 460, width: '92vw', padding: 0 }} onClick={(e) => e.stopPropagation()}>
                <div className="sn-modal-head">
                    <h3 className="sn-modal-title">{branch ? t('Edit Branch') : t('Add Branch')}</h3>
                    <button type="button" className="sn-icon-btn" onClick={close} aria-label={t('Close')}>
                        <X size={16} aria-hidden="true" />
                    </button>
                </div>
                <div className="sn-modal-body space-y-3">
                    <div className="inv-field">
                        <label className="inv-label">{t('Branch name')}</label>
                        <input className="sn-input" placeholder={t('Branch name')} value={form.name} onChange={(e) => set('name', e.target.value)} />
                    </div>
                    <div className="inv-field">
                        <label className="inv-label">{t('Type')}</label>
                        <select className="sn-select" value={form.type} onChange={(e) => set('type', e.target.value)}>
                            <option value="store">{t('Retail Store')}</option>
                            <option value="warehouse">{t('Warehouse')}</option>
                            <option value="central">{t('Central')}</option>
                        </select>
                    </div>
                    <div className="inv-field">
                        <label className="inv-label">{t('Address')}</label>
                        <input className="sn-input" placeholder={t('Address')} value={form.address} onChange={(e) => set('address', e.target.value)} />
                    </div>
                    <div className="inv-field">
                        <label className="inv-label">{t('Phone')}</label>
                        <input className="sn-input" placeholder={t('Phone')} value={form.phone} onChange={(e) => set('phone', e.target.value)} />
                    </div>
                </div>
                <div className="sn-modal-foot">
                    <button type="button" className="sn-btn" onClick={close}>{t('Cancel')}</button>
                    <button type="button" className="sn-btn sn-btn-pri" disabled={!form.name.trim()} onClick={save}>{t('Save')}</button>
                </div>
            </div>
        </div>
    );
}

function TransferForm({ branches, products, transfers, branchName, productName, cartonsEnabled }) {
    const [form, setForm] = useState({ from_branch_id: '', to_branch_id: '', product_id: '', qty: '', cartons: '', note: '' });
    const set = (k, v) => setForm({ ...form, [k]: v });
    const create = () => {
        if (!form.from_branch_id || !form.to_branch_id || !form.product_id || !form.qty) return;
        router.post('/inventory/transfers', form, {
            preserveScroll: true,
            onSuccess: () => setForm({ from_branch_id: '', to_branch_id: '', product_id: '', qty: '', cartons: '', note: '' }),
        });
    };

    return (
        <div className="space-y-5">
            <div className="sn-card p-4 space-y-3">
                <div className="flex items-center gap-2 font-bold text-sm">
                    <ArrowLeftRight size={15} style={{ color: 'var(--sn-acc)' }} aria-hidden="true" />
                    <span>{t('Stock Transfer')}</span>
                </div>
                <div className="grid gap-3 sm:grid-cols-2">
                    <div className="inv-field">
                        <label className="inv-label">{t('From Branch')}</label>
                        <select className="sn-select" value={form.from_branch_id} onChange={(e) => set('from_branch_id', e.target.value)}>
                            <option value="">{t('Select')}</option>
                            {branches.map((b) => <option key={b.id} value={b.id}>{b.name}</option>)}
                        </select>
                    </div>
                    <div className="inv-field">
                        <label className="inv-label">{t('To Branch')}</label>
                        <select className="sn-select" value={form.to_branch_id} onChange={(e) => set('to_branch_id', e.target.value)}>
                            <option value="">{t('Select')}</option>
                            {branches.map((b) => <option key={b.id} value={b.id}>{b.name}</option>)}
                        </select>
                    </div>
                    <div className="inv-field">
                        <label className="inv-label">{t('Product')}</label>
                        <select className="sn-select" value={form.product_id} onChange={(e) => set('product_id', e.target.value)}>
                            <option value="">{t('Select')}</option>
                            {products.map((p) => <option key={p.id} value={p.id}>{p.name} - {p.sku}</option>)}
                        </select>
                    </div>
                    <div className="inv-field">
                        <label className="inv-label">{t('Quantity')}</label>
                        <input className="sn-input sn-num" type="number" min="1" placeholder="0" value={form.qty} onChange={(e) => set('qty', e.target.value)} />
                    </div>
                    {cartonsEnabled && (
                        <div className="inv-field">
                            <label className="inv-label">{t('Cartons')}</label>
                            <input className="sn-input sn-num" type="number" min="0" placeholder="0" value={form.cartons} onChange={(e) => set('cartons', e.target.value)} />
                        </div>
                    )}
                </div>
                <input className="sn-input" placeholder={t('Note')} value={form.note} onChange={(e) => set('note', e.target.value)} />
                <div>
                    <button type="button" className="sn-btn sn-btn-pri" onClick={create}>{t('Create Transfer')}</button>
                </div>
            </div>

            <div className="space-y-3">
                <h2 style={{ margin: 0, fontSize: 16, fontWeight: 800 }}>{t('Recent Transfers')}</h2>
                {transfers.length === 0 ? (
                    <div className="sn-card p-6">
                        <EmptyState icon={ArrowLeftRight} title={t('No transfers yet')} description={t('Stock transfers between your branches will appear here.')} />
                    </div>
                ) : (
                    <>
                        <div className="ord-desk-wrap sn-card p-0 overflow-hidden">
                            <div className="sn-table-wrap">
                                <table className="sn-table">
                                    <thead>
                                        <tr>
                                            <th>{t('Date')}</th>
                                            <th>{t('From')}</th>
                                            <th>{t('To')}</th>
                                            <th>{t('Items')}</th>
                                            <th>{t('Status')}</th>
                                            <th>{t('Actions')}</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        {transfers.map((tr) => (
                                            <tr key={tr.id}>
                                                <td className="text-xs">{tr.created_at}</td>
                                                <td className="font-semibold">{branchName(tr.from_branch_id)}</td>
                                                <td className="font-semibold">{branchName(tr.to_branch_id)}</td>
                                                <td>
                                                    <b>{productName(tr.product_id)}</b> × <span className="sn-num">{toLocaleDigits(tr.qty)}</span>
                                                    {tr.cartons ? ` · ${toLocaleDigits(tr.cartons)} ${t('cartons')}` : ''}
                                                </td>
                                                <td>
                                                    <span className={`sn-badge ${tr.status === 'received' ? 'ok' : tr.status === 'cancelled' ? 'bad' : 'warn'}`}>
                                                        {t(tr.status === 'sent' ? 'Sent' : tr.status === 'received' ? 'Received' : tr.status === 'cancelled' ? 'Cancelled' : 'Pending')}
                                                    </span>
                                                </td>
                                                <td>
                                                    {tr.status === 'sent' && (
                                                        <div className="flex gap-2">
                                                            <button type="button" className="sn-btn sm pri" onClick={() => router.patch(`/inventory/transfers/${tr.id}`, { status: 'received' }, { preserveScroll: true })}>
                                                                {t('Mark Received')}
                                                            </button>
                                                            <button type="button" className="sn-btn sm is-danger" onClick={() => router.patch(`/inventory/transfers/${tr.id}`, { status: 'cancelled' }, { preserveScroll: true })}>
                                                                {t('Cancel')}
                                                            </button>
                                                        </div>
                                                    )}
                                                </td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </div>
                        </div>

                        <div className="ord-mobile-list">
                            {transfers.map((tr) => (
                                <div key={tr.id} className={`ord-mcard ${tr.status === 'received' ? 'is-st-delivered' : tr.status === 'cancelled' ? 'is-st-cancelled' : 'is-st-pending'}`}>
                                    <div className="ord-mcard-head">
                                        <div>
                                            <div className="font-bold text-sm">{productName(tr.product_id)}</div>
                                            <div className="text-xs" style={{ color: 'var(--mut)' }}>{tr.created_at}</div>
                                        </div>
                                        <span className={`sn-badge ${tr.status === 'received' ? 'ok' : tr.status === 'cancelled' ? 'bad' : 'warn'}`}>
                                            {t(tr.status === 'sent' ? 'Sent' : tr.status === 'received' ? 'Received' : tr.status === 'cancelled' ? 'Cancelled' : 'Pending')}
                                        </span>
                                    </div>
                                    <div className="ord-mcard-body">
                                        <div className="ord-mcard-grid">
                                            <div>
                                                <div className="text-[11px]" style={{ color: 'var(--mut)' }}>{t('From')}</div>
                                                <b className="text-xs">{branchName(tr.from_branch_id)}</b>
                                            </div>
                                            <div>
                                                <div className="text-[11px]" style={{ color: 'var(--mut)' }}>{t('To')}</div>
                                                <b className="text-xs">{branchName(tr.to_branch_id)}</b>
                                            </div>
                                        </div>
                                        <div className="text-xs">{t('Quantity')}: <b className="sn-num">{toLocaleDigits(tr.qty)}</b></div>
                                    </div>
                                    {tr.status === 'sent' && (
                                        <div className="ord-mcard-foot">
                                            <button type="button" className="sn-btn sm pri" onClick={() => router.patch(`/inventory/transfers/${tr.id}`, { status: 'received' }, { preserveScroll: true })}>
                                                {t('Mark Received')}
                                            </button>
                                            <button type="button" className="sn-btn sm is-danger" onClick={() => router.patch(`/inventory/transfers/${tr.id}`, { status: 'cancelled' }, { preserveScroll: true })}>
                                                {t('Cancel')}
                                            </button>
                                        </div>
                                    )}
                                </div>
                            ))}
                        </div>
                    </>
                )}
            </div>
        </div>
    );
}
