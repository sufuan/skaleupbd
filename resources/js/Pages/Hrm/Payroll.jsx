import { Head, router, useForm, usePage } from '@inertiajs/react';
import { useEffect, useMemo, useState } from 'react';
import {
    AlertTriangle,
    Banknote,
    Calculator,
    CheckCircle2,
    Edit3,
    FileText,
    Lock,
    Printer,
    Wallet,
    X,
} from 'lucide-react';
import { confirmDialog } from '@/lib/confirm';
import AppLayout from '@/Layouts/AppLayout';
import { StaffAvatar, fmt } from './parts';
import { t } from '@/lib/i18n';
import { computePayrollNet, evaluatePayrollMonth, formatMonthLabel } from '@/lib/step10Modules';

function PayslipModal({ item, month, status, shopName, locale, onClose }) {
    if (!item) return null;
    const printNow = () => {
        if (typeof window !== 'undefined' && typeof window.print === 'function') {
            window.print();
        }
    };
    return (
        <div className="hrm-modal-overlay" role="presentation" onClick={onClose}>
            <div
                className="hrm-payslip-modal"
                role="dialog"
                aria-modal="true"
                aria-label={t('Payslip - :name', { name: item.name })}
                onClick={(e) => e.stopPropagation()}
            >
                <div className="hrm-payslip-actions no-print">
                    <button type="button" className="sn-btn sn-btn-primary sn-btn-sm" onClick={printNow}>
                        <Printer size={14} strokeWidth={2} /> {t('Print Payslip')}
                    </button>
                    <button type="button" className="sn-btn sn-btn-sm" onClick={onClose} aria-label={t('Close')}>
                        <X size={15} />
                    </button>
                </div>

                <div className="hrm-payslip-sheet">
                    <div className="hrm-payslip-header">
                        <div>
                            <div className="hrm-payslip-shop">{shopName || 'Scalenow Bd Shop'}</div>
                            <div className="hrm-payslip-doc">{t('Salary Payslip')} · {formatMonthLabel(month, locale)}</div>
                        </div>
                        <span className={`hrm-chip ${status === 'paid' ? 'green' : 'amber'}`}>
                            {status === 'paid' ? t('Paid') : t('Draft')}
                        </span>
                    </div>

                    <div className="hrm-payslip-emp">
                        <StaffAvatar name={item.name} size={40} />
                        <div>
                            <div className="hrm-payslip-name">{item.name}</div>
                            <div className="hrm-payslip-meta">
                                {item.department ? `${item.department} · ` : ''}
                                {t('Working days: :wd days · Absent: :ad days', {
                                    wd: item.working_days,
                                    ad: item.absent_days,
                                })}
                            </div>
                        </div>
                    </div>

                    <div className="hrm-payslip-lines">
                        <div>
                            <span>{t('Basic salary')}</span>
                            <b className="sn-mono">{fmt(item.basic)}</b>
                        </div>
                        <div className="deduct">
                            <span>{t('Absence cut')} ({item.absent_days} {t('days')})</span>
                            <b className="sn-mono">− {fmt(item.absent_cut)}</b>
                        </div>
                        <div className="deduct">
                            <span>{t('Advance cut')}</span>
                            <b className="sn-mono">− {fmt(item.advance_cut)}</b>
                        </div>
                        <div>
                            <span>{t('Other additions/cuts')}</span>
                            <b className="sn-mono">
                                {Number(item.other_adjust) >= 0 ? '+ ' : '− '}
                                {fmt(Math.abs(item.other_adjust || 0))}
                            </b>
                        </div>
                        <div className="total">
                            <span>{t('Net salary')}</span>
                            <b className="sn-mono">{fmt(item.net)}</b>
                        </div>
                    </div>

                    <div className="hrm-payslip-signs">
                        <div>
                            <div className="hrm-sign-line" />
                            <span>{t('Employer signature')}</span>
                        </div>
                        <div>
                            <div className="hrm-sign-line" />
                            <span>{t('Employee signature')}</span>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    );
}

