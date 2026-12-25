import { useEffect } from 'react';
import { useForm } from '@inertiajs/react';
import { CalendarClock, CheckCircle2, PhoneCall } from 'lucide-react';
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

export const TASK_PRIORITY_META = {
    urgent: { label: 'Urgent', variant: 'destructive' },
    high: { label: 'High', variant: 'warning' },
    normal: { label: 'Normal', variant: 'secondary' },
    low: { label: 'Low Priority', variant: 'muted' },
};

export const TASK_STATUS_META = {
    todo: { label: 'To Do', variant: 'secondary' },
    in_progress: { label: 'In Progress', variant: 'default' },
    waiting: { label: 'Waiting', variant: 'warning' },
    done: { label: 'Done', variant: 'success' },
};

export const FOLLOWUP_STATUS_META = {
    scheduled: { label: 'Scheduled', variant: 'default' },
    completed: { label: 'Completed', variant: 'success' },
    missed: { label: 'Missed', variant: 'destructive' },
    cancelled: { label: 'Cancelled', variant: 'muted' },
};

export const FOLLOWUP_TYPE_LABELS = {
    callback: 'Callback',
    order_confirm: 'Order Confirmation',
    payment_due: 'Payment Due',
    delivery_check: 'Delivery Check',
    reorder: 'Reorder Offer',
    general: 'General',
};

export const OUTCOME_OPTIONS = [
    { value: 'answered', label: 'Answered' },
    { value: 'confirmed', label: 'Order Confirmed' },
    { value: 'converted', label: 'Converted / Paid' },
    { value: 'callback_requested', label: 'Callback Requested' },
    { value: 'no_answer', label: 'No Answer' },
    { value: 'busy', label: 'Line Busy' },
    { value: 'cancelled', label: 'Cancelled' },
];

export function TaskPriorityBadge({ priority }) {
    const m = TASK_PRIORITY_META[priority] || { label: priority || 'Normal', variant: 'secondary' };
    return <Badge variant={m.variant}>{t(m.label)}</Badge>;
}

export function TaskStatusBadge({ status }) {
    const m = TASK_STATUS_META[status] || { label: status || 'To Do', variant: 'secondary' };
    return <Badge variant={m.variant}>{t(m.label)}</Badge>;
}

export function FollowUpStatusBadge({ status, overdue = false }) {
    if (status === 'scheduled' && overdue) {
        return <Badge variant="destructive">{t('Overdue')}</Badge>;
    }
    const m = FOLLOWUP_STATUS_META[status] || { label: status || 'Scheduled', variant: 'default' };
    return <Badge variant={m.variant}>{t(m.label)}</Badge>;
}

