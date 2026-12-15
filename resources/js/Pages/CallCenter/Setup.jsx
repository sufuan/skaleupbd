import AppLayout from '@/Layouts/AppLayout';
import { NotificationSettingsRow } from '@/Components/PushControl';
import { t } from '@/lib/i18n';
import { Head, router, useForm } from '@inertiajs/react';
import { fmt } from '../Orders/ui';

export default function Setup({ pbx, staff, steps, call_balance, engine_ready, shared_number, own_number = '', number_requested = false, all_numbers = [], call_packages = [], minutes_claim = null, platform_payment = [] }) {
    const payForm = useForm({ method: 'bKash', sender_number: '', trx_id: '' });
    const buy = (key) => router.post('/call-center/buy-minutes', { package: key }, { preserveScroll: true });
    const submitPay = (e) => { e.preventDefault(); payForm.post(`/call-center/buy-minutes/${minutes_claim.id}/submit`, { preserveScroll: true }); };
    const form = useForm({
        number: pbx.number || '',
        staff_id: pbx.staff_id || '',
        ring_mode: pbx.ring_mode || 'one_by_one',
    });
    const save = (e) => { e.preventDefault(); form.post('/call-center/setup', { preserveScroll: true }); };

    const stepRows = [
        { done: steps.number, label: `${t('Connect PBX number')} (096…)` },
        { done: steps.staff, label: t('Add calling staff') },
        { done: steps.balance, label: t('Add call balance') },
        { done: steps.test, label: t('Make a test call') },
    ];

    return (
        <AppLayout>
            <Head title={t('PBX Setup')} />
            <div>
                <div className="ccx-head">
                    <div>
                        <h1>{t('PBX Setup')}</h1>
                        <p>{t('Four steps to start calling.')}</p>
                    </div>
                </div>

                <div className="ccx-card">
                    {stepRows.map((s, i) => (
                        <div className="ccx-step" key={i}>
                            <span className={`mk ${s.done ? 'done' : 'todo'}`}>{s.done ? '✓' : ''}</span>
                            <span>{s.label}</span>
                        </div>
                    ))}
                    <p className="sm" style={{ marginTop: 10, color: engine_ready ? '#15803D' : '#B42318', fontWeight: 600 }}>
                        {engine_ready ? t('Calling engine: connected') : t('Calling engine: not connected yet')}
                    </p>
                </div>

                <div className="ccx-card">
                    <NotificationSettingsRow />
                </div>

                {!pbx.configured && shared_number && (
                    <div className="ccx-card" style={{ border: '2px solid #411550' }}>
                        <h3>{t('Connect in one click')}</h3>
                        <p className="sm mut" style={{ margin: '0 0 12px' }}>{t('Use the shared Scalenow Bd number')} <b>{shared_number}</b> - {t('you become the calling staff and your browser phone is created for you. Nothing to type.')}</p>
                        <button type="button" className="btn pri" onClick={() => router.post('/call-center/connect')}>{t('Connect Call Center')}</button>
                    </div>
                )}

                <div className="ccx-card">
                    <h3>{t('Your own phone number')}</h3>
                    {own_number ? <p className="sm"><b>{own_number}</b> — {t('calls to this number ring only your shop, known customer or not.')}</p>
                    : number_requested ? <p className="sm">{t('Requested. We will assign a number for your shop.')}</p>
                    : <><p className="sm mut">{t('Now you share the platform number. Your own number means every caller reaches only you.')}</p>
                    <button type="button" className="btn pri" onClick={() => router.post('/call-center/request-number', {}, { preserveScroll: true })}>{t('Request my own number')}</button></>}
                    {all_numbers.length > 0 && <table className="tbl" style={{marginTop:12}}><thead><tr><th>Shop</th><th>Own number</th><th>Requested</th></tr></thead>
                    <tbody>{all_numbers.map(b => <tr key={b.id}><td>{b.name}</td><td>{b.number || '—'}</td><td>{b.requested ? 'Yes' : '—'}</td></tr>)}</tbody></table>}
                </div>

                <form onSubmit={save} className="ccx-card">
                    <h3>{t('Connect your PBX number')}</h3>
                    <div style={{ display: 'grid', gridTemplateColumns: 'repeat(auto-fit,minmax(220px,1fr))', gap: 14 }}>
                        <label className="ccx-lbl" style={{ marginBottom: 0 }}>{t('PBX number')}
                            <input className="ccx-fld" value={form.data.number} onChange={(e) => form.setData('number', e.target.value)} placeholder="096…" />
                        </label>
                        <label className="ccx-lbl" style={{ marginBottom: 0 }}>{t('Calling staff')}
                            <select className="ccx-fld" value={form.data.staff_id} onChange={(e) => form.setData('staff_id', e.target.value)}>
                                <option value="">{t('Select staff')}</option>
                                {staff.map((u) => <option key={u.id} value={u.id}>{u.name}</option>)}
                            </select>
                        </label>
                    </div>
                    <p className="sm mut" style={{ marginTop: 10 }}>{t('One calling staff per shop - whoever calls, calls from this one seat. Saving the number turns the Call button on in the order list.')}</p>
                    {form.errors.number && <p className="sm" style={{ color: 'var(--bad)' }}>{form.errors.number}</p>}
                    <button className="btn pri" type="submit" disabled={form.processing} style={{ marginTop: 12 }}>{form.processing ? t('Saving...') : t('Save PBX Setup')}</button>
                </form>

                <div className="ccx-grid2">
                    <div className="ccx-card">
                        <h3>{t('Call group')}</h3>
                        <div className="ccx-rule-row">
                            <span style={{ flex: 1 }}>{t('Ring all phones together')}</span>
                            <button type="button" className={`ccx-toggle ${form.data.ring_mode === 'together' ? 'on' : ''}`}
                                onClick={() => form.setData('ring_mode', 'together')} aria-label={t('Ring all phones together')} />
                        </div>
                        <div className="ccx-rule-row">
                            <span style={{ flex: 1 }}>{t('Ring one by one, in order')}</span>
                            <button type="button" className={`ccx-toggle ${form.data.ring_mode === 'one_by_one' ? 'on' : ''}`}
                                onClick={() => form.setData('ring_mode', 'one_by_one')} aria-label={t('Ring one by one, in order')} />
                        </div>
                        {staff.map((u) => (
                            <label key={u.id} className="ccx-rule-row" style={{ cursor: 'pointer' }}>
                                <input type="checkbox" name="calling_staff" checked={Number(form.data.staff_id) === u.id}
                                    onChange={() => form.setData('staff_id', u.id)} />
                                <span>{u.name}{Number(form.data.staff_id) === u.id ? ` — ${t('rings first')}` : ''}</span>
                            </label>
                        ))}
                        {staff.length === 0 && <p className="sm mut">{t('No staff yet - add staff from HRM first.')}</p>}
                    </div>

                    <div className="ccx-card">
                        <h3>{t('Buy call minutes')}</h3>
                        <p className="sm mut" style={{ margin: '0 0 10px' }}>
                            {t('Balance')}: <b>{fmt(pbx.balance)}</b>
                            {call_balance?.minutes_remaining !== undefined && <> · {call_balance.minutes_remaining} {t('minutes remaining')}</>}
                            {call_balance && <> · {t('Available')} {fmt(call_balance.available)}</>}
                            <br />{t('Incoming calls do not use balance.')}
                        </p>
                        {call_packages.map((p) => (
                            <div className="ccx-pkg" key={p.key}>
                                <span>{p.name}{p.key === 'growth' && <span className="ccx-pill green" style={{ marginLeft: 8 }}>{t('Best seller')}</span>} · {p.minutes} {t('minutes')}</span>
                                <span style={{ display: 'flex', gap: 10, alignItems: 'center' }}>
                                    <b>{fmt(p.price)}/{t('mo')}</b>
                                    <button type="button" className="btn" disabled={!!minutes_claim} onClick={() => buy(p.key)}>{t('Buy')}</button>
                                </span>
                            </div>
                        ))}
                        <p className="sm mut" style={{ marginTop: 10 }}>{t('Outgoing')} {fmt(call_balance?.rate_per_minute ?? 0)}/{t('min')} + VAT. {t('Incoming calls do not use balance.')} {t('Balance')}: {fmt(pbx.balance)}.</p>
                        {minutes_claim && minutes_claim.status === 'pending_payment' && (
                            <form onSubmit={submitPay} style={{ marginTop: 14 }}>
                                <p className="sm"><b>{minutes_claim.pack_name}</b> · {minutes_claim.call_minutes} {t('minutes')} · {t('Pay')} <b>{fmt(minutes_claim.total_bdt)}</b>
                                    {platform_payment.length > 0 && <> {t('to')} {platform_payment.map((n) => `${n.label} ${n.number}`).join(' · ')}</>}
                                </p>
                                <div style={{ display: 'grid', gridTemplateColumns: 'repeat(auto-fit,minmax(150px,1fr))', gap: 10, marginTop: 8 }}>
                                    <select className="ccx-fld" value={payForm.data.method} onChange={(e) => payForm.setData('method', e.target.value)}>
                                        <option>bKash</option><option>Nagad</option>
                                    </select>
                                    <input className="ccx-fld" placeholder={t('Your number')} value={payForm.data.sender_number} onChange={(e) => payForm.setData('sender_number', e.target.value)} required />
                                    <input className="ccx-fld" placeholder="TrxID" value={payForm.data.trx_id} onChange={(e) => payForm.setData('trx_id', e.target.value)} required />
                                </div>
                                <button className="btn pri" type="submit" disabled={payForm.processing} style={{ marginTop: 10 }}>{t('Submit payment')}</button>
                            </form>
                        )}
                        {minutes_claim && minutes_claim.status === 'pending_review' && (
                            <p className="sm" style={{ marginTop: 12, color: '#15803D', fontWeight: 600 }}>
                                {t('Payment submitted')} ({minutes_claim.method} · {minutes_claim.trx_id}) - {t('minutes will be added as soon as the admin confirms.')}
                            </p>
                        )}
                    </div>
                </div>
            </div>
        </AppLayout>
    );
}
