import { Head, Link, router } from '@inertiajs/react';
import { useMemo, useState } from 'react';
import {
    CheckCheck,
    CheckCircle2,
    Plus,
    Search,
    Settings2,
    SlidersHorizontal,
    Users,
} from 'lucide-react';
import AppLayout from '@/Layouts/AppLayout';
import { t } from '@/lib/i18n';
import { filterWorkInboxTasks } from '@/lib/step11Modules';
import { DoneModal, NewTaskModal, TaskCard } from './parts';

export default function MyWork({ kpis = {}, tasks = [], staff = [], sources = {} }) {
    const safeTasks = Array.isArray(tasks) ? tasks : [];
    const safeSources = sources && typeof sources === 'object' && !Array.isArray(sources) ? sources : {};
    const safeStaff = Array.isArray(staff) ? staff : [];

    const [doneTask, setDoneTask] = useState(null);
    const [newOpen, setNewOpen] = useState(false);
    const [tab, setTab] = useState('open');
    const [q, setQ] = useState('');
    const [source, setSource] = useState('');
    const [due, setDue] = useState('');
    const [checked, setChecked] = useState({});

    const visible = useMemo(
        () => filterWorkInboxTasks(safeTasks, { tab, source, due, q }),
        [safeTasks, tab, source, due, q],
    );

    const counts = useMemo(
        () => ({
            open: safeTasks.filter((tk) => tk.status === 'open').length,
            progress: safeTasks.filter((tk) => tk.status === 'in_progress').length,
            done: safeTasks.filter((tk) => tk.status === 'done' || tk.status === 'auto_closed').length,
        }),
        [safeTasks],
    );

    const checkedIds = Object.entries(checked)
        .filter(([, v]) => v)
        .map(([k]) => Number(k));

    const bulkDone = () => {
        if (checkedIds.length === 0) return;
        router.post(
            '/work-inbox/tasks/bulk-done',
            { ids: checkedIds },
            {
                preserveScroll: true,
                onSuccess: () => setChecked({}),
            },
        );
    };

    const hasFilters = Boolean(q.trim() || source || due);
    const clearFilters = () => {
        setQ('');
        setSource('');
        setDue('');
    };

    return (
        <AppLayout>
            <Head title={t('My Work')} />

            <div className="wi-page">
                <header className="sn-page-head">
                    <div className="sn-page-head-left">
                        <h1 className="sn-page-title">{t('My Work')}</h1>
                        <p className="sn-page-sub">
                            {t('Every order call, courier issue, Woo sync problem, and stock alert needing your attention — one clear queue.')}
                        </p>
                    </div>
                    <div className="sn-page-head-actions">
                        <Link href="/work-inbox/control" className="btn">
                            <Users size={15} />
                            <span>{t('Work Control')}</span>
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

                <section className="wi-kpis" aria-label={t('Work summary')}>
                    <div className="card wi-kpi">
                        <span className="wi-kpi-lbl">{t('Open tasks')}</span>
                        <b className="wi-kpi-val">{kpis.open ?? 0}</b>
                    </div>
                    <div className="card wi-kpi wi-kpi-red">
                        <span className="wi-kpi-lbl">{t('Overdue')}</span>
                        <b className="wi-kpi-val">{kpis.overdue ?? 0}</b>
                    </div>
                    <div className="card wi-kpi wi-kpi-amber">
                        <span className="wi-kpi-lbl">{t('Due today')}</span>
                        <b className="wi-kpi-val">{kpis.due_today ?? 0}</b>
                    </div>
                    <div className="card wi-kpi wi-kpi-red">
                        <span className="wi-kpi-lbl">{t('Very urgent')}</span>
                        <b className="wi-kpi-val">{kpis.critical ?? 0}</b>
                    </div>
                    <div className="card wi-kpi wi-kpi-green">
                        <span className="wi-kpi-lbl">{t('Finished today')}</span>
                        <b className="wi-kpi-val">{kpis.done_today ?? 0}</b>
                    </div>
                </section>

                <section className="card wi-toolbar-card">
                    <div className="wi-tabs-row" role="tablist" aria-label={t('Task status')}>
                        <button
                            type="button"
                            role="tab"
                            aria-selected={tab === 'open'}
                            className={`wi-tab${tab === 'open' ? ' active' : ''}`}
                            onClick={() => setTab('open')}
                        >
                            <span>{t('Open')}</span>
                            <span className="wi-tab-count">{counts.open}</span>
                        </button>
                        <button
                            type="button"
                            role="tab"
                            aria-selected={tab === 'progress'}
                            className={`wi-tab${tab === 'progress' ? ' active' : ''}`}
                            onClick={() => setTab('progress')}
                        >
                            <span>{t('In progress')}</span>
                            <span className="wi-tab-count">{counts.progress}</span>
                        </button>
                        <button
                            type="button"
                            role="tab"
                            aria-selected={tab === 'done'}
                            className={`wi-tab${tab === 'done' ? ' active' : ''}`}
                            onClick={() => setTab('done')}
                        >
                            <span>{t('Done')}</span>
                            <span className="wi-tab-count">{counts.done}</span>
                        </button>

                        {checkedIds.length > 0 && (
                            <button type="button" className="btn pri sm wi-bulk-btn" onClick={bulkDone}>
                                <CheckCheck size={14} />
                                <span>
                                    {t('Complete selected')} ({checkedIds.length})
                                </span>
                            </button>
                        )}
                    </div>

                    <div className="wi-filters-row">
                        <div className="wi-search-box">
                            <Search size={15} className="wi-search-ico" />
                            <input
                                type="text"
                                placeholder={t('Search invoice, customer, or phone')}
                                value={q}
                                onChange={(e) => setQ(e.target.value)}
                            />
                        </div>

                        <select
                            className="wi-select"
                            value={source}
                            onChange={(e) => setSource(e.target.value)}
                            aria-label={t('Filter by source')}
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
                            value={due}
                            onChange={(e) => setDue(e.target.value)}
                            aria-label={t('Filter by due time')}
                        >
                            <option value="">{t('Any time')}</option>
                            <option value="today">{t('Due today')}</option>
                            <option value="overdue">{t('Overdue')}</option>
                        </select>

                        {hasFilters && (
                            <button type="button" className="btn sm" onClick={clearFilters}>
                                <SlidersHorizontal size={13} />
                                <span>{t('Reset')}</span>
                            </button>
                        )}
                    </div>
                </section>

                <section className="wi-list" aria-live="polite">
                    {visible.map((task) => (
                        <TaskCard
                            key={task.id}
                            task={task}
                            onDone={setDoneTask}
                            selectable
                            checked={!!checked[task.id]}
                            onCheck={(id, v) => setChecked((p) => ({ ...p, [id]: v }))}
                        />
                    ))}

                    {visible.length === 0 && (
                        <div className="card wi-relief-empty">
                            <div className="wi-relief-icon">
                                <CheckCircle2 size={30} />
                            </div>
                            <h3>
                                {hasFilters
                                    ? t('No matching tasks found')
                                    : tab === 'done'
                                        ? t('No completed tasks in this view yet')
                                        : t('All caught up — nothing waiting here')}
                            </h3>
                            <p>
                                {hasFilters
                                    ? t('Try clearing your search or source filter to see all remaining tasks.')
                                    : t('Everything is handled right now. Take a breath — new order calls, courier alerts, or stock warnings will show up here automatically.')}
                            </p>
                            {hasFilters && (
                                <button type="button" className="btn sm" onClick={clearFilters}>
                                    {t('Show all tasks')}
                                </button>
                            )}
                        </div>
                    )}
                </section>

                <DoneModal task={doneTask} onClose={() => setDoneTask(null)} />
                {newOpen && <NewTaskModal staff={safeStaff} onClose={() => setNewOpen(false)} />}
            </div>
        </AppLayout>
    );
}
