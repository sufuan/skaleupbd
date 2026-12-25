import { router, useForm } from '@inertiajs/react';
import { CalendarPlus, Info, Save, Settings2, Trash2, Wallet } from 'lucide-react';
import { Alert, AlertDescription, AlertTitle } from '@/Components/shadcn/alert';
import { Badge } from '@/Components/shadcn/badge';
import { Button } from '@/Components/shadcn/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/Components/shadcn/card';
import { Input } from '@/Components/shadcn/input';
import { Label } from '@/Components/shadcn/label';
import { t } from '@/lib/i18n';
import { toLocaleDigits } from '@/lib/money';
import HrmShell from './HrmShell';

const WEEK_DAYS = [
    'Friday',
    'Saturday',
    'Sunday',
    'Monday',
    'Tuesday',
    'Wednesday',
    'Thursday',
];

function ToggleCard({ id, label, description, checked, onChange, disabled, accent = false }) {
    return (
        <label
            htmlFor={id}
            className={`flex items-start justify-between gap-3 rounded-xl border p-3.5 transition-colors ${
                accent && checked
                    ? 'border-primary/40 bg-secondary/40'
                    : 'border-border bg-card'
            } ${disabled ? 'opacity-70 cursor-not-allowed' : 'cursor-pointer hover:border-primary/30'}`}
        >
            <div className="space-y-0.5">
                <div className="text-sm font-semibold text-foreground">{label}</div>
                <div className="text-xs text-muted-foreground leading-relaxed">{description}</div>
            </div>
            <input
                id={id}
                type="checkbox"
                checked={!!checked}
                disabled={disabled}
                onChange={(e) => onChange(e.target.checked)}
                className="mt-1 h-4 w-4 accent-[#411550] cursor-pointer"
            />
        </label>
    );
}

