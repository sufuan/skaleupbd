import { Link } from '@inertiajs/react';
import ModuleSettingsShortcut from '@/Components/ModuleSettingsShortcut';
import CallCenterShell, { useCallCenter } from '@/Components/CallCenter/CallCenterShell';
import { Badge, Card, EmptyState, Icon, PageHeader, StatCard } from '@/Components/CallCenter/Primitives';
import { ago, d } from '@/Components/CallCenter/helpers';
import { t } from '@/lib/i18n';

function DashboardBody({ stats = {}, hours = [], callbacksPreview = [] }) {
    const { startCall, shell } = useCallCenter();
    const callsToday = Number(stats.calls_today) || 0;
    const confirmedToday = Number(stats.confirmed_today) || 0;
    const confirmPct = callsToday > 0 ? Math.round((confirmedToday / callsToday) * 100) : null;
    const maxHour = hours.length > 0 ? Math.max(1, ...hours.map((h) => Number(h.count) || 0)) : 1;
    const peakHour = hours.reduce((best, h) => ((Number(h.count) || 0) > (Number(best?.count) || 0) ? h : best), null);

    const attentionRows = [
        [t('Not called'), stats.not_called ?? 0, 'nocall', 'wr'],
        [t('Late'), stats.late ?? 0, 'late', 'er'],
        [t('With owner'), stats.with_owner ?? 0, 'owner', 'in'],
    ];

    return (
        <>
            <PageHeader
                title={t('Call Dashboard')}
                subtitle={t('Today at a glance — calls, confirmations, callbacks, and minutes balance')}
                action={(
                    <div className="cc2-row" style={{ gap: 8, flexWrap: 'wrap' }}>
                        <ModuleSettingsShortcut href="/settings?group=pbx" label="PBX Settings" className="cc2-btn out" />
                        <Link href="/call-center/orders" className="cc2-btn out">
                            <Icon name="list" size={15} />
                            <span>{t('Order Calls')}</span>
                        </Link>
                        {Number(stats.callbacks_due) > 0 ? (
                            <Link href="/call-center/missed" className="cc2-btn des">
                                <Icon name="phone" size={15} />
                                <span>{t('Callbacks due')}: {d(stats.callbacks_due)}</span>
                            </Link>
                        ) : (
                            <Link href="/call-center/setup" className="cc2-btn">
                                <Icon name="wallet" size={15} />
                                <span>{t('Buy minutes')}</span>
                            </Link>
                        )}
                    </div>
                )}
            />

            <div className="cc2-grid4">
                <StatCard
                    label={t('Calls today')}
                    icon="phone"
                    value={d(callsToday)}
                    footer={callsToday > 0 && stats.answered_pct !== null && stats.answered_pct !== undefined
                        ? `${d(stats.answered_pct)}% ${t('answered')}`
                        : t('No calls logged yet')}
                />
                <StatCard
                    label={t('Orders confirmed')}
                    icon="check"
                    value={d(confirmedToday)}
                    footer={confirmPct !== null
                        ? `${d(confirmPct)}% ${t('of today’s calls')}`
                        : t('via calls today')}
                />
                <StatCard
                    label={t('Not called / late')}
                    icon="clock"
                    value={`${d(stats.not_called ?? 0)} / ${d(stats.late ?? 0)}`}
                    footer={<Link href="/call-center/orders?filter=late" className="cc2-link">{t('Open late queue')}</Link>}
                />
                <div className={`cc2-card cc2-stat ${stats.low_balance ? 'warn' : ''}`}>
                    <div className="sl">
                        <span>{t('Balance')}</span>
                        <Icon name="wallet" size={16} />
                    </div>
                    <div className="sv">
                        {d(stats.minutes ?? 0)} <span className="cc2-sm cc2-mut">{t('min')}</span>
                    </div>
                    <div className="sf">
                        {stats.low_balance ? <><Badge tone="wr">{t('Low balance')}</Badge>{' '}</> : null}
                        <Link href="/call-center/setup" className="cc2-link">{t('Buy minutes')}</Link>
                    </div>
                </div>
            </div>

            <div className="cc2-grid2">
                <Card
                    title={t('Calls by hour')}
                    description={peakHour && Number(peakHour.count) > 0
                        ? `${t('Peak hour')}: ${d(peakHour.label)} (${d(peakHour.count)})`
                        : t('Hourly activity updates automatically as calls complete')}
                    action={<Link href="/call-center/report" className="cc2-link cc2-sm">{t('View report')}</Link>}
                >
                    {hours.length > 0 ? (
                        <div className="cc2-chart">
                            {hours.map((h) => (
                                <div key={h.hour} title={`${d(h.label)}: ${d(h.count)}`}>
                                    <i
                                        className={h.peak ? 'pk' : ''}
                                        style={{ height: `${Math.max(4, ((Number(h.count) || 0) / maxHour) * 100)}%` }}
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

                <Card
                    title={t('Needs attention')}
                    description={t('Pending confirmation queues and missed incoming callbacks')}
                    action={<Link href="/call-center/missed" className="cc2-link cc2-sm">{t('All missed')}</Link>}
                >
                    {attentionRows.map(([label, count, filterKey, tone]) => (
                        <div key={filterKey} className="cc2-li">
                            <span className="cc2-row" style={{ gap: 8 }}>
                                <span>{label}</span>
                                {Number(count) > 0 ? <Badge tone={tone}>{d(count)}</Badge> : <Badge tone="ok">{d(0)}</Badge>}
                            </span>
                            <Link href={`/call-center/orders?filter=${filterKey}`} className="cc2-link cc2-sm">
                                {t('View')}
                            </Link>
                        </div>
                    ))}
                    {callbacksPreview.length > 0 ? (
                        <div style={{ marginTop: 10, paddingTop: 10, borderTop: '1px solid var(--cc-bd)' }}>
                            <div className="cc2-xs cc2-mut" style={{ fontWeight: 600, marginBottom: 4 }}>
                                {t('Recent missed callbacks')}
                            </div>
                            {callbacksPreview.map((m) => (
                                <div key={m.id} className="cc2-li">
                                    <div style={{ minWidth: 0 }}>
                                        <b>{m.name}</b>
                                        <div className="cc2-xs cc2-mut" style={{ fontVariantNumeric: 'tabular-nums' }}>
                                            {m.phone} · {ago(m.ago_minutes)}
                                        </div>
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
                                        <Icon name="phone" size={13} />
                                        <span>{t('Call')}</span>
                                    </button>
                                </div>
                            ))}
                        </div>
                    ) : null}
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
