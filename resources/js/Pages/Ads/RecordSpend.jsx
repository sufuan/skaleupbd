import AppLayout from '@/Layouts/AppLayout';
import { Head, Link, router, useForm } from '@inertiajs/react';
import { Days, Shortcuts, Stat, tk } from './shared';

export default function RecordSpend({ rows, accounts, days, total }) {
    const today = new Date().toISOString().slice(0, 10);
    const form = useForm({ platform: 'Meta', amount: '', txn_date: today, campaign: '', note: '', account_id: accounts[0]?.id || '' });
    return (
        <AppLayout><Head title="Record Ad Spend" />
            <div className="adsx-head">
                <div><h1>Record Ad Spend</h1><p>Hand-recorded spend lands in Finance expenses (category Ad), so profit and reports stay true.</p></div>
                <div className="adsx-sp"><Days base="/ads/record-spend" days={days} /></div>
            </div>
            <Shortcuts />
            <div className="adsx-grid2">
                <form className="adsx-card" onSubmit={(e) => { e.preventDefault(); form.post('/ads/spend', { preserveScroll: true, onSuccess: () => form.reset('amount', 'campaign', 'note') }); }}>
                    <h3>New ad spend</h3>
                    <div className="adsx-sub">Use this for TikTok, Google, or a Meta bill you paid outside the synced account.</div>
                    <label className="adsx-fld">Platform
                        <select value={form.data.platform} onChange={(e) => form.setData('platform', e.target.value)}>
                            <option>Meta</option><option>TikTok</option><option>Google</option><option>Other</option>
                        </select></label>
                    <label className="adsx-fld">Amount (৳)
                        <input type="number" step="0.01" min="0.01" value={form.data.amount} onChange={(e) => form.setData('amount', e.target.value)} placeholder="5000" /></label>
                    <label className="adsx-fld">Date
                        <input type="date" value={form.data.txn_date} onChange={(e) => form.setData('txn_date', e.target.value)} /></label>
                    <label className="adsx-fld">Campaign (optional)
                        <input value={form.data.campaign} onChange={(e) => form.setData('campaign', e.target.value)} placeholder="Eid Sale" /></label>
                    {accounts.length > 0 && (
                        <label className="adsx-fld">Paid from account
                            <select value={form.data.account_id} onChange={(e) => form.setData('account_id', e.target.value)}>
                                {accounts.map((a) => <option key={a.id} value={a.id}>{a.name}</option>)}
                            </select></label>
                    )}
                    <label className="adsx-fld">Note (optional)
                        <input value={form.data.note} onChange={(e) => form.setData('note', e.target.value)} /></label>
                    <button className="btn pri" disabled={form.processing}>Record spend</button>
                </form>
                <div>
                    <div className="adsx-stats4" style={{ gridTemplateColumns: '1fr 1fr' }}>
                        <Stat label={`Recorded, last ${days} days`} value={tk(total)} sub={`${rows.length} entr${rows.length === 1 ? 'y' : 'ies'}`} />
                        <Stat label="Where it goes" value="Finance" sub="Income & Expense, category Ad" />
                    </div>
                    <div className="adsx-card">
                        <h3>Recorded spend</h3>
                        <div className="adsx-sub">Voiding posts a reversal entry — the ledger always reconciles.</div>
                        {rows.length === 0 ? <p className="adsx-sub">Nothing recorded in this period yet.</p> : (
                            <div className="adsx-tbl-wrap" style={{ marginBottom: 0 }}><table className="adsx-tbl" style={{ minWidth: 480 }}>
                                <thead><tr><th>Date</th><th>Platform</th><th>Note</th><th>Amount</th><th></th></tr></thead>
                                <tbody>{rows.map((r) => (
                                    <tr key={r.id}><td>{r.date}</td><td><span className="adsx-pill">{r.platform}</span></td>
                                        <td>{r.note || '—'}{r.account && <span style={{ display: 'block', fontSize: 12, color: '#94A3B8' }}>{r.account}{r.by ? ` · ${r.by}` : ''}</span>}</td>
                                        <td>{tk(r.amount)}</td>
                                        <td>{r.source === 'ads' && <button className="btn" onClick={() => router.delete(`/ads/spend/${r.id}`, { preserveScroll: true })}>Void</button>}</td></tr>
                                ))}</tbody></table></div>
                        )}
                        <div className="adsx-actions"><Link className="btn" href="/finance/income-expense">All Expenses</Link>
                            <Link className="btn" href="/ads/ad-profit">Ad Profit</Link></div>
                    </div>
                </div>
            </div>
        </AppLayout>
    );
}
