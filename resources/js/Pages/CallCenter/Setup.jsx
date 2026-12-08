import AppLayout from '@/Layouts/AppLayout';
import { t } from '@/lib/i18n';
import { Head, router, useForm } from '@inertiajs/react';
import { fmt } from '../Orders/ui';

const PACKAGES = [
    { name: 'Micro', price: 350 },
    { name: 'Starter', price: 500 },
    { name: 'Growth', price: 1000, best: true },
    { name: 'Business', price: 1500 },
    { name: 'Scale', price: 2100 },
];

export default function Setup({ pbx, staff, steps, call_balance, engine_ready, shared_number }) {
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

                {!pbx.configured && shared_number && (
                    <div className="ccx-card" style={{ border: '2px solid #411550' }}>
                        <h3>{t('Connect in one click')}</h3>
                        <p className="sm mut" style={{ margin: '0 0 12px' }}>{t('Use the shared Scalenow Bd number')} <b>{shared_number}</b> - {t('you become the calling staff and your browser phone is created for you. Nothing to type.')}</p>
                        <button type="button" className="btn pri" onClick={() => router.post('/call-center/connect')}>{t('Connect Call Center')}</button>
                    </div>
                )}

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
                                <input type="radio" name="calling_staff" checked={Number(form.data.staff_id) === u.id}
                                    onChange={() => form.setData('staff_id', u.id)} />
                                <span>{u.name}{Number(form.data.staff_id) === u.id ? ` — ${t('rings first')}` : ''}</span>
                            </label>
                        ))}
                        {staff.length === 0 && <p className="sm mut">{t('No staff yet - add staff from HRM first.')}</p>}
                    </div>

                    <div className="ccx-card">
                        <h3>{t('Packages & balance')}</h3>
                        {PACKAGES.map((p) => (
                            <div className="ccx-pkg" key={p.name}>
                                <span>{p.name}{p.best && <span className="ccx-best">{t('Best seller')}</span>}</span>
                                <b>{fmt(p.price)}/mo</b>
                            </div>
                        ))}
                        <p className="sm mut" style={{ marginTop: 12 }}>
                            {t('Outgoing')} ৳0.40/min + VAT. {t('Incoming calls do not use balance.')} {t('Balance')}: {fmt(pbx.balance)}.
                            {call_balance && <> {t('Hold')}: {fmt(call_balance.hold)} · {t('Available')}: {fmt(call_balance.available)}.</>}
                        </p>
                    </div>
                </div>
            </div>
        </AppLayout>
    );
}
