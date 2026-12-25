import { router } from '@inertiajs/react';
import { BarChart3 } from 'lucide-react';
import { Badge } from '@/Components/shadcn/badge';
import { Button } from '@/Components/shadcn/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/Components/shadcn/card';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/Components/shadcn/table';
import { t } from '@/lib/i18n';
import { toLocaleDigits } from '@/lib/money';
import TasksShell from './TasksShell';

const fmtNum = (n) => toLocaleDigits(Number(n || 0).toLocaleString('en-IN'));
const fmtPct = (n) => `${toLocaleDigits(Number(n || 0).toFixed(1))}%`;

export default function Performance({
    days = 30,
    summary = {
        followups_total: 0,
        followups_completed: 0,
        followups_overdue: 0,
        completion_rate: 0,
        conversion_rate: 0,
        tasks_total: 0,
        tasks_done: 0,
    },
    agents = [],
}) {
    const safeAgents = Array.isArray(agents) ? agents : [];

    const setRange = (nextDays) => {
        router.get('/tasks/performance', { days: nextDays }, { preserveScroll: true });
    };

    return (
        <TasksShell
            title="Follow-up Performance"
            subtitle="Track agent follow-up completion rate, on-time response, conversion rate, and task execution."
            active="performance"
            actions={
                <div className="inline-flex items-center gap-1 rounded-lg border border-border bg-card p-0.5">
                    {[7, 14, 30, 90].map((d) => (
                        <Button
                            key={d}
                            type="button"
                            size="sm"
                            variant={Number(days) === d ? 'default' : 'ghost'}
                            onClick={() => setRange(d)}
                            className="h-7 px-2.5 text-xs"
                        >
                            {fmtNum(d)} {t('days')}
                        </Button>
                    ))}
                </div>
            }
        >
            <section className="fin-hero-plum text-white rounded-2xl p-5 sm:p-6 shadow-md">
                <div className="grid grid-cols-2 gap-3 lg:grid-cols-4">
                    {[
                        { label: 'Total Follow-ups', val: fmtNum(summary.followups_total), sub: `${fmtNum(summary.followups_completed)} ${t('completed')}` },
                        { label: 'Completion Rate', val: fmtPct(summary.completion_rate), sub: `${fmtNum(summary.followups_overdue)} ${t('overdue')}` },
                        { label: 'Confirmation Rate', val: fmtPct(summary.conversion_rate), sub: t('Confirmed or converted') },
                        { label: 'Team Tasks Done', val: `${fmtNum(summary.tasks_done)} / ${fmtNum(summary.tasks_total)}`, sub: t('In selected period') },
                    ].map((k) => (
                        <div key={k.label} className="rounded-xl border border-white/15 bg-white/10 p-3.5 space-y-1">
                            <div className="text-[11px] font-semibold uppercase tracking-wider text-white/80">
                                {t(k.label)}
                            </div>
                            <div className="text-2xl sm:text-3xl font-extrabold tabular-nums text-white">{k.val}</div>
                            <div className="text-[11px] text-white/75">{k.sub}</div>
                        </div>
                    ))}
                </div>
            </section>

            <Card>
                <CardHeader>
                    <div className="flex items-start justify-between gap-3">
                        <div>
                            <CardTitle>{t('Agent Leaderboard')}</CardTitle>
                            <CardDescription className="mt-1">
                                {t('Individual follow-up and task execution metrics for the last')} {fmtNum(days)} {t('days')}.
                            </CardDescription>
                        </div>
                        <BarChart3 className="h-5 w-5 text-primary shrink-0" />
                    </div>
                </CardHeader>

                <CardContent>
                    <div className="hidden md:block rounded-xl border border-border overflow-hidden">
                        <Table>
                            <TableHeader>
                                <TableRow>
                                    <TableHead>{t('Agent')}</TableHead>
                                    <TableHead className="text-right">{t('Follow-ups')}</TableHead>
                                    <TableHead className="text-right">{t('Completion %')}</TableHead>
                                    <TableHead className="text-right">{t('On-Time %')}</TableHead>
                                    <TableHead className="text-right">{t('Confirmed %')}</TableHead>
                                    <TableHead className="text-right">{t('Overdue')}</TableHead>
                                    <TableHead className="text-right">{t('Tasks Done')}</TableHead>
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {safeAgents.map((a) => (
                                    <TableRow key={a.id}>
                                        <TableCell className="font-semibold text-foreground">{a.name}</TableCell>
                                        <TableCell className="text-right tabular-nums">
                                            {fmtNum(a.followups_completed)} / {fmtNum(a.followups_total)}
                                        </TableCell>
                                        <TableCell className="text-right tabular-nums font-medium">
                                            {fmtPct(a.completion_rate)}
                                        </TableCell>
                                        <TableCell className="text-right tabular-nums">{fmtPct(a.on_time_rate)}</TableCell>
                                        <TableCell className="text-right tabular-nums text-emerald-700 dark:text-emerald-400 font-semibold">
                                            {fmtPct(a.conversion_rate)}
                                        </TableCell>
                                        <TableCell className="text-right tabular-nums">
                                            {a.followups_overdue > 0 ? (
                                                <Badge variant="destructive">{fmtNum(a.followups_overdue)}</Badge>
                                            ) : (
                                                <span className="text-muted-foreground">{fmtNum(0)}</span>
                                            )}
                                        </TableCell>
                                        <TableCell className="text-right tabular-nums font-semibold text-primary">
                                            {fmtNum(a.tasks_done)} / {fmtNum(a.tasks_total)}
                                        </TableCell>
                                    </TableRow>
                                ))}
                                {safeAgents.length === 0 && (
                                    <TableRow>
                                        <TableCell colSpan={7} className="py-10 text-center text-sm text-muted-foreground">
                                            {t('No agent activity recorded in this period.')}
                                        </TableCell>
                                    </TableRow>
                                )}
                            </TableBody>
                        </Table>
                    </div>

                    {/* Mobile Cards */}
                    <div className="md:hidden space-y-2.5">
                        {safeAgents.map((a) => (
                            <div key={a.id} className="rounded-xl border border-border bg-card p-3.5 space-y-2.5">
                                <div className="flex items-center justify-between gap-2">
                                    <span className="font-bold text-sm text-foreground">{a.name}</span>
                                    <Badge variant="outline">
                                        {fmtNum(a.tasks_done)}/{fmtNum(a.tasks_total)} {t('tasks')}
                                    </Badge>
                                </div>
                                <div className="grid grid-cols-3 gap-2 border-t border-border pt-2 text-center text-xs">
                                    <div>
                                        <div className="text-[10px] text-muted-foreground">{t('Completion')}</div>
                                        <div className="font-bold">{fmtPct(a.completion_rate)}</div>
                                    </div>
                                    <div>
                                        <div className="text-[10px] text-muted-foreground">{t('On-Time')}</div>
                                        <div className="font-bold">{fmtPct(a.on_time_rate)}</div>
                                    </div>
                                    <div>
                                        <div className="text-[10px] text-muted-foreground">{t('Confirmed')}</div>
                                        <div className="font-bold text-emerald-700 dark:text-emerald-400">
                                            {fmtPct(a.conversion_rate)}
                                        </div>
                                    </div>
                                </div>
                            </div>
                        ))}
                    </div>
                </CardContent>
            </Card>
        </TasksShell>
    );
}
