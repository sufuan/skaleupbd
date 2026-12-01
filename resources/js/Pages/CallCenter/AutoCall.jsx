import AppLayout from '@/Layouts/AppLayout';
import { t } from '@/lib/i18n';
import { Head, Link, router } from '@inertiajs/react';
import { useState } from 'react';
import { StatusPill, fmt } from '../Orders/ui';

const ACTIONS = [
    { k: 'confirm', label: 'Confirm Web Order' },
    { k: 'tag', label: 'Tag only, no status change' },
    { k: 'transfer', label: 'Transfer to agent' },
    { k: 'none', label: 'No action' },
];

export default function AutoCall({ pbx, board, rate, balance, rules, runs, waitingOrders, call_balance, auto_enabled, engine_ready }) {
    const [tab, setTab] = useState('batch');
    const [query, setQuery] = useState('');
    const [statusF, setStatusF] = useState('All');
    const [selected, setSelected] = useState([]);
    const [r, setR] = useState(rules);
    const [saving, setSaving] = useState(false);
    const [autoOn, setAutoOn] = useState(!!auto_enabled);
    const balTotal = call_balance ? Number(call_balance.total) : Number(balance);
    const balHold = call_balance ? Number(call_balance.hold) : 0;
    const balAvail = call_balance ? Number(call_balance.available) : Number(balance);
    const toggleAuto = () => {
        const next = !autoOn;
        setAutoOn(next);
        router.post('/call-center/auto/toggle', { enabled: next }, { preserveScroll: true });
    };
    const startSelected = () => {
        router.post('/call-center/auto/start', { order_ids: selected }, { preserveScroll: true });
    };

    const filtered = (waitingOrders || []).filter((o) =>
        (statusF === 'All' || o.status === statusF)
        && (query.trim() === '' || (o.name + ' ' + o.phone + ' ' + o.invoice).toLowerCase().includes(query.trim().toLowerCase())));
    const toggleSel = (id) => setSelected((s) => (s.includes(id) ? s.filter((x) => x !== id) : [...s, id]));
    const saveRules = () => {
        setSaving(true);
        router.post('/call-center/rules', r, { preserveScroll: true, onFinish: () => setSaving(false) });
    };

    const keyCard = (title, field) => (
        <div className="ccx-card" style={{ flex: '1 1 300px', marginBottom: 0 }}>
            <h3 style={{ marginBottom: 4 }}>{title}</h3>
            <p className="sm mut" style={{ marginBottom: 10 }}>{t('The action runs when the customer presses this key on the call.')}</p>
            <label className="ccx-lbl" style={{ marginBottom: 0 }}>{t('Action')}
                <select className="ccx-fld" value={r[field]} onChange={(e) => setR({ ...r, [field]: e.target.value })}>
                    {ACTIONS.map((a) => <option key={a.k} value={a.k}>{t(a.label)}</option>)}
                </select>
            </label>
        </div>
    );

    return (
        <AppLayout>
            <Head title={t('Auto Call Center')} />
            <div>
                <div className="ccx-tabs">
                    {[['batch', 'Auto Call Center'], ['report', 'Auto Call Report'], ['rules', 'Rules'], ['integration', 'Integration Setup']].map(([k, label]) => (
                        <button key={k} className={tab === k ? 'on' : ''} onClick={() => setTab(k)}>{t(label)}</button>
                    ))}
                </div>

                <div className="ccx-card">
                    <h3 style={{ fontSize: 18, marginBottom: 8 }}>{t('Auto Call Center')}</h3>
                    <p style={{ fontSize: 13.5, color: '#64748B' }}>
                        {t('Mode')}: <b style={{ color: 'var(--ink)' }}>{t('Central Auto Call Center')}</b>
                        {'  ·  '}{t('Balance')}: <b style={{ color: 'var(--ink)' }}>{balTotal.toFixed(2)} TK</b>
                        {'  ·  '}{t('Hold')}: <b style={{ color: 'var(--ink)' }}>{balHold.toFixed(2)} TK</b>
                        {'  ·  '}{t('Available')}: <b style={{ color: 'var(--ink)' }}>{balAvail.toFixed(2)} TK</b>
                        {'  ·  '}{t('Rate')}: <b style={{ color: 'var(--ink)' }}>{Number(rate).toFixed(2)} TK/min</b>
                    </p>
                    <div className="ccx-rule-row" style={{ marginTop: 6 }}>
                        <span style={{ flex: 1 }}>
                            <b style={{ fontSize: 14 }}>{t('Auto calling')}</b>
                            <span className="sm mut" style={{ display: 'block' }}>{autoOn ? t('New orders are called automatically to confirm them.') : t('Off - new orders are not called automatically.')}</span>
                        </span>
                        <button type="button" className={`ccx-toggle ${autoOn ? 'on' : ''}`} onClick={toggleAuto} aria-label={t('Auto calling')} />
                    </div>
                    {!engine_ready && <p className="sm" style={{ color: '#B42318', marginTop: 8 }}>{t('The calling engine is not connected yet.')}</p>}
                </div>

                {tab === 'batch' && (
                    <>
                        <div className="ccx-card">
                            <div style={{ display: 'flex', alignItems: 'center', gap: 12, flexWrap: 'wrap', marginBottom: 14 }}>
                                <h3 style={{ fontSize: 17, margin: 0 }}>{t('Manual Call Batches')}</h3>
                                <span style={{ marginLeft: 'auto', display: 'inline-flex', gap: 8 }}>
                                    <input className="ccx-fld" style={{ width: 230 }} placeholder={t('Phone, customer, order id')} value={query} onChange={(e) => setQuery(e.target.value)} />
                                    <select className="ccx-fld" style={{ width: 160 }} value={statusF} onChange={(e) => setStatusF(e.target.value)}>
                                        {['All', 'Pending', 'Processing'].map((s) => <option key={s} value={s}>{t(s)}</option>)}
                                    </select>
                                </span>
                            </div>
                            <div style={{ display: 'flex', gap: 14, flexWrap: 'wrap', marginBottom: 14 }}>
                                {keyCard(t('Key 1 Actions'), 'key1_action')}
                                {keyCard(t('Key 2 Actions'), 'key2_action')}
                            </div>
                            <p className="sm mut" style={{ marginBottom: 12 }}>{t('Tag only keeps the Web Order status unchanged. To approve an order, choose Confirm Web Order. Actions run only for the pressed key.')}</p>
                            <div style={{ display: 'flex', gap: 12, alignItems: 'center', flexWrap: 'wrap', marginBottom: 14 }}>
                                <button className="btn pri" disabled={!engine_ready || selected.length === 0} title={!pbx.configured ? t('Set up PBX first') : !engine_ready ? t('The calling engine is not connected yet') : ''} onClick={startSelected}>{t('Start Auto Call')}</button>
                                <span className="sm mut">{selected.length > 0 ? `${selected.length} ${t('orders selected')}` : t('No orders selected')}</span>
                                {!pbx.configured && <span className="sm" style={{ color: '#B42318' }}>{t('PBX Call is not configured yet.')} <Link href="/call-center/setup" className="mini-link">{t('Configure from Settings')} →</Link></span>}
                                {pbx.configured && !engine_ready && <span className="sm mut">{t('The calling engine is not connected yet.')}</span>}
                                {pbx.configured && engine_ready && <span className="sm mut">{t('Select orders, then Start Auto Call rings them one by one.')}</span>}
                                <span style={{ marginLeft: 'auto' }}>
                                    <button className="btn" disabled={saving} onClick={saveRules}>{saving ? t('Saving...') : t('Save Rules')}</button>
                                </span>
                            </div>
                            <div className="ccx-tbl-wrap" style={{ border: 'none' }}>
                                <table className="ccx-tbl">
                                    <thead><tr>
                                        <th><input type="checkbox" checked={filtered.length > 0 && filtered.every((o) => selected.includes(o.id))}
                                            onChange={() => setSelected(filtered.every((o) => selected.includes(o.id)) ? [] : filtered.map((o) => o.id))} /></th>
                                        <th>{t('Order')}</th><th>{t('Customer')}</th><th>{t('Phone')}</th><th>{t('Status')}</th>
                                        <th>{t('Source')}</th><th>{t('Auto Call')}</th><th>{t('Attempt')}</th><th>{t('Created')}</th>
                                    </tr></thead>
                                    <tbody>
                                        {filtered.map((o) => (
                                            <tr key={o.id}>
                                                <td><input type="checkbox" checked={selected.includes(o.id)} onChange={() => toggleSel(o.id)} /></td>
                                                <td><Link href={`/orders/${o.id}`} className="mini-link">#{o.invoice}</Link></td>
                                                <td>{o.name}</td>
                                                <td>{o.phone}</td>
                                                <td><StatusPill status={o.status} /></td>
                                                <td>{o.source}</td>
                                                <td>{o.auto_call && o.auto_call !== 'off' ? t(o.auto_call === 'verified' ? 'Answered' : 'No Answer') : '-'}</td>
                                                <td>{o.attempts > 0 ? o.attempts : '-'}</td>
                                                <td style={{ whiteSpace: 'nowrap' }}>{o.created}</td>
                                            </tr>
                                        ))}
                                        {filtered.length === 0 && <tr><td colSpan={9} style={{ textAlign: 'center', padding: 24, color: '#64748B' }}>{t('No orders waiting for a call')}</td></tr>}
                                    </tbody>
                                </table>
                            </div>
                        </div>

                        <div className="ccx-card">
                            <h3>{t('Recent Runs')}</h3>
                            {runs.length === 0
                                ? <p className="sm mut">{t('No runs yet.')}</p>
                                : runs.map((run, i) => (
                                    <div className="ccx-attn" key={i}>
                                        <span><b>{run.phone}</b><span>{run.staff || ''} · {run.time}</span></span>
                                        <span className={`ccx-pill ${run.outcome === 'verified' ? 'green' : run.outcome === 'no_answer' || run.outcome === 'phone_off' ? 'red' : 'grey'}`}>{t(run.outcome_label)}</span>
                                    </div>
                                ))}
                        </div>

                        <div className="ccx-card">
                            <h3>{t('Live Run Activity')}</h3>
                            <p className="sm mut">{t('Start a run to see real-time call activity.')}</p>
                        </div>
                    </>
                )}

                {tab === 'report' && (
                    <>
                        <div className="ccx-board">
                            {[['Total', board.total], ['Success', board.success], ['Confirmed', board.confirmed], ['In Progress', board.in_progress], ['Try Again', board.try_again], ['Processed', board.processed]].map(([label, v]) => (
                                <div className="ccx-stat" key={label}><span>{t(label)}</span><b>{v}</b></div>
                            ))}
                        </div>
                        <div className="ccx-card">
                            <h3>{t('Detailed Auto Call Activity')}</h3>
                            {runs.length === 0
                                ? <p className="sm mut">{t('No auto call activity today.')}</p>
                                : runs.map((run, i) => (
                                    <div className="ccx-attn" key={i}>
                                        <span><b>{run.phone}</b><span>{run.staff || ''} · {run.time} · {run.minutes} {t('min')}</span></span>
                                        <span className={`ccx-pill ${run.outcome === 'verified' ? 'green' : run.outcome === 'no_answer' || run.outcome === 'phone_off' ? 'red' : 'grey'}`}>{t(run.outcome_label)}</span>
                                    </div>
                                ))}
                        </div>
                    </>
                )}

                {tab === 'rules' && (
                    <div className="ccx-card">
                        <h3>{t('Announcement voice')}</h3>
                        <p className="sm mut" style={{ marginBottom: 12 }}>{t('The message the customer hears on an auto call. Type it, or choose a recorded voice.')}</p>
                        <div style={{ display: 'flex', gap: 16, flexWrap: 'wrap', marginBottom: 12 }}>
                            {[['text', 'Type text for voice'], ['upload', 'Upload a recording'], ['record', 'Record in browser']].map(([k, label]) => (
                                <label key={k} style={{ display: 'inline-flex', gap: 7, alignItems: 'center', fontSize: 13.5, cursor: 'pointer' }}>
                                    <input type="radio" name="voice_source" checked={r.voice_source === k} onChange={() => setR({ ...r, voice_source: k })} />
                                    {t(label)}
                                </label>
                            ))}
                        </div>
                        {r.voice_source === 'text' && (
                            <textarea className="ccx-fld" rows="3" maxLength={1000} value={r.announcement}
                                onChange={(e) => setR({ ...r, announcement: e.target.value })}
                                placeholder={t('Assalamu alaikum, you ordered from our shop. Press 1 to confirm your order, press 2 if you did not order.')} />
                        )}
                        {r.voice_source !== 'text' && (
                            <p className="sm mut">{t('Recorded announcements start with the calling engine - your choice is saved.')}</p>
                        )}
                        <div style={{ display: 'flex', gap: 14, flexWrap: 'wrap', margin: '16px 0' }}>
                            {keyCard(t('Key 1 Actions'), 'key1_action')}
                            {keyCard(t('Key 2 Actions'), 'key2_action')}
                        </div>
                        <button className="btn pri" disabled={saving} onClick={saveRules}>{saving ? t('Saving...') : t('Save Rules')}</button>
                    </div>
                )}

                {tab === 'integration' && (
                    <div className="ccx-card">
                        <h3>{t('Integration Setup')}</h3>
                        <div className="ccx-attn">
                            <span>
                                <b>{t('PBX number')}</b>
                                <span>{pbx.configured ? pbx.number : t('PBX Call is not configured yet.')}</span>
                            </span>
                            <Link className="btn" href="/call-center/setup">{pbx.configured ? t('Open PBX Setup') : t('Configure from Settings')}</Link>
                        </div>
                        <div className="ccx-attn">
                            <span><b>{t('Mode')}</b><span>{t('Central Auto Call Center')}</span></span>
                        </div>
                        <div className="ccx-attn">
                            <span><b>{t('Rate')}</b><span>{Number(rate).toFixed(2)} TK/min · {t('Balance')} {fmt(balance)}</span></span>
                        </div>
                    </div>
                )}
            </div>
        </AppLayout>
    );
}