function ItemRow({ item, runStatus, canManage, onOpenSlip, onLocalUpdate }) {
    const [editing, setEditing] = useState(false);
    const form = useForm({
        advance_cut: item.advance_cut ?? 0,
        other_adjust: item.other_adjust ?? 0,
    });
    const editable = runStatus === 'draft' && canManage;

    const previewNet = computePayrollNet({
        basic: item.basic,
        absent_cut: item.absent_cut,
        advance_cut: form.data.advance_cut,
        other_adjust: form.data.other_adjust,
    });

    const saveItem = (e) => {
        e.preventDefault();
        form.patch(`/hrm/payroll/items/${item.id}`, {
            preserveScroll: true,
            onSuccess: () => {
                onLocalUpdate?.(item.id, Number(form.data.advance_cut) || 0, Number(form.data.other_adjust) || 0);
                setEditing(false);
            },
        });
    };

    return (
        <>
            <tr>
                <td>
                    <div className="hrm-person-cell">
                        <StaffAvatar name={item.name} size={32} />
                        <div>
                            <div className="hrm-person-name">{item.name}</div>
                            {item.department && <div className="hrm-person-sub">{item.department}</div>}
                        </div>
                    </div>
                </td>
                <td className="num sn-mono">{fmt(item.basic)}</td>
                <td className="num sn-mono">{item.absent_days} {t('days')}</td>
                <td className="num sn-mono" style={{ color: Number(item.absent_cut) > 0 ? 'var(--bad)' : undefined }}>
                    − {fmt(item.absent_cut)}
                </td>
                <td className="num sn-mono">{fmt(item.advance_cut)}</td>
                <td className="num sn-mono">
                    {Number(item.other_adjust) >= 0 ? '+ ' : '− '}
                    {fmt(Math.abs(item.other_adjust || 0))}
                </td>
                <td className="num sn-mono" style={{ fontWeight: 700 }}>{fmt(item.net)}</td>
                <td>
                    <div className="hrm-row-actions">
                        {editable && (
                            <button type="button" className="sn-btn sn-btn-sm" onClick={() => setEditing(!editing)}>
                                <Edit3 size={13} /> {editing ? t('Close') : t('Adjust')}
                            </button>
                        )}
                        <button type="button" className="sn-btn sn-btn-sm" onClick={() => onOpenSlip(item)}>
                            <FileText size={13} /> {t('Payslip')}
                        </button>
                    </div>
                </td>
            </tr>
            {editable && editing && (
                <tr className="hrm-edit-subrow">
                    <td colSpan={8}>
                        <form className="hrm-payroll-edit" onSubmit={saveItem}>
                            <div className="hrm-fld">
                                <label>{t(':name - Advance cut (৳)', { name: item.name })}</label>
                                <input
                                    className="sn-input"
                                    type="number"
                                    min="0"
                                    step="any"
                                    value={form.data.advance_cut}
                                    onChange={(e) => form.setData('advance_cut', e.target.value)}
                                />
                            </div>
                            <div className="hrm-fld">
                                <label>{t('Other additions/cuts (৳)')}</label>
                                <input
                                    className="sn-input"
                                    type="number"
                                    step="any"
                                    value={form.data.other_adjust}
                                    onChange={(e) => form.setData('other_adjust', e.target.value)}
                                />
                            </div>
                            <div className="hrm-net-preview">
                                <span>{t('New net payable')}</span>
                                <b className="sn-mono">{fmt(previewNet)}</b>
                            </div>
                            <button className="sn-btn sn-btn-primary sn-btn-sm" type="submit" disabled={form.processing}>
                                {t('Change the account')}
                            </button>
                        </form>
                    </td>
                </tr>
            )}
        </>
    );
}

