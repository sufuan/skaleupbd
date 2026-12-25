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
import { t } from '@/lib/i18n';
import { tk, toLocaleDigits } from '@/lib/money';

export const HRM_STATUS_META = {
    present: { label: 'Present', variant: 'success' },
    late: { label: 'Late', variant: 'warning' },
    grace: { label: 'In grace window', variant: 'secondary' },
    leave: { label: 'On Leave', variant: 'default' },
    absent: { label: 'Absent', variant: 'destructive' },
    pending: { label: 'Pending', variant: 'warning' },
    approved: { label: 'Approved', variant: 'success' },
    rejected: { label: 'Rejected', variant: 'destructive' },
    draft: { label: 'Draft', variant: 'secondary' },
    paid: { label: 'Paid', variant: 'success' },
    void: { label: 'Void', variant: 'muted' },
};

const AVATAR_TONES = [
    'bg-primary/15 text-primary',
    'bg-emerald-500/15 text-emerald-700 dark:text-emerald-300',
    'bg-amber-500/15 text-amber-800 dark:text-amber-300',
    'bg-sky-500/15 text-sky-700 dark:text-sky-300',
];

export function HrmStatusBadge({ statusKey, label = null }) {
    const meta = HRM_STATUS_META[statusKey] || { label: label || statusKey || '-', variant: 'secondary' };
    return <Badge variant={meta.variant}>{label ? label : t(meta.label)}</Badge>;
}

export function StaffAvatar({ name = '', className = '' }) {
    const safeName = String(name || '?').trim();
    const parts = safeName.split(/\s+/).filter(Boolean);
    const initials = parts.length >= 2
        ? `${parts[0][0]}${parts[parts.length - 1][0]}`.toUpperCase()
        : safeName.slice(0, 2).toUpperCase();
    const hash = safeName.split('').reduce((acc, ch) => acc + ch.charCodeAt(0), 0);
    const tone = AVATAR_TONES[hash % AVATAR_TONES.length];

    return (
        <span
            className={`inline-flex h-9 w-9 shrink-0 items-center justify-center rounded-full text-xs font-bold ${tone} ${className}`}
            aria-hidden="true"
        >
            {initials || '?'}
        </span>
    );
}

export function EmployeeDetailModal({ row, open, onClose }) {
    if (!row) return null;

    return (
        <Dialog open={open} onOpenChange={(next) => !next && onClose()}>
            <DialogContent className="sm:max-w-md">
                <DialogHeader>
                    <div className="flex items-center gap-3">
                        <StaffAvatar name={row.name} className="h-11 w-11 text-sm" />
                        <div>
                            <DialogTitle>{row.name}</DialogTitle>
                            <DialogDescription>
                                {row.department || t('No department')}
                            </DialogDescription>
                        </div>
                    </div>
                </DialogHeader>

                <div className="grid grid-cols-2 gap-3 rounded-xl border border-border bg-muted/30 p-4 text-sm">
                    <div>
                        <div className="text-xs text-muted-foreground">{t('Status')}</div>
                        <div className="mt-1">
                            <HrmStatusBadge statusKey={row.status_key} />
                        </div>
                    </div>
                    <div>
                        <div className="text-xs text-muted-foreground">{t('Assigned Shift')}</div>
                        <div className="mt-1 font-medium text-foreground">
                            {row.shift || t('No shift assigned')}
                        </div>
                    </div>
                    <div>
                        <div className="text-xs text-muted-foreground">{t('Check In')}</div>
                        <div className="mt-1 font-semibold tabular-nums text-foreground">
                            {row.check_in || '-'}
                        </div>
                    </div>
                    <div>
                        <div className="text-xs text-muted-foreground">{t('Check Out')}</div>
                        <div className="mt-1 font-semibold tabular-nums text-foreground">
                            {row.check_out || '-'}
                        </div>
                    </div>
                    {Number(row.late_minutes) > 0 && (
                        <div>
                            <div className="text-xs text-muted-foreground">{t('Late By')}</div>
                            <div className="mt-1 font-semibold tabular-nums text-amber-700 dark:text-amber-400">
                                {toLocaleDigits(row.late_minutes)} {t('min')}
                            </div>
                        </div>
                    )}
                    {row.salary !== null && row.salary !== undefined && (
                        <div>
                            <div className="text-xs text-muted-foreground">{t('Monthly Salary')}</div>
                            <div className="mt-1 font-bold tabular-nums text-primary">
                                {tk(row.salary)}
                            </div>
                        </div>
                    )}
                    {row.joining_date && (
                        <div className="col-span-2">
                            <div className="text-xs text-muted-foreground">{t('Joined')}</div>
                            <div className="mt-0.5 text-xs font-medium text-foreground">
                                {toLocaleDigits(row.joining_date)}
                            </div>
                        </div>
                    )}
                </div>

                <DialogFooter>
                    <Button type="button" variant="outline" onClick={onClose}>
                        {t('Close')}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
