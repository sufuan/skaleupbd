import { Head, router, useForm } from '@inertiajs/react';
import { useState } from 'react';
import {
    BookOpen,
    Building2,
    ChevronDown,
    ChevronUp,
    Edit3,
    Plus,
    Trash2,
    UserCheck,
    Users,
} from 'lucide-react';
import { confirmDialog } from '@/lib/confirm';
import AppLayout from '@/Layouts/AppLayout';
import { StaffAvatar } from './parts';
import { t } from '@/lib/i18n';

function MemberPicker({ options, selected, onToggle }) {
    if (!options || options.length === 0) {
        return <p className="hrm-muted" style={{ fontSize: 13 }}>{t('No active staff available to assign.')}</p>;
    }
    return (
        <div className="hrm-member-picker">
            {options.map((s) => {
                const on = selected.includes(s.id);
                return (
                    <label key={s.id} className={`hrm-member-opt${on ? ' on' : ''}`}>
                        <input type="checkbox" checked={on} onChange={() => onToggle(s.id)} />
                        <StaffAvatar name={s.name} size={24} />
                        <span>{s.name}</span>
                    </label>
                );
            })}
        </div>
    );
}

function toggleIn(list, id) {
    return list.includes(id) ? list.filter((x) => x !== id) : [...list, id];
}

function DeptCard({ dept, staffOptions, canManage }) {
    const [editing, setEditing] = useState(false);
    const form = useForm({
        name: dept.name,
        head_user_id: dept.head ? String(dept.head.id) : '',
        member_ids: (dept.members || []).map((m) => m.id),
    });

    const del = async () => {
        if (await confirmDialog(t('Delete this Department?'))) {
            router.delete(`/hrm/departments/${dept.id}`, { preserveScroll: true });
        }
    };

    const submit = (e) => {
        e.preventDefault();
        form.patch(`/hrm/departments/${dept.id}`, {
            preserveScroll: true,
            onSuccess: () => setEditing(false),
        });
    };

    return (
        <div className="sn-card hrm-dept-card">
            <div className="hrm-dept-head">
                <div className="hrm-dept-title-wrap">
                    <span className="hrm-dept-ic"><Building2 size={16} strokeWidth={1.9} /></span>
                    <div>
                        <h4>{dept.name}</h4>
                        <div className="hrm-dept-meta">
                            <UserCheck size={13} strokeWidth={2} />
                            <span>{t('Head:')} <b>{dept.head ? dept.head.name : t('Not set')}</b></span>
                            <span>·</span>
                            <span>{t(':count staff', { count: (dept.members || []).length })}</span>
                        </div>
                    </div>
                </div>
                {canManage && (
                    <div className="hrm-row-actions">
                        <button type="button" className="sn-btn sn-btn-sm" onClick={() => setEditing(!editing)}>
                            <Edit3 size={13} /> {editing ? t('Close') : t('Edit')}
                        </button>
                        <button type="button" className="sn-btn sn-btn-sm hrm-btn-bad" onClick={del}>
                            <Trash2 size={13} /> {t('Delete')}
                        </button>
                    </div>
                )}
            </div>

            <div className="hrm-member-chips">
                {(dept.members || []).map((m) => (
                    <span key={m.id} className="hrm-member-pill">
                        <StaffAvatar name={m.name} size={22} />
                        <span>{m.name}</span>
                    </span>
                ))}
                {(!dept.members || dept.members.length === 0) && (
                    <span className="hrm-muted" style={{ fontSize: 13 }}>{t('No staff assigned yet')}</span>
                )}
            </div>

            {editing && (
                <form className="hrm-inline-form" onSubmit={submit}>
                    <div className="hrm-form-grid">
                        <div className="hrm-fld">
                            <label>{t('Department name')}</label>
                            <input
                                className="sn-input"
                                value={form.data.name}
                                onChange={(e) => form.setData('name', e.target.value)}
                                required
                            />
                        </div>
                        <div className="hrm-fld">
                            <label>{t('Head (the person in charge)')}</label>
                            <select
                                className="sn-input"
                                value={form.data.head_user_id}
                                onChange={(e) => form.setData('head_user_id', e.target.value)}
                            >
                                <option value="">{t('- No one -')}</option>
                                {staffOptions.map((s) => (
                                    <option key={s.id} value={s.id}>{s.name}</option>
                                ))}
                            </select>
                        </div>
                    </div>
                    <div className="hrm-fld" style={{ marginTop: 12 }}>
                        <label>{t('Staff members')}</label>
                        <MemberPicker
                            options={staffOptions}
                            selected={form.data.member_ids}
                            onToggle={(id) => form.setData('member_ids', toggleIn(form.data.member_ids, id))}
                        />
                    </div>
                    <p className="hrm-note">
                        {t('One staff member stays in one Department only - bringing them here from another Department moves them out of there.')}
                    </p>
                    <div className="hrm-form-actions">
                        <button type="button" className="sn-btn sn-btn-sm" onClick={() => setEditing(false)}>{t('Cancel')}</button>
                        <button className="sn-btn sn-btn-primary sn-btn-sm" type="submit" disabled={form.processing}>{t('Save')}</button>
                    </div>
                </form>
            )}
        </div>
    );
}

