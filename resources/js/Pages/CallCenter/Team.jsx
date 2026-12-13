import AppLayout from '@/Layouts/AppLayout';
import { t } from '@/lib/i18n';
import { Head } from '@inertiajs/react';

export default function Team({ rows }) {
    const total = rows.reduce((a, r) => a + r.calls, 0);
    const talked = rows.reduce((a, r) => a + (r.talked || 0), 0);
    const missed = rows.reduce((a, r) => a + (r.missed || 0), 0);
    const answerRate = total > 0 ? Math.round(talked / total * 100) : 0;
    const lowest = rows.length > 1 ? Math.min(...rows.map((r) => r.answer_rate)) : null;
    const talkFmt = (m) => m >= 60 ? `${Math.floor(m / 60)}h ${m % 60}m` : `${m}m`;
    return (
        <AppLayout>
            <Head title={t('Team Report')} />
            <div>
                <div className="ccx-head">
                    <div>
                        <h1>{t('Team Report')}</h1>
                        <p>{t('This week, all agents.')}</p>
                    </div>
                </div>

                <div className="ccx-stats">
                    <div className="ccx-stat"><span>{t('Total calls')}</span><b>{total}</b></div>
                    <div className="ccx-stat"><span>{t('Answer rate')}</span><b>{answerRate}%</b></div>
                    <div className="ccx-stat"><span>{t('Avg score')}</span><b>—</b></div>
                    <div className="ccx-stat"><span>{t('Missed')}</span><b>{missed}</b></div>
                </div>
                <div className="ccx-tbl-wrap">
                    <table className="ccx-tbl">
                        <thead><tr>
                            <th>{t('Rank')}</th><th>{t('Agent')}</th><th>{t('Calls')}</th>
                            <th>{t('Answer %')}</th><th>{t('Talk time')}</th><th>{t('Score')}</th>
                        </tr></thead>
                        <tbody>
                            {rows.map((r) => (
                                <tr key={r.agent}>
                                    <td>{r.rank}</td>
                                    <td><b>{r.agent}</b>{lowest !== null && r.answer_rate === lowest && <span className="ccx-pill red" style={{ marginLeft: 8 }}>{t('Needs attention')}</span>}</td>
                                    <td>{r.calls}</td>
                                    <td>{r.answer_rate}%</td>
                                    <td>{talkFmt(r.minutes)}</td>
                                    <td>—</td>
                                </tr>
                            ))}
                            {rows.length === 0 && (
                                <tr><td colSpan={6} style={{ textAlign: 'center', padding: 26, color: '#64748B' }}>
                                    {t('No calls this week')}
                                </td></tr>
                            )}
                        </tbody>
                    </table>
                </div>
            </div>
        </AppLayout>
    );
}
