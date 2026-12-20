import AppLayout from '@/Layouts/AppLayout';
import { Head, Link, router, useForm } from '@inertiajs/react';
import { useState } from 'react';
import { t } from '@/lib/i18n';
import { confirmDialog } from '@/lib/confirm';
import { toLocaleDigits } from '@/lib/money';
import { reconcileRecordSpendRows, validateAdSpendEntry } from '@/lib/step13Modules';
import { AlertCircle, Coins, Trash2, Wallet } from 'lucide-react';
import { Days, Shortcuts, Stat, tk, num } from './shared';

const QUICK_AMOUNTS = [500, 1000, 2500, 5000, 10000];

export default function RecordSpend({ rows = [], accounts = [], days = 30, total = 0 }) {
    const today = new Date().toISOString().slice(0, 10);
    const list = Array.isArray(rows) ? rows : [];
    const accList = Array.isArray(accounts) ? accounts : [];
    const form = useForm({
        platform: 'Meta',
        amount: '',
        txn_date: today,
        campaign: '',
        note: '',
        account_id: accList[0]?.id || '',
    });
    const [clientErr, setClientErr] = useState('');

    const breakdown = reconcileRecordSpendRows(list);
    const totalVal = total ?? breakdown.total;

    const handleSubmit = (e) => {
        e.preventDefault();
        setClientErr('');
        const check = validateAdSpendEntry({
            platform: form.data.platform,
            amount: form.data.amount,
            txn_date: form.data.txn_date,
        });
        if (!check.ok) {
            setClientErr(t(check.error));
            return;
        }
        form.post('/ads/spend', {
            preserveScroll: true,
            onSuccess: () => form.reset('amount', 'campaign', 'note'),
        });
    };

    const handleVoid = async (r) => {
        if (!(await confirmDialog(`${t('Void this')} ${tk(r.amount)} (${r.platform}) ${t('ad spend entry? A reversal entry will post in Finance so the ledger stays balanced.')}`))) {
            return;
        }
        router.delete(`/ads/spend/${r.id}`, { preserveScroll: true });
    };

    return (
        <AppLayout>
            <Head title={t('Add spend manually')} />
            <div className="adsx-shell">
                <div className="adsx-head">
                    <div>
                        <span className="adsx-kicker">
                            <Coins size={13} strokeWidth={2.4} aria-hidden="true" />
                            <span>{t('Finance Sync')}</span>
                        </span>
                        <h1>{t('Add spend manually')}</h1>
                        <p>{t('Meta spend comes in by itself — this page is only for money you write in by hand: TikTok, Google, or a Meta bill paid outside the connected account. It lands in Finance expenses (category Ad), so profit and reports stay true.')}</p>
                    </div>
                    <div className="adsx-sp">
                        <Days base="/ads/record-spend" days={days} />
                    </div>
                </div>

                <Shortcuts />

                <div className="adsx-grid2">
                    <form className="adsx-card" onSubmit={handleSubmit}>
                        <h3>{t('New manual spend entry')}</h3>
                        <div className="adsx-sub">
                            {t('You type this amount yourself. Nothing here is synced, and synced Meta spend must not be typed again or it will count twice.')}
                        </div>
                        {clientErr && (
                            <div className="adsx-feedback err">
                                <AlertCircle size={16} strokeWidth={2.2} style={{ flexShrink: 0, marginTop: 1 }} aria-hidden="true" />
                                <span>{clientErr}</span>
                            </div>
                        )}
                        <label className="adsx-fld">
                            {t('Platform')}
                            <select value={form.data.platform} onChange={(e) => form.setData('platform', e.target.value)}>
                                <option value="Meta">Meta</option>
                                <option value="TikTok">TikTok</option>
                                <option value="Google">Google</option>
                                <option value="Other">{t('Other')}</option>
                            </select>
                        </label>
                        <label className="adsx-fld">
                            {t('Amount (৳)')}
                            <input
                                type="number"
                                step="0.01"
                                min="0.01"
                                value={form.data.amount}
                                onChange={(e) => form.setData('amount', e.target.value)}
                                placeholder="5000"
                            />
                        </label>
                        <div className="adsx-quick-pills" aria-label={t('Quick amounts')}>
                            {QUICK_AMOUNTS.map((amt) => (
                                <button
                                    key={amt}
                                    type="button"
                                    className={Number(form.data.amount) === amt ? 'on' : ''}
                                    onClick={() => form.setData('amount', String(amt))}
                                >
                                    {tk(amt)}
                                </button>
                            ))}
                        </div>
                        <label className="adsx-fld">
                            {t('Date')}
                            <input
                                type="date"
                                value={form.data.txn_date}
                                onChange={(e) => form.setData('txn_date', e.target.value)}
                            />
                        </label>
                        <label className="adsx-fld">
                            {t('Campaign (optional)')}
                            <input
                                value={form.data.campaign}
                                onChange={(e) => form.setData('campaign', e.target.value)}
                                placeholder={t('Eid Sale')}
                            />
                        </label>
                        {accList.length > 0 && (
                            <label className="adsx-fld">
                                {t('Paid from account')}
                                <select value={form.data.account_id} onChange={(e) => form.setData('account_id', e.target.value)}>
                                    {accList.map((a) => (
                                        <option key={a.id} value={a.id}>{a.name}</option>
                                    ))}
                                </select>
                            </label>
                        )}
                        <label className="adsx-fld">
                            {t('Note (optional)')}
                            <input
                                value={form.data.note}
                                onChange={(e) => form.setData('note', e.target.value)}
                                placeholder={t('bKash wallet or card reference')}
                            />
                        </label>
                        <button type="submit" className="btn pri" disabled={form.processing}>
                            {t('Add spend manually')}
                        </button>
                    </form>

                    <div>
                        <div className="adsx-stats4" style={{ gridTemplateColumns: '1fr 1fr' }}>
                            <Stat
                                label={`${t('Manually added, last')} ${num(days)} ${t('days')}`}
                                value={tk(totalVal)}
                                sub={`${num(list.length)} ${list.length === 1 ? t('entry') : t('entries')}`}
                            />
                            <Stat
                                label={t('Where it goes')}
                                value={t('Finance')}
                                sub={t('Income & Expense, category Ad')}
                            />
                        </div>

                        <div className="adsx-card">
                            <h3>{t('Manually added spend')}</h3>
                            <div className="adsx-sub">{t('Voiding posts a reversal entry — the ledger always reconciles.')}</div>
                            {list.length === 0 ? (
                                <div className="adsx-empty" style={{ padding: '20px 12px' }}>
                                    <div className="adsx-empty-ic">
                                        <Wallet size={20} strokeWidth={2} aria-hidden="true" />
                                    </div>
                                    <b>{t('Nothing recorded in this period yet.')}</b>
                                    <p style={{ marginBottom: 0 }}>{t('Add your first manual ad spend entry on the left.')}</p>
                                </div>
                            ) : (
                                <>
                                    <div className="adsx-tbl-wrap adsx-tbl-desktop" style={{ marginBottom: 0 }}>
                                        <table className="adsx-tbl" style={{ minWidth: 480 }}>
                                            <thead>
                                                <tr>
                                                    <th>{t('Date')}</th>
                                                    <th>{t('Platform')}</th>
                                                    <th>{t('Note')}</th>
                                                    <th className="num">{t('Amount')}</th>
                                                    <th></th>
                                                </tr>
                                            </thead>
                                            <tbody>
                                                {list.map((r) => (
                                                    <tr key={r.id}>
                                                        <td style={{ whiteSpace: 'nowrap' }}>{toLocaleDigits(r.date)}</td>
                                                        <td style={{ fontWeight: 600 }}>{r.platform}</td>
                                                        <td>
                                                            <span>{r.note || r.campaign || '—'}</span>
                                                            {(r.campaign && r.note) && (
                                                                <span style={{ display: 'block', fontSize: 12, color: 'var(--mut)' }}>{r.campaign}</span>
                                                            )}
                                                            {r.account && (
                                                                <span style={{ display: 'block', fontSize: 12, color: 'var(--mut)' }}>
                                                                    {r.account}{r.by ? ` · ${r.by}` : ''}
                                                                </span>
                                                            )}
                                                        </td>
                                                        <td className="num" style={{ fontWeight: 700 }}>{tk(r.amount)}</td>
                                                        <td style={{ textAlign: 'right' }}>
                                                            {r.source === 'ads' && (
                                                                <button type="button" className="btn" onClick={() => handleVoid(r)}>
                                                                    <Trash2 size={14} strokeWidth={2} aria-hidden="true" />
                                                                    <span>{t('Void')}</span>
                                                                </button>
                                                            )}
                                                        </td>
                                                    </tr>
                                                ))}
                                            </tbody>
                                        </table>
                                    </div>

                                    <div className="adsx-mobile-list">
                                        {list.map((r) => (
                                            <div key={r.id} className="adsx-mobile-card">
                                                <div className="adsx-mobile-top">
                                                    <div>
                                                        <strong style={{ fontSize: 14 }}>{r.platform}</strong>
                                                        <span style={{ marginLeft: 8, fontSize: 12.5, color: 'var(--mut)' }}>{toLocaleDigits(r.date)}</span>
                                                    </div>
                                                    <b style={{ fontSize: 15, fontVariantNumeric: 'tabular-nums' }}>{tk(r.amount)}</b>
                                                </div>
                                                <div className="adsx-mobile-meta">
                                                    <span>{r.note || r.campaign || '—'}</span>
                                                    {r.account && <span>{r.account}</span>}
                                                </div>
                                                {r.source === 'ads' && (
                                                    <div style={{ marginTop: 8 }}>
                                                        <button type="button" className="btn" onClick={() => handleVoid(r)}>
                                                            <Trash2 size={14} strokeWidth={2} aria-hidden="true" />
                                                            <span>{t('Void')}</span>
                                                        </button>
                                                    </div>
                                                )}
                                            </div>
                                        ))}
                                    </div>
                                </>
                            )}
                            <div className="adsx-actions">
                                <Link className="btn" href="/finance/income-expense">{t('All Expenses')}</Link>
                                <Link className="btn" href="/ads/ad-profit">{t('Ad Profit')}</Link>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </AppLayout>
    );
}
