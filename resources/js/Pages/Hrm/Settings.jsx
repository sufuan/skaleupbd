import { Head, router, useForm } from '@inertiajs/react';
import { useState } from 'react';
import { Banknote, Calendar, Clock, Lock, Plus, Save, Trash2 } from 'lucide-react';
import { confirmDialog } from '@/lib/confirm';
import AppLayout from '@/Layouts/AppLayout';
import { t } from '@/lib/i18n';

const DAYS = ['Saturday', 'Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday'];

function ToggleSwitch({ checked, onChange, disabled, label }) {
    return (
        <button
            type="button"
            role="switch"
            aria-checked={checked}
            aria-label={label}
            disabled={disabled}
            className={`hrm-switch${checked ? ' on' : ''}`}
            onClick={() => !disabled && onChange(!checked)}
        >
            <span className="hrm-switch-knob" />
        </button>
    );
}

export default function Settings({ settings = {}, holidays = [], can_manage = false }) {
    const [savedMsg, setSavedMsg] = useState('');
    const form = useForm({
        late_grace: settings.late_grace ?? 15,
        max_break: settings.max_break ?? 60,
        weekly_off: settings.weekly_off || 'Friday',
        require_checkin: Boolean(settings.require_checkin),
        auto_checkout: Boolean(settings.auto_checkout),
        payroll_enabled: Boolean(settings.payroll_enabled),
    });
    const hol = useForm({ date: '', name: '' });

    const delHoliday = async (id) => {
        if (await confirmDialog(t('Delete this holiday?'))) {
            router.delete(`/hrm/holidays/${id}`, { preserveScroll: true });
        }
    };

    const submitSettings = (e) => {
        e.preventDefault();
        form.post('/hrm/settings', {
            preserveScroll: true,
            onSuccess: () => {
                setSavedMsg(t('HR settings saved.'));
                setTimeout(() => setSavedMsg(''), 2500);
            },
        });
    };

    return (
        <AppLayout title={t('HR Settings')}>
            <Head title={t('HR Settings')} />
            <div className="sn-page hrm-page">
                <div className="sn-page-head">
                    <div>
                        <h1 className="sn-page-title">{t('HR Settings')}</h1>
                        <p className="sn-page-sub">{t('The attendance rules change from here. Only an Admin can change this page.')}</p>
                    </div>
                </div>

                {!can_manage && (
                    <div className="hrm-policy-banner warn">
                        <Lock size={16} strokeWidth={2} />
                        <div>
                            <b>{t('Read-only view')}</b>
                            <div>{t('Only the shop owner / admin can update attendance rules and holidays.')}</div>
                        </div>
                    </div>
                )}

                {savedMsg && <div className="hrm-inline-ok">{savedMsg}</div>}

                <form onSubmit={submitSettings} className="hrm-stack">
                    <div className="sn-card hrm-section-card">
                        <div className="hrm-card-head">
                            <div className="hrm-dept-title-wrap">
                                <span className="hrm-dept-ic"><Clock size={16} strokeWidth={1.9} /></span>
                                <div>
                                    <h4>{t('Attendance rules')}</h4>
                                    <p>{t('Grace period, break limits, and weekly holiday for your shop.')}</p>
                                </div>
                            </div>
                        </div>

                        <div className="hrm-form-grid three">
                            <div className="hrm-fld">
                                <label>{t('Late grace (minutes)')}</label>
                                <input
                                    className="sn-input"
                                    type="number"
                                    min="0"
                                    max="120"
                                    value={form.data.late_grace}
                                    onChange={(e) => form.setData('late_grace', e.target.value)}
                                    disabled={!can_manage}
                                    required
                                />
                                <span className="hrm-fld-hint">
                                    {t('Coming within this time after the Shift starts is not counted as late.')}
                                </span>
                            </div>
                            <div className="hrm-fld">
                                <label>{t('Maximum Break (minutes)')}</label>
                                <input
                                    className="sn-input"
                                    type="number"
                                    min="0"
                                    max="480"
                                    value={form.data.max_break}
                                    onChange={(e) => form.setData('max_break', e.target.value)}
                                    disabled={!can_manage}
                                    required
                                />
                            </div>
                            <div className="hrm-fld">
                                <label>{t('Weekly off')}</label>
                                <select
                                    className="sn-input"
                                    value={form.data.weekly_off}
                                    onChange={(e) => form.setData('weekly_off', e.target.value)}
                                    disabled={!can_manage}
                                >
                                    {DAYS.map((d) => <option key={d} value={d}>{t(d)}</option>)}
                                </select>
                            </div>
                        </div>

                        <div className="hrm-switch-list">
                            <div className="hrm-switch-item">
                                <div>
                                    <b>{t('Work blocked without Check-in')}</b>
                                    <p>{t('When on, staff cannot open any other page until they Check-in today. This rule does not apply to Admins.')}</p>
                                </div>
                                <ToggleSwitch
                                    checked={form.data.require_checkin}
                                    onChange={(v) => form.setData('require_checkin', v)}
                                    disabled={!can_manage}
                                    label={t('Work blocked without Check-in')}
                                />
                            </div>

                            <div className="hrm-switch-item">
                                <div>
                                    <b>{t('Auto Check-out')}</b>
                                    <p>{t('If there is still no Check-out 10 minutes after the Shift ends, the system checks out on its own.')}</p>
                                </div>
                                <ToggleSwitch
                                    checked={form.data.auto_checkout}
                                    onChange={(v) => form.setData('auto_checkout', v)}
                                    disabled={!can_manage}
                                    label={t('Auto Check-out')}
                                />
                            </div>
                        </div>

                        {can_manage && (
                            <div className="hrm-form-actions">
                                <button className="sn-btn sn-btn-primary" type="submit" disabled={form.processing}>
                                    <Save size={15} strokeWidth={2} /> {t('Save')}
                                </button>
                            </div>
                        )}
                    </div>

                    <div className="sn-card hrm-section-card">
                        <div className="hrm-card-head">
                            <div className="hrm-dept-title-wrap">
                                <span className="hrm-dept-ic green"><Banknote size={16} strokeWidth={1.9} /></span>
                                <div>
                                    <h4>{t('Payroll - salary accounts')}</h4>
                                    <p>{t('Connect monthly attendance directly to staff salary payout.')}</p>
                                </div>
                            </div>
                        </div>
                        <div className="hrm-switch-item no-border">
                            <div>
                                <b>{t('Turn on Payroll')}</b>
                                <p>
                                    {t('It is off now. Turning it on brings the Payroll menu into the sidebar - there, every month the salary account is made from Attendance, and the total becomes an expense in Finance. While off, salary keeps running through Finance expense entries as before.')}
                                </p>
                            </div>
                            <ToggleSwitch
                                checked={form.data.payroll_enabled}
                                onChange={(v) => form.setData('payroll_enabled', v)}
                                disabled={!can_manage}
                                label={t('Turn on Payroll')}
                            />
                        </div>
                        {can_manage && (
                            <div className="hrm-form-actions">
                                <button className="sn-btn sn-btn-primary" type="submit" disabled={form.processing}>
                                    <Save size={15} strokeWidth={2} /> {t('Save')}
                                </button>
                            </div>
                        )}
                    </div>
                </form>

                <div className="sn-card hrm-section-card">
                    <div className="hrm-card-head">
                        <div className="hrm-dept-title-wrap">
                            <span className="hrm-dept-ic blue"><Calendar size={16} strokeWidth={1.9} /></span>
                            <div>
                                <h4>{t('Holidays (of the year)')}</h4>
                                <p>{t('Public and shop holidays are excluded from monthly working days automatically.')}</p>
                            </div>
                        </div>
                    </div>

                    {holidays.length === 0 ? (
                        <p className="hrm-muted" style={{ fontSize: 13.5, margin: '8px 0 14px' }}>{t('No holiday added yet.')}</p>
                    ) : (
                        <div className="hrm-holiday-list">
                            {holidays.map((h) => (
                                <div key={h.id} className="hrm-holiday-row">
                                    <div className="hrm-holiday-info">
                                        <span className="hrm-holiday-date sn-mono">{h.date}</span>
                                        <b>{h.name}</b>
                                    </div>
                                    {can_manage && (
                                        <button
                                            type="button"
                                            className="sn-btn sn-btn-sm hrm-btn-bad"
                                            onClick={() => delHoliday(h.id)}
                                        >
                                            <Trash2 size={13} /> {t('Delete')}
                                        </button>
                                    )}
                                </div>
                            ))}
                        </div>
                    )}

                    {can_manage && Object.keys(hol.errors).length > 0 && (
                        <div className="hrm-policy-banner red" style={{ marginTop: 12 }}>
                            {Object.values(hol.errors)[0]}
                        </div>
                    )}

                    {can_manage && (
                        <form
                            className="hrm-leave-form"
                            style={{ marginTop: 16 }}
                            onSubmit={(e) => {
                                e.preventDefault();
                                hol.post('/hrm/holidays', {
                                    preserveScroll: true,
                                    onSuccess: () => hol.reset(),
                                });
                            }}
                        >
                            <div className="hrm-fld">
                                <label>{t('Date')}</label>
                                <input
                                    className="sn-input"
                                    type="date"
                                    value={hol.data.date}
                                    onChange={(e) => hol.setData('date', e.target.value)}
                                    required
                                />
                            </div>
                            <div className="hrm-fld hrm-fld-grow">
                                <label>{t('Day name')}</label>
                                <input
                                    className="sn-input"
                                    value={hol.data.name}
                                    onChange={(e) => hol.setData('name', e.target.value)}
                                    placeholder={t('e.g. Eid-ul-Fitr')}
                                    required
                                />
                            </div>
                            <button className="sn-btn sn-btn-primary" type="submit" disabled={hol.processing}>
                                <Plus size={15} /> {t('Add')}
                            </button>
                        </form>
                    )}
                </div>
            </div>
        </AppLayout>
    );
}
