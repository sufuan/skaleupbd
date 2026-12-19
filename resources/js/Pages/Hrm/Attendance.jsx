import { Head, Link, router, useForm } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import {
    Calendar,
    CheckCircle2,
    Clock,
    Coffee,
    Download,
    Edit3,
    LogIn,
    LogOut,
    Plus,
    Trash2,
    Users,
} from 'lucide-react';
import { confirmDialog } from '@/lib/confirm';
import AppLayout from '@/Layouts/AppLayout';
import { LeaveCards, StaffAvatar, TodayTable } from './parts';
import { t } from '@/lib/i18n';
import { summarizeAttendanceToday } from '@/lib/step10Modules';

function hoursLabel(minutes) {
    if (!minutes) return '—';
    const h = Math.floor(minutes / 60);
    const m = minutes % 60;
    return m ? t(':h hours :m minutes', { h, m }) : t(':h hours', { h });
}

function DayCard({ my, canCheckin }) {
    const [localState, setLocalState] = useState(my);
    const rec = localState;

    const handleAction = (url, nextPatch) => {
        if (nextPatch) setLocalState(nextPatch);
        router.post(url, {}, { preserveScroll: true });
    };

    const nowTime = () =>
        new Date().toLocaleTimeString('en-US', { hour: '2-digit', minute: '2-digit' });

    return (
        <div className="sn-card hrm-day-card">
            <div className="hrm-card-head">
                <div>
                    <h4>{t('My day today')}</h4>
                    <p>{t('Check in when your shift starts, log breaks, and check out when done.')}</p>
                </div>
                {rec && !rec.check_out && (
                    <span className={`hrm-chip ${rec.on_break ? 'amber' : 'green'}`}>
                        {rec.on_break ? t('On break') : t('On duty')}
                    </span>
                )}
                {rec && rec.check_out && (
                    <span className="hrm-chip green">
                        <CheckCircle2 size={12} strokeWidth={2.2} /> {t("Today's work is done")}
                    </span>
                )}
            </div>

            {!rec && (
                <div className="hrm-day-empty">
                    {canCheckin ? (
                        <>
                            <p>{t('Not checked in yet today.')}</p>
                            <button
                                type="button"
                                className="sn-btn sn-btn-primary"
                                onClick={() =>
                                    handleAction('/hrm/attendance/check-in', {
                                        check_in: nowTime(),
                                        check_out: null,
                                        break_minutes: 0,
                                        on_break: false,
                                        work_minutes: 0,
                                        status: 'present',
                                    })
                                }
                            >
                                <LogIn size={15} strokeWidth={2} /> {t('Check in')}
                            </button>
                        </>
                    ) : (
                        <p>{t('Admin logins are not counted in attendance.')}</p>
                    )}
                </div>
            )}

            {rec && (
                <div className="hrm-day-body">
                    <div className="hrm-day-nums">
                        <div className="hrm-day-metric">
                            <span>{t('Check-in')}</span>
                            <b className="sn-mono">{rec.check_in || '—'}</b>
                        </div>
                        <div className="hrm-day-metric">
                            <span>{t('Check-out')}</span>
                            <b className="sn-mono">{rec.check_out || '—'}</b>
                        </div>
                        <div className="hrm-day-metric">
                            <span>{t('Break')}</span>
                            <b className="sn-mono">{rec.break_minutes ? t(':n minutes', { n: rec.break_minutes }) : '—'}</b>
                        </div>
                        <div className="hrm-day-metric">
                            <span>{t('Work time')}</span>
                            <b className="sn-mono">{hoursLabel(rec.work_minutes)}</b>
                        </div>
                    </div>
                    {!rec.check_out && (
                        <div className="hrm-day-actions">
                            <button
                                type="button"
                                className="sn-btn"
                                onClick={() =>
                                    handleAction('/hrm/attendance/break', {
                                        ...rec,
                                        on_break: !rec.on_break,
                                        break_minutes: (rec.break_minutes || 0) + (rec.on_break ? 10 : 0),
                                    })
                                }
                            >
                                <Coffee size={15} strokeWidth={1.9} />
                                {rec.on_break ? t('End break') : t('Take a break')}
                            </button>
                            <button
                                type="button"
                                className="sn-btn sn-btn-primary"
                                onClick={() =>
                                    handleAction('/hrm/attendance/check-out', {
                                        ...rec,
                                        on_break: false,
                                        check_out: nowTime(),
                                    })
                                }
                            >
                                <LogOut size={15} strokeWidth={2} /> {t('Check out')}
                            </button>
                        </div>
                    )}
                </div>
            )}
        </div>
    );
}

