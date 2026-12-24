import { useMemo, useState } from 'react';
import { Head, Link } from '@inertiajs/react';
import AppLayout from '@/Layouts/AppLayout';
import { Card, EmptyState, Money, PageHeader, Tabs } from '@/Components/UI/DesignSystem';
import { CopyButton, fmt, fmtInt } from '@/Pages/Orders/ui';
import { CourierChip } from '@/Components/Delivery/CourierBadge';
import {
    calcSettlementBreakdown,
    dedupeConnectedCouriers,
    filterAgeBuckets,
    summarizeLedger,
} from './deliveryHelpers';
import { t } from '@/lib/i18n';
import { toLocaleDigits } from '@/lib/money';
import { AlertTriangle, CheckCircle2, FileSpreadsheet, Scale, Truck, Upload } from 'lucide-react';

const TABS = ['Overview', 'COD Receivable', 'Differences', 'Reconciliation', 'Rate Card', 'Issues'];
const ISSUE_TYPES = [
    'COD Difference',
    'Charge Mismatch',
    'Duplicate Tracking',
    'Invoice Line Missing',
    'Charge Overcharge',
];

export default function Ledger({
    rows = [],
    total = {},
    ratecard = [],
    receivables = [],
    buckets = {},
    differences = [],
}) {
    const [tab, setTab] = useState('Overview');

    const connectedRows = useMemo(
        () => dedupeConnectedCouriers(
            (rows || []).map((r) => ({ ...r, label: r.company || r.courier })),
        ),
        [rows],
    );

    const connectedRatecard = useMemo(
        () => dedupeConnectedCouriers(
            (ratecard || []).map((m) => ({ ...m, courier_type: m.courier_type || m.label })),
        ),
        [ratecard],
    );

    const summary = useMemo(
        () => summarizeLedger(connectedRows, total),
        [connectedRows, total],
    );

    const bucketList = useMemo(() => filterAgeBuckets(buckets), [buckets]);

    const recon = useMemo(() => {
        const out = {};
        (receivables || []).forEach((r) => {
            const k = r.courier || '—';
            out[k] = out[k] || { cod: 0, charge: 0, expected: 0, settled: 0 };
            const b = calcSettlementBreakdown(r);
            out[k].cod += b.cod;
            out[k].charge += b.charge;
            out[k].expected += b.payable;
            out[k].settled += b.paid;
        });
        return out;
    }, [receivables]);

    const issueCounts = useMemo(() => {
        const out = {};
        (differences || []).forEach((d) => {
            out[d.type] = (out[d.type] || 0) + 1;
        });
        return out;
    }, [differences]);

    const tabItems = TABS.map((key) => ({
        key,
        label: t(key),
        count: key === 'Differences'
            ? toLocaleDigits((differences || []).length)
            : key === 'COD Receivable'
                ? toLocaleDigits((receivables || []).length)
                : undefined,
    }));

    return (
        <AppLayout title={t('Courier Ledger')}>
            <Head title={t('Courier Ledger')} />
            <div className="dlv-pg">
                <PageHeader
                    title={t('Courier Ledger')}
                    subtitle={t('Clear money tracking per connected courier: COD collected, delivery charge, net payable, paid, and still with courier')}
                    action={(
                        <Link href="/delivery/parcels" className="sn-btn sn-btn-sm">
                            <Truck size={14} aria-hidden="true" />
                            <span>{t('Courier Management')}</span>
                        </Link>
                    )}
                />

                {/* 4-Card Settlement Money Clarity Strip */}
                <div className="dlv-money-strip">
                    <div className="dlv-money-box is-cod">
                        <span className="dlv-money-lbl">{t('COD Collected')}</span>
                        <span className="dlv-money-val"><Money value={summary.cod} /></span>
                        <span className="dlv-money-sub">{t('Cash couriers collected from your customers')}</span>
                    </div>
                    <div className="dlv-money-box is-charge">
                        <span className="dlv-money-lbl">{t('Courier Charges')}</span>
                        <span className="dlv-money-val"><Money value={summary.charge} /></span>
                        <span className="dlv-money-sub">{t('Delivery fees kept by couriers')}</span>
                    </div>
                    <div className="dlv-money-box is-payable">
                        <span className="dlv-money-lbl">{t('Net Payable')}</span>
                        <span className="dlv-money-val"><Money value={summary.payable} /></span>
                        <span className="dlv-money-sub">{t('COD minus delivery charges')}</span>
                    </div>
                    <div className="dlv-money-box is-paid">
                        <span className="dlv-money-lbl">{t('Paid to You')}</span>
                        <span className="dlv-money-val"><Money value={summary.paid} /></span>
                        <span className="dlv-money-sub">
                            {t('Still with courier')}: <strong className="sn-num text-[var(--ink)]">{fmt(summary.outstanding)}</strong>
                        </span>
                    </div>
                </div>

                <Tabs items={tabItems} active={tab} onChange={setTab} />

                {tab === 'Overview' && (
                    <Card
                        title={t('Settlement Overview')}
                        subtitle={t('Deduplicated connected couriers with exact COD → Charge → Payable → Paid accounting')}
                    >
                        {connectedRows.length === 0 ? (
                            <EmptyState
                                icon={Truck}
                                title={t('No couriers configured yet')}
                                description={t('Connect a courier and mark delivered parcels to see settlement totals here.')}
                                action={(
                                    <Link href="/settings?group=api&tab=courier" className="sn-btn sn-btn-pri sn-btn-sm">
                                        {t('Open Courier Settings')}
                                    </Link>
                                )}
                            />
                        ) : (
                            <div className="space-y-4">
                                <div className="ord-table-wrap">
                                    <table className="ord-tbl">
                                        <thead>
                                            <tr>
                                                <th>{t('Courier')}</th>
                                                <th>{t('Delivered')}</th>
                                                <th>{t('COD')}</th>
                                                <th>{t('Charge')}</th>
                                                <th>{t('Payable')}</th>
                                                <th>{t('Paid')}</th>
                                                <th>{t('Still with courier')}</th>
                                                <th>{t('Status')}</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            {connectedRows.map((r) => {
                                                const b = calcSettlementBreakdown(r);
                                                const hasDiff = (differences || []).some((d) => d.courier === r.courier);
                                                return (
                                                    <tr key={r.key}>
                                                        <td>
                                                            <div className="flex items-center gap-1.5">
                                                                <CourierChip name={r.company || r.courier} />
                                                                {r.manual && <span className="ord-chip">{t('manual')}</span>}
                                                            </div>
                                                        </td>
                                                        <td className="sn-num font-semibold">{fmtInt(r.delivered)}</td>
                                                        <td className="sn-num font-bold">{fmt(b.cod)}</td>
                                                        <td className="sn-num text-[var(--mut)]">{fmt(b.charge)}</td>
                                                        <td className="sn-num font-bold text-[var(--sn-acc)]">{fmt(b.payable)}</td>
                                                        <td className="sn-num font-bold text-[var(--ok)]">{fmt(b.paid)}</td>
                                                        <td className="sn-num font-extrabold">{fmt(b.outstanding)}</td>
                                                        <td>
                                                            {hasDiff ? (
                                                                <span className="ord-chip is-warn">{t('Difference Found')}</span>
                                                            ) : b.outstanding <= 0.01 ? (
                                                                <span className="ord-chip is-ok">{t('Settled')}</span>
                                                            ) : (
                                                                <span className="ord-chip">{t('Due')}</span>
                                                            )}
                                                        </td>
                                                    </tr>
                                                );
                                            })}
                                        </tbody>
                                    </table>
                                </div>

                                <div className="ord-mobile-list">
                                    {connectedRows.map((r) => {
                                        const b = calcSettlementBreakdown(r);
                                        const hasDiff = (differences || []).some((d) => d.courier === r.courier);
                                        return (
                                            <article key={r.key} className={`ord-mcard ${hasDiff ? 'is-st-pending' : b.outstanding <= 0.01 ? 'is-st-delivered' : 'is-st-shipped'}`}>
                                                <div className="ord-mcard-head">
                                                    <CourierChip name={r.company || r.courier} />
                                                    {hasDiff ? (
                                                        <span className="ord-chip is-warn">{t('Difference Found')}</span>
                                                    ) : b.outstanding <= 0.01 ? (
                                                        <span className="ord-chip is-ok">{t('Settled')}</span>
                                                    ) : (
                                                        <span className="ord-chip">{t('Due')}</span>
                                                    )}
                                                </div>
                                                <div className="ord-mcard-body">
                                                    <div className="ord-mcard-grid">
                                                        <div>
                                                            <div className="text-[11px] font-bold text-[var(--mut)]">{t('COD')}</div>
                                                            <div className="text-[14px] font-extrabold sn-num">{fmt(b.cod)}</div>
                                                        </div>
                                                        <div>
                                                            <div className="text-[11px] font-bold text-[var(--mut)]">{t('Charge')}</div>
                                                            <div className="text-[14px] font-extrabold sn-num">{fmt(b.charge)}</div>
                                                        </div>
                                                        <div>
                                                            <div className="text-[11px] font-bold text-[var(--mut)]">{t('Payable')}</div>
                                                            <div className="text-[14px] font-extrabold sn-num text-[var(--sn-acc)]">{fmt(b.payable)}</div>
                                                        </div>
                                                        <div>
                                                            <div className="text-[11px] font-bold text-[var(--mut)]">{t('Paid')}</div>
                                                            <div className="text-[14px] font-extrabold sn-num text-[var(--ok)]">{fmt(b.paid)}</div>
                                                        </div>
                                                    </div>
                                                    <div className="flex items-center justify-between text-[12.5px] pt-1">
                                                        <span className="text-[var(--mut)]">{t('Still with courier')}</span>
                                                        <strong className="sn-num text-[var(--ink)]">{fmt(b.outstanding)}</strong>
                                                    </div>
                                                </div>
                                            </article>
                                        );
                                    })}
                                </div>

                                <p className="text-[12px] text-[var(--mut)]">
                                    {t('Committed charge is estimated from the rate card: zone Dhaka means Inside, anything else Outside; weight assumed up to 0.5 kg.')}
                                </p>
                            </div>
                        )}
                    </Card>
                )}

                {tab === 'COD Receivable' && (
                    <Card
                        title={t('COD Receivable')}
                        subtitle={t('Money couriers have collected on delivered parcels but not paid yet, grouped by waiting age')}
                    >
                        {bucketList.length > 0 && (
                            <div className="dlv-bucket-grid">
                                {bucketList.map(([k, v]) => (
                                    <div key={k} className="dlv-bucket-card">
                                        <b className="sn-num">{fmt(v)}</b>
                                        <span className="sn-num">{toLocaleDigits(k)} {t('days')}</span>
                                    </div>
                                ))}
                            </div>
                        )}

                        {(receivables || []).length === 0 ? (
                            <EmptyState
                                icon={CheckCircle2}
                                title={t('Nothing is owed right now')}
                                description={t('All delivered parcels have been fully settled.')}
                            />
                        ) : (
                            <>
                                <div className="ord-table-wrap">
                                    <table className="ord-tbl">
                                        <thead>
                                            <tr>
                                                <th>{t('Invoice')}</th>
                                                <th>{t('Courier')}</th>
                                                <th>{t('COD')}</th>
                                                <th>{t('Charge')}</th>
                                                <th>{t('Payable')}</th>
                                                <th>{t('Paid')}</th>
                                                <th>{t('Difference')}</th>
                                                <th>{t('Age')}</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            {receivables.map((r, i) => (
                                                <tr key={`${r.invoice}-${i}`}>
                                                    <td className="sn-mono font-bold">
                                                        <span className="inline-flex items-center gap-1">
                                                            {r.invoice}
                                                            <CopyButton value={r.invoice} compact />
                                                        </span>
                                                    </td>
                                                    <td><CourierChip name={r.courier} compact /></td>
                                                    <td className="sn-num">{fmt(r.cod)}</td>
                                                    <td className="sn-num text-[var(--mut)]">{fmt(r.committed_charge)}</td>
                                                    <td className="sn-num font-bold">{fmt(r.expected)}</td>
                                                    <td className="sn-num font-bold text-[var(--ok)]">{fmt(r.settled)}</td>
                                                    <td className={`sn-num font-bold ${r.difference < 0 ? 'text-[var(--bad)]' : ''}`}>
                                                        {fmt(r.difference)}
                                                    </td>
                                                    <td><span className="dlv-age-pill sn-num">{toLocaleDigits(r.bucket)} {t('days')}</span></td>
                                                </tr>
                                            ))}
                                        </tbody>
                                    </table>
                                </div>

                                <div className="ord-mobile-list">
                                    {receivables.map((r, i) => (
                                        <div key={`${r.invoice}-${i}`} className="ord-mob-card">
                                            <div className="ord-mcard-top">
                                                <div>
                                                    <div className="sn-mono font-extrabold text-[13.5px]">{r.invoice}</div>
                                                    <div className="mt-1"><CourierChip name={r.courier} compact /></div>
                                                </div>
                                                <span className="dlv-age-pill sn-num">{toLocaleDigits(r.bucket)}d</span>
                                            </div>
                                            <div className="ord-mcard-grid">
                                                <div>
                                                    <div className="text-[11px] font-bold text-[var(--mut)]">{t('COD')}</div>
                                                    <div className="text-[13px] font-bold sn-num">{fmt(r.cod)}</div>
                                                </div>
                                                <div>
                                                    <div className="text-[11px] font-bold text-[var(--mut)]">{t('Charge')}</div>
                                                    <div className="text-[13px] font-bold sn-num">{fmt(r.committed_charge)}</div>
                                                </div>
                                                <div>
                                                    <div className="text-[11px] font-bold text-[var(--mut)]">{t('Payable')}</div>
                                                    <div className="text-[13px] font-bold sn-num">{fmt(r.expected)}</div>
                                                </div>
                                                <div>
                                                    <div className="text-[11px] font-bold text-[var(--mut)]">{t('Paid')}</div>
                                                    <div className="text-[13px] font-bold sn-num text-[var(--ok)]">{fmt(r.settled)}</div>
                                                </div>
                                            </div>
                                        </div>
                                    ))}
                                </div>
                            </>
                        )}
                    </Card>
                )}

                {tab === 'Differences' && (
                    <Card
                        title={t('Differences')}
                        subtitle={t('Parcels paid less than expected. Differences open after 3 days appear in the Work Inbox.')}
                    >
                        {(differences || []).length === 0 ? (
                            <EmptyState
                                icon={CheckCircle2}
                                title={t('No differences — every parcel matches')}
                                description={t('All courier settlements match committed rate-card charges.')}
                            />
                        ) : (
                            <>
                                <div className="ord-table-wrap">
                                    <table className="ord-tbl">
                                        <thead>
                                            <tr>
                                                <th>{t('Invoice')}</th>
                                                <th>{t('Courier')}</th>
                                                <th>{t('Type')}</th>
                                                <th>{t('Severity')}</th>
                                                <th>{t('Payable')}</th>
                                                <th>{t('Paid')}</th>
                                                <th>{t('Difference')}</th>
                                                <th>{t('Status')}</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            {differences.map((d, i) => (
                                                <tr key={`${d.invoice}-${i}`}>
                                                    <td className="sn-mono font-bold">{d.invoice}</td>
                                                    <td><CourierChip name={d.courier} compact /></td>
                                                    <td>{t(d.type)}</td>
                                                    <td>
                                                        <span className={`ord-chip ${d.severity === 'High' ? 'is-bad' : d.severity === 'Medium' ? 'is-warn' : ''}`}>
                                                            {t(d.severity)}
                                                        </span>
                                                    </td>
                                                    <td className="sn-num font-bold">{fmt(d.expected)}</td>
                                                    <td className="sn-num">{fmt(d.actual)}</td>
                                                    <td className="sn-num font-bold text-[var(--bad)]">{fmt(d.difference)}</td>
                                                    <td>
                                                        <span className={`ord-chip ${d.state === 'Disputed' ? 'is-bad' : 'is-warn'}`}>
                                                            {t(d.state || 'Still open')}
                                                        </span>
                                                    </td>
                                                </tr>
                                            ))}
                                        </tbody>
                                    </table>
                                </div>

                                <div className="ord-mobile-list">
                                    {differences.map((d, i) => (
                                        <div key={`${d.invoice}-${i}`} className="ord-mcard is-st-returned">
                                            <div className="ord-mcard-head">
                                                <div>
                                                    <div className="sn-mono font-extrabold text-[13.5px]">{d.invoice}</div>
                                                    <div className="mt-1"><CourierChip name={d.courier} compact /></div>
                                                </div>
                                                <span className={`ord-chip ${d.severity === 'High' ? 'is-bad' : 'is-warn'}`}>{t(d.severity)}</span>
                                            </div>
                                            <div className="ord-mcard-body">
                                                <div className="text-[12.5px] font-semibold">{t(d.type)}</div>
                                                <div className="ord-mcard-grid">
                                                    <div>
                                                        <div className="text-[11px] text-[var(--mut)]">{t('Payable')}</div>
                                                        <div className="font-bold sn-num">{fmt(d.expected)}</div>
                                                    </div>
                                                    <div>
                                                        <div className="text-[11px] text-[var(--mut)]">{t('Paid')}</div>
                                                        <div className="font-bold sn-num">{fmt(d.actual)}</div>
                                                    </div>
                                                    <div>
                                                        <div className="text-[11px] text-[var(--mut)]">{t('Difference')}</div>
                                                        <div className="font-bold sn-num text-[var(--bad)]">{fmt(d.difference)}</div>
                                                    </div>
                                                    <div>
                                                        <div className="text-[11px] text-[var(--mut)]">{t('Status')}</div>
                                                        <div className="font-bold">{t(d.state || 'Still open')}</div>
                                                    </div>
                                                </div>
                                            </div>
                                        </div>
                                    ))}
                                </div>
                            </>
                        )}
                    </Card>
                )}

                {tab === 'Reconciliation' && (
                    <Card
                        title={t('Reconciliation')}
                        subtitle={t('Expected payable uses the Settings rate card (Inside Dhaka vs Outside Dhaka, up to 0.5 kg)')}
                    >
                        {Object.keys(recon).length === 0 ? (
                            <EmptyState
                                icon={Scale}
                                title={t('Nothing to reconcile yet')}
                                description={t('Reconciliation rows appear as courier settlements arrive.')}
                            />
                        ) : (
                            <div className="ord-table-wrap">
                                <table className="ord-tbl">
                                    <thead>
                                        <tr>
                                            <th>{t('Courier')}</th>
                                            <th>{t('COD')}</th>
                                            <th>{t('Charge')}</th>
                                            <th>{t('Payable')}</th>
                                            <th>{t('Paid')}</th>
                                            <th>{t('Difference')}</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        {Object.entries(recon).map(([k, v]) => (
                                            <tr key={k}>
                                                <td><CourierChip name={k} compact /></td>
                                                <td className="sn-num">{fmt(v.cod)}</td>
                                                <td className="sn-num text-[var(--mut)]">{fmt(v.charge)}</td>
                                                <td className="sn-num font-bold">{fmt(v.expected)}</td>
                                                <td className="sn-num font-bold text-[var(--ok)]">{fmt(v.settled)}</td>
                                                <td className={`sn-num font-bold ${v.settled - v.expected < 0 ? 'text-[var(--bad)]' : ''}`}>
                                                    {fmt(v.settled - v.expected)}
                                                </td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </div>
                        )}
                    </Card>
                )}

                {tab === 'Rate Card' && (
                    <Card
                        title={t('Rate Card')}
                        subtitle={t('The delivery charge each connected courier takes, synced from Settings → Courier')}
                    >
                        {connectedRatecard.length === 0 ? (
                            <EmptyState
                                icon={FileSpreadsheet}
                                title={t('No couriers configured yet')}
                                description={t('Add a courier connection in Settings to set Inside and Outside Dhaka delivery charges.')}
                            />
                        ) : (
                            <>
                                <div className="ord-table-wrap">
                                    <table className="ord-tbl">
                                        <thead>
                                            <tr>
                                                <th>{t('Courier')}</th>
                                                <th>{t('Class')}</th>
                                                <th>{t('Inside Dhaka')}</th>
                                                <th>{t('Outside Dhaka')}</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            {connectedRatecard.map((m) => (
                                                <tr key={m.key}>
                                                    <td><CourierChip name={m.label} /></td>
                                                    <td><span className="ord-chip">{m.class || '—'}</span></td>
                                                    <td className="sn-num font-bold">{fmt(m.charge_inside)}</td>
                                                    <td className="sn-num font-bold">{fmt(m.charge_outside)}</td>
                                                </tr>
                                            ))}
                                        </tbody>
                                    </table>
                                </div>

                                <div className="ord-mobile-list">
                                    {connectedRatecard.map((m) => (
                                        <div key={m.key} className="ord-mob-card">
                                            <div className="ord-mcard-top">
                                                <CourierChip name={m.label} />
                                                <span className="ord-chip">{t('Class')} {m.class || '—'}</span>
                                            </div>
                                            <div className="ord-mcard-grid">
                                                <div>
                                                    <div className="text-[11px] font-bold text-[var(--mut)]">{t('Inside Dhaka')}</div>
                                                    <div className="text-[14px] font-extrabold sn-num">{fmt(m.charge_inside)}</div>
                                                </div>
                                                <div>
                                                    <div className="text-[11px] font-bold text-[var(--mut)]">{t('Outside Dhaka')}</div>
                                                    <div className="text-[14px] font-extrabold sn-num">{fmt(m.charge_outside)}</div>
                                                </div>
                                            </div>
                                        </div>
                                    ))}
                                </div>
                            </>
                        )}
                    </Card>
                )}

                {tab === 'Issues' && (
                    <Card
                        title={t('Issues')}
                        subtitle={t('Open settlement discrepancies grouped by issue type')}
                    >
                        <div className="ord-table-wrap">
                            <table className="ord-tbl">
                                <thead>
                                    <tr>
                                        <th>{t('Issue Type')}</th>
                                        <th>{t('Open')}</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {ISSUE_TYPES.map((x) => {
                                        const count = issueCounts[x] || 0;
                                        return (
                                            <tr key={x}>
                                                <td className="font-semibold flex items-center gap-2">
                                                    <AlertTriangle size={14} className={count > 0 ? 'text-[var(--warn)]' : 'text-[var(--mut)]'} aria-hidden="true" />
                                                    <span>{t(x)}</span>
                                                </td>
                                                <td>
                                                    <span className={`ord-chip sn-num ${count > 0 ? 'is-warn' : ''}`}>
                                                        {fmtInt(count)}
                                                    </span>
                                                </td>
                                            </tr>
                                        );
                                    })}
                                </tbody>
                            </table>
                        </div>
                    </Card>
                )}
            </div>
        </AppLayout>
    );
}