export default function Settings({
    settings = {
        late_grace: 15,
        max_break: 60,
        weekly_off: 'Friday',
        require_checkin: false,
        auto_checkout: true,
        payroll_enabled: false,
    },
    holidays = [],
    can_manage = false,
}) {
    const safeHolidays = Array.isArray(holidays) ? holidays : [];

    const settingsForm = useForm({
        late_grace: settings.late_grace ?? 15,
        max_break: settings.max_break ?? 60,
        weekly_off: settings.weekly_off ?? 'Friday',
        require_checkin: !!settings.require_checkin,
        auto_checkout: settings.auto_checkout !== undefined ? !!settings.auto_checkout : true,
        payroll_enabled: !!settings.payroll_enabled,
    });

    const holidayForm = useForm({
        date: '',
        name: '',
    });

    const saveSettings = (e) => {
        e.preventDefault();
        if (!can_manage) return;
        settingsForm.post('/hrm/settings', { preserveScroll: true });
    };

    const addHoliday = (e) => {
        e.preventDefault();
        if (!can_manage) return;
        holidayForm.post('/hrm/holidays', {
            preserveScroll: true,
            onSuccess: () => holidayForm.reset('date', 'name'),
        });
    };

    const deleteHoliday = (id) => {
        if (!can_manage) return;
        router.delete(`/hrm/holidays/${id}`, { preserveScroll: true });
    };

    return (
        <HrmShell
            title="HR Settings"
            subtitle="Set attendance grace rules, break limits, weekly holiday, payroll activation, and public holidays."
            active="settings"
        >
            {!can_manage && (
                <Alert variant="info">
                    <Info className="h-4 w-4 shrink-0 text-primary" />
                    <div>
                        <AlertTitle>{t('Read-only view')}</AlertTitle>
                        <AlertDescription>
                            {t('Only the shop owner or admin can update HR policies and holidays.')}
                        </AlertDescription>
                    </div>
                </Alert>
            )}

            <div className="grid grid-cols-1 gap-5 xl:grid-cols-12 items-start">
                {/* Attendance & Payroll Rules */}
                <Card className="xl:col-span-7">
                    <CardHeader>
                        <div className="flex items-start justify-between gap-3">
                            <div>
                                <CardTitle>{t('Attendance & Payroll Rules')}</CardTitle>
                                <CardDescription className="mt-1">
                                    {t('Changes take effect immediately across all staff shifts and attendance logs.')}
                                </CardDescription>
                            </div>
                            <Settings2 className="h-5 w-5 text-primary shrink-0" />
                        </div>
                    </CardHeader>

                    <CardContent>
                        <form onSubmit={saveSettings} className="space-y-4">
                            <div className="grid grid-cols-1 gap-4 sm:grid-cols-3">
                                <div className="space-y-1.5">
                                    <Label htmlFor="hr-late-grace">{t('Late grace (minutes)')}</Label>
                                    <Input
                                        id="hr-late-grace"
                                        type="number"
                                        min="0"
                                        max="120"
                                        disabled={!can_manage}
                                        value={settingsForm.data.late_grace}
                                        onChange={(e) => settingsForm.setData('late_grace', Number(e.target.value))}
                                    />
                                    {settingsForm.errors.late_grace && (
                                        <p className="text-xs text-destructive">{settingsForm.errors.late_grace}</p>
                                    )}
                                </div>

                                <div className="space-y-1.5">
                                    <Label htmlFor="hr-max-break">{t('Max break (minutes)')}</Label>
                                    <Input
                                        id="hr-max-break"
                                        type="number"
                                        min="0"
                                        max="480"
                                        disabled={!can_manage}
                                        value={settingsForm.data.max_break}
                                        onChange={(e) => settingsForm.setData('max_break', Number(e.target.value))}
                                    />
                                    {settingsForm.errors.max_break && (
                                        <p className="text-xs text-destructive">{settingsForm.errors.max_break}</p>
                                    )}
                                </div>

                                <div className="space-y-1.5">
                                    <Label htmlFor="hr-weekly-off">{t('Weekly off day')}</Label>
                                    <select
                                        id="hr-weekly-off"
                                        disabled={!can_manage}
                                        value={settingsForm.data.weekly_off}
                                        onChange={(e) => settingsForm.setData('weekly_off', e.target.value)}
                                        className="flex h-10 w-full rounded-lg border border-input bg-card px-3 py-2 text-sm text-foreground shadow-sm focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring disabled:opacity-50"
                                    >
                                        {WEEK_DAYS.map((day) => (
                                            <option key={day} value={day}>
                                                {t(day)}
                                            </option>
                                        ))}
                                    </select>
                                    {settingsForm.errors.weekly_off && (
                                        <p className="text-xs text-destructive">{settingsForm.errors.weekly_off}</p>
                                    )}
                                </div>
                            </div>

                            <div className="space-y-2.5 pt-1">
                                <ToggleCard
                                    id="hr-req-checkin"
                                    label={t('Require check-in before shift starts')}
                                    description={t('Prompt staff to check in when they open the Attendance tab.')}
                                    checked={settingsForm.data.require_checkin}
                                    disabled={!can_manage}
                                    onChange={(val) => settingsForm.setData('require_checkin', val)}
                                />

                                <ToggleCard
                                    id="hr-auto-checkout"
                                    label={t('Auto check-out at end of day')}
                                    description={t('Automatically close open check-ins at midnight Dhaka time.')}
                                    checked={settingsForm.data.auto_checkout}
                                    disabled={!can_manage}
                                    onChange={(val) => settingsForm.setData('auto_checkout', val)}
                                />

                                <ToggleCard
                                    id="hr-payroll-enabled"
                                    accent
                                    label={t('Enable Payroll & Salary Sheet')}
                                    description={t('Unlock the Payroll tab to calculate monthly salary runs, print payslips, and post salary expenses to Finance.')}
                                    checked={settingsForm.data.payroll_enabled}
                                    disabled={!can_manage}
                                    onChange={(val) => settingsForm.setData('payroll_enabled', val)}
                                />
                            </div>

                            {can_manage && (
                                <div className="flex items-center justify-between gap-3 pt-2 border-t border-border">
                                    <div className="flex items-center gap-1.5 text-xs text-muted-foreground">
                                        <Wallet className="h-3.5 w-3.5 text-primary" />
                                        <span>
                                            {settingsForm.data.payroll_enabled
                                                ? t('Payroll tab is active in HR navigation.')
                                                : t('Payroll tab stays hidden while switched off.')}
                                        </span>
                                    </div>
                                    <Button type="submit" disabled={settingsForm.processing}>
                                        <Save className="h-4 w-4" />
                                        <span>{settingsForm.processing ? t('Saving...') : t('Save Settings')}</span>
                                    </Button>
                                </div>
                            )}
                        </form>
                    </CardContent>
                </Card>

                {/* Public Holidays */}
                <Card className="xl:col-span-5">
                    <CardHeader>
                        <div className="flex items-start justify-between gap-3">
                            <div>
                                <CardTitle>{t('Public Holidays')}</CardTitle>
                                <CardDescription className="mt-1">
                                    {t('Holidays are excluded from working days when calculating attendance reports and payroll.')}
                                </CardDescription>
                            </div>
                            <CalendarPlus className="h-5 w-5 text-primary shrink-0" />
                        </div>
                    </CardHeader>

                    <CardContent className="space-y-4">
                        {can_manage && (
                            <form onSubmit={addHoliday} className="rounded-xl border border-border bg-muted/30 p-3.5 space-y-3">
                                <div className="grid grid-cols-1 gap-2.5 sm:grid-cols-2">
                                    <div className="space-y-1">
                                        <Label htmlFor="hr-hol-date">{t('Date')}</Label>
                                        <Input
                                            id="hr-hol-date"
                                            type="date"
                                            value={holidayForm.data.date}
                                            onChange={(e) => holidayForm.setData('date', e.target.value)}
                                            required
                                        />
                                        {holidayForm.errors.date && (
                                            <p className="text-xs text-destructive">{holidayForm.errors.date}</p>
                                        )}
                                    </div>
                                    <div className="space-y-1">
                                        <Label htmlFor="hr-hol-name">{t('Holiday name')}</Label>
                                        <Input
                                            id="hr-hol-name"
                                            value={holidayForm.data.name}
                                            onChange={(e) => holidayForm.setData('name', e.target.value)}
                                            placeholder={t('e.g. Eid-ul-Fitr')}
                                            required
                                        />
                                        {holidayForm.errors.name && (
                                            <p className="text-xs text-destructive">{holidayForm.errors.name}</p>
                                        )}
                                    </div>
                                </div>
                                <Button type="submit" size="sm" className="w-full" disabled={holidayForm.processing}>
                                    <CalendarPlus className="h-3.5 w-3.5" />
                                    <span>{t('Add Holiday')}</span>
                                </Button>
                            </form>
                        )}

                        <div className="space-y-2">
                            {safeHolidays.map((h) => (
                                <div
                                    key={h.id}
                                    className="flex items-center justify-between gap-2 rounded-xl border border-border bg-card px-3.5 py-2.5"
                                >
                                    <div className="flex items-center gap-2.5 min-w-0">
                                        <Badge variant="outline" className="tabular-nums shrink-0">
                                            {toLocaleDigits(h.date)}
                                        </Badge>
                                        <span className="text-sm font-medium text-foreground truncate">{h.name}</span>
                                    </div>
                                    {can_manage && (
                                        <Button
                                            type="button"
                                            variant="ghost"
                                            size="icon"
                                            onClick={() => deleteHoliday(h.id)}
                                            aria-label={`${t('Delete')} ${h.name}`}
                                            className="h-8 w-8 text-destructive hover:text-destructive hover:bg-destructive/10 shrink-0"
                                        >
                                            <Trash2 className="h-4 w-4" />
                                        </Button>
                                    )}
                                </div>
                            ))}
                            {safeHolidays.length === 0 && (
                                <div className="rounded-xl border border-dashed border-border p-6 text-center text-sm text-muted-foreground">
                                    {t('No public holidays added yet.')}
                                </div>
                            )}
                        </div>
                    </CardContent>
                </Card>
            </div>
        </HrmShell>
    );
}
