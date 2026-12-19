import { Head, Link, router } from '@inertiajs/react';
import { useMemo, useState } from 'react';
import {
    ArrowUpRight,
    Check,
    CheckCircle2,
    Filter,
    Inbox,
    Play,
    Plus,
    Search,
    Settings2,
    UserCheck,
} from 'lucide-react';
import AppLayout from '@/Layouts/AppLayout';
import { t } from '@/lib/i18n';
import { DoneModal, NewTaskModal, TaskCard } from './parts';

export default function Control({
    kpis = {},
    poolTasks = [],
    tasks = [],
    staff = [],
    filters = {},
    ruleLabel = [],
    sources = {},
}) {
    const safePool = Array.isArray(poolTasks) ? poolTasks : [];
    const safeTasks = Array.isArray(tasks) ? tasks : [];
    const safeStaff = Array.isArray(staff) ? staff : [];
    const safeSources = sources && typeof sources === 'object' && !Array.isArray(sources) ? sources : {};
    const safeRuleLabel = Array.isArray(ruleLabel) ? ruleLabel : [];

    const [doneTask, setDoneTask] = useState(null);
    const [newOpen, setNewOpen] = useState(false);
    const [f, setF] = useState({
        q: filters.q || '',
        status: filters.status || 'open',
        source: filters.source || '',
        assignee: filters.assignee || '',
        due: filters.due || '',
        rule: filters.rule || '',
    });

    const apply = (next) => {
        setF(next);
        router.get('/work-inbox/control', next, { preserveScroll: true, preserveState: true });
    };

    const visibleTasks = useMemo(() => {
        const query = String(f.q || '').trim().toLowerCase();
        return safeTasks.filter((task) => {
            if (f.status && f.status !== 'all') {
                if (f.status === 'open' && task.status !== 'open' && task.status !== 'in_progress') return false;
                if (f.status === 'progress' && task.status !== 'in_progress') return false;
                if (f.status === 'done' && task.status !== 'done' && task.status !== 'auto_closed') return false;
            }
            if (f.source && task.source !== f.source) return false;
            if (f.assignee === 'pool' && task.assignee_id) return false;
            if (f.assignee && f.assignee !== 'pool' && String(task.assignee_id || '') !== String(f.assignee)) return false;
            if (f.due === 'overdue' && !task.is_overdue) return false;
            if (f.due === 'today' && !(task.due && !task.is_overdue)) return false;
            if (query) {
                const hay = `${task.title || ''} ${task.assignee_label || ''} ${task.source_label || ''}`.toLowerCase();
                if (!hay.includes(query)) return false;
            }
            return true;
        });
    }, [safeTasks, f]);

    const reassign = (taskId, value) => {
        router.post(
            `/work-inbox/tasks/${taskId}/reassign`,
            { user_id: value ? Number(value) : null },
            { preserveScroll: true },
        );
    };

    const startTask = (taskId) => {
        router.post(`/work-inbox/tasks/${taskId}/start`, {}, { preserveScroll: true });
    };

    return (
        <AppLayout>
            <Head title={t('Work Control')} />

            <div className="wi-page">
                <header className="sn-page-head">
                    <div className="sn-page-head-left">
                        <h1 className="sn-page-title">{t('Work Control')}</h1>
                        <p className="sn-page-sub">
                            {t("The supervisor view — everyone's work in one place. Pick up unassigned pool tasks or reassign stuck work in one tap.")}
                        </p>
                    </div>
                    <div className="sn-page-head-actions">
                        <Link href="/work-inbox/my" className="btn">
                            <UserCheck size={15} />
                            <span>{t('My Work')}</span>
                        </Link>
                        <Link href="/work-inbox/settings" className="btn">
                            <Settings2 size={15} />
                            <span>{t('Rules')}</span>
                        </Link>
                        <button type="button" className="btn pri" onClick={() => setNewOpen(true)}>
                            <Plus size={15} />
                            <span>{t('New Task')}</span>
                        </button>
                    </div>
                </header>

                <section className="wi-kpis wi-kpis-4" aria-label={t('Team work summary')}>
                    <div className="card wi-kpi">
                        <span className="wi-kpi-lbl">{t('Total open work')}</span>
                        <b className="wi-kpi-val">{kpis.open_total ?? 0}</b>
                    </div>
                    <div className="card wi-kpi wi-kpi-amber">
                        <span className="wi-kpi-lbl">{t('Unassigned pool')}</span>
                        <b className="wi-kpi-val">{kpis.unassigned ?? 0}</b>
                    </div>
                    <div className="card wi-kpi wi-kpi-red">
                        <span className="wi-kpi-lbl">{t('Overdue')}</span>
                        <b className="wi-kpi-val">{kpis.overdue ?? 0}</b>
                    </div>
                    <div className="card wi-kpi wi-kpi-green">
                        <span className="wi-kpi-lbl">{t('Finished today')}</span>
                        <b className="wi-kpi-val">{kpis.done_today ?? 0}</b>
                    </div>
                </section>

                {f.rule !== '' && (
                    <div className="wi-rule-banner">
                        <Filter size={16} />
                        <span>
                            <b>{t('Filtered')}:</b>{' '}
                            {safeRuleLabel.length ? safeRuleLabel.map((n) => t(n)).join(' · ') : f.rule}
                        </span>
                        <button type="button" className="btn sm" onClick={() => apply({ ...f, rule: '' })}>
                            {t('Show all work')}
                        </button>
                    </div>
                )}

                {safePool.length > 0 && (
                    <section className="wi-pool-section">
                        <div className="wi-pool-head">
                            <div className="wi-pool-title">
                                <Inbox size={18} />
                                <div>
                                    <h3>{t('Not assigned to anyone — pick these up first')}</h3>
                                    <p>
                                        {t('Work sitting in the pool can be picked up by whoever is free, or handed to a team member.')}
                                    </p>
                                </div>
                            </div>
                            <span className="wi-badge wi-badge-amber">
                                {safePool.length} {t('waiting')}
                            </span>
                        </div>
                        <div className="wi-list">
                            {safePool.map((task) => (
                                <TaskCard key={task.id} task={task} onDone={setDoneTask} />
                            ))}
                        </div>
                    </section>
                )}

                <section className="card wi-control-card">
                    <div className="wi-control-head">
                        <h3>{t("Everyone's work")}</h3>
                        <span className="wi-control-count">
                            {visibleTasks.length} {t('tasks')}
                        </span>
                    </div>

                    <div className="wi-filters-row wi-filters-control">
                        <div className="wi-search-box">
                            <Search size={15} className="wi-search-ico" />
                            <input
                                type="text"
                                placeholder={t('Search invoice, customer, or phone')}
                                value={f.q}
                                onChange={(e) => setF({ ...f, q: e.target.value })}
                                onKeyDown={(e) => e.key === 'Enter' && apply(f)}
                            />
                        </div>

                        <select
                            className="wi-select"
                            value={f.status}
                            onChange={(e) => apply({ ...f, status: e.target.value })}
                            aria-label={t('Status')}
                        >
                            <option value="open">{t('Open')}</option>
                            <option value="progress">{t('In progress')}</option>
                            <option value="done">{t('Done')}</option>
                            <option value="all">{t('All')}</option>
                        </select>

                        <select
                            className="wi-select"
                            value={f.source}
                            onChange={(e) => apply({ ...f, source: e.target.value })}
                            aria-label={t('Source')}
                        >
                            <option value="">{t('All sources')}</option>
                            {Object.entries(safeSources).map(([k, v]) => (
                                <option key={k} value={k}>
                                    {t(v)}
                                </option>
                            ))}
                        </select>

                        <select
                            className="wi-select"
                            value={f.assignee}
                            onChange={(e) => apply({ ...f, assignee: e.target.value })}
                            aria-label={t('Assignee')}
                        >
                            <option value="">{t('Everyone')}</option>
                            <option value="pool">{t('Pool (Unassigned)')}</option>
                            {safeStaff.map((s) => (
                                <option key={s.id} value={s.id}>
                                    {s.name}
                                </option>
                            ))}
                        </select>

                        <select
                            className="wi-select"
                            value={f.due}
                            onChange={(e) => apply({ ...f, due: e.target.value })}
                            aria-label={t('Time')}
                        >
                            <option value="">{t('Any time')}</option>
                            <option value="today">{t('Due today')}</option>
                            <option value="overdue">{t('Overdue')}</option>
                        </select>
                    </div>

                    {/* Desktop Table */}
                    <div className="tbl-wrap wi-control-desktop">
                        <table className="tbl">
                            <thead>
                                <tr>
                                    <th>{t('Task')}</th>
                                    <th>{t('Source')}</th>
                                    <th>{t('Assigned to')}</th>
                                    <th>{t('Time')}</th>
                                    <th>{t('Priority')}</th>
                                    <th>{t('Status')}</th>
                                    <th>{t('Reassign & Actions')}</th>
                                </tr>
                            </thead>
                            <tbody>
                                {visibleTasks.map((task) => {
                                    const active = task.status === 'open' || task.status === 'in_progress';
                                    return (
                                        <tr key={task.id}>
                                            <td className="wi-td-title">
                                                <div>{task.title}</div>
                                                {task.link && (
                                                    <Link href={task.link} className="wi-inline-link">
                                                        <span>{t(task.link_label || 'Open')}</span>
                                                        <ArrowUpRight size={12} />
                                                    </Link>
                                                )}
                                            </td>
                                            <td>{t(safeSources[task.source] || task.source_label || task.source)}</td>
                                            <td>{task.assignee_label}</td>
                                            <td className={task.is_overdue ? 'wi-td-overdue' : ''}>
                                                {task.due
                                                    ? task.due.text
                                                    : task.status === 'done' || task.status === 'auto_closed'
                                                        ? '—'
                                                        : t('Due today')}
                                            </td>
                                            <td>
                                                <span
                                                    className={`wi-badge wi-badge-${task.priority === 'critical' ? 'red' : task.priority === 'urgent' ? 'amber' : 'grey'}`}
                                                >
                                                    {t(task.priority_label || task.priority)}
                                                </span>
                                            </td>
                                            <td>
                                                {task.status === 'done' && (
                                                    <span className="wi-badge wi-badge-green">{t('Done')}</span>
                                                )}
                                                {task.status === 'auto_closed' && (
                                                    <span className="wi-badge wi-badge-grey">
                                                        {t('Resolved on its own')}
                                                    </span>
                                                )}
                                                {task.status === 'open' && (
                                                    <span className="wi-badge wi-badge-grey">{t('Open')}</span>
                                                )}
                                                {task.status === 'in_progress' && (
                                                    <span className="wi-badge wi-badge-purple">{t('In progress')}</span>
                                                )}
                                            </td>
                                            <td>
                                                {active ? (
                                                    <div className="wi-cell-actions">
                                                        <select
                                                            className="wi-reassign-select"
                                                            value={task.assignee_id || ''}
                                                            aria-label={t('Give to someone else')}
                                                            onChange={(e) => reassign(task.id, e.target.value)}
                                                        >
                                                            <option value="">{t('Pool (Unassigned)')}</option>
                                                            {safeStaff.map((s) => (
                                                                <option key={s.id} value={s.id}>
                                                                    {s.name}
                                                                </option>
                                                            ))}
                                                        </select>
                                                        <div className="wi-cell-btns">
                                                            {task.status === 'open' && (
                                                                <button
                                                                    type="button"
                                                                    className="btn sm"
                                                                    onClick={() => startTask(task.id)}
                                                                >
                                                                    <Play size={12} />
                                                                    <span>{t('Start')}</span>
                                                                </button>
                                                            )}
                                                            <button
                                                                type="button"
                                                                className="btn sm"
                                                                onClick={() => setDoneTask(task)}
                                                            >
                                                                <Check size={12} />
                                                                <span>{t('Done')}</span>
                                                            </button>
                                                        </div>
                                                    </div>
                                                ) : (
                                                    <span className="wi-muted-dash">—</span>
                                                )}
                                            </td>
                                        </tr>
                                    );
                                })}
                                {visibleTasks.length === 0 && (
                                    <tr>
                                        <td colSpan={7}>
                                            <div className="wi-relief-empty wi-relief-inline">
                                                <div className="wi-relief-icon">
                                                    <CheckCircle2 size={26} />
                                                </div>
                                                <h3>{t('No tasks — all clear.')}</h3>
                                                <p>{t('Your team has no pending items matching this view.')}</p>
                                            </div>
                                        </td>
                                    </tr>
                                )}
                            </tbody>
                        </table>
                    </div>

                    {/* Phone Cards (<= 767px) */}
                    <div className="wi-control-mobile">
                        {visibleTasks.map((task) => {
                            const active = task.status === 'open' || task.status === 'in_progress';
                            return (
                                <div key={task.id} className="wi-mcard">
                                    <div className="wi-mcard-badges">
                                        <span
                                            className={`wi-badge wi-badge-${task.priority === 'critical' ? 'red' : task.priority === 'urgent' ? 'amber' : 'grey'}`}
                                        >
                                            {t(task.priority_label || task.priority)}
                                        </span>
                                        <span className="wi-badge wi-badge-grey">
                                            {t(safeSources[task.source] || task.source_label || task.source)}
                                        </span>
                                        {task.due && (
                                            <span className={`wi-badge ${task.is_overdue ? 'wi-badge-red' : 'wi-badge-amber'}`}>
                                                {task.due.text}
                                            </span>
                                        )}
                                    </div>
                                    <div className="wi-mcard-title">{task.title}</div>
                                    <div className="wi-mcard-meta">
                                        {t('Assigned to')}: <b>{task.assignee_label}</b>
                                    </div>
                                    {active && (
                                        <div className="wi-mcard-controls">
                                            <select
                                                className="wi-reassign-select"
                                                value={task.assignee_id || ''}
                                                aria-label={t('Give to someone else')}
                                                onChange={(e) => reassign(task.id, e.target.value)}
                                            >
                                                <option value="">{t('Pool (Unassigned)')}</option>
                                                {safeStaff.map((s) => (
                                                    <option key={s.id} value={s.id}>
                                                        {s.name}
                                                    </option>
                                                ))}
                                            </select>
                                            <div className="wi-mcard-btns">
                                                {task.link && (
                                                    <Link href={task.link} className="btn pri sm">
                                                        <span>{t(task.link_label || 'Open')}</span>
                                                        <ArrowUpRight size={13} />
                                                    </Link>
                                                )}
                                                {task.status === 'open' && (
                                                    <button
                                                        type="button"
                                                        className="btn sm"
                                                        onClick={() => startTask(task.id)}
                                                    >
                                                        {t('Start')}
                                                    </button>
                                                )}
                                                <button
                                                    type="button"
                                                    className="btn sm"
                                                    onClick={() => setDoneTask(task)}
                                                >
                                                    {t('Done')}
                                                </button>
                                            </div>
                                        </div>
                                    )}
                                </div>
                            );
                        })}
                        {visibleTasks.length === 0 && (
                            <div className="wi-relief-empty wi-relief-inline">
                                <div className="wi-relief-icon">
                                    <CheckCircle2 size={26} />
                                </div>
                                <h3>{t('No tasks — all clear.')}</h3>
                                <p>{t('Your team has no pending items matching this view.')}</p>
                            </div>
                        )}
                    </div>
                </section>

                <DoneModal task={doneTask} onClose={() => setDoneTask(null)} />
                {newOpen && <NewTaskModal staff={safeStaff} onClose={() => setNewOpen(false)} />}
            </div>
        </AppLayout>
    );
}
