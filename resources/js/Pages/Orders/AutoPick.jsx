import { useMemo } from 'react';
import { Head, Link, router } from '@inertiajs/react';
import { ArrowRight, CheckCircle2, Layers, Power, Zap } from 'lucide-react';
import AppLayout from '@/Layouts/AppLayout';
import { PageHeader } from '@/Components/UI/DesignSystem';
import { t } from '@/lib/i18n';
import { StatusPill, fmtInt } from './ui';

export default function AutoPick({ queues = [], autoOpen = false, myToday = 0 }) {
    const toggleAutoOpen = () => {
        router.post('/orders/autopick/toggle', { enabled: !autoOpen }, { preserveScroll: true });
    };

    const pickNext = (status) => {
        router.get(`/orders/autopick/${encodeURIComponent(status)}/next`);
    };

    const uniqueQueues = useMemo(() => {
        const list = Array.isArray(queues) ? queues : [];
        const seen = new Map();
        for (const q of list) {
            if (!q?.status) continue;
            seen.set(q.status, (seen.get(q.status) || 0) + Number(q.count || 0));
        }
        return Array.from(seen.entries()).map(([status, count]) => ({ status, count }));
    }, [queues]);

    const totalWaiting = uniqueQueues.reduce((s, q) => s + q.count, 0);

    return (
        <AppLayout title={t('Auto Pick Orders')}>
            <Head title={t('Auto Pick Orders')} />
            <div className="ord-pg">
                <PageHeader
                    title={t('Auto Pick Orders')}
                    subtitle={t('Assign and open the next unworked order automatically so agents never collide on the same call')}
                    action={
                        <Link href="/orders" className="sn-btn">
                            {t('Order List')}
                        </Link>
                    }
                />

                {/* Top Control Strip */}
                <div className="ord-card" style={{ display: 'flex', flexWrap: 'wrap', alignItems: 'center', justifyContent: 'space-between', gap: 16 }}>
                    <div style={{ display: 'flex', alignItems: 'center', gap: 12 }}>
                        <span className="ord-modal-ic" aria-hidden="true">
                            <Zap size={18} strokeWidth={2} />
                        </span>
                        <div>
                            <div style={{ fontSize: 15, fontWeight: 700, color: 'var(--ink)' }}>
                                {t('Auto-open next order after action')}
                            </div>
                            <div className="ord-sub">
                                {autoOpen
                                    ? t('Enabled — approving or updating an order immediately opens the next one in queue.')
                                    : t('Paused — you pick each order manually from the queues below.')}
                            </div>
                        </div>
                    </div>
                    <button
                        type="button"
                        className={`sn-btn ${autoOpen ? 'sn-btn-pri' : ''}`}
                        onClick={toggleAutoOpen}
                    >
                        <Power size={14} aria-hidden="true" />
                        <span>{autoOpen ? t('Auto-Open ON') : t('Turn Auto-Open ON')}</span>
                    </button>
                </div>

                {/* Today Progress */}
                <div className="ord-kpi-grid">
                    <div className="ord-kpi">
                        <div className="ord-kpi-lbl">{t('Waiting Across Queues')}</div>
                        <div className="ord-kpi-val sn-num">{fmtInt(totalWaiting)}</div>
                        <div className="ord-kpi-sub">{t('Orders available to claim right now')}</div>
                    </div>
                    <div className="ord-kpi">
                        <div className="ord-kpi-lbl">{t('Worked by You Today')}</div>
                        <div className="ord-kpi-val sn-num" style={{ color: 'var(--ok)' }}>
                            {fmtInt(myToday)}
                        </div>
                        <div className="ord-kpi-sub">{t('Confirmed & processed orders today')}</div>
                    </div>
                    <div className="ord-kpi">
                        <div className="ord-kpi-lbl">{t('Active Queues')}</div>
                        <div className="ord-kpi-val sn-num">{fmtInt(uniqueQueues.filter((q) => q.count > 0).length)}</div>
                        <div className="ord-kpi-sub">{t('Queues with pending items')}</div>
                    </div>
                    <div className="ord-kpi">
                        <div className="ord-kpi-lbl">{t('Queue Mode')}</div>
                        <div className="ord-kpi-val" style={{ fontSize: 17 }}>
                            {autoOpen ? t('Continuous') : t('Manual Pick')}
                        </div>
                        <div className="ord-kpi-sub">{t('Collision-safe lock per agent')}</div>
                    </div>
                </div>

                {/* Status Queues Grid */}
                <section>
                    <h2 style={{ margin: '0 0 10px', fontSize: 14, fontWeight: 700, color: 'var(--ink)', display: 'flex', alignItems: 'center', gap: 6 }}>
                        <Layers size={15} style={{ color: 'var(--acc)' }} aria-hidden="true" />
                        <span>{t('Pick Next Order by Queue')}</span>
                    </h2>
                    <div className="ord-queue-grid">
                        {uniqueQueues.map((q) => {
                            const empty = q.count === 0;
                            return (
                                <div key={q.status} className="ord-queue-card">
                                    <div style={{ display: 'flex', alignItems: 'center', justifyContent: 'space-between', gap: 8 }}>
                                        <StatusPill status={q.status} />
                                        {empty && (
                                            <span className="ord-chip is-ok">
                                                <CheckCircle2 size={11} aria-hidden="true" />
                                                <span>{t('Clear')}</span>
                                            </span>
                                        )}
                                    </div>
                                    <div>
                                        <div className="ord-queue-cnt sn-num">{fmtInt(q.count)}</div>
                                        <div className="ord-sub">{t('orders waiting in queue')}</div>
                                    </div>
                                    <button
                                        type="button"
                                        className={`sn-btn ${!empty ? 'sn-btn-pri' : ''}`}
                                        style={{ justifyContent: 'center', marginTop: 4 }}
                                        disabled={empty}
                                        onClick={() => pickNext(q.status)}
                                    >
                                        <span>{empty ? t('Queue Empty') : t('Pick Next Order')}</span>
                                        {!empty && <ArrowRight size={14} aria-hidden="true" />}
                                    </button>
                                </div>
                            );
                        })}
                    </div>
                </section>
            </div>
        </AppLayout>
    );
}