function SopCard({ sop, departments, canManage }) {
    const [editing, setEditing] = useState(false);
    const [open, setOpen] = useState(false);
    const steps = Array.isArray(sop.steps) ? sop.steps : [];
    const form = useForm({
        title: sop.title,
        department_id: sop.department_id ? String(sop.department_id) : '',
        steps_text: steps.join('\n'),
    });

    const del = async () => {
        if (await confirmDialog(t('Delete this SOP?'))) {
            router.delete(`/hrm/sops/${sop.id}`, { preserveScroll: true });
        }
    };

    const submit = (e) => {
        e.preventDefault();
        form.patch(`/hrm/sops/${sop.id}`, {
            preserveScroll: true,
            onSuccess: () => setEditing(false),
        });
    };

    return (
        <div className="sn-card hrm-sop-card">
            <div className="hrm-dept-head">
                <div className="hrm-dept-title-wrap">
                    <span className="hrm-dept-ic blue"><BookOpen size={16} strokeWidth={1.9} /></span>
                    <div>
                        <h4>{sop.title}</h4>
                        <div className="hrm-dept-meta">
                            <span>{sop.department_name || t('All Departments')}</span>
                            <span>·</span>
                            <span>{t(':count steps', { count: steps.length })}</span>
                        </div>
                    </div>
                </div>
                <div className="hrm-row-actions">
                    <button type="button" className="sn-btn sn-btn-sm" onClick={() => setOpen(!open)}>
                        {open ? <ChevronUp size={14} /> : <ChevronDown size={14} />}
                        {open ? t('Hide steps') : t('See steps (:count)', { count: steps.length })}
                    </button>
                    {canManage && (
                        <button type="button" className="sn-btn sn-btn-sm" onClick={() => setEditing(!editing)}>
                            <Edit3 size={13} /> {t('Edit')}
                        </button>
                    )}
                    {canManage && (
                        <button type="button" className="sn-btn sn-btn-sm hrm-btn-bad" onClick={del}>
                            <Trash2 size={13} /> {t('Delete')}
                        </button>
                    )}
                </div>
            </div>

            {open && (
                <ol className="hrm-sop-steps">
                    {steps.map((s, i) => <li key={i}>{s}</li>)}
                </ol>
            )}

            {editing && (
                <form className="hrm-inline-form" onSubmit={submit}>
                    <div className="hrm-form-grid">
                        <div className="hrm-fld">
                            <label>{t('SOP name')}</label>
                            <input
                                className="sn-input"
                                value={form.data.title}
                                onChange={(e) => form.setData('title', e.target.value)}
                                required
                            />
                        </div>
                        <div className="hrm-fld">
                            <label>{t('Department')}</label>
                            <select
                                className="sn-input"
                                value={form.data.department_id}
                                onChange={(e) => form.setData('department_id', e.target.value)}
                            >
                                <option value="">{t('All Departments')}</option>
                                {departments.map((d) => <option key={d.id} value={d.id}>{d.name}</option>)}
                            </select>
                        </div>
                    </div>
                    <div className="hrm-fld" style={{ marginTop: 12 }}>
                        <label>{t('Steps (one step per line)')}</label>
                        <textarea
                            className="sn-input hrm-textarea"
                            rows={5}
                            value={form.data.steps_text}
                            onChange={(e) => form.setData('steps_text', e.target.value)}
                            required
                        />
                    </div>
                    <div className="hrm-form-actions">
                        <button type="button" className="sn-btn sn-btn-sm" onClick={() => setEditing(false)}>{t('Cancel')}</button>
                        <button className="sn-btn sn-btn-primary sn-btn-sm" type="submit" disabled={form.processing}>{t('Save')}</button>
                    </div>
                </form>
            )}
        </div>
    );
}

