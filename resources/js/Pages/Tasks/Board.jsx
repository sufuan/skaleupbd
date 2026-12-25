import { useMemo, useState } from 'react';
import { router, useForm } from '@inertiajs/react';
import {
    CheckCircle2,
    Clock,
    LayoutGrid,
    List,
    Pencil,
    Plus,
    Search,
    Trash2,
} from 'lucide-react';
import { Badge } from '@/Components/shadcn/badge';
import { Button } from '@/Components/shadcn/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/Components/shadcn/card';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/Components/shadcn/dialog';
import { Input } from '@/Components/shadcn/input';
import { Label } from '@/Components/shadcn/label';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/Components/shadcn/table';
import { Textarea } from '@/Components/shadcn/textarea';
import { t } from '@/lib/i18n';
import { toLocaleDigits } from '@/lib/money';
import TasksShell from './TasksShell';
import { TaskPriorityBadge, TaskStatusBadge } from './parts';

const fmtNum = (n) => toLocaleDigits(Number(n || 0).toLocaleString('en-IN'));

const COLUMNS = [
    { key: 'todo', label: 'To Do' },
    { key: 'in_progress', label: 'In Progress' },
    { key: 'waiting', label: 'Waiting' },
    { key: 'done', label: 'Done' },
];

export default function Board({
    kpis = { open_total: 0, todo: 0, in_progress: 0, waiting: 0, overdue: 0, done_today: 0 },
    tasks = [],
    staff = [],
    recentOrders = [],
    filters = { priority: '', assignee: '', category: '', q: '' },
}) {
    const safeTasks = Array.isArray(tasks) ? tasks : [];
    const safeStaff = Array.isArray(staff) ? staff : [];
    const safeOrders = Array.isArray(recentOrders) ? recentOrders : [];

    const [view, setView] = useState('kanban'); // kanban | list
    const [f, setF] = useState(filters);
    const [modal, setModal] = useState({ open: false, task: null });

    const form = useForm({
        title: '',
        description: '',
        status: 'todo',
        priority: 'normal',
        category: 'general',
        assignee_user_id: '',
        order_id: '',
        due_at: '',
    });

    const applyFilters = (patch) => {
        const merged = { ...f, ...patch };
        setF(merged);
        const q = {};
        Object.entries(merged).forEach(([k, v]) => {
            if (v) q[k] = v;
        });
        router.get('/tasks/board', q, { preserveScroll: true, preserveState: true });
    };

    const openModal = (task = null) => {
        if (task) {
            form.setData({
                title: task.title || '',
                description: task.description || '',
                status: task.status || 'todo',
                priority: task.priority || 'normal',
                category: task.category || 'general',
                assignee_user_id: task.assignee_user_id ? String(task.assignee_user_id) : '',
                order_id: task.order_id ? String(task.order_id) : '',
                due_at: task.due_at_input || '',
            });
        } else {
            form.setData({
                title: '',
                description: '',
                status: 'todo',
                priority: 'normal',
                category: 'general',
                assignee_user_id: '',
                order_id: '',
                due_at: '',
            });
        }
        form.clearErrors();
        setModal({ open: true, task });
    };

    const submit = (e) => {
        e.preventDefault();
        if (modal.task) {
            form.patch(`/tasks/${modal.task.id}`, {
                preserveScroll: true,
                onSuccess: () => setModal({ open: false, task: null }),
            });
        } else {
            form.post('/tasks', {
                preserveScroll: true,
                onSuccess: () => setModal({ open: false, task: null }),
            });
        }
    };

    const moveStatus = (id, status) => {
        router.post(`/tasks/${id}/status`, { status }, { preserveScroll: true });
    };

    const deleteTask = (id) => {
        router.delete(`/tasks/${id}`, { preserveScroll: true });
    };

    const grouped = useMemo(() => {
        const map = { todo: [], in_progress: [], waiting: [], done: [] };
        safeTasks.forEach((item) => {
            if (map[item.status]) map[item.status].push(item);
            else map.todo.push(item);
        });
        return map;
    }, [safeTasks]);

    return (
        <TasksShell
            title="Task Board"
            subtitle="Organize daily team tasks across To Do, In Progress, Waiting, and Done."
            active="board"
            actions={
                <>
                    <div className="inline-flex rounded-lg border border-border bg-card p-0.5">
                        <Button
                            type="button"
                            size="sm"
                            variant={view === 'kanban' ? 'default' : 'ghost'}
                            onClick={() => setView('kanban')}
                            className="h-7 px-2.5"
                        >
                            <LayoutGrid className="h-3.5 w-3.5" />
                            <span>{t('Board')}</span>
                        </Button>
                        <Button
                            type="button"
                            size="sm"
                            variant={view === 'list' ? 'default' : 'ghost'}
                            onClick={() => setView('list')}
                            className="h-7 px-2.5"
                        >
                            <List className="h-3.5 w-3.5" />
                            <span>{t('List')}</span>
                        </Button>
                    </div>
                    <Button type="button" size="sm" onClick={() => openModal(null)}>
                        <Plus className="h-4 w-4" />
                        <span>{t('New Task')}</span>
                    </Button>
                </>
            }
        >
            {/* Hero Plum KPIs */}
            <section className="fin-hero-plum text-white rounded-2xl p-5 shadow-md">
                <div className="grid grid-cols-2 gap-3 lg:grid-cols-4">
                    {[
                        { label: 'Open Tasks', val: kpis.open_total },
                        { label: 'In Progress', val: kpis.in_progress },
                        { label: 'Overdue', val: kpis.overdue },
                        { label: 'Done Today', val: kpis.done_today },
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

            {/* Filter Strip */}
            <div className="grid grid-cols-1 gap-2 sm:grid-cols-2 lg:grid-cols-4">
                <div className="relative">
                    <Search className="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-muted-foreground" />
                    <Input
                        value={f.q}
                        onChange={(e) => setF((p) => ({ ...p, q: e.target.value }))}
                        onKeyDown={(e) => e.key === 'Enter' && applyFilters({ q: f.q })}
                        placeholder={t('Search tasks...')}
                        className="pl-9 h-9"
                    />
                </div>
                <select
                    value={f.priority}
                    onChange={(e) => applyFilters({ priority: e.target.value })}
                    className="h-9 rounded-lg border border-input bg-card px-2.5 text-xs text-foreground"
                >
                    <option value="">{t('All Priorities')}</option>
                    <option value="urgent">{t('Urgent')}</option>
                    <option value="high">{t('High')}</option>
                    <option value="normal">{t('Normal')}</option>
                    <option value="low">{t('Low Priority')}</option>
                </select>
                <select
                    value={f.assignee}
                    onChange={(e) => applyFilters({ assignee: e.target.value })}
                    className="h-9 rounded-lg border border-input bg-card px-2.5 text-xs text-foreground"
                >
                    <option value="">{t('All Staff')}</option>
                    <option value="unassigned">{t('Unassigned')}</option>
                    {safeStaff.map((u) => (
                        <option key={u.id} value={u.id}>
                            {u.name}
                        </option>
                    ))}
                </select>
                <select
                    value={f.category}
                    onChange={(e) => applyFilters({ category: e.target.value })}
                    className="h-9 rounded-lg border border-input bg-card px-2.5 text-xs text-foreground"
                >
                    <option value="">{t('All Categories')}</option>
                    <option value="order">{t('Order')}</option>
                    <option value="delivery">{t('Delivery')}</option>
                    <option value="customer">{t('Customer')}</option>
                    <option value="inventory">{t('Inventory')}</option>
                    <option value="general">{t('General')}</option>
                </select>
            </div>

            {/* Kanban View */}
            {view === 'kanban' ? (
                <div className="grid grid-cols-1 gap-4 md:grid-cols-2 xl:grid-cols-4">
                    {COLUMNS.map((col) => (
                        <Card key={col.key} className="flex flex-col">
                            <CardHeader className="pb-3">
                                <div className="flex items-center justify-between gap-2">
                                    <CardTitle className="text-sm">{t(col.label)}</CardTitle>
                                    <Badge variant="outline">{fmtNum(grouped[col.key].length)}</Badge>
                                </div>
                            </CardHeader>
                            <CardContent className="space-y-2.5 flex-1">
                                {grouped[col.key].map((item) => (
                                    <div
                                        key={item.id}
                                        className={`rounded-xl border p-3 space-y-2 bg-card ${
                                            item.is_overdue ? 'border-destructive/40' : 'border-border'
                                        }`}
                                    >
                                        <div className="flex items-start justify-between gap-2">
                                            <TaskPriorityBadge priority={item.priority} />
                                            <div className="flex items-center gap-1">
                                                <Button
                                                    type="button"
                                                    size="icon"
                                                    variant="ghost"
                                                    className="h-7 w-7"
                                                    onClick={() => openModal(item)}
                                                    aria-label={t('Edit')}
                                                >
                                                    <Pencil className="h-3.5 w-3.5" />
                                                </Button>
                                                <Button
                                                    type="button"
                                                    size="icon"
                                                    variant="ghost"
                                                    className="h-7 w-7 text-destructive hover:text-destructive"
                                                    onClick={() => deleteTask(item.id)}
                                                    aria-label={t('Delete')}
                                                >
                                                    <Trash2 className="h-3.5 w-3.5" />
                                                </Button>
                                            </div>
                                        </div>

                                        <div className="font-semibold text-sm text-foreground leading-snug">{item.title}</div>
                                        {item.description && (
                                            <p className="text-xs text-muted-foreground line-clamp-2">{item.description}</p>
                                        )}

                                        <div className="flex flex-wrap items-center justify-between gap-1 text-[11px] text-muted-foreground pt-1 border-t border-border">
                                            <span>{item.assignee_name || t('Unassigned')}</span>
                                            {item.due_at && (
                                                <span className={item.is_overdue ? 'text-destructive font-semibold inline-flex items-center gap-1' : 'inline-flex items-center gap-1'}>
                                                    <Clock className="h-3 w-3" />
                                                    {item.due_at}
                                                </span>
                                            )}
                                        </div>

                                        <div className="flex items-center gap-1.5 pt-1">
                                            <select
                                                value={item.status}
                                                onChange={(e) => moveStatus(item.id, e.target.value)}
                                                className="h-7 flex-1 rounded-md border border-input bg-card px-2 text-[11px] text-foreground"
                                                aria-label={t('Move status')}
                                            >
                                                {COLUMNS.map((c) => (
                                                    <option key={c.key} value={c.key}>
                                                        {t(c.label)}
                                                    </option>
                                                ))}
                                            </select>
                                            {item.status !== 'done' && (
                                                <Button
                                                    type="button"
                                                    size="sm"
                                                    variant="outline"
                                                    className="h-7 px-2 text-[11px]"
                                                    onClick={() => moveStatus(item.id, 'done')}
                                                >
                                                    <CheckCircle2 className="h-3 w-3" />
                                                </Button>
                                            )}
                                        </div>
                                    </div>
                                ))}
                                {grouped[col.key].length === 0 && (
                                    <div className="rounded-xl border border-dashed border-border p-5 text-center text-xs text-muted-foreground">
                                        {t('No tasks here')}
                                    </div>
                                )}
                            </CardContent>
                        </Card>
                    ))}
                </div>
            ) : (
                <Card>
                    <CardContent className="pt-5">
                        <div className="rounded-xl border border-border overflow-hidden">
                            <Table>
                                <TableHeader>
                                    <TableRow>
                                        <TableHead>{t('Task')}</TableHead>
                                        <TableHead>{t('Status')}</TableHead>
                                        <TableHead>{t('Priority')}</TableHead>
                                        <TableHead>{t('Assignee')}</TableHead>
                                        <TableHead>{t('Due')}</TableHead>
                                        <TableHead className="text-right">{t('Actions')}</TableHead>
                                    </TableRow>
                                </TableHeader>
                                <TableBody>
                                    {safeTasks.map((item) => (
                                        <TableRow key={item.id}>
                                            <TableCell>
                                                <div className="font-semibold text-foreground">{item.title}</div>
                                                {item.order_invoice && (
                                                    <div className="text-xs text-primary">{t('Order')} {item.order_invoice}</div>
                                                )}
                                            </TableCell>
                                            <TableCell>
                                                <TaskStatusBadge status={item.status} />
                                            </TableCell>
                                            <TableCell>
                                                <TaskPriorityBadge priority={item.priority} />
                                            </TableCell>
                                            <TableCell className="text-xs text-muted-foreground">
                                                {item.assignee_name || t('Unassigned')}
                                            </TableCell>
                                            <TableCell className={`text-xs ${item.is_overdue ? 'text-destructive font-semibold' : 'text-muted-foreground'}`}>
                                                {item.due_at || '-'}
                                            </TableCell>
                                            <TableCell className="text-right whitespace-nowrap">
                                                <Button type="button" size="sm" variant="ghost" onClick={() => openModal(item)}>
                                                    <Pencil className="h-3.5 w-3.5" />
                                                </Button>
                                                <Button
                                                    type="button"
                                                    size="sm"
                                                    variant="ghost"
                                                    className="text-destructive"
                                                    onClick={() => deleteTask(item.id)}
                                                >
                                                    <Trash2 className="h-3.5 w-3.5" />
                                                </Button>
                                            </TableCell>
                                        </TableRow>
                                    ))}
                                    {safeTasks.length === 0 && (
                                        <TableRow>
                                            <TableCell colSpan={6} className="py-8 text-center text-sm text-muted-foreground">
                                                {t('No tasks created yet.')}
                                            </TableCell>
                                        </TableRow>
                                    )}
                                </TableBody>
                            </Table>
                        </div>
                    </CardContent>
                </Card>
            )}

            {/* Create / Edit Task Dialog */}
            <Dialog open={modal.open} onOpenChange={(open) => !open && setModal({ open: false, task: null })}>
                <DialogContent className="sm:max-w-lg">
                    <DialogHeader>
                        <DialogTitle>{modal.task ? t('Edit Task') : t('Create Task')}</DialogTitle>
                        <DialogDescription>
                            {t('Assign a clear task with priority and due date for your team.')}
                        </DialogDescription>
                    </DialogHeader>

                    <form onSubmit={submit} className="space-y-4">
                        <div className="space-y-1.5">
                            <Label htmlFor="tk-title">{t('Task Title')}</Label>
                            <Input
                                id="tk-title"
                                value={form.data.title}
                                onChange={(e) => form.setData('title', e.target.value)}
                                placeholder={t('e.g. Confirm bulk order address with buyer')}
                                required
                            />
                            {form.errors.title && <p className="text-xs text-destructive">{form.errors.title}</p>}
                        </div>

                        <div className="space-y-1.5">
                            <Label htmlFor="tk-desc">{t('Description')}</Label>
                            <Textarea
                                id="tk-desc"
                                rows={3}
                                value={form.data.description}
                                onChange={(e) => form.setData('description', e.target.value)}
                                placeholder={t('Optional notes or checklist...')}
                            />
                        </div>

                        <div className="grid grid-cols-1 gap-3 sm:grid-cols-3">
                            <div className="space-y-1.5">
                                <Label htmlFor="tk-status">{t('Status')}</Label>
                                <select
                                    id="tk-status"
                                    value={form.data.status}
                                    onChange={(e) => form.setData('status', e.target.value)}
                                    className="flex h-10 w-full rounded-lg border border-input bg-card px-2.5 text-sm text-foreground"
                                >
                                    {COLUMNS.map((c) => (
                                        <option key={c.key} value={c.key}>
                                            {t(c.label)}
                                        </option>
                                    ))}
                                </select>
                            </div>
                            <div className="space-y-1.5">
                                <Label htmlFor="tk-priority">{t('Priority')}</Label>
                                <select
                                    id="tk-priority"
                                    value={form.data.priority}
                                    onChange={(e) => form.setData('priority', e.target.value)}
                                    className="flex h-10 w-full rounded-lg border border-input bg-card px-2.5 text-sm text-foreground"
                                >
                                    <option value="urgent">{t('Urgent')}</option>
                                    <option value="high">{t('High')}</option>
                                    <option value="normal">{t('Normal')}</option>
                                    <option value="low">{t('Low Priority')}</option>
                                </select>
                            </div>
                            <div className="space-y-1.5">
                                <Label htmlFor="tk-cat">{t('Category')}</Label>
                                <select
                                    id="tk-cat"
                                    value={form.data.category}
                                    onChange={(e) => form.setData('category', e.target.value)}
                                    className="flex h-10 w-full rounded-lg border border-input bg-card px-2.5 text-sm text-foreground"
                                >
                                    <option value="general">{t('General')}</option>
                                    <option value="order">{t('Order')}</option>
                                    <option value="delivery">{t('Delivery')}</option>
                                    <option value="customer">{t('Customer')}</option>
                                    <option value="inventory">{t('Inventory')}</option>
                                </select>
                            </div>
                        </div>

                        <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                            <div className="space-y-1.5">
                                <Label htmlFor="tk-assignee">{t('Assignee')}</Label>
                                <select
                                    id="tk-assignee"
                                    value={form.data.assignee_user_id}
                                    onChange={(e) => form.setData('assignee_user_id', e.target.value)}
                                    className="flex h-10 w-full rounded-lg border border-input bg-card px-2.5 text-sm text-foreground"
                                >
                                    <option value="">{t('Unassigned')}</option>
                                    {safeStaff.map((u) => (
                                        <option key={u.id} value={u.id}>
                                            {u.name}
                                        </option>
                                    ))}
                                </select>
                            </div>
                            <div className="space-y-1.5">
                                <Label htmlFor="tk-due">{t('Due Date & Time')}</Label>
                                <Input
                                    id="tk-due"
                                    type="datetime-local"
                                    value={form.data.due_at}
                                    onChange={(e) => form.setData('due_at', e.target.value)}
                                />
                            </div>
                        </div>

                        {safeOrders.length > 0 && (
                            <div className="space-y-1.5">
                                <Label htmlFor="tk-order">{t('Linked Order (optional)')}</Label>
                                <select
                                    id="tk-order"
                                    value={form.data.order_id}
                                    onChange={(e) => form.setData('order_id', e.target.value)}
                                    className="flex h-10 w-full rounded-lg border border-input bg-card px-2.5 text-sm text-foreground"
                                >
                                    <option value="">{t('None')}</option>
                                    {safeOrders.map((o) => (
                                        <option key={o.id} value={o.id}>
                                            {o.label}
                                        </option>
                                    ))}
                                </select>
                            </div>
                        )}

                        <DialogFooter>
                            <Button type="button" variant="outline" onClick={() => setModal({ open: false, task: null })}>
                                {t('Cancel')}
                            </Button>
                            <Button type="submit" disabled={form.processing}>
                                {form.processing ? t('Saving...') : t('Save Task')}
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>
        </TasksShell>
    );
}
