import { useEffect, useRef } from 'react';
import { Head, Link, usePage } from '@inertiajs/react';
import {
    Building2,
    CalendarCheck,
    LayoutDashboard,
    Settings as SettingsIcon,
    Users,
    Wallet,
} from 'lucide-react';
import AppLayout from '@/Layouts/AppLayout';
import '@/../css/finance-ui.css';
import { Button } from '@/Components/shadcn/button';
import { cn } from '@/lib/cn';
import { t } from '@/lib/i18n';

export default function HrmShell({
    title = 'Team & HR',
    subtitle = '',
    active = 'overview',
    actions = null,
    children,
}) {
    const page = usePage();
    const payrollEnabled = !!page.props?.auth?.payroll_enabled || active === 'payroll';
    const activeRef = useRef(null);

    const tabs = [
        { key: 'overview', label: 'Team Overview', href: '/hrm', Icon: LayoutDashboard },
        { key: 'attendance', label: 'Attendance & Shifts', href: '/hrm/attendance', Icon: CalendarCheck },
        { key: 'departments', label: 'Departments & SOPs', href: '/hrm/departments', Icon: Building2 },
        ...(payrollEnabled
            ? [{ key: 'payroll', label: 'Payroll', href: '/hrm/payroll', Icon: Wallet }]
            : []),
        { key: 'settings', label: 'HR Settings', href: '/hrm/settings', Icon: SettingsIcon },
    ];

    useEffect(() => {
        if (activeRef.current && typeof activeRef.current.scrollIntoView === 'function') {
            activeRef.current.scrollIntoView({ behavior: 'smooth', inline: 'center', block: 'nearest' });
        }
    }, [active]);

    return (
        <AppLayout>
            <Head title={t(title)} />

            <div className="fin-ui w-full space-y-5">
                {/* Unified Header + Sub-nav Card */}
                <div className="rounded-2xl border border-border bg-card p-4 sm:p-5 shadow-sm space-y-4">
                    <div className="flex flex-col gap-3 lg:flex-row lg:items-center lg:justify-between">
                        <div className="min-w-0">
                            <h1 className="text-xl sm:text-2xl font-bold tracking-tight text-foreground">
                                {t(title)}
                            </h1>
                            {subtitle ? (
                                <p className="mt-1 text-sm text-muted-foreground leading-relaxed">
                                    {t(subtitle)}
                                </p>
                            ) : null}
                        </div>

                        <div className="flex flex-wrap items-center gap-2 shrink-0">
                            {actions}
                            <Button asChild variant="outline" size="sm">
                                <Link href="/settings/staff">
                                    <Users className="h-3.5 w-3.5" />
                                    <span>{t('Staff & Roles')}</span>
                                </Link>
                            </Button>
                        </div>
                    </div>

                    <nav
                        className="flex items-center gap-1.5 overflow-x-auto pb-0.5 -mx-1 px-1"
                        aria-label={t('HR navigation')}
                    >
                        {tabs.map((tab) => {
                            const Icon = tab.Icon;
                            const isActive = active === tab.key;
                            return (
                                <Link
                                    key={tab.key}
                                    ref={isActive ? activeRef : null}
                                    href={tab.href}
                                    className={cn(
                                        'inline-flex items-center gap-1.5 whitespace-nowrap rounded-lg px-3 py-2 text-xs sm:text-sm font-medium transition-colors shrink-0',
                                        isActive
                                            ? 'bg-primary text-primary-foreground shadow-sm'
                                            : 'text-muted-foreground hover:bg-muted hover:text-foreground',
                                    )}
                                >
                                    <Icon className="h-4 w-4 shrink-0" />
                                    <span>{t(tab.label)}</span>
                                </Link>
                            );
                        })}
                    </nav>
                </div>

                {children}
            </div>
        </AppLayout>
    );
}
