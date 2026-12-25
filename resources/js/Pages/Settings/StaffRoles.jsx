import { router, useForm } from '@inertiajs/react';
import { useState } from 'react';
import {
    Check,
    KeyRound,
    Pencil,
    Plus,
    Shield,
    Trash2,
    UserPlus,
    Users,
    X,
} from 'lucide-react';
import { t } from '@/lib/i18n';
import { confirmDialog } from '@/lib/confirm';

const ACTION_LABELS = { view: 'View', edit: 'Create & Edit', delete: 'Delete', export: 'Export' };

function initials(name) {
    return String(name || 'S')
        .trim()
        .split(/\s+/)
        .slice(0, 2)
        .map((w) => w[0]?.toUpperCase() || '')
        .join('') || 'S';
}

function TickGrid({ modules, actions, ticks, onToggle, onToggleRow }) {
    return (
        <div className="sx-table-wrap">
            <table className="sx-table">
                <thead>
                    <tr>
                        <th>{t('Module')}</th>
                        {actions.map((a) => (
                            <th key={a} style={{ textAlign: 'center', width: 112 }}>{t(ACTION_LABELS[a])}</th>
                        ))}
                        <th style={{ textAlign: 'center', width: 84 }}>{t('All')}</th>
                    </tr>
                </thead>
                <tbody>
                    {modules.map((m) => {
                        const rowAll = !m.owner_only && actions.every((a) => !!ticks?.[m.key]?.[a]);
                        return (
                            <tr key={m.key}>
                                <td>
                                    <span style={{ fontWeight: 500 }}>{t(m.label)}</span>
                                </td>
                                {actions.map((a) => (
                                    <td key={a} style={{ textAlign: 'center' }}>
                                        {m.owner_only ? (
                                            <span className="sx-pill is-muted">{t('Owner only')}</span>
                                        ) : (
                                            <button
                                                type="button"
                                                role="checkbox"
                                                aria-checked={!!ticks?.[m.key]?.[a]}
                                                aria-label={`${t(m.label)} ${t(ACTION_LABELS[a])}`}
                                                className={`sx-check ${ticks?.[m.key]?.[a] ? 'is-checked' : ''}`}
                                                onClick={() => onToggle(m.key, a)}
                                            >
                                                {ticks?.[m.key]?.[a] && <Check size={12} strokeWidth={3} aria-hidden="true" />}
                                            </button>
                                        )}
                                    </td>
                                ))}
                                <td style={{ textAlign: 'center' }}>
                                    {!m.owner_only && (
                                        <button
                                            type="button"
                                            className="sx-link-btn"
                                            onClick={() => onToggleRow(m.key, !rowAll)}
                                        >
                                            {rowAll ? t('Clear') : t('All')}
                                        </button>
                                    )}
                                </td>
                            </tr>
                        );
                    })}
                </tbody>
            </table>
        </div>
    );
}

function emptyTicks(modules) {
    const out = {};
    modules.forEach((m) => {
        if (!m.owner_only) out[m.key] = { view: false, edit: false, delete: false, export: false };
    });
    return out;
}

