import { useState } from 'react';
import { Link, router, useForm } from '@inertiajs/react';
import {
    Ban,
    CheckCircle2,
    FileText,
    Info,
    Pencil,
    Play,
    Printer,
    Wallet,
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
import { t } from '@/lib/i18n';
import { tk, toLocaleDigits } from '@/lib/money';
import HrmShell from './HrmShell';
import { HrmStatusBadge, StaffAvatar } from './parts';

const fmtNum = (n) => toLocaleDigits(Number(n || 0).toLocaleString('en-IN'));

export default function Payroll({
    month = '',
    payroll_enabled = false,
    business = null,
    workspace = null,
    run = null,
    runs = [],
    accounts = [],
    can_manage = false,
}) {
    const safeRuns = Array.isArray(runs) ? runs : [];
    const safeAccounts = Array.isArray(accounts) ? accounts : [];
    const shopName = business?.name || workspace?.name || 'Scalenow Bd';

    const [editItem, setEditItem] = useState(null);
    const [payDialogOpen, setPayDialogOpen] = useState(false);
    const [voidDialogOpen, setVoidDialogOpen] = useState(false);
    const [payslipItem, setPayslipItem] = useState(null);

    const itemForm = useForm({
        advance_cut: '0',
        other_adjust: '0',
    });

    const payForm = useForm({
        account_id: safeAccounts[0]?.id ? String(safeAccounts[0].id) : '',
    });

    const selectMonth = (nextMonth) => {
        router.get('/hrm/payroll', { month: nextMonth }, { preserveScroll: true });
    };

    const generatePayroll = () => {
        router.post('/hrm/payroll/build', { month }, { preserveScroll: true });
    };

    const openEditModal = (item) => {
        itemForm.setData({
            advance_cut: String(item.advance_cut ?? 0),
            other_adjust: String(item.other_adjust ?? 0),
        });
        itemForm.clearErrors();
        setEditItem(item);
    };

    const saveItem = (e) => {
        e.preventDefault();
        if (!editItem) return;
        itemForm.patch(`/hrm/payroll/items/${editItem.id}`, {
            preserveScroll: true,
            onSuccess: () => setEditItem(null),
        });
    };

    const confirmPay = (e) => {
        e.preventDefault();
        if (!run) return;
        payForm.post(`/hrm/payroll/${run.id}/pay`, {
            preserveScroll: true,
            onSuccess: () => setPayDialogOpen(false),
        });
    };

    const confirmVoid = () => {
        if (!run) return;
        router.post(
            `/hrm/payroll/${run.id}/void`,
            {},
            {
                preserveScroll: true,
                onSuccess: () => setVoidDialogOpen(false),
            },
        );
    };

    const previewNet = editItem
        ? Math.round(
              (Number(editItem.basic) -
                  Number(editItem.absent_cut) -
                  Number(itemForm.data.advance_cut || 0) +
                  Number(itemForm.data.other_adjust || 0)) *
                  100,
          ) / 100
        : 0;

    const totalBasic = (run?.items || []).reduce((sum, i) => sum + Number(i.basic || 0), 0);
    const totalDeductions = (run?.items || []).reduce(
        (sum, i) => sum + Number(i.absent_cut || 0) + Number(i.advance_cut || 0),
        0,
    );

    if (!payroll_enabled) {
        return (
            <HrmShell
                title="Payroll"
                subtitle="Generate monthly salary sheets, review deductions, and record paid salaries in Finance."
                active="payroll"
            >
                <Alert variant="info">
                    <Info className="h-5 w-5 text-primary shrink-0 mt-0.5" />
                    <div className="space-y-3">
                        <div>
                            <AlertTitle>{t('Payroll is currently turned off')}</AlertTitle>
                            <AlertDescription className="mt-1">
                                {t('Enable Payroll & Salary Sheet inside HR Settings to generate salary runs and payslips for your team.')}
                            </AlertDescription>
                        </div>
                        <Button asChild size="sm">
                            <Link href="/hrm/settings">{t('Open HR Settings')}</Link>
                        </Button>
                    </div>
                </Alert>
            </HrmShell>
        );
    }

    return (
        <HrmShell
            title="Payroll"
            subtitle="Generate monthly salary sheets, review deductions, print payslips, and record paid salaries in Finance."
            active="payroll"
            actions={
                <div className="flex flex-wrap items-center gap-2">
                    <Input
                        type="month"
                        value={month}
                        onChange={(e) => selectMonth(e.target.value)}
                        className="w-40 h-9"
                        aria-label={t('Payroll month')}
                    />
                    {can_manage && (!run || run.status === 'draft' || run.status === 'void') && (
                        <Button type="button" size="sm" onClick={generatePayroll}>
                            <Play className="h-3.5 w-3.5" />
                            <span>{run && run.status === 'draft' ? t('Rebuild Draft') : t('Generate Payroll')}</span>
                        </Button>
                    )}
                </div>
            }
        >
            {/* Hero Summary Bar when run exists */}
            {run ? (
                <section className="fin-hero-plum text-white rounded-2xl p-5 sm:p-6 shadow-md space-y-4">
                    <div className="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                        <div className="space-y-1">
                            <div className="flex items-center gap-2">
                                <span className="text-xs font-semibold uppercase tracking-wider text-white/80">
                                    {t('PAYROLL RUN')}
                                </span>
                                <span className="rounded-full bg-white/20 px-2.5 py-0.5 text-[11px] font-semibold uppercase text-white">
                                    {t(run.status)}
                                </span>
                            </div>
                            <h2 className="text-xl font-bold text-white tabular-nums">
                                {toLocaleDigits(run.month)}
                            </h2>
                        </div>

                        {can_manage && run.status === 'draft' && (
                            <div className="flex flex-wrap items-center gap-2">
                                <Button
                                    type="button"
                                    size="sm"
                                    variant="secondary"
                                    onClick={() => setPayDialogOpen(true)}
                                >
                                    <CheckCircle2 className="h-4 w-4" />
                                    <span>{t('Mark as Paid')}</span>
                                </Button>
                                <Button
                                    type="button"
                                    size="sm"
                                    variant="destructive"
                                    onClick={() => setVoidDialogOpen(true)}
                                >
                                    <Ban className="h-4 w-4" />
                                    <span>{t('Void Run')}</span>
                                </Button>
                            </div>
                        )}
                    </div>

                    <div className="grid grid-cols-2 gap-3 lg:grid-cols-4">
                        <div className="rounded-xl border border-white/15 bg-white/10 p-3.5">
                            <div className="text-[11px] font-semibold uppercase tracking-wider text-white/80">
                                {t('Staff Included')}
                            </div>
                            <div className="mt-1 text-2xl font-extrabold tabular-nums text-white">
                                {fmtNum((run.items || []).length)}
                            </div>
                        </div>
                        <div className="rounded-xl border border-white/15 bg-white/10 p-3.5">
                            <div className="text-[11px] font-semibold uppercase tracking-wider text-white/80">
                                {t('Total Basic')}
                            </div>
                            <div className="mt-1 text-2xl font-extrabold tabular-nums text-white">
                                {tk(totalBasic)}
                            </div>
                        </div>
                        <div className="rounded-xl border border-white/15 bg-white/10 p-3.5">
                            <div className="text-[11px] font-semibold uppercase tracking-wider text-white/80">
                                {t('Deductions')}
                            </div>
                            <div className="mt-1 text-2xl font-extrabold tabular-nums text-white">
                                {tk(totalDeductions)}
                            </div>
                        </div>
                        <div className="rounded-xl border border-white/15 bg-white/10 p-3.5">
                            <div className="text-[11px] font-semibold uppercase tracking-wider text-white/80">
                                {t('Total Net Payable')}
                            </div>
                            <div className="mt-1 text-2xl font-extrabold tabular-nums text-white">
                                {tk(run.total)}
                            </div>
                        </div>
                    </div>
                </section>
            ) : (
                <Alert variant="info">
                    <Wallet className="h-5 w-5 text-primary shrink-0 mt-0.5" />
                    <div className="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between w-full">
                        <div>
                            <AlertTitle>
                                {t('No payroll generated for')} {toLocaleDigits(month)}
                            </AlertTitle>
                            <AlertDescription className="mt-1">
                                {t('Click Generate Payroll to calculate salaries from staff basic pay and attendance records.')}
                            </AlertDescription>
                        </div>
                        {can_manage && (
                            <Button type="button" size="sm" onClick={generatePayroll} className="shrink-0">
                                <Play className="h-3.5 w-3.5" />
                                <span>{t('Generate Payroll')}</span>
                            </Button>
                        )}
                    </div>
                </Alert>
            )}

            {/* Salary Sheet Table & Mobile Cards */}
            {run && (
                <Card>
                    <CardHeader>
                        <div className="flex items-center justify-between gap-2">
                            <div>
                                <CardTitle>{t('Salary Sheet')}</CardTitle>
                                <CardDescription className="mt-1">
                                    {run.status === 'draft'
                                        ? t('Adjust advances or bonuses before marking the month as paid.')
                                        : run.status === 'paid'
                                            ? t('Paid salaries have been recorded as an expense in Finance.')
                                            : t('This payroll run was voided and is archived.')}
                                </CardDescription>
                            </div>
                            <HrmStatusBadge statusKey={run.status} />
                        </div>
                    </CardHeader>

                    <CardContent>
                        <div className="hidden md:block rounded-xl border border-border overflow-hidden">
                            <Table>
                                <TableHeader>
                                    <TableRow>
                                        <TableHead>{t('Staff Member')}</TableHead>
                                        <TableHead className="text-right">{t('Basic')}</TableHead>
                                        <TableHead className="text-right">{t('Absent Cut')}</TableHead>
                                        <TableHead className="text-right">{t('Advance Cut')}</TableHead>
                                        <TableHead className="text-right">{t('Adjustment')}</TableHead>
                                        <TableHead className="text-right">{t('Net Pay')}</TableHead>
                                        <TableHead className="text-right">{t('Actions')}</TableHead>
                                    </TableRow>
                                </TableHeader>
                                <TableBody>
                                    {(run.items || []).map((item) => (
                                        <TableRow key={item.id}>
                                            <TableCell>
                                                <div className="flex items-center gap-2.5">
                                                    <StaffAvatar name={item.name} />
                                                    <div>
                                                        <div className="font-semibold text-foreground">{item.name}</div>
                                                        <div className="text-xs text-muted-foreground">
                                                            {item.department || t('No department')}
                                                        </div>
                                                    </div>
                                                </div>
                                            </TableCell>
                                            <TableCell className="text-right tabular-nums">{tk(item.basic)}</TableCell>
                                            <TableCell className="text-right tabular-nums text-xs">
                                                <div className="text-destructive font-medium">{tk(item.absent_cut)}</div>
                                                <div className="text-muted-foreground">
                                                    {fmtNum(item.absent_days)} / {fmtNum(item.working_days)} {t('d')}
                                                </div>
                                            </TableCell>
                                            <TableCell className="text-right tabular-nums">{tk(item.advance_cut)}</TableCell>
                                            <TableCell className="text-right tabular-nums">{tk(item.other_adjust)}</TableCell>
                                            <TableCell className="text-right tabular-nums font-bold text-primary">
                                                {tk(item.net)}
                                            </TableCell>
                                            <TableCell className="text-right">
                                                <div className="inline-flex items-center gap-1">
                                                    {can_manage && run.status === 'draft' && (
                                                        <Button
                                                            type="button"
                                                            size="sm"
                                                            variant="outline"
                                                            onClick={() => openEditModal(item)}
                                                        >
                                                            <Pencil className="h-3.5 w-3.5" />
                                                            <span>{t('Adjust')}</span>
                                                        </Button>
                                                    )}
                                                    <Button
                                                        type="button"
                                                        size="sm"
                                                        variant="ghost"
                                                        onClick={() => setPayslipItem(item)}
                                                    >
                                                        <FileText className="h-3.5 w-3.5" />
                                                        <span>{t('Payslip')}</span>
                                                    </Button>
                                                </div>
                                            </TableCell>
                                        </TableRow>
                                    ))}
                                </TableBody>
                            </Table>
                        </div>

                        <div className="md:hidden space-y-2.5">
                            {(run.items || []).map((item) => (
                                <div key={item.id} className="rounded-xl border border-border bg-card p-3.5 space-y-3">
                                    <div className="flex items-start justify-between gap-2">
                                        <div className="flex items-center gap-2.5 min-w-0">
                                            <StaffAvatar name={item.name} />
                                            <div className="min-w-0">
                                                <div className="font-semibold text-sm text-foreground truncate">{item.name}</div>
                                                <div className="text-xs text-muted-foreground truncate">
                                                    {item.department || t('No department')}
                                                </div>
                                            </div>
                                        </div>
                                        <div className="text-right">
                                            <div className="text-[11px] text-muted-foreground">{t('Net Pay')}</div>
                                            <div className="font-bold text-primary tabular-nums">{tk(item.net)}</div>
                                        </div>
                                    </div>

                                    <div className="grid grid-cols-3 gap-2 border-t border-border pt-2 text-xs">
                                        <div>
                                            <div className="text-[10px] text-muted-foreground">{t('Basic')}</div>
                                            <div className="font-semibold tabular-nums">{tk(item.basic)}</div>
                                        </div>
                                        <div>
                                            <div className="text-[10px] text-muted-foreground">{t('Absent')}</div>
                                            <div className="font-semibold tabular-nums text-destructive">{tk(item.absent_cut)}</div>
                                        </div>
                                        <div>
                                            <div className="text-[10px] text-muted-foreground">{t('Advance')}</div>
                                            <div className="font-semibold tabular-nums">{tk(item.advance_cut)}</div>
                                        </div>
                                    </div>

                                    <div className="flex items-center gap-2 pt-1">
                                        {can_manage && run.status === 'draft' && (
                                            <Button
                                                type="button"
                                                size="sm"
                                                variant="outline"
                                                className="flex-1"
                                                onClick={() => openEditModal(item)}
                                            >
                                                <Pencil className="h-3.5 w-3.5" />
                                                <span>{t('Adjust')}</span>
                                            </Button>
                                        )}
                                        <Button
                                            type="button"
                                            size="sm"
                                            variant="secondary"
                                            className="flex-1"
                                            onClick={() => setPayslipItem(item)}
                                        >
                                            <FileText className="h-3.5 w-3.5" />
                                            <span>{t('Payslip')}</span>
                                        </Button>
                                    </div>
                                </div>
                            ))}
                        </div>
                    </CardContent>
                </Card>
            )}

            {/* Past Runs Switcher */}
            {safeRuns.length > 0 && (
                <Card>
                    <CardHeader>
                        <CardTitle>{t('Recent Payroll Months')}</CardTitle>
                    </CardHeader>
                    <CardContent className="flex flex-wrap gap-2">
                        {safeRuns.map((r) => (
                            <Button
                                key={r.month}
                                type="button"
                                size="sm"
                                variant={r.month === month ? 'default' : 'outline'}
                                onClick={() => selectMonth(r.month)}
                                className="gap-2"
                            >
                                <span className="tabular-nums font-semibold">{toLocaleDigits(r.month)}</span>
                                <span className="tabular-nums opacity-85">{tk(r.total)}</span>
                                <HrmStatusBadge statusKey={r.status} />
                            </Button>
                        ))}
                    </CardContent>
                </Card>
            )}

            {/* Adjust Item Dialog */}
            <Dialog open={!!editItem} onOpenChange={(open) => !open && setEditItem(null)}>
                <DialogContent className="sm:max-w-md">
                    <DialogHeader>
                        <DialogTitle>
                            {t('Adjust Salary')}: {editItem?.name}
                        </DialogTitle>
                        <DialogDescription>
                            {t('Update advance deduction or bonus/adjustment. Net pay cannot be below 0.')}
                        </DialogDescription>
                    </DialogHeader>

                    {editItem && (
                        <form onSubmit={saveItem} className="space-y-4">
                            <div className="grid grid-cols-2 gap-3">
                                <div className="space-y-1.5">
                                    <Label htmlFor="pay-adv">{t('Advance Deduction (BDT)')}</Label>
                                    <Input
                                        id="pay-adv"
                                        type="number"
                                        step="0.01"
                                        min="0"
                                        value={itemForm.data.advance_cut}
                                        onChange={(e) => itemForm.setData('advance_cut', e.target.value)}
                                    />
                                </div>
                                <div className="space-y-1.5">
                                    <Label htmlFor="pay-adj">{t('Bonus / Other Adjust (BDT)')}</Label>
                                    <Input
                                        id="pay-adj"
                                        type="number"
                                        step="0.01"
                                        value={itemForm.data.other_adjust}
                                        onChange={(e) => itemForm.setData('other_adjust', e.target.value)}
                                    />
                                </div>
                            </div>

                            <div className="rounded-xl border border-border bg-muted/40 p-3 flex items-center justify-between text-sm">
                                <span className="text-muted-foreground">{t('Updated Net Pay')}</span>
                                <span className={`font-bold tabular-nums ${previewNet < 0 ? 'text-destructive' : 'text-primary'}`}>
                                    {tk(previewNet)}
                                </span>
                            </div>

                            {Object.keys(itemForm.errors).length > 0 && (
                                <Alert variant="destructive">
                                    <AlertDescription>{Object.values(itemForm.errors)[0]}</AlertDescription>
                                </Alert>
                            )}

                            <DialogFooter>
                                <Button type="button" variant="outline" onClick={() => setEditItem(null)}>
                                    {t('Cancel')}
                                </Button>
                                <Button type="submit" disabled={itemForm.processing || previewNet < 0}>
                                    {itemForm.processing ? t('Saving...') : t('Save Adjustment')}
                                </Button>
                            </DialogFooter>
                        </form>
                    )}
                </DialogContent>
            </Dialog>

            {/* Mark Run as Paid Dialog */}
            <Dialog open={payDialogOpen} onOpenChange={setPayDialogOpen}>
                <DialogContent className="sm:max-w-md">
                    <DialogHeader>
                        <DialogTitle>{t('Confirm Salary Payment')}</DialogTitle>
                        <DialogDescription>
                            {t('Select which cash or bank account is paying total net salaries of')} {run ? tk(run.total) : ''}.
                        </DialogDescription>
                    </DialogHeader>

                    <form onSubmit={confirmPay} className="space-y-4">
                        <div className="space-y-1.5">
                            <Label htmlFor="pay-account">{t('Payment Account')}</Label>
                            <select
                                id="pay-account"
                                value={payForm.data.account_id}
                                onChange={(e) => payForm.setData('account_id', e.target.value)}
                                className="flex h-10 w-full rounded-lg border border-input bg-card px-3 py-2 text-sm text-foreground shadow-sm focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
                                required
                            >
                                <option value="">{t('Choose an account')}</option>
                                {safeAccounts.map((acc) => (
                                    <option key={acc.id} value={acc.id}>
                                        {acc.name}
                                    </option>
                                ))}
                            </select>
                            {safeAccounts.length === 0 && (
                                <p className="text-xs text-destructive">
                                    {t('Create an active account in Finance > Accounts first.')}
                                </p>
                            )}
                        </div>

                        <DialogFooter>
                            <Button type="button" variant="outline" onClick={() => setPayDialogOpen(false)}>
                                {t('Cancel')}
                            </Button>
                            <Button type="submit" disabled={payForm.processing || !payForm.data.account_id}>
                                {payForm.processing ? t('Processing...') : t('Confirm & Post to Finance')}
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>

            {/* Void Run Confirmation Dialog */}
            <Dialog open={voidDialogOpen} onOpenChange={setVoidDialogOpen}>
                <DialogContent className="sm:max-w-md">
                    <DialogHeader>
                        <DialogTitle>{t('Void this payroll run?')}</DialogTitle>
                        <DialogDescription>
                            {t('Voiding marks this draft run invalid so you can regenerate a clean payroll run for this month.')}
                        </DialogDescription>
                    </DialogHeader>
                    <DialogFooter>
                        <Button type="button" variant="outline" onClick={() => setVoidDialogOpen(false)}>
                            {t('Cancel')}
                        </Button>
                        <Button type="button" variant="destructive" onClick={confirmVoid}>
                            {t('Void Payroll Run')}
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            {/* Printable Payslip Dialog */}
            <Dialog open={!!payslipItem} onOpenChange={(open) => !open && setPayslipItem(null)}>
                <DialogContent className="sm:max-w-md print:shadow-none print:border-0">
                    <DialogHeader>
                        <div className="text-xs font-bold uppercase tracking-wider text-primary">{shopName}</div>
                        <DialogTitle>{t('Monthly Payslip')}</DialogTitle>
                        <DialogDescription>
                            {t('Month')}: {toLocaleDigits(run?.month || month)}
                        </DialogDescription>
                    </DialogHeader>

                    {payslipItem && (
                        <div className="space-y-4 text-sm">
                            <div className="rounded-xl border border-border bg-muted/40 p-3.5 flex items-center justify-between gap-2">
                                <div>
                                    <div className="font-bold text-foreground">{payslipItem.name}</div>
                                    <div className="text-xs text-muted-foreground">
                                        {payslipItem.department || t('General')}
                                    </div>
                                </div>
                                <HrmStatusBadge statusKey={run?.status || 'draft'} />
                            </div>

                            <div className="rounded-xl border border-border p-3.5 space-y-2">
                                <div className="flex justify-between">
                                    <span className="text-muted-foreground">{t('Basic Salary')}</span>
                                    <span className="font-semibold tabular-nums">{tk(payslipItem.basic)}</span>
                                </div>
                                <div className="flex justify-between">
                                    <span className="text-muted-foreground">
                                        {t('Absent Deduction')} ({fmtNum(payslipItem.absent_days)}/{fmtNum(payslipItem.working_days)})
                                    </span>
                                    <span className="font-semibold tabular-nums text-destructive">
                                        - {tk(payslipItem.absent_cut)}
                                    </span>
                                </div>
                                <div className="flex justify-between">
                                    <span className="text-muted-foreground">{t('Advance Deduction')}</span>
                                    <span className="font-semibold tabular-nums text-destructive">
                                        - {tk(payslipItem.advance_cut)}
                                    </span>
                                </div>
                                <div className="flex justify-between">
                                    <span className="text-muted-foreground">{t('Other Adjustment')}</span>
                                    <span className="font-semibold tabular-nums">{tk(payslipItem.other_adjust)}</span>
                                </div>
                                <div className="flex justify-between border-t border-border pt-2 font-bold text-base">
                                    <span>{t('Net Pay')}</span>
                                    <span className="tabular-nums text-primary">{tk(payslipItem.net)}</span>
                                </div>
                            </div>
                        </div>
                    )}

                    <DialogFooter className="print:hidden">
                        <Button type="button" variant="outline" onClick={() => setPayslipItem(null)}>
                            {t('Close')}
                        </Button>
                        <Button type="button" onClick={() => window.print()}>
                            <Printer className="h-4 w-4" />
                            <span>{t('Print Payslip')}</span>
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </HrmShell>
    );
}
