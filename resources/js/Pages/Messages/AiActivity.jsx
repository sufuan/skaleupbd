import { useState } from 'react';
import { Link, router } from '@inertiajs/react';
import {
    Activity,
    AlertCircle,
    Bot,
    CheckCircle2,
    Clock,
    MessageSquare,
    Settings,
    ShieldAlert,
    ShoppingBag,
    Sparkles,
} from 'lucide-react';
import AppLayout from '@/Layouts/AppLayout';
import {
    Button,
    EmptyState,
    Money,
    PageHeader,
    StatCard,
    StatusBadge,
} from '@/Components/UI/DesignSystem';
import { t } from '@/lib/i18n';

const CH = { facebook: 'Messenger', whatsapp: 'WhatsApp', instagram: 'Instagram' };

export default function AiActivity({
    stats = {},
    metrics,
    draftQueue = [],
    suggestedRules = [],
    handed = [],
    ruleStats = [],
    feed = [],
}) {
    const [dismissedRules, setDismissedRules] = useState([]);
    const visibleRules = (suggestedRules || []).filter((r) => !dismissedRules.includes(r.id));

    return (
        <AppLayout title={t('AI Activity')}>
            <div className="msg-pg">
                <PageHeader
                    title={t('AI Activity')}
                    subtitle={t('What the AI did today - all in one place. To change a rule, change it in Settings; here you only watch and approve.')}
                    action={
                        <>
                            <Link href="/messages/inbox" className="sn-btn sn-btn-sm">
                                <MessageSquare size={14} aria-hidden="true" />
                                <span>{t('Inbox')}</span>
                            </Link>
                            <Link href="/settings?group=ai" className="sn-btn sn-btn-pri sn-btn-sm">
                                <Settings size={14} aria-hidden="true" />
                                <span>{t('Configure AI in Settings')}</span>
                            </Link>
                        </>
                    }
                />

                {/* Today's AI Summary KPIs */}
                <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-4">
                    <StatCard
                        label={t('AI replies today')}
                        value={Number(stats.ai_replies_today || 0).toLocaleString('en-IN')}
                        sub={stats.orders_taken ? `${stats.orders_taken} ${t('orders taken')}` : t('Across Facebook & comments')}
                        icon={Bot}
                    />
                    <StatCard
                        label={t('Sent by AI itself')}
                        value={Number(stats.sent_by_ai || 0).toLocaleString('en-IN')}
                        sub={stats.orders_revenue ? <><Money value={stats.orders_revenue} /> {t('revenue')}</> : t('Verified live stock & price')}
                        icon={CheckCircle2}
                    />
                    <StatCard
                        label={t('Drafts waiting for you')}
                        value={Number(stats.drafts_waiting || 0).toLocaleString('en-IN')}
                        sub={t('Needs seller approval')}
                        icon={Clock}
                    />
                    <StatCard
                        label={t('Handed to human')}
                        value={Number(stats.handed || 0).toLocaleString('en-IN')}
                        sub={t('AI stopped and called you')}
                        icon={AlertCircle}
                    />
                </div>

                {/* 7-Day Performance & Money Guard Metrics */}
                {metrics && (
                    <section className="sn-card">
                        <div className="mb-3 flex flex-wrap items-center justify-between gap-2">
                            <h3 className="m-0 flex items-center gap-2 text-[15px] font-bold text-[var(--ink)]">
                                <Activity size={16} aria-hidden="true" />
                                <span>{t('Last 7 days - how the AI is doing')}</span>
                            </h3>
                            <span className="text-[12px] text-[var(--mut)]">
                                {t('Counted from the AI activity log of the last 7 days.')}
                            </span>
                        </div>
                        <div className="grid grid-cols-2 gap-3 sm:grid-cols-4 lg:grid-cols-7">
                            <div className="rounded-xl border border-[var(--line)] bg-[var(--track-bg)] p-3">
                                <div className="text-[20px] font-extrabold sn-num text-[var(--ink)]">{metrics.auto_sent}</div>
                                <div className="text-[11.5px] font-semibold text-[var(--mut)]">{t('Auto-sent')}</div>
                            </div>
                            <div className="rounded-xl border border-[var(--line)] bg-[var(--track-bg)] p-3">
                                <div className="text-[20px] font-extrabold sn-num text-[var(--ink)]">{metrics.drafts}</div>
                                <div className="text-[11.5px] font-semibold text-[var(--mut)]">{t('Drafts made')}</div>
                            </div>
                            <div className="rounded-xl border border-[var(--bad-line)] bg-[var(--bad-bg)] p-3">
                                <div className="text-[20px] font-extrabold sn-num text-[var(--bad)]">{metrics.flagged}</div>
                                <div className="text-[11.5px] font-semibold text-[var(--bad)]">{t('Flagged by the money guard')}</div>
                            </div>
                            <div className="rounded-xl border border-[var(--line)] bg-[var(--track-bg)] p-3">
                                <div className="text-[20px] font-extrabold sn-num text-[var(--ink)]">{metrics.handed}</div>
                                <div className="text-[11.5px] font-semibold text-[var(--mut)]">{t('Handed to human')}</div>
                            </div>
                            <div className="rounded-xl border border-[var(--line)] bg-[var(--track-bg)] p-3">
                                <div className="text-[20px] font-extrabold sn-num text-[var(--ink)]">
                                    {metrics.auto_rate === null || metrics.auto_rate === undefined ? '—' : `${metrics.auto_rate}%`}
                                </div>
                                <div className="text-[11.5px] font-semibold text-[var(--mut)]">{t('Auto-send rate')}</div>
                            </div>
                            <div className="rounded-xl border border-[var(--line)] bg-[var(--track-bg)] p-3">
                                <div className="text-[20px] font-extrabold sn-num text-[var(--ink)]">
                                    {metrics.talker_share === null || metrics.talker_share === undefined ? '—' : `${metrics.talker_share}%`}
                                </div>
                                <div className="text-[11.5px] font-semibold text-[var(--mut)]">{t('Model-phrased')}</div>
                            </div>
                            <div className="rounded-xl border border-[var(--line)] bg-[var(--track-bg)] p-3">
                                <div className="text-[20px] font-extrabold sn-num text-[var(--ink)]">
                                    {metrics.avg_latency_s === null || metrics.avg_latency_s === undefined ? '—' : `${metrics.avg_latency_s}s`}
                                </div>
                                <div className="text-[11.5px] font-semibold text-[var(--mut)]">{t('Avg answer time')}</div>
                            </div>
                        </div>
                    </section>
                )}

                {/* Draft Queue */}
                <section className="space-y-3">
                    <h3 className="m-0 text-[15px] font-bold text-[var(--ink)]">
                        {t('Draft queue - waiting for your approval')}
                    </h3>

                    {draftQueue.length > 0 ? (
                        <div className="space-y-2.5">
                            {draftQueue.map((d) => {
                                const isFlagged = d.status === 'flagged';
                                const isOrderSummary = d.summary_kind === 'order_summary';
                                return (
                                    <div key={`${d.kind}-${d.id}`} className={`sn-card !p-4 ${isFlagged ? 'border-[var(--bad-line)]' : ''}`.trim()}>
                                        <div className="flex flex-wrap items-center gap-2">
                                            <strong className="text-[14px] text-[var(--ink)]">{d.customer}</strong>
                                            <StatusBadge label={CH[d.channel] || d.channel} tone="info" dot={false} />
                                            {isOrderSummary && <StatusBadge label={t('AI Order Summary')} tone="ok" dot={false} />}
                                            {isFlagged && <StatusBadge label={t('Money figures did not match')} tone="bad" />}
                                        </div>

                                        {d.customer_text && (
                                            <div className="mt-1.5 text-[12.5px] text-[var(--mut)]">
                                                {t('Customer')}: "{d.customer_text}"
                                            </div>
                                        )}

                                        <div className="mt-1.5 text-[13.5px] text-[var(--ink)]">
                                            {isOrderSummary ? (
                                                <span>{d.body || t('Order details came in - the AI made an order summary.')}</span>
                                            ) : (
                                                <span>
                                                    {t('AI draft')}: "{d.body}"
                                                    {d.rule ? <span className="text-[var(--mut)]"> ({d.rule})</span> : ''}
                                                </span>
                                            )}
                                        </div>

                                        {isFlagged && (
                                            <div className="msg-guard-alert mt-2">
                                                <ShieldAlert size={14} className="shrink-0 mt-0.5" aria-hidden="true" />
                                                <span>{t('Money Guard blocked auto-send until you verify the figures.')}</span>
                                            </div>
                                        )}

                                        <div className="mt-3 flex flex-wrap gap-2">
                                            {d.kind === 'chat' ? (
                                                <>
                                                    <Button
                                                        variant="primary"
                                                        size="sm"
                                                        onClick={() => router.post(`/messages/drafts/${d.id}/approve`, {}, { preserveScroll: true })}
                                                    >
                                                        {isOrderSummary ? t('Approve & Create Order') : t('Approve & Send')}
                                                    </Button>
                                                    <Link href={`/messages/inbox?c=${d.conversation_id}`} className="sn-btn sn-btn-sm">
                                                        {t('Open chat')}
                                                    </Link>
                                                </>
                                            ) : (
                                                <>
                                                    <Button
                                                        variant="primary"
                                                        size="sm"
                                                        onClick={() => router.post(`/messages/comment-replies/${d.id}/approve`, {}, { preserveScroll: true })}
                                                    >
                                                        {t('Approve & Send')}
                                                    </Button>
                                                    <Link href="/messages/comments" className="sn-btn sn-btn-sm">
                                                        {t('Open comments')}
                                                    </Link>
                                                </>
                                            )}
                                        </div>
                                    </div>
                                );
                            })}
                        </div>
                    ) : (
                        <div className="sn-card">
                            <EmptyState
                                icon={CheckCircle2}
                                title={t('No drafts are waiting.')}
                                description={t('When the AI needs confirmation before replying or creating an order, drafts appear here.')}
                            />
                        </div>
                    )}
                </section>

                {/* Suggested Rule Brain Additions (Nothing enters Rule Brain without seller approval) */}
                {visibleRules.length > 0 && (
                    <section className="space-y-3">
                        <div className="flex flex-wrap items-center justify-between gap-2">
                            <h3 className="m-0 flex items-center gap-2 text-[15px] font-bold text-[var(--ink)]">
                                <Sparkles size={16} style={{ color: 'var(--sn-acc)' }} aria-hidden="true" />
                                <span>{t('Suggested Q&A rules - approve before adding to Rule Brain')}</span>
                            </h3>
                            <span className="text-[12px] text-[var(--mut)]">
                                {t('Nothing enters the Rule Brain without your approval.')}
                            </span>
                        </div>
                        <div className="grid grid-cols-1 gap-3 md:grid-cols-2">
                            {visibleRules.map((sr) => (
                                <div key={sr.id} className="sn-card !p-4 flex flex-col justify-between gap-2.5">
                                    <div>
                                        <div className="flex flex-wrap items-center justify-between gap-2">
                                            <strong className="text-[13.5px] text-[var(--ink)]">{sr.title}</strong>
                                            <StatusBadge label={`${sr.occurrences}× ${t('asked today')}`} tone="plum" dot={false} />
                                        </div>
                                        <div className="mt-1.5 text-[12px] text-[var(--mut)]">
                                            {t('Customer asked')}: "{sr.trigger_sample}"
                                        </div>
                                        <div className="mt-1.5 rounded-lg border border-[var(--line)] bg-[var(--track-bg)] p-2.5 text-[12.5px] text-[var(--ink)]">
                                            "{sr.proposed_reply}"
                                        </div>
                                    </div>
                                    <div className="flex flex-wrap gap-2">
                                        <Link href="/settings?group=ai" className="sn-btn sn-btn-pri sn-btn-sm">
                                            {t('Review & Approve in Settings')}
                                        </Link>
                                        <Button
                                            variant="ghost"
                                            size="sm"
                                            onClick={() => setDismissedRules((prev) => [...prev, sr.id])}
                                        >
                                            {t('Dismiss')}
                                        </Button>
                                    </div>
                                </div>
                            ))}
                        </div>
                    </section>
                )}

                {/* Handed to a human */}
                <section className="space-y-3">
                    <h3 className="m-0 text-[15px] font-bold text-[var(--ink)]">
                        {t('Handed to a human - why?')}
                    </h3>
                    {handed.length > 0 ? (
                        <div className="space-y-2.5">
                            {handed.map((h) => (
                                <div key={h.id} className="sn-card !p-4">
                                    <div className="flex flex-wrap items-center justify-between gap-2">
                                        <div className="flex flex-wrap items-center gap-2">
                                            <strong className="text-[14px] text-[var(--ink)]">{h.customer}</strong>
                                            <StatusBadge label={CH[h.channel] || h.channel} tone="info" dot={false} />
                                        </div>
                                        <Link href={`/messages/inbox?c=${h.id}`} className="sn-btn sn-btn-sm">
                                            {t('Open chat')}
                                        </Link>
                                    </div>
                                    <div className="mt-1.5 text-[13px] font-semibold text-[var(--ink)]">{h.reason}</div>
                                    {h.last && (
                                        <div className="mt-1 text-[12.5px] text-[var(--mut)]">
                                            "{h.last}" — {t('the AI stopped and called you.')}
                                        </div>
                                    )}
                                </div>
                            ))}
                        </div>
                    ) : (
                        <div className="sn-card">
                            <EmptyState
                                icon={ShoppingBag}
                                title={t('Nothing has been handed to a human.')}
                                description={t('Chats paused by Stock 0, Money Guard, or custom requests will appear here.')}
                            />
                        </div>
                    )}
                </section>

                {/* Which rule ran today */}
                <section className="sn-card">
                    <div className="mb-3 flex flex-wrap items-center justify-between gap-2">
                        <h3 className="m-0 text-[15px] font-bold text-[var(--ink)]">
                            {t('Which rule ran how many times - today')}
                        </h3>
                        <Link href="/settings?group=ai" className="text-[12.5px] font-bold text-[var(--acc-ink)] hover:underline">
                            {t('See the rule in Settings')}
                        </Link>
                    </div>
                    <div className="overflow-x-auto">
                        <table className="tbl">
                            <thead>
                                <tr>
                                    <th>{t('Rule')}</th>
                                    <th>{t('Times run')}</th>
                                    <th>{t('Last ran')}</th>
                                    <th></th>
                                </tr>
                            </thead>
                            <tbody>
                                {ruleStats.map((r) => (
                                    <tr key={r.name}>
                                        <td className="font-semibold">{r.name}</td>
                                        <td className="sn-num font-bold">{r.count}</td>
                                        <td className="text-[var(--mut)]">{r.last}</td>
                                        <td className="text-right">
                                            <Link href="/settings?group=ai" className="font-semibold text-[var(--acc-ink)] hover:underline">
                                                {t('See the rule in Settings')}
                                            </Link>
                                        </td>
                                    </tr>
                                ))}
                                {ruleStats.length === 0 && (
                                    <tr>
                                        <td colSpan={4} className="py-6 text-center text-[var(--mut)]">{t('No rules yet')}</td>
                                    </tr>
                                )}
                            </tbody>
                        </table>
                    </div>
                </section>

                {/* Latest feed */}
                <section className="sn-card">
                    <h3 className="m-0 mb-3 text-[15px] font-bold text-[var(--ink)]">
                        {t('Latest activity')}
                    </h3>
                    {feed.length > 0 ? (
                        <div className="divide-y divide-[var(--line)]">
                            {feed.map((a, i) => (
                                <div key={i} className="flex flex-wrap items-center justify-between gap-2 py-2.5 text-[13px]">
                                    <div>
                                        <strong className="text-[var(--ink)]">{a.action}</strong>
                                        <span className="text-[var(--mut)]"> — {a.detail}</span>
                                    </div>
                                    <span className="text-[11.5px] text-[var(--mut)] whitespace-nowrap">{a.when}</span>
                                </div>
                            ))}
                        </div>
                    ) : (
                        <EmptyState
                            icon={Activity}
                            title={t('No recent AI activity yet.')}
                            description={t('Replies, order summaries, and Money Guard checks will appear here as messages arrive.')}
                        />
                    )}
                </section>
            </div>
        </AppLayout>
    );
}
