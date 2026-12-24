import { useState } from 'react';
import { Head, router } from '@inertiajs/react';
import { Plus, Search, ShieldCheck, X } from 'lucide-react';
import AppLayout from '@/Layouts/AppLayout';
import { EmptyState, PageHeader, StatCard, Tabs } from '@/Components/UI/DesignSystem';
import { CopyButton, fmtInt } from '@/Pages/Orders/ui';
import { t } from '@/lib/i18n';
import { toLocaleDigits } from '@/lib/money';

const FLOW = ['received', 'in_repair', 'sent_to_supplier', 'back_from_supplier', 'ready_for_pickup', 'closed'];
const STATUS_LABEL = {
    received: 'Received',
    in_repair: 'In Repair',
    sent_to_supplier: 'Sent to Supplier',
    back_from_supplier: 'Back from Supplier',
    ready_for_pickup: 'Ready for Pickup',
    closed: 'Closed',
    rejected: 'Rejected',
    cancelled: 'Cancelled',
};
const PERIODS = ['No Warranty', '7 Days', '30 Days', '6 Months', '1 Year'];
const CLAIM_TYPES = ['Replacement', 'Repair', 'Refund'];

export default function Warranty({
    claims = { data: [], from: 0, to: 0, total: 0, prev_page_url: null, next_page_url: null },
    counts = {},
    products = [],
    vocab = {},
    filters = {},
}) {
    const [tab, setTab] = useState('Claims');
    const [search, setSearch] = useState(filters.search || '');
    const [status, setStatus] = useState(filters.status || '');
    const [newOpen, setNewOpen] = useState(false);
    const [actFor, setActFor] = useState(null);

    const safeVocab = Array.isArray(vocab) || !vocab ? {} : vocab;
    const rows = claims?.data || [];
    const apply = (extra = {}) => router.get('/inventory/warranty', { search, status, ...extra }, { preserveState: true });
    const history = rows.filter((c) => ['closed', 'rejected', 'cancelled'].includes(c.status));

    const statusBadgeTone = (s) => (
        s === 'closed' || s === 'ready_for_pickup'
            ? 'ok'
            : (s === 'rejected' || s === 'cancelled')
                ? 'bad'
                : 'warn'
    );

    const ClaimTable = ({ list, showActions }) => {
        if (list.length === 0) {
            return (
                <div className="sn-card p-6">
                    <EmptyState
                        icon={ShieldCheck}
                        title={t('No claims found')}
                        description={t('Create a new warranty claim when a customer requests repair or exchange.')}
                        action={<button type="button" className="sn-btn sn-btn-pri" onClick={() => setNewOpen(true)}>{t('New Claim')}</button>}
                    />
                </div>
            );
        }

        return (
            <>
                <div className="ord-desk-wrap sn-card p-0 overflow-hidden">
                    <div className="sn-table-wrap">
                        <table className="sn-table whitespace-nowrap">
                            <thead>
                                <tr>
                                    {[t('Claim No.'), t('Customer'), t('Product'), t('Serial'), t('Invoice'), t('Issue'), t('Status'), t('Received'), t('Due'), showActions ? t('Actions') : t('Resolution')].map((h) => (
                                        <th key={h}>{h}</th>
                                    ))}
                                </tr>
                            </thead>
                            <tbody>
                                {list.map((c) => (
                                    <tr key={c.id} className={c.overdue ? 'inv-row-out' : ''}>
                                        <td className="inv-mono font-bold">{c.claim_no}</td>
                                        <td>
                                            <div className="font-semibold">{c.customer_name}</div>
                                            <div className="flex items-center gap-1 text-xs" style={{ color: 'var(--mut)' }}>
                                                <span className="sn-num">{c.customer_phone}</span>
                                                {c.customer_phone && <CopyButton value={c.customer_phone} compact />}
                                            </div>
                                        </td>
                                        <td className="font-medium">{c.product_name || '—'}</td>
                                        <td className="inv-mono text-xs">{c.serial_no || '—'}</td>
                                        <td className="inv-mono text-xs">{c.invoice_no || '—'}</td>
                                        <td className="max-w-[220px] truncate">{c.issue}</td>
                                        <td>
                                            <div className="flex items-center gap-1.5">
                                                <span className={`sn-badge ${statusBadgeTone(c.status)}`}>{t(STATUS_LABEL[c.status] || c.status)}</span>
                                                {c.overdue && <span className="sn-badge bad">{t('Overdue')}</span>}
                                            </div>
                                        </td>
                                        <td className="text-xs">{c.received_date || '—'}</td>
                                        <td className="text-xs">{c.due_date || '—'}</td>
                                        <td>
                                            {showActions ? (
                                                <button type="button" className="sn-btn sm" onClick={() => setActFor(c)}>{t('Update')}</button>
                                            ) : (
                                                c.resolution || c.reject_reason || c.cancel_reason || '—'
                                            )}
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                </div>

                <div className="ord-mobile-list">
                    {list.map((c) => (
                        <div key={c.id} className={`ord-mcard ${c.overdue ? 'is-st-returned' : c.status === 'closed' ? 'is-st-delivered' : 'is-st-pending'}`}>
                            <div className="ord-mcard-head">
                                <div>
                                    <div className="inv-mono font-bold text-sm">{c.claim_no}</div>
                                    <div className="text-xs font-semibold">{c.customer_name} · {c.customer_phone}</div>
                                </div>
                                <div className="flex items-center gap-1.5 flex-wrap justify-end">
                                    <span className={`sn-badge ${statusBadgeTone(c.status)}`}>{t(STATUS_LABEL[c.status] || c.status)}</span>
                                    {c.overdue && <span className="sn-badge bad">{t('Overdue')}</span>}
                                </div>
                            </div>
                            <div className="ord-mcard-body">
                                <div className="text-sm font-semibold">{c.product_name || '—'}</div>
                                <div className="text-xs" style={{ color: 'var(--mut)' }}>{c.issue}</div>
                                <div className="ord-mcard-grid">
                                    <div>
                                        <div className="text-[11px]" style={{ color: 'var(--mut)' }}>{t('Received')}</div>
                                        <b className="text-xs">{c.received_date || '—'}</b>
                                    </div>
                                    <div>
                                        <div className="text-[11px]" style={{ color: 'var(--mut)' }}>{t('Due')}</div>
                                        <b className="text-xs">{c.due_date || '—'}</b>
                                    </div>
                                </div>
                            </div>
                            {showActions && (
                                <div className="ord-mcard-foot">
                                    <span className="inv-mono text-xs" style={{ color: 'var(--mut)' }}>{c.invoice_no || c.serial_no || ''}</span>
                                    <button type="button" className="sn-btn sm pri" onClick={() => setActFor(c)}>{t('Update')}</button>
                                </div>
                            )}
                        </div>
                    ))}
                </div>
            </>
        );
    };

    return (
        <AppLayout title={t('Warranty')}>
            <Head title={t('Warranty')} />
            <div className="dlv-page inv-page">
                <PageHeader
                    title={t('Warranty')}
                    subtitle={`${t('Claims start from the delivered date. Default turnaround is')} ${toLocaleDigits(safeVocab.turnaround_days || 7)} ${t('days.')}`}
                    action={(
                        <button type="button" className="sn-btn sn-btn-pri" onClick={() => setNewOpen(true)}>
                            <Plus size={14} aria-hidden="true" />
                            <span>{t('New Claim')}</span>
                        </button>
                    )}
                />

                <div className="dlv-kpi-grid">
                    <StatCard label={t('Total Claims')} value={fmtInt(counts.total || 0)} tone="plum" />
                    <StatCard label={t('Open')} value={fmtInt(counts.open || 0)} tone="warn" />
                    <StatCard label={t('Overdue')} value={fmtInt(counts.overdue || 0)} tone={counts.overdue > 0 ? 'bad' : 'ok'} />
                    <StatCard label={t('Closed')} value={fmtInt(counts.closed || 0)} tone="ok" />
                </div>

                <Tabs
                    items={[
                        { key: 'Claims', label: t('Claims'), count: rows.length },
                        { key: 'History & Reports', label: t('History & Reports'), count: history.length },
                        { key: 'Settings', label: t('Settings') },
                    ]}
                    active={tab}
                    onChange={setTab}
                />

                {tab === 'Claims' && (
                    <div className="space-y-4">
                        <div className="ord-toolbar">
                            <div className="ord-search-wrap">
                                <Search size={15} className="ord-search-ic" aria-hidden="true" />
                                <input
                                    className="sn-input ord-search-inp"
                                    placeholder={t('Search by claim no, customer, mobile, serial or invoice')}
                                    value={search}
                                    onChange={(e) => setSearch(e.target.value)}
                                    onKeyDown={(e) => e.key === 'Enter' && apply()}
                                />
                            </div>
                            <select className="sn-select sm:w-52" value={status} onChange={(e) => { setStatus(e.target.value); apply({ status: e.target.value }); }}>
                                <option value="">{t('Everything')}</option>
                                <option value="overdue">{t('Overdue')}</option>
                                {FLOW.concat(['rejected', 'cancelled']).map((s) => <option key={s} value={s}>{t(STATUS_LABEL[s])}</option>)}
                            </select>
                            <button type="button" className="sn-btn" onClick={() => apply()}>{t('Search')}</button>
                        </div>
                        <ClaimTable list={rows} showActions />
                        <div className="flex items-center justify-between text-sm">
                            <span className="sn-num" style={{ color: 'var(--mut)' }}>
                                {toLocaleDigits(claims.from || 0)} – {toLocaleDigits(claims.to || 0)} / {toLocaleDigits(claims.total || 0)}
                            </span>
                            <div className="flex gap-2">
                                <button type="button" className="sn-btn sm" disabled={!claims.prev_page_url} onClick={() => claims.prev_page_url && router.get(claims.prev_page_url, {}, { preserveState: true })}>{t('Previous')}</button>
                                <button type="button" className="sn-btn sm" disabled={!claims.next_page_url} onClick={() => claims.next_page_url && router.get(claims.next_page_url, {}, { preserveState: true })}>{t('Next')}</button>
                            </div>
                        </div>
                    </div>
                )}

                {tab === 'History & Reports' && (
                    <div className="space-y-4">
                        <div className="text-sm font-medium" style={{ color: 'var(--mut)' }}>
                            {t('Closed, rejected and cancelled claims')} — {toLocaleDigits(history.length)}
                        </div>
                        <ClaimTable list={history} showActions={false} />
                    </div>
                )}

                {tab === 'Settings' && <WarrantySettings vocab={safeVocab} />}
            </div>

            {newOpen && <NewClaim products={products} vocab={safeVocab} close={() => setNewOpen(false)} />}
            {actFor && <ClaimAction claim={actFor} vocab={safeVocab} close={() => setActFor(null)} />}
        </AppLayout>
    );
}

function NewClaim({ products, vocab, close }) {
    const [form, setForm] = useState({
        product_id: '',
        customer_name: '',
        customer_phone: '',
        serial_no: '',
        invoice_no: '',
        issue: '',
        type: vocab.types?.[0] || 'Brand Warranty',
        received_date: '',
    });
    const set = (k, v) => setForm({ ...form, [k]: v });
    const save = () => {
        if (form.customer_name.trim() && form.issue.trim()) {
            router.post('/inventory/warranty', form, { preserveScroll: true, onSuccess: close });
        }
    };

    return (
        <div className="overlay" onClick={close}>
            <div className="modal sn-modal" style={{ maxWidth: 520, width: '92vw', padding: 0 }} onClick={(e) => e.stopPropagation()}>
                <div className="sn-modal-head">
                    <h3 className="sn-modal-title">{t('New Claim')}</h3>
                    <button type="button" className="sn-icon-btn" onClick={close} aria-label={t('Close')}>
                        <X size={16} aria-hidden="true" />
                    </button>
                </div>
                <div className="sn-modal-body space-y-3">
                    <select className="sn-select" value={form.product_id} onChange={(e) => set('product_id', e.target.value)}>
                        <option value="">{t('Select product')}</option>
                        {products.map((p) => <option key={p.id} value={p.id}>{p.name} ({p.sku})</option>)}
                    </select>
                    <input className="sn-input" placeholder={t('Customer name')} value={form.customer_name} onChange={(e) => set('customer_name', e.target.value)} />
                    <input className="sn-input" placeholder={t('Customer mobile')} value={form.customer_phone} onChange={(e) => set('customer_phone', e.target.value)} />
                    <div className="grid grid-cols-2 gap-3">
                        <input className="sn-input inv-mono" placeholder={t('Serial No')} value={form.serial_no} onChange={(e) => set('serial_no', e.target.value)} />
                        <input className="sn-input inv-mono" placeholder={t('Invoice No')} value={form.invoice_no} onChange={(e) => set('invoice_no', e.target.value)} />
                    </div>
                    <textarea className="sn-input" style={{ minHeight: 80, paddingTop: 9 }} placeholder={t('Issue')} value={form.issue} onChange={(e) => set('issue', e.target.value)} />
                    <div className="grid grid-cols-2 gap-3">
                        <select className="sn-select" value={form.type} onChange={(e) => set('type', e.target.value)}>
                            {(vocab.types || []).map((x) => <option key={x} value={x}>{x}</option>)}
                        </select>
                        <input className="sn-input" type="date" value={form.received_date} onChange={(e) => set('received_date', e.target.value)} />
                    </div>
                </div>
                <div className="sn-modal-foot">
                    <button type="button" className="sn-btn" onClick={close}>{t('Cancel')}</button>
                    <button type="button" className="sn-btn sn-btn-pri" onClick={save}>{t('Create Claim')}</button>
                </div>
            </div>
        </div>
    );
}

function ClaimAction({ claim, vocab, close }) {
    const [form, setForm] = useState({
        status: claim.status,
        resolution: claim.resolution || '',
        reject_reason: claim.reject_reason || '',
        cancel_reason: claim.cancel_reason || '',
        note: claim.note || '',
    });
    const set = (k, v) => setForm({ ...form, [k]: v });
    const save = () => router.patch(`/inventory/warranty/${claim.id}`, form, { preserveScroll: true, onSuccess: close });

    return (
        <div className="overlay" onClick={close}>
            <div className="modal sn-modal" style={{ maxWidth: 480, width: '92vw', padding: 0 }} onClick={(e) => e.stopPropagation()}>
                <div className="sn-modal-head">
                    <div>
                        <h3 className="sn-modal-title">{claim.claim_no}</h3>
                        <div className="sn-modal-sub">{claim.customer_name}</div>
                    </div>
                    <button type="button" className="sn-icon-btn" onClick={close} aria-label={t('Close')}>
                        <X size={16} aria-hidden="true" />
                    </button>
                </div>
                <div className="sn-modal-body space-y-3">
                    <div className="inv-field">
                        <label className="inv-label">{t('Status')}</label>
                        <select className="sn-select" value={form.status} onChange={(e) => set('status', e.target.value)}>
                            {FLOW.concat(['rejected', 'cancelled']).map((s) => <option key={s} value={s}>{t(STATUS_LABEL[s])}</option>)}
                        </select>
                    </div>
                    {form.status === 'closed' && (
                        <div className="inv-field">
                            <label className="inv-label">{t('Resolution')}</label>
                            <select className="sn-select" value={form.resolution} onChange={(e) => set('resolution', e.target.value)}>
                                <option value="">—</option>
                                {(vocab.resolutions || []).map((x) => <option key={x} value={x}>{x}</option>)}
                            </select>
                        </div>
                    )}
                    {form.status === 'rejected' && (
                        <div className="inv-field">
                            <label className="inv-label">{t('Reject Reason')}</label>
                            <select className="sn-select" value={form.reject_reason} onChange={(e) => set('reject_reason', e.target.value)}>
                                <option value="">—</option>
                                {(vocab.reject_reasons || []).map((x) => <option key={x} value={x}>{x}</option>)}
                            </select>
                        </div>
                    )}
                    {form.status === 'cancelled' && (
                        <div className="inv-field">
                            <label className="inv-label">{t('Cancel Reason')}</label>
                            <select className="sn-select" value={form.cancel_reason} onChange={(e) => set('cancel_reason', e.target.value)}>
                                <option value="">—</option>
                                {(vocab.cancel_reasons || []).map((x) => <option key={x} value={x}>{x}</option>)}
                            </select>
                        </div>
                    )}
                    <textarea className="sn-input" style={{ minHeight: 74, paddingTop: 9 }} placeholder={t('Note')} value={form.note} onChange={(e) => set('note', e.target.value)} />
                </div>
                <div className="sn-modal-foot">
                    <button type="button" className="sn-btn" onClick={close}>{t('Cancel')}</button>
                    <button type="button" className="sn-btn sn-btn-pri" onClick={save}>{t('Save')}</button>
                </div>
            </div>
        </div>
    );
}

function WarrantySettings({ vocab }) {
    const [period, setPeriod] = useState(vocab.default_period || 'No Warranty');
    const [type, setType] = useState(vocab.default_type || 'Repair');
    const [terms, setTerms] = useState(vocab.terms || '');
    const [lists, setLists] = useState({
        types: (vocab.types || []).join('\n'),
        resolutions: (vocab.resolutions || []).join('\n'),
        reject_reasons: (vocab.reject_reasons || []).join('\n'),
        cancel_reasons: (vocab.cancel_reasons || []).join('\n'),
    });
    const [days, setDays] = useState(vocab.turnaround_days || 7);

    const save = () => router.post('/inventory/warranty-settings', {
        default_period: period,
        default_type: type,
        terms,
        types: lists.types.split('\n').map((s) => s.trim()).filter(Boolean),
        resolutions: lists.resolutions.split('\n').map((s) => s.trim()).filter(Boolean),
        reject_reasons: lists.reject_reasons.split('\n').map((s) => s.trim()).filter(Boolean),
        cancel_reasons: lists.cancel_reasons.split('\n').map((s) => s.trim()).filter(Boolean),
        turnaround_days: Number(days),
    }, { preserveScroll: true, onSuccess: () => router.reload({ only: ['vocab'], preserveScroll: true }) });

    return (
        <div className="sn-card p-5 space-y-4 max-w-2xl">
            <div className="font-bold text-base">{t('Warranty Settings')}</div>
            <div className="grid gap-3 sm:grid-cols-3">
                <div className="inv-field">
                    <label className="inv-label">{t('Default Warranty Period')}</label>
                    <select className="sn-select" value={period} onChange={(e) => setPeriod(e.target.value)}>
                        {PERIODS.map((x) => <option key={x} value={x}>{t(x)}</option>)}
                    </select>
                </div>
                <div className="inv-field">
                    <label className="inv-label">{t('Warranty Type')}</label>
                    <select className="sn-select" value={type} onChange={(e) => setType(e.target.value)}>
                        {CLAIM_TYPES.map((x) => <option key={x} value={x}>{t(x)}</option>)}
                    </select>
                </div>
                <div className="inv-field">
                    <label className="inv-label">{t('Turnaround Days')}</label>
                    <input className="sn-input sn-num" type="number" min="1" max="90" value={days} onChange={(e) => setDays(e.target.value)} />
                </div>
            </div>
            <div className="inv-field">
                <label className="inv-label">{t('Warranty Terms')}</label>
                <textarea className="sn-input" style={{ minHeight: 74, paddingTop: 9 }} placeholder={t('Terms customers see on the invoice')} value={terms} onChange={(e) => setTerms(e.target.value)} />
            </div>
            <div className="grid gap-3 sm:grid-cols-2">
                {[
                    ['types', 'Claim Types (one per line)'],
                    ['resolutions', 'Resolutions (one per line)'],
                    ['reject_reasons', 'Reject Reasons (one per line)'],
                    ['cancel_reasons', 'Cancel Reasons (one per line)'],
                ].map(([key, label]) => (
                    <div key={key} className="inv-field">
                        <label className="inv-label">{t(label)}</label>
                        <textarea className="sn-input" style={{ minHeight: 92, paddingTop: 9 }} value={lists[key]} onChange={(e) => setLists({ ...lists, [key]: e.target.value })} />
                    </div>
                ))}
            </div>
            <div>
                <button type="button" className="sn-btn sn-btn-pri" onClick={save}>{t('Save Settings')}</button>
            </div>
        </div>
    );
}
