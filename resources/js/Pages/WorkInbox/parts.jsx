import { useEffect, useState } from 'react';
import { Link, router, useForm } from '@inertiajs/react';
import {
    CheckCircle2,
    Clock,
    ExternalLink,
    Play,
    RotateCcw,
} from 'lucide-react';
import { Badge } from '@/Components/shadcn/badge';
import { Button } from '@/Components/shadcn/button';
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
import { Textarea } from '@/Components/shadcn/textarea';
import { t } from '@/lib/i18n';

export const PRIORITY_META = {
    critical: { label: 'Critical', variant: 'destructive' },
    urgent: { label: 'Urgent', variant: 'warning' },
    normal: { label: 'Normal', variant: 'secondary' },
};

export const STATUS_META = {
    open: { label: 'Open', variant: 'warning' },
    in_progress: { label: 'In Progress', variant: 'default' },
    done: { label: 'Done', variant: 'success' },
    auto_closed: { label: 'Auto Closed', variant: 'muted' },
};

export function PriorityBadge({ priority }) {
    const meta = PRIORITY_META[priority] || { label: priority || 'Normal', variant: 'secondary' };
    return <Badge variant={meta.variant}>{t(meta.label)}</Badge>;
}

export function StatusBadge({ status }) {
    const meta = STATUS_META[status] || { label: status || 'Open', variant: 'secondary' };
    return <Badge variant={meta.variant}>{t(meta.label)}</Badge>;
}

