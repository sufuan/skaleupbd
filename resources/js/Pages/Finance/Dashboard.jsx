import React, { useMemo, useState } from 'react';
import { Head, Link, router, useForm } from '@inertiajs/react';
import {
    Wallet,
    TrendingUp,
    TrendingDown,
    Truck,
    AlertTriangle,
    CheckCircle2,
    ChevronDown,
    ChevronUp,
    ArrowRight,
    Landmark,
    Smartphone,
    Banknote,
    ShieldCheck,
    FileSpreadsheet,
    Receipt,
    Info,
    Scale,
} from 'lucide-react';
import AppLayout from '@/Layouts/AppLayout';
import ModuleSettingsShortcut from '@/Components/ModuleSettingsShortcut';
import { t } from '@/lib/i18n';
import EntrySheet, { FinActions, fmtMoney, fmtSigned } from './EntrySheet';
import { reconcileCodBridge, sumAccountBalances } from '@/lib/step12Modules';

const PERIODS = [
    ['today', 'Today'],
    ['week', 'This week'],
    ['month', 'This month'],
    ['last_month', 'Last month'],
];

const accountIcon = (type) => {
    if (type === 'bank') return Landmark;
    if (type === 'mobile') return Smartphone;
    return Banknote;
};

function SetupWizard() {
    const [step, setStep] = useState(1);
    const cash = useForm({ name: 'Shop Cash Drawer', type: 'cash', opening_balance: 0 });
    const mob = useForm({ name: 'bKash Merchant', type: 'mobile', opening_balance: 0 });
    const bank = useForm({ name: 'Business Bank', type: 'bank', opening_balance: 0 });

    const submitCash = (e) => {
        e.preventDefault();
        cash.post('/finance/accounts', { preserveScroll: true, onSuccess: () => setStep(2) });
    };
    const submitMob = (e) => {
        e.preventDefault();
        mob.post('/finance/accounts', { preserveScroll: true, onSuccess: () => setStep(3) });
    };
    const submitBank = (e) => {
        e.preventDefault();
        bank.post('/finance/accounts', { preserveScroll: true, onSuccess: () => router.reload() });
    };

    return (
        <div className="fin-wizard-wrap">
            <div className="card fin-wizard-card">
                <div className="fin-wizard-steps" aria-label={t('Setup progress')}>
                    {[1, 2, 3].map((n) => (
                        <div key={n} className={`fin-wiz-step ${step === n ? 'active' : step > n ? 'done' : ''}`}>
                            <span className="fin-wiz-num">{n}</span>
                            <span>{n === 1 ? t('Cash in hand') : n === 2 ? t('bKash / Nagad') : t('Bank account')}</span>
                        </div>
                    ))}
                </div>

                <div className="fin-rule-note" style={{ marginTop: 14 }}>
                    <Info size={15} strokeWidth={2} aria-hidden="true" />
                    <span>
                        {t('Opening balances record money you already had before Scalenow. They are never counted as new sales or profit.')}
                    </span>
                </div>

                {step === 1 && (
                    <form onSubmit={submitCash} className="fin-wiz-form">
                        <h2>{t('How much cash is in your shop drawer today?')}</h2>
                        <p className="muted">{t('This sets your starting Cash balance. You can adjust it any time.')}</p>
                        <div className="fin-form-grid">
                            <div className="fin-field">
                                <label htmlFor="wiz-cash-name">{t('Account name')}</label>
                                <input id="wiz-cash-name" value={cash.data.name} onChange={(e) => cash.setData('name', e.target.value)} required />
                            </div>
                            <div className="fin-field">
                                <label htmlFor="wiz-cash-bal">{t('Opening balance')} (৳)</label>
                                <input
                                    id="wiz-cash-bal"
                                    type="number"
                                    min="0"
                                    step="1"
                                    value={cash.data.opening_balance}
                                    onChange={(e) => cash.setData('opening_balance', e.target.value)}
                                />
                            </div>
                        </div>
                        <div className="fin-wiz-actions">
                            <button type="submit" className="btn primary" disabled={cash.processing}>
                                <span>{t('Save & continue')}</span>
                                <ArrowRight size={15} strokeWidth={2} />
                            </button>
                        </div>
                    </form>
                )}

                {step === 2 && (
                    <form onSubmit={submitMob} className="fin-wiz-form">
                        <h2>{t('Add your bKash or Nagad account')}</h2>
                        <p className="muted">{t('Where courier COD payouts or customer advances arrive. Skip if you do not use one.')}</p>
                        <div className="fin-form-grid">
                            <div className="fin-field">
                                <label htmlFor="wiz-mob-name">{t('Wallet name')}</label>
                                <input id="wiz-mob-name" value={mob.data.name} onChange={(e) => mob.setData('name', e.target.value)} required />
                            </div>
                            <div className="fin-field">
                                <label htmlFor="wiz-mob-bal">{t('Current balance')} (৳)</label>
                                <input
                                    id="wiz-mob-bal"
                                    type="number"
                                    min="0"
                                    step="1"
                                    value={mob.data.opening_balance}
                                    onChange={(e) => mob.setData('opening_balance', e.target.value)}
                                />
                            </div>
                        </div>
                        <div className="fin-wiz-actions">
                            <button type="button" className="btn ghost" onClick={() => setStep(3)}>{t('Skip for now')}</button>
                            <button type="submit" className="btn primary" disabled={mob.processing}>
                                <span>{t('Save & continue')}</span>
                                <ArrowRight size={15} strokeWidth={2} />
                            </button>
                        </div>
                    </form>
                )}

                {step === 3 && (
                    <form onSubmit={submitBank} className="fin-wiz-form">
                        <h2>{t('Add your business bank account')}</h2>
                        <p className="muted">{t('Where bank COD settlements or supplier transfers go. Skip if not needed yet.')}</p>
                        <div className="fin-form-grid">
                            <div className="fin-field">
                                <label htmlFor="wiz-bank-name">{t('Bank name')}</label>
                                <input id="wiz-bank-name" value={bank.data.name} onChange={(e) => bank.setData('name', e.target.value)} required />
                            </div>
                            <div className="fin-field">
                                <label htmlFor="wiz-bank-bal">{t('Current balance')} (৳)</label>
                                <input
                                    id="wiz-bank-bal"
                                    type="number"
                                    min="0"
                                    step="1"
                                    value={bank.data.opening_balance}
                                    onChange={(e) => bank.setData('opening_balance', e.target.value)}
                                />
                            </div>
                        </div>
                        <div className="fin-wiz-actions">
                            <button type="button" className="btn ghost" onClick={() => router.reload()}>{t('Skip & finish')}</button>
                            <button type="submit" className="btn primary" disabled={bank.processing}>
                                <CheckCircle2 size={15} strokeWidth={2} />
                                <span>{t('Finish setup')}</span>
                            </button>
                        </div>
                    </form>
                )}
            </div>
        </div>
    );
}

