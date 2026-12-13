import AppLayout from '@/Layouts/AppLayout';
import { t } from '@/lib/i18n';
import { Head, Link, router } from '@inertiajs/react';
import { useState } from 'react';
import CallPanel from '@/Components/CallPanel';

const I = {
    call: <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round"><path d="M22 16.92v3a2 2 0 0 1-2.18 2 19.79 19.79 0 0 1-8.63-3.07 19.5 19.5 0 0 1-6-6 19.79 19.79 0 0 1-3.07-8.67A2 2 0 0 1 4.11 2h3a2 2 0 0 1 2 1.72c.127.96.361 1.903.7 2.81a2 2 0 0 1-.45 2.11L8.09 9.91a16 16 0 0 0 6 6l1.27-1.27a2 2 0 0 1 2.11-.45c.907.339 1.85.573 2.81.7A2 2 0 0 1 22 16.92z" /></svg>,
    wa: <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="#16A34A" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round"><path d="M21 11.5a8.38 8.38 0 0 1-.9 3.8 8.5 8.5 0 0 1-7.6 4.7 8.38 8.38 0 0 1-3.8-.9L3 21l1.9-5.7a8.38 8.38 0 0 1-.9-3.8 8.5 8.5 0 0 1 4.7-7.6 8.38 8.38 0 0 1 3.8-.9h.5a8.48 8.48 0 0 1 8 8v.5z" /></svg>,
};

// The callback status choices from the prototype - each one records
// a real call outcome, so the row leaves (or stays on) this page by data.
const STATUS_ACTIONS = [
    { label: 'Done', outcome: 'verified' },
    { label: 'Not interested', outcome: 'failed' },
    { label: 'Call back later', outcome: 'no_answer' },
    { label: 'Wrong number', outcome: 'wrong_number' },
];

export default function Missed({ pbx, rows }) {
    const [callTarget, setCallTarget] = useState(null);
    const [statusFor, setStatusFor] = useState(null);
    const [statusChoice, setStatusChoice] = useState('verified');

    const setStatus = (row, outcome) => {
        setStatusFor(null);
        router.post('/call-center/log', { order_id: row.order_id || null, phone: row.phone, outcome, minutes: 0 }, { preserveScroll: true });
    };

    return (
        <AppLayout>
            <Head title={t('Missed Calls')} />
            <div>
                <div className="ccx-head">
                    <div>
                        <h1>{t('Missed Calls')}</h1>
                        <p>{t('A missed call is not a lost order. Call back in one click and record what happened.')}</p>
                    </div>
                </div>

                {!pbx.configured && (
                    <div className="ccx-alert">
                        <span>{t('PBX Call is not configured yet.')}</span>
                        <Link href="/call-center/setup">{t('Configure from Settings')} →</Link>
                    </div>
                )}

                <div className="ccx-tbl-wrap">
                    <table className="ccx-tbl">
                        <thead><tr>
                            <th>{t('Customer')}</th><th>{t('Tries')}</th><th>{t('Last try')}</th>
                            <th>{t('Linked order')}</th><th>{t('Status')}</th><th>{t('Actions')}</th>
                        </tr></thead>
                        <tbody>
                            {rows.map((r) => (
                                <tr key={r.phone}>
                                    <td><b>{r.name || t('Unknown')}</b><span className="sub">{r.phone}</span></td>
                                    <td>{r.tries}</td>
                                    <td style={{ whiteSpace: 'nowrap' }}>{r.last_try}<span className="sub">{r.waiting}</span></td>
                                    <td>{r.order_id
                                        ? <Link href={`/orders/${r.order_id}`} className="mini-link">#{r.invoice}</Link>
                                        : '—'}</td>
                                    <td><span className="ccx-pill red">{t('Pending')}</span></td>
                                    <td>
                                        <span style={{ display: 'inline-flex', gap: 7, alignItems: 'center', position: 'relative' }}>
                                            <button className="ccx-icon-btn" title={t('Call back')}
                                                onClick={() => setCallTarget({ id: r.order_id, invoice: r.invoice, name: r.name, phone: r.phone })}>{I.call}</button>
                                            <button className="btn" onClick={() => { setStatusFor(r); setStatusChoice('verified'); }}>{t('Set status')}</button>
                                        </span>
                                    </td>
                                </tr>
                            ))}
                            {rows.length === 0 && (
                                <tr><td colSpan={6} style={{ textAlign: 'center', padding: 26, color: '#64748B' }}>
                                    {t('No missed calls waiting')} - {t('every customer has been reached.')}
                                </td></tr>
                            )}
                        </tbody>
                    </table>
                </div>
            </div>
            {statusFor && (
                <div className="modal-overlay" onClick={() => setStatusFor(null)}>
                    <div className="modal" onClick={(e) => e.stopPropagation()}>
                        <h3>{t('Callback status')}</h3>
                        <p className="sm mut">{statusFor.name || statusFor.phone}</p>
                        {STATUS_ACTIONS.map((a) => (
                            <label key={a.outcome} className="ccx-rule-row" style={{ cursor: 'pointer' }}>
                                <input type="radio" name="cb_status" checked={statusChoice === a.outcome} onChange={() => setStatusChoice(a.outcome)} />
                                <span>{t(a.label)}</span>
                            </label>
                        ))}
                        <div style={{ display: 'flex', gap: 10, justifyContent: 'flex-end', marginTop: 14 }}>
                            <button className="btn" onClick={() => setStatusFor(null)}>{t('Cancel')}</button>
                            <button className="btn pri" onClick={() => setStatus(statusFor, statusChoice)}>{t('Save')}</button>
                        </div>
                    </div>
                </div>
            )}
            {callTarget && <CallPanel target={callTarget} onClose={() => setCallTarget(null)} />}
        </AppLayout>
    );
}
