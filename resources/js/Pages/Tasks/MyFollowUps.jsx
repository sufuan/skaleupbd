import { useState } from 'react';
import { router } from '@inertiajs/react';
import { CheckCircle2, Clock, PhoneCall, Plus } from 'lucide-react';
import { Badge } from '@/Components/shadcn/badge';
import { Button } from '@/Components/shadcn/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/Components/shadcn/card';
import { Tabs, TabsList, TabsTrigger } from '@/Components/shadcn/tabs';
import { t } from '@/lib/i18n';
import { toLocaleDigits } from '@/lib/money';
import TasksShell from './TasksShell';
import {
    FOLLOWUP_TYPE_LABELS,
    FollowUpStatusBadge,
    OutcomeModal,
    ScheduleFollowUpModal,
} from './parts';

const fmtNum = (n) => toLocaleDigits(Number(n || 0).toLocaleString('en-IN'));

export default function MyFollowUps({
    kpis = { scheduled: 0, overdue: 0, due_today: 0, completed_today: 0 },
    followUps = [],
    statusFilter = 'scheduled',
    staff = [],
}) {
    const safeItems = Array.isArray(followUps) ? followUps : [];
    const [outcomeTarget, setOutcomeTarget] = useState(null);
    const [scheduleOpen, setScheduleOpen] = useState(false);

    const switchTab = (next) => {
        router.get('/tasks/my-follow-ups', { status: next }, { preserveScroll: true });
    };

    return (
        <TasksShell
            title="My Follow-ups"
            subtitle="Your personal list of scheduled customer callbacks and follow-up calls."
            active="my-followups"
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
                        { label: 'My Scheduled', val: kpis.scheduled },
                        { label: 'Overdue', val: kpis.overdue },
                        { label: 'Due Today', val: kpis.due_today },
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

            <Card>
                <CardHeader>
                    <div className="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                        <div>
                            <CardTitle>{t('Follow-up Queue')}</CardTitle>
                            <CardDescription className="mt-1">
                                {t('Call customers directly and record the outcome or reschedule.')}
                            </CardDescription>
                        </div>
                        <Tabs value={statusFilter} onValueChange={switchTab}>
                            <TabsList>
                                <TabsTrigger value="scheduled">{t('Scheduled')}</TabsTrigger>
                                <TabsTrigger value="overdue">{t('Overdue')}</TabsTrigger>
                                <TabsTrigger value="completed">{t('History')}</TabsTrigger>
                            </TabsList>
                        </Tabs>
                    </div>
                </CardHeader>

                <CardContent className="grid grid-cols-1 gap-3 md:grid-cols-2">
                    {safeItems.map((fu) => (
                        <div
                            key={fu.id}
                            className={`rounded-xl border p-4 space-y-3 bg-card ${
                                fu.is_overdue ? 'border-destructive/40' : 'border-border'
                            }`}
                        >
                            <div className="flex items-start justify-between gap-2">
                                <div className="space-y-1 min-w-0">
                                    <div className="flex flex-wrap items-center gap-1.5">
                                        <FollowUpStatusBadge status={fu.status} overdue={fu.is_overdue} />
                                        <Badge variant="outline">{t(FOLLOWUP_TYPE_LABELS[fu.type] || fu.type)}</Badge>
                                    </div>
                                    <div className="font-bold text-foreground">{fu.customer_name}</div>
                                    {fu.customer_phone && (
                                        <div className="text-xs font-mono text-muted-foreground">{fu.customer_phone}</div>
                                    )}
                                </div>
                                <div className="text-xs text-muted-foreground whitespace-nowrap flex items-center gap-1">
                                    <Clock className="h-3.5 w-3.5" />
                                    <span>{fu.scheduled_at}</span>
                                </div>
                            </div>

                            {fu.notes && <p className="text-xs text-muted-foreground leading-relaxed">{fu.notes}</p>}
                            {fu.outcome_note && (
                                <div className="rounded-lg bg-muted/40 p-2 text-xs text-foreground">
                                    <b>{t('Outcome')}:</b> {fu.outcome_note}
                                </div>
                            )}

                            <div className="flex flex-wrap items-center gap-2 border-t border-border pt-2.5">
                                {fu.customer_phone && (
                                    <Button asChild size="sm" variant="outline">
                                        <a href={`tel:${fu.customer_phone}`}>
                                            <PhoneCall className="h-3.5 w-3.5" />
                                            <span>{t('Call')}</span>
                                        </a>
                                    </Button>
                                )}
                                {fu.status === 'scheduled' && (
                                    <Button type="button" size="sm" onClick={() => setOutcomeTarget(fu)}>
                                        <CheckCircle2 className="h-3.5 w-3.5" />
                                        <span>{t('Log Outcome')}</span>
                                    </Button>
                                )}
                            </div>
                        </div>
                    ))}
                    {safeItems.length === 0 && (
                        <div className="md:col-span-2 rounded-xl border border-dashed border-border p-10 text-center text-sm text-muted-foreground">
                            {t('No follow-ups in this view.')}
                        </div>
                    )}
                </CardContent>
            </Card>

            <OutcomeModal followUp={outcomeTarget} onClose={() => setOutcomeTarget(null)} />
            <ScheduleFollowUpModal open={scheduleOpen} staff={staff} onClose={() => setScheduleOpen(false)} />
        </TasksShell>
    );
}