export function DoneModal({ task, onClose }) {
    const [note, setNote] = useState('');
    const [err, setErr] = useState('');
    const [saving, setSaving] = useState(false);

    useEffect(() => {
        setNote('');
        setErr('');
        setSaving(false);
    }, [task?.id]);

    const submit = (e) => {
        e.preventDefault();
        if (!task) return;
        if (task.note_required && !note.trim()) {
            setErr(t('Please write a short completion note for this critical task.'));
            return;
        }
        setSaving(true);
        router.post(
            `/work-inbox/tasks/${task.id}/done`,
            { note: note.trim() || null },
            {
                preserveScroll: true,
                onFinish: () => setSaving(false),
                onSuccess: () => onClose(),
            },
        );
    };

    return (
        <Dialog open={!!task} onOpenChange={(open) => !open && onClose()}>
            <DialogContent className="sm:max-w-md">
                <DialogHeader>
                    <DialogTitle>{t('Mark Task Done')}</DialogTitle>
                    <DialogDescription>{task?.title}</DialogDescription>
                </DialogHeader>

                <form onSubmit={submit} className="space-y-4">
                    <div className="space-y-1.5">
                        <Label htmlFor="wi-done-note">
                            {task?.note_required ? t('Completion note (required)') : t('Completion note (optional)')}
                        </Label>
                        <Textarea
                            id="wi-done-note"
                            rows={3}
                            value={note}
                            onChange={(e) => {
                                setNote(e.target.value);
                                setErr('');
                            }}
                            placeholder={t('What was resolved or updated?')}
                            autoFocus
                        />
                        {err && <p className="text-xs text-destructive">{err}</p>}
                    </div>

                    <DialogFooter>
                        <Button type="button" variant="outline" onClick={onClose} disabled={saving}>
                            {t('Cancel')}
                        </Button>
                        <Button type="submit" disabled={saving}>
                            <CheckCircle2 className="h-4 w-4" />
                            <span>{saving ? t('Saving...') : t('Mark Done')}</span>
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

export function NewTaskModal({ open, staff = [], onClose }) {
    const form = useForm({
        title: '',
        detail: '',
        priority: 'normal',
        assign: 'self',
        assign_user: '',
        due_at: '',
    });

    useEffect(() => {
        if (open) {
            form.reset();
            form.clearErrors();
        }
    }, [open]);

    const submit = (e) => {
        e.preventDefault();
        form.post('/work-inbox/tasks', {
            preserveScroll: true,
            onSuccess: () => onClose(),
        });
    };

    return (
        <Dialog open={open} onOpenChange={(next) => !next && onClose()}>
            <DialogContent className="sm:max-w-lg">
                <DialogHeader>
                    <DialogTitle>{t('Create Manual Work Item')}</DialogTitle>
                    <DialogDescription>
                        {t('Add an urgent shop issue or operational check directly into Work Inbox.')}
                    </DialogDescription>
                </DialogHeader>

                <form onSubmit={submit} className="space-y-4">
                    <div className="space-y-1.5">
                        <Label htmlFor="wi-new-title">{t('Title')}</Label>
                        <Input
                            id="wi-new-title"
                            value={form.data.title}
                            onChange={(e) => form.setData('title', e.target.value)}
                            placeholder={t('e.g. Verify stuck Steadfast parcel #OB410')}
                            required
                        />
                        {form.errors.title && <p className="text-xs text-destructive">{form.errors.title}</p>}
                    </div>

                    <div className="space-y-1.5">
                        <Label htmlFor="wi-new-detail">{t('Details (optional)')}</Label>
                        <Textarea
                            id="wi-new-detail"
                            rows={3}
                            value={form.data.detail}
                            onChange={(e) => form.setData('detail', e.target.value)}
                            placeholder={t('Context, customer phone, or resolution instructions...')}
                        />
                    </div>

                    <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                        <div className="space-y-1.5">
                            <Label htmlFor="wi-new-priority">{t('Priority')}</Label>
                            <select
                                id="wi-new-priority"
                                value={form.data.priority}
                                onChange={(e) => form.setData('priority', e.target.value)}
                                className="flex h-10 w-full rounded-lg border border-input bg-card px-3 py-2 text-sm text-foreground shadow-sm focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
                            >
                                <option value="normal">{t('Normal')}</option>
                                <option value="urgent">{t('Urgent')}</option>
                                <option value="critical">{t('Critical')}</option>
                            </select>
                        </div>

                        <div className="space-y-1.5">
                            <Label htmlFor="wi-new-due">{t('Due date & time')}</Label>
                            <Input
                                id="wi-new-due"
                                type="datetime-local"
                                value={form.data.due_at}
                                onChange={(e) => form.setData('due_at', e.target.value)}
                            />
                        </div>
                    </div>

                    <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                        <div className="space-y-1.5">
                            <Label htmlFor="wi-new-assign">{t('Assign to')}</Label>
                            <select
                                id="wi-new-assign"
                                value={form.data.assign}
                                onChange={(e) => form.setData('assign', e.target.value)}
                                className="flex h-10 w-full rounded-lg border border-input bg-card px-3 py-2 text-sm text-foreground shadow-sm focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
                            >
                                <option value="self">{t('Myself')}</option>
                                <option value="pool">{t('Unassigned Pool')}</option>
                                <option value="user">{t('Specific Staff')}</option>
                            </select>
                        </div>

                        {form.data.assign === 'user' && (
                            <div className="space-y-1.5">
                                <Label htmlFor="wi-new-user">{t('Select Staff')}</Label>
                                <select
                                    id="wi-new-user"
                                    value={form.data.assign_user}
                                    onChange={(e) => form.setData('assign_user', e.target.value)}
                                    className="flex h-10 w-full rounded-lg border border-input bg-card px-3 py-2 text-sm text-foreground shadow-sm focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
                                    required
                                >
                                    <option value="">{t('Choose staff')}</option>
                                    {staff.map((u) => (
                                        <option key={u.id} value={u.id}>
                                            {u.name}
                                        </option>
                                    ))}
                                </select>
                            </div>
                        )}
                    </div>

                    <DialogFooter>
                        <Button type="button" variant="outline" onClick={onClose} disabled={form.processing}>
                            {t('Cancel')}
                        </Button>
                        <Button type="submit" disabled={form.processing}>
                            {form.processing ? t('Creating...') : t('Create Task')}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

export function TaskCard({
    task,
    staff = [],
    checked = false,
    onToggleCheck = null,
    onMarkDone,
    busyId = null,
    onStart,
    onReopen,
    onReassign,
}) {
    const isOpen = task.status === 'open' || task.status === 'in_progress';
    const isBusy = busyId === task.id;

    return (
        <div
            className={`rounded-xl border p-3.5 space-y-2.5 bg-card transition-colors ${
                task.overdue && isOpen ? 'border-destructive/40' : 'border-border'
            }`}
        >
            <div className="flex items-start justify-between gap-2">
                <div className="flex items-start gap-2.5 min-w-0">
                    {onToggleCheck && isOpen && (
                        <input
                            type="checkbox"
                            checked={checked}
                            onChange={() => onToggleCheck(task.id)}
                            className="mt-1 h-4 w-4 accent-[#411550] shrink-0"
                            aria-label={t('Select task')}
                        />
                    )}
                    <div className="min-w-0 space-y-1">
                        <div className="flex flex-wrap items-center gap-1.5">
                            <PriorityBadge priority={task.priority} />
                            <StatusBadge status={task.status} />
                            {task.source_label && <Badge variant="outline">{task.source_label}</Badge>}
                        </div>
                        <div className="text-sm font-semibold text-foreground leading-snug">{task.title}</div>
                        {task.detail && (
                            <p className="text-xs text-muted-foreground leading-relaxed">{task.detail}</p>
                        )}
                    </div>
                </div>
            </div>

            <div className="flex flex-wrap items-center justify-between gap-2 text-xs text-muted-foreground border-t border-border pt-2">
                <div className="flex items-center gap-1.5">
                    <Clock className="h-3.5 w-3.5 shrink-0" />
                    <span className={task.overdue && isOpen ? 'text-destructive font-semibold' : ''}>
                        {task.due_label || (task.due_at ? task.due_at : '-')}
                    </span>
                </div>
                <span>{task.assignee_name || t('Unassigned Pool')}</span>
            </div>

            <div className="flex flex-wrap items-center gap-2 pt-1">
                {task.link && (
                    <Button asChild size="sm" variant="outline">
                        <Link href={task.link}>
                            <span>{t('Open')}</span>
                            <ExternalLink className="h-3.5 w-3.5" />
                        </Link>
                    </Button>
                )}
                {isOpen && task.status === 'open' && onStart && (
                    <Button type="button" size="sm" variant="outline" disabled={isBusy} onClick={() => onStart(task.id)}>
                        <Play className="h-3.5 w-3.5" />
                        <span>{t('Start')}</span>
                    </Button>
                )}
                {isOpen && onMarkDone && (
                    <Button type="button" size="sm" disabled={isBusy} onClick={() => onMarkDone(task)}>
                        <CheckCircle2 className="h-3.5 w-3.5" />
                        <span>{t('Done')}</span>
                    </Button>
                )}
                {!isOpen && onReopen && (
                    <Button type="button" size="sm" variant="outline" disabled={isBusy} onClick={() => onReopen(task.id)}>
                        <RotateCcw className="h-3.5 w-3.5" />
                        <span>{t('Reopen')}</span>
                    </Button>
                )}
                {isOpen && onReassign && staff.length > 0 && (
                    <select
                        value={task.assignee_user_id || ''}
                        onChange={(e) => onReassign(task.id, e.target.value)}
                        className="h-8 rounded-md border border-input bg-card px-2 text-xs text-foreground ml-auto"
                        aria-label={t('Reassign staff')}
                    >
                        <option value="">{t('Unassigned Pool')}</option>
                        {staff.map((u) => (
                            <option key={u.id} value={u.id}>
                                {u.name}
                            </option>
                        ))}
                    </select>
                )}
            </div>
        </div>
    );
}
