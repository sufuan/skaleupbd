import { useEffect, useState } from 'react';
import { Link, router } from '@inertiajs/react';
import {
    AlertTriangle,
    CheckCircle2,
    Clock,
    ExternalLink,
    Play,
    Plus,
    RefreshCw,
    RotateCcw,
    Search,
    X,
} from 'lucide-react';
import { Badge } from '@/Components/shadcn/badge';
import { Button } from '@/Components/shadcn/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/Components/shadcn/card';
import { Input } from '@/Components/shadcn/input';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/Components/shadcn/table';
import { t } from '@/lib/i18n';
import { toLocaleDigits } from '@/lib/money';
import WorkInboxShell from './WorkInboxShell';
import { DoneModal, NewTaskModal, PriorityBadge, StatusBadge, TaskCard } from './parts';

const fmtNum = (n) => toLocaleDigits(Number(n || 0).toLocaleString('en-IN'));

export default function Control({
    kpis = { open_total: 0, critical: 0, overdue: 0, pool: 0, done_today: 0 },
    poolTasks = [],
    tasks = [],
    staff = [],
    filters = { status: 'open', source: '', assignee: '', due: '', q: '', rule: '' },
    ruleLabel = null,
    sources = {},
}) {
    const safePool = Array.isArray(poolTasks) ? poolTasks : [];
    const safeTasks = Array.isArray(tasks) ? tasks : [];
    const safeStaff = Array.isArray(staff) ? staff : [];

    const [f, setF] = useState(filters);
    const [doneTask, setDoneTask] = useState(null);
    const [newOpen, setNewOpen] = useState(false);
    const [selectedIds, setSelectedIds] = useState([]);
    const [busyId, setBusyId] = useState(null);
    const [runningRules, setRunningRules] = useState(false);

    useEffect(() => {
        setF(filters);
        setSelectedIds([]);
    }, [filters.status, filters.source, filters.assignee, filters.due, filters.q, filters.rule]);

    const applyFilters = (next) => {
        const merged = { ...f, ...next };
        setF(merged);
        const query = {};
        Object.entries(merged).forEach(([k, v]) => {
            if (v !== '' && v !== null && v !== undefined) query[k] = v;
        });
        router.get('/work-inbox/control', query, { preserveScroll: true, preserveState: true });
    };

    const resetFilters = () => {
        const clean = { status: 'open', source: '', assignee: '', due: '', q: '', rule: '' };
        setF(clean);
        router.get('/work-inbox/control', {}, { preserveScroll: true });
    };

    const hasActiveFilters =
        f.status !== 'open' || f.source !== '' || f.assignee !== '' || f.due !== '' || f.q !== '' || f.rule !== '';

    const handleStart = (id) => {
        setBusyId(id);
        router.post(`/work-inbox/tasks/${id}/start`, {}, { preserveScroll: true, onFinish: () => setBusyId(null) });
    };

    const handleReopen = (id) => {
        setBusyId(id);
        router.post(`/work-inbox/tasks/${id}/reopen`, {}, { preserveScroll: true, onFinish: () => setBusyId(null) });
    };

    const handleReassign = (id, userId) => {
        setBusyId(id);
        router.post(
            `/work-inbox/tasks/${id}/reassign`,
            { user_id: userId ? Number(userId) : null },
            { preserveScroll: true, onFinish: () => setBusyId(null) },
        );
    };

    const handleRunNow = () => {
        setRunningRules(true);
        router.post('/work-inbox/run-now', {}, { preserveScroll: true, onFinish: () => setRunningRules(false) });
    };

    const toggleSelect = (id) => {
        setSelectedIds((prev) => (prev.includes(id) ? prev.filter((x) => x !== id) : [...prev, id]));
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
            title="Work Inbox"
            subtitle="Automated operational alerts across orders, delivery, messages, inventory, follow-ups, and finance."
            active="control"
            actions={
                <>
                    <Button type="button" size="sm" variant="outline" disabled={runningRules} onClick={handleRunNow}>
                        <RefreshCw className={`h-3.5 w-3.5 ${runningRules ? 'animate-spin' : ''}`} />
                        <span>{runningRules ? t('Checking...') : t('Run Rules Now')}</span>
                    </Button>
                    <Button type="button" size="sm" onClick={() => setNewOpen(true)}>
                        <Plus className="h-4 w-4" />
                        <span>{t('New Task')}</span>
                    </Button>
                </>
            }
        >
            {/* Hero Plum KPI Bar */}
            <section className="fin-hero-plum text-white rounded-2xl p-5 sm:p-6 shadow-md">
                <div className="grid grid-cols-2 gap-3 lg:grid-cols-5">
                    {[
                        { label: 'Open Items', val: kpis.open_total, sub: 'Needs attention' },
                        { label: 'Critical', val: kpis.critical, sub: 'Highest priority' },
                        { label: 'Overdue', val: kpis.overdue, sub: 'Past target time' },
                        { label: 'Unassigned Pool', val: kpis.pool, sub: 'Ready to claim' },
                        { label: 'Resolved Today', val: kpis.done_today, sub: 'Completed today' },
                    ].map((k) => (
                        <div key={k.label} className="rounded-xl border border-white/15 bg-white/10 p-3.5 space-y-1">
                            <div className="text-[11px] font-semibold uppercase tracking-wider text-white/80">
                                {t(k.label)}
                            </div>
                            <div className="text-2xl sm:text-3xl font-extrabold tabular-nums text-white">
                                {fmtNum(k.val)}
                            </div>
                            <div className="text-[11px] text-white/75">{t(k.sub)}</div>
                        </div>
                    ))}
                </div>
            </section>

            {/* Unassigned Pool Quick Queue */}
            {safePool.length > 0 && (
                <Card className="border-amber-500/40">
                    <CardHeader className="pb-3">
                        <div className="flex items-center justify-between gap-3">
                            <div className="flex items-center gap-2.5">
                                <AlertTriangle className="h-5 w-5 text-amber-600 dark:text-amber-400 shrink-0" />
                                <div>
                                    <CardTitle>{t('Unassigned Pool')}</CardTitle>
                                    <CardDescription>
                                        {t('Assign these open alerts to a team member or start working on them immediately.')}
                                    </CardDescription>
                                </div>
                            </div>
                            <Badge variant="warning">{fmtNum(safePool.length)}</Badge>
                        </div>
                    </CardHeader>
                    <CardContent className="grid grid-cols-1 gap-3 md:grid-cols-2">
                        {safePool.slice(0, 6).map((task) => (
                            <TaskCard
                                key={task.id}
                                task={task}
                                staff={safeStaff}
                                busyId={busyId}
                                onStart={handleStart}
                                onMarkDone={setDoneTask}
                                onReassign={handleReassign}
                            />
                        ))}
                    </CardContent>
                </Card>
            )}

            {/* Main Work Queue Card */}
            <Card>
                <CardHeader className="space-y-3">
                    <div className="flex flex-col gap-3 lg:flex-row lg:items-center lg:justify-between">
                        <div>
                            <div className="flex flex-wrap items-center gap-2">
                                <CardTitle>{t('All Work Items')}</CardTitle>
                                {ruleLabel && (
                                    <Badge variant="default" className="gap-1">
                                        <span>{ruleLabel}</span>
                                        <button
                                            type="button"
                                            onClick={() => applyFilters({ rule: '' })}
                                            aria-label={t('Clear rule filter')}
                                        >
                                            <X className="h-3 w-3" />
                                        </button>
                                    </Badge>
                                )}
                            </div>
                            <CardDescription className="mt-1">
                                {t('Filter by status, module, assignee, or urgency. Select multiple open items to mark done in bulk.')}
                            </CardDescription>
                        </div>

                        {selectedIds.length > 0 && (
                            <Button type="button" size="sm" onClick={handleBulkDone}>
                                <CheckCircle2 className="h-4 w-4" />
                                <span>
                                    {t('Mark Done')} ({fmtNum(selectedIds.length)})
                                </span>
                            </Button>
                        )}
                    </div>

                    {/* Filter Bar */}
                    <div className="grid grid-cols-1 gap-2 sm:grid-cols-2 lg:grid-cols-6">
                        <div className="relative lg:col-span-2">
                            <Search className="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-muted-foreground" />
                            <Input
                                value={f.q}
                                onChange={(e) => setF((prev) => ({ ...prev, q: e.target.value }))}
                                onKeyDown={(e) => e.key === 'Enter' && applyFilters({ q: f.q })}
                                placeholder={t('Search title or source...')}
                                className="pl-9 h-9"
                            />
                        </div>

                        <select
                            value={f.status}
                            onChange={(e) => applyFilters({ status: e.target.value })}
                            className="h-9 rounded-lg border border-input bg-card px-2.5 text-xs text-foreground"
                            aria-label={t('Status')}
                        >
                            <option value="open">{t('Open & In Progress')}</option>
                            <option value="progress">{t('In Progress')}</option>
                            <option value="done">{t('Done')}</option>
                            <option value="all">{t('All Statuses')}</option>
                        </select>

                        <select
                            value={f.source}
                            onChange={(e) => applyFilters({ source: e.target.value })}
                            className="h-9 rounded-lg border border-input bg-card px-2.5 text-xs text-foreground"
                            aria-label={t('Source module')}
                        >
                            <option value="">{t('All Modules')}</option>
                            {Object.entries(sources).map(([k, lbl]) => (
                                <option key={k} value={k}>
                                    {t(lbl)}
                                </option>
                            ))}
                        </select>

                        <select
                            value={f.assignee}
                            onChange={(e) => applyFilters({ assignee: e.target.value })}
                            className="h-9 rounded-lg border border-input bg-card px-2.5 text-xs text-foreground"
                            aria-label={t('Assignee')}
                        >
                            <option value="">{t('All Staff')}</option>
                            <option value="pool">{t('Unassigned Pool')}</option>
                            {safeStaff.map((u) => (
                                <option key={u.id} value={u.id}>
                                    {u.name}
                                </option>
                            ))}
                        </select>

                        <div className="flex items-center gap-1.5">
                            <select
                                value={f.due}
                                onChange={(e) => applyFilters({ due: e.target.value })}
                                className="h-9 flex-1 rounded-lg border border-input bg-card px-2.5 text-xs text-foreground"
                                aria-label={t('Due filter')}
                            >
                                <option value="">{t('Any Time')}</option>
                                <option value="overdue">{t('Overdue')}</option>
                                <option value="today">{t('Due Today')}</option>
                            </select>
                            {hasActiveFilters && (
                                <Button type="button" size="sm" variant="ghost" onClick={resetFilters}>
                                    {t('Reset')}
                                </Button>
                            )}
                        </div>
                    </div>
                </CardHeader>

                <CardContent>
                    {/* Desktop Table */}
                    <div className="hidden md:block rounded-xl border border-border overflow-hidden">
                        <Table>
                            <TableHeader>
                                <TableRow>
                                    <TableHead className="w-10" />
                                    <TableHead>{t('Work Item')}</TableHead>
                                    <TableHead>{t('Priority')}</TableHead>
                                    <TableHead>{t('Assignee')}</TableHead>
                                    <TableHead>{t('Target Time')}</TableHead>
                                    <TableHead className="text-right">{t('Actions')}</TableHead>
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {safeTasks.map((task) => {
                                    const isOpen = task.status === 'open' || task.status === 'in_progress';
                                    const isBusy = busyId === task.id;
                                    return (
                                        <TableRow key={task.id}>
                                            <TableCell>
                                                {isOpen && (
                                                    <input
                                                        type="checkbox"
                                                        checked={selectedIds.includes(task.id)}
                                                        onChange={() => toggleSelect(task.id)}
                                                        className="h-4 w-4 accent-[#411550]"
                                                        aria-label={t('Select task')}
                                                    />
                                                )}
                                            </TableCell>
                                            <TableCell className="max-w-md">
                                                <div className="space-y-1">
                                                    <div className="flex flex-wrap items-center gap-1.5">
                                                        <StatusBadge status={task.status} />
                                                        {task.source_label && <Badge variant="outline">{task.source_label}</Badge>}
                                                    </div>
                                                    <div className="font-semibold text-foreground leading-snug">{task.title}</div>
                                                    {task.detail && (
                                                        <div className="text-xs text-muted-foreground line-clamp-2">{task.detail}</div>
                                                    )}
                                                </div>
                                            </TableCell>
                                            <TableCell>
                                                <PriorityBadge priority={task.priority} />
                                            </TableCell>
                                            <TableCell>
                                                {isOpen ? (
                                                    <select
                                                        value={task.assignee_user_id || ''}
                                                        disabled={isBusy}
                                                        onChange={(e) => handleReassign(task.id, e.target.value)}
                                                        className="h-8 rounded-md border border-input bg-card px-2 text-xs text-foreground"
                                                        aria-label={t('Reassign staff')}
                                                    >
                                                        <option value="">{t('Unassigned Pool')}</option>
                                                        {safeStaff.map((u) => (
                                                            <option key={u.id} value={u.id}>
                                                                {u.name}
                                                            </option>
                                                        ))}
                                                    </select>
                                                ) : (
                                                    <span className="text-xs text-muted-foreground">
                                                        {task.assignee_name || t('Unassigned Pool')}
                                                    </span>
                                                )}
                                            </TableCell>
                                            <TableCell className="text-xs whitespace-nowrap">
                                                <span className={task.overdue && isOpen ? 'text-destructive font-semibold inline-flex items-center gap-1' : 'text-muted-foreground'}>
                                                    {task.overdue && isOpen && <Clock className="h-3.5 w-3.5" />}
                                                    {task.due_label || (task.due_at ? task.due_at : '-')}
                                                </span>
                                            </TableCell>
                                            <TableCell className="text-right whitespace-nowrap">
                                                <div className="inline-flex items-center gap-1.5">
                                                    {task.link && (
                                                        <Button asChild size="sm" variant="ghost">
                                                            <Link href={task.link} aria-label={t('Open')}>
                                                                <ExternalLink className="h-3.5 w-3.5" />
                                                            </Link>
                                                        </Button>
                                                    )}
                                                    {isOpen && task.status === 'open' && (
                                                        <Button
                                                            type="button"
                                                            size="sm"
                                                            variant="outline"
                                                            disabled={isBusy}
                                                            onClick={() => handleStart(task.id)}
                                                        >
                                                            <Play className="h-3.5 w-3.5" />
                                                            <span>{t('Start')}</span>
                                                        </Button>
                                                    )}
                                                    {isOpen ? (
                                                        <Button
                                                            type="button"
                                                            size="sm"
                                                            disabled={isBusy}
                                                            onClick={() => setDoneTask(task)}
                                                        >
                                                            <CheckCircle2 className="h-3.5 w-3.5" />
                                                            <span>{t('Done')}</span>
                                                        </Button>
                                                    ) : (
                                                        <Button
                                                            type="button"
                                                            size="sm"
                                                            variant="outline"
                                                            disabled={isBusy}
                                                            onClick={() => handleReopen(task.id)}
                                                        >
                                                            <RotateCcw className="h-3.5 w-3.5" />
                                                            <span>{t('Reopen')}</span>
                                                        </Button>
                                                    )}
                                                </div>
                                            </TableCell>
                                        </TableRow>
                                    );
                                })}
                                {safeTasks.length === 0 && (
                                    <TableRow>
                                        <TableCell colSpan={6}>
                                            <div className="py-10 text-center text-sm text-muted-foreground">
                                                {t('No work items match the current filter.')}
                                            </div>
                                        </TableCell>
                                    </TableRow>
                                )}
                            </TableBody>
                        </Table>
                    </div>

                    {/* Mobile Cards */}
                    <div className="md:hidden space-y-2.5">
                        {safeTasks.map((task) => (
                            <TaskCard
                                key={task.id}
                                task={task}
                                staff={safeStaff}
                                checked={selectedIds.includes(task.id)}
                                onToggleCheck={toggleSelect}
                                busyId={busyId}
                                onStart={handleStart}
                                onMarkDone={setDoneTask}
                                onReopen={handleReopen}
                                onReassign={handleReassign}
                            />
                        ))}
                        {safeTasks.length === 0 && (
                            <div className="rounded-xl border border-dashed border-border p-8 text-center text-sm text-muted-foreground">
                                {t('No work items match the current filter.')}
                            </div>
                        )}
                    </div>
                </CardContent>
            </Card>

            <DoneModal task={doneTask} onClose={() => setDoneTask(null)} />
            <NewTaskModal open={newOpen} staff={safeStaff} onClose={() => setNewOpen(false)} />
        </WorkInboxShell>
    );
}
