import React, { useMemo, useState } from 'react';
import { Head, Link, useForm } from '@inertiajs/react';
import {
    Banknote,
    Smartphone,
    Landmark,
    Plus,
    Pencil,
    ArrowRight,
    Wallet,
    Info,
    Check,
    X,
} from 'lucide-react';
import AppLayout from '@/Layouts/AppLayout';
import { t } from '@/lib/i18n';
import EntrySheet, { FinActions, fmtMoney } from './EntrySheet';
import { sumAccountBalances } from '@/lib/step12Modules';

const TYPES = [
    ['cash', 'Cash'],
    ['mobile', 'bKash / Nagad'],
    ['bank', 'Bank'],
];

const typeMeta = {
    cash: { label: 'Cash', icon: Banknote },
    mobile: { label: 'bKash / Nagad', icon: Smartphone },
    bank: { label: 'Bank', icon: Landmark },
};

export default function FinanceAccounts({ accounts = [], categories = [], canSee }) {
    const [sheet, setSheet] = useState(null);
    const [showAdd, setShowAdd] = useState(false);
    const [edit, setEdit] = useState(null);

    const addForm = useForm({ name: '', type: 'mobile', opening_balance: 0 });
    const editForm = useForm({ name: '', type: 'cash', active: true });

    const activeAccounts = useMemo(() => accounts.filter((a) => a.active !== false), [accounts]);
    const totalBalance = useMemo(() => sumAccountBalances(accounts), [accounts]);
    const todayInSum = useMemo(() => activeAccounts.reduce((s, a) => s + (Number(a.today_in) || 0), 0), [activeAccounts]);
    const todayOutSum = useMemo(() => activeAccounts.reduce((s, a) => s + (Number(a.today_out) || 0), 0), [activeAccounts]);

    const openEdit = (a) => {
        setEdit(a);
        editForm.setData({ name: a.name, type: a.type, active: !!a.active });
    };

    const submitAdd = (e) => {
        e.preventDefault();
        addForm.post('/finance/accounts', {
            preserveScroll: true,
            onSuccess: () => {
                addForm.reset('name', 'opening_balance');
                setShowAdd(false);
            },
        });
    };

    const submitEdit = (e) => {
        e.preventDefault();
        editForm.patch(`/finance/accounts/${edit.id}`, {
            preserveScroll: true,
            onSuccess: () => setEdit(null),
        });
    };

    return (
        <AppLayout title={t('Accounts')}>
            <Head title={t('Accounts')} />

            <div className="fin-page">
                <header className="fin-head">
                    <div>
                        <h1>{t('Accounts')}</h1>
                        <p className="muted">
                            {t('Every cash drawer, bKash, Nagad, and bank account where your shop holds money.')}
                        </p>
                    </div>
                    <div className="fin-actions">
                        <FinActions onOpen={(k) => setSheet(k)} />
                        {canSee && (
                            <button type="button" className="btn ghost" onClick={() => setShowAdd((v) => !v)}>
                                <Plus size={15} strokeWidth={2.2} aria-hidden="true" />
                                <span>{t('Add account')}</span>
                            </button>
                        )}
                    </div>
                </header>

                {/* Top Summary Strip */}
                <section className="fin-kpi-grid fin-kpi-3">
                    <div className="card fin-kpi-card">
                        <div className="fin-kpi-top">
                            <span className="fin-kpi-label">{t('Total active balance')}</span>
                            <Wallet size={17} strokeWidth={2} />
                        </div>
                        <div className="fin-kpi-val">{fmtMoney(totalBalance)}</div>
                        <div className="fin-kpi-meta">{activeAccounts.length} {t('active accounts')}</div>
                    </div>
                    <div className="card fin-kpi-card tone-ok">
                        <div className="fin-kpi-top">
                            <span className="fin-kpi-label">{t('Today money in')}</span>
                        </div>
                        <div className="fin-kpi-val pos">+{fmtMoney(todayInSum)}</div>
                        <div className="fin-kpi-meta">{t('COD settlements, POS sales & deposits')}</div>
                    </div>
                    <div className="card fin-kpi-card">
                        <div className="fin-kpi-top">
                            <span className="fin-kpi-label">{t('Today money out')}</span>
                        </div>
                        <div className="fin-kpi-val neg">−{fmtMoney(todayOutSum)}</div>
                        <div className="fin-kpi-meta">{t('Expenses, supplier payments & withdrawals')}</div>
                    </div>
                </section>

                {/* Add Account Form */}
                {showAdd && canSee && (
                    <form onSubmit={submitAdd} className="card fin-card fin-inline-form">
                        <div className="fin-card-head">
                            <h3>{t('Add a new account')}</h3>
                            <button type="button" className="btn ghost sm fin-icon-btn" onClick={() => setShowAdd(false)} aria-label={t('Close')}>
                                <X size={15} />
                            </button>
                        </div>
                        <div className="fin-rule-note" style={{ marginBottom: 14 }}>
                            <Info size={14} strokeWidth={2} aria-hidden="true" />
                            <span>
                                {t('Opening balance records money held before Scalenow and will never be counted as operating profit.')}
                            </span>
                        </div>
                        <div className="fin-form-grid fin-grid-3">
                            <div className="fin-field">
                                <label htmlFor="acc-add-name">{t('Account name')}</label>
                                <input
                                    id="acc-add-name"
                                    placeholder={t('e.g. bKash Personal, Dutch-Bangla Bank')}
                                    value={addForm.data.name}
                                    onChange={(e) => addForm.setData('name', e.target.value)}
                                    required
                                />
                            </div>
                            <div className="fin-field">
                                <label htmlFor="acc-add-type">{t('Type')}</label>
                                <select
                                    id="acc-add-type"
                                    value={addForm.data.type}
                                    onChange={(e) => addForm.setData('type', e.target.value)}
                                >
                                    {TYPES.map(([v, label]) => (
                                        <option key={v} value={v}>{t(label)}</option>
                                    ))}
                                </select>
                            </div>
                            <div className="fin-field">
                                <label htmlFor="acc-add-bal">{t('Opening balance')} (৳)</label>
                                <input
                                    id="acc-add-bal"
                                    type="number"
                                    step="1"
                                    value={addForm.data.opening_balance}
                                    onChange={(e) => addForm.setData('opening_balance', e.target.value)}
                                />
                            </div>
                        </div>
                        <div className="fin-form-actions">
                            <button type="button" className="btn ghost" onClick={() => setShowAdd(false)}>{t('Cancel')}</button>
                            <button type="submit" className="btn primary" disabled={addForm.processing}>
                                <Check size={15} strokeWidth={2.2} />
                                <span>{t('Save account')}</span>
                            </button>
                        </div>
                    </form>
                )}

                {/* Edit Account Form */}
                {edit && (
                    <form onSubmit={submitEdit} className="card fin-card fin-inline-form">
                        <div className="fin-card-head">
                            <h3>{t('Edit account')}: {edit.name}</h3>
                            <button type="button" className="btn ghost sm fin-icon-btn" onClick={() => setEdit(null)} aria-label={t('Close')}>
                                <X size={15} />
                            </button>
                        </div>
                        <div className="fin-form-grid fin-grid-3">
                            <div className="fin-field">
                                <label htmlFor="acc-edit-name">{t('Account name')}</label>
                                <input
                                    id="acc-edit-name"
                                    value={editForm.data.name}
                                    onChange={(e) => editForm.setData('name', e.target.value)}
                                    required
                                />
                            </div>
                            <div className="fin-field">
                                <label htmlFor="acc-edit-type">{t('Type')}</label>
                                <select
                                    id="acc-edit-type"
                                    value={editForm.data.type}
                                    onChange={(e) => editForm.setData('type', e.target.value)}
                                >
                                    {TYPES.map(([v, label]) => (
                                        <option key={v} value={v}>{t(label)}</option>
                                    ))}
                                </select>
                            </div>
                            <div className="fin-field fin-check-field">
                                <label className="fin-checkbox-label">
                                    <input
                                        type="checkbox"
                                        checked={editForm.data.active}
                                        onChange={(e) => editForm.setData('active', e.target.checked)}
                                    />
                                    <span>{t('Active account')}</span>
                                </label>
                            </div>
                        </div>
                        <div className="fin-form-actions">
                            <button type="button" className="btn ghost" onClick={() => setEdit(null)}>{t('Cancel')}</button>
                            <button type="submit" className="btn primary" disabled={editForm.processing}>
                                <Check size={15} strokeWidth={2.2} />
                                <span>{t('Save changes')}</span>
                            </button>
                        </div>
                    </form>
                )}

                {/* Accounts Table & Mobile Cards */}
                <section className="card fin-card">
                    <div className="fin-card-head">
                        <div>
                            <h3>{t('All accounts')}</h3>
                            <p className="muted">{t('Click any account name to inspect its full transaction ledger')}</p>
                        </div>
                    </div>

                    {accounts.length === 0 ? (
                        <div className="fin-empty">
                            <Wallet size={28} strokeWidth={1.6} />
                            <h4>{t('No accounts added yet')}</h4>
                            <p className="muted">{t('Add your shop cash drawer, bKash, Nagad, or bank account to track balances.')}</p>
                            {canSee && (
                                <button type="button" className="btn primary" onClick={() => setShowAdd(true)}>
                                    <Plus size={15} />
                                    <span>{t('Add first account')}</span>
                                </button>
                            )}
                        </div>
                    ) : (
                        <>
                            <div className="fin-table-wrap">
                                <table className="table">
                                    <thead>
                                        <tr>
                                            <th>{t('Account')}</th>
                                            <th>{t('Type')}</th>
                                            <th className="num">{t('Balance')}</th>
                                            <th className="num">{t('Today in')}</th>
                                            <th className="num">{t('Today out')}</th>
                                            <th>{t('Status')}</th>
                                            <th className="num">{t('Actions')}</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        {accounts.map((a) => {
                                            const meta = typeMeta[a.type] || typeMeta.cash;
                                            const Icon = meta.icon;
                                            return (
                                                <tr key={a.id} className={a.active === false ? 'fin-row-dim' : ''}>
                                                    <td>
                                                        <Link href={`/finance/cash-flow?account=${a.id}`} className="fin-acc-link">
                                                            <span className="fin-acc-icon sm" aria-hidden="true">
                                                                <Icon size={14} strokeWidth={2} />
                                                            </span>
                                                            <strong>{a.name}</strong>
                                                        </Link>
                                                    </td>
                                                    <td><span className="fin-cat-tag">{t(meta.label)}</span></td>
                                                    <td className={`num fin-amt ${Number(a.balance) < 0 ? 'neg' : ''}`}>
                                                        {fmtMoney(a.balance)}
                                                    </td>
                                                    <td className="num pos">+{fmtMoney(a.today_in)}</td>
                                                    <td className="num neg">−{fmtMoney(a.today_out)}</td>
                                                    <td>
                                                        <span className={`fin-status-dot ${a.active !== false ? 'ok' : 'muted'}`}>
                                                            {a.active !== false ? t('Active') : t('Inactive')}
                                                        </span>
                                                    </td>
                                                    <td className="num">
                                                        <div className="fin-row-acts">
                                                            <Link href={`/finance/cash-flow?account=${a.id}`} className="btn ghost sm">
                                                                <span>{t('Ledger')}</span>
                                                                <ArrowRight size={13} />
                                                            </Link>
                                                            {canSee && !a.system && (
                                                                <button type="button" className="btn ghost sm" onClick={() => openEdit(a)}>
                                                                    <Pencil size={13} />
                                                                    <span>{t('Edit')}</span>
                                                                </button>
                                                            )}
                                                        </div>
                                                    </td>
                                                </tr>
                                            );
                                        })}
                                    </tbody>
                                    <tfoot>
                                        <tr>
                                            <th colSpan={2}>{t('Total active accounts')}</th>
                                            <th className="num">{fmtMoney(totalBalance)}</th>
                                            <th className="num pos">+{fmtMoney(todayInSum)}</th>
                                            <th className="num neg">−{fmtMoney(todayOutSum)}</th>
                                            <th colSpan={2} />
                                        </tr>
                                    </tfoot>
                                </table>
                            </div>

                            <div className="fin-mobile-cards">
                                {accounts.map((a) => {
                                    const meta = typeMeta[a.type] || typeMeta.cash;
                                    const Icon = meta.icon;
                                    return (
                                        <div key={a.id} className={`fin-m-card ${a.active === false ? 'fin-row-dim' : ''}`}>
                                            <div className="fin-m-top">
                                                <Link href={`/finance/cash-flow?account=${a.id}`} className="fin-acc-link">
                                                    <span className="fin-acc-icon sm" aria-hidden="true">
                                                        <Icon size={14} strokeWidth={2} />
                                                    </span>
                                                    <strong>{a.name}</strong>
                                                </Link>
                                                <strong className={`fin-amt ${Number(a.balance) < 0 ? 'neg' : ''}`}>
                                                    {fmtMoney(a.balance)}
                                                </strong>
                                            </div>
                                            <div className="fin-m-sub">
                                                <span>{t(meta.label)} · {a.active !== false ? t('Active') : t('Inactive')}</span>
                                                <span>
                                                    <span className="pos">+{fmtMoney(a.today_in)}</span> / <span className="neg">−{fmtMoney(a.today_out)}</span>
                                                </span>
                                            </div>
                                            <div className="fin-m-actions">
                                                <Link href={`/finance/cash-flow?account=${a.id}`} className="btn ghost sm">
                                                    {t('Open ledger')}
                                                </Link>
                                                {canSee && !a.system && (
                                                    <button type="button" className="btn ghost sm" onClick={() => openEdit(a)}>
                                                        {t('Edit')}
                                                    </button>
                                                )}
                                            </div>
                                        </div>
                                    );
                                })}
                            </div>
                        </>
                    )}
                </section>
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
