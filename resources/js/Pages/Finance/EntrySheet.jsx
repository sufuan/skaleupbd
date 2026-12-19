import React, { useEffect, useMemo, useState } from 'react';
import { useForm } from '@inertiajs/react';
import {
    X,
    ArrowUpRight,
    ArrowDownLeft,
    ArrowLeftRight,
    Landmark,
    Wallet,
    UserPlus,
    UserMinus,
    Truck,
    Plus,
    AlertCircle,
} from 'lucide-react';
import { t } from '@/lib/i18n';
import { validateFinanceEntry } from '@/lib/step12Modules';

const KINDS = [
    { v: 'expense', label: 'Expense', icon: ArrowUpRight, tone: 'bad' },
    { v: 'income', label: 'Income', icon: ArrowDownLeft, tone: 'ok' },
    { v: 'transfer', label: 'Transfer between accounts', icon: ArrowLeftRight, tone: 'neutral' },
    { v: 'deposit', label: 'Deposit to bank', icon: Landmark, tone: 'neutral' },
    { v: 'withdrawal', label: 'Withdraw from bank', icon: Wallet, tone: 'neutral' },
    { v: 'owner_in', label: 'Owner puts money in', icon: UserPlus, tone: 'ok' },
    { v: 'owner_out', label: 'Owner takes money out', icon: UserMinus, tone: 'bad' },
    { v: 'courier_payout', label: 'Courier payout received', icon: Truck, tone: 'ok' },
];

