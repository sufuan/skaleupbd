import { Link } from '@inertiajs/react';
import CallCenterShell, { useCallCenter } from '@/Components/CallCenter/CallCenterShell';
import { Badge, Card, EmptyState, Icon, PageHeader, StatCard } from '@/Components/CallCenter/Primitives';
import { ago, d } from '@/Components/CallCenter/helpers';
import { t } from '@/lib/i18n';

function DashboardBody({ stats, hours = [], callbacksPreview = [] }) {
    const { startCall, shell } = useCallCenter();
    const maxHour = hours.length > 0 ? Math.max(1, ...hours.map((h) => h.count)) : 1;

    const attentionRows = [
        [t('Not called'), stats.not_called, 'nocall'],
        [t('Late'), stats.late, 'late'],
        [t('With owner'), stats.with_owner, 'owner'],
    ];

    return (
        <>
            <PageHeader
                title={t('Call Dashboard')}
                subtitle={t('Today at a glance')}
                action={stats.callbacks_due > 0 ? (
                    <Link href="/call-center/missed" className="cc2-btn des">
                        {t('Callbacks due')}: {d(stats.callbacks_due)}
                    </Link>
                ) : null}
            />

            <div className="cc2-grid4">
                <StatCard
                    label={t('Calls today')}
                    icon="phone"
                    value={d(stats.calls_today)}
                    footer={stats.calls_today > 0 && stats.answered_pct !== null
                        ? `${d(stats.answered_pct)}% ${t('answered')}`
                        : null}
                />
                <StatCard
                    label={t('Orders confirmed')}
                    icon="check"
                    value={d(stats.confirmed_today)}
                    footer={t('via calls today')}
                />
                <StatCard
                    label={t('Not called / late')}
                    icon="clock"
                    value={`${d(stats.not_called)} / ${d(stats.late)}`}
                    footer={<Link href="/call-center/orders?filter=late" className="cc2-link">{t('View')}</Link>}
                />
                <div className={`cc2-card cc2-stat ${stats.low_balance ? 'warn' : ''}`}>
                    <div className="sl">
                        <span>{t('Balance')}</span>
                        <Icon name="wallet" size={16} />
                    </div>
                    <div className="sv">
                        {d(stats.minutes)} <span className="cc2-sm cc2-mut">{t('min')}</span>
                    </div>
                    <div className="sf">
                        {stats.low_balance ? <><Badge tone="wr">{t('Low balance')}</Badge>{' '}</> : null}
                        <Link href="/call-center/setup" className="cc2-link">{t('Buy minutes')}</Link>
                    </div>
                </div>
            </div>

            <div className="cc2-grid2">
                <Card title={t('Calls by hour')}>
                    {hours.length > 0 ? (
                        <div className="cc2-chart">
                            {hours.map((h) => (
                                <div key={h.hour} title={String(h.count)}>
                                    <i
                                        className={h.peak ? 'pk' : ''}
                                        style={{ height: `${(h.count / maxHour) * 100}%` }}
                                    />
                                    <span>{d(h.label)}</span>
                                </div>
                            ))}
                        </div>
                    ) : (
                        <EmptyState
                            icon="chart"
                            title={t('No calls yet today')}
                            description={t('The chart appears once calls start.')}
                        />
                    )}
                </Card>

                <Card title={t('Needs attention')}>
                    {attentionRows.map(([label, count, filterKey]) => (
                        <div key={filterKey} className="cc2-li">
                            <span>{label}</span>
                            <span className="cc2-row">
                                <b>{d(count)}</b>
                                <Link href={`/call-center/orders?filter=${filterKey}`} className="cc2-link cc2-sm">
                                    {t('View')}
                                </Link>
                            </span>
                        </div>
                    ))}
                    {callbacksPreview.map((m) => (
                        <div key={m.id} className="cc2-li">
                            <div>
                                <b>{m.name}</b>
                                <div className="cc2-xs cc2-mut">{m.phone} · {ago(m.ago_minutes)}</div>
                            </div>
                            <button
                                type="button"
                                className="cc2-btn sm2 out"
                                disabled={!!shell.block_reason}
                                onClick={() => startCall({
                                    phone: m.phone,
                                    name: m.name,
                                    orderId: m.order_id,
                                    invoice: m.invoice,
                                    missedCallbackId: m.id,
                                })}
                            >
                                {t('Call')}
                            </button>
                        </div>
                    ))}
                </Card>
            </div>
        </>
    );
}

export default function Dashboard({ shell, stats, hours = [], callbacks_preview = [] }) {
    return (
        <CallCenterShell title={t('Call Dashboard')} shell={shell}>
            <DashboardBody stats={stats} hours={hours} callbacksPreview={callbacks_preview} />
        </CallCenterShell>
    );
}