export default function Payroll({ month = '', run = null, runs = [], accounts = [], can_manage = false }) {
    const page = usePage();
    const locale = page.props?.locale || 'en';
    const shopName = page.props?.workspace?.name || page.props?.business?.name || 'Ruposhi Fashion';

    const [m, setM] = useState(month);
    const [activeRun, setActiveRun] = useState(run);
    const [slipItem, setSlipItem] = useState(null);

    useEffect(() => {
        if (month) setM(month);
    }, [month]);

    useEffect(() => {
        setActiveRun(run);
    }, [run]);

    const build = useForm({ month: m });
    const pay = useForm({ account_id: accounts[0]?.id || '' });

    const monthPolicy = useMemo(() => evaluatePayrollMonth(m), [m]);
    const canPaySelectedMonth = monthPolicy.payable;
    const activeRunMonth = activeRun?.month || month;
    const visibleRun = activeRun && activeRunMonth === m ? activeRun : null;

    const handleLocalUpdate = (itemId, adv, adj) => {
        setActiveRun((prev) => {
            if (!prev) return prev;
            const nextItems = prev.items.map((it) => {
                if (it.id !== itemId) return it;
                const net = computePayrollNet({
                    basic: it.basic,
                    absent_cut: it.absent_cut,
                    advance_cut: adv,
                    other_adjust: adj,
                });
                return { ...it, advance_cut: adv, other_adjust: adj, net };
            });
            const nextTotal = nextItems.reduce((sum, it) => sum + (Number(it.net) || 0), 0);
            return { ...prev, items: nextItems, total: nextTotal };
        });
    };

    const doPay = async (e) => {
        e.preventDefault();
        if (!canPaySelectedMonth || !activeRun) return;
        if (
            await confirmDialog(
                t('A total of :total will become an expense entry in Finance. Salary paid?', {
                    total: fmt(activeRun.total),
                }),
            )
        ) {
            pay.post(`/hrm/payroll/${activeRun.id}/pay`, {
                preserveScroll: true,
                onSuccess: () => {
                    setActiveRun((prev) => (prev ? { ...prev, status: 'paid' } : prev));
                },
            });
        }
    };

    const totalBasic = useMemo(
        () => (visibleRun?.items || []).reduce((s, i) => s + (Number(i.basic) || 0), 0),
        [visibleRun],
    );
    const totalDeductions = useMemo(
        () =>
            (visibleRun?.items || []).reduce(
                (s, i) => s + (Number(i.absent_cut) || 0) + (Number(i.advance_cut) || 0),
                0,
            ),
        [visibleRun],
    );

    return (
        <AppLayout title={t('Payroll')}>
            <Head title={t('Payroll')} />
            <div className="sn-page hrm-page">
                <div className="sn-page-head">
                    <div>
                        <h1 className="sn-page-title">{t('Payroll - salary accounts')}</h1>
                        <p className="sn-page-sub">
                            {t('Pick a month and the account is made on its own by looking at absences in Attendance. When the salary is paid, the total amount becomes one entry in Finance.')}
                        </p>
                    </div>
                </div>

                {!can_manage && (
                    <div className="hrm-policy-banner warn">
                        <Lock size={16} strokeWidth={2} />
                        <div>
                            <b>{t('Owner / HR Manager access required')}</b>
                            <div>{t('Only the shop owner or authorized HR manager can calculate, edit, or pay monthly salaries.')}</div>
                        </div>
                    </div>
                )}

                <div className="sn-card hrm-section-card">
                    <form
                        className="hrm-payroll-bar"
                        onSubmit={(e) => {
                            e.preventDefault();
                            build.setData('month', m);
                            router.post('/hrm/payroll/build', { month: m }, { preserveScroll: true });
                        }}
                    >
                        <div className="hrm-fld">
                            <label>{t('Month')}</label>
                            <input
                                className="sn-input"
                                type="month"
                                value={m}
                                onChange={(e) => setM(e.target.value)}
                                required
                            />
                        </div>
                        <button
                            type="button"
                            className="sn-btn"
                            onClick={() => router.get('/hrm/payroll', { month: m })}
                        >
                            {t('View')}
                        </button>
                        {can_manage && (
                            <button
                                className="sn-btn sn-btn-primary"
                                type="submit"
                                disabled={!canPaySelectedMonth}
                                title={!canPaySelectedMonth ? t('Current or future months cannot be finalized yet') : undefined}
                            >
                                <Calculator size={15} strokeWidth={2} />
                                {activeRun && activeRun.status === 'draft' ? t('Calculate again') : t('Make the account')}
                            </button>
                        )}
                    </form>

                    {!canPaySelectedMonth && (
                        <div className="hrm-policy-banner red" role="alert">
                            <AlertTriangle size={16} strokeWidth={2} />
                            <div>
                                <b>
                                    {monthPolicy.relation === 'current'
                                        ? t('Current month cannot be paid yet')
                                        : t('Future month cannot be paid')}
                                </b>
                                <div>
                                    {t('Salary is only finalized and paid after a month finishes, so all attendance absences and advances are complete. Select a completed past month to pay.')}
                                </div>
                            </div>
                        </div>
                    )}

                    <p className="hrm-note">
                        {t("The absence account is made over the whole month's working days - so the account comes out right when it is made at the end of the month.")}
                    </p>

                    {runs.length > 0 && (
                        <div className="hrm-runs-strip">
                            {runs.map((r) => (
                                <button
                                    key={r.month}
                                    type="button"
                                    className={`hrm-run-pill${r.month === m ? ' act' : ''}`}
                                    onClick={() => {
                                        setM(r.month);
                                        router.get('/hrm/payroll', { month: r.month });
                                    }}
                                >
                                    <span className="sn-mono">{formatMonthLabel(r.month, locale)}</span>
                                    <b className="sn-mono">{fmt(r.total)}</b>
                                    <span className={`hrm-dot ${r.status === 'paid' ? 'green' : 'amber'}`} />
                                    <span>{r.status === 'paid' ? t('Paid') : t('Draft')}</span>
                                </button>
                            ))}
                        </div>
                    )}
                </div>

                {!visibleRun && (
                    <div className="sn-card hrm-empty-card">
                        <Banknote size={28} strokeWidth={1.6} />
                        <h4>
                            {canPaySelectedMonth
                                ? t('No payroll calculated for this month')
                                : t('Payroll cannot be created for :month yet', { month: formatMonthLabel(m, locale) })}
                        </h4>
                        <p>
                            {canPaySelectedMonth
                                ? t('The account for this month has not been made yet. Pick a month above and press "Make the account". Only the staff whose monthly salary is set in Settings → Staff & Roles come into this account.')
                                : t('Salary is only finalized and paid after a month finishes, so all attendance absences and advances are complete. Select a completed past month to pay.')}
                        </p>
                    </div>
                )}

                {visibleRun && (
                    <>
                        <div className="hrm-kpi-grid three">
                            <div className="sn-card hrm-kpi">
                                <div className="hrm-kpi-top">
                                    <span className="hrm-kpi-lbl">{t('Total basic salary')}</span>
                                    <span className="hrm-kpi-ic violet"><Wallet size={16} /></span>
                                </div>
                                <div className="hrm-kpi-val sn-mono">{fmt(totalBasic)}</div>
                                <div className="hrm-kpi-sub">{t(':count staff in this payroll', { count: visibleRun.items.length })}</div>
                            </div>
                            <div className="sn-card hrm-kpi">
                                <div className="hrm-kpi-top">
                                    <span className="hrm-kpi-lbl">{t('Total deductions')}</span>
                                    <span className="hrm-kpi-ic red"><AlertTriangle size={16} /></span>
                                </div>
                                <div className="hrm-kpi-val red sn-mono">− {fmt(totalDeductions)}</div>
                                <div className="hrm-kpi-sub">{t('Absences + salary advances')}</div>
                            </div>
                            <div className="sn-card hrm-kpi">
                                <div className="hrm-kpi-top">
                                    <span className="hrm-kpi-lbl">{t('Net payable')}</span>
                                    <span className="hrm-kpi-ic green"><Banknote size={16} /></span>
                                </div>
                                <div className="hrm-kpi-val green sn-mono">{fmt(visibleRun.total)}</div>
                                <div className="hrm-kpi-sub">
                                    {visibleRun.status === 'paid' ? t('Salary paid & logged in Finance') : t('Draft - not paid yet')}
                                </div>
                            </div>
                        </div>

                        <div className="sn-card hrm-section-card" style={{ padding: 0, overflow: 'hidden' }}>
                            <div className="hrm-payroll-head">
                                <div>
                                    <h4>{t(':month - Total :total', { month: formatMonthLabel(activeRunMonth, locale), total: fmt(visibleRun.total) })}</h4>
                                    <p>{t('Click Payslip on any staff row to preview or print their monthly slip.')}</p>
                                </div>
                                {visibleRun.status === 'paid' ? (
                                    <span className="hrm-chip green">
                                        <CheckCircle2 size={13} strokeWidth={2.2} /> {t('Salary paid')}
                                    </span>
                                ) : (
                                    <span className="hrm-chip amber">{t('Draft - not paid yet')}</span>
                                )}
                            </div>

                            <div className="hrm-tbl-desktop">
                                <table className="sn-table hrm-table">
                                    <thead>
                                        <tr>
                                            <th>{t('Name')}</th>
                                            <th className="num">{t('Basic salary')}</th>
                                            <th className="num">{t('Absent')}</th>
                                            <th className="num">{t('Absence cut')}</th>
                                            <th className="num">{t('Advance cut')}</th>
                                            <th className="num">{t('Other')}</th>
                                            <th className="num">{t('Net')}</th>
                                            <th>{t('Actions')}</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        {visibleRun.items.map((i) => (
                                            <ItemRow
                                                key={i.id}
                                                item={i}
                                                runStatus={visibleRun.status}
                                                canManage={can_manage}
                                                onOpenSlip={setSlipItem}
                                                onLocalUpdate={handleLocalUpdate}
                                            />
                                        ))}
                                        {visibleRun.items.length === 0 && (
                                            <tr>
                                                <td colSpan={8} className="hrm-empty-cell">
                                                    {t('No one has a monthly salary set - go to Settings → Staff & Roles and set the salaries.')}
                                                </td>
                                            </tr>
                                        )}
                                    </tbody>
                                </table>
                            </div>

                            <div className="hrm-mob-list" style={{ padding: 14 }}>
                                {visibleRun.items.map((i) => (
                                    <div key={i.id} className="hrm-mob-card">
                                        <div className="hrm-mob-top">
                                            <div className="hrm-person-cell">
                                                <StaffAvatar name={i.name} size={34} />
                                                <div>
                                                    <div className="hrm-person-name">{i.name}</div>
                                                    <div className="hrm-person-sub">{i.department || ''}</div>
                                                </div>
                                            </div>
                                            <b className="sn-mono" style={{ fontSize: 15 }}>{fmt(i.net)}</b>
                                        </div>
                                        <div className="hrm-mob-grid">
                                            <div><span>{t('Basic salary')}</span><b className="sn-mono">{fmt(i.basic)}</b></div>
                                            <div><span>{t('Absent')}</span><b className="sn-mono">{i.absent_days} {t('days')} (−{fmt(i.absent_cut)})</b></div>
                                            <div><span>{t('Advance cut')}</span><b className="sn-mono">−{fmt(i.advance_cut)}</b></div>
                                            <div><span>{t('Other')}</span><b className="sn-mono">{Number(i.other_adjust) >= 0 ? '+' : '−'}{fmt(Math.abs(i.other_adjust || 0))}</b></div>
                                        </div>
                                        <div className="hrm-mob-foot">
                                            <button type="button" className="sn-btn sn-btn-sm" onClick={() => setSlipItem(i)}>
                                                <Printer size={13} /> {t('Payslip')}
                                            </button>
                                        </div>
                                    </div>
                                ))}
                            </div>

                            {visibleRun.status === 'draft' && can_manage && visibleRun.items.length > 0 && (
                                <form className="hrm-pay-footer" onSubmit={doPay}>
                                    <div className="hrm-fld hrm-fld-grow">
                                        <label>{t('From which Account will the salary go')}</label>
                                        <select
                                            className="sn-input"
                                            value={pay.data.account_id}
                                            onChange={(e) => pay.setData('account_id', e.target.value)}
                                            required
                                            disabled={!canPaySelectedMonth}
                                        >
                                            {accounts.map((a) => (
                                                <option key={a.id} value={a.id}>{a.name}</option>
                                            ))}
                                        </select>
                                    </div>
                                    <button
                                        className="sn-btn sn-btn-primary"
                                        type="submit"
                                        disabled={pay.processing || !canPaySelectedMonth}
                                    >
                                        <Banknote size={15} strokeWidth={2} />
                                        {canPaySelectedMonth ? t('Salary is paid') : t('Month not finished yet')}
                                    </button>
                                </form>
                            )}
                        </div>
                    </>
                )}
            </div>

            <PayslipModal
                item={slipItem}
                month={activeRunMonth}
                status={visibleRun?.status}
                shopName={shopName}
                locale={locale}
                onClose={() => setSlipItem(null)}
            />
        </AppLayout>
    );
}
