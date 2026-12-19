import { router } from '@inertiajs/react';
import { t } from '@/lib/i18n';
import { d, money } from '@/Components/CallCenter/helpers';
import AdminShell, { Badge, Empty, PageHeader, Stat, Tabs, Who } from './AdminShell';

export default function Usage({ counts = {}, settings = {}, range = 7, rows = [], stats = {} }) {
    const sorted = [...rows].sort((a, b) => (b.used || 0) - (a.used || 0));
    const maxUsed = Math.max(1, ...sorted.map((r) => Number(r.used) || 0));
    const changeRange = (v) => router.get('/admin/call-center/usage-reports',
        { range: Number(v) }, { preserveState: true, preserveScroll: true });

    return (
        <AdminShell page="usage" counts={counts}>
            <PageHeader title={t('Usage Reports')}
                subtitle={t('Calls and minutes across sellers')}
                action={(
                    <Tabs value={String(range)} onChange={changeRange} items={[
                        ['1', t('Today')], ['7', t('7 days')], ['30', t('30 days')],
                    ]} />
                )} />
            <div className="cca-grid4">
                <Stat label={t('Total calls')} icon="phone" value={d(stats.calls)} />
                <Stat label={t('Minutes used')} icon="clock" value={d(stats.used)}
                    footer={t('Approx. value :amount', { amount: money((Number(stats.used) || 0) * (Number(settings.rate) || 0)) })} />
                <Stat label={t('Orders not called')} icon="alert" value={d(stats.notCalled)} />
                <Stat label={t('Avg late rate')} icon="trend" value={`${d(stats.avgLate)}%`}
                    footer={t('of orders called late')} />
            </div>
            <div className="cca-tw">
                <div className="cca-twh"><h3>{t('By seller')}</h3></div>
                {sorted.length === 0 ? (
                    <Empty icon="chart" title={t('No usage recorded in this period')} />
                ) : (
                    <table className="cca-tbl">
                        <thead><tr>
                            <th>{t('Seller')}</th><th>{t('Calls')}</th><th>{t('Minutes used')}</th>
                            <th>{t('Not called')}</th><th>{t('Late rate')}</th><th>{t('Balance')}</th>
                        </tr></thead>
                        <tbody>
                            {sorted.map((r, i) => (
                                <tr key={r.shop + i}>
                                    <td data-label={t('Seller')}><Who shop={r.shop} sub={r.owner} /></td>
                                    <td data-label={t('Calls')}>{d(r.calls)}</td>
                                    <td data-label={t('Minutes used')}>
                                        <div style={{ minWidth: 120 }}>
                                            <b>{d(r.used)}</b>
                                            <div className="cca-prog" style={{ marginTop: 4 }}>
                                                <i style={{ width: `${((Number(r.used) || 0) / maxUsed) * 100}%` }} />
                                            </div>
                                        </div>
                                    </td>
                                    <td data-label={t('Not called')}>{d(r.notCalled)}</td>
                                    <td data-label={t('Late rate')}>
                                        <span className="cca-row" style={{ gap: 6 }}>
                                            {d(r.latePct)}%
                                            {r.latePct > 25 ? <Badge tone="er">{t('High')}</Badge> : null}
                                        </span>
                                    </td>
                                    <td data-label={t('Balance')}>
                                        <span className="cca-row" style={{ gap: 6 }}>
                                            {d(r.balance)}
                                            {r.balance < 30 ? <Badge tone="wr">{t('Low')}</Badge> : null}
                                        </span>
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                )}
            </div>
        </AdminShell>
    );
}
