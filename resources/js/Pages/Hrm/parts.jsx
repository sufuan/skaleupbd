import { useRef, useState } from 'react';
import { router } from '@inertiajs/react';
import {
    Calendar,
    Camera,
    Check,
    Clock,
    Phone,
    UserCheck,
    UserMinus,
    Users,
    X,
} from 'lucide-react';
import { t } from '@/lib/i18n';
import { getAvatarTone, getInitials } from '@/lib/step10Modules';

export const fmt = (n) => '৳' + Number(Math.round(Number(n) || 0)).toLocaleString('en-IN');

const PHOTO_STORE_KEY = 'sn_hrm_staff_photos_v1';

export function loadLocalStaffPhotos() {
    if (typeof window === 'undefined') return {};
    try {
        return JSON.parse(localStorage.getItem(PHOTO_STORE_KEY) || '{}') || {};
    } catch {
        return {};
    }
}

export function saveLocalStaffPhoto(userId, dataUrl) {
    if (typeof window === 'undefined') return {};
    try {
        const cur = loadLocalStaffPhotos();
        const next = { ...cur, [String(userId)]: dataUrl };
        localStorage.setItem(PHOTO_STORE_KEY, JSON.stringify(next));
        return next;
    } catch {
        return {};
    }
}

/**
 * Employee Avatar: real photo when uploaded (row.photo or local upload),
 * clean colored initials fallback otherwise. Never uses stock faces.
 */
export function StaffAvatar({ name, photo, size = 34, canUpload = false, onUpload }) {
    const fileRef = useRef(null);
    const tone = getAvatarTone(name);
    const initials = getInitials(name);

    const handleFile = (e) => {
        const f = e.target.files?.[0];
        if (!f || !onUpload) return;
        const reader = new FileReader();
        reader.onload = () => {
            if (typeof reader.result === 'string') onUpload(reader.result);
        };
        reader.readAsDataURL(f);
        e.target.value = '';
    };

    return (
        <span
            className={`hrm-avatar hrm-av-${tone}${canUpload ? ' hrm-av-uploadable' : ''}`}
            style={{ width: size, height: size, fontSize: Math.max(11, Math.round(size * 0.37)) }}
            title={canUpload ? t('Click to upload employee photo') : name}
            onClick={canUpload ? () => fileRef.current?.click() : undefined}
            role={canUpload ? 'button' : undefined}
            tabIndex={canUpload ? 0 : undefined}
            onKeyDown={canUpload ? (e) => { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); fileRef.current?.click(); } } : undefined}
        >
            {photo ? (
                <img src={photo} alt={name || 'Staff'} className="hrm-av-img" />
            ) : (
                <span>{initials}</span>
            )}
            {canUpload && (
                <>
                    <span className="hrm-av-cam" aria-hidden="true">
                        <Camera size={10} strokeWidth={2.2} />
                    </span>
                    <input
                        ref={fileRef}
                        type="file"
                        accept="image/*"
                        style={{ display: 'none' }}
                        onChange={handleFile}
                    />
                </>
            )}
        </span>
    );
}

export function StatusChip({ row }) {
    if (row.status_key === 'present') {
        return <span className="hrm-chip green"><UserCheck size={12} strokeWidth={2.2} /> {t('Present')}</span>;
    }
    if (row.status_key === 'grace') {
        return (
            <span className="hrm-chip amber">
                <Clock size={12} strokeWidth={2.2} /> {t('Late (within grace)')}
                {row.late_minutes > 0 ? ` · ${row.late_minutes}m` : ''}
            </span>
        );
    }
    if (row.status_key === 'late') {
        return (
            <span className="hrm-chip red">
                <Clock size={12} strokeWidth={2.2} /> {t('Late')}
                {row.late_minutes > 0 ? ` · ${row.late_minutes}m` : ''}
            </span>
        );
    }
    if (row.status_key === 'leave') {
        return <span className="hrm-chip blue"><Calendar size={12} strokeWidth={2.2} /> {t('Leave')}</span>;
    }
    return <span className="hrm-chip grey"><UserMinus size={12} strokeWidth={2.2} /> {t('Absent')}</span>;
}