function RoleForm({ modules, actions, role = null, onDone }) {
    const form = useForm({
        name: role?.name || '',
        ticks: role ? { ...emptyTicks(modules), ...role.ticks } : emptyTicks(modules),
    });

    const toggle = (key, action) => {
        const next = {
            ...form.data.ticks,
            [key]: { ...form.data.ticks[key], [action]: !form.data.ticks[key]?.[action] },
        };
        form.setData('ticks', next);
    };

    const toggleRow = (key, value) => {
        const row = {};
        actions.forEach((a) => { row[a] = value; });
        form.setData('ticks', { ...form.data.ticks, [key]: row });
    };

    const save = (e) => {
        e.preventDefault();
        const opts = { preserveScroll: true, onSuccess: () => { form.reset(); onDone && onDone(); } };
        if (role) form.patch(`/settings/staff-roles/${role.id}`, opts);
        else form.post('/settings/staff-roles', opts);
    };

    return (
        <form onSubmit={save} className="sx-inline-panel">
            <div className="sx-grid-2" style={{ marginBottom: 14, alignItems: 'end' }}>
                <div className="frow" style={{ marginBottom: 0 }}>
                    <label className="fl">{t('Role Name')}</label>
                    <input
                        className="inp"
                        value={form.data.name}
                        onChange={(e) => form.setData('name', e.target.value)}
                        required
                        placeholder={t('e.g. Order Manager, Delivery Coordinator')}
                    />
                    {form.errors.name && <p className="sx-err">{form.errors.name}</p>}
                </div>
                <div className="sm mut">
                    {t('Points & Billing and Settings always stay with the shop owner. Changes apply immediately.')}
                </div>
            </div>

            <TickGrid
                modules={modules}
                actions={actions}
                ticks={form.data.ticks}
                onToggle={toggle}
                onToggleRow={toggleRow}
            />

            <div className="setx-save" style={{ marginTop: 14 }}>
                {onDone && (
                    <button type="button" className="btn" onClick={onDone}>
                        {t('Cancel')}
                    </button>
                )}
                <span className="spacer" />
                <button type="submit" className="btn pri" disabled={form.processing || !form.data.name.trim()}>
                    {form.processing ? t('Saving...') : (role ? t('Save Role') : t('Create Role'))}
                </button>
            </div>
        </form>
    );
}

