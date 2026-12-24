import { useMemo, useRef, useState } from 'react';
import { Head, Link, router } from '@inertiajs/react';
import AppLayout from '@/Layouts/AppLayout';
import { Button, Card, EmptyState, Money, PageHeader, Tabs } from '@/Components/UI/DesignSystem';
import { CopyButton, fmt, fmtInt } from '@/Pages/Orders/ui';
import { CourierChip } from '@/Components/Delivery/CourierBadge';
import { calcSettlementBreakdown, dedupeConnectedCouriers } from './deliveryHelpers';
import { t } from '@/lib/i18n';
import { toLocaleDigits } from '@/lib/money';
import {
    AlertCircle,
    ArrowLeft,
    FileSpreadsheet,
    HelpCircle,
    Plus,
    Receipt,
    RefreshCw,
    Search,
    Upload,
    Wallet,
} from 'lucide-react';

export default function InvoiceUpload({
    methods = [],
    history = [],
    payments = [],
    receivables = [],
}) {
    const [section, setSection] = useState('Manual Entry');
    const [guideOpen, setGuideOpen] = useState(false);
    const [preview, setPreview] = useState(null);
    const [previewError, setPreviewError] = useState('');
    const [busy, setBusy] = useState(false);
    const fileRef = useRef(null);

    // Search & Add (manual settlement lines)
    const [invoiceNo, setInvoiceNo] = useState('');
    const [addError, setAddError] = useState('');
    const [manualLines, setManualLines] = useState([]);
    const [codChargePct, setCodChargePct] = useState(0);
    const [depositAccount, setDepositAccount] = useState('');

    // One-line payment entry
    const [pay, setPay] = useState({ method_id: '', amount: '', date: '', reference: '', deposit_account: '' });
    const [proposal, setProposal] = useState(null);

    const connectedMethods = useMemo(() => dedupeConnectedCouriers(methods), [methods]);
    const classAMethods = useMemo(
        () => connectedMethods.filter((m) => m.class === 'A'),
        [connectedMethods],
    );

    const csrf = () => document.querySelector('meta[name="csrf-token"]')?.content || '';

    const manualSummary = useMemo(() => {
        return manualLines.reduce(
            (acc, l) => {
                acc.cod += Number(l.cod ?? l.expected ?? 0);
                acc.charge += Number(l.charge ?? 0);
                acc.payable += Number(l.expected ?? 0);
                acc.paid += Number(l.paid_amount ?? 0);
                return acc;
            },
            { cod: 0, charge: 0, payable: 0, paid: 0 },
        );
    }, [manualLines]);

    const doPreview = async () => {
        const file = fileRef.current?.files?.[0];
        if (!file) return;
        setBusy(true);
        setPreviewError('');
        setPreview(null);
        const fd = new FormData();
        fd.append('file', file);
        try {
            const res = await fetch('/delivery/invoice/preview', {
                method: 'POST',
                headers: { 'X-CSRF-TOKEN': csrf(), 'X-Requested-With': 'XMLHttpRequest' },
                body: fd,
            });
            const data = await res.json();
            if (!data.ok) {
                setPreviewError(data.error || 'Could not read the file');
                return;
            }
            setPreview(data);
        } catch {
            setPreviewError('Upload failed — try again');
        } finally {
            setBusy(false);
        }
    };

    const confirmUpload = () => {
        router.post('/delivery/invoice/confirm', { lines: preview?.lines || [] }, { onSuccess: () => setPreview(null) });
    };

    const searchAdd = () => {
        const inv = invoiceNo.trim();
        if (!inv) return;
        setAddError('');
        if (manualLines.some((l) => l.invoice.toLowerCase() === inv.toLowerCase())) {
            setAddError('This invoice is already added');
            return;
        }
        const found = (receivables || []).find(
            (r) => r.invoice.toLowerCase() === inv.toLowerCase() && r.unsettled,
        );
        if (!found) {
            setAddError('No unpaid delivered parcel with this invoice');
            return;
        }
        const breakdown = calcSettlementBreakdown(found);
        const pct = Math.min(100, Math.max(0, Number(codChargePct) || 0));
        const paidAmount = Math.round(breakdown.payable * (1 - pct / 100) * 100) / 100;
        setManualLines((x) => [
            ...x,
            {
                invoice: found.invoice,
                courier: found.courier,
                cod: breakdown.cod,
                charge: breakdown.charge,
                expected: breakdown.payable,
                paid_amount: paidAmount,
            },
        ]);
        setInvoiceNo('');
    };

    const saveManual = () => {
        router.post('/delivery/invoice/confirm', {
            lines: manualLines.map((l) => ({ invoice: l.invoice, paid_amount: l.paid_amount })),
            source: 'manual',
            deposit_account: depositAccount || null,
        }, { onSuccess: () => setManualLines([]) });
    };

    const propose = async () => {
        if (!pay.method_id || !pay.amount) return;
        const res = await fetch('/delivery/payments/propose', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN': csrf(),
                'X-Requested-With': 'XMLHttpRequest',
            },
            body: JSON.stringify({ method_id: Number(pay.method_id), amount: Number(pay.amount) }),
        });
        setProposal(await res.json());
    };

    const savePayment = () => {
        router.post('/delivery/payments', {
            method_id: Number(pay.method_id),
            amount: Number(pay.amount),
            date: pay.date,
            reference: pay.reference || null,
            deposit_account: pay.deposit_account || null,
            allocations: proposal.allocations,
        }, {
            onSuccess: () => {
                setProposal(null);
                setPay({ method_id: '', amount: '', date: '', reference: '', deposit_account: '' });
            },
        });
    };

    return (
        <AppLayout title={t('Courier Invoice Upload')}>
            <Head title={t('Courier Invoice Upload')} />
            <div className="dlv-pg">
                <PageHeader
                    title={t('Update Courier Payment')}
                    subtitle={t('Record COD settlements by invoice search, courier statement upload, one-line payment, or Steadfast API sync')}
                    action={(
                        <>
                            <Link href="/delivery/parcels" className="sn-btn sn-btn-sm">
                                <ArrowLeft size={14} aria-hidden="true" />
                                <span>{t('Courier Management')}</span>
                            </Link>
                            <Button variant="secondary" size="sm" onClick={() => setGuideOpen(true)}>
                                <HelpCircle size={14} aria-hidden="true" />
                                <span>{t('Fixing invalid lines')}</span>
                            </Button>
                        </>
                    )}
                />

                <Tabs
                    items={[
                        { key: 'Manual Entry', label: t('Manual Entry') },
                        { key: 'Invoice History', label: t('Invoice History'), count: toLocaleDigits((history || []).length) },
                    ]}
                    active={section}
                    onChange={setSection}
                />

                {section === 'Manual Entry' && (
                    <>
                        {/* Search & Add Orders */}
                        <Card
                            title={t('Search & Add Orders')}
                            subtitle={t('Look up delivered unpaid invoices to see COD, delivery charge, net payable, and record paid amounts')}
                        >
                            <div className="flex flex-wrap items-center gap-2">
                                <div className="ord-search-box" style={{ flex: '1 1 260px' }}>
                                    <Search size={14} aria-hidden="true" />
                                    <input
                                        placeholder={t('Enter invoice number (e.g. INV-26085)')}
                                        value={invoiceNo}
                                        onChange={(e) => setInvoiceNo(e.target.value)}
                                        onKeyDown={(e) => { if (e.key === 'Enter') searchAdd(); }}
                                    />
                                </div>
                                <Button variant="primary" onClick={searchAdd}>
                                    <Plus size={14} aria-hidden="true" />
                                    <span>{t('Search & Add')}</span>
                                </Button>
                            </div>

                            {receivables.length > 0 && manualLines.length === 0 && (
                                <div className="mt-2.5 flex flex-wrap items-center gap-1.5 text-[12px] text-[var(--mut)]">
                                    <span>{t('Unpaid invoices')}:</span>
                                    {receivables.slice(0, 4).map((r) => (
                                        <button
                                            key={r.invoice}
                                            type="button"
                                            className="ord-pbx-chip sn-mono"
                                            onClick={() => setInvoiceNo(r.invoice)}
                                        >
                                            {r.invoice}
                                        </button>
                                    ))}
                                </div>
                            )}

                            {addError && <div className="dlv-alert is-bad mt-3 text-[12.5px]">{t(addError)}</div>}

                            {manualLines.length > 0 && (
                                <div className="mt-4 space-y-3">
                                    <div className="dlv-money-strip">
                                        <div className="dlv-money-box is-cod">
                                            <span className="dlv-money-lbl">{t('COD Collected')}</span>
                                            <span className="dlv-money-val"><Money value={manualSummary.cod} /></span>
                                        </div>
                                        <div className="dlv-money-box is-charge">
                                            <span className="dlv-money-lbl">{t('Courier Charge')}</span>
                                            <span className="dlv-money-val"><Money value={manualSummary.charge} /></span>
                                        </div>
                                        <div className="dlv-money-box is-payable">
                                            <span className="dlv-money-lbl">{t('Net Payable')}</span>
                                            <span className="dlv-money-val"><Money value={manualSummary.payable} /></span>
                                        </div>
                                        <div className="dlv-money-box is-paid">
                                            <span className="dlv-money-lbl">{t('Paid Amount')}</span>
                                            <span className="dlv-money-val"><Money value={manualSummary.paid} /></span>
                                        </div>
                                    </div>

                                    <div className="ord-table-wrap rounded-[10px] border border-[var(--line)] overflow-hidden">
                                        <table className="ord-tbl">
                                            <thead>
                                                <tr>
                                                    <th>{t('Invoice')}</th>
                                                    <th>{t('Courier')}</th>
                                                    <th>{t('COD')}</th>
                                                    <th>{t('Charge')}</th>
                                                    <th>{t('Payable')}</th>
                                                    <th>{t('Paid Amount')}</th>
                                                    <th>{t('Actions')}</th>
                                                </tr>
                                            </thead>
                                            <tbody>
                                                {manualLines.map((l, i) => (
                                                    <tr key={l.invoice}>
                                                        <td className="sn-mono font-bold">{l.invoice}</td>
                                                        <td><CourierChip name={l.courier} compact /></td>
                                                        <td className="sn-num">{fmt(l.cod)}</td>
                                                        <td className="sn-num">{fmt(l.charge)}</td>
                                                        <td className="sn-num font-bold">{fmt(l.expected)}</td>
                                                        <td>
                                                            <input
                                                                className="sn-input sn-num"
                                                                style={{ width: 130 }}
                                                                type="number"
                                                                value={l.paid_amount}
                                                                onChange={(e) => setManualLines((x) => x.map((y, j) => (
                                                                    j === i ? { ...y, paid_amount: Number(e.target.value) } : y
                                                                )))}
                                                            />
                                                        </td>
                                                        <td>
                                                            <Button
                                                                variant="secondary"
                                                                size="sm"
                                                                onClick={() => setManualLines((x) => x.filter((_, j) => j !== i))}
                                                            >
                                                                {t('Remove')}
                                                            </Button>
                                                        </td>
                                                    </tr>
                                                ))}
                                            </tbody>
                                        </table>
                                    </div>
                                </div>
                            )}

                            <div className="grid grid-cols-1 md:grid-cols-2 gap-3.5 mt-4">
                                <div className="dlv-field">
                                    <label>{t('COD Charge (%)')}</label>
                                    <input
                                        className="sn-input sn-num"
                                        type="number"
                                        min="0"
                                        max="100"
                                        value={codChargePct}
                                        onChange={(e) => setCodChargePct(e.target.value)}
                                    />
                                </div>
                                <div className="dlv-field">
                                    <label>{t('Deposit Account (Optional)')}</label>
                                    <select
                                        className="sn-select"
                                        value={depositAccount}
                                        onChange={(e) => setDepositAccount(e.target.value)}
                                    >
                                        <option value="">{t('No account selected')}</option>
                                        <option value="Main Cash">Main Cash</option>
                                        <option value="bKash Merchant">bKash Merchant</option>
                                        <option value="DBBL Business">DBBL Business</option>
                                    </select>
                                </div>
                            </div>
                            <p className="text-[12px] text-[var(--mut)] mt-2.5">
                                {t("If an account is selected, this save's settlement is deposited and its COD charge is withdrawn as an expense.")}
                            </p>
                            {manualLines.length > 0 && (
                                <div className="mt-3.5 flex justify-end">
                                    <Button variant="primary" onClick={saveManual}>{t('Confirm & Save')}</Button>
                                </div>
                            )}
                        </Card>

                        {/* Statement Upload */}
                        <Card
                            title={t('Invoice Upload')}
                            subtitle={t('Upload the courier statement as CSV or XLSX (PDF is not accepted). Lines are matched by invoice number; already settled parcels are blocked as duplicates.')}
                        >
                            <div className="flex flex-wrap items-center gap-2.5">
                                <input
                                    ref={fileRef}
                                    type="file"
                                    accept=".csv,.xlsx,.xls"
                                    className="sn-input"
                                    style={{ maxWidth: 340 }}
                                />
                                <Button variant="primary" loading={busy} onClick={doPreview}>
                                    <Upload size={14} aria-hidden="true" />
                                    <span>{busy ? t('Reading...') : t('Preview')}</span>
                                </Button>
                            </div>

                            {previewError && <div className="dlv-alert is-bad mt-3 text-[12.5px]">{t(previewError)}</div>}

                            {preview && (
                                <div className="mt-4 space-y-3">
                                    <div className="flex flex-wrap items-center gap-2">
                                        <span className="ord-chip is-ok sn-num">{t('Matched')} {fmtInt(preview.matched?.length || 0)}</span>
                                        <span className="ord-chip is-warn sn-num">{t('Unmatched')} {fmtInt(preview.unmatched?.length || 0)}</span>
                                        <span className="ord-chip is-bad sn-num">{t('Duplicate')} {fmtInt(preview.duplicates?.length || 0)}</span>
                                    </div>
                                    {preview.matched?.length > 0 && (
                                        <div className="ord-table-wrap rounded-[10px] border border-[var(--line)] overflow-hidden">
                                            <table className="ord-tbl">
                                                <thead>
                                                    <tr>
                                                        <th>{t('Invoice')}</th>
                                                        <th>{t('Paid Amount')}</th>
                                                        <th>{t('Payable')}</th>
                                                    </tr>
                                                </thead>
                                                <tbody>
                                                    {preview.matched.map((m, i) => (
                                                        <tr key={`${m.invoice}-${i}`}>
                                                            <td className="sn-mono font-bold">{m.invoice}</td>
                                                            <td className="sn-num font-bold">{fmt(m.paid_amount)}</td>
                                                            <td className="sn-num">{fmt(m.expected)}</td>
                                                        </tr>
                                                    ))}
                                                </tbody>
                                            </table>
                                        </div>
                                    )}
                                    {(preview.unmatched || []).map((m, i) => (
                                        <p key={`u-${i}`} className="text-[12px] text-[var(--bad)]">{m.invoice} — {t(m.reason)}</p>
                                    ))}
                                    {(preview.duplicates || []).map((m, i) => (
                                        <p key={`d-${i}`} className="text-[12px] text-[var(--bad)]">{m.invoice} — {t(m.reason)}</p>
                                    ))}
                                    <div>
                                        <Button variant="primary" disabled={!preview.matched?.length} onClick={confirmUpload}>
                                            {t('Confirm & Save')}
                                        </Button>
                                    </div>
                                </div>
                            )}
                        </Card>

                        {/* One-line Payment Entry */}
                        <Card
                            title={t('One-line Payment Entry')}
                            subtitle={t('For couriers without a settlement API: write the payment once (total + date + reference) and confirm which parcels it covers — oldest first.')}
                        >
                            <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-6 gap-2.5 items-end">
                                <div className="dlv-field">
                                    <label>{t('Courier')}</label>
                                    <select
                                        className="sn-select"
                                        value={pay.method_id}
                                        onChange={(e) => setPay({ ...pay, method_id: e.target.value })}
                                    >
                                        <option value="">{t('Pick the courier')}</option>
                                        {connectedMethods.map((m) => <option key={m.id} value={m.id}>{m.label}</option>)}
                                    </select>
                                </div>
                                <div className="dlv-field">
                                    <label>{t('Amount')}</label>
                                    <input
                                        className="sn-input sn-num"
                                        type="number"
                                        placeholder={t('Amount')}
                                        value={pay.amount}
                                        onChange={(e) => setPay({ ...pay, amount: e.target.value })}
                                    />
                                </div>
                                <div className="dlv-field">
                                    <label>{t('Date')}</label>
                                    <input
                                        className="sn-input"
                                        type="date"
                                        value={pay.date}
                                        onChange={(e) => setPay({ ...pay, date: e.target.value })}
                                    />
                                </div>
                                <div className="dlv-field">
                                    <label>{t('Reference')}</label>
                                    <input
                                        className="sn-input"
                                        placeholder={t('Reference')}
                                        value={pay.reference}
                                        onChange={(e) => setPay({ ...pay, reference: e.target.value })}
                                    />
                                </div>
                                <div className="dlv-field">
                                    <label>{t('Deposit Account')}</label>
                                    <input
                                        className="sn-input"
                                        placeholder={t('Deposit Account')}
                                        value={pay.deposit_account}
                                        onChange={(e) => setPay({ ...pay, deposit_account: e.target.value })}
                                    />
                                </div>
                                <Button variant="secondary" onClick={propose} disabled={!pay.method_id || !pay.amount}>
                                    <Wallet size={14} aria-hidden="true" />
                                    <span>{t('Propose Allocation')}</span>
                                </Button>
                            </div>

                            {proposal && (
                                <div className="mt-4 rounded-[10px] border border-[var(--line)] bg-[var(--track-bg)] p-3.5 space-y-2">
                                    {(proposal.allocations || []).length === 0 && (
                                        <p className="text-[12.5px] text-[var(--mut)]">{t('No unpaid delivered parcels for this courier')}</p>
                                    )}
                                    {(proposal.allocations || []).map((a, i) => (
                                        <div key={`${a.invoice}-${i}`} className="flex items-center justify-between text-[12.5px]">
                                            <span className="sn-mono font-bold text-[var(--ink)]">{a.invoice}</span>
                                            <span className="sn-num text-[var(--ink)]">
                                                {fmt(a.amount)} {t('of')} {fmt(a.expected)}
                                            </span>
                                        </div>
                                    ))}
                                    {proposal.leftover > 0 && (
                                        <div className="text-[12.5px] font-semibold text-[var(--bad)]">
                                            {fmt(proposal.leftover)} {t('cannot be matched to any parcel')}
                                        </div>
                                    )}
                                    {(proposal.allocations || []).length > 0 && (
                                        <div className="pt-1">
                                            <Button variant="primary" size="sm" onClick={savePayment}>{t('Confirm Payment')}</Button>
                                        </div>
                                    )}
                                </div>
                            )}
                        </Card>

                        {/* Steadfast API Payouts */}
                        <Card
                            title={t('Steadfast Payouts')}
                            subtitle={t('Steadfast pays through its API — pull payouts and every parcel inside is matched automatically. Other connected couriers settle via upload or payment entry.')}
                        >
                            {classAMethods.length === 0 ? (
                                <p className="text-[12.5px] text-[var(--mut)]">{t('No Class A courier is configured')}</p>
                            ) : (
                                <div className="space-y-2.5">
                                    {classAMethods.map((m) => (
                                        <div key={m.id} className="conn-row">
                                            <div className="flex-1 min-w-0">
                                                <div className="flex items-center gap-2 flex-wrap">
                                                    <CourierChip name={m.label} />
                                                    <span className="ord-chip is-ok">{t('Class A - full API')}</span>
                                                </div>
                                            </div>
                                            <Button
                                                variant="primary"
                                                size="sm"
                                                onClick={() => router.post('/delivery/pull', { method_id: m.id }, { preserveScroll: true })}
                                            >
                                                <RefreshCw size={13} aria-hidden="true" />
                                                <span>{t('Pull Payouts')}</span>
                                            </Button>
                                        </div>
                                    ))}
                                </div>
                            )}
                        </Card>
                    </>
                )}

                {section === 'Invoice History' && (
                    <div className="space-y-4">
                        <div className="ord-table-card">
                            {(history || []).length === 0 ? (
                                <Card>
                                    <EmptyState
                                        icon={FileSpreadsheet}
                                        title={t('No settlements yet')}
                                        description={t('Recorded payouts and statement settlements appear here with parcel allocations and dispute controls.')}
                                    />
                                </Card>
                            ) : (
                                <>
                                    <div className="ord-table-wrap">
                                        <table className="ord-tbl">
                                            <thead>
                                                <tr>
                                                    <th>{t('Date')}</th>
                                                    <th>{t('Courier')}</th>
                                                    <th>{t('Payment')}</th>
                                                    <th>{t('Paid Amount')}</th>
                                                    <th>{t('Parcels')}</th>
                                                    <th>{t('Source')}</th>
                                                </tr>
                                            </thead>
                                            <tbody>
                                                {history.map((s) => (
                                                    <tr key={s.id}>
                                                        <td className="sn-num text-[12px] text-[var(--mut)]">{toLocaleDigits(s.date)}</td>
                                                        <td><CourierChip name={s.courier} compact /></td>
                                                        <td className="sn-mono text-[12px]">
                                                            <div className="flex items-center gap-1">
                                                                <span>{s.payment_id || s.reference || '—'}</span>
                                                                {(s.payment_id || s.reference) && <CopyButton value={s.payment_id || s.reference} compact />}
                                                            </div>
                                                        </td>
                                                        <td className="sn-num font-extrabold">{fmt(s.amount)}</td>
                                                        <td>
                                                            <div className="flex flex-wrap gap-1.5">
                                                                {(s.parcels || []).map((p) => (
                                                                    <span
                                                                        key={p.allocation_id}
                                                                        className="inline-flex items-center gap-1.5 rounded-[7px] border border-[var(--line)] bg-[var(--track-bg)] px-2 py-1 text-[11.5px]"
                                                                    >
                                                                        <span className="sn-mono font-bold">{p.invoice}</span>
                                                                        <span className="sn-num">{fmt(p.amount)}</span>
                                                                        {p.disputed ? (
                                                                            <span className="ord-chip is-bad">{t('Disputed')}</span>
                                                                        ) : (
                                                                            <button
                                                                                type="button"
                                                                                className="sn-btn sn-btn-sm !min-h-[22px] !px-2 !text-[11px]"
                                                                                onClick={() => router.post(`/delivery/allocations/${p.allocation_id}/dispute`, {}, { preserveScroll: true })}
                                                                            >
                                                                                {t('Mark disputed')}
                                                                            </button>
                                                                        )}
                                                                    </span>
                                                                ))}
                                                            </div>
                                                        </td>
                                                        <td><span className="ord-chip">{t(s.source)}</span></td>
                                                    </tr>
                                                ))}
                                            </tbody>
                                        </table>
                                    </div>

                                    <div className="ord-mobile-list">
                                        {history.map((s) => (
                                            <article key={s.id} className="ord-mcard is-st-delivered">
                                                <div className="ord-mcard-head">
                                                    <div className="min-w-0">
                                                        <CourierChip name={s.courier} compact />
                                                        <div className="text-[11px] text-[var(--mut)] mt-1 sn-mono">
                                                            {toLocaleDigits(s.date)} · {s.payment_id || s.reference || '—'}
                                                        </div>
                                                    </div>
                                                    <div className="ord-mcard-amt">
                                                        <span className="ord-amt-main sn-num">{fmt(s.amount)}</span>
                                                        <span className="ord-mcard-cod">{t(s.source)}</span>
                                                    </div>
                                                </div>
                                                <div className="ord-mcard-body">
                                                    {(s.parcels || []).map((p) => (
                                                        <div key={p.allocation_id} className="flex items-center justify-between gap-2 text-[12px]">
                                                            <span className="sn-mono font-bold">{p.invoice}</span>
                                                            <span className="sn-num font-semibold">{fmt(p.amount)}</span>
                                                            {p.disputed ? (
                                                                <span className="ord-chip is-bad">{t('Disputed')}</span>
                                                            ) : (
                                                                <button
                                                                    type="button"
                                                                    className="sn-btn sn-btn-sm !min-h-[24px] !px-2 !text-[11px]"
                                                                    onClick={() => router.post(`/delivery/allocations/${p.allocation_id}/dispute`, {}, { preserveScroll: true })}
                                                                >
                                                                    {t('Mark disputed')}
                                                                </button>
                                                            )}
                                                        </div>
                                                    ))}
                                                </div>
                                            </article>
                                        ))}
                                    </div>
                                </>
                            )}
                        </div>

                        {(payments || []).length > 0 && (
                            <Card title={t('Recorded Payments')} subtitle={t('Settlement deposits mapped to payment references')}>
                                <div className="grid grid-cols-1 md:grid-cols-2 gap-2.5">
                                    {payments.map((p) => (
                                        <div key={p.id} className="conn-row">
                                            <div className="flex-1 min-w-0">
                                                <div className="flex items-center justify-between gap-2">
                                                    <CourierChip name={p.courier} compact />
                                                    <span className={`ord-chip ${p.status === 'Approved' ? 'is-ok' : 'is-warn'}`}>
                                                        {t(p.status)}
                                                    </span>
                                                </div>
                                                <div className="mt-1.5 flex items-center justify-between gap-2 text-[12px]">
                                                    <span className="sn-mono text-[var(--mut)]">{toLocaleDigits(p.date)} · {p.reference || '—'}</span>
                                                    <span className="sn-num font-extrabold text-[var(--ink)]">{fmt(p.amount)}</span>
                                                </div>
                                            </div>
                                        </div>
                                    ))}
                                </div>
                            </Card>
                        )}
                    </div>
                )}

                {guideOpen && (
                    <div className="overlay" onClick={() => setGuideOpen(false)}>
                        <div className="modal" onClick={(e) => e.stopPropagation()}>
                            <h3 style={{ marginTop: 0 }}>{t('Fixing invalid lines')}</h3>
                            <ul className="text-[13px] text-[var(--ink)] space-y-2 pl-5 list-disc mt-3">
                                <li>{t('No booked order with this invoice — check the invoice number for a typo, or book the parcel first.')}</li>
                                <li>{t('This parcel is already settled — the money is already recorded; remove the line.')}</li>
                                <li>{t('Same invoice twice in this file — keep one line only.')}</li>
                                <li>{t('PDF is not accepted — download the CSV or XLSX statement from the courier panel instead.')}</li>
                            </ul>
                            <div className="mt-4 flex justify-end">
                                <Button variant="primary" onClick={() => setGuideOpen(false)}>{t('Close')}</Button>
                            </div>
                        </div>
                    </div>
                )}
            </div>
        </AppLayout>
    );
}