export function TodayTable({ rows = [], canManage = false, showMeta = false }) {
    const [photos, setPhotos] = useState(() => loadLocalStaffPhotos());
    const [filter, setFilter] = useState('all');

    const handleUpload = (userId, dataUrl) => {
        setPhotos(saveLocalStaffPhoto(userId, dataUrl));
    };

    const filtered = rows.filter((r) => {
        if (filter === 'all') return true;
        if (filter === 'present') return r.status_key === 'present' || r.status_key === 'grace';
        return r.status_key === filter;
    });

    const counts = {
        all: rows.length,
        present: rows.filter((r) => r.status_key === 'present' || r.status_key === 'grace').length,
        late: rows.filter((r) => r.status_key === 'late').length,
        leave: rows.filter((r) => r.status_key === 'leave').length,
        absent: rows.filter((r) => r.status_key === 'absent').length,
    };

    return (
        <div className="hrm-today-wrap">
            {rows.length > 0 && (
                <div className="hrm-filter-bar" role="tablist" aria-label={t('Filter attendance')}>
                    {[
                        ['all', 'All', counts.all],
                        ['present', 'Present', counts.present],
                        ['late', 'Late', counts.late],
                        ['leave', 'Leave', counts.leave],
                        ['absent', 'Absent', counts.absent],
                    ].map(([k, lbl, c]) => (
                        <button
                            key={k}
                            type="button"
                            role="tab"
                            aria-selected={filter === k}
                            className={`hrm-ftab${filter === k ? ' act' : ''}`}
                            onClick={() => setFilter(k)}
                        >
                            <span>{t(lbl)}</span>
                            <b className="sn-mono">{c}</b>
                        </button>
                    ))}
                </div>
            )}

            <div className="hrm-tbl-desktop">
                <table className="sn-table hrm-table">
                    <thead>
                        <tr>
                            <th>{t('Name')}</th>
                            <th>{t('Department')}</th>
                            <th>{t('Shift')}</th>
                            {showMeta && <th className="num">{t('Salary')}</th>}
                            <th>{t('Check-in')}</th>
                            <th>{t('Check-out')}</th>
                            <th>{t('Status')}</th>
                        </tr>
                    </thead>
                    <tbody>
                        {filtered.map((r) => {
                            const photo = r.photo || photos[String(r.user_id)] || null;
                            return (
                                <tr key={r.user_id}>
                                    <td>
                                        <div className="hrm-person-cell">
                                            <StaffAvatar
                                                name={r.name}
                                                photo={photo}
                                                size={36}
                                                canUpload={canManage}
                                                onUpload={(url) => handleUpload(r.user_id, url)}
                                            />
                                            <div className="hrm-person-info">
                                                <div className="hrm-person-name">{r.name}</div>
                                                <div className="hrm-person-sub">
                                                    {r.phone && (
                                                        <span className="sn-mono">{r.phone}</span>
                                                    )}
                                                    {showMeta && r.joining_date && (
                                                        <span> · {t('Joined')} {r.joining_date}</span>
                                                    )}
                                                </div>
                                            </div>
                                        </div>
                                    </td>
                                    <td>{r.department || '—'}</td>
                                    <td className="hrm-muted">{r.shift || t('No shift assigned')}</td>
                                    {showMeta && (
                                        <td className="num sn-mono" style={{ fontWeight: 600 }}>
                                            {r.salary ? fmt(r.salary) : '—'}
                                        </td>
                                    )}
                                    <td className="sn-mono">{r.check_in || '—'}</td>
                                    <td className="sn-mono">{r.check_out || '—'}</td>
                                    <td><StatusChip row={r} /></td>
                                </tr>
                            );
                        })}
                        {rows.length === 0 && (
                            <tr>
                                <td colSpan={showMeta ? 7 : 6}>
                                    <div className="hrm-empty-inline">
                                        <Users size={22} strokeWidth={1.6} />
                                        <div>{t('No staff added yet - Admin logins are not counted as staff.')}</div>
                                    </div>
                                </td>
                            </tr>
                        )}
                        {rows.length > 0 && filtered.length === 0 && (
                            <tr>
                                <td colSpan={showMeta ? 7 : 6} className="hrm-empty-cell">
                                    {t('No staff in this status today.')}
                                </td>
                            </tr>
                        )}
                    </tbody>
                </table>
            </div>

            <div className="hrm-mob-list">
                {filtered.map((r) => {
                    const photo = r.photo || photos[String(r.user_id)] || null;
                    return (
                        <div key={r.user_id} className="hrm-mob-card">
                            <div className="hrm-mob-top">
                                <div className="hrm-person-cell">
                                    <StaffAvatar
                                        name={r.name}
                                        photo={photo}
                                        size={38}
                                        canUpload={canManage}
                                        onUpload={(url) => handleUpload(r.user_id, url)}
                                    />
                                    <div className="hrm-person-info">
                                        <div className="hrm-person-name">{r.name}</div>
                                        <div className="hrm-person-sub">{r.department || t('No department')}</div>
                                    </div>
                                </div>
                                <StatusChip row={r} />
                            </div>
                            <div className="hrm-mob-grid">
                                <div>
                                    <span>{t('Check-in')}</span>
                                    <b className="sn-mono">{r.check_in || '—'}</b>
                                </div>
                                <div>
                                    <span>{t('Check-out')}</span>
                                    <b className="sn-mono">{r.check_out || '—'}</b>
                                </div>
                                {r.phone && (
                                    <div>
                                        <span>{t('Phone')}</span>
                                        <b className="sn-mono">{r.phone}</b>
                                    </div>
                                )}
                                {showMeta && r.salary && (
                                    <div>
                                        <span>{t('Salary')}</span>
                                        <b className="sn-mono">{fmt(r.salary)}</b>
                                    </div>
                                )}
                            </div>
                            <div className="hrm-mob-foot">
                                <Clock size={12} /> <span>{r.shift || t('No shift assigned')}</span>
                                {r.phone && (
                                    <a href={`tel:${r.phone.replace(/[^\d+]/g, '')}`} className="hrm-call-link">
                                        <Phone size={12} /> {t('Call')}
                                    </a>
                                )}
                            </div>
                        </div>
                    );
                })}
                {rows.length === 0 && (
                    <div className="hrm-empty-inline">
                        <Users size={22} strokeWidth={1.6} />
                        <div>{t('No staff added yet - Admin logins are not counted as staff.')}</div>
                    </div>
                )}
            </div>
        </div>
    );
}