function StaffRow({ person, roles, moduleLabels }) {
    const [editing, setEditing] = useState(false);
    const form = useForm({
        name: person.name,
        role_id: person.role_id || '',
        monthly_salary: person.monthly_salary || '',
        staff_active: person.staff_active,
        password: '',
    });

    const save = (e) => {
        e.preventDefault();
        form.patch(`/settings/staff/${person.id}`, {
            preserveScroll: true,
            onSuccess: () => {
                form.setData('password', '');
                setEditing(false);
            },
        });
    };

    const seen = (person.view_modules || []).map((k) => moduleLabels[k]).filter(Boolean);

    return (
        <>
            <tr>
                <td>
                    <div style={{ display: 'flex', alignItems: 'center', gap: 10 }}>
                        <span className={`sx-avatar ${person.is_owner ? 'is-brand' : ''}`}>
                            {initials(person.name)}
                        </span>
                        <div style={{ minWidth: 0 }}>
                            <div style={{ fontWeight: 600, color: 'var(--sx-fg)' }}>{person.name}</div>
                            <div className="sm mut" style={{ fontSize: 12 }}>{person.email}</div>
                        </div>
                    </div>
                </td>
                <td>
                    <span className={`sx-pill ${person.is_owner ? 'is-brand' : 'is-muted'}`}>
                        {person.is_owner ? t('Owner') : (person.role_name || t('No role'))}
                    </span>
                </td>
                <td>
                    {seen.length > 0 ? (
                        <div style={{ display: 'flex', flexWrap: 'wrap', gap: 4, maxWidth: 280 }}>
                            {seen.slice(0, 4).map((lbl) => (
                                <span key={lbl} className="sx-tag">{lbl}</span>
                            ))}
                            {seen.length > 4 && (
                                <span className="sx-tag">+{seen.length - 4}</span>
                            )}
                        </div>
                    ) : (
                        <span className="sm mut">{t('Dashboard only')}</span>
                    )}
                </td>
                <td className="sn-num" style={{ fontWeight: 500 }}>
                    {person.monthly_salary ? `৳${Number(person.monthly_salary).toLocaleString('en-IN')}` : '-'}
                </td>
                <td>
                    <span className={`sx-pill ${person.staff_active ? 'is-ok' : 'is-muted'}`}>
                        {person.staff_active ? t('Active') : t('Off')}
                    </span>
                </td>
                <td style={{ textAlign: 'right' }}>
                    <button type="button" className="btn" onClick={() => setEditing(!editing)}>
                        {editing ? <X size={13} aria-hidden="true" /> : <Pencil size={13} aria-hidden="true" />}
                        <span>{editing ? t('Close') : t('Edit')}</span>
                    </button>
                </td>
            </tr>
            {editing && (
                <tr>
                    <td colSpan={6} style={{ padding: 0, background: 'var(--sx-muted)' }}>
                        <form onSubmit={save} style={{ padding: 16 }}>
                            <div className="sx-grid-2">
                                <div className="frow" style={{ marginBottom: 0 }}>
                                    <label className="fl">{t('Name')}</label>
                                    <input className="inp" value={form.data.name} onChange={(e) => form.setData('name', e.target.value)} required />
                                </div>
                                {!person.is_owner && (
                                    <div className="frow" style={{ marginBottom: 0 }}>
                                        <label className="fl">{t('Role')}</label>
                                        <select className="inp" value={form.data.role_id} onChange={(e) => form.setData('role_id', e.target.value)}>
                                            <option value="">{t('No role (Dashboard only)')}</option>
                                            {roles.map((r) => <option key={r.id} value={r.id}>{r.name}</option>)}
                                        </select>
                                    </div>
                                )}
                                <div className="frow" style={{ marginBottom: 0 }}>
                                    <label className="fl">{t('Monthly Salary (৳)')}</label>
                                    <input className="inp" type="number" min="0" step="any" value={form.data.monthly_salary} onChange={(e) => form.setData('monthly_salary', e.target.value)} placeholder="0" />
                                </div>
                                <div className="frow" style={{ marginBottom: 0 }}>
                                    <label className="fl">{t('Account Status')}</label>
                                    <select className="inp" value={form.data.staff_active ? '1' : '0'} onChange={(e) => form.setData('staff_active', e.target.value === '1')}>
                                        <option value="1">{t('Active')}</option>
                                        <option value="0">{t('Off (Signed out immediately)')}</option>
                                    </select>
                                </div>
                                {!person.is_owner && (
                                    <div className="frow full" style={{ marginBottom: 0 }}>
                                        <label className="fl">{t('Reset Password (optional)')}</label>
                                        <input
                                            className="inp"
                                            type="password"
                                            autoComplete="new-password"
                                            value={form.data.password}
                                            onChange={(e) => form.setData('password', e.target.value)}
                                            placeholder={t('Leave blank to keep the current password')}
                                        />
                                        {form.errors.password && <p className="sx-err">{form.errors.password}</p>}
                                    </div>
                                )}
                            </div>
                            <div className="setx-save" style={{ marginTop: 14 }}>
                                <span className="sm mut">
                                    {person.is_owner
                                        ? t('Shop owner always keeps full permissions.')
                                        : t('Setting status to Off logs this staff member out on every device.')}
                                </span>
                                <span className="spacer" />
                                <button type="button" className="btn" onClick={() => setEditing(false)}>{t('Cancel')}</button>
                                <button type="submit" className="btn pri" disabled={form.processing}>
                                    {form.processing ? t('Saving...') : t('Save Changes')}
                                </button>
                            </div>
                        </form>
                    </td>
                </tr>
            )}
        </>
    );
}

