import { Head, Link } from '@inertiajs/react';
import {
    Banknote,
    Building2,
    CalendarOff,
    ClockAlert,
    Settings,
    UserCheck,
    Users,
} from 'lucide-react';
import AppLayout from '@/Layouts/AppLayout';
import { LeaveCards, TodayTable } from './parts';
import { t } from '@/lib/i18n';
import { summarizeAttendanceToday } from '@/lib/step10Modules';

export default function Dashboard({ stats = {}, today = [], pending_leaves = [], can_manage = false }) {
    const computed = summarizeAttendanceToday(today);
    const total = stats.total ?? computed.total;
    const present = stats.present ?? computed.present;
    const leave = stats.leave ?? computed.leave;
    const late = stats.late ?? computed.late;
    const absent = Math.max(0, total - present - leave);
    const attendancePct = total > 0 ? Math.round((present / total) * 100) : 0;

    return (
        <AppLayout title={t('HR Dashboard')}>
            <Head title={t('HR Dashboard')} />
            <div className="sn-page hrm-page">
                <div className="sn-page-head">
                    <div>
                        <h1 className="sn-page-title">{t('HR Dashboard')}</h1>
                        <p className="sn-page-sub">{t('Who came today, who is on leave - the whole team picture on one screen.')}</p>
                    </div>
                    <div className="hrm-head-actions">
                        <Link href="/hrm/attendance" className="sn-btn sn-btn-primary">
                            <UserCheck size={15} strokeWidth={2} /> {t('Attendance')}
                        </Link>
                        <Link href="/hrm/payroll" className="sn-btn">
                            <Banknote size={15} strokeWidth={1.8} /> {t('Payroll')}
                        </Link>
                        <Link href="/hrm/departments" className="sn-btn">
                            <Building2 size={15} strokeWidth={1.8} /> {t('Departments')}
                        </Link>
                        {can_manage && (
                            <Link href="/hrm/settings" className="sn-btn">
                                <Settings size={15} strokeWidth={1.8} /> {t('Settings')}
                            </Link>
                        )}
                    </div>
                </div>

                <div className="hrm-kpi-grid">
                    <div className="sn-card hrm-kpi">
                        <div className="hrm-kpi-top">
                            <span className="hrm-kpi-lbl">{t('Total staff')}</span>
                            <span className="hrm-kpi-ic violet"><Users size={16} strokeWidth={2} /></span>
                        </div>
                        <div className="hrm-kpi-val sn-mono">{total}</div>
                        <div className="hrm-kpi-sub">{t('Active team members')}</div>
                    </div>

                    <div className="sn-card hrm-kpi">
                        <div className="hrm-kpi-top">
                            <span className="hrm-kpi-lbl">{t('Came today')}</span>
                            <span className="hrm-kpi-ic green"><UserCheck size={16} strokeWidth={2} /></span>
                        </div>
                        <div className="hrm-kpi-val green sn-mono">{present}</div>
                        <div className="hrm-kpi-sub">
                            {total > 0 ? t(':pct% of team checked in', { pct: attendancePct }) : t('No staff checked in')}
                        </div>
                    </div>

                    <div className="sn-card hrm-kpi">
                        <div className="hrm-kpi-top">
                            <span className="hrm-kpi-lbl">{t('On leave today')}</span>
                            <span className="hrm-kpi-ic blue"><CalendarOff size={16} strokeWidth={2} /></span>
                        </div>
                        <div className="hrm-kpi-val sn-mono">{leave}</div>
                        <div className="hrm-kpi-sub">
                            {absent > 0 ? t(':count absent without leave', { count: absent }) : t('Approved leave')}
                        </div>
                    </div>

                    <div className="sn-card hrm-kpi">
                        <div className="hrm-kpi-top">
                            <span className="hrm-kpi-lbl">{t('Came late')}</span>
                            <span className="hrm-kpi-ic red"><ClockAlert size={16} strokeWidth={2} /></span>
                        </div>
                        <div className="hrm-kpi-val red sn-mono">{late}</div>
                        <div className="hrm-kpi-sub">{t('Past shift grace window')}</div>
                    </div>
                </div>

                <LeaveCards leaves={pending_leaves} canManage={can_manage} />

                <div className="sn-card hrm-section-card">
                    <div className="hrm-card-head">
                        <div>
                            <h4>{t("Today's attendance")}</h4>
                            <p>
                                {can_manage
                                    ? t('Tap any employee avatar to upload a staff photo. Initials appear automatically when no photo is set.')
                                    : t('Live check-in and shift status for today.')}
                            </p>
                        </div>
                    </div>
                    <TodayTable rows={today} canManage={can_manage} showMeta />
                </div>
            </div>
        </AppLayout>
    );
}