export function OutcomeModal({ followUp, onClose }) {
    const form = useForm({
        outcome: 'answered',
        outcome_note: '',
        next_scheduled_at: '',
    });

    useEffect(() => {
        if (followUp) {
            form.setData({ outcome: 'answered', outcome_note: '', next_scheduled_at: '' });
            form.clearErrors();
        }
    }, [followUp?.id]);

    const submit = (e) => {
        e.preventDefault();
        if (!followUp) return;
        form.post(`/tasks/follow-ups/${followUp.id}/outcome`, {
            preserveScroll: true,
            onSuccess: () => onClose(),
        });
    };

    return (
        <Dialog open={!!followUp} onOpenChange={(open) => !open && onClose()}>
            <DialogContent className="sm:max-w-md">
                <DialogHeader>
                    <DialogTitle>{t('Log Follow-up Outcome')}</DialogTitle>
                    <DialogDescription>
                        {followUp?.customer_name} {followUp?.customer_phone ? `(${followUp.customer_phone})` : ''}
                    </DialogDescription>
                </DialogHeader>

                <form onSubmit={submit} className="space-y-4">
                    <div className="space-y-1.5">
                        <Label htmlFor="fu-outcome">{t('Call / Message Result')}</Label>
                        <select
                            id="fu-outcome"
                            value={form.data.outcome}
                            onChange={(e) => form.setData('outcome', e.target.value)}
                            className="flex h-10 w-full rounded-lg border border-input bg-card px-3 py-2 text-sm text-foreground shadow-sm focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
                        >
                            {OUTCOME_OPTIONS.map((opt) => (
                                <option key={opt.value} value={opt.value}>
                                    {t(opt.label)}
                                </option>
                            ))}
                        </select>
                    </div>

                    <div className="space-y-1.5">
                        <Label htmlFor="fu-note">{t('Outcome Note')}</Label>
                        <Textarea
                            id="fu-note"
                            rows={3}
                            value={form.data.outcome_note}
                            onChange={(e) => form.setData('outcome_note', e.target.value)}
                            placeholder={t('Summary of what the customer said...')}
                        />
                    </div>

                    <div className="space-y-1.5 rounded-xl border border-border bg-muted/30 p-3">
                        <Label htmlFor="fu-next" className="flex items-center gap-1.5">
                            <CalendarClock className="h-3.5 w-3.5 text-primary" />
                            <span>{t('Schedule Next Callback (optional)')}</span>
                        </Label>
                        <Input
                            id="fu-next"
                            type="datetime-local"
                            value={form.data.next_scheduled_at}
                            onChange={(e) => form.setData('next_scheduled_at', e.target.value)}
                        />
                    </div>

                    <DialogFooter>
                        <Button type="button" variant="outline" onClick={onClose} disabled={form.processing}>
                            {t('Cancel')}
                        </Button>
                        <Button type="submit" disabled={form.processing}>
                            <CheckCircle2 className="h-4 w-4" />
                            <span>{form.processing ? t('Saving...') : t('Save Outcome')}</span>
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

export function ScheduleFollowUpModal({ open, staff = [], recentOrders = [], onClose }) {
    const form = useForm({
        customer_name: '',
        customer_phone: '',
        order_id: '',
        type: 'callback',
        channel: 'phone',
        priority: 'normal',
        assignee_user_id: '',
        scheduled_at: '',
        notes: '',
    });

    useEffect(() => {
        if (open) {
            const nowPlus1h = new Date(Date.now() + 60 * 60 * 1000);
            const pad = (n) => String(n).padStart(2, '0');
            const localDt = `${nowPlus1h.getFullYear()}-${pad(nowPlus1h.getMonth() + 1)}-${pad(nowPlus1h.getDate())}T${pad(nowPlus1h.getHours())}:${pad(nowPlus1h.getMinutes())}`;
            form.setData({
                customer_name: '',
                customer_phone: '',
                order_id: '',
                type: 'callback',
                channel: 'phone',
                priority: 'normal',
                assignee_user_id: '',
                scheduled_at: localDt,
                notes: '',
            });
            form.clearErrors();
        }
    }, [open]);

    const onSelectOrder = (orderId) => {
        form.setData('order_id', orderId);
        const found = recentOrders.find((o) => String(o.id) === String(orderId));
        if (found) {
            if (!form.data.customer_name && found.customer_name) form.setData('customer_name', found.customer_name);
            if (!form.data.customer_phone && found.customer_phone) form.setData('customer_phone', found.customer_phone);
        }
    };

    const submit = (e) => {
        e.preventDefault();
        form.post('/tasks/follow-ups', {
            preserveScroll: true,
            onSuccess: () => onClose(),
        });
    };

    return (
        <Dialog open={open} onOpenChange={(next) => !next && onClose()}>
            <DialogContent className="sm:max-w-lg">
                <DialogHeader>
                    <DialogTitle>{t('Schedule Follow-up')}</DialogTitle>
                    <DialogDescription>
                        {t('Plan a customer callback, order confirmation, or payment reminder.')}
                    </DialogDescription>
                </DialogHeader>

                <form onSubmit={submit} className="space-y-4">
                    {recentOrders.length > 0 && (
                        <div className="space-y-1.5">
                            <Label htmlFor="sfu-order">{t('Link Order (optional)')}</Label>
                            <select
                                id="sfu-order"
                                value={form.data.order_id}
                                onChange={(e) => onSelectOrder(e.target.value)}
                                className="flex h-10 w-full rounded-lg border border-input bg-card px-3 py-2 text-sm text-foreground"
                            >
                                <option value="">{t('No order linked')}</option>
                                {recentOrders.map((o) => (
                                    <option key={o.id} value={o.id}>
                                        {o.invoice_no} - {o.customer_name}
                                    </option>
                                ))}
                            </select>
                        </div>
                    )}

                    <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                        <div className="space-y-1.5">
                            <Label htmlFor="sfu-name">{t('Customer Name')}</Label>
                            <Input
                                id="sfu-name"
                                value={form.data.customer_name}
                                onChange={(e) => form.setData('customer_name', e.target.value)}
                                placeholder={t('e.g. Rahim Uddin')}
                                required
                            />
                            {form.errors.customer_name && <p className="text-xs text-destructive">{form.errors.customer_name}</p>}
                        </div>
                        <div className="space-y-1.5">
                            <Label htmlFor="sfu-phone">{t('Phone Number')}</Label>
                            <Input
                                id="sfu-phone"
                                value={form.data.customer_phone}
                                onChange={(e) => form.setData('customer_phone', e.target.value)}
                                placeholder="01XXXXXXXXX"
                            />
                        </div>
                    </div>

                    <div className="grid grid-cols-1 gap-3 sm:grid-cols-3">
                        <div className="space-y-1.5">
                            <Label htmlFor="sfu-type">{t('Type')}</Label>
                            <select
                                id="sfu-type"
                                value={form.data.type}
                                onChange={(e) => form.setData('type', e.target.value)}
                                className="flex h-10 w-full rounded-lg border border-input bg-card px-2.5 text-sm text-foreground"
                            >
                                {Object.entries(FOLLOWUP_TYPE_LABELS).map(([k, l]) => (
                                    <option key={k} value={k}>
                                        {t(l)}
                                    </option>
                                ))}
                            </select>
                        </div>
                        <div className="space-y-1.5">
                            <Label htmlFor="sfu-channel">{t('Channel')}</Label>
                            <select
                                id="sfu-channel"
                                value={form.data.channel}
                                onChange={(e) => form.setData('channel', e.target.value)}
                                className="flex h-10 w-full rounded-lg border border-input bg-card px-2.5 text-sm text-foreground"
                            >
                                <option value="phone">{t('Phone Call')}</option>
                                <option value="whatsapp">WhatsApp</option>
                                <option value="messenger">Messenger</option>
                                <option value="sms">SMS</option>
                            </select>
                        </div>
                        <div className="space-y-1.5">
                            <Label htmlFor="sfu-priority">{t('Priority')}</Label>
                            <select
                                id="sfu-priority"
                                value={form.data.priority}
                                onChange={(e) => form.setData('priority', e.target.value)}
                                className="flex h-10 w-full rounded-lg border border-input bg-card px-2.5 text-sm text-foreground"
                            >
                                <option value="normal">{t('Normal')}</option>
                                <option value="high">{t('High')}</option>
                                <option value="urgent">{t('Urgent')}</option>
                            </select>
                        </div>
                    </div>

                    <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                        <div className="space-y-1.5">
                            <Label htmlFor="sfu-when">{t('Scheduled Time')}</Label>
                            <Input
                                id="sfu-when"
                                type="datetime-local"
                                value={form.data.scheduled_at}
                                onChange={(e) => form.setData('scheduled_at', e.target.value)}
                                required
                            />
                        </div>
                        <div className="space-y-1.5">
                            <Label htmlFor="sfu-assignee">{t('Assign Agent')}</Label>
                            <select
                                id="sfu-assignee"
                                value={form.data.assignee_user_id}
                                onChange={(e) => form.setData('assignee_user_id', e.target.value)}
                                className="flex h-10 w-full rounded-lg border border-input bg-card px-2.5 text-sm text-foreground"
                            >
                                <option value="">{t('Myself')}</option>
                                {staff.map((u) => (
                                    <option key={u.id} value={u.id}>
                                        {u.name}
                                    </option>
                                ))}
                            </select>
                        </div>
                    </div>

                    <div className="space-y-1.5">
                        <Label htmlFor="sfu-notes">{t('Notes')}</Label>
                        <Textarea
                            id="sfu-notes"
                            rows={2}
                            value={form.data.notes}
                            onChange={(e) => form.setData('notes', e.target.value)}
                            placeholder={t('What to confirm or ask on this follow-up...')}
                        />
                    </div>

                    <DialogFooter>
                        <Button type="button" variant="outline" onClick={onClose} disabled={form.processing}>
                            {t('Cancel')}
                        </Button>
                        <Button type="submit" disabled={form.processing}>
                            <PhoneCall className="h-4 w-4" />
                            <span>{form.processing ? t('Scheduling...') : t('Schedule Follow-up')}</span>
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