export default function FinanceDashboard({
    setupDone,
    canSee,
    period = 'month',
    accounts = [],
    categories = [],
    figures,
    bridge,
    dues = 0,
    totalCash = 0,
    inventoryValue = 0,
    supplierDue = 0,
    stalePayouts = 0,
    cashAccount,
    closingToday,
    dailyClosingOn,
    recent = [],
}) {
    const [sheet, setSheet] = useState(null);
    const [more, setMore] = useState(true);
    const [counted, setCounted] = useState(cashAccount ? String(cashAccount.balance) : '');

    const bridgeRec = useMemo(() => reconcileCodBridge(bridge || {}), [bridge]);
    const activeAccounts = useMemo(() => accounts.filter((a) => a.active !== false), [accounts]);
    const liveCashSum = useMemo(() => {
        if (activeAccounts.length > 0) return sumAccountBalances(activeAccounts);
        return Number(totalCash) || 0;
    }, [activeAccounts, totalCash]);

    const profitVal = Number(figures?.profit || 0);
    const isLoss = profitVal < 0;
    const countedNum = counted === '' ? null : Number(counted);
    const expectedCash = Number(cashAccount?.balance || 0);
    const cashDiff = countedNum != null && !Number.isNaN(countedNum) ? countedNum - expectedCash : null;

    const saveClose = (e) => {
        e.preventDefault();
        if (!cashAccount) return;
        router.post('/finance/daily-close', { account_id: cashAccount.id, counted: Number(counted || 0) }, { preserveScroll: true });
    };

    const setPeriod = (p) => router.get('/finance', { period: p }, { preserveScroll: true });

    return (
        <AppLayout title={t('Money & Finance')}>
            <Head title={t('Money & Finance')} />

            <div className="fin-page">
                <header className="fin-head">
                    <div>
                        <h1>{t('Money & Finance')}</h1>
                        <p className="muted">
                            {t('Real earnings from delivered orders, cash across accounts, courier COD waiting, and expenses.')}
                        </p>
                    </div>
                    <div className="flex items-center gap-2 flex-wrap">
                        <ModuleSettingsShortcut href="/settings?group=gateway" label="Finance Settings" className="sn-btn" />
                        {setupDone && <FinActions onOpen={(k) => setSheet(k)} />}
                    </div>
                </header>

                {!setupDone ? (
                    <SetupWizard />
                ) : !canSee ? (
                    <section className="fin-stack">
                        <div className="card fin-restricted-card">
                            <div className="fin-restricted-icon" aria-hidden="true">
                                <ShieldCheck size={20} strokeWidth={2} />
                            </div>
                            <div>
                                <h3>{t('Owner-only balances hidden')}</h3>
                                <p className="muted">
                                    {t('You can record shop expenses and income above. Account totals, profit, and P&L belong to the shop owner.')}
                                </p>
                            </div>
                        </div>

                        <div className="card fin-card">
                            <div className="fin-card-head">
                                <h3>{t('Recent entries')}</h3>
                            </div>
                            <RecentList recent={recent} />
                        </div>
                    </section>
                ) : (
                    <div className="fin-stack">
                        {/* Period + quick links bar */}
                        <div className="fin-toolbar">
                            <div className="fin-period-group" role="group" aria-label={t('Time period')}>
                                {PERIODS.map(([v, label]) => (
                                    <button
                                        key={v}
                                        type="button"
                                        className={`fin-seg-btn ${period === v ? 'active' : ''}`}
                                        onClick={() => setPeriod(v)}
                                    >
                                        {t(label)}
                                    </button>
                                ))}
                            </div>

                            <div className="fin-quick-nav">
                                <Link href="/finance/accounts" className="btn ghost sm">{t('Accounts')}</Link>
                                <Link href="/finance/cash-flow" className="btn ghost sm">{t('Cash flow')}</Link>
                                <Link href="/finance/income-expense" className="btn ghost sm">{t('Income & expense')}</Link>
                                <Link href="/reports" className="btn ghost sm">
                                    <FileSpreadsheet size={14} strokeWidth={2} aria-hidden="true" />
                                    <span>{t('Profit & loss')}</span>
                                </Link>
                            </div>
                        </div>

                        {/* Stale courier payout warning */}
                        {stalePayouts > 0 && (
                            <div className="fin-alert-banner warn" role="alert">
                                <div className="fin-alert-body">
                                    <AlertTriangle size={18} strokeWidth={2} aria-hidden="true" />
                                    <div>
                                        <strong>
                                            {stalePayouts} {stalePayouts > 1 ? t('courier payouts are overdue') : t('courier payout is overdue')}
                                        </strong>
                                        <p>
                                            {t('Delivered COD cash has been waiting with the courier for over 5 days.')}
                                        </p>
                                    </div>
                                </div>
                                <div className="fin-alert-actions">
                                    <Link href="/delivery/ledger" className="btn ghost sm">{t('Open courier ledger')}</Link>
                                    <button
                                        type="button"
                                        className="btn primary sm"
                                        onClick={() => router.post('/finance/payout-task', {}, { preserveScroll: true })}
                                    >
                                        {t('Create follow-up task')}
                                    </button>
                                </div>
                            </div>
                        )}

                        {/* 4 Hero KPI cards — every card clickable to its real source rows */}
                        <section className="fin-kpi-grid" aria-label={t('Key financial figures')}>
                            <Link href="/reports" className={`card fin-kpi-card ${isLoss ? 'tone-bad' : 'tone-ok'}`}>
                                <div className="fin-kpi-top">
                                    <span className="fin-kpi-label">{isLoss ? t('Net loss') : t('Real net profit')}</span>
                                    {isLoss ? <TrendingDown size={17} strokeWidth={2} /> : <TrendingUp size={17} strokeWidth={2} />}
                                </div>
                                <div className={`fin-kpi-val ${isLoss ? 'neg' : 'pos'}`}>
                                    {fmtSigned(profitVal)}
                                </div>
                                <div className="fin-kpi-meta">
                                    {isLoss
                                        ? t('Expenses & returns exceeded delivered sales')
                                        : `${figures?.margin ?? 0}% ${t('margin on')} ${figures?.deliveredOrders ?? 0} ${t('delivered orders')}`}
                                </div>
                            </Link>

                            <Link href="/finance/accounts" className="card fin-kpi-card">
                                <div className="fin-kpi-top">
                                    <span className="fin-kpi-label">{t('Total cash in accounts')}</span>
                                    <Wallet size={17} strokeWidth={2} />
                                </div>
                                <div className="fin-kpi-val">{fmtMoney(liveCashSum)}</div>
                                <div className="fin-kpi-meta">
                                    {activeAccounts.length} {t('active accounts')} · {t('View balances')}
                                </div>
                            </Link>

                            <Link href="/delivery/ledger" className="card fin-kpi-card tone-warn">
                                <div className="fin-kpi-top">
                                    <span className="fin-kpi-label">{t('Still with couriers (COD)')}</span>
                                    <Truck size={17} strokeWidth={2} />
                                </div>
                                <div className="fin-kpi-val">{fmtMoney(bridgeRec.still)}</div>
                                <div className="fin-kpi-meta">
                                    {bridgeRec.receivedPct}% {t('of net COD settled')} · {t('Open ledger')}
                                </div>
                            </Link>

                            <Link href="/finance/income-expense" className="card fin-kpi-card">
                                <div className="fin-kpi-top">
                                    <span className="fin-kpi-label">{t('Operating expenses')}</span>
                                    <Receipt size={17} strokeWidth={2} />
                                </div>
                                <div className="fin-kpi-val">{fmtMoney(figures?.expenses || 0)}</div>
                                <div className="fin-kpi-meta">
                                    {t('Ads, salary, rent, packaging')} · {t('See breakdown')}
                                </div>
                            </Link>
                        </section>

                        {/* Honest domain rules strip */}
                        <div className="fin-rule-note">
                            <Info size={15} strokeWidth={2} aria-hidden="true" />
                            <span>
                                {t('Revenue counts Delivered orders only (never pending). Scalenow points are not money. Opening balances before Scalenow are tracked separately from profit.')}
                            </span>
                        </div>

                        {/* COD Money Bridge + Accounts Split */}
                        <section className="fin-two-col">
                            {/* Where did your COD sales go? */}
                            <div className="card fin-card">
                                <div className="fin-card-head">
                                    <div>
                                        <h3>{t('Where your courier COD money is')}</h3>
                                        <p className="muted">{t('Delivered courier parcels only — shipped COD is Pending COD on the Dashboard, hand deliveries are already in cash')}</p>
                                    </div>
                                    <Link href="/delivery/ledger" className="fin-link-sm">
                                        <span>{t('Courier ledger')}</span>
                                        <ArrowRight size={13} />
                                    </Link>
                                </div>

                                <div className="fin-bridge-grid">
                                    <Link href="/orders" className="fin-bridge-step">
                                        <span className="fin-bridge-k">{t('Courier-delivered COD')}</span>
                                        <strong className="fin-bridge-v">{fmtMoney(bridgeRec.sales)}</strong>
                                    </Link>
                                    <Link href="/delivery/ledger" className="fin-bridge-step">
                                        <span className="fin-bridge-k">{t('Courier charges')}</span>
                                        <strong className="fin-bridge-v neg">−{fmtMoney(bridgeRec.charges)}</strong>
                                    </Link>
                                    <Link href="/finance/cash-flow" className="fin-bridge-step">
                                        <span className="fin-bridge-k">{t('Received in bank/cash')}</span>
                                        <strong className="fin-bridge-v pos">{fmtMoney(bridgeRec.received)}</strong>
                                    </Link>
                                    <Link href="/delivery/ledger" className="fin-bridge-step highlight">
                                        <span className="fin-bridge-k">{t('Still with courier')}</span>
                                        <strong className="fin-bridge-v warn">{fmtMoney(bridgeRec.still)}</strong>
                                    </Link>
                                </div>

                                <div className="fin-progress-wrap" aria-label={t('COD settlement progress')}>
                                    <div className="fin-progress-track">
                                        <div className="fin-progress-fill" style={{ width: `${bridgeRec.receivedPct}%` }} />
                                    </div>
                                    <div className="fin-progress-legend">
                                        <span>{bridgeRec.receivedPct}% {t('settled to your accounts')}</span>
                                        <span>{bridgeRec.chargePct}% {t('courier fee share')}</span>
                                    </div>
                                </div>
                            </div>

                            {/* Cash across accounts */}
                            <div className="card fin-card">
                                <div className="fin-card-head">
                                    <div>
                                        <h3>{t('Money by account')}</h3>
                                        <p className="muted">{t('Tap any account to open its cash ledger')}</p>
                                    </div>
                                    <Link href="/finance/accounts" className="fin-link-sm">
                                        <span>{t('Manage')}</span>
                                        <ArrowRight size={13} />
                                    </Link>
                                </div>

                                <div className="fin-acc-list">
                                    {activeAccounts.map((a) => {
                                        const Icon = accountIcon(a.type);
                                        const pct = liveCashSum > 0 ? Math.max(4, Math.round((Math.max(0, Number(a.balance || 0)) / liveCashSum) * 100)) : 0;
                                        return (
                                            <Link key={a.id} href={`/finance/cash-flow?account=${a.id}`} className="fin-acc-row">
                                                <div className="fin-acc-icon" aria-hidden="true">
                                                    <Icon size={16} strokeWidth={2} />
                                                </div>
                                                <div className="fin-acc-info">
                                                    <div className="fin-acc-top">
                                                        <span className="fin-acc-name">{a.name}</span>
                                                        <strong className={`fin-acc-bal ${Number(a.balance) < 0 ? 'neg' : ''}`}>
                                                            {fmtMoney(a.balance)}
                                                        </strong>
                                                    </div>
                                                    <div className="fin-mini-bar">
                                                        <div className="fin-mini-bar-fill" style={{ width: `${pct}%` }} />
                                                    </div>
                                                </div>
                                            </Link>
                                        );
                                    })}
                                    {activeAccounts.length === 0 && (
                                        <p className="muted">{t('No active accounts found.')}</p>
                                    )}
                                </div>
                            </div>
                        </section>

                        {/* Daily Cash Matching + Complete Profit & Dues Breakdown */}
                        <section className="fin-two-col">
                            {/* Profit & Dues Breakdown */}
                            <div className="card fin-card">
                                <div className="fin-card-head">
                                    <div>
                                        <h3>{t('Profit, dues & inventory snapshot')}</h3>
                                        <p className="muted">{t('Every figure opens its source screen')}</p>
                                    </div>
                                    <button
                                        type="button"
                                        className="btn ghost sm"
                                        onClick={() => setMore((m) => !m)}
                                        aria-expanded={more}
                                    >
                                        <span>{more ? t('Hide details') : t('See more')}</span>
                                        {more ? <ChevronUp size={14} /> : <ChevronDown size={14} />}
                                    </button>
                                </div>

                                {more && (
                                    <div className="fin-breakdown-list">
                                        <Link href="/orders" className="fin-bd-row">
                                            <span>{t('Delivered sales')}</span>
                                            <strong className="pos">{fmtMoney(figures?.sales || 0)}</strong>
                                        </Link>
                                        <Link href="/finance/income-expense?tab=income" className="fin-bd-row">
                                            <span>{t('Other income')}</span>
                                            <strong className="pos">{fmtSigned(figures?.otherIncome || 0)}</strong>
                                        </Link>
                                        <Link href="/reports/product" className="fin-bd-row">
                                            <span>{t('Product cost (COGS)')}</span>
                                            <strong className="neg">−{fmtMoney(figures?.productCost || 0)}</strong>
                                        </Link>
                                        <Link href="/delivery/ledger" className="fin-bd-row">
                                            <span>{t('Courier delivery charges')}</span>
                                            <strong className="neg">−{fmtMoney(figures?.courierCharges || 0)}</strong>
                                        </Link>
                                        <Link href="/delivery/ledger" className="fin-bd-row">
                                            <span>{t('Return / RTO loss')}</span>
                                            <strong className="neg">−{fmtMoney(figures?.returnLoss || 0)}</strong>
                                        </Link>
                                        <Link href="/finance/income-expense?tab=expense" className="fin-bd-row">
                                            <span>{t('Operating expenses (ads, salary, rent)')}</span>
                                            <strong className="neg">−{fmtMoney(figures?.expenses || 0)}</strong>
                                        </Link>
                                        <Link href="/reports" className="fin-bd-row total">
                                            <span>{isLoss ? t('Net loss') : t('Net profit')}</span>
                                            <strong className={isLoss ? 'neg' : 'pos'}>{fmtSigned(profitVal)}</strong>
                                        </Link>

                                        <div className="fin-bd-divider" />

                                        <Link href="/orders" className="fin-bd-row">
                                            <span>{t('Customer dues (owed to you)')}</span>
                                            <strong>{fmtMoney(dues)}</strong>
                                        </Link>
                                        <Link href="/suppliers" className="fin-bd-row">
                                            <span>{t('Supplier dues (you owe)')}</span>
                                            <strong className={Number(supplierDue) > 0 ? 'warn' : ''}>{fmtMoney(supplierDue)}</strong>
                                        </Link>
                                        <Link href="/inventory" className="fin-bd-row">
                                            <span>{t('Stock value in warehouse')}</span>
                                            <strong>{fmtMoney(inventoryValue)}</strong>
                                        </Link>
                                    </div>
                                )}
                            </div>

                            {/* Daily Cash Drawer Matching */}
                            {dailyClosingOn && cashAccount ? (
                                <div className="card fin-card">
                                    <div className="fin-card-head">
                                        <div>
                                            <h3>{t("Match today's cash drawer")}</h3>
                                            <p className="muted">
                                                {cashAccount.name} · {t('Expected in drawer')}: <strong>{fmtMoney(expectedCash)}</strong>
                                            </p>
                                        </div>
                                        <Scale size={18} strokeWidth={2} className="muted" aria-hidden="true" />
                                    </div>

                                    {closingToday ? (
                                        <div className={`fin-close-status ${Number(closingToday.diff) === 0 ? 'ok' : 'warn'}`}>
                                            <CheckCircle2 size={18} strokeWidth={2} />
                                            <div>
                                                <strong>
                                                    {Number(closingToday.diff) === 0
                                                        ? t('Cash drawer matched cleanly today')
                                                        : `${t('Difference recorded')}: ${fmtSigned(closingToday.diff)}`}
                                                </strong>
                                                <p>
                                                    {t('Counted')}: {fmtMoney(closingToday.counted)} · {t('Expected')}: {fmtMoney(closingToday.expected)}
                                                </p>
                                            </div>
                                        </div>
                                    ) : (
                                        <form onSubmit={saveClose} className="fin-close-form">
                                            <div className="fin-field">
                                                <label htmlFor="fin-cash-counted">{t('Cash counted in drawer right now')} (৳)</label>
                                                <input
                                                    id="fin-cash-counted"
                                                    type="number"
                                                    step="1"
                                                    value={counted}
                                                    onChange={(e) => setCounted(e.target.value)}
                                                    required
                                                />
                                            </div>
                                            {cashDiff !== null && (
                                                <div className={`fin-close-diff ${cashDiff === 0 ? 'ok' : 'warn'}`}>
                                                    {cashDiff === 0
                                                        ? t('Exact match — ৳0 difference')
                                                        : `${t('Difference')}: ${fmtSigned(cashDiff)}`}
                                                </div>
                                            )}
                                            <button type="submit" className="btn primary">
                                                <CheckCircle2 size={15} strokeWidth={2} />
                                                <span>{t('Record daily match')}</span>
                                            </button>
                                        </form>
                                    )}
                                </div>
                            ) : (
                                <div className="card fin-card">
                                    <div className="fin-card-head">
                                        <h3>{t('Quick finance shortcuts')}</h3>
                                    </div>
                                    <div className="fin-breakdown-list">
                                        <Link href="/reports" className="fin-bd-row">
                                            <span>{t('Full Profit & Loss statement')}</span>
                                            <ArrowRight size={15} />
                                        </Link>
                                        <Link href="/finance/cash-flow" className="fin-bd-row">
                                            <span>{t('7-day cash in & out ledger')}</span>
                                            <ArrowRight size={15} />
                                        </Link>
                                        <Link href="/finance/income-expense" className="fin-bd-row">
                                            <span>{t('Expenses by category')}</span>
                                            <ArrowRight size={15} />
                                        </Link>
                                    </div>
                                </div>
                            )}
                        </section>

                        {/* Recent Transactions */}
                        <section className="card fin-card">
                            <div className="fin-card-head">
                                <div>
                                    <h3>{t('Recent money movements')}</h3>
                                    <p className="muted">{t('Latest cash, bank, mobile wallet, and courier entries')}</p>
                                </div>
                                <Link href="/finance/cash-flow" className="fin-link-sm">
                                    <span>{t('Open full ledger')}</span>
                                    <ArrowRight size={13} />
                                </Link>
                            </div>
                            <RecentList recent={recent} />
                        </section>
                    </div>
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

function RecentList({ recent }) {
    if (!recent || recent.length === 0) {
        return <p className="muted" style={{ padding: '12px 0' }}>{t('No entries yet. Use Add expense or Add income above to record your first entry.')}</p>;
    }
    return (
        <>
            <div className="fin-table-wrap">
                <table className="table">
                    <thead>
                        <tr>
                            <th>{t('Date')}</th>
                            <th>{t('Account')}</th>
                            <th>{t('Category')}</th>
                            <th>{t('Note')}</th>
                            <th className="num">{t('Amount')}</th>
                        </tr>
                    </thead>
                    <tbody>
                        {recent.map((x) => (
                            <tr key={x.id}>
                                <td className="num">{x.date}</td>
                                <td><strong>{x.account}</strong></td>
                                <td><span className="fin-cat-tag">{x.category || '—'}</span></td>
                                <td className="muted">{x.note || '—'}</td>
                                <td className={`num fin-amt ${x.direction === 'in' ? 'pos' : 'neg'}`}>
                                    {x.direction === 'in' ? '+' : '−'}{fmtMoney(x.amount)}
                                </td>
                            </tr>
                        ))}
                    </tbody>
                </table>
            </div>

            <div className="fin-mobile-cards">
                {recent.map((x) => (
                    <div key={x.id} className="fin-m-card">
                        <div className="fin-m-top">
                            <strong>{x.category || x.account}</strong>
                            <span className={`fin-amt ${x.direction === 'in' ? 'pos' : 'neg'}`}>
                                {x.direction === 'in' ? '+' : '−'}{fmtMoney(x.amount)}
                            </span>
                        </div>
                        <div className="fin-m-sub">
                            <span>{x.account}</span>
                            <span>{x.date}</span>
                        </div>
                        {x.note && <div className="fin-m-note">{x.note}</div>}
                    </div>
                ))}
            </div>
        </>
    );
}