export default function StaffRoles({ data }) {
    const roles = Array.isArray(data?.roles) ? data.roles : [];
    const staff = Array.isArray(data?.staff) ? data.staff : [];
    const modules = Array.isArray(data?.modules) ? data.modules : [];
    const actions = Array.isArray(data?.actions) ? data.actions : ['view', 'edit', 'delete', 'export'];

    const [activeSection, setActiveSection] = useState('team');
    const [showAddStaff, setShowAddStaff] = useState(false);
    const [editingRole, setEditingRole] = useState(null);
    const [showNewRole, setShowNewRole] = useState(false);

    const moduleLabels = {};
    modules.forEach((m) => { moduleLabels[m.key] = t(m.label); });

    const newStaff = useForm({ name: '', email: '', password: '', role_id: '', monthly_salary: '' });
    const addStaff = (e) => {
        e.preventDefault();
        newStaff.post('/settings/staff', {
            preserveScroll: true,
            onSuccess: () => {
                newStaff.reset();
                setShowAddStaff(false);
            },
        });
    };

    const removeRole = async (role) => {
        if (await confirmDialog(t('Delete this role? Staff who have it must be moved to another role first.'))) {
            router.delete(`/settings/staff-roles/${role.id}`, { preserveScroll: true });
        }
    };

    const activeStaffCount = staff.filter((p) => p.staff_active).length;

    return (
        <div className="sx-stack">
            {/* KPI Summary Strip */}
            <div className="sx-kpi-strip">
                <div className="sx-kpi-card">
                    <span className="sx-icon-box"><Users size={16} aria-hidden="true" /></span>
                    <div>
                        <div className="sx-kpi-label">{t('Total Team')}</div>
                        <div className="sx-kpi-val sn-num">{staff.length}</div>
                    </div>
                </div>
                <div className="sx-kpi-card">
                    <span className="sx-icon-box is-ok"><Check size={16} aria-hidden="true" /></span>
                    <div>
                        <div className="sx-kpi-label">{t('Active Logins')}</div>
                        <div className="sx-kpi-val sn-num">{activeStaffCount}</div>
                    </div>
                </div>
                <div className="sx-kpi-card">
                    <span className="sx-icon-box"><Shield size={16} aria-hidden="true" /></span>
                    <div>
                        <div className="sx-kpi-label">{t('Custom Roles')}</div>
                        <div className="sx-kpi-val sn-num">{roles.length}</div>
                    </div>
                </div>
            </div>

            {/* Full-Width Section Switcher */}
            <div className="setx-tabs" role="tablist" style={{ marginTop: 0, marginBottom: 4 }}>
                <button
                    type="button"
                    role="tab"
                    aria-selected={activeSection === 'team'}
                    className={`setx-tab ${activeSection === 'team' ? 'act' : ''}`}
                    onClick={() => setActiveSection('team')}
                >
                    <Users size={15} aria-hidden="true" />
                    <span>{t('Team Members')} ({staff.length})</span>
                </button>
                <button
                    type="button"
                    role="tab"
                    aria-selected={activeSection === 'roles'}
                    className={`setx-tab ${activeSection === 'roles' ? 'act' : ''}`}
                    onClick={() => setActiveSection('roles')}
                >
                    <KeyRound size={15} aria-hidden="true" />
                    <span>{t('Roles & Permissions')} ({roles.length})</span>
                </button>
            </div>

            {/* TAB 1: TEAM MEMBERS */}
            {activeSection === 'team' && (
                <div className="card setx-card">
                    <div className="sx-card-head">
                        <div className="sx-card-head-left">
                            <span className="sx-icon-box"><Users size={18} aria-hidden="true" /></span>
                            <div>
                                <h3>{t('Shop Team Members')}</h3>
                                <div className="card-sub">
                                    {t('Manage who can sign in to your shop, assign roles, and control active access.')}
                                </div>
                            </div>
                        </div>
                        <button
                            type="button"
                            className={`btn ${showAddStaff ? '' : 'pri'}`}
                            onClick={() => setShowAddStaff((v) => !v)}
                        >
                            {showAddStaff ? <X size={14} aria-hidden="true" /> : <UserPlus size={14} aria-hidden="true" />}
                            <span>{showAddStaff ? t('Close Form') : t('Add Staff Member')}</span>
                        </button>
                    </div>

                    {showAddStaff && (
                        <form onSubmit={addStaff} className="sx-inline-panel" style={{ marginBottom: 16 }}>
                            <div className="sx-section-label" style={{ marginTop: 0 }}>
                                <UserPlus size={14} aria-hidden="true" />
                                <span>{t('Create New Staff Account')}</span>
                            </div>
                            <div className="sx-grid-2">
                                <div className="frow" style={{ marginBottom: 0 }}>
                                    <label className="fl">{t('Full Name')}</label>
                                    <input
                                        className="inp"
                                        placeholder={t('e.g. Tariqul Islam')}
                                        value={newStaff.data.name}
                                        onChange={(e) => newStaff.setData('name', e.target.value)}
                                        required
                                    />
                                </div>
                                <div className="frow" style={{ marginBottom: 0 }}>
                                    <label className="fl">{t('Email (Login)')}</label>
                                    <input
                                        className="inp"
                                        type="email"
                                        placeholder="staff@shop.com"
                                        value={newStaff.data.email}
                                        onChange={(e) => newStaff.setData('email', e.target.value)}
                                        required
                                    />
                                    {newStaff.errors.email && <p className="sx-err">{newStaff.errors.email}</p>}
                                </div>
                                <div className="frow" style={{ marginBottom: 0 }}>
                                    <label className="fl">{t('Password')}</label>
                                    <input
                                        className="inp"
                                        type="password"
                                        autoComplete="new-password"
                                        placeholder={t('Minimum 8 characters')}
                                        value={newStaff.data.password}
                                        onChange={(e) => newStaff.setData('password', e.target.value)}
                                        required
                                    />
                                    {newStaff.errors.password && <p className="sx-err">{newStaff.errors.password}</p>}
                                </div>
                                <div className="frow" style={{ marginBottom: 0 }}>
                                    <label className="fl">{t('Assigned Role')}</label>
                                    <select
                                        className="inp"
                                        value={newStaff.data.role_id}
                                        onChange={(e) => newStaff.setData('role_id', e.target.value)}
                                    >
                                        <option value="">{t('No role (Dashboard only)')}</option>
                                        {roles.map((r) => <option key={r.id} value={r.id}>{r.name}</option>)}
                                    </select>
                                </div>
                                <div className="frow" style={{ marginBottom: 0 }}>
                                    <label className="fl">{t('Monthly Salary (৳, optional)')}</label>
                                    <input
                                        className="inp"
                                        type="number"
                                        min="0"
                                        step="any"
                                        placeholder="0"
                                        value={newStaff.data.monthly_salary}
                                        onChange={(e) => newStaff.setData('monthly_salary', e.target.value)}
                                    />
                                </div>
                            </div>
                            <div className="setx-save" style={{ marginTop: 14 }}>
                                <button type="button" className="btn" onClick={() => setShowAddStaff(false)}>{t('Cancel')}</button>
                                <span className="spacer" />
                                <button
                                    type="submit"
                                    className="btn pri"
                                    disabled={newStaff.processing || !newStaff.data.name.trim() || !newStaff.data.email.trim() || !newStaff.data.password}
                                >
                                    {newStaff.processing ? t('Adding...') : t('Add Staff')}
                                </button>
                            </div>
                        </form>
                    )}

                    <div className="sx-table-wrap">
                        <table className="sx-table">
                            <thead>
                                <tr>
                                    <th>{t('Member')}</th>
                                    <th>{t('Role')}</th>
                                    <th>{t('Visible Modules')}</th>
                                    <th>{t('Salary')}</th>
                                    <th>{t('Status')}</th>
                                    <th style={{ textAlign: 'right' }}>{t('Action')}</th>
                                </tr>
                            </thead>
                            <tbody>
                                {staff.map((p) => (
                                    <StaffRow key={p.id} person={p} roles={roles} moduleLabels={moduleLabels} />
                                ))}
                            </tbody>
                        </table>
                    </div>
                    <p className="sm mut" style={{ marginTop: 12, marginBottom: 0 }}>
                        {t('Staff accounts are deactivated rather than deleted so order and audit history stays intact.')}
                    </p>
                </div>
            )}

            {/* TAB 2: ROLES & PERMISSIONS */}
            {activeSection === 'roles' && (
                <div className="card setx-card">
                    <div className="sx-card-head">
                        <div className="sx-card-head-left">
                            <span className="sx-icon-box"><Shield size={18} aria-hidden="true" /></span>
                            <div>
                                <h3>{t('Permission Roles')}</h3>
                                <div className="card-sub">
                                    {t('Define exactly which modules a role can view, edit, delete, or export.')}
                                </div>
                            </div>
                        </div>
                        <button
                            type="button"
                            className={`btn ${showNewRole ? '' : 'pri'}`}
                            onClick={() => {
                                setEditingRole(null);
                                setShowNewRole((v) => !v);
                            }}
                        >
                            {showNewRole ? <X size={14} aria-hidden="true" /> : <Plus size={14} aria-hidden="true" />}
                            <span>{showNewRole ? t('Close') : t('New Role')}</span>
                        </button>
                    </div>

                    {showNewRole && (
                        <div style={{ marginBottom: 16 }}>
                            <RoleForm modules={modules} actions={actions} onDone={() => setShowNewRole(false)} />
                        </div>
                    )}

                    {roles.length === 0 ? (
                        <div className="sx-empty-box">
                            <Shield size={22} aria-hidden="true" />
                            <div style={{ fontWeight: 600 }}>{t('No custom roles created yet')}</div>
                            <div className="sm mut">{t('Click New Role above to build your first permission template.')}</div>
                        </div>
                    ) : (
                        <div className="sx-stack" style={{ gap: 10 }}>
                            {roles.map((r) => {
                                const visibleMods = modules.filter((m) => r.ticks?.[m.key]?.view);
                                const isEditing = editingRole === r.id;
                                return (
                                    <div key={r.id} className="sx-subcard">
                                        <div className="sx-subcard-top">
                                            <div>
                                                <div style={{ display: 'flex', alignItems: 'center', gap: 8, flexWrap: 'wrap' }}>
                                                    <span className="sx-subcard-title">{r.name}</span>
                                                    <span className="sx-pill is-muted">{r.staff_count} {t('staff')}</span>
                                                    <span className="sx-pill is-brand">{visibleMods.length} {t('modules')}</span>
                                                </div>
                                                <div style={{ display: 'flex', flexWrap: 'wrap', gap: 5, marginTop: 8 }}>
                                                    {visibleMods.length > 0 ? visibleMods.map((m) => (
                                                        <span key={m.key} className="sx-tag">{t(m.label)}</span>
                                                    )) : (
                                                        <span className="sm mut">{t('No modules ticked yet')}</span>
                                                    )}
                                                </div>
                                            </div>
                                            <div style={{ display: 'flex', gap: 6, flexShrink: 0 }}>
                                                <button
                                                    type="button"
                                                    className="btn"
                                                    onClick={() => setEditingRole(isEditing ? null : r.id)}
                                                >
                                                    <Pencil size={13} aria-hidden="true" />
                                                    <span>{isEditing ? t('Close') : t('Edit')}</span>
                                                </button>
                                                <button
                                                    type="button"
                                                    className="btn"
                                                    style={{ color: '#dc2626' }}
                                                    onClick={() => removeRole(r)}
                                                >
                                                    <Trash2 size={13} aria-hidden="true" />
                                                    <span>{t('Delete')}</span>
                                                </button>
                                            </div>
                                        </div>
                                        {isEditing && (
                                            <div style={{ marginTop: 14 }}>
                                                <RoleForm
                                                    modules={modules}
                                                    actions={actions}
                                                    role={r}
                                                    onDone={() => setEditingRole(null)}
                                                />
                                            </div>
                                        )}
                                    </div>
                                );
                            })}
                        </div>
                    )}
                </div>
            )}
        </div>
    );
}
