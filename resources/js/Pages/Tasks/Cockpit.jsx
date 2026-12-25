import { useState } from 'react';
import { Link, router } from '@inertiajs/react';
import {
    AlertTriangle,
    CheckCircle2,
    Clock,
    ExternalLink,
    PhoneCall,
    Plus,
} from 'lucide-react';
import { Badge } from '@/Components/shadcn/badge';
import { Button } from '@/Components/shadcn/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/Components/shadcn/card';
import { t } from '@/lib/i18n';
import { toLocaleDigits } from '@/lib/money';
import TasksShell from './TasksShell';
import {
    FOLLOWUP_TYPE_LABELS,
    FollowUpStatusBadge,
    OutcomeModal,
    ScheduleFollowUpModal,
    TaskPriorityBadge,
} from './parts';

const fmtNum = (n) => toLocaleDigits(Number(n || 0).toLocaleString('en-IN'));

export default function Cockpit({
    kpis = { due_followups: 0, overdue_followups: 0, open_tasks: 0, completed_today: 0 },
    tasks = [],
    followUps = [],
    workInboxAlerts = [],
    staff = [],
}) {
    const safeTasks = Array.isArray(tasks) ? tasks : [];
    const safeFollowUps = Array.isArray(followUps) ? followUps : [];
    const safeAlerts = Array.isArray(workInboxAlerts) ? workInboxAlerts : [];

    const [outcomeTarget, setOutcomeTarget] = useState(null);
    const [scheduleOpen, setScheduleOpen] = useState(false);

    const markTaskDone = (id) => {
        router.post(`/tasks/${id}/status`, { status: 'done' }, { preserveScroll: true });
    };

    return (
        <TasksShell
            title="Agent Cockpit"
            subtitle="Your unified daily workspace for scheduled customer follow-ups, team tasks, and urgent Work Inbox alerts."
            active="cockpit"
            actions={
                <Button type="button" size="sm" onClick={() => setScheduleOpen(true)}>
                    <Plus className="h-4 w-4" />
                    <span>{t('Schedule Follow-up')}</span>
                </Button>
            }
        >
            <section className="fin-hero-plum text-white rounded-2xl p-5 shadow-md">
                <div className="grid grid-cols-2 gap-3 lg:grid-cols-4">
                    {[
                        { label: 'Follow-ups Due Today', val: kpis.due_followups },
                        { label: 'Overdue Follow-ups', val: kpis.overdue_followups },
                        { label: 'My Open Tasks', val: kpis.open_tasks },
                        { label: 'Completed Today', val: kpis.completed_today },
                    ].map((k) => (
                        <div key={k.label} className="rounded-xl border border-white/15 bg-white/10 p-3.5 space-y-1">
                            <div className="text-[11px] font-semibold uppercase tracking-wider text-white/80">
                                {t(k.label)}
                            </div>
                            <div className="text-2xl sm:text-3xl font-extrabold tabular-nums text-white">
                                {fmtNum(k.val)}
                            </div>
                        </div>
                    ))}
                </div>
            </section>

            <div className="grid grid-cols-1 gap-5 xl:grid-cols-12 items-start">
                {/* Follow-up Queue */}
                <Card className="xl:col-span-7">
                    <CardHeader>
                        <div className="flex items-center justify-between gap-2">
                            <div>
                                <CardTitle>{t('Upcoming & Overdue Follow-ups')}</CardTitle>
                                <CardDescription className="mt-1">
                                    {t('Call or message customers and log the outcome in one click.')}
                                </CardDescription>
                            </div>
                            <Badge variant="outline">{fmtNum(safeFollowUps.length)}</Badge>
                        </div>
                    </CardHeader>
                    <CardContent className="space-y-3">
                        {safeFollowUps.map((fu) => (
                            <div
                                key={fu.id}
                                className={`rounded-xl border p-3.5 space-y-2.5 bg-card ${
                                    fu.is_overdue ? 'border-destructive/40' : 'border-border'
                                }`}
                            >
                                <div className="flex items-start justify-between gap-2">
                                    <div className="space-y-1 min-w-0">
                                        <div className="flex flex-wrap items-center gap-1.5">
                                            <FollowUpStatusBadge status={fu.status} overdue={fu.is_overdue} />
                                            <Badge variant="outline">{t(FOLLOWUP_TYPE_LABELS[fu.type] || fu.type)}</Badge>
                                            {fu.order_invoice && <Badge variant="secondary">{fu.order_invoice}</Badge>}
                                        </div>
                                        <div className="font-bold text-sm text-foreground">
                                            {fu.customer_name}
                                            {fu.customer_phone && (
                                                <span className="ml-2 font-mono text-xs font-normal text-muted-foreground">
                                                    {fu.customer_phone}
                                                </span>
                                            )}
                                        </div>
                                        {fu.notes && <p className="text-xs text-muted-foreground">{fu.notes}</p>}
                                    </div>
                                    <div className="text-xs text-muted-foreground whitespace-nowrap flex items-center gap-1">
                                        <Clock className="h-3.5 w-3.5" />
                                        <span>{fu.scheduled_at}</span>
                                    </div>
                                </div>

                                <div className="flex flex-wrap items-center gap-2 pt-2 border-t border-border">
                                    {fu.customer_phone && (
                                        <Button asChild size="sm" variant="outline">
                                            <a href={`tel:${fu.customer_phone}`}>
                                                <PhoneCall className="h-3.5 w-3.5" />
                                                <span>{t('Call')}</span>
                                            </a>
                                        </Button>
                                    )}
                                    <Button type="button" size="sm" onClick={() => setOutcomeTarget(fu)}>
                                        <CheckCircle2 className="h-3.5 w-3.5" />
                                        <span>{t('Log Outcome')}</span>
                                    </Button>
                                </div>
                            </div>
                        ))}
                        {safeFollowUps.length === 0 && (
                            <div className="rounded-xl border border-dashed border-border p-8 text-center text-sm text-muted-foreground">
                                {t('No pending follow-ups in your cockpit right now.')}
                            </div>
                        )}
                    </CardContent>
                </Card>

                {/* Right Column: My Tasks + Work Inbox Alerts */}
                <div className="xl:col-span-5 space-y-5">
                    <Card>
                        <CardHeader>
                            <div className="flex items-center justify-between gap-2">
                                <CardTitle>{t('My Open Tasks')}</CardTitle>
                                <Badge variant="outline">{fmtNum(safeTasks.length)}</Badge>
                            </div>
                        </CardHeader>
                        <CardContent className="space-y-2.5">
                            {safeTasks.map((tk) => (
                                <div
                                    key={tk.id}
                                    className="rounded-xl border border-border bg-card p-3 flex items-start justify-between gap-3"
                                >
                                    <div className="space-y-1 min-w-0">
                                        <div className="flex items-center gap-1.5">
                                            <TaskPriorityBadge priority={tk.priority} />
                                            {tk.due_at && (
                                                <span className={`text-[11px] ${tk.is_overdue ? 'text-destructive font-semibold' : 'text-muted-foreground'}`}>
                                                    {tk.due_at}
                                                </span>
                                            )}
                                        </div>
                                        <div className="text-sm font-semibold text-foreground">{tk.title}</div>
                                    </div>
                                    <Button
                                        type="button"
                                        size="sm"
                                        variant="outline"
                                        onClick={() => markTaskDone(tk.id)}
                                        className="shrink-0"
                                    >
                                        <CheckCircle2 className="h-3.5 w-3.5" />
                                        <span>{t('Done')}</span>
                                    </Button>
                                </div>
                            ))}
                            {safeTasks.length === 0 && (
                                <p className="text-xs text-muted-foreground text-center py-5">
                                    {t('All assigned tasks are completed.')}
                                </p>
                            )}
                        </CardContent>
                    </Card>

                    {safeAlerts.length > 0 && (
                        <Card className="border-amber-500/40">
                            <CardHeader className="pb-3">
                                <div className="flex items-center justify-between gap-2">
                                    <div className="flex items-center gap-2">
                                        <AlertTriangle className="h-4 w-4 text-amber-600" />
                                        <CardTitle className="text-sm">{t('Urgent Work Inbox Alerts')}</CardTitle>
                                    </div>
                                    <Badge variant="warning">{fmtNum(safeAlerts.length)}</Badge>
                                </div>
                            </CardHeader>
                            <CardContent className="space-y-2">
                                {safeAlerts.slice(0, 5).map((a) => (
                                    <div
                                        key={a.id}
                                        className="rounded-lg border border-border bg-muted/30 p-2.5 flex items-center justify-between gap-2 text-xs"
                                    >
                                        <span className="font-medium text-foreground line-clamp-2">{a.title}</span>
                                        {a.link && (
                                            <Button asChild size="sm" variant="ghost" className="shrink-0 h-7 px-2">
                                                <Link href={a.link}>
                                                    <ExternalLink className="h-3.5 w-3.5" />
                                                </Link>
                                            </Button>
                                        )}
                                    </div>
                                ))}
                            </CardContent>
                        </Card>
                    )}
                </div>
            </div>

            <OutcomeModal followUp={outcomeTarget} onClose={() => setOutcomeTarget(null)} />
            <ScheduleFollowUpModal open={scheduleOpen} staff={staff} onClose={() => setScheduleOpen(false)} />
        </TasksShell>
    );
}
