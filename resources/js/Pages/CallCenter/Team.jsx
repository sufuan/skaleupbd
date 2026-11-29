import AppLayout from '@/Layouts/AppLayout';
import { t } from '@/lib/i18n';
import { Head } from '@inertiajs/react';

export default function Team({ rows }) {
    return (
        <AppLayout>
            <Head title={t('Team Report')} />
            <div>
                <div className="ccx-head">
                    <div>
                        <h1>{t('Team Report')}</h1>
                        <p>{t('Who called, how many answered, and how long they talked - last 30 days.')}</p>
                    </div>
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
                                    <td><b>{r.agent}</b></td>
                                    <td>{r.calls}</td>
                                    <td>{r.answer_rate}%</td>
                                    <td>{r.minutes} {t('min')}</td>
                                    <td>—</td>
                                </tr>
                            ))}
                            {rows.length === 0 && (
                                <tr><td colSpan={6} style={{ textAlign: 'center', padding: 26, color: '#64748B' }}>
                                    {t('No calls in the last 30 days')}
                                </td></tr>
                            )}
                        </tbody>
                    </table>
                </div>
            </div>
        </AppLayout>
    );
}
