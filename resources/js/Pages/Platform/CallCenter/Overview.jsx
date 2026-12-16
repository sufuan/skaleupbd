import { Link } from '@inertiajs/react';
import { t } from '@/lib/i18n';
import { ago, d, isBn, money } from '@/Components/CallCenter/helpers';
import AdminShell, { AIcon, PageHeader, Stat } from './AdminShell';

export default function Overview({ counts = {}, stats = {}, attention = {}, chart = [], stock = {}, revenueByKind = {} }) {
    const queue = [];
    if (attention.pending > 0) queue.push({
        tone: 'wr', icon: 'inbox', href: '/admin/call-center/approvals',
        title: t(':count payments waiting', { count: d(attention.pending) }),
        detail: t('Oldest :ago', { ago: ago(attention.oldestAgoMin) }),
    });
    if ((attention.dueNames || []).length > 0) queue.push({
        tone: 'er', icon: 'alert', href: '/admin/call-center/sellers',
        title: t(':count sellers with overdue fee', { count: d(attention.dueNames.length) }),
        detail: attention.dueNames.join(', '),
    });
    if ((attention.low || []).length > 0) queue.push({
        tone: 'wr', icon: 'clock', href: '/admin/call-center/sellers',
        title: t(':count sellers low on minutes', { count: d(attention.low.length) }),
        detail: attention.low.map((s) => `${s.name} (${d(s.minutes)})`).join(', '),
    });
    if (attention.newLeads > 0) queue.push({
        tone: 'in', icon: 'msg', href: '/admin/call-center/contact-leads',
        title: t(':count new contact requests', { count: d(attention.newLeads) }),
        detail: t('Want more than 10 staff'),
    });
    if ((attention.availableNumbers ?? 99) <= 2) queue.push({
        tone: 'wr', icon: 'phone', href: '/admin/call-center/number-stock',
        title: attention.availableNumbers > 0
            ? t('Only :count numbers free', { count: d(attention.availableNumbers) })
            : t('No numbers free'),
        detail: t('Add more numbers'),
    });

    const max = Math.max(1, ...chart.map((c) => Number(c.amount) || 0));
    const stockTotal = (stock.available || 0) + (stock.requested || 0) + (stock.assigned || 0);
    const kinds = [
        ['package', 'Package'], ['number', 'Own number'], ['minutes', 'Minutes'], ['renewal', 'Renewal'],
    ];

    return (
        <AdminShell page="overview" counts={counts}>
            <PageHeader title={t('Call Center Overview')} subtitle={t('What needs your attention today')} />
            <div className="cca-grid4">
                <Stat label={t('Pending approvals')} icon="inbox" value={d(stats.pending)}
                    footer={<Link href="/admin/call-center/approvals">{t('Review')}</Link>} />
                <Stat label={t('Active sellers')} icon="users" value={d(stats.active)}
                    footer={t('of :count', { count: d(stats.totalSellers) })} />
                <Stat label={t('Revenue, 7 days')} icon="trend" value={money(stats.revenue7)}
                    footer={t('from approved payments')} />
                <Stat label={t('Minutes held')} icon="clock" value={d(stats.minutesHeld)}
                    footer={t('all sellers')} />
            </div>

            <div className="cca-grid2">
                <section className="cca-card">
                    <div className="cca-ch"><div><h3>{t('Needs your attention')}</h3></div></div>
                    <div className="cca-cc">
                        {queue.length === 0 ? (
                            <div className="cca-emp">
                                <div className="cca-ei"><AIcon name="check" size={20} /></div>
                                <b>{t('All clear')}</b>
                            </div>
                        ) : queue.map((q, i) => (
                            <div className="cca-q" key={i}>
                                <div className="cca-row" style={{ gap: 12 }}>
                                    <div className={`cca-qi cca-badge cca-${q.tone}`} style={{ padding: 0 }}>
                                        <AIcon name={q.icon} size={16} />
                                    </div>
                                    <div>
                                        <div className="cca-b6">{q.title}</div>
                                        <div className="cca-xs cca-mut">{q.detail}</div>
                                    </div>
                                </div>
                                <Link className="cca-btn cca-out cca-s" href={q.href}>{t('Open')}</Link>
                            </div>
                        ))}
                    </div>
                </section>

                <section className="cca-card">
                    <div className="cca-ch"><div><h3>{t('Revenue (last 7 days)')}</h3></div></div>
                    <div className="cca-cc">
                        <div className="cca-chart">
                            {chart.map((c, i) => {
                                const amount = Number(c.amount) || 0;
                                const isToday = i === chart.length - 1;
                                return (
                                    <div key={i} title={money(amount)}>
                                        <span>{amount > 0 ? money(amount) : ''}</span>
                                        <i className={amount === max && amount > 0 ? 'cca-pk' : ''}
                                            style={{ height: `${Math.max(2, (amount / max) * 78)}%` }} />
                                        <span>{isToday ? t('Today') : (isBn() ? `${d(c.daysAgo)} দিন আগে` : `${c.daysAgo}d`)}</span>
                                    </div>
                                );
                            })}
                        </div>
                    </div>
                </section>
            </div>

            <div className="cca-g2e">
                <section className="cca-card">
                    <div className="cca-ch"><div><h3>{t('Number stock')}</h3></div></div>
                    <div className="cca-cc">
                        <div className="cca-split">
                            {stock.available > 0 ? <i style={{ flex: stock.available, background: 'var(--cca-ok)' }} /> : null}
                            {stock.requested > 0 ? <i style={{ flex: stock.requested, background: 'var(--cca-wr)' }} /> : null}
                            {stock.assigned > 0 ? <i style={{ flex: stock.assigned, background: 'var(--cca-in)' }} /> : null}
                            {stockTotal === 0 ? <i style={{ flex: 1, background: 'var(--cca-muted)' }} /> : null}
                        </div>
                        <div className="cca-row cca-sm" style={{ gap: 18 }}>
                            <span>{t('Available')} <b>{d(stock.available)}</b></span>
                            <span>{t('Requested')} <b>{d(stock.requested)}</b></span>
                            <span>{t('Assigned')} <b>{d(stock.assigned)}</b></span>
                        </div>
                        <div className="cca-kv" style={{ marginTop: 8 }}>
                            <span className="cca-mut">{t('Profit on sales')}</span>
                            <b style={{ color: 'var(--cca-ok)' }}>{money(stock.profit)}</b>
                        </div>
                    </div>
                </section>

                <section className="cca-card">
                    <div className="cca-ch">
                        <div>
                            <h3>{t('Revenue by type')}</h3>
                            <p>{t('Approved payments, all time')}</p>
                        </div>
                    </div>
                    <div className="cca-cc">
                        {kinds.map(([key, label]) => (
                            <div className="cca-kv" key={key}>
                                <span>{t(label)}</span><b>{money(revenueByKind[key])}</b>
                            </div>
                        ))}
                        <div className="cca-kv cca-t">
                            <span>{t('Total')}</span><span>{money(revenueByKind.total)}</span>
                        </div>
                    </div>
                </section>
            </div>
        </AdminShell>
    );
}
