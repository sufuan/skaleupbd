import { Link, router } from '@inertiajs/react';
import { useState } from 'react';
import {
    AlertCircle,
    ArrowUpRight,
    Check,
    CheckCircle2,
    Clock,
    Play,
    Plus,
    Settings2,
    User,
    X,
} from 'lucide-react';
import { t } from '@/lib/i18n';

export const PRIORITY_CHIP = {
    critical: 'chip-red',
    urgent: 'chip-amber',
    normal: 'chip-grey',
};

export function TaskCard({ task, onDone, selectable = false, checked = false, onCheck }) {
    const done = task.status === 'done';
    const auto = task.status === 'auto_closed';
    const closed = done || auto;
    const priorityTone = closed ? 'done' : task.priority || 'normal';
    const isInternalLink = typeof task.link === 'string' && task.link.startsWith('/');

    return (
        <article className={`wi-task-card wi-prio-${priorityTone}${closed ? ' is-closed' : ''}`}>
            {selectable && !closed && (
                <label className="wi-task-check" aria-label={t('Select task')}>
                    <input
                        type="checkbox"
                        checked={checked}
                        onChange={(e) => onCheck && onCheck(task.id, e.target.checked)}
                    />
                </label>
            )}

            <div className="wi-task-main">
                <div className="wi-task-top">
                    <h4 className="wi-task-title">{task.title}</h4>
                </div>

                <div className="wi-task-meta">
                    {done && (
                        <span className="wi-badge wi-badge-green">
                            <CheckCircle2 size={12} />
                            <span>{t('Done')}</span>
                        </span>
                    )}
                    {auto && <span className="wi-badge wi-badge-grey">{t('Resolved on its own')}</span>}
                    {!closed && (
                        <span className={`wi-badge wi-badge-${task.priority === 'critical' ? 'red' : task.priority === 'urgent' ? 'amber' : 'grey'}`}>
                            {t(task.priority_label || task.priority)}
                        </span>
                    )}
                    {!closed && task.due && (
                        <span className={`wi-badge ${task.is_overdue ? 'wi-badge-red' : 'wi-badge-amber'}`}>
                            <Clock size={12} />
                            <span>{task.due.text}</span>
                        </span>
                    )}
                    {task.status === 'in_progress' && (
                        <span className="wi-badge wi-badge-purple">{t('In progress')}</span>
                    )}
                    {task.source_label && <span className="wi-meta-item">{t(task.source_label)}</span>}
                    {!closed && task.created_label && (
                        <span className="wi-meta-item">
                            {t('Created')}: {task.created_label}
                        </span>
                    )}
                    {!closed && task.assignee_label && (
                        <span className="wi-meta-item">
                            <User size={12} />
                            <span>{task.assignee_label}</span>
                        </span>
                    )}
                    {done && task.done_label && (
                        <span className="wi-meta-item">
                            {t('Finished')}: {task.done_label}
                            {task.done_by_label ? ` · ${task.done_by_label}` : ''}
                        </span>
                    )}
                    {auto && task.closed_label && (
                        <span className="wi-meta-item">
                            {t('Closed')}: {task.closed_label}
                        </span>
                    )}
                </div>

                <div className="wi-task-foot">
                    {task.rule_num ? (
                        <span className="wi-rule-ref">
                            <Settings2 size={12} />
                            <span>
                                {t('Rule')} #{task.rule_num}: {t(task.rule_name)} ·{' '}
                                <Link href="/work-inbox/settings">{t('See the rule in Settings')}</Link>
                            </span>
                        </span>
                    ) : (
                        <span className="wi-rule-ref">{t('Manual task')}</span>
                    )}
                    {done && task.done_note && (
                        <div className="wi-done-note">
                            <b>{t('How it was resolved')}:</b> {task.done_note}
                        </div>
                    )}
                    {auto && task.auto_close_reason && (
                        <div className="wi-done-note">{task.auto_close_reason}</div>
                    )}
                </div>
            </div>

            {!closed && (
                <div className="wi-task-actions">
                    {task.link &&
                        (isInternalLink ? (
                            <Link href={task.link} className="btn pri sm wi-act-go">
                                <span>{t(task.link_label || 'Open')}</span>
                                <ArrowUpRight size={14} />
                            </Link>
                        ) : (
                            <a href={task.link} className="btn pri sm wi-act-go">
                                <span>{t(task.link_label || 'Open')}</span>
                                <ArrowUpRight size={14} />
                            </a>
                        ))}
                    {task.status === 'open' && (
                        <button
                            type="button"
                            className="btn sm"
                            onClick={() =>
                                router.post(`/work-inbox/tasks/${task.id}/start`, {}, { preserveScroll: true })
                            }
                        >
                            <Play size={13} />
                            <span>{t('Start')}</span>
                        </button>
                    )}
                    <button type="button" className="btn sm wi-act-done" onClick={() => onDone && onDone(task)}>
                        <Check size={14} />
                        <span>{t('Done')}</span>
                    </button>
                </div>
            )}
        </article>
    );
}