export default function EntrySheet({ open, initialKind = 'expense', accounts = [], categories = [], onClose }) {
    const activeAccounts = useMemo(() => accounts.filter((a) => a.active !== false), [accounts]);
    const defaultFrom = activeAccounts[0]?.id || accounts[0]?.id || '';
    const defaultTo = activeAccounts[1]?.id || activeAccounts[0]?.id || '';

    const form = useForm({
        kind: initialKind,
        amount: '',
        account_id: defaultFrom,
        to_account_id: defaultTo,
        category_id: '',
        note: '',
        txn_date: new Date().toISOString().slice(0, 10),
    });

    const [clientError, setClientError] = useState('');

    useEffect(() => {
        if (!open) return;
        setClientError('');
        form.setData((d) => ({
            ...d,
            kind: initialKind,
            account_id: d.account_id || defaultFrom,
            to_account_id: d.to_account_id || defaultTo,
            category_id: '',
        }));
    }, [open, initialKind, defaultFrom, defaultTo]);

    if (!open) return null;

    const needsTo = ['transfer', 'deposit', 'withdrawal'].includes(form.data.kind);
    const needsCat = ['expense', 'income'].includes(form.data.kind);
    const cats = categories.filter((c) => c.kind === (form.data.kind === 'income' ? 'income' : 'expense'));

    const submit = (e) => {
        e.preventDefault();
        const check = validateFinanceEntry(form.data);
        if (!check.valid) {
            setClientError(check.error);
            return;
        }
        setClientError('');
        form.post('/finance/transactions', {
            preserveScroll: true,
            onSuccess: () => {
                form.reset('amount', 'note');
                setClientError('');
                onClose();
            },
        });
    };

    const currentKindMeta = KINDS.find((k) => k.v === form.data.kind) || KINDS[0];

    return (
        <div
            className="overlay fin-modal-overlay"
            role="presentation"
            onClick={(e) => {
                if (e.target === e.currentTarget) onClose();
            }}
        >
            <div className="modal fin-entry-modal" role="dialog" aria-modal="true" aria-labelledby="fin-entry-title">
                <div className="fin-modal-head">
                    <div>
                        <h3 id="fin-entry-title" className="fin-modal-title">{t('Record money entry')}</h3>
                        <p className="fin-modal-sub">{t('Cash, mobile wallet, bank, or courier COD payout')}</p>
                    </div>
                    <button type="button" className="btn ghost sm fin-icon-btn" onClick={onClose} aria-label={t('Close')}>
                        <X size={16} strokeWidth={2} />
                    </button>
                </div>

                <form onSubmit={submit} className="fin-entry-form">
                    <div className="fin-kind-grid" role="radiogroup" aria-label={t('Transaction type')}>
                        {KINDS.map((k) => {
                            const Icon = k.icon;
                            const active = form.data.kind === k.v;
                            return (
                                <button
                                    key={k.v}
                                    type="button"
                                    role="radio"
                                    aria-checked={active}
                                    className={`fin-kind-btn ${active ? `active tone-${k.tone}` : ''}`}
                                    onClick={() => {
                                        setClientError('');
                                        form.setData((d) => ({
                                            ...d,
                                            kind: k.v,
                                            category_id: '',
                                        }));
                                    }}
                                >
                                    <Icon size={15} strokeWidth={2} aria-hidden="true" />
                                    <span>{t(k.label)}</span>
                                </button>
                            );
                        })}
                    </div>

                    {(clientError || Object.keys(form.errors || {}).length > 0) && (
                        <div className="fin-inline-alert bad" role="alert">
                            <AlertCircle size={15} strokeWidth={2} aria-hidden="true" />
                            <span>{t(clientError || Object.values(form.errors)[0])}</span>
                        </div>
                    )}

                    <div className="fin-form-grid">
                        <div className="fin-field">
                            <label htmlFor="fin-amount">{t('Amount')} (৳)</label>
                            <input
                                id="fin-amount"
                                type="number"
                                step="0.01"
                                min="0.01"
                                required
                                autoFocus
                                placeholder="0"
                                value={form.data.amount}
                                onChange={(e) => {
                                    setClientError('');
                                    form.setData('amount', e.target.value);
                                }}
                            />
                        </div>

                        <div className="fin-field">
                            <label htmlFor="fin-date">{t('Date')}</label>
                            <input
                                id="fin-date"
                                type="date"
                                value={form.data.txn_date}
                                onChange={(e) => form.setData('txn_date', e.target.value)}
                            />
                        </div>

                        <div className="fin-field">
                            <label htmlFor="fin-account">{needsTo ? t('From account') : t('Account')}</label>
                            <select
                                id="fin-account"
                                value={form.data.account_id}
                                onChange={(e) => {
                                    setClientError('');
                                    form.setData('account_id', e.target.value);
                                }}
                                required
                            >
                                {activeAccounts.map((a) => (
                                    <option key={a.id} value={a.id}>
                                        {a.name} ({fmtMoney(a.balance)})
                                    </option>
                                ))}
                            </select>
                        </div>

                        {needsTo && (
                            <div className="fin-field">
                                <label htmlFor="fin-to-account">{t('To account')}</label>
                                <select
                                    id="fin-to-account"
                                    value={form.data.to_account_id}
                                    onChange={(e) => {
                                        setClientError('');
                                        form.setData('to_account_id', e.target.value);
                                    }}
                                    required
                                >
                                    {activeAccounts.map((a) => (
                                        <option key={a.id} value={a.id}>
                                            {a.name} ({fmtMoney(a.balance)})
                                        </option>
                                    ))}
                                </select>
                            </div>
                        )}

                        {needsCat && (
                            <div className="fin-field">
                                <label htmlFor="fin-category">{t('Category')}</label>
                                <select
                                    id="fin-category"
                                    value={form.data.category_id}
                                    onChange={(e) => {
                                        setClientError('');
                                        form.setData('category_id', e.target.value);
                                    }}
                                    required
                                >
                                    <option value="">{t('Choose category...')}</option>
                                    {cats.map((c) => (
                                        <option key={c.id} value={c.id}>{c.name}</option>
                                    ))}
                                </select>
                            </div>
                        )}

                        <div className="fin-field fin-field-full">
                            <label htmlFor="fin-note">{t('Note')}</label>
                            <input
                                id="fin-note"
                                type="text"
                                placeholder={t('Short note — e.g. Facebook ads bill, courier payout ID, supplier name')}
                                value={form.data.note}
                                onChange={(e) => form.setData('note', e.target.value)}
                            />
                        </div>
                    </div>

                    <div className="fin-modal-foot">
                        <span className="fin-foot-hint">{t(currentKindMeta.label)}</span>
                        <div className="fin-foot-btns">
                            <button type="button" className="btn ghost" onClick={onClose}>{t('Cancel')}</button>
                            <button type="submit" className="btn primary" disabled={form.processing}>
                                <Plus size={15} strokeWidth={2.2} aria-hidden="true" />
                                <span>{t('Save entry')}</span>
                            </button>
                        </div>
                    </div>
                </form>
            </div>
        </div>
    );
}

export function FinActions({ onOpen }) {
    return (
        <div className="fin-actions">
            <button type="button" className="btn primary" onClick={() => onOpen('expense')}>
                <ArrowUpRight size={15} strokeWidth={2.2} aria-hidden="true" />
                <span>{t('Add expense')}</span>
            </button>
            <button type="button" className="btn ghost" onClick={() => onOpen('income')}>
                <ArrowDownLeft size={15} strokeWidth={2.2} aria-hidden="true" />
                <span>{t('Add income')}</span>
            </button>
            <button type="button" className="btn ghost" onClick={() => onOpen('transfer')}>
                <ArrowLeftRight size={15} strokeWidth={2} aria-hidden="true" />
                <span>{t('Transfer')}</span>
            </button>
        </div>
    );
}

export const fmt = (n) => Number(n || 0).toLocaleString('en-IN', { maximumFractionDigits: 0 });
export const fmtSigned = (n) => {
    const v = Number(n || 0);
    if (v > 0) return '+৳' + fmt(v);
    if (v < 0) return '−৳' + fmt(Math.abs(v));
    return '৳0';
};
export const fmtMoney = (n) => {
    const v = Number(n || 0);
    return (v < 0 ? '−৳' : '৳') + fmt(Math.abs(v));
};
