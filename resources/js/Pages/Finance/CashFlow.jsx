import React, { useMemo, useState } from 'react';
import { Head, router } from '@inertiajs/react';
import {
    Lock,
    CalendarDays,
    ListFilter,
    RotateCcw,
    TrendingUp,
    TrendingDown,
    ArrowUpDown,
    Ban,
    FileText,
} from 'lucide-react';
import AppLayout from '@/Layouts/AppLayout';
import { t } from '@/lib/i18n';
import { confirmDialog } from '@/lib/confirm';
import EntrySheet, { FinActions, fmtMoney, fmtSigned } from './EntrySheet';
import { normalizeTransactionList, reconcileCashFlowDays } from '@/lib/step12Modules';

const SOURCE_LABELS = {
    manual: 'Manual entry',
    order: 'Order / POS',
    courier: 'Courier COD',
    supplier: 'Supplier',
    payroll: 'Payroll',
    system: 'System',
};

export default function FinanceCashFlow({
    tab = 'ledger',
    days = [],
    list = [],
    filters = {},
    accounts = [],
    categories = [],
    closedThrough,
}) {
    const [sheet, setSheet] = useState(null);
    const activeTab = tab === 'activity' ? 'activity' : 'ledger';
    const rows = useMemo(() => normalizeTransactionList(list), [list]);
    const daysSummary = useMemo(() => reconcileCashFlowDays(days), [days]);

    const liveRows = useMemo(() => rows.filter((x) => !x.voided), [rows]);
    const listInTotal = useMemo(() => liveRows.filter((x) => x.direction === 'in').reduce((s, x) => s + Number(x.amount || 0), 0), [liveRows]);
    const listOutTotal = useMemo(() => liveRows.filter((x) => x.direction === 'out').reduce((s, x) => s + Number(x.amount || 0), 0), [liveRows]);

    const go = (extra) => {
        router.get('/finance/cash-flow', { tab: activeTab, ...filters, ...extra }, { preserveScroll: true });
    };

    const hasActiveFilters = Boolean(filters?.account || filters?.category || filters?.direction || filters?.source);

    const voidTxn = async (x) => {
        const ok = await confirmDialog(
            `${t('Void this entry?')} ${fmtMoney(x.amount)} — ${x.category || x.account}. ${t('The original row stays crossed out for audit history and balances adjust back.')}`,
        );
        if (!ok) return;
        router.post(`/finance/transactions/${x.id}/void`, {}, { preserveScroll: true });
    };

    const closeMonth = async () => {
        const ok = await confirmDialog(
            `${t('Lock previous month?')} ${t('No entries can be edited or added before the lock date. This protects your past accounting.')}`,
        );
        if (!ok) return;
        router.post('/finance/close-month', {}, { preserveScroll: true });
    };

    return (
        <AppLayout title={t('Cash flow')}>
            <Head title={t('Cash flow')} />

            <div className="fin-page">
                <header className="fin-head">
                    <div>
                        <h1>{t('Cash flow')}</h1>
                        <p className="muted">
                            {t('Daily money coming in vs going out across every account, plus the full audit ledger.')}
                        </p>
                    </div>
                    <FinActions onOpen={(k) => setSheet(k)} />
                </header>

                {/* Tabs + Lock Month */}
                <div className="fin-toolbar">
                    <div className="fin-period-group" role="tablist" aria-label={t('Cash flow views')}>
                        <button
                            type="button"
                            role="tab"
                            aria-selected={activeTab === 'ledger'}
                            className={`fin-seg-btn ${activeTab === 'ledger' ? 'active' : ''}`}
                            onClick={() => go({ tab: 'ledger' })}
                        >
                            <FileText size={14} strokeWidth={2} />
                            <span>{t('Cash ledger')}</span>
                        </button>
                        <button
                            type="button"
                            role="tab"
                            aria-selected={activeTab === 'activity'}
                            className={`fin-seg-btn ${activeTab === 'activity' ? 'active' : ''}`}
                            onClick={() => go({ tab: 'activity' })}
                        >
                            <CalendarDays size={14} strokeWidth={2} />
                            <span>{t('7-day summary')}</span>
                        </button>
                    </div>

                    <div className="fin-quick-nav">
                        {closedThrough && (
                            <span className="fin-lock-tag">
                                <Lock size={13} strokeWidth={2} aria-hidden="true" />
                                <span>{t('Locked through')} {closedThrough}</span>
                            </span>
                        )}
                        <button type="button" className="btn ghost sm" onClick={closeMonth}>
                            <Lock size={13} strokeWidth={2} aria-hidden="true" />
                            <span>{t('Lock previous month')}</span>
                        </button>
                    </div>
                </div>

                {/* 7-Day Visual Bar Chart + Summary KPIs (matches the 7-day table 1:1) */}
                {days.length > 0 && (
                    <section className="fin-stack">
                        <div className="fin-kpi-grid fin-kpi-3">
                            <div className="card fin-kpi-card tone-ok">
                                <div className="fin-kpi-top">
                                    <span className="fin-kpi-label">{t('7-day money in')}</span>
                                    <TrendingUp size={16} strokeWidth={2} />
                                </div>
                                <div className="fin-kpi-val pos">+{fmtMoney(daysSummary.totalIn)}</div>
                                <div className="fin-kpi-meta">{days.length} {t('days reconciled')}</div>
                            </div>
                            <div className="card fin-kpi-card">
                                <div className="fin-kpi-top">
                                    <span className="fin-kpi-label">{t('7-day money out')}</span>
                                    <TrendingDown size={16} strokeWidth={2} />
                                </div>
                                <div className="fin-kpi-val neg">−{fmtMoney(daysSummary.totalOut)}</div>
                                <div className="fin-kpi-meta">{t('Expenses, payroll & supplier payouts')}</div>
                            </div>
                            <div className={`card fin-kpi-card ${daysSummary.totalNet < 0 ? 'tone-bad' : 'tone-ok'}`}>
                                <div className="fin-kpi-top">
                                    <span className="fin-kpi-label">{t('7-day net movement')}</span>
                                    <ArrowUpDown size={16} strokeWidth={2} />
                                </div>
                                <div className={`fin-kpi-val ${daysSummary.totalNet < 0 ? 'neg' : 'pos'}`}>
                                    {fmtSigned(daysSummary.totalNet)}
                                </div>
                                <div className="fin-kpi-meta">{t('Money in minus money out')}</div>
                            </div>
                        </div>

                        <div className="card fin-card">
                            <div className="fin-card-head">
                                <div>
                                    <h3>{t('7-day cash in vs cash out')}</h3>
                                    <p className="muted">{t('Chart values match the daily summary table below exactly')}</p>
                                </div>
                                <div className="fin-chart-legend">
                                    <span><i className="dot in" /> {t('In')}</span>
                                    <span><i className="dot out" /> {t('Out')}</span>
                                </div>
                            </div>

                            <div className="fin-bar-chart" role="img" aria-label={t('7-day cash in versus cash out chart')}>
                                {days.map((d) => {
                                    const inPct = Math.max(4, Math.round((Number(d.in || 0) / daysSummary.maxBar) * 100));
                                    const outPct = Math.max(4, Math.round((Number(d.out || 0) / daysSummary.maxBar) * 100));
                                    const shortDate = String(d.date || '').slice(5);
                                    return (
                                        <div key={d.date} className="fin-bar-col">
                                            <div className="fin-bar-pair">
                                                <div
                                                    className="fin-bar in"
                                                    style={{ height: `${inPct}%` }}
                                                    title={`${d.date} ${t('In')}: ${fmtMoney(d.in)}`}
                                                />
                                                <div
                                                    className="fin-bar out"
                                                    style={{ height: `${outPct}%` }}
                                                    title={`${d.date} ${t('Out')}: ${fmtMoney(d.out)}`}
                                                />
                                            </div>
                                            <div className="fin-bar-lbl">{shortDate}</div>
                                            <div className={`fin-bar-net ${Number(d.net) < 0 ? 'neg' : 'pos'}`}>
                                                {fmtSigned(d.net)}
                                            </div>
                                        </div>
                                    );
                                })}
                            </div>
                        </div>
                    </section>
                )}

                {activeTab === 'activity' ? (
                    <section className="card fin-card">
                        <div className="fin-card-head">
                            <div>
                                <h3>{t('Daily cash flow breakdown')}</h3>
                                <p className="muted">{t('Every day satisfies In − Out = Net')}</p>
                            </div>
                        </div>
                        {days.length === 0 ? (
                            <p className="muted">{t('No daily activity recorded yet.')}</p>
                        ) : (
                            <>
                                <div className="fin-table-wrap">
                                    <table className="table">
                                        <thead>
                                            <tr>
                                                <th>{t('Date')}</th>
                                                <th className="num">{t('Money in')}</th>
                                                <th className="num">{t('Money out')}</th>
                                                <th className="num">{t('Net movement')}</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            {days.map((d) => (
                                                <tr key={d.date}>
                                                    <td className="num"><strong>{d.date}</strong></td>
                                                    <td className="num pos">+{fmtMoney(d.in)}</td>
                                                    <td className="num neg">−{fmtMoney(d.out)}</td>
                                                    <td className={`num fin-amt ${Number(d.net) < 0 ? 'neg' : 'pos'}`}>
                                                        {fmtSigned(d.net)}
                                                    </td>
                                                </tr>
                                            ))}
                                        </tbody>
                                        <tfoot>
                                            <tr>
                                                <th>{t('7-day total')}</th>
                                                <th className="num pos">+{fmtMoney(daysSummary.totalIn)}</th>
                                                <th className="num neg">−{fmtMoney(daysSummary.totalOut)}</th>
                                                <th className={`num ${daysSummary.totalNet < 0 ? 'neg' : 'pos'}`}>
                                                    {fmtSigned(daysSummary.totalNet)}
                                                </th>
                                            </tr>
                                        </tfoot>
                                    </table>
                                </div>

                                <div className="fin-mobile-cards">
                                    {days.map((d) => (
                                        <div key={d.date} className="fin-m-card">
                                            <div className="fin-m-top">
                                                <strong>{d.date}</strong>
                                                <span className={`fin-amt ${Number(d.net) < 0 ? 'neg' : 'pos'}`}>
                                                    {fmtSigned(d.net)}
                                                </span>
                                            </div>
                                            <div className="fin-m-sub">
                                                <span className="pos">{t('In')}: +{fmtMoney(d.in)}</span>
                                                <span className="neg">{t('Out')}: −{fmtMoney(d.out)}</span>
                                            </div>
                                        </div>
                                    ))}
                                </div>
                            </>
                        )}
                    </section>
                ) : (
                    <section className="card fin-card">
                        <div className="fin-card-head">
                            <div>
                                <h3>{t('Transaction ledger')}</h3>
                                <p className="muted">
                                    {t('Live rows shown')}: {liveRows.length} · <span className="pos">+{fmtMoney(listInTotal)}</span> / <span className="neg">−{fmtMoney(listOutTotal)}</span>
                                </p>
                            </div>
                            {hasActiveFilters && (
                                <button
                                    type="button"
                                    className="btn ghost sm"
                                    onClick={() => go({ account: '', category: '', direction: '', source: '' })}
                                >
                                    <RotateCcw size={13} />
                                    <span>{t('Clear filters')}</span>
                                </button>
                            )}
                        </div>

                        {/* Filter bar */}
                        <div className="fin-filter-bar" role="region" aria-label={t('Filter transactions')}>
                            <span className="fin-filter-ico" aria-hidden="true">
                                <ListFilter size={15} />
                            </span>
                            <select
                                aria-label={t('Filter by account')}
                                value={filters.account || ''}
                                onChange={(e) => go({ account: e.target.value })}
                            >
                                <option value="">{t('All accounts')}</option>
                                {accounts.map((a) => (
                                    <option key={a.id} value={a.id}>{a.name}</option>
                                ))}
                            </select>
                            <select
                                aria-label={t('Filter by category')}
                                value={filters.category || ''}
                                onChange={(e) => go({ category: e.target.value })}
                            >
                                <option value="">{t('All categories')}</option>
                                {categories.map((c) => (
                                    <option key={c.id} value={c.id}>{c.name}</option>
                                ))}
                            </select>
                            <select
                                aria-label={t('Filter by direction')}
                                value={filters.direction || ''}
                                onChange={(e) => go({ direction: e.target.value })}
                            >
                                <option value="">{t('In & Out')}</option>
                                <option value="in">{t('Money in')}</option>
                                <option value="out">{t('Money out')}</option>
                            </select>
                            <select
                                aria-label={t('Filter by source')}
                                value={filters.source || ''}
                                onChange={(e) => go({ source: e.target.value })}
                            >
                                <option value="">{t('All sources')}</option>
                                <option value="manual">{t('Manual entry')}</option>
                                <option value="order">{t('Order / POS')}</option>
                                <option value="courier">{t('Courier COD')}</option>
                                <option value="supplier">{t('Supplier')}</option>
                                <option value="payroll">{t('Payroll')}</option>
                            </select>
                        </div>

                        {rows.length === 0 ? (
                            <div className="fin-empty">
                                <FileText size={26} strokeWidth={1.6} />
                                <h4>{t('No matching transactions')}</h4>
                                <p className="muted">{t('Try clearing filters or add a new income/expense entry.')}</p>
                            </div>
                        ) : (
                            <>
                                <div className="fin-table-wrap">
                                    <table className="table">
                                        <thead>
                                            <tr>
                                                <th>{t('Date')}</th>
                                                <th>{t('Account')}</th>
                                                <th>{t('Category')}</th>
                                                <th>{t('Source')}</th>
                                                <th>{t('Note')}</th>
                                                <th className="num">{t('Amount')}</th>
                                                {filters.account && <th className="num">{t('Running balance')}</th>}
                                                <th className="num">{t('Action')}</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            {rows.map((x) => (
                                                <tr key={x.id} className={x.voided ? 'fin-row-void' : ''}>
                                                    <td className="num">{x.date}</td>
                                                    <td><strong>{x.account}</strong></td>
                                                    <td><span className="fin-cat-tag">{x.category || '—'}</span></td>
                                                    <td className="muted">{t(SOURCE_LABELS[x.source] || x.source || 'Manual entry')}</td>
                                                    <td className="muted">{x.note || '—'}</td>
                                                    <td className={`num fin-amt ${x.direction === 'in' ? 'pos' : 'neg'}`}>
                                                        {x.direction === 'in' ? '+' : '−'}{fmtMoney(x.amount)}
                                                    </td>
                                                    {filters.account && (
                                                        <td className="num">{x.balance != null ? fmtMoney(x.balance) : '—'}</td>
                                                    )}
                                                    <td className="num">
                                                        {!x.voided && x.source === 'manual' ? (
                                                            <button type="button" className="btn ghost sm" onClick={() => voidTxn(x)}>
                                                                <Ban size={12} />
                                                                <span>{t('Void')}</span>
                                                            </button>
                                                        ) : x.voided ? (
                                                            <span className="fin-void-badge">{t('Voided')}</span>
                                                        ) : (
                                                            <span className="muted">—</span>
                                                        )}
                                                    </td>
                                                </tr>
                                            ))}
                                        </tbody>
                                    </table>
                                </div>

                                <div className="fin-mobile-cards">
                                    {rows.map((x) => (
                                        <div key={x.id} className={`fin-m-card ${x.voided ? 'fin-row-void' : ''}`}>
                                            <div className="fin-m-top">
                                                <strong>{x.category || x.account}</strong>
                                                <span className={`fin-amt ${x.direction === 'in' ? 'pos' : 'neg'}`}>
                                                    {x.direction === 'in' ? '+' : '−'}{fmtMoney(x.amount)}
                                                </span>
                                            </div>
                                            <div className="fin-m-sub">
                                                <span>{x.account} · {t(SOURCE_LABELS[x.source] || x.source || 'Manual entry')}</span>
                                                <span>{x.date}</span>
                                            </div>
                                            {x.note && <div className="fin-m-note">{x.note}</div>}
                                            <div className="fin-m-actions">
                                                {x.voided ? (
                                                    <span className="fin-void-badge">{t('Voided')}</span>
                                                ) : x.source === 'manual' ? (
                                                    <button type="button" className="btn ghost sm" onClick={() => voidTxn(x)}>
                                                        <Ban size={12} />
                                                        <span>{t('Void')}</span>
                                                    </button>
                                                ) : null}
                                            </div>
                                        </div>
                                    ))}
                                </div>
                            </>
                        )}
                    </section>
                )}
            </div>

            <EntrySheet
                open={!!sheet}
                initialKind={sheet || 'expense'}
                accounts={accounts}
                categories={categories}
                onClose={() => setSheet(null)}
            />
        </AppLayout>
    );
}