function LeaveApply({ myLeaves = [] }) {
    const form = useForm({ from_date: '', to_date: '', reason: '' });
    const [submittedMsg, setSubmittedMsg] = useState('');

    const statusChip = (s) =>
        s === 'approved' ? (
            <span className="hrm-chip green">{t('Approved')}</span>
        ) : s === 'rejected' ? (
            <span className="hrm-chip red">{t('Rejected')}</span>
        ) : (
            <span className="hrm-chip amber">{t('Waiting')}</span>
        );

    return (
        <div className="sn-card hrm-section-card">
            <div className="hrm-card-head">
                <div>
                    <h4>{t('Leave application')}</h4>
                    <p>{t('Submit leave dates so your manager can approve before payroll is calculated.')}</p>
                </div>
            </div>
            <form
                className="hrm-leave-form"
                onSubmit={(e) => {
                    e.preventDefault();
                    form.post('/hrm/leaves', {
                        preserveScroll: true,
                        onSuccess: () => {
                            form.reset();
                            setSubmittedMsg(t('Leave application sent.'));
                        },
                    });
                }}
            >
                <div className="hrm-fld">
                    <label>{t('From when')}</label>
                    <input
                        className="sn-input"
                        type="date"
                        value={form.data.from_date}
                        onChange={(e) => form.setData('from_date', e.target.value)}
                        required
                    />
                </div>
                <div className="hrm-fld">
                    <label>{t('Until when')}</label>
                    <input
                        className="sn-input"
                        type="date"
                        value={form.data.to_date}
                        onChange={(e) => form.setData('to_date', e.target.value)}
                        required
                    />
                </div>
                <div className="hrm-fld hrm-fld-grow">
                    <label>{t('Reason')}</label>
                    <input
                        className="sn-input"
                        value={form.data.reason}
                        onChange={(e) => form.setData('reason', e.target.value)}
                        placeholder={t('e.g. Family work')}
                    />
                </div>
                <button className="sn-btn sn-btn-primary" type="submit" disabled={form.processing}>
                    {t('Send application')}
                </button>
            </form>
            {submittedMsg && <div className="hrm-inline-ok">{submittedMsg}</div>}

            {myLeaves.length > 0 && (
                <div className="hrm-subtbl-wrap">
                    <table className="sn-table hrm-table">
                        <thead>
                            <tr>
                                <th>{t('Date')}</th>
                                <th className="num">{t('Days')}</th>
                                <th>{t('Reason')}</th>
                                <th>{t('Status')}</th>
                            </tr>
                        </thead>
                        <tbody>
                            {myLeaves.map((l) => (
                                <tr key={l.id}>
                                    <td className="sn-mono">{l.from} – {l.to}</td>
                                    <td className="num sn-mono">{l.days}</td>
                                    <td>{l.reason || '—'}</td>
                                    <td>{statusChip(l.status)}</td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            )}
        </div>
    );
}

function ReportTab({ report }) {
    const [month, setMonth] = useState(report.month || '');
    const rows = report.rows || [];
    const workingDays = Number(report.working_days) || 0;

    return (
        <div className="sn-card hrm-section-card">
            <div className="hrm-card-head">
                <div>
                    <h4>{t('Monthly Report')}</h4>
                    <p>
                        {t('This month had :days working days (excluding weekly offs and holidays).', {
                            days: workingDays,
                        })}
                    </p>
                </div>
                <div className="hrm-report-bar">
                    <input
                        className="sn-input"
                        type="month"
                        value={month}
                        onChange={(e) => setMonth(e.target.value)}
                        aria-label={t('Month')}
                    />
                    <button
                        type="button"
                        className="sn-btn sn-btn-primary"
                        onClick={() => router.get('/hrm/attendance', { tab: 'report', month }, { preserveState: true })}
                    >
                        {t('View')}
                    </button>
                    <a
                        className="sn-btn"
                        href={`/hrm/attendance/export?month=${report.month}`}
                        style={{ textDecoration: 'none' }}
                    >
                        <Download size={14} strokeWidth={2} /> {t('Download CSV')}
                    </a>
                </div>
            </div>

            <div className="hrm-tbl-desktop">
                <table className="sn-table hrm-table">
                    <thead>
                        <tr>
                            <th>{t('Name')}</th>
                            <th className="num">{t('Came in')}</th>
                            <th className="num">{t('Late')}</th>
                            <th className="num">{t('Leave')}</th>
                            <th className="num">{t('Absent')}</th>
                            <th>{t('Attendance rate')}</th>
                            <th className="num">{t('Total work hours')}</th>
                        </tr>
                    </thead>
                    <tbody>
                        {rows.map((r) => {
                            const pct = workingDays > 0 ? Math.min(100, Math.round((Number(r.present) / workingDays) * 100)) : 0;
                            return (
                                <tr key={r.name}>
                                    <td>
                                        <div className="hrm-person-cell">
                                            <StaffAvatar name={r.name} size={30} />
                                            <span className="hrm-person-name">{r.name}</span>
                                        </div>
                                    </td>
                                    <td className="num sn-mono" style={{ fontWeight: 600 }}>{r.present}</td>
                                    <td className="num sn-mono">{r.late}</td>
                                    <td className="num sn-mono">{r.leave}</td>
                                    <td className="num sn-mono" style={{ color: Number(r.absent) > 0 ? 'var(--bad)' : undefined }}>{r.absent}</td>
                                    <td>
                                        <div className="hrm-rate-bar">
                                            <span className="hrm-rate-track">
                                                <i style={{ width: `${pct}%`, background: pct >= 85 ? 'var(--ok)' : pct >= 70 ? 'var(--warn)' : 'var(--bad)' }} />
                                            </span>
                                            <b className="sn-mono">{pct}%</b>
                                        </div>
                                    </td>
                                    <td className="num sn-mono">{r.hours}</td>
                                </tr>
                            );
                        })}
                        {rows.length === 0 && (
                            <tr>
                                <td colSpan={7} className="hrm-empty-cell">{t('No attendance records for this month.')}</td>
                            </tr>
                        )}
                    </tbody>
                </table>
            </div>

            <div className="hrm-mob-list">
                {rows.map((r) => {
                    const pct = workingDays > 0 ? Math.min(100, Math.round((Number(r.present) / workingDays) * 100)) : 0;
                    return (
                        <div key={r.name} className="hrm-mob-card">
                            <div className="hrm-mob-top">
                                <div className="hrm-person-cell">
                                    <StaffAvatar name={r.name} size={32} />
                                    <div className="hrm-person-name">{r.name}</div>
                                </div>
                                <span className={`hrm-chip ${pct >= 85 ? 'green' : pct >= 70 ? 'amber' : 'red'}`}>{pct}%</span>
                            </div>
                            <div className="hrm-mob-grid">
                                <div><span>{t('Came in')}</span><b className="sn-mono">{r.present}</b></div>
                                <div><span>{t('Late')}</span><b className="sn-mono">{r.late}</b></div>
                                <div><span>{t('Leave')}</span><b className="sn-mono">{r.leave}</b></div>
                                <div><span>{t('Absent')}</span><b className="sn-mono">{r.absent}</b></div>
                            </div>
                            <div className="hrm-mob-foot">
                                <Clock size={12} /> <span>{t('Total work hours')}: <b className="sn-mono">{r.hours}</b></span>
                            </div>
                        </div>
                    );
                })}
            </div>
        </div>
    );
}

function ShiftCard({ shift, staffOptions, canManage }) {
    const [editing, setEditing] = useState(false);
    const [assigning, setAssigning] = useState(false);
    const form = useForm({ name: shift.name, start_time: shift.start, end_time: shift.end });
    const assign = useForm({ member_ids: (shift.members || []).map((m) => m.id) });

    const toggleMember = (id) => {
        const ids = assign.data.member_ids.includes(id)
            ? assign.data.member_ids.filter((x) => x !== id)
            : [...assign.data.member_ids, id];
        assign.setData('member_ids', ids);
    };

    const del = async () => {
        if (await confirmDialog(t('Delete this Shift?'))) {
            router.delete(`/hrm/shifts/${shift.id}`, { preserveScroll: true });
        }
    };

    return (
        <div className="sn-card hrm-dept-card">
            <div className="hrm-dept-head">
                <div className="hrm-dept-title-wrap">
                    <span className="hrm-dept-ic"><Clock size={16} strokeWidth={1.9} /></span>
                    <div>
                        <h4>{shift.name}</h4>
                        <div className="hrm-dept-meta sn-mono">
                            <span>{shift.start} – {shift.end}</span>
                            <span>·</span>
                            <span>{t(':count staff', { count: (shift.members || []).length })}</span>
                        </div>
                    </div>
                </div>
                {canManage && (
                    <div className="hrm-row-actions">
                        <button type="button" className="sn-btn sn-btn-sm" onClick={() => setAssigning(!assigning)}>
                            <Users size={13} /> {t('Set staff')}
                        </button>
                        <button type="button" className="sn-btn sn-btn-sm" onClick={() => setEditing(!editing)}>
                            <Edit3 size={13} /> {t('Edit')}
                        </button>
                        <button type="button" className="sn-btn sn-btn-sm hrm-btn-bad" onClick={del}>
                            <Trash2 size={13} /> {t('Delete')}
                        </button>
                    </div>
                )}
            </div>

            <div className="hrm-member-chips">
                {(shift.members || []).map((m) => (
                    <span key={m.id} className="hrm-member-pill">
                        <StaffAvatar name={m.name} size={22} />
                        <span>{m.name}</span>
                    </span>
                ))}
                {(!shift.members || shift.members.length === 0) && (
                    <span className="hrm-muted" style={{ fontSize: 13 }}>{t('No one in this Shift yet')}</span>
                )}
            </div>

            {editing && (
                <form
                    className="hrm-inline-form"
                    onSubmit={(e) => {
                        e.preventDefault();
                        form.patch(`/hrm/shifts/${shift.id}`, {
                            preserveScroll: true,
                            onSuccess: () => setEditing(false),
                        });
                    }}
                >
                    <div className="hrm-form-grid three">
                        <div className="hrm-fld">
                            <label>{t('Shift name')}</label>
                            <input className="sn-input" value={form.data.name} onChange={(e) => form.setData('name', e.target.value)} required />
                        </div>
                        <div className="hrm-fld">
                            <label>{t('Start')}</label>
                            <input className="sn-input" type="time" value={form.data.start_time} onChange={(e) => form.setData('start_time', e.target.value)} required />
                        </div>
                        <div className="hrm-fld">
                            <label>{t('End')}</label>
                            <input className="sn-input" type="time" value={form.data.end_time} onChange={(e) => form.setData('end_time', e.target.value)} required />
                        </div>
                    </div>
                    <div className="hrm-form-actions">
                        <button type="button" className="sn-btn sn-btn-sm" onClick={() => setEditing(false)}>{t('Cancel')}</button>
                        <button className="sn-btn sn-btn-primary sn-btn-sm" type="submit" disabled={form.processing}>{t('Save')}</button>
                    </div>
                </form>
            )}

            {assigning && (
                <form
                    className="hrm-inline-form"
                    onSubmit={(e) => {
                        e.preventDefault();
                        assign.post(`/hrm/shifts/${shift.id}/assign`, {
                            preserveScroll: true,
                            onSuccess: () => setAssigning(false),
                        });
                    }}
                >
                    <div className="hrm-member-picker">
                        {staffOptions.map((s) => {
                            const on = assign.data.member_ids.includes(s.id);
                            return (
                                <label key={s.id} className={`hrm-member-opt${on ? ' on' : ''}`}>
                                    <input type="checkbox" checked={on} onChange={() => toggleMember(s.id)} />
                                    <StaffAvatar name={s.name} size={24} />
                                    <span>{s.name}</span>
                                </label>
                            );
                        })}
                    </div>
                    <p className="hrm-note">
                        {t('One staff member stays in one Shift only - bringing them here from another Shift moves them out of there.')}
                    </p>
                    <div className="hrm-form-actions">
                        <button type="button" className="sn-btn sn-btn-sm" onClick={() => setAssigning(false)}>{t('Cancel')}</button>
                        <button className="sn-btn sn-btn-primary sn-btn-sm" type="submit" disabled={assign.processing}>{t('Save')}</button>
                    </div>
                </form>
            )}
        </div>
    );
}

function ShiftsTab({ shifts = [], staffOptions = [], canManage = false }) {
    const form = useForm({ name: '', start_time: '09:00', end_time: '18:00' });
    return (
        <div className="hrm-shifts-stack">
            <div className="hrm-dept-grid">
                {shifts.map((s) => (
                    <ShiftCard key={s.id} shift={s} staffOptions={staffOptions} canManage={canManage} />
                ))}
            </div>
            {canManage && (
                <div className="sn-card hrm-section-card">
                    <div className="hrm-card-head">
                        <div>
                            <h4>{t('New Shift')}</h4>
                            <p>{t('Set start and end times so lateness is calculated automatically.')}</p>
                        </div>
                    </div>
                    <form
                        className="hrm-leave-form"
                        onSubmit={(e) => {
                            e.preventDefault();
                            form.post('/hrm/shifts', { preserveScroll: true, onSuccess: () => form.reset() });
                        }}
                    >
                        <div className="hrm-fld hrm-fld-grow">
                            <label>{t('Shift name')}</label>
                            <input
                                className="sn-input"
                                value={form.data.name}
                                onChange={(e) => form.setData('name', e.target.value)}
                                placeholder={t('e.g. Night Shift')}
                                required
                            />
                        </div>
                        <div className="hrm-fld">
                            <label>{t('Start')}</label>
                            <input
                                className="sn-input"
                                type="time"
                                value={form.data.start_time}
                                onChange={(e) => form.setData('start_time', e.target.value)}
                                required
                            />
                        </div>
                        <div className="hrm-fld">
                            <label>{t('End')}</label>
                            <input
                                className="sn-input"
                                type="time"
                                value={form.data.end_time}
                                onChange={(e) => form.setData('end_time', e.target.value)}
                                required
                            />
                        </div>
                        <button className="sn-btn sn-btn-primary" type="submit" disabled={form.processing}>
                            <Plus size={15} /> {t('Add Shift')}
                        </button>
                    </form>
                </div>
            )}
        </div>
    );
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
    const [activeTab, setActiveTab] = useState(tab || 'today');
    useEffect(() => {
        if (tab) setActiveTab(tab);
    }, [tab]);
    const summary = summarizeAttendanceToday(today);

    const switchTab = (nextTab) => {
        setActiveTab(nextTab);
    };

    return (
        <AppLayout title={t('Attendance')}>
            <Head title={t('Attendance')} />
            <div className="sn-page hrm-page">
                <div className="sn-page-head">
                    <div>
                        <h1 className="sn-page-title">{t('Attendance')}</h1>
                        <p className="sn-page-sub">
                            {t("The daily coming-and-going account. Lateness is counted from your own Shift's time.")}
                        </p>
                    </div>
                </div>

                <div className="hrm-info-strip">
                    <Calendar size={15} strokeWidth={2} />
                    <span>
                        {t('Staff check in and check out themselves from their own login. This page only shows the record - you cannot check in for someone else here.')}
                    </span>
                </div>

                <div className="hrm-tabs" role="tablist">
                    <Link
                        href="/hrm/attendance?tab=today"
                        className={`hrm-tab${activeTab === 'today' ? ' act' : ''}`}
                        onClick={() => switchTab('today')}
                    >
                        {t("Today's attendance")}
                        <span className="hrm-tab-count sn-mono">{summary.present}/{summary.total}</span>
                    </Link>
                    <Link
                        href="/hrm/attendance?tab=report"
                        className={`hrm-tab${activeTab === 'report' ? ' act' : ''}`}
                        onClick={() => switchTab('report')}
                    >
                        {t('Monthly Report')}
                    </Link>
                    <Link
                        href="/hrm/attendance?tab=shifts"
                        className={`hrm-tab${activeTab === 'shifts' ? ' act' : ''}`}
                        onClick={() => switchTab('shifts')}
                    >
                        {t('Shifts')}
                        <span className="hrm-tab-count sn-mono">{shifts.length}</span>
                    </Link>
                </div>

                {activeTab === 'today' && (
                    <div className="hrm-stack">
                        <DayCard my={my_record} canCheckin={can_checkin} />
                        <LeaveCards leaves={pending_leaves} canManage={can_manage} />
                        <div className="sn-card hrm-section-card">
                            <div className="hrm-card-head">
                                <div>
                                    <h4>{t('Everyone today')}</h4>
                                    <p>
                                        {t('Present :p · Late :l · Leave :lv · Absent :a', {
                                            p: summary.present,
                                            l: summary.late,
                                            lv: summary.leave,
                                            a: summary.absent,
                                        })}
                                    </p>
                                </div>
                            </div>
                            <TodayTable rows={today} canManage={can_manage} />
                        </div>
                        <LeaveApply myLeaves={my_leaves} />
                    </div>
                )}

                {activeTab === 'report' && report && <ReportTab report={report} />}
                {activeTab === 'shifts' && shifts && (
                    <ShiftsTab shifts={shifts} staffOptions={staff_options} canManage={can_manage} />
                )}
            </div>
        </AppLayout>
    );
}