export default function Departments({ departments = [], sops = [], staff_options = [], can_manage = false }) {
    const [showNewDept, setShowNewDept] = useState(false);
    const [showNewSop, setShowNewSop] = useState(false);
    const deptForm = useForm({ name: '', head_user_id: '', member_ids: [] });
    const sopForm = useForm({ title: '', department_id: '', steps_text: '' });

    return (
        <AppLayout title={t('Departments & SOP')}>
            <Head title={t('Departments & SOP')} />
            <div className="sn-page hrm-page">
                <div className="sn-page-head">
                    <div>
                        <h1 className="sn-page-title">{t('Departments & SOP')}</h1>
                        <p className="sn-page-sub">{t('Who works in which team, and the rules (SOP) for every job - all here.')}</p>
                    </div>
                    {can_manage && (
                        <div className="hrm-head-actions">
                            <button type="button" className="sn-btn sn-btn-primary" onClick={() => setShowNewDept((v) => !v)}>
                                <Plus size={15} strokeWidth={2.2} /> {t('New Department')}
                            </button>
                            <button type="button" className="sn-btn" onClick={() => setShowNewSop((v) => !v)}>
                                <BookOpen size={15} strokeWidth={1.9} /> {t('New SOP')}
                            </button>
                        </div>
                    )}
                </div>

                {can_manage && showNewDept && (
                    <div className="sn-card hrm-section-card hrm-accent-card">
                        <div className="hrm-card-head">
                            <div>
                                <h4>{t('New Department')}</h4>
                                <p>{t('Group staff into a team and assign a department head.')}</p>
                            </div>
                        </div>
                        <form
                            onSubmit={(e) => {
                                e.preventDefault();
                                deptForm.post('/hrm/departments', {
                                    preserveScroll: true,
                                    onSuccess: () => { deptForm.reset(); setShowNewDept(false); },
                                });
                            }}
                        >
                            <div className="hrm-form-grid">
                                <div className="hrm-fld">
                                    <label>{t('Department name')}</label>
                                    <input
                                        className="sn-input"
                                        value={deptForm.data.name}
                                        onChange={(e) => deptForm.setData('name', e.target.value)}
                                        placeholder={t('e.g. Delivery Team')}
                                        required
                                    />
                                </div>
                                <div className="hrm-fld">
                                    <label>{t('Head (the person in charge)')}</label>
                                    <select
                                        className="sn-input"
                                        value={deptForm.data.head_user_id}
                                        onChange={(e) => deptForm.setData('head_user_id', e.target.value)}
                                    >
                                        <option value="">{t('- No one -')}</option>
                                        {staff_options.map((s) => <option key={s.id} value={s.id}>{s.name}</option>)}
                                    </select>
                                </div>
                            </div>
                            <div className="hrm-fld" style={{ marginTop: 12 }}>
                                <label>{t('Staff members')}</label>
                                <MemberPicker
                                    options={staff_options}
                                    selected={deptForm.data.member_ids}
                                    onToggle={(id) => deptForm.setData('member_ids', toggleIn(deptForm.data.member_ids, id))}
                                />
                            </div>
                            <div className="hrm-form-actions">
                                <button type="button" className="sn-btn sn-btn-sm" onClick={() => setShowNewDept(false)}>{t('Cancel')}</button>
                                <button className="sn-btn sn-btn-primary" type="submit" disabled={deptForm.processing}>{t('Add Department')}</button>
                            </div>
                        </form>
                    </div>
                )}

                {departments.length === 0 ? (
                    <div className="sn-card hrm-empty-card">
                        <Users size={26} strokeWidth={1.6} />
                        <h4>{t('No departments created yet')}</h4>
                        <p>{t('Organize your call staff, packers, and delivery helpers into clear teams.')}</p>
                        {can_manage && (
                            <button type="button" className="sn-btn sn-btn-primary" onClick={() => setShowNewDept(true)}>
                                <Plus size={15} /> {t('New Department')}
                            </button>
                        )}
                    </div>
                ) : (
                    <div className="hrm-dept-grid">
                        {departments.map((d) => (
                            <DeptCard key={d.id} dept={d} staffOptions={staff_options} canManage={can_manage} />
                        ))}
                    </div>
                )}

                <div className="hrm-subhead">
                    <div>
                        <h2>{t('SOP - work rules')}</h2>
                        <p>{t('How every job is done, written step by step. A new staff member reads this and understands the work.')}</p>
                    </div>
                    {can_manage && (
                        <button type="button" className="sn-btn sn-btn-sm" onClick={() => setShowNewSop((v) => !v)}>
                            <Plus size={14} /> {t('New SOP')}
                        </button>
                    )}
                </div>

                {can_manage && showNewSop && (
                    <div className="sn-card hrm-section-card hrm-accent-card">
                        <div className="hrm-card-head">
                            <div>
                                <h4>{t('New SOP')}</h4>
                                <p>{t('Write clear step-by-step instructions for your team.')}</p>
                            </div>
                        </div>
                        <form
                            onSubmit={(e) => {
                                e.preventDefault();
                                sopForm.post('/hrm/sops', {
                                    preserveScroll: true,
                                    onSuccess: () => { sopForm.reset(); setShowNewSop(false); },
                                });
                            }}
                        >
                            <div className="hrm-form-grid">
                                <div className="hrm-fld">
                                    <label>{t('SOP name')}</label>
                                    <input
                                        className="sn-input"
                                        value={sopForm.data.title}
                                        onChange={(e) => sopForm.setData('title', e.target.value)}
                                        placeholder={t('e.g. Rules for giving a refund')}
                                        required
                                    />
                                </div>
                                <div className="hrm-fld">
                                    <label>{t('Department')}</label>
                                    <select
                                        className="sn-input"
                                        value={sopForm.data.department_id}
                                        onChange={(e) => sopForm.setData('department_id', e.target.value)}
                                    >
                                        <option value="">{t('All Departments')}</option>
                                        {departments.map((d) => <option key={d.id} value={d.id}>{d.name}</option>)}
                                    </select>
                                </div>
                            </div>
                            <div className="hrm-fld" style={{ marginTop: 12 }}>
                                <label>{t('Steps (one step per line)')}</label>
                                <textarea
                                    className="sn-input hrm-textarea"
                                    rows={4}
                                    value={sopForm.data.steps_text}
                                    onChange={(e) => sopForm.setData('steps_text', e.target.value)}
                                    required
                                />
                            </div>
                            <div className="hrm-form-actions">
                                <button type="button" className="sn-btn sn-btn-sm" onClick={() => setShowNewSop(false)}>{t('Cancel')}</button>
                                <button className="sn-btn sn-btn-primary" type="submit" disabled={sopForm.processing}>{t('Add SOP')}</button>
                            </div>
                        </form>
                    </div>
                )}

                {sops.length === 0 ? (
                    <div className="sn-card hrm-empty-card">
                        <BookOpen size={24} strokeWidth={1.6} />
                        <h4>{t('No SOP written yet')}</h4>
                        <p>{t('Add packing, calling, or return rules so every team member follows the same standard.')}</p>
                    </div>
                ) : (
                    <div className="hrm-sop-list">
                        {sops.map((s) => (
                            <SopCard key={s.id} sop={s} departments={departments} canManage={can_manage} />
                        ))}
                    </div>
                )}
            </div>
        </AppLayout>
    );
}
