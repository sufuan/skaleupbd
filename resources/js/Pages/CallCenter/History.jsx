import AppLayout from '@/Layouts/AppLayout';
import { t } from '@/lib/i18n';
import { Head, Link, router } from '@inertiajs/react';

const STATUS = {
    verified: ['Answered', 'green'],
    no_answer: ['Missed', 'red'],
    phone_off: ['Missed', 'red'],
    wrong_number: ['Wrong number', 'grey'],
    failed: ['Failed', 'grey'],
};

export default function History({ rows, pagination }) {
    return (
        <AppLayout>
            <Head title={t('Call History')} />
            <div>
                <div className="ccx-head">
                    <div>
                        <h1>{t('Call History')}</h1>
                        <p>{t('Every call: who spoke, when, how long, with recording.')}</p>
                    </div>
                </div>

                <div className="ccx-tbl-wrap">
                    <table className="ccx-tbl">
                        <thead><tr>
                            <th>{t('Agent')}</th><th>{t('Number')}</th><th>{t('Type')}</th><th>{t('Time')}</th>
                            <th>{t('Duration')}</th><th>{t('Status')}</th><th>{t('Recording')}</th>
                        </tr></thead>
                        <tbody>
                            {rows.map((r) => {
                                const st = STATUS[r.outcome] || [r.outcome_label, 'grey'];
                                return (
                                    <tr key={r.id}>
                                        <td>{r.staff || '—'}</td>
                                        <td>{r.phone}{r.invoice && <span className="sub"><Link href={`/orders/${r.order_id}`} className="mini-link">#{r.invoice}</Link></span>}</td>
                                        <td>{r.direction === 'in' ? t('In') : t('Out')}</td>
                                        <td style={{ whiteSpace: 'nowrap' }}>{r.time}</td>
                                        <td>{r.duration_sec > 0 ? `${String(Math.floor(r.duration_sec / 60)).padStart(2, '0')}:${String(r.duration_sec % 60).padStart(2, '0')}` : r.duration > 0 ? `${String(r.duration).padStart(2, '0')}:00` : '00:00'}</td>
                                        <td><span className={`ccx-pill ${st[1]}`}>{t(st[0])}</span></td>
                                        <td>{r.has_recording ? <audio controls preload="none" src={`/call-center/call/${r.id}/recording`} style={{ height: 30, width: 180 }} /> : '—'}</td>
                                    </tr>
                                );
                            })}
                            {rows.length === 0 && (
                                <tr><td colSpan={7} style={{ textAlign: 'center', padding: 26, color: '#64748B' }}>
                                    {t('No calls yet')} - {t('calls you log from an order or the Missed Calls page will appear here.')}
                                </td></tr>
                            )}
                        </tbody>
                    </table>
                </div>

                <div style={{ display: 'flex', alignItems: 'center', gap: 14, padding: '12px 4px', fontSize: 13.5 }}>
                    <span>{t('Page')} {pagination.current} {t('of')} {pagination.last}</span>
                    <span style={{ marginLeft: 'auto', display: 'inline-flex', gap: 14 }}>
                        <button className="mini-link" disabled={pagination.current <= 1} onClick={() => router.get('/call-center/history', { page: pagination.current - 1 }, { preserveState: true })}>‹ {t('Previous')}</button>
                        <button className="mini-link" disabled={pagination.current >= pagination.last} onClick={() => router.get('/call-center/history', { page: pagination.current + 1 }, { preserveState: true })}>{t('Next')} ›</button>
                    </span>
                </div>
            </div>
        </AppLayout>
    );
}
