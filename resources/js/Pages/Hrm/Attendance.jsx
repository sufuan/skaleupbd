import { useMemo, useState } from 'react';
import { router, useForm } from '@inertiajs/react';
import {
    Calendar,
    CalendarPlus,
    Check,
    Clock,
    Coffee,
    Download,
    LogIn,
    LogOut,
    Pencil,
    Plus,
    Trash2,
    UserPlus,
    X,
} from 'lucide-react';
import { Alert, AlertDescription, AlertTitle } from '@/Components/shadcn/alert';
import { Badge } from '@/Components/shadcn/badge';
import { Button } from '@/Components/shadcn/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/Components/shadcn/card';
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
import HrmShell from './HrmShell';
import { HrmStatusBadge, StaffAvatar } from './parts';

const fmtNum = (n) => toLocaleDigits(Number(n || 0).toLocaleString('en-IN'));

function formatDuration(mins) {
    const m = Math.max(0, Number(mins || 0));
    const h = Math.floor(m / 60);
    const rem = m % 60;
    if (h === 0) return `${fmtNum(rem)} ${t('min')}`;
    return `${fmtNum(h)} ${t('hr')} ${fmtNum(rem)} ${t('min')}`;
}

export default function Attendance({
    tab = 'today',
    can_checkin = false,
    my_record = null,
    today = [],
    pending_leaves = [],
    my_leaves = [],
    report = null,
    shifts = [],
    staff_options = [],
    can_manage = false,
}) {
    const safeToday = Array.isArray(today) ? today : [];
    const safePending = Array.isArray(pending_leaves) ? pending_leaves : [];
    const safeMyLeaves = Array.isArray(my_leaves) ? my_leaves : [];
    const safeShifts = Array.isArray(shifts) ? shifts : [];
    const safeStaff = Array.isArray(staff_options) ? staff_options : [];

    const defaultMonth = useMemo(() => {
        if (report?.month) return report.month;
        return new Date().toISOString().slice(0, 7);
    }, [report?.month]);

    const [selectedMonth, setSelectedMonth] = useState(defaultMonth);
    const [leaveModalOpen, setLeaveModalOpen] = useState(false);
    const [shiftModal, setShiftModal] = useState({ open: false, shift: null });
    const [assignModal, setAssignModal] = useState({ open: false, shift: null });
    const [selectedMembers, setSelectedMembers] = useState([]);

    const leaveForm = useForm({
        from_date: '',
        to_date: '',
        reason: '',
    });

    const shiftForm = useForm({
        name: '',
        start_time: '09:30',
        end_time: '18:30',
    });

    const switchTab = (nextTab) => {
        router.get(
            '/hrm/attendance',
            nextTab === 'report' ? { tab: nextTab, month: selectedMonth } : { tab: nextTab },
            { preserveScroll: true },
        );
    };

    const handleMonthChange = (nextMonth) => {
        setSelectedMonth(nextMonth);
        router.get('/hrm/attendance', { tab: 'report', month: nextMonth }, { preserveScroll: true });
    };

    const submitLeave = (e) => {
        e.preventDefault();
        leaveForm.post('/hrm/leaves', {
            preserveScroll: true,
            onSuccess: () => {
                leaveForm.reset();
                setLeaveModalOpen(false);
            },
        });
    };

    const decideLeave = (id, decision) => {
        router.post(`/hrm/leaves/${id}/decide`, { decision }, { preserveScroll: true });
    };

    const openShiftModal = (shift = null) => {
        if (shift) {
            shiftForm.setData({
                name: shift.name || '',
                start_time: shift.start || '09:30',
                end_time: shift.end || '18:30',
            });
        } else {
            shiftForm.setData({
                name: '',
                start_time: '09:30',
                end_time: '18:30',
            });
        }
        shiftForm.clearErrors();
        setShiftModal({ open: true, shift });
    };

    const submitShift = (e) => {
        e.preventDefault();
        if (shiftModal.shift) {
            shiftForm.patch(`/hrm/shifts/${shiftModal.shift.id}`, {
                preserveScroll: true,
                onSuccess: () => setShiftModal({ open: false, shift: null }),
            });
        } else {
            shiftForm.post('/hrm/shifts', {
                preserveScroll: true,
                onSuccess: () => setShiftModal({ open: false, shift: null }),
            });
        }
    };

    const deleteShift = (shiftId) => {
        router.delete(`/hrm/shifts/${shiftId}`, { preserveScroll: true });
    };

    const openAssignModal = (shift) => {
        setSelectedMembers((shift.members || []).map((m) => Number(m.id)));
        setAssignModal({ open: true, shift });
    };

    const toggleMember = (uid) => {
        setSelectedMembers((prev) =>
            prev.includes(uid) ? prev.filter((x) => x !== uid) : [...prev, uid],
        );
    };

    const saveAssignments = (e) => {
        e.preventDefault();
        if (!assignModal.shift) return;
        router.post(
            `/hrm/shifts/${assignModal.shift.id}/assign`,
            { member_ids: selectedMembers },
            {
                preserveScroll: true,
                onSuccess: () => setAssignModal({ open: false, shift: null }),
            },
        );
    };

    const isCheckedIn = !!(my_record?.check_in && !my_record?.check_out);

    return (
        <HrmShell
            title="Attendance & Shifts"
            subtitle="Daily check-in, break tracking, leave applications, monthly work reports, and staff shifts."
            active="attendance"
            actions={
                can_checkin && (
                    <Button type="button" size="sm" variant="outline" onClick={() => setLeaveModalOpen(true)}>
                        <CalendarPlus className="h-4 w-4" />
                        <span>{t('Apply for Leave')}</span>
                    </Button>
                )
            }
        >
            {/* Staff Self Check-In / Break / Check-Out Bar */}
            {can_checkin && (
                <section className="fin-hero-plum text-white rounded-2xl p-5 shadow-md">
                    <div className="flex flex-col gap-4 lg:flex-row lg:items-center lg:justify-between">
                        <div className="space-y-1">
                            <div className="text-[11px] font-semibold uppercase tracking-wider text-white/80">
                                {t('MY ATTENDANCE TODAY')}
                            </div>
                            <div className="flex flex-wrap items-center gap-3 text-sm text-white/90">
                                <span>
                                    {t('Check In')}: <b className="text-white tabular-nums">{my_record?.check_in || '-'}</b>
                                </span>
                                <span>
                                    {t('Check Out')}: <b className="text-white tabular-nums">{my_record?.check_out || '-'}</b>
                                </span>
                                {my_record && (
                                    <span>
                                        {t('Break')}: <b className="text-white">{formatDuration(my_record.break_minutes)}</b>
                                    </span>
                                )}
                                {my_record && (
                                    <span>
                                        {t('Worked')}: <b className="text-white">{formatDuration(my_record.work_minutes)}</b>
                                    </span>
                                )}
                            </div>
                        </div>

                        <div className="flex flex-wrap items-center gap-2 shrink-0">
                            {!my_record?.check_in && (
                                <Button
                                    type="button"
                                    size="sm"
                                    variant="secondary"
                                    onClick={() => router.post('/hrm/attendance/check-in', {}, { preserveScroll: true })}
                                >
                                    <LogIn className="h-4 w-4" />
                                    <span>{t('Check In')}</span>
                                </Button>
                            )}
                            {isCheckedIn && (
                                <>
                                    <Button
                                        type="button"
                                        size="sm"
                                        variant="secondary"
                                        onClick={() => router.post('/hrm/attendance/break', {}, { preserveScroll: true })}
                                    >
                                        <Coffee className="h-4 w-4" />
                                        <span>{my_record?.on_break ? t('End Break') : t('Start Break')}</span>
                                    </Button>
                                    <Button
                                        type="button"
                                        size="sm"
                                        variant="destructive"
                                        onClick={() => router.post('/hrm/attendance/check-out', {}, { preserveScroll: true })}
                                    >
                                        <LogOut className="h-4 w-4" />
                                        <span>{t('Check Out')}</span>
                                    </Button>
                                </>
                            )}
                            {my_record?.check_out && (
                                <Badge variant="success">{t('Checked Out for Today')}</Badge>
                            )}
                        </div>
                    </div>
                </section>
            )}

            {/* Sub-Navigation Pills (Today | Monthly Report | Shifts) */}
            <div className="flex flex-wrap items-center justify-between gap-3">
                <div className="inline-flex items-center gap-1 rounded-xl border border-border bg-card p-1 shadow-sm overflow-x-auto max-w-full">
                    {[
                        { key: 'today', label: 'Today', count: safeToday.length },
                        { key: 'report', label: 'Monthly Report', count: null },
                        { key: 'shifts', label: 'Shifts', count: safeShifts.length },
                    ].map((item) => {
                        const activeTab = tab === item.key;
                        return (
                            <button
                                key={item.key}
                                type="button"
                                onClick={() => switchTab(item.key)}
                                className={`inline-flex items-center gap-1.5 rounded-lg px-3.5 py-1.5 text-xs sm:text-sm font-medium transition-colors whitespace-nowrap cursor-pointer ${
                                    activeTab
                                        ? 'bg-primary text-primary-foreground shadow-sm'
                                        : 'text-muted-foreground hover:bg-muted hover:text-foreground'
                                }`}
                            >
                                <span>{t(item.label)}</span>
                                {item.count !== null && (
                                    <span
                                        className={`rounded-full px-1.5 py-0.5 text-[10px] font-bold tabular-nums ${
                                            activeTab ? 'bg-white/20 text-white' : 'bg-muted text-foreground'
                                        }`}
                                    >
                                        {fmtNum(item.count)}
                                    </span>
                                )}
                            </button>
                        );
                    })}
                </div>

                {can_manage && tab === 'shifts' && (
                    <Button type="button" size="sm" onClick={() => openShiftModal(null)}>
                        <Plus className="h-4 w-4" />
                        <span>{t('Add Shift')}</span>
                    </Button>
                )}
            </div>

            {/* TAB 1: TODAY */}
            {tab === 'today' && (
                <div className="space-y-5">
                    <Card>
                        <CardHeader>
                            <CardTitle>{t("Today's Attendance Roster")}</CardTitle>
                            <CardDescription>
                                {t('Real-time check-in, check-out, shift, and lateness summary for all active staff.')}
                            </CardDescription>
                        </CardHeader>
                        <CardContent>
                            <div className="hidden md:block rounded-xl border border-border overflow-hidden">
                                <Table>
                                    <TableHeader>
                                        <TableRow>
                                            <TableHead>{t('Staff Member')}</TableHead>
                                            <TableHead>{t('Shift')}</TableHead>
                                            <TableHead>{t('Check In')}</TableHead>
                                            <TableHead>{t('Check Out')}</TableHead>
                                            <TableHead>{t('Status')}</TableHead>
                                        </TableRow>
                                    </TableHeader>
                                    <TableBody>
                                        {safeToday.map((r) => (
                                            <TableRow key={r.user_id}>
                                                <TableCell>
                                                    <div className="flex items-center gap-2.5">
                                                        <StaffAvatar name={r.name} />
                                                        <div>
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
                                                            <span className="text-xs text-amber-700 dark:text-amber-400">
                                                                ({fmtNum(r.late_minutes)} {t('min')})
                                                            </span>
                                                        )}
                                                    </div>
                                                </TableCell>
                                            </TableRow>
                                        ))}
                                        {safeToday.length === 0 && (
                                            <TableRow>
                                                <TableCell colSpan={5}>
                                                    <div className="py-8 text-center text-sm text-muted-foreground">
                                                        {t('No active staff members to track today.')}
                                                    </div>
                                                </TableCell>
                                            </TableRow>
                                        )}
                                    </TableBody>
                                </Table>
                            </div>

                            <div className="md:hidden space-y-2.5">
                                {safeToday.map((r) => (
                                    <div key={r.user_id} className="rounded-xl border border-border bg-card p-3.5 space-y-2">
                                        <div className="flex items-start justify-between gap-2">
                                            <div className="flex items-center gap-2.5 min-w-0">
                                                <StaffAvatar name={r.name} />
                                                <div className="min-w-0">
                                                    <div className="font-semibold text-sm text-foreground truncate">{r.name}</div>
                                                    <div className="text-xs text-muted-foreground truncate">
                                                        {r.shift || t('No shift assigned')}
                                                    </div>
                                                </div>
                                            </div>
                                            <HrmStatusBadge statusKey={r.status_key} />
                                        </div>
                                        <div className="grid grid-cols-2 gap-2 border-t border-border pt-2 text-xs">
                                            <div>
                                                <span className="text-muted-foreground">{t('In')}: </span>
                                                <b className="tabular-nums">{r.check_in || '-'}</b>
                                            </div>
                                            <div>
                                                <span className="text-muted-foreground">{t('Out')}: </span>
                                                <b className="tabular-nums">{r.check_out || '-'}</b>
                                            </div>
                                        </div>
                                    </div>
                                ))}
                                {safeToday.length === 0 && (
                                    <div className="rounded-xl border border-dashed border-border p-6 text-center text-sm text-muted-foreground">
                                        {t('No active staff members to track today.')}
                                    </div>
                                )}
                            </div>
                        </CardContent>
                    </Card>

                    {/* Pending Leave Approvals + My Leave History */}
                    <div className="grid grid-cols-1 gap-5 lg:grid-cols-2">
                        {safePending.length > 0 && (
                            <Card>
                                <CardHeader>
                                    <div className="flex items-center justify-between">
                                        <CardTitle>{t('Pending Leave Approvals')}</CardTitle>
                                        <Badge variant="warning">{fmtNum(safePending.length)}</Badge>
                                    </div>
                                </CardHeader>
                                <CardContent className="space-y-2.5">
                                    {safePending.map((l) => (
                                        <div
                                            key={l.id}
                                            className="rounded-xl border border-border bg-muted/20 p-3 flex flex-col gap-2.5 sm:flex-row sm:items-center sm:justify-between"
                                        >
                                            <div className="min-w-0 space-y-0.5">
                                                <div className="font-semibold text-sm text-foreground">{l.name}</div>
                                                <div className="text-xs text-muted-foreground">
                                                    {l.from} - {l.to} ({fmtNum(l.days)} {t('days')})
                                                </div>
                                                {l.reason && <p className="text-xs text-muted-foreground">{l.reason}</p>}
                                            </div>
                                            {can_manage && (
                                                <div className="flex items-center gap-1.5 shrink-0">
                                                    <Button type="button" size="sm" onClick={() => decideLeave(l.id, 'approved')}>
                                                        <Check className="h-3.5 w-3.5" />
                                                        <span>{t('Approve')}</span>
                                                    </Button>
                                                    <Button
                                                        type="button"
                                                        size="sm"
                                                        variant="outline"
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

                        {(can_checkin || safeMyLeaves.length > 0) && (
                            <Card>
                                <CardHeader>
                                    <div className="flex items-center justify-between gap-2">
                                        <CardTitle>{t('My Leave Requests')}</CardTitle>
                                        {can_checkin && (
                                            <Button
                                                type="button"
                                                size="sm"
                                                variant="outline"
                                                onClick={() => setLeaveModalOpen(true)}
                                            >
                                                <CalendarPlus className="h-3.5 w-3.5" />
                                                <span>{t('Apply')}</span>
                                            </Button>
                                        )}
                                    </div>
                                </CardHeader>
                                <CardContent className="space-y-2.5">
                                    {safeMyLeaves.map((l) => (
                                        <div
                                            key={l.id}
                                            className="rounded-xl border border-border bg-card p-3 flex items-center justify-between gap-3"
                                        >
                                            <div className="space-y-0.5 min-w-0">
                                                <div className="text-sm font-semibold text-foreground">
                                                    {l.from} - {l.to} ({fmtNum(l.days)} {t('days')})
                                                </div>
                                                {l.reason && <div className="text-xs text-muted-foreground truncate">{l.reason}</div>}
                                            </div>
                                            <HrmStatusBadge statusKey={l.status} />
                                        </div>
                                    ))}
                                    {safeMyLeaves.length === 0 && (
                                        <p className="text-xs text-muted-foreground py-4 text-center">
                                            {t('You have not submitted any leave requests yet.')}
                                        </p>
                                    )}
                                </CardContent>
                            </Card>
                        )}
                    </div>
                </div>
            )}

            {/* TAB 2: MONTHLY REPORT */}
            {tab === 'report' && (
                <Card>
                    <CardHeader className="gap-3">
                        <div className="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                            <div>
                                <CardTitle>{t('Monthly Attendance Report')}</CardTitle>
                                <CardDescription className="mt-1">
                                    {t('Working days in month')}:{' '}
                                    <b className="text-foreground">{fmtNum(report?.working_days ?? 0)}</b>
                                </CardDescription>
                            </div>
                            <div className="flex flex-wrap items-center gap-2">
                                <Input
                                    type="month"
                                    value={selectedMonth}
                                    onChange={(e) => handleMonthChange(e.target.value)}
                                    className="w-44 h-9"
                                    aria-label={t('Select month')}
                                />
                                <Button asChild size="sm" variant="outline">
                                    <a href={`/hrm/attendance/export?month=${encodeURIComponent(report?.month || selectedMonth)}`}>
                                        <Download className="h-4 w-4" />
                                        <span>{t('Export CSV')}</span>
                                    </a>
                                </Button>
                            </div>
                        </div>
                    </CardHeader>

                    <CardContent>
                        <div className="hidden md:block rounded-xl border border-border overflow-hidden">
                            <Table>
                                <TableHeader>
                                    <TableRow>
                                        <TableHead>{t('Staff Member')}</TableHead>
                                        <TableHead className="text-right">{t('Present')}</TableHead>
                                        <TableHead className="text-right">{t('Late')}</TableHead>
                                        <TableHead className="text-right">{t('Leave')}</TableHead>
                                        <TableHead className="text-right">{t('Absent')}</TableHead>
                                        <TableHead className="text-right">{t('Work Hours')}</TableHead>
                                    </TableRow>
                                </TableHeader>
                                <TableBody>
                                    {(report?.rows || []).map((row, idx) => (
                                        <TableRow key={`${row.name}-${idx}`}>
                                            <TableCell className="font-semibold text-foreground">{row.name}</TableCell>
                                            <TableCell className="text-right tabular-nums text-emerald-700 dark:text-emerald-400 font-medium">
                                                {fmtNum(row.present)}
                                            </TableCell>
                                            <TableCell className="text-right tabular-nums text-amber-700 dark:text-amber-400">
                                                {fmtNum(row.late)}
                                            </TableCell>
                                            <TableCell className="text-right tabular-nums text-primary font-medium">
                                                {fmtNum(row.leave)}
                                            </TableCell>
                                            <TableCell className="text-right tabular-nums text-destructive font-medium">
                                                {fmtNum(row.absent)}
                                            </TableCell>
                                            <TableCell className="text-right tabular-nums font-bold">
                                                {toLocaleDigits(row.hours)} {t('hr')}
                                            </TableCell>
                                        </TableRow>
                                    ))}
                                    {(report?.rows || []).length === 0 && (
                                        <TableRow>
                                            <TableCell colSpan={6}>
                                                <div className="py-8 text-center text-sm text-muted-foreground">
                                                    {t('No attendance summary records found for this month.')}
                                                </div>
                                            </TableCell>
                                        </TableRow>
                                    )}
                                </TableBody>
                            </Table>
                        </div>

                        <div className="md:hidden space-y-2.5">
                            {(report?.rows || []).map((row, idx) => (
                                <div key={`${row.name}-${idx}`} className="rounded-xl border border-border bg-card p-3.5 space-y-2">
                                    <div className="flex items-center justify-between gap-2">
                                        <span className="font-semibold text-sm text-foreground">{row.name}</span>
                                        <Badge variant="outline">
                                            {toLocaleDigits(row.hours)} {t('hr')}
                                        </Badge>
                                    </div>
                                    <div className="grid grid-cols-4 gap-2 text-center border-t border-border pt-2 text-xs">
                                        <div>
                                            <div className="text-[10px] text-muted-foreground">{t('Present')}</div>
                                            <div className="font-bold text-emerald-700 dark:text-emerald-400">{fmtNum(row.present)}</div>
                                        </div>
                                        <div>
                                            <div className="text-[10px] text-muted-foreground">{t('Late')}</div>
                                            <div className="font-bold text-amber-700 dark:text-amber-400">{fmtNum(row.late)}</div>
                                        </div>
                                        <div>
                                            <div className="text-[10px] text-muted-foreground">{t('Leave')}</div>
                                            <div className="font-bold text-primary">{fmtNum(row.leave)}</div>
                                        </div>
                                        <div>
                                            <div className="text-[10px] text-muted-foreground">{t('Absent')}</div>
                                            <div className="font-bold text-destructive">{fmtNum(row.absent)}</div>
                                        </div>
                                    </div>
                                </div>
                            ))}
                        </div>
                    </CardContent>
                </Card>
            )}

            {/* TAB 3: SHIFTS */}
            {tab === 'shifts' && (
                <div className="space-y-4">
                    {safeShifts.length === 0 ? (
                        <Alert variant="info">
                            <Clock className="h-4 w-4 shrink-0 text-primary" />
                            <div>
                                <AlertTitle>{t('No shifts defined yet')}</AlertTitle>
                                <AlertDescription>
                                    {t('Create shifts (for example Morning 09:30 - 18:30) and assign staff so lateness is measured accurately.')}
                                </AlertDescription>
                            </div>
                        </Alert>
                    ) : (
                        <div className="grid grid-cols-1 gap-4 md:grid-cols-2 lg:grid-cols-3">
                            {safeShifts.map((s) => (
                                <Card key={s.id} className="flex flex-col justify-between">
                                    <CardHeader className="pb-3">
                                        <div className="flex items-start justify-between gap-2">
                                            <div>
                                                <CardTitle>{s.name}</CardTitle>
                                                <CardDescription className="mt-1 tabular-nums flex items-center gap-1.5">
                                                    <Clock className="h-3.5 w-3.5 text-primary" />
                                                    <span>
                                                        {toLocaleDigits(s.start)} - {toLocaleDigits(s.end)}
                                                    </span>
                                                </CardDescription>
                                            </div>
                                            <Badge variant="outline">
                                                {fmtNum((s.members || []).length)} {t('staff')}
                                            </Badge>
                                        </div>
                                    </CardHeader>

                                    <CardContent className="space-y-3">
                                        <div className="flex flex-wrap gap-1.5 min-h-[28px]">
                                            {(s.members || []).length > 0 ? (
                                                s.members.map((m) => (
                                                    <Badge key={m.id} variant="secondary">
                                                        {m.name}
                                                    </Badge>
                                                ))
                                            ) : (
                                                <span className="text-xs text-muted-foreground">
                                                    {t('No staff assigned to this shift yet.')}
                                                </span>
                                            )}
                                        </div>

                                        {can_manage && (
                                            <div className="flex flex-wrap items-center gap-2 pt-2 border-t border-border">
                                                <Button
                                                    type="button"
                                                    size="sm"
                                                    variant="outline"
                                                    onClick={() => openAssignModal(s)}
                                                >
                                                    <UserPlus className="h-3.5 w-3.5" />
                                                    <span>{t('Assign Staff')}</span>
                                                </Button>
                                                <Button
                                                    type="button"
                                                    size="sm"
                                                    variant="ghost"
                                                    onClick={() => openShiftModal(s)}
                                                >
                                                    <Pencil className="h-3.5 w-3.5" />
                                                    <span>{t('Edit')}</span>
                                                </Button>
                                                <Button
                                                    type="button"
                                                    size="sm"
                                                    variant="ghost"
                                                    className="text-destructive hover:text-destructive ml-auto"
                                                    onClick={() => deleteShift(s.id)}
                                                    aria-label={`${t('Delete')} ${s.name}`}
                                                >
                                                    <Trash2 className="h-3.5 w-3.5" />
                                                </Button>
                                            </div>
                                        )}
                                    </CardContent>
                                </Card>
                            ))}
                        </div>
                    )}
                </div>
            )}

            {/* Leave Application Dialog */}
            <Dialog open={leaveModalOpen} onOpenChange={setLeaveModalOpen}>
                <DialogContent className="sm:max-w-md">
                    <DialogHeader>
                        <DialogTitle>{t('Apply for Leave')}</DialogTitle>
                        <DialogDescription>
                            {t('Select your leave dates and reason for manager approval.')}
                        </DialogDescription>
                    </DialogHeader>

                    <form onSubmit={submitLeave} className="space-y-4">
                        <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                            <div className="space-y-1.5">
                                <Label htmlFor="lv-from">{t('From date')}</Label>
                                <Input
                                    id="lv-from"
                                    type="date"
                                    value={leaveForm.data.from_date}
                                    onChange={(e) => leaveForm.setData('from_date', e.target.value)}
                                    required
                                />
                                {leaveForm.errors.from_date && (
                                    <p className="text-xs text-destructive">{leaveForm.errors.from_date}</p>
                                )}
                            </div>
                            <div className="space-y-1.5">
                                <Label htmlFor="lv-to">{t('To date')}</Label>
                                <Input
                                    id="lv-to"
                                    type="date"
                                    value={leaveForm.data.to_date}
                                    onChange={(e) => leaveForm.setData('to_date', e.target.value)}
                                    required
                                />
                                {leaveForm.errors.to_date && (
                                    <p className="text-xs text-destructive">{leaveForm.errors.to_date}</p>
                                )}
                            </div>
                        </div>

                        <div className="space-y-1.5">
                            <Label htmlFor="lv-reason">{t('Reason')}</Label>
                            <Textarea
                                id="lv-reason"
                                value={leaveForm.data.reason}
                                onChange={(e) => leaveForm.setData('reason', e.target.value)}
                                placeholder={t('Optional short reason...')}
                            />
                            {leaveForm.errors.reason && (
                                <p className="text-xs text-destructive">{leaveForm.errors.reason}</p>
                            )}
                        </div>

                        <DialogFooter>
                            <Button type="button" variant="outline" onClick={() => setLeaveModalOpen(false)}>
                                {t('Cancel')}
                            </Button>
                            <Button type="submit" disabled={leaveForm.processing}>
                                <Calendar className="h-4 w-4" />
                                <span>{leaveForm.processing ? t('Submitting...') : t('Submit Request')}</span>
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>

            {/* Create / Edit Shift Dialog */}
            <Dialog open={shiftModal.open} onOpenChange={(open) => !open && setShiftModal({ open: false, shift: null })}>
                <DialogContent className="sm:max-w-md">
                    <DialogHeader>
                        <DialogTitle>{shiftModal.shift ? t('Edit Shift') : t('Add Shift')}</DialogTitle>
                        <DialogDescription>
                            {t('Define shift start and end hours in 24-hour format.')}
                        </DialogDescription>
                    </DialogHeader>

                    <form onSubmit={submitShift} className="space-y-4">
                        <div className="space-y-1.5">
                            <Label htmlFor="sh-name">{t('Shift Name')}</Label>
                            <Input
                                id="sh-name"
                                value={shiftForm.data.name}
                                onChange={(e) => shiftForm.setData('name', e.target.value)}
                                placeholder={t('e.g. Morning Shift')}
                                required
                            />
                            {shiftForm.errors.name && (
                                <p className="text-xs text-destructive">{shiftForm.errors.name}</p>
                            )}
                        </div>

                        <div className="grid grid-cols-2 gap-3">
                            <div className="space-y-1.5">
                                <Label htmlFor="sh-start">{t('Start Time')}</Label>
                                <Input
                                    id="sh-start"
                                    type="time"
                                    value={shiftForm.data.start_time}
                                    onChange={(e) => shiftForm.setData('start_time', e.target.value)}
                                    required
                                />
                                {shiftForm.errors.start_time && (
                                    <p className="text-xs text-destructive">{shiftForm.errors.start_time}</p>
                                )}
                            </div>
                            <div className="space-y-1.5">
                                <Label htmlFor="sh-end">{t('End Time')}</Label>
                                <Input
                                    id="sh-end"
                                    type="time"
                                    value={shiftForm.data.end_time}
                                    onChange={(e) => shiftForm.setData('end_time', e.target.value)}
                                    required
                                />
                                {shiftForm.errors.end_time && (
                                    <p className="text-xs text-destructive">{shiftForm.errors.end_time}</p>
                                )}
                            </div>
                        </div>

                        <DialogFooter>
                            <Button type="button" variant="outline" onClick={() => setShiftModal({ open: false, shift: null })}>
                                {t('Cancel')}
                            </Button>
                            <Button type="submit" disabled={shiftForm.processing}>
                                {shiftForm.processing ? t('Saving...') : t('Save Shift')}
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>

            {/* Assign Staff to Shift Dialog */}
            <Dialog open={assignModal.open} onOpenChange={(open) => !open && setAssignModal({ open: false, shift: null })}>
                <DialogContent className="sm:max-w-md">
                    <DialogHeader>
                        <DialogTitle>
                            {t('Assign Staff')} {assignModal.shift ? `: ${assignModal.shift.name}` : ''}
                        </DialogTitle>
                        <DialogDescription>
                            {t('Select team members assigned to this shift.')}
                        </DialogDescription>
                    </DialogHeader>

                    <form onSubmit={saveAssignments} className="space-y-4">
                        <div className="max-h-64 overflow-y-auto space-y-2 pr-1">
                            {safeStaff.map((u) => {
                                const checked = selectedMembers.includes(Number(u.id));
                                return (
                                    <label
                                        key={u.id}
                                        className={`flex items-center justify-between gap-3 rounded-lg border px-3 py-2.5 cursor-pointer transition-colors ${
                                            checked ? 'border-primary bg-secondary/40' : 'border-border bg-card hover:bg-muted/40'
                                        }`}
                                    >
                                        <span className="text-sm font-medium text-foreground">{u.name}</span>
                                        <input
                                            type="checkbox"
                                            checked={checked}
                                            onChange={() => toggleMember(Number(u.id))}
                                            className="h-4 w-4 accent-[#411550]"
                                        />
                                    </label>
                                );
                            })}
                            {safeStaff.length === 0 && (
                                <p className="text-xs text-muted-foreground py-4 text-center">
                                    {t('No active staff available.')}
                                </p>
                            )}
                        </div>

                        <DialogFooter>
                            <Button type="button" variant="outline" onClick={() => setAssignModal({ open: false, shift: null })}>
                                {t('Cancel')}
                            </Button>
                            <Button type="submit">{t('Save Assignments')}</Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>
        </HrmShell>
    );
}
