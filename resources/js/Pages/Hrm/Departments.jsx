import { useState } from 'react';
import { router, useForm } from '@inertiajs/react';
import {
    BookOpen,
    Building2,
    CheckSquare,
    ChevronDown,
    ChevronUp,
    Pencil,
    Plus,
    Trash2,
    UserCheck,
    Users,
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
import { Textarea } from '@/Components/shadcn/textarea';
import { t } from '@/lib/i18n';
import { toLocaleDigits } from '@/lib/money';
import HrmShell from './HrmShell';

const fmtNum = (n) => toLocaleDigits(Number(n || 0).toLocaleString('en-IN'));

export default function Departments({
    departments = [],
    sops = [],
    staff_options = [],
    can_manage = false,
}) {
    const safeDepts = Array.isArray(departments) ? departments : [];
    const safeSops = Array.isArray(sops) ? sops : [];
    const safeStaff = Array.isArray(staff_options) ? staff_options : [];

    const [deptModal, setDeptModal] = useState({ open: false, dept: null });
    const [sopModal, setSopModal] = useState({ open: false, sop: null });
    const [expandedSopId, setExpandedSopId] = useState(null);

    const deptForm = useForm({
        name: '',
        head_user_id: '',
        member_ids: [],
    });

    const sopForm = useForm({
        title: '',
        department_id: '',
        steps_text: '',
    });

    const openDeptModal = (dept = null) => {
        if (dept) {
            deptForm.setData({
                name: dept.name || '',
                head_user_id: dept.head?.id ? String(dept.head.id) : '',
                member_ids: (dept.members || []).map((m) => Number(m.id)),
            });
        } else {
            deptForm.setData({
                name: '',
                head_user_id: '',
                member_ids: [],
            });
        }
        deptForm.clearErrors();
        setDeptModal({ open: true, dept });
    };

    const toggleDeptMember = (uid) => {
        const id = Number(uid);
        const cur = deptForm.data.member_ids || [];
        deptForm.setData(
            'member_ids',
            cur.includes(id) ? cur.filter((x) => x !== id) : [...cur, id],
        );
    };

    const submitDept = (e) => {
        e.preventDefault();
        const payload = {
            name: deptForm.data.name,
            head_user_id: deptForm.data.head_user_id ? Number(deptForm.data.head_user_id) : null,
            member_ids: deptForm.data.member_ids || [],
        };
        if (deptModal.dept) {
            router.patch(`/hrm/departments/${deptModal.dept.id}`, payload, {
                preserveScroll: true,
                onSuccess: () => setDeptModal({ open: false, dept: null }),
            });
        } else {
            router.post('/hrm/departments', payload, {
                preserveScroll: true,
                onSuccess: () => setDeptModal({ open: false, dept: null }),
            });
        }
    };

    const deleteDept = (id) => {
        router.delete(`/hrm/departments/${id}`, { preserveScroll: true });
    };

    const openSopModal = (sop = null) => {
        if (sop) {
            sopForm.setData({
                title: sop.title || '',
                department_id: sop.department_id ? String(sop.department_id) : '',
                steps_text: Array.isArray(sop.steps) ? sop.steps.join('\n') : '',
            });
        } else {
            sopForm.setData({
                title: '',
                department_id: '',
                steps_text: '',
            });
        }
        sopForm.clearErrors();
        setSopModal({ open: true, sop });
    };

    const submitSop = (e) => {
        e.preventDefault();
        const payload = {
            title: sopForm.data.title,
            department_id: sopForm.data.department_id ? Number(sopForm.data.department_id) : null,
            steps_text: sopForm.data.steps_text,
        };
        if (sopModal.sop) {
            router.patch(`/hrm/sops/${sopModal.sop.id}`, payload, {
                preserveScroll: true,
                onSuccess: () => setSopModal({ open: false, sop: null }),
            });
        } else {
            router.post('/hrm/sops', payload, {
                preserveScroll: true,
                onSuccess: () => setSopModal({ open: false, sop: null }),
            });
        }
    };

    const deleteSop = (id) => {
        router.delete(`/hrm/sops/${id}`, { preserveScroll: true });
    };

    return (
        <HrmShell
            title="Departments & SOPs"
            subtitle="Organize your shop team into departments and document repeatable checklists (SOPs) for daily operations."
            active="departments"
            actions={
                can_manage && (
                    <div className="flex flex-wrap items-center gap-2">
                        <Button type="button" size="sm" variant="outline" onClick={() => openSopModal(null)}>
                            <Plus className="h-4 w-4" />
                            <span>{t('Add SOP')}</span>
                        </Button>
                        <Button type="button" size="sm" onClick={() => openDeptModal(null)}>
                            <Plus className="h-4 w-4" />
                            <span>{t('Add Department')}</span>
                        </Button>
                    </div>
                )
            }
        >
            <div className="grid grid-cols-1 gap-5 xl:grid-cols-12 items-start">
                {/* Departments Column */}
                <Card className="xl:col-span-6">
                    <CardHeader>
                        <div className="flex items-center justify-between gap-3">
                            <div>
                                <CardTitle>{t('Departments')}</CardTitle>
                                <CardDescription className="mt-1">
                                    {t('Assign department heads and group staff members.')}
                                </CardDescription>
                            </div>
                            <Badge variant="outline">{fmtNum(safeDepts.length)}</Badge>
                        </div>
                    </CardHeader>

                    <CardContent className="space-y-3">
                        {safeDepts.map((d) => (
                            <div
                                key={d.id}
                                className="rounded-xl border border-border bg-card p-4 space-y-3 hover:border-primary/30 transition-colors"
                            >
                                <div className="flex items-start justify-between gap-2">
                                    <div className="space-y-1">
                                        <div className="flex items-center gap-2">
                                            <Building2 className="h-4 w-4 text-primary shrink-0" />
                                            <h4 className="font-bold text-foreground">{d.name}</h4>
                                        </div>
                                        <div className="flex items-center gap-1.5 text-xs text-muted-foreground">
                                            <UserCheck className="h-3.5 w-3.5 text-primary" />
                                            <span>
                                                {t('Head')}:{' '}
                                                <b className="text-foreground">
                                                    {d.head?.name || t('Not assigned')}
                                                </b>
                                            </span>
                                        </div>
                                    </div>
                                    <Badge variant="secondary">
                                        <Users className="h-3 w-3" />
                                        <span>{fmtNum((d.members || []).length)}</span>
                                    </Badge>
                                </div>

                                {(d.members || []).length > 0 && (
                                    <div className="flex flex-wrap gap-1.5">
                                        {d.members.map((m) => (
                                            <Badge key={m.id} variant="outline">
                                                {m.name}
                                            </Badge>
                                        ))}
                                    </div>
                                )}

                                {can_manage && (
                                    <div className="flex items-center gap-2 border-t border-border pt-2.5">
                                        <Button
                                            type="button"
                                            size="sm"
                                            variant="outline"
                                            onClick={() => openDeptModal(d)}
                                        >
                                            <Pencil className="h-3.5 w-3.5" />
                                            <span>{t('Edit')}</span>
                                        </Button>
                                        <Button
                                            type="button"
                                            size="sm"
                                            variant="ghost"
                                            className="text-destructive hover:text-destructive ml-auto"
                                            onClick={() => deleteDept(d.id)}
                                            aria-label={`${t('Delete')} ${d.name}`}
                                        >
                                            <Trash2 className="h-3.5 w-3.5" />
                                        </Button>
                                    </div>
                                )}
                            </div>
                        ))}

                        {safeDepts.length === 0 && (
                            <Alert variant="info">
                                <Building2 className="h-4 w-4 shrink-0 text-primary" />
                                <div>
                                    <AlertTitle>{t('No departments created yet')}</AlertTitle>
                                    <AlertDescription>
                                        {t('Create departments like Order Verification, Packing, or Support to organize your team.')}
                                    </AlertDescription>
                                </div>
                            </Alert>
                        )}
                    </CardContent>
                </Card>

                {/* SOPs Column */}
                <Card className="xl:col-span-6">
                    <CardHeader>
                        <div className="flex items-center justify-between gap-3">
                            <div>
                                <CardTitle>{t('Standard Operating Procedures (SOPs)')}</CardTitle>
                                <CardDescription className="mt-1">
                                    {t('Step-by-step guides accessible to all staff members.')}
                                </CardDescription>
                            </div>
                            <Badge variant="outline">{fmtNum(safeSops.length)}</Badge>
                        </div>
                    </CardHeader>

                    <CardContent className="space-y-3">
                        {safeSops.map((s) => {
                            const steps = Array.isArray(s.steps) ? s.steps : [];
                            const isOpen = expandedSopId === s.id || safeSops.length <= 3;

                            return (
                                <div
                                    key={s.id}
                                    className="rounded-xl border border-border bg-card p-4 space-y-3"
                                >
                                    <div className="flex items-start justify-between gap-2">
                                        <div className="space-y-1 min-w-0">
                                            <div className="flex items-center gap-2">
                                                <BookOpen className="h-4 w-4 text-primary shrink-0" />
                                                <h4 className="font-bold text-foreground">{s.title}</h4>
                                            </div>
                                            <div className="flex flex-wrap items-center gap-1.5">
                                                <Badge variant="secondary">
                                                    {s.department_name || t('All Departments')}
                                                </Badge>
                                                <Badge variant="outline">
                                                    <CheckSquare className="h-3 w-3" />
                                                    <span>
                                                        {fmtNum(steps.length)} {t('steps')}
                                                    </span>
                                                </Badge>
                                            </div>
                                        </div>

                                        {safeSops.length > 3 && (
                                            <Button
                                                type="button"
                                                size="icon"
                                                variant="ghost"
                                                onClick={() => setExpandedSopId(expandedSopId === s.id ? null : s.id)}
                                                aria-label={t('Toggle steps')}
                                            >
                                                {isOpen ? <ChevronUp className="h-4 w-4" /> : <ChevronDown className="h-4 w-4" />}
                                            </Button>
                                        )}
                                    </div>

                                    {isOpen && steps.length > 0 && (
                                        <ol className="space-y-1.5 rounded-lg bg-muted/40 p-3 text-xs text-foreground">
                                            {steps.map((stepText, idx) => (
                                                <li key={idx} className="flex items-start gap-2 leading-relaxed">
                                                    <span className="flex h-5 w-5 shrink-0 items-center justify-center rounded-full bg-primary/15 text-primary text-[11px] font-bold">
                                                        {fmtNum(idx + 1)}
                                                    </span>
                                                    <span className="pt-0.5">{stepText}</span>
                                                </li>
                                            ))}
                                        </ol>
                                    )}

                                    {can_manage && (
                                        <div className="flex items-center gap-2 border-t border-border pt-2.5">
                                            <Button
                                                type="button"
                                                size="sm"
                                                variant="outline"
                                                onClick={() => openSopModal(s)}
                                            >
                                                <Pencil className="h-3.5 w-3.5" />
                                                <span>{t('Edit')}</span>
                                            </Button>
                                            <Button
                                                type="button"
                                                size="sm"
                                                variant="ghost"
                                                className="text-destructive hover:text-destructive ml-auto"
                                                onClick={() => deleteSop(s.id)}
                                                aria-label={`${t('Delete')} ${s.title}`}
                                            >
                                                <Trash2 className="h-3.5 w-3.5" />
                                            </Button>
                                        </div>
                                    )}
                                </div>
                            );
                        })}

                        {safeSops.length === 0 && (
                            <Alert variant="info">
                                <BookOpen className="h-4 w-4 shrink-0 text-primary" />
                                <div>
                                    <AlertTitle>{t('No SOPs added yet')}</AlertTitle>
                                    <AlertDescription>
                                        {t('Write clear step-by-step checklists so new and existing team members follow the same standard.')}
                                    </AlertDescription>
                                </div>
                            </Alert>
                        )}
                    </CardContent>
                </Card>
            </div>

            {/* Department Modal */}
            <Dialog open={deptModal.open} onOpenChange={(open) => !open && setDeptModal({ open: false, dept: null })}>
                <DialogContent className="sm:max-w-md">
                    <DialogHeader>
                        <DialogTitle>{deptModal.dept ? t('Edit Department') : t('Add Department')}</DialogTitle>
                        <DialogDescription>
                            {t('Set the department name, lead, and team members.')}
                        </DialogDescription>
                    </DialogHeader>

                    <form onSubmit={submitDept} className="space-y-4">
                        <div className="space-y-1.5">
                            <Label htmlFor="dept-name">{t('Department Name')}</Label>
                            <Input
                                id="dept-name"
                                value={deptForm.data.name}
                                onChange={(e) => deptForm.setData('name', e.target.value)}
                                placeholder={t('e.g. Call Center & Confirmation')}
                                required
                            />
                        </div>

                        <div className="space-y-1.5">
                            <Label htmlFor="dept-head">{t('Department Head')}</Label>
                            <select
                                id="dept-head"
                                value={deptForm.data.head_user_id}
                                onChange={(e) => deptForm.setData('head_user_id', e.target.value)}
                                className="flex h-10 w-full rounded-lg border border-input bg-card px-3 py-2 text-sm text-foreground shadow-sm focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
                            >
                                <option value="">{t('None')}</option>
                                {safeStaff.map((u) => (
                                    <option key={u.id} value={u.id}>
                                        {u.name}
                                    </option>
                                ))}
                            </select>
                        </div>

                        <div className="space-y-1.5">
                            <Label>{t('Team Members')}</Label>
                            <div className="max-h-48 overflow-y-auto space-y-1.5 pr-1">
                                {safeStaff.map((u) => {
                                    const checked = (deptForm.data.member_ids || []).includes(Number(u.id));
                                    return (
                                        <label
                                            key={u.id}
                                            className={`flex items-center justify-between gap-2 rounded-lg border px-3 py-2 text-sm cursor-pointer ${
                                                checked ? 'border-primary bg-secondary/40' : 'border-border bg-card'
                                            }`}
                                        >
                                            <span>{u.name}</span>
                                            <input
                                                type="checkbox"
                                                checked={checked}
                                                onChange={() => toggleDeptMember(u.id)}
                                                className="h-4 w-4 accent-[#411550]"
                                            />
                                        </label>
                                    );
                                })}
                            </div>
                        </div>

                        <DialogFooter>
                            <Button type="button" variant="outline" onClick={() => setDeptModal({ open: false, dept: null })}>
                                {t('Cancel')}
                            </Button>
                            <Button type="submit">{t('Save Department')}</Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>

            {/* SOP Modal */}
            <Dialog open={sopModal.open} onOpenChange={(open) => !open && setSopModal({ open: false, sop: null })}>
                <DialogContent className="sm:max-w-lg">
                    <DialogHeader>
                        <DialogTitle>{sopModal.sop ? t('Edit SOP') : t('Add SOP')}</DialogTitle>
                        <DialogDescription>
                            {t('Write each checklist step on a new line.')}
                        </DialogDescription>
                    </DialogHeader>

                    <form onSubmit={submitSop} className="space-y-4">
                        <div className="space-y-1.5">
                            <Label htmlFor="sop-title">{t('SOP Title')}</Label>
                            <Input
                                id="sop-title"
                                value={sopForm.data.title}
                                onChange={(e) => sopForm.setData('title', e.target.value)}
                                placeholder={t('e.g. Confirming COD orders before dispatch')}
                                required
                            />
                        </div>

                        <div className="space-y-1.5">
                            <Label htmlFor="sop-dept">{t('Department')}</Label>
                            <select
                                id="sop-dept"
                                value={sopForm.data.department_id}
                                onChange={(e) => sopForm.setData('department_id', e.target.value)}
                                className="flex h-10 w-full rounded-lg border border-input bg-card px-3 py-2 text-sm text-foreground shadow-sm focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
                            >
                                <option value="">{t('All Departments')}</option>
                                {safeDepts.map((d) => (
                                    <option key={d.id} value={d.id}>
                                        {d.name}
                                    </option>
                                ))}
                            </select>
                        </div>

                        <div className="space-y-1.5">
                            <Label htmlFor="sop-steps">{t('Steps (one per line)')}</Label>
                            <Textarea
                                id="sop-steps"
                                rows={6}
                                value={sopForm.data.steps_text}
                                onChange={(e) => sopForm.setData('steps_text', e.target.value)}
                                placeholder={t('Check phone number format\nVerify delivery address\nMark confirmed in order list')}
                                required
                            />
                        </div>

                        <DialogFooter>
                            <Button type="button" variant="outline" onClick={() => setSopModal({ open: false, sop: null })}>
                                {t('Cancel')}
                            </Button>
                            <Button type="submit">{t('Save SOP')}</Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>
        </HrmShell>
    );
}
