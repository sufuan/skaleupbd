import { useState } from 'react';
import { router } from '@inertiajs/react';
import {
    CheckCircle2,
    Clock,
    PhoneCall,
    Plus,
    Search,
    Trash2,
    UserCheck,
} from 'lucide-react';
import { Badge } from '@/Components/shadcn/badge';
import { Button } from '@/Components/shadcn/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/Components/shadcn/card';
import { Input } from '@/Components/shadcn/input';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/Components/shadcn/table';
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

export default function FollowUps({
    kpis = { scheduled: 0, overdue: 0, due_today: 0, completed_today: 0 },
    followUps = [],
    staff = [],
    recentOrders = [],
    filters = { status: 'scheduled', assignee: '', type: '', q: '' },
}) {
    const safeItems = Array.isArray(followUps) ? followUps : [];
    const safeStaff = Array.isArray(staff) ? staff : [];

    const [f, setF] = useState(filters);
    const [selectedIds, setSelectedIds] = useState([]);
    const [bulkAgent, setBulkAgent] = useState('');
    const [outcomeTarget, setOutcomeTarget] = useState(null);
    const [scheduleOpen, setScheduleOpen] = useState(false);

    const applyFilters = (patch) => {
        const merged = { ...f, ...patch };
        setF(merged);
        const q = {};
        Object.entries(merged).forEach(([k, v]) => {
            if (v) q[k] = v;
        });
        router.get('/tasks/follow-ups', q, { preserveScroll: true, preserveState: true });
    };

    const toggleSelect = (id) => {
        setSelectedIds((prev) => (prev.includes(id) ? prev.filter((x) => x !== id) : [...prev, id]));
    };

    const handleBulkReassign = () => {
        if (selectedIds.length === 0) return;
        router.post(
            '/tasks/follow-ups/bulk-reassign',
            { ids: selectedIds, assignee_user_id: bulkAgent ? Number(bulkAgent) : null },
            {
                preserveScroll: true,
                onSuccess: () => setSelectedIds([]),
            },
        );
    };

    const deleteItem = (id) => {
        router.delete(`/tasks/follow-ups/${id}`, { preserveScroll: true });
    };

    return (
        <TasksShell
            title="Follow-up Management"
            subtitle="Manage all scheduled customer callbacks, order confirmations, payment reminders, and agent assignments."
            active="followups"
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
                        { label: 'Scheduled', val: kpis.scheduled },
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
                <CardHeader className="space-y-3">
                    <div className="flex flex-col gap-3 lg:flex-row lg:items-center lg:justify-between">
                        <div>
                            <CardTitle>{t('All Follow-ups')}</CardTitle>
                            <CardDescription className="mt-1">
                                {t('Select follow-ups to bulk reassign or log outcomes directly.')}
                            </CardDescription>
                        </div>

                        {selectedIds.length > 0 && (
                            <div className="flex flex-wrap items-center gap-2">
                                <select
                                    value={bulkAgent}
                                    onChange={(e) => setBulkAgent(e.target.value)}
                                    className="h-9 rounded-lg border border-input bg-card px-2.5 text-xs text-foreground"
                                >
                                    <option value="">{t('Unassigned')}</option>
                                    {safeStaff.map((u) => (
                                        <option key={u.id} value={u.id}>
                                            {u.name}
                                        </option>
                                    ))}
                                </select>
                                <Button type="button" size="sm" onClick={handleBulkReassign}>
                                    <UserCheck className="h-3.5 w-3.5" />
                                    <span>
                                        {t('Reassign')} ({fmtNum(selectedIds.length)})
                                    </span>
                                </Button>
                            </div>
                        )}
                    </div>

                    <div className="grid grid-cols-1 gap-2 sm:grid-cols-2 lg:grid-cols-4">
                        <div className="relative">
                            <Search className="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-muted-foreground" />
                            <Input
                                value={f.q}
                                onChange={(e) => setF((p) => ({ ...p, q: e.target.value }))}
                                onKeyDown={(e) => e.key === 'Enter' && applyFilters({ q: f.q })}
                                placeholder={t('Search customer or phone...')}
                                className="pl-9 h-9"
                            />
                        </div>
                        <select
                            value={f.status}
                            onChange={(e) => applyFilters({ status: e.target.value })}
                            className="h-9 rounded-lg border border-input bg-card px-2.5 text-xs text-foreground"
                        >
                            <option value="scheduled">{t('Scheduled')}</option>
                            <option value="overdue">{t('Overdue')}</option>
                            <option value="completed">{t('Completed')}</option>
                            <option value="cancelled">{t('Cancelled')}</option>
                            <option value="all">{t('All Statuses')}</option>
                        </select>
                        <select
                            value={f.type}
                            onChange={(e) => applyFilters({ type: e.target.value })}
                            className="h-9 rounded-lg border border-input bg-card px-2.5 text-xs text-foreground"
                        >
                            <option value="">{t('All Types')}</option>
                            {Object.entries(FOLLOWUP_TYPE_LABELS).map(([k, l]) => (
                                <option key={k} value={k}>
                                    {t(l)}
                                </option>
                            ))}
                        </select>
                        <select
                            value={f.assignee}
                            onChange={(e) => applyFilters({ assignee: e.target.value })}
                            className="h-9 rounded-lg border border-input bg-card px-2.5 text-xs text-foreground"
                        >
                            <option value="">{t('All Agents')}</option>
                            <option value="unassigned">{t('Unassigned')}</option>
                            {safeStaff.map((u) => (
                                <option key={u.id} value={u.id}>
                                    {u.name}
                                </option>
                            ))}
                        </select>
                    </div>
                </CardHeader>

                <CardContent>
                    <div className="hidden md:block rounded-xl border border-border overflow-hidden">
                        <Table>
                            <TableHeader>
                                <TableRow>
                                    <TableHead className="w-10" />
                                    <TableHead>{t('Customer')}</TableHead>
                                    <TableHead>{t('Type')}</TableHead>
                                    <TableHead>{t('Scheduled')}</TableHead>
                                    <TableHead>{t('Agent')}</TableHead>
                                    <TableHead>{t('Status')}</TableHead>
                                    <TableHead className="text-right">{t('Actions')}</TableHead>
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {safeItems.map((fu) => (
                                    <TableRow key={fu.id}>
                                        <TableCell>
                                            <input
                                                type="checkbox"
                                                checked={selectedIds.includes(fu.id)}
                                                onChange={() => toggleSelect(fu.id)}
                                                className="h-4 w-4 accent-[#411550]"
                                            />
                                        </TableCell>
                                        <TableCell>
                                            <div className="font-semibold text-foreground">{fu.customer_name}</div>
                                            <div className="text-xs text-muted-foreground font-mono">
                                                {fu.customer_phone || '-'}
                                            </div>
                                            {fu.notes && <div className="text-xs text-muted-foreground line-clamp-1">{fu.notes}</div>}
                                        </TableCell>
                                        <TableCell>
                                            <Badge variant="outline">{t(FOLLOWUP_TYPE_LABELS[fu.type] || fu.type)}</Badge>
                                        </TableCell>
                                        <TableCell className="text-xs whitespace-nowrap">
                                            <span className={fu.is_overdue ? 'text-destructive font-semibold inline-flex items-center gap-1' : 'text-muted-foreground'}>
                                                {fu.is_overdue && <Clock className="h-3.5 w-3.5" />}
                                                {fu.scheduled_at}
                                            </span>
                                        </TableCell>
                                        <TableCell className="text-xs text-muted-foreground">
                                            {fu.assignee_name || t('Unassigned')}
                                        </TableCell>
                                        <TableCell>
                                            <FollowUpStatusBadge status={fu.status} overdue={fu.is_overdue} />
                                        </TableCell>
                                        <TableCell className="text-right whitespace-nowrap">
                                            <div className="inline-flex items-center gap-1">
                                                {fu.status === 'scheduled' && (
                                                    <Button type="button" size="sm" onClick={() => setOutcomeTarget(fu)}>
                                                        <CheckCircle2 className="h-3.5 w-3.5" />
                                                        <span>{t('Log Outcome')}</span>
                                                    </Button>
                                                )}
                                                <Button
                                                    type="button"
                                                    size="sm"
                                                    variant="ghost"
                                                    className="text-destructive"
                                                    onClick={() => deleteItem(fu.id)}
                                                    aria-label={t('Delete')}
                                                >
                                                    <Trash2 className="h-3.5 w-3.5" />
                                                </Button>
                                            </div>
                                        </TableCell>
                                    </TableRow>
                                ))}
                                {safeItems.length === 0 && (
                                    <TableRow>
                                        <TableCell colSpan={7} className="py-10 text-center text-sm text-muted-foreground">
                                            {t('No follow-ups match the current filter.')}
                                        </TableCell>
                                    </TableRow>
                                )}
                            </TableBody>
                        </Table>
                    </div>

                    {/* Mobile Cards */}
                    <div className="md:hidden space-y-2.5">
                        {safeItems.map((fu) => (
                            <div key={fu.id} className="rounded-xl border border-border bg-card p-3.5 space-y-2.5">
                                <div className="flex items-start justify-between gap-2">
                                    <div>
                                        <div className="font-semibold text-sm text-foreground">{fu.customer_name}</div>
                                        <div className="text-xs text-muted-foreground font-mono">{fu.customer_phone || '-'}</div>
                                    </div>
                                    <FollowUpStatusBadge status={fu.status} overdue={fu.is_overdue} />
                                </div>
                                <div className="flex flex-wrap items-center justify-between gap-2 text-xs text-muted-foreground border-t border-border pt-2">
                                    <span>{fu.scheduled_at}</span>
                                    <span>{fu.assignee_name || t('Unassigned')}</span>
                                </div>
                                <div className="flex items-center gap-2 pt-1">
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
                            <div className="rounded-xl border border-dashed border-border p-8 text-center text-sm text-muted-foreground">
                                {t('No follow-ups match the current filter.')}
                            </div>
                        )}
                    </div>
                </CardContent>
            </Card>

            <OutcomeModal followUp={outcomeTarget} onClose={() => setOutcomeTarget(null)} />
            <ScheduleFollowUpModal
                open={scheduleOpen}
                staff={safeStaff}
                recentOrders={recentOrders}
                onClose={() => setScheduleOpen(false)}
            />
        </TasksShell>
    );
}
