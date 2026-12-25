import { useMemo, useState } from 'react';
import { Link, router } from '@inertiajs/react';
import {
    AlertTriangle,
    CalendarCheck,
    Check,
    Clock,
    Eye,
    Search,
    Users,
    X,
} from 'lucide-react';
import { Alert, AlertDescription, AlertTitle } from '@/Components/shadcn/alert';
import { Badge } from '@/Components/shadcn/badge';
import { Button } from '@/Components/shadcn/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/Components/shadcn/card';
import { Input } from '@/Components/shadcn/input';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/Components/shadcn/table';
import { Tabs, TabsList, TabsTrigger } from '@/Components/shadcn/tabs';
import { t } from '@/lib/i18n';
import { tk, toLocaleDigits } from '@/lib/money';
import HrmShell from './HrmShell';
import { EmployeeDetailModal, HrmStatusBadge, StaffAvatar } from './parts';

const fmtNum = (n) => toLocaleDigits(Number(n || 0).toLocaleString('en-IN'));

export default function Dashboard({
    stats = { total: 0, present: 0, leave: 0, late: 0 },
    today = [],
    pending_leaves = [],
    can_manage = false,
}) {
    const safeToday = Array.isArray(today) ? today : [];
    const safePending = Array.isArray(pending_leaves) ? pending_leaves : [];

    const [search, setSearch] = useState('');
    const [statusFilter, setStatusFilter] = useState('all');
    const [selectedRow, setSelectedRow] = useState(null);

    const filteredRows = useMemo(() => {
        const q = search.trim().toLowerCase();
        return safeToday.filter((row) => {
            if (statusFilter !== 'all') {
                if (statusFilter === 'present' && !['present', 'late', 'grace'].includes(row.status_key)) {
                    return false;
                }
                if (statusFilter !== 'present' && row.status_key !== statusFilter) {
                    return false;
                }
            }
            if (!q) return true;
            return (
                String(row.name || '').toLowerCase().includes(q) ||
                String(row.department || '').toLowerCase().includes(q) ||
                String(row.shift || '').toLowerCase().includes(q)
            );
        });
    }, [safeToday, search, statusFilter]);

    const decideLeave = (leaveId, decision) => {
        router.post(`/hrm/leaves/${leaveId}/decide`, { decision }, { preserveScroll: true });
    };

    const showSalaryCol = can_manage && safeToday.some((r) => r.salary !== null && r.salary !== undefined);

    return (
        <HrmShell
            title="Team & HR"
            subtitle="Daily attendance, shift coverage, leave approvals, and department structure for your shop."
            active="overview"
            actions={
                <Button asChild size="sm">
                    <Link href="/hrm/attendance">
                        <CalendarCheck className="h-4 w-4" />
                        <span>{t('Open Attendance')}</span>
                    </Link>
                </Button>
            }
        >
            {/* Hero KPI Summary */}
            <section className="fin-hero-plum text-white rounded-2xl p-5 sm:p-6 shadow-md space-y-4">
                <div className="flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-between">
                    <div className="space-y-1">
                        <div className="text-xs font-semibold uppercase tracking-wider text-white/80">
                            {t('TODAY SNAPSHOT')}
                        </div>
                        <h2 className="text-lg sm:text-xl font-bold text-white">
                            {t('Staff Attendance Summary')}
                        </h2>
                    </div>
                    <div className="text-xs text-white/85">
                        {fmtNum(stats.present)} / {fmtNum(stats.total)} {t('present today')}
                    </div>
                </div>

                <div className="grid grid-cols-2 gap-3 lg:grid-cols-4">
                    {[
                        { label: 'Total Staff', value: stats.total, sub: 'Active team' },
                        { label: 'Present Today', value: stats.present, sub: 'Checked in or late' },
                        { label: 'On Leave', value: stats.leave, sub: 'Approved leave' },
                        { label: 'Late Arrivals', value: stats.late, sub: 'After grace window' },
                    ].map((kpi) => (
                        <div
                            key={kpi.label}
                            className="rounded-xl border border-white/15 bg-white/10 p-3.5 space-y-1"
                        >
                            <div className="text-[11px] font-semibold uppercase tracking-wider text-white/80">
                                {t(kpi.label)}
                            </div>
                            <div className="text-2xl sm:text-3xl font-extrabold tabular-nums text-white">
                                {fmtNum(kpi.value)}
                            </div>
                            <div className="text-[11px] text-white/75">{t(kpi.sub)}</div>
                        </div>
                    ))}
                </div>
            </section>

            {/* Pending Leave Approvals Queue */}
            {safePending.length > 0 && (
                <Card className="border-amber-500/40">
                    <CardHeader className="pb-3">
                        <div className="flex items-center justify-between gap-3">
                            <div className="flex items-center gap-2.5">
                                <AlertTriangle className="h-5 w-5 text-amber-600 dark:text-amber-400 shrink-0" />
                                <div>
                                    <CardTitle>{t('Pending Leave Requests')}</CardTitle>
                                    <CardDescription>
                                        {t('Review and approve or decline leave requests from staff.')}
                                    </CardDescription>
                                </div>
                            </div>
                            <Badge variant="warning">{fmtNum(safePending.length)}</Badge>
                        </div>
                    </CardHeader>
                    <CardContent className="space-y-2.5">
                        {safePending.map((l) => (
                            <div
                                key={l.id}
                                className="rounded-xl border border-border bg-muted/30 p-3.5 flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between"
                            >
                                <div className="flex items-start gap-3 min-w-0">
                                    <StaffAvatar name={l.name} />
                                    <div className="space-y-0.5 min-w-0">
                                        <div className="flex flex-wrap items-center gap-2">
                                            <span className="font-semibold text-sm text-foreground">{l.name}</span>
                                            <Badge variant="outline">
                                                {l.from} - {l.to} ({fmtNum(l.days)} {t('days')})
                                            </Badge>
                                        </div>
                                        {l.reason && (
                                            <p className="text-xs text-muted-foreground">{l.reason}</p>
                                        )}
                                    </div>
                                </div>

                                {can_manage && (
                                    <div className="flex items-center gap-2 shrink-0">
                                        <Button
                                            type="button"
                                            size="sm"
                                            onClick={() => decideLeave(l.id, 'approved')}
                                        >
                                            <Check className="h-3.5 w-3.5" />
                                            <span>{t('Approve')}</span>
                                        </Button>
                                        <Button
                                            type="button"
                                            variant="outline"
                                            size="sm"
                                            onClick={() => decideLeave(l.id, 'rejected')}
                                        >
                                            <X className="h-3.5 w-3.5" />
                                            <span>{t('Reject')}</span>
                                        </Button>
                                    </div>
                                )}
                            </div>
                        ))}
                    </CardContent>
                </Card>
            )}

            {/* Today's Staff Roster */}
            <Card>
                <CardHeader className="gap-3">
                    <div className="flex flex-col gap-3 lg:flex-row lg:items-center lg:justify-between">
                        <div>
                            <CardTitle>{t("Today's Team Status")}</CardTitle>
                            <CardDescription className="mt-1">
                                {t('Click any team member to inspect shift, check-in timing, and details.')}
                            </CardDescription>
                        </div>

                        <div className="flex flex-col gap-2 sm:flex-row sm:items-center">
                            <div className="relative w-full sm:w-56">
                                <Search className="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-muted-foreground" />
                                <Input
                                    value={search}
                                    onChange={(e) => setSearch(e.target.value)}
                                    placeholder={t('Search staff or shift...')}
                                    className="pl-9 h-9"
                                />
                            </div>
                            <Tabs value={statusFilter} onValueChange={setStatusFilter}>
                                <TabsList>
                                    <TabsTrigger value="all">{t('All')}</TabsTrigger>
                                    <TabsTrigger value="present">{t('Present')}</TabsTrigger>
                                    <TabsTrigger value="late">{t('Late')}</TabsTrigger>
                                    <TabsTrigger value="leave">{t('Leave')}</TabsTrigger>
                                    <TabsTrigger value="absent">{t('Absent')}</TabsTrigger>
                                </TabsList>
                            </Tabs>
                        </div>
                    </div>
                </CardHeader>

                <CardContent>
                    {safeToday.length === 0 ? (
                        <Alert variant="info">
                            <Users className="h-4 w-4 shrink-0 text-primary" />
                            <div>
                                <AlertTitle>{t('No active staff added yet')}</AlertTitle>
                                <AlertDescription>
                                    {t('Add your staff members in Settings > Staff & Roles to track attendance, shifts, and payroll.')}
                                </AlertDescription>
                            </div>
                        </Alert>
                    ) : (
                        <>
                            {/* Desktop Table */}
                            <div className="hidden md:block rounded-xl border border-border overflow-hidden">
                                <Table>
                                    <TableHeader>
                                        <TableRow>
                                            <TableHead>{t('Staff Member')}</TableHead>
                                            <TableHead>{t('Shift')}</TableHead>
                                            <TableHead>{t('Check In')}</TableHead>
                                            <TableHead>{t('Check Out')}</TableHead>
                                            <TableHead>{t('Status')}</TableHead>
                                            {showSalaryCol && <TableHead className="text-right">{t('Salary')}</TableHead>}
                                            <TableHead className="text-right">{t('Action')}</TableHead>
                                        </TableRow>
                                    </TableHeader>
                                    <TableBody>
                                        {filteredRows.map((r) => (
                                            <TableRow
                                                key={r.user_id}
                                                className="cursor-pointer"
                                                onClick={() => setSelectedRow(r)}
                                            >
                                                <TableCell>
                                                    <div className="flex items-center gap-3">
                                                        <StaffAvatar name={r.name} />
                                                        <div className="min-w-0">
                                                            <div className="font-semibold text-foreground">{r.name}</div>
                                                            <div className="text-xs text-muted-foreground">
                                                                {r.department || t('No department')}
                                                            </div>
                                                        </div>
                                                    </div>
                                                </TableCell>
                                                <TableCell className="text-xs text-muted-foreground">
                                                    {r.shift || t('No shift assigned')}
                                                </TableCell>
                                                <TableCell className="tabular-nums text-xs font-medium">
                                                    {r.check_in || '-'}
                                                </TableCell>
                                                <TableCell className="tabular-nums text-xs font-medium">
                                                    {r.check_out || '-'}
                                                </TableCell>
                                                <TableCell>
                                                    <div className="flex items-center gap-1.5 flex-wrap">
                                                        <HrmStatusBadge statusKey={r.status_key} />
                                                        {Number(r.late_minutes) > 0 && (
                                                            <span className="inline-flex items-center gap-0.5 text-[11px] text-amber-700 dark:text-amber-400">
                                                                <Clock className="h-3 w-3" />
                                                                {fmtNum(r.late_minutes)}m
                                                            </span>
                                                        )}
                                                    </div>
                                                </TableCell>
                                                {showSalaryCol && (
                                                    <TableCell className="text-right tabular-nums font-semibold">
                                                        {r.salary ? tk(r.salary) : '-'}
                                                    </TableCell>
                                                )}
                                                <TableCell className="text-right" onClick={(e) => e.stopPropagation()}>
                                                    <Button
                                                        type="button"
                                                        variant="ghost"
                                                        size="sm"
                                                        onClick={() => setSelectedRow(r)}
                                                    >
                                                        <Eye className="h-3.5 w-3.5" />
                                                        <span>{t('Details')}</span>
                                                    </Button>
                                                </TableCell>
                                            </TableRow>
                                        ))}
                                        {filteredRows.length === 0 && (
                                            <TableRow>
                                                <TableCell colSpan={showSalaryCol ? 7 : 6}>
                                                    <div className="py-8 text-center text-sm text-muted-foreground">
                                                        {t('No matching team members found.')}
                                                    </div>
                                                </TableCell>
                                            </TableRow>
                                        )}
                                    </TableBody>
                                </Table>
                            </div>

                            {/* Mobile Cards */}
                            <div className="md:hidden space-y-2.5">
                                {filteredRows.map((r) => (
                                    <button
                                        key={r.user_id}
                                        type="button"
                                        onClick={() => setSelectedRow(r)}
                                        className="w-full text-left rounded-xl border border-border bg-card p-3.5 space-y-2.5 hover:border-primary/40 transition-colors cursor-pointer"
                                    >
                                        <div className="flex items-start justify-between gap-2">
                                            <div className="flex items-center gap-2.5 min-w-0">
                                                <StaffAvatar name={r.name} />
                                                <div className="min-w-0">
                                                    <div className="font-semibold text-sm text-foreground truncate">
                                                        {r.name}
                                                    </div>
                                                    <div className="text-xs text-muted-foreground truncate">
                                                        {r.department || t('No department')}
                                                    </div>
                                                </div>
                                            </div>
                                            <HrmStatusBadge statusKey={r.status_key} />
                                        </div>

                                        <div className="grid grid-cols-3 gap-2 border-t border-border pt-2 text-xs">
                                            <div>
                                                <div className="text-[11px] text-muted-foreground">{t('Shift')}</div>
                                                <div className="font-medium text-foreground truncate">
                                                    {r.shift || t('Unassigned')}
                                                </div>
                                            </div>
                                            <div>
                                                <div className="text-[11px] text-muted-foreground">{t('Check In')}</div>
                                                <div className="font-semibold tabular-nums">{r.check_in || '-'}</div>
                                            </div>
                                            <div>
                                                <div className="text-[11px] text-muted-foreground">{t('Check Out')}</div>
                                                <div className="font-semibold tabular-nums">{r.check_out || '-'}</div>
                                            </div>
                                        </div>
                                    </button>
                                ))}
                                {filteredRows.length === 0 && (
                                    <div className="rounded-xl border border-dashed border-border p-6 text-center text-sm text-muted-foreground">
                                        {t('No matching team members found.')}
                                    </div>
                                )}
                            </div>
                        </>
                    )}
                </CardContent>
            </Card>

            <EmployeeDetailModal
                row={selectedRow}
                open={!!selectedRow}
                onClose={() => setSelectedRow(null)}
            />
        </HrmShell>
    );
}