export function LeaveCards({ leaves, canManage }) {
    const [decided, setDecided] = useState({});
    if (!leaves || leaves.length === 0) return null;

    const decide = (id, decision) => {
        setDecided((p) => ({ ...p, [id]: decision }));
        router.post(`/hrm/leaves/${id}/decide`, { decision }, { preserveScroll: true });
    };

    return (
        <div className="sn-card hrm-leave-banner">
            <div className="hrm-card-head">
                <div>
                    <h4>{t('Leave applications - decision pending')}</h4>
                    <p>
                        {t(
                            leaves.length === 1
                                ? ':count request waiting for your review'
                                : ':count requests waiting for your review',
                            { count: leaves.length },
                        )}
                    </p>
                </div>
            </div>
            <div className="hrm-leave-list">
                {leaves.map((l) => {
                    const state = decided[l.id];
                    return (
                        <div key={l.id} className="hrm-leave-item">
                            <div className="hrm-person-cell">
                                <StaffAvatar name={l.name} size={34} />
                                <div className="hrm-person-info">
                                    <div className="hrm-person-name">
                                        {l.name}
                                        <span className="hrm-leave-dates">
                                            {t(
                                                l.days === 1
                                                    ? 'Leave from :from to :to (:days day)'
                                                    : 'Leave from :from to :to (:days days)',
                                                { from: l.from, to: l.to, days: l.days },
                                            )}
                                        </span>
                                    </div>
                                    {l.reason && <div className="hrm-person-sub">{t('Reason')}: {l.reason}</div>}
                                </div>
                            </div>
                            {canManage && (
                                <div className="hrm-leave-actions">
                                    {state ? (
                                        <span className={`hrm-chip ${state === 'approved' ? 'green' : 'red'}`}>
                                            {state === 'approved' ? t('Approved') : t('Rejected')}
                                        </span>
                                    ) : (
                                        <>
                                            <button
                                                type="button"
                                                className="sn-btn sn-btn-sm hrm-btn-ok"
                                                onClick={() => decide(l.id, 'approved')}
                                            >
                                                <Check size={14} strokeWidth={2.2} /> {t('Approve')}
                                            </button>
                                            <button
                                                type="button"
                                                className="sn-btn sn-btn-sm hrm-btn-bad"
                                                onClick={() => decide(l.id, 'rejected')}
                                            >
                                                <X size={14} strokeWidth={2.2} /> {t('Reject')}
                                            </button>
                                        </>
                                    )}
                                </div>
                            )}
                        </div>
                    );
                })}
            </div>
        </div>
    );
}