export function DoneModal({ task, onClose }) {
    const [note, setNote] = useState('');
    const [err, setErr] = useState('');
    if (!task) return null;

    const save = (e) => {
        if (e) e.preventDefault();
        if (task.note_required && note.trim() === '') {
            setErr(t('A note is required for this task — write one line.'));
            return;
        }
        setErr('');
        router.post(
            `/work-inbox/tasks/${task.id}/done`,
            { note },
            {
                preserveScroll: true,
                onSuccess: () => onClose(),
                onError: (errors) => setErr(errors.note || t('It did not work — try again')),
            },
        );
    };

    return (
        <div className="sn-modal-backdrop" onClick={onClose}>
            <form
                className="sn-modal wi-modal-card"
                role="dialog"
                aria-modal="true"
                aria-label={t('Complete task')}
                onClick={(e) => e.stopPropagation()}
                onSubmit={save}
            >
                <div className="wi-modal-head">
                    <div>
                        <h4>{t('Task done — how was it resolved?')}</h4>
                        <p>{task.title}</p>
                    </div>
                    <button type="button" className="btn sm" onClick={onClose} aria-label={t('Close')}>
                        <X size={16} />
                    </button>
                </div>

                <label htmlFor="wi-done-note" className="wi-modal-lbl">
                    {task.note_required
                        ? t('Resolution note (required)')
                        : t('Resolution note (optional — helps your team later)')}
                </label>
                <textarea
                    id="wi-done-note"
                    rows={3}
                    className="wi-modal-textarea"
                    value={note}
                    onChange={(e) => {
                        setNote(e.target.value);
                        setErr('');
                    }}
                    placeholder={t('e.g. Confirmed address and booked Steadfast CN #SF-882914')}
                    autoFocus
                />

                {err && (
                    <div className="wi-modal-err" role="alert">
                        <AlertCircle size={14} />
                        <span>{err}</span>
                    </div>
                )}

                <div className="wi-modal-foot">
                    <button type="button" className="btn" onClick={onClose}>
                        {t('Discard')}
                    </button>
                    <button type="submit" className="btn pri">
                        <Check size={15} />
                        <span>{t('Done — finish it')}</span>
                    </button>
                </div>
            </form>
        </div>
    );
}

export function NewTaskModal({ staff, onClose }) {
    const [title, setTitle] = useState('');
    const [who, setWho] = useState('self');
    const [priority, setPriority] = useState('normal');
    const [err, setErr] = useState('');

    const save = (e) => {
        if (e) e.preventDefault();
        if (title.trim() === '') {
            setErr(t('Write what needs to be done.'));
            return;
        }
        const data = { title: title.trim(), priority };
        if (who === 'self') data.assign = 'self';
        else if (who === 'pool') data.assign = 'pool';
        else {
            data.assign = 'user';
            data.assign_user = Number(who);
        }
        router.post('/work-inbox/tasks', data, {
            preserveScroll: true,
            onSuccess: () => onClose(),
        });
    };

    return (
        <div className="sn-modal-backdrop" onClick={onClose}>
            <form
                className="sn-modal wi-modal-card"
                role="dialog"
                aria-modal="true"
                aria-label={t('New task (manual)')}
                onClick={(e) => e.stopPropagation()}
                onSubmit={save}
            >
                <div className="wi-modal-head">
                    <div>
                        <h4>{t('New task (manual)')}</h4>
                        <p>{t('Add a follow-up for yourself, a staff member, or the open team pool.')}</p>
                    </div>
                    <button type="button" className="btn sm" onClick={onClose} aria-label={t('Close')}>
                        <X size={16} />
                    </button>
                </div>

                <div className="wi-modal-fields">
                    <div className="wi-modal-field">
                        <label htmlFor="wi-new-title">{t('What needs doing')}</label>
                        <input
                            id="wi-new-title"
                            type="text"
                            value={title}
                            onChange={(e) => {
                                setTitle(e.target.value);
                                setErr('');
                            }}
                            placeholder={t('e.g. Call the supplier tomorrow morning')}
                            autoFocus
                        />
                        {err && <div className="wi-modal-err">{err}</div>}
                    </div>

                    <div className="wi-modal-2col">
                        <div className="wi-modal-field">
                            <label htmlFor="wi-new-who">{t('Who should do it')}</label>
                            <select id="wi-new-who" value={who} onChange={(e) => setWho(e.target.value)}>
                                <option value="self">{t('Myself')}</option>
                                {(staff || []).map((s) => (
                                    <option key={s.id} value={s.id}>
                                        {s.name}
                                    </option>
                                ))}
                                <option value="pool">{t('Pool (whoever is free takes it)')}</option>
                            </select>
                        </div>

                        <div className="wi-modal-field">
                            <label htmlFor="wi-new-prio">{t('Priority')}</label>
                            <select
                                id="wi-new-prio"
                                value={priority}
                                onChange={(e) => setPriority(e.target.value)}
                            >
                                <option value="normal">{t('Normal')}</option>
                                <option value="urgent">{t('Urgent')}</option>
                                <option value="critical">{t('Very urgent')}</option>
                            </select>
                        </div>
                    </div>
                </div>

                <div className="wi-modal-foot">
                    <button type="button" className="btn" onClick={onClose}>
                        {t('Discard')}
                    </button>
                    <button type="submit" className="btn pri">
                        <Plus size={15} />
                        <span>{t('Create task')}</span>
                    </button>
                </div>
            </form>
        </div>
    );
}
