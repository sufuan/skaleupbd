import { Head, Link, router } from '@inertiajs/react';
import { useMemo, useState } from 'react';
import { Bell, CheckCircle2, Clock, Sliders, UserCheck, Users } from 'lucide-react';
import AppLayout from '@/Layouts/AppLayout';
import { t } from '@/lib/i18n';
import { summarizeWorkInboxRules } from '@/lib/step11Modules';

function SwitchBtn({ checked, onClick, label }) {
    return (
        <button
            type="button"
            role="switch"
            aria-checked={Boolean(checked)}
            aria-label={label}
            className={`wi-switch${checked ? ' is-on' : ''}`}
            onClick={onClick}
        >
            <span className="wi-switch-thumb" />
        </button>
    );
}

export default function Settings({
    groups = [],
    toggles = {},
    staff = [],
    priorities = {},
    assignees = {},
}) {
    const safeGroups = Array.isArray(groups) ? groups : [];
    const safeStaff = Array.isArray(staff) ? staff : [];
    const safePriorities = priorities && typeof priorities === 'object' ? priorities : {};
    const safeAssignees = assignees && typeof assignees === 'object' ? assignees : {};

    const [rules, setRules] = useState(() => {
        const out = {};
        safeGroups.forEach((g) =>
            (g.rules || []).forEach((r) => {
                out[r.key] = {
                    enabled: Boolean(r.enabled),
                    value: r.value,
                    unit: r.unit,
                    priority: r.priority,
                    push: Boolean(r.push),
                    assign: r.assign,
                    assign_user: r.assign_user || '',
                };
            }),
        );
        return out;
    });
    const [tg, setTg] = useState({
        notify_new: Boolean(toggles.notify_new),
        notify_overdue: Boolean(toggles.notify_overdue),
        auto_close: Boolean(toggles.auto_close),
        my_work_enabled: Boolean(toggles.my_work_enabled),
    });

    const summary = useMemo(() => summarizeWorkInboxRules(safeGroups, rules), [safeGroups, rules]);

    const save = (nextRules, nextTg) =>
        router.post('/work-inbox/settings', { rules: nextRules, toggles: nextTg }, { preserveScroll: true });

    const setRule = (key, patch, commit = true) => {
        const next = { ...rules, [key]: { ...rules[key], ...patch } };
        setRules(next);
        if (commit) save(next, tg);
    };

    const setToggle = (name, value) => {
        const next = { ...tg, [name]: value };
        setTg(next);
        save(rules, next);
    };

    return (
        <AppLayout>
            <Head title={t('Work Inbox Settings')} />

            <div className="wi-page">
                <header className="sn-page-head">
                    <div className="sn-page-head-left">
                        <h1 className="sn-page-title">{t('Work Inbox Settings')}</h1>
                        <p className="sn-page-sub">
                            {t('The system checks these rules every ~5 minutes. A rule that is off creates no tasks. Time, priority, and assignee can all be updated here.')}
                        </p>
                    </div>
                    <div className="sn-page-head-actions">
                        <Link href="/work-inbox/my" className="btn">
                            <UserCheck size={15} />
                            <span>{t('My Work')}</span>
                        </Link>
                        <Link href="/work-inbox/control" className="btn">
                            <Users size={15} />
                            <span>{t('Work Control')}</span>
                        </Link>
                    </div>
                </header>

                <section className="wi-kpis wi-kpis-4" aria-label={t('Rules summary')}>
                    <div className="card wi-kpi">
                        <span className="wi-kpi-lbl">{t('Active rules')}</span>
                        <b className="wi-kpi-val">
                            {summary.enabled} / {summary.total}
                        </b>
                    </div>
                    <div className="card wi-kpi wi-kpi-green">
                        <span className="wi-kpi-lbl">{t('Auto-close')}</span>
                        <b className="wi-kpi-val wi-kpi-sm">{tg.auto_close ? t('On') : t('Off')}</b>
                    </div>
                    <div className="card wi-kpi">
                        <span className="wi-kpi-lbl">{t('My Work page')}</span>
                        <b className="wi-kpi-val wi-kpi-sm">{tg.my_work_enabled ? t('On') : t('Off')}</b>
                    </div>
                    <div className="card wi-kpi">
                        <span className="wi-kpi-lbl">{t('Bell alerts')}</span>
                        <b className="wi-kpi-val wi-kpi-sm">{tg.notify_new ? t('On') : t('Off')}</b>
                    </div>
                </section>

                <div className="wi-settings-groups">
                    {safeGroups.map((g) => {
                        const groupStat = summary.perGroup[g.key] || { enabled: 0, total: (g.rules || []).length };
                        return (
                            <section key={g.key} className="card wi-rule-card">
                                <div className="wi-rule-group-head">
                                    <div className="wi-rule-group-title">
                                        <Sliders size={16} />
                                        <h3>{t(g.label)}</h3>
                                    </div>
                                    <span className="wi-badge wi-badge-purple">
                                        {groupStat.enabled} / {g.count ?? groupStat.total} {t('active')}
                                    </span>
                                </div>

                                <div className="wi-rule-list">
                                    {(g.rules || []).map((r) => {
                                        const c = rules[r.key] || r;
                                        return (
                                            <div key={r.key} className={`wi-rule-row${c.enabled ? '' : ' is-off'}`}>
                                                <div className="wi-rule-lead">
                                                    <SwitchBtn
                                                        checked={c.enabled}
                                                        label={t(r.name)}
                                                        onClick={() => setRule(r.key, { enabled: !c.enabled })}
                                                    />
                                                    <div className="wi-rule-copy">
                                                        <div className="wi-rule-name">
                                                            <span className="wi-rule-num">#{r.num}</span>
                                                            <span>{t(r.name)}</span>
                                                        </div>
                                                        <div className="wi-rule-desc">{t(r.desc)}</div>
                                                    </div>
                                                </div>

                                                <div className="wi-rule-controls">
                                                    {r.immediate ? (
                                                        <div className="wi-rule-fld wi-rule-immediate">
                                                            <span className="wi-rule-fld-lbl">{t('Timing')}</span>
                                                            <span className="wi-badge wi-badge-grey">
                                                                <Clock size={12} />
                                                                <span>{t('Right away')}</span>
                                                            </span>
                                                        </div>
                                                    ) : (
                                                        <label className="wi-rule-fld">
                                                            <span className="wi-rule-fld-lbl">{t('Time')}</span>
                                                            <div className="wi-rule-time-pair">
                                                                <input
                                                                    type="number"
                                                                    min="0"
                                                                    value={c.value}
                                                                    onChange={(e) =>
                                                                        setRule(r.key, { value: e.target.value }, false)
                                                                    }
                                                                    onBlur={() => save(rules, tg)}
                                                                />
                                                                <select
                                                                    value={c.unit}
                                                                    onChange={(e) =>
                                                                        setRule(r.key, { unit: e.target.value })
                                                                    }
                                                                >
                                                                    <option value="minutes">{t('Minutes')}</option>
                                                                    <option value="hours">{t('Hours')}</option>
                                                                    <option value="days">{t('Days')}</option>
                                                                </select>
                                                            </div>
                                                        </label>
                                                    )}

                                                    <label className="wi-rule-fld">
                                                        <span className="wi-rule-fld-lbl">{t('Priority')}</span>
                                                        <select
                                                            value={c.priority}
                                                            onChange={(e) =>
                                                                setRule(r.key, { priority: e.target.value })
                                                            }
                                                        >
                                                            {Object.entries(safePriorities).map(([k, v]) => (
                                                                <option key={k} value={k}>
                                                                    {t(v)}
                                                                </option>
                                                            ))}
                                                        </select>
                                                    </label>

                                                    <label className="wi-rule-fld">
                                                        <span className="wi-rule-fld-lbl">{t('Assign to')}</span>
                                                        <select
                                                            value={c.assign}
                                                            onChange={(e) =>
                                                                setRule(r.key, { assign: e.target.value })
                                                            }
                                                        >
                                                            {Object.entries(safeAssignees).map(([k, v]) => (
                                                                <option key={k} value={k}>
                                                                    {t(v)}
                                                                </option>
                                                            ))}
                                                        </select>
                                                    </label>

                                                    {c.assign === 'staff' && (
                                                        <label className="wi-rule-fld">
                                                            <span className="wi-rule-fld-lbl">{t('Staff')}</span>
                                                            <select
                                                                value={c.assign_user}
                                                                onChange={(e) =>
                                                                    setRule(r.key, {
                                                                        assign_user: e.target.value
                                                                            ? Number(e.target.value)
                                                                            : '',
                                                                    })
                                                                }
                                                            >
                                                                <option value="">{t('Select')}</option>
                                                                {safeStaff.map((s) => (
                                                                    <option key={s.id} value={s.id}>
                                                                        {s.name}
                                                                    </option>
                                                                ))}
                                                            </select>
                                                        </label>
                                                    )}

                                                    <div className="wi-rule-fld wi-rule-push">
                                                        <span className="wi-rule-fld-lbl">{t('Browser push')}</span>
                                                        <SwitchBtn
                                                            checked={c.push}
                                                            label={t('Browser push')}
                                                            onClick={() => setRule(r.key, { push: !c.push })}
                                                        />
                                                    </div>
                                                </div>
                                            </div>
                                        );
                                    })}
                                </div>
                            </section>
                        );
                    })}

                    <section className="card wi-rule-card">
                        <div className="wi-rule-group-head">
                            <div className="wi-rule-group-title">
                                <Bell size={16} />
                                <h3>{t('Notifications & Behavior')}</h3>
                            </div>
                            <span className="wi-badge wi-badge-green">
                                <CheckCircle2 size={12} />
                                <span>{t('Auto-saved')}</span>
                            </span>
                        </div>

                        <div className="wi-rule-list">
                            <div className="wi-toggle-row">
                                <SwitchBtn
                                    checked={tg.notify_new}
                                    label={t('Bell notification when a new task arrives')}
                                    onClick={() => setToggle('notify_new', !tg.notify_new)}
                                />
                                <div className="wi-rule-copy">
                                    <div className="wi-rule-name">
                                        {t('Bell notification when a new task arrives')}
                                    </div>
                                    <div className="wi-rule-desc">
                                        {t('It goes to the assigned person right away; the sidebar also shows a count next to Work Inbox.')}
                                    </div>
                                </div>
                            </div>

                            <div className="wi-toggle-row">
                                <SwitchBtn
                                    checked={tg.notify_overdue}
                                    label={t('Remind again when a task is overdue')}
                                    onClick={() => setToggle('notify_overdue', !tg.notify_overdue)}
                                />
                                <div className="wi-rule-copy">
                                    <div className="wi-rule-name">{t('Remind again when a task is overdue')}</div>
                                    <div className="wi-rule-desc">
                                        {t('When the time runs out, the assigned person is reminded once more; if it is very urgent, the supervisor gets it too.')}
                                    </div>
                                </div>
                            </div>

                            <div className="wi-toggle-row">
                                <SwitchBtn
                                    checked={tg.auto_close}
                                    label={t('Task closes itself when the problem is fixed')}
                                    onClick={() => setToggle('auto_close', !tg.auto_close)}
                                />
                                <div className="wi-rule-copy">
                                    <div className="wi-rule-name">
                                        {t('Task closes itself when the problem is fixed')}
                                    </div>
                                    <div className="wi-rule-desc">
                                        {t('For example, when an order is Delivered, the "Shipped stuck" task closes on its own — the reason stays in the history.')}
                                    </div>
                                </div>
                            </div>

                            <div className="wi-toggle-row">
                                <SwitchBtn
                                    checked={tg.my_work_enabled}
                                    label={t('Turn on the My Work page')}
                                    onClick={() => setToggle('my_work_enabled', !tg.my_work_enabled)}
                                />
                                <div className="wi-rule-copy">
                                    <div className="wi-rule-name">{t('Turn on the My Work page')}</div>
                                    <div className="wi-rule-desc">
                                        {t('When on, each staff member sees their own work on a separate My Work page; when off, all work is done from Work Control.')}
                                    </div>
                                </div>
                            </div>
                        </div>
                    </section>
                </div>
            </div>
        </AppLayout>
    );
}
