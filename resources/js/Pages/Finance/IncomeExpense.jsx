import React, { useMemo, useState } from 'react';
import { Head, router, useForm } from '@inertiajs/react';
import {
    Download,
    PieChart,
    ArrowUpRight,
    ArrowDownLeft,
    Sliders,
    Pencil,
    Ban,
    Trash2,
    Plus,
    X,
    Check,
    ArrowRight,
} from 'lucide-react';
import AppLayout from '@/Layouts/AppLayout';
import { t } from '@/lib/i18n';
import { confirmDialog } from '@/lib/confirm';
import EntrySheet, { fmtMoney, fmtSigned } from './EntrySheet';
import { normalizeTransactionList, reconcileCategoryBreakdown } from '@/lib/step12Modules';

const TABS = [
    ['overview', 'Overview', PieChart],
    ['expense', 'Expenses', ArrowUpRight],
    ['income', 'Other income', ArrowDownLeft],
    ['settings', 'Categories', Sliders],
];

export default function IncomeExpense({
    tab = 'overview',
    categoryFilter = '',
    byCategory = [],
    list = [],
    listTotal = 0,
    listPage,
    totalIncome = 0,
    totalExpense = 0,
    accounts = [],
    categories = [],
    canSee,
}) {
    const activeTab = ['overview', 'expense', 'income', 'settings'].includes(tab) ? tab : 'overview';
    const [sheet, setSheet] = useState(null);
    const [editTxn, setEditTxn] = useState(null);
    const [editCat, setEditCat] = useState(null);

    const txnForm = useForm({ amount: '', txn_date: '', category_id: '', note: '' });
    const addCat = useForm({ name: '', kind: 'expense' });
    const renameCat = useForm({ name: '' });

    const rows = useMemo(() => normalizeTransactionList(list), [list]);
    const catSummary = useMemo(() => reconcileCategoryBreakdown(byCategory), [byCategory]);

    const filteredRows = useMemo(() => {
        if (activeTab === 'expense') {
            return rows.filter((r) => (!r.direction || r.direction === 'out'));
        }
        if (activeTab === 'income') {
            return rows.filter((r) => r.direction === 'in');
        }
        return rows;
    }, [rows, activeTab]);

    const visibleLiveTotal = useMemo(
        () => filteredRows.filter((r) => !r.voided).reduce((s, r) => s + Number(r.amount || 0), 0),
        [filteredRows],
    );

    const expenseCats = useMemo(() => byCategory.filter((c) => c.kind === 'expense'), [byCategory]);
    const incomeCats = useMemo(() => byCategory.filter((c) => c.kind === 'income'), [byCategory]);
    const netOther = Number(totalIncome || 0) - Number(totalExpense || 0);

    const go = (extra) => {
        router.get('/finance/income-expense', { tab: activeTab, category: categoryFilter, ...extra }, { preserveScroll: true });
    };

    const startEditTxn = (x) => {
        setEditTxn(x);
        txnForm.setData({
            amount: String(x.amount),
            txn_date: x.date,
            category_id: x.category_id || '',
            note: x.note || '',
        });
    };

    const saveTxn = (e) => {
        e.preventDefault();
        txnForm.patch(`/finance/transactions/${editTxn.id}`, {
            preserveScroll: true,
            onSuccess: () => setEditTxn(null),
        });
    };

    const voidTxn = async (x) => {
        const ok = await confirmDialog(
            `${t('Void this entry?')} ${fmtMoney(x.amount)} — ${x.category}. ${t('The entry stays crossed out for your records and account balances update back.')}`,
        );
        if (!ok) return;
        router.post(`/finance/transactions/${x.id}/void`, {}, { preserveScroll: true });
    };

    const saveCat = (e) => {
        e.preventDefault();
        addCat.post('/finance/categories', {
            preserveScroll: true,
            onSuccess: () => addCat.reset('name'),
        });
    };

    const saveRename = (e) => {
        e.preventDefault();
        renameCat.patch(`/finance/categories/${editCat.id}`, {
            preserveScroll: true,
            onSuccess: () => setEditCat(null),
        });
    };

    const delCat = async (c) => {
        const ok = await confirmDialog(
            `${t('Remove category?')} ${c.name}. ${t('Existing transactions keep their label.')}`,
        );
        if (!ok) return;
        router.delete(`/finance/categories/${c.id}`, { preserveScroll: true });
    };

    return (
        <AppLayout title={t('Income & Expense')}>
            <Head title={t('Income & Expense')} />

            <div className="fin-page">
                <header className="fin-head">
                    <div>
                        <h1>{t('Income & Expense')}</h1>
                        <p className="muted">
                            {t('Track ad spend, salaries, rent, packaging, and non-order shop income by category.')}
                        </p>
                    </div>
                    <div className="fin-actions">
                        <button type="button" className="btn primary" onClick={() => setSheet('expense')}>
                            <ArrowUpRight size={15} strokeWidth={2.2} />
                            <span>{t('Add expense')}</span>
                        </button>
                        <button type="button" className="btn ghost" onClick={() => setSheet('income')}>
                            <ArrowDownLeft size={15} strokeWidth={2.2} />
                            <span>{t('Add income')}</span>
                        </button>
                        <a href="/finance/income-expense/export" className="btn ghost">
                            <Download size={15} strokeWidth={2} />
                            <span>{t('CSV')}</span>
                        </a>
                    </div>
                </header>

                {/* Tabs */}
                <div className="fin-toolbar">
                    <div className="fin-period-group" role="tablist" aria-label={t('Income and expense views')}>
                        {TABS.map(([v, label, Icon]) => (
                            <button
                                key={v}
                                type="button"
                                role="tab"
                                aria-selected={activeTab === v}
                                className={`fin-seg-btn ${activeTab === v ? 'active' : ''}`}
                                onClick={() => go({ tab: v, category: '' })}
                            >
                                <Icon size={14} strokeWidth={2} />
                                <span>{t(label)}</span>
                            </button>
                        ))}
                    </div>
                </div>

                {/* OVERVIEW TAB */}
                {activeTab === 'overview' && (
                    <div className="fin-stack">
                        <section className="fin-kpi-grid fin-kpi-3">
                            <div className="card fin-kpi-card">
                                <div className="fin-kpi-top">
                                    <span className="fin-kpi-label">{t('Total expenses')}</span>
                                    <ArrowUpRight size={16} />
                                </div>
                                <div className="fin-kpi-val neg">−{fmtMoney(totalExpense)}</div>
                                <div className="fin-kpi-meta">{expenseCats.length} {t('expense categories')}</div>
                            </div>
                            <div className="card fin-kpi-card tone-ok">
                                <div className="fin-kpi-top">
                                    <span className="fin-kpi-label">{t('Other income')}</span>
                                    <ArrowDownLeft size={16} />
                                </div>
                                <div className="fin-kpi-val pos">+{fmtMoney(totalIncome)}</div>
                                <div className="fin-kpi-meta">{incomeCats.length} {t('income categories')}</div>
                            </div>
                            <div className={`card fin-kpi-card ${netOther < 0 ? 'tone-bad' : 'tone-ok'}`}>
                                <div className="fin-kpi-top">
                                    <span className="fin-kpi-label">{t('Net (other income − expenses)')}</span>
                                </div>
                                <div className={`fin-kpi-val ${netOther < 0 ? 'neg' : 'pos'}`}>
                                    {fmtSigned(netOther)}
                                </div>
                                <div className="fin-kpi-meta">{t('Order sales are shown in Profit & Loss')}</div>
                            </div>
                        </section>

                        {/* Horizontal Category Chart + Matching Table */}
                        <section className="card fin-card">
                            <div className="fin-card-head">
                                <div>
                                    <h3>{t('By category')}</h3>
                                    <p className="muted">{t('Click any category row to open its exact entries')}</p>
                                </div>
                            </div>

                            {byCategory.length === 0 ? (
                                <p className="muted">{t('No categorized income or expenses yet.')}</p>
                            ) : (
                                <div className="fin-cat-bars">
                                    {byCategory.map((c) => {
                                        const isInc = c.kind === 'income';
                                        const denom = isInc ? Math.max(1, totalIncome) : Math.max(1, totalExpense);
                                        const share = Math.round((Number(c.total || 0) / denom) * 100);
                                        const barWidth = Math.max(4, Math.round((Number(c.total || 0) / catSummary.maxAmount) * 100));
                                        return (
                                            <button
                                                key={`${c.kind}-${c.id}`}
                                                type="button"
                                                className="fin-cat-bar-row"
                                                onClick={() => go({ tab: isInc ? 'income' : 'expense', category: c.id })}
                                            >
                                                <div className="fin-cat-bar-top">
                                                    <span className="fin-cat-bar-name">
                                                        <strong>{c.name}</strong>
                                                        <span className={`fin-kind-pill ${isInc ? 'ok' : 'bad'}`}>
                                                            {isInc ? t('Income') : t('Expense')}
                                                        </span>
                                                    </span>
                                                    <span className="fin-cat-bar-right">
                                                        <strong className={isInc ? 'pos' : 'neg'}>
                                                            {isInc ? '+' : '−'}{fmtMoney(c.total)}
                                                        </strong>
                                                        <span className="muted">({share}%)</span>
                                                        <ArrowRight size={13} className="muted" />
                                                    </span>
                                                </div>
                                                <div className="fin-mini-bar lg">
                                                    <div
                                                        className={`fin-mini-bar-fill ${isInc ? 'ok' : 'bad'}`}
                                                        style={{ width: `${barWidth}%` }}
                                                    />
                                                </div>
                                            </button>
                                        );
                                    })}
                                </div>
                            )}
                        </section>
                    </div>
                )}

                {/* EXPENSE / INCOME LIST TABS */}
                {(activeTab === 'expense' || activeTab === 'income') && (
                    <div className="fin-stack">
                        {editTxn && (
                            <form onSubmit={saveTxn} className="card fin-card fin-inline-form">
                                <div className="fin-card-head">
                                    <h3>{t('Edit entry')}</h3>
                                    <button type="button" className="btn ghost sm fin-icon-btn" onClick={() => setEditTxn(null)} aria-label={t('Close')}>
                                        <X size={15} />
                                    </button>
                                </div>
                                <div className="fin-form-grid">
                                    <div className="fin-field">
                                        <label htmlFor="ie-edit-amt">{t('Amount')} (৳)</label>
                                        <input
                                            id="ie-edit-amt"
                                            type="number"
                                            step="0.01"
                                            value={txnForm.data.amount}
                                            onChange={(e) => txnForm.setData('amount', e.target.value)}
                                            required
                                        />
                                    </div>
                                    <div className="fin-field">
                                        <label htmlFor="ie-edit-date">{t('Date')}</label>
                                        <input
                                            id="ie-edit-date"
                                            type="date"
                                            value={txnForm.data.txn_date}
                                            onChange={(e) => txnForm.setData('txn_date', e.target.value)}
                                            required
                                        />
                                    </div>
                                    <div className="fin-field">
                                        <label htmlFor="ie-edit-cat">{t('Category')}</label>
                                        <select
                                            id="ie-edit-cat"
                                            value={txnForm.data.category_id}
                                            onChange={(e) => txnForm.setData('category_id', e.target.value)}
                                        >
                                            <option value="">{t('Choose...')}</option>
                                            {categories.filter((c) => c.kind === activeTab).map((c) => (
                                                <option key={c.id} value={c.id}>{c.name}</option>
                                            ))}
                                        </select>
                                    </div>
                                    <div className="fin-field">
                                        <label htmlFor="ie-edit-note">{t('Note')}</label>
                                        <input
                                            id="ie-edit-note"
                                            value={txnForm.data.note}
                                            onChange={(e) => txnForm.setData('note', e.target.value)}
                                        />
                                    </div>
                                </div>
                                <div className="fin-form-actions">
                                    <button type="button" className="btn ghost" onClick={() => setEditTxn(null)}>{t('Cancel')}</button>
                                    <button type="submit" className="btn primary" disabled={txnForm.processing}>
                                        <Check size={15} />
                                        <span>{t('Save changes')}</span>
                                    </button>
                                </div>
                            </form>
                        )}

                        <section className="card fin-card">
                            <div className="fin-card-head">
                                <div>
                                    <h3>{activeTab === 'income' ? t('Other income entries') : t('Expense entries')}</h3>
                                    <p className="muted">
                                        {t('Total (live rows)')}: <strong>{fmtMoney(filteredRows.length > 0 ? visibleLiveTotal : listTotal)}</strong>
                                    </p>
                                </div>
                                <div className="fin-filter-inline">
                                    <select
                                        aria-label={t('Filter by category')}
                                        value={typeof categoryFilter === 'object' ? '' : (categoryFilter || '')}
                                        onChange={(e) => go({ category: e.target.value, page: 1 })}
                                    >
                                        <option value="">{t('All categories')}</option>
                                        {categories.filter((c) => c.kind === activeTab).map((c) => (
                                            <option key={c.id} value={c.id}>{c.name}</option>
                                        ))}
                                    </select>
                                </div>
                            </div>

                            {filteredRows.length === 0 ? (
                                <div className="fin-empty">
                                    <h4>{t('No entries found in this tab')}</h4>
                                    <p className="muted">{t('Use the buttons above to record a new expense or income.')}</p>
                                </div>
                            ) : (
                                <>
                                    <div className="fin-table-wrap">
                                        <table className="table">
                                            <thead>
                                                <tr>
                                                    <th>{t('Date')}</th>
                                                    <th>{t('Category')}</th>
                                                    <th>{t('Account')}</th>
                                                    <th>{t('Note')}</th>
                                                    <th className="num">{t('Amount')}</th>
                                                    <th className="num">{t('Actions')}</th>
                                                </tr>
                                            </thead>
                                            <tbody>
                                                {filteredRows.map((x) => (
                                                    <tr key={x.id} className={x.voided ? 'fin-row-void' : ''}>
                                                        <td className="num">{x.date}</td>
                                                        <td><span className="fin-cat-tag">{x.category}</span></td>
                                                        <td><strong>{x.account}</strong></td>
                                                        <td className="muted">{x.note || '—'}</td>
                                                        <td className={`num fin-amt ${activeTab === 'income' ? 'pos' : 'neg'}`}>
                                                            {activeTab === 'income' ? '+' : '−'}{fmtMoney(x.amount)}
                                                        </td>
                                                        <td className="num">
                                                            {!x.voided ? (
                                                                <div className="fin-row-acts">
                                                                    <button type="button" className="btn ghost sm" onClick={() => startEditTxn(x)}>
                                                                        <Pencil size={12} />
                                                                        <span>{t('Edit')}</span>
                                                                    </button>
                                                                    <button type="button" className="btn ghost sm" onClick={() => voidTxn(x)}>
                                                                        <Ban size={12} />
                                                                        <span>{t('Void')}</span>
                                                                    </button>
                                                                </div>
                                                            ) : (
                                                                <span className="fin-void-badge">{t('Voided')}</span>
                                                            )}
                                                        </td>
                                                    </tr>
                                                ))}
                                            </tbody>
                                            <tfoot>
                                                <tr>
                                                    <th colSpan={4}>{t('Total live entries')}</th>
                                                    <th className={`num ${activeTab === 'income' ? 'pos' : 'neg'}`}>
                                                        {activeTab === 'income' ? '+' : '−'}{fmtMoney(visibleLiveTotal)}
                                                    </th>
                                                    <th />
                                                </tr>
                                            </tfoot>
                                        </table>
                                    </div>

                                    <div className="fin-mobile-cards">
                                        {filteredRows.map((x) => (
                                            <div key={x.id} className={`fin-m-card ${x.voided ? 'fin-row-void' : ''}`}>
                                                <div className="fin-m-top">
                                                    <strong>{x.category}</strong>
                                                    <span className={`fin-amt ${activeTab === 'income' ? 'pos' : 'neg'}`}>
                                                        {activeTab === 'income' ? '+' : '−'}{fmtMoney(x.amount)}
                                                    </span>
                                                </div>
                                                <div className="fin-m-sub">
                                                    <span>{x.account}</span>
                                                    <span>{x.date}</span>
                                                </div>
                                                {x.note && <div className="fin-m-note">{x.note}</div>}
                                                <div className="fin-m-actions">
                                                    {!x.voided ? (
                                                        <>
                                                            <button type="button" className="btn ghost sm" onClick={() => startEditTxn(x)}>{t('Edit')}</button>
                                                            <button type="button" className="btn ghost sm" onClick={() => voidTxn(x)}>{t('Void')}</button>
                                                        </>
                                                    ) : (
                                                        <span className="fin-void-badge">{t('Voided')}</span>
                                                    )}
                                                </div>
                                            </div>
                                        ))}
                                    </div>
                                </>
                            )}

                            {listPage && listPage.last_page > 1 && (
                                <div className="fin-pager">
                                    <button
                                        type="button"
                                        className="btn ghost sm"
                                        disabled={listPage.current_page <= 1}
                                        onClick={() => go({ page: listPage.current_page - 1 })}
                                    >
                                        {t('Previous')}
                                    </button>
                                    <span className="muted">
                                        {t('Page')} {listPage.current_page} / {listPage.last_page}
                                    </span>
                                    <button
                                        type="button"
                                        className="btn ghost sm"
                                        disabled={listPage.current_page >= listPage.last_page}
                                        onClick={() => go({ page: listPage.current_page + 1 })}
                                    >
                                        {t('Next')}
                                    </button>
                                </div>
                            )}
                        </section>
                    </div>
                )}

                {/* SETTINGS / CATEGORIES TAB */}
                {activeTab === 'settings' && (
                    <div className="fin-stack">
                        {canSee && (
                            <form onSubmit={saveCat} className="card fin-card fin-inline-form">
                                <div className="fin-card-head">
                                    <h3>{t('Add a category')}</h3>
                                </div>
                                <div className="fin-form-grid fin-grid-3">
                                    <div className="fin-field">
                                        <label htmlFor="cat-add-name">{t('Category name')}</label>
                                        <input
                                            id="cat-add-name"
                                            placeholder={t('e.g. Facebook Ads, Electricity, Showroom Tea')}
                                            value={addCat.data.name}
                                            onChange={(e) => addCat.setData('name', e.target.value)}
                                            required
                                        />
                                    </div>
                                    <div className="fin-field">
                                        <label htmlFor="cat-add-kind">{t('Kind')}</label>
                                        <select
                                            id="cat-add-kind"
                                            value={addCat.data.kind}
                                            onChange={(e) => addCat.setData('kind', e.target.value)}
                                        >
                                            <option value="expense">{t('Expense')}</option>
                                            <option value="income">{t('Other income')}</option>
                                        </select>
                                    </div>
                                    <div className="fin-field fin-btn-align">
                                        <button type="submit" className="btn primary" disabled={addCat.processing}>
                                            <Plus size={15} />
                                            <span>{t('Add category')}</span>
                                        </button>
                                    </div>
                                </div>
                            </form>
                        )}

                        {editCat && (
                            <form onSubmit={saveRename} className="card fin-card fin-inline-form">
                                <div className="fin-card-head">
                                    <h3>{t('Rename category')}: {editCat.name}</h3>
                                    <button type="button" className="btn ghost sm fin-icon-btn" onClick={() => setEditCat(null)} aria-label={t('Close')}>
                                        <X size={15} />
                                    </button>
                                </div>
                                <div className="fin-form-grid">
                                    <div className="fin-field">
                                        <label htmlFor="cat-ren-name">{t('New name')}</label>
                                        <input
                                            id="cat-ren-name"
                                            value={renameCat.data.name}
                                            onChange={(e) => renameCat.setData('name', e.target.value)}
                                            required
                                        />
                                    </div>
                                    <div className="fin-field fin-btn-align">
                                        <button type="submit" className="btn primary" disabled={renameCat.processing}>
                                            <Check size={15} />
                                            <span>{t('Save name')}</span>
                                        </button>
                                    </div>
                                </div>
                            </form>
                        )}

                        <section className="card fin-card">
                            <div className="fin-card-head">
                                <h3>{t('Your categories')}</h3>
                            </div>
                            <div className="fin-table-wrap">
                                <table className="table">
                                    <thead>
                                        <tr>
                                            <th>{t('Name')}</th>
                                            <th>{t('Kind')}</th>
                                            <th className="num">{t('Actions')}</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        {categories.map((c) => (
                                            <tr key={c.id}>
                                                <td><strong>{c.name}</strong></td>
                                                <td>
                                                    <span className={`fin-kind-pill ${c.kind === 'income' ? 'ok' : 'bad'}`}>
                                                        {c.kind === 'income' ? t('Income') : t('Expense')}
                                                    </span>
                                                </td>
                                                <td className="num">
                                                    {canSee && !c.system ? (
                                                        <div className="fin-row-acts">
                                                            <button
                                                                type="button"
                                                                className="btn ghost sm"
                                                                onClick={() => {
                                                                    setEditCat(c);
                                                                    renameCat.setData('name', c.name);
                                                                }}
                                                            >
                                                                <Pencil size={12} />
                                                                <span>{t('Rename')}</span>
                                                            </button>
                                                            <button type="button" className="btn ghost sm" onClick={() => delCat(c)}>
                                                                <Trash2 size={12} />
                                                                <span>{t('Remove')}</span>
                                                            </button>
                                                        </div>
                                                    ) : (
                                                        <span className="muted">{t('System default')}</span>
                                                    )}
                                                </td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </div>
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
