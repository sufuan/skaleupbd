import { useMemo, useState } from 'react';
import { router } from '@inertiajs/react';
import { CheckCircle2, Plus } from 'lucide-react';
import { Button } from '@/Components/shadcn/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/Components/shadcn/card';
import { Tabs, TabsList, TabsTrigger } from '@/Components/shadcn/tabs';
import { t } from '@/lib/i18n';
import { toLocaleDigits } from '@/lib/money';
import WorkInboxShell from './WorkInboxShell';
import { DoneModal, NewTaskModal, TaskCard } from './parts';

const fmtNum = (n) => toLocaleDigits(Number(n || 0).toLocaleString('en-IN'));

export default function MyWork({
    kpis = { open: 0, overdue: 0, done_today: 0 },
    tasks = [],
    staff = [],
}) {
    const safeTasks = Array.isArray(tasks) ? tasks : [];
    const safeStaff = Array.isArray(staff) ? staff : [];

    const [filter, setFilter] = useState('all');
    const [selectedIds, setSelectedIds] = useState([]);
    const [doneTask, setDoneTask] = useState(null);
    const [newOpen, setNewOpen] = useState(false);
    const [busyId, setBusyId] = useState(null);

    const visible = useMemo(() => {
        if (filter === 'overdue') return safeTasks.filter((item) => item.overdue);
        if (filter === 'critical') return safeTasks.filter((item) => item.priority === 'critical' || item.priority === 'urgent');
        return safeTasks;
    }, [safeTasks, filter]);

    const toggleSelect = (id) => {
        setSelectedIds((prev) => (prev.includes(id) ? prev.filter((x) => x !== id) : [...prev, id]));
    };

    const handleStart = (id) => {
        setBusyId(id);
        router.post(`/work-inbox/tasks/${id}/start`, {}, { preserveScroll: true, onFinish: () => setBusyId(null) });
    };

    const handleBulkDone = () => {
        if (selectedIds.length === 0) return;
        router.post(
            '/work-inbox/tasks/bulk-done',
            { ids: selectedIds },
            {
                preserveScroll: true,
                onSuccess: () => setSelectedIds([]),
            },
        );
    };

    return (
        <WorkInboxShell
            title="My Work"
            subtitle="Open work items assigned to you or waiting in your role queue."
            active="my"
            actions={
                <Button type="button" size="sm" onClick={() => setNewOpen(true)}>
                    <Plus className="h-4 w-4" />
                    <span>{t('New Task')}</span>
                </Button>
            }
        >
            <section className="fin-hero-plum text-white rounded-2xl p-5 shadow-md">
                <div className="grid grid-cols-3 gap-3">
                    {[
                        { label: 'My Open Items', val: kpis.open },
                        { label: 'Overdue', val: kpis.overdue },
                        { label: 'Completed Today', val: kpis.done_today },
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
                            <CardTitle>{t('Assigned Queue')}</CardTitle>
                            <CardDescription className="mt-1">
                                {t('Select items to resolve in bulk or open them directly.')}
                            </CardDescription>
                        </div>
                        <div className="flex flex-wrap items-center gap-2">
                            <Tabs value={filter} onValueChange={setFilter}>
                                <TabsList>
                                    <TabsTrigger value="all">{t('All')}</TabsTrigger>
                                    <TabsTrigger value="overdue">{t('Overdue')}</TabsTrigger>
                                    <TabsTrigger value="critical">{t('Urgent')}</TabsTrigger>
                                </TabsList>
                            </Tabs>
                            {selectedIds.length > 0 && (
                                <Button type="button" size="sm" onClick={handleBulkDone}>
                                    <CheckCircle2 className="h-4 w-4" />
                                    <span>
                                        {t('Mark Done')} ({fmtNum(selectedIds.length)})
                                    </span>
                                </Button>
                            )}
                        </div>
                    </div>
                </CardHeader>

                <CardContent className="grid grid-cols-1 gap-3 md:grid-cols-2">
                    {visible.map((task) => (
                        <TaskCard
                            key={task.id}
                            task={task}
                            staff={safeStaff}
                            checked={selectedIds.includes(task.id)}
                            onToggleCheck={toggleSelect}
                            busyId={busyId}
                            onStart={handleStart}
                            onMarkDone={setDoneTask}
                        />
                    ))}
                    {visible.length === 0 && (
                        <div className="md:col-span-2 rounded-xl border border-dashed border-border p-10 text-center text-sm text-muted-foreground">
                            {t('You are all caught up. No pending work items right now.')}
                        </div>
                    )}
                </CardContent>
            </Card>

            <DoneModal task={doneTask} onClose={() => setDoneTask(null)} />
            <NewTaskModal open={newOpen} staff={safeStaff} onClose={() => setNewOpen(false)} />
        </WorkInboxShell>
    );
}
