import { Head, router } from '@inertiajs/react';
import { useState } from 'react';
import {
    AlertCircle,
    ArrowRight,
    CheckCircle2,
    HelpCircle,
    MessageCircle,
    Phone,
    ShoppingBag,
    TrendingUp,
    X,
} from 'lucide-react';
import AppLayout from '@/Layouts/AppLayout';
import MarketingStudioNav from '@/Components/MarketingStudioNav';
import { fmt, fmtNum } from './parts';
import { t } from '@/lib/i18n';

const PERIODS = [['today', 'Today'], ['7d', '7 days'], ['30d', '30 days']];
const STAGES = [
    { name: 'Wrote to you', def: 'Messaged you at least once in this period.' },
    { name: 'Showed interest', def: 'Asked about the price, stock, size or delivery.' },
    { name: 'Ready to order', def: 'Shared a phone number or address, or said they will take it.' },
    { name: 'Ordered', def: 'An order was created for them.' },
];
const STUCK_LABELS = ['Only wrote', 'Interested, did not move on', 'Ready to order, not ordered', 'Ordered'];
const STUCK_COLORS = ['#94A3B8', '#5B21B6', '#7C3AED', '#12805C'];
const TASK_TEXT = {
    complaint: {
        title: ':count complaints waiting for a reply',
        title1: ':count complaint waiting for a reply',
        reason: 'They mentioned a wrong product, a delay or damage. Look at these first.',
        cta: 'See complaints',
        urgent: 'Urgent',
    },
    ready: {
        title: ':count people are ready to order, but have not ordered',
        title1: ':count person is ready to order, but has not ordered',
        reason: 'They shared contact details. A fast follow-up wins the sale.',
        cta: 'Send message',
        urgent: 'Now',
    },
    interested: {
        title: ':count people asked about price or delivery and stopped',
        title1: ':count person asked about price or delivery and stopped',
        reason: 'They asked, then went quiet. A message can bring them back.',
        cta: 'Send offer',
        urgent: 'Today',
    },
};

const taskTitle = (kind, count) => {
    const tx = TASK_TEXT[kind];
    if (!tx) return '';
    return t(count === 1 && tx.title1 ? tx.title1 : tx.title, { count: fmtNum(count) });
};

const REASON_LABELS = {
    intent_price: 'Asked about the price',
    intent_stock: 'Asked about stock',
    intent_delivery: 'Asked about delivery',
    intent_bargain: 'Tried to bargain',
    order_intent: 'Said they will take it',
    contact_shared: 'Shared phone or address',
    order_created: 'An order was created',
    closed_ordered: 'Closed - ordered',
    closed_spam: 'Closed - spam',
    angry: 'Sounded angry',
    intent_disagreement: 'Rule and AI read this differently',
    backfill: 'Worked out from old messages',
};

const xsrf = () => (document.cookie.match(/XSRF-TOKEN=([^;]+)/) || [])[1] || '';
async function api(path, opts = {}) {
    const res = await fetch(path, {
        credentials: 'same-origin',
        headers: {
            'X-XSRF-TOKEN': decodeURIComponent(xsrf()),
            Accept: 'application/json',
            'Content-Type': 'application/json',
        },
        ...opts,
    });
    return res.ok ? res.json().catch(() => ({})) : null;
}

export default function Growth({ summary = {}, phase2 = null, audit_candidates = [], tasks = [], can_revenue = true }) {
    const [period, setPeriod] = useState(summary.period || '30d');
    const [taskList, setTaskList] = useState(tasks || []);
    const [openStage, setOpenStage] = useState(null);
    const [drawer, setDrawer] = useState(null);
    const [why, setWhy] = useState({});
    const [busy, setBusy] = useState(false);
    const [toast, setToast] = useState('');
    const [auditState, setAuditState] = useState(phase2?.audit || { total: 0, correct: 0, accuracy_pct: null, target: 50, pass_pct: 90, passed: false });
    const [auditList, setAuditList] = useState(audit_candidates || []);

    const submitAudit = async (conversationId, expectedStage) => {
        const res = await api('/marketing/growth/audits', {
            method: 'POST',
            body: JSON.stringify({ conversation_id: conversationId, expected_stage: Number(expectedStage) }),
        });
        if (res && res.ok) {
            setAuditState(res.audit);
            setAuditList((prev) => prev.filter((x) => x.conversation_id !== conversationId));
            showToast(t('Audit saved'));
        }
    };

    const showToast = (m) => {
        setToast(m);
        setTimeout(() => setToast(''), 2600);
    };
    const goPeriod = (p) => {
        setPeriod(p);
        router.get('/marketing/growth', { period: p }, { preserveScroll: true });
    };

    const openTask = async (task) => {
        const data = await api(`/marketing/growth/tasks/${task.id}/customers`);
        if (data) setDrawer({ task, customers: data.customers || [] });
    };
    const setStatus = async (task, status) => {
        const data = await api(`/marketing/growth/tasks/${task.id}/status`, {
            method: 'POST',
            body: JSON.stringify({ status }),
        });
        if (data) setTaskList((l) => l.map((x) => (x.id === task.id ? { ...x, status } : x)));
    };
    const markDrafted = (cid) =>
        setDrawer((d) =>
            d
                ? { ...d, customers: d.customers.map((c) => (c.conversation_id === cid ? { ...c, drafted: true } : c)) }
                : d,
        );
    const draftOne = async (task, c) => {
        setBusy(true);
        const data = await api(`/marketing/growth/tasks/${task.id}/drafts`, {
            method: 'POST',
            body: JSON.stringify({ conversation_id: c.conversation_id }),
        });
        setBusy(false);
        if (data && data.created) {
            markDrafted(c.conversation_id);
            showToast(t('Draft made - review and send it from the Inbox'));
        }
    };
    const draftAll = async (task) => {
        setBusy(true);
        const data = await api(`/marketing/growth/tasks/${task.id}/drafts`, {
            method: 'POST',
            body: JSON.stringify({}),
        });
        setBusy(false);
        if (data) {
            setDrawer((d) =>
                d
                    ? { ...d, customers: d.customers.map((c) => (c.window_open ? { ...c, drafted: true } : c)) }
                    : d,
            );
            showToast(t(':count drafts made in the Inbox', { count: fmtNum(data.created) }));
        }
    };
    const logCall = async (task, c) => {
        const data = await api(`/marketing/growth/tasks/${task.id}/calls`, {
            method: 'POST',
            body: JSON.stringify({ conversation_id: c.conversation_id }),
        });
        if (data) showToast(t('Call logged'));
    };
    const loadWhy = async (c) => {
        if (why[c.conversation_id]) {
            setWhy((w) => ({ ...w, [c.conversation_id]: null }));
            return;
        }
        const data = await api(`/marketing/growth/conversations/${c.conversation_id}/why`);
        if (data) setWhy((w) => ({ ...w, [c.conversation_id]: data.events || [] }));
    };

    const s = {
        wrote: 0,
        ordered: 0,
        conversion_pct: null,
        prev: { wrote: 0, ordered: 0, conversion_pct: null },
        reached: {},
        stuck: {},
        step_pct: {},
        ...summary,
    };
    const reached = s.reached || {};
    const stuck = s.stuck || {};
    const stuckTotal = [stuck[0] || 0, stuck[1] || 0, stuck[2] || 0, s.ordered || 0];

    return (
        <AppLayout title={t('Sales Growth')}>
            <Head title={t('Marketing - Sales Growth')} />
            <div className="sn-page mkt-page">
                <div className="sn-page-head">
                    <div>
                        <div style={{ display: 'flex', alignItems: 'center', gap: 8, flexWrap: 'wrap' }}>
                            <h1 className="sn-page-title" style={{ margin: 0 }}>{t('Sales Growth')}</h1>
                            {s.estimated && !s.data_check && (
                                <span className="hrm-chip amber">{t('Estimated')}</span>
                            )}
                        </div>
                        <p className="sn-page-sub">{t('Who is stuck, and what to do today so more of them order.')}</p>
                    </div>
                    <div className="hrm-tabs" style={{ marginBottom: 0 }}>
                        {PERIODS.map(([p, label]) => (
                            <button
                                key={p}
                                type="button"
                                className={`hrm-tab${period === p ? ' act' : ''}`}
                                onClick={() => goPeriod(p)}
                            >
                                {t(label)}
                            </button>
                        ))}
                    </div>
                </div>

                <MarketingStudioNav active="growth" />

                {phase2 && !s.data_check && (
                    <div className="mkt-kpi-grid" style={{ gridTemplateColumns: 'repeat(auto-fit, minmax(190px, 1fr))', marginBottom: 14 }}>
                        <div className="sn-card hrm-kpi">
                            <div className="hrm-kpi-lbl">{t('Stage 4: Delivered')}</div>
                            <div className="hrm-kpi-val green sn-mono">{fmtNum(phase2.delivered)}</div>
                            <div className="hrm-kpi-sub">{t('Offers sent')}: {fmtNum(phase2.offers_sent)} · {t('Recovered')}: {fmtNum(phase2.delivered_non_pos)}</div>
                        </div>
                        {phase2.leak && (
                            <div className="sn-card hrm-kpi" style={{ gridColumn: 'span 2' }}>
                                <div className="hrm-kpi-lbl">{t('Biggest Funnel Leak')}</div>
                                <div style={{ fontWeight: 700, fontSize: 15, marginTop: 4 }}>
                                    {phase2.leak.from} → {phase2.leak.to} ({fmtNum(phase2.leak.drop)} {t('dropped')})
                                </div>
                                <div className="hrm-kpi-sub">{phase2.leak.tip}</div>
                            </div>
                        )}
                        <div className="sn-card hrm-kpi">
                            <div className="hrm-kpi-lbl">{t('50-Chat Audit (90% Gate)')}</div>
                            <div className="hrm-kpi-val sn-mono">
                                {auditState.total}/{auditState.target}
                                {auditState.accuracy_pct !== null ? ` (${auditState.accuracy_pct}%)` : ''}
                            </div>
                            <div className="hrm-kpi-sub">
                                {auditState.passed ? t('Audit passed - Verified') : t('Estimated until 50 chats reach 90%')}
                            </div>
                        </div>
                    </div>
                )}

                {phase2 && phase2.channels && phase2.channels.length > 0 && !s.data_check && (
                    <div className="sn-card cust-list-card" style={{ marginBottom: 14 }}>
                        <div className="hrm-payroll-head">
                            <div>
                                <h4>{t('Funnel by Channel')}</h4>
                                <p>{t('Compare Messenger, WhatsApp, and other connected channels side by side.')}</p>
                            </div>
                        </div>
                        <div className="cust-tbl-desktop">
                            <table className="sn-table cust-table">
                                <thead>
                                    <tr>
                                        <th>{t('Channel')}</th>
                                        <th className="num">{t('Wrote')}</th>
                                        <th className="num">{t('Interested')}</th>
                                        <th className="num">{t('Ready')}</th>
                                        <th className="num">{t('Ordered')}</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {phase2.channels.map((ch) => (
                                        <tr key={ch.channel}>
                                            <td style={{ fontWeight: 600, textTransform: 'capitalize' }}>{ch.channel}</td>
                                            <td className="num sn-mono">{fmtNum(ch.wrote)}</td>
                                            <td className="num sn-mono">{fmtNum(ch.interested)}</td>
                                            <td className="num sn-mono">{fmtNum(ch.ready)}</td>
                                            <td className="num sn-mono">{fmtNum(ch.ordered)}</td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    </div>
                )}

                {s.data_check ? (
                    <div className="sn-card hrm-empty-card">
                        <AlertCircle size={28} strokeWidth={1.6} />
                        <h4>{t('Data check in progress')}</h4>
                        <p>{t('The numbers are being verified. They will appear again when everything adds up.')}</p>
                    </div>
                ) : (
                    <>
                        <div className="mkt-kpi-grid">
                            <div className="sn-card hrm-kpi">
                                <div className="hrm-kpi-top">
                                    <span className="hrm-kpi-lbl">{t('Wrote to you')}</span>
                                    <span className="hrm-kpi-ic violet"><MessageCircle size={16} /></span>
                                </div>
                                <div className="hrm-kpi-val sn-mono">{fmtNum(s.wrote)}</div>
                                <div className="hrm-kpi-sub">
                                    {t('Previous period: :count', { count: fmtNum(s.prev?.wrote) })}
                                </div>
                            </div>

                            <div className="sn-card hrm-kpi">
                                <div className="hrm-kpi-top">
                                    <span className="hrm-kpi-lbl">{t('Ordered')}</span>
                                    <span className="hrm-kpi-ic green"><ShoppingBag size={16} /></span>
                                </div>
                                <div className="hrm-kpi-val green sn-mono">{fmtNum(s.ordered)}</div>
                                <div className="hrm-kpi-sub">
                                    {t('Previous period: :count', { count: fmtNum(s.prev?.ordered) })}
                                </div>
                            </div>

                            <div className="sn-card hrm-kpi">
                                <div className="hrm-kpi-top">
                                    <span className="hrm-kpi-lbl">{t('Wrote to order')}</span>
                                    <span className="hrm-kpi-ic blue"><TrendingUp size={16} /></span>
                                </div>
                                <div className="hrm-kpi-val sn-mono">
                                    {s.conversion_pct === null ? t('Not enough data') : `${s.conversion_pct}%`}
                                </div>
                                <div className="hrm-kpi-sub">
                                    {s.prev?.conversion_pct === null
                                        ? t('Previous period: not enough data')
                                        : t('Previous period: :pct%', { pct: s.prev.conversion_pct })}
                                </div>
                            </div>
                        </div>

                        {s.low_data && (
                            <div className="hrm-policy-banner warn">
                                <AlertCircle size={16} />
                                <span>
                                    {period === '30d'
                                        ? t(
                                            s.wrote === 1
                                                ? 'Not much data in this period (:count person). Percentages would not be trustworthy yet.'
                                                : 'Not much data in this period (:count people). Percentages would not be trustworthy yet.',
                                            { count: fmtNum(s.wrote) },
                                        )
                                        : t(
                                            s.wrote === 1
                                                ? 'Not much data in this period (:count person). Percentages would not be trustworthy - try 30 days.'
                                                : 'Not much data in this period (:count people). Percentages would not be trustworthy - try 30 days.',
                                            { count: fmtNum(s.wrote) },
                                        )}
                                </span>
                            </div>
                        )}

                        <div className="mkt-growth-grid">
                            <section className="sn-card hrm-section-card">
                                <div className="hrm-card-head">
                                    <div>
                                        <h4>{t('Stages of a sale')}</h4>
                                        <p>{t('How many people reached each stage. Tap a stage to see what it means.')}</p>
                                    </div>
                                </div>
                                <div className="mkt-funnel-list">
                                    {STAGES.map((st, i) => {
                                        const v = reached[i] || 0;
                                        const w = s.wrote > 0 ? Math.max(8, Math.round((v / s.wrote) * 100)) : 0;
                                        const drop = i < 3 ? (reached[i] || 0) - (reached[i + 1] || 0) : 0;
                                        return (
                                            <div key={st.name} className="mkt-funnel-step">
                                                <button
                                                    type="button"
                                                    className={`mkt-stage-btn${openStage === i ? ' on' : ''}`}
                                                    onClick={() => setOpenStage(openStage === i ? null : i)}
                                                >
                                                    <div className="mkt-stage-meta">
                                                        <b>{t(st.name)}</b>
                                                        <small>
                                                            {i === 0
                                                                ? t('Start')
                                                                : s.step_pct && s.step_pct[i] !== null && s.step_pct[i] !== undefined
                                                                    ? t(':pct% of the stage before', { pct: s.step_pct[i] })
                                                                    : ''}
                                                        </small>
                                                    </div>
                                                    <div className="mkt-stage-track">
                                                        <span className="mkt-stage-bar sn-mono" style={{ width: `${w}%` }}>
                                                            {v ? fmtNum(v) : '0'}
                                                        </span>
                                                    </div>
                                                </button>
                                                {drop > 0 && (
                                                    <div className="mkt-drop-note">
                                                        {t(
                                                            drop === 1
                                                                ? ':count person did not move to the next stage'
                                                                : ':count people did not move to the next stage',
                                                            { count: fmtNum(drop) },
                                                        )}
                                                    </div>
                                                )}
                                                {openStage === i && (
                                                    <div className="mkt-stage-def">
                                                        <b>{t(st.name)}:</b> {t(st.def)}
                                                    </div>
                                                )}
                                            </div>
                                        );
                                    })}
                                </div>
                            </section>

                            <section className="sn-card hrm-section-card">
                                <div className="hrm-card-head">
                                    <div>
                                        <h4>{t('What to do today')}</h4>
                                        <p>{t('Most urgent first. At most 5 tasks.')}</p>
                                    </div>
                                </div>
                                {taskList.filter((x) => x.status === 'open' || x.status === 'snoozed').length === 0 && (
                                    <div className="hrm-empty-inline">
                                        <CheckCircle2 size={22} strokeWidth={1.6} />
                                        <div>{t('Nothing to do today. New tasks appear here when customers get stuck.')}</div>
                                    </div>
                                )}
                                <div className="mkt-task-list">
                                    {taskList.map((task) => {
                                        const tx = TASK_TEXT[task.kind];
                                        if (!tx || task.status === 'done') return null;
                                        return (
                                            <div key={task.id} className="mkt-task-card">
                                                <div className="mkt-task-top">
                                                    <b>{taskTitle(task.kind, task.count)}</b>
                                                    <span className={`hrm-chip ${task.kind === 'complaint' ? 'red' : 'amber'}`}>
                                                        {t(tx.urgent)}
                                                    </span>
                                                </div>
                                                <p className="mkt-task-reason">{t(tx.reason)}</p>
                                                {can_revenue !== false && task.est_value !== null && task.est_value !== undefined && (
                                                    <div className="mkt-task-est">
                                                        {t('If 1 in 10 comes back: about :amount (an estimate)', {
                                                            amount: fmt(task.est_value),
                                                        })}
                                                    </div>
                                                )}
                                                <div className="hrm-row-actions" style={{ marginTop: 10 }}>
                                                    <button
                                                        type="button"
                                                        className="sn-btn sn-btn-primary sn-btn-sm"
                                                        onClick={() => openTask(task)}
                                                    >
                                                        {t(tx.cta)} <ArrowRight size={13} />
                                                    </button>
                                                    {task.status === 'open' ? (
                                                        <button
                                                            type="button"
                                                            className="sn-btn sn-btn-sm"
                                                            onClick={() => setStatus(task, 'done')}
                                                        >
                                                            {t('Done')}
                                                        </button>
                                                    ) : (
                                                        <button
                                                            type="button"
                                                            className="sn-btn sn-btn-sm"
                                                            onClick={() => setStatus(task, 'open')}
                                                        >
                                                            {t('Reopen')}
                                                        </button>
                                                    )}
                                                </div>
                                            </div>
                                        );
                                    })}
                                </div>

                                {taskList.some((x) => x.status === 'done') && (
                                    <div className="mkt-done-list">
                                        {taskList
                                            .filter((x) => x.status === 'done')
                                            .map((task) => (
                                                <div key={task.id} className="mkt-done-row">
                                                    <span>{taskTitle(task.kind, task.count)}</span>
                                                    <button
                                                        type="button"
                                                        className="sn-btn sn-btn-sm"
                                                        onClick={() => setStatus(task, 'open')}
                                                    >
                                                        {t('Reopen')}
                                                    </button>
                                                </div>
                                            ))}
                                    </div>
                                )}
                            </section>
                        </div>

                        <section className="sn-card hrm-section-card">
                            <div className="hrm-card-head">
                                <div>
                                    <h4>{t('Where people are stuck now')}</h4>
                                    <p>{t('Everyone is in exactly one place, so the parts add up to the total.')}</p>
                                </div>
                            </div>
                            <div className="mkt-stuck-bar">
                                {stuckTotal.map((v, i) =>
                                    v > 0 && s.wrote > 0 ? (
                                        <i
                                            key={i}
                                            style={{ width: `${(v / s.wrote) * 100}%`, background: STUCK_COLORS[i] }}
                                            title={`${t(STUCK_LABELS[i])}: ${fmtNum(v)}`}
                                        />
                                    ) : null,
                                )}
                            </div>
                            <div className="mkt-stuck-legend">
                                {STUCK_LABELS.map((label, i) => (
                                    <span key={label}>
                                        <i style={{ background: STUCK_COLORS[i] }} />
                                        {t(label)}: <b className="sn-mono">{fmtNum(stuckTotal[i])}</b>
                                    </span>
                                ))}
                            </div>
                            <details className="mkt-math-details">
                                <summary>{t('How the numbers add up')}</summary>
                                <p>
                                    <span className="sn-mono">
                                        {fmtNum(s.wrote)} = {stuckTotal.map((v) => fmtNum(v)).join(' + ')}
                                    </span>
                                    . {t('The stage numbers on the left mean "reached this stage", so each one is smaller than the one before. This split means "is here now".')}
                                </p>
                            </details>
                        </section>
                    </>
                )}
            </div>

            {drawer && (
                <div
                    className="hrm-modal-overlay mkt-drawer-overlay"
                    role="presentation"
                    onClick={(e) => { if (e.target === e.currentTarget) setDrawer(null); }}
                >
                    <div className="mkt-drawer" role="dialog" aria-modal="true">
                        <div className="cust-modal-head">
                            <h3>{taskTitle(drawer.task.kind, drawer.task.count)}</h3>
                            <button type="button" className="sn-btn sn-btn-sm" onClick={() => setDrawer(null)} aria-label={t('Close')}>
                                <X size={15} />
                            </button>
                        </div>
                        <p className="hrm-note" style={{ marginTop: 4 }}>
                            {t('The AI makes a draft for each person. You review and send it from the Inbox - nothing is sent on its own.')}
                        </p>
                        <button
                            type="button"
                            className="sn-btn sn-btn-primary"
                            style={{ width: '100%', justifyContent: 'center', marginTop: 10 }}
                            disabled={busy}
                            onClick={() => draftAll(drawer.task)}
                        >
                            {t('Make drafts for everyone who can be messaged')}
                        </button>
                        <p className="hrm-note" style={{ marginTop: 8 }}>
                            {t('People whose 24 hours have passed cannot be messaged - call them instead.')}
                        </p>

                        <div className="mkt-drawer-list">
                            {drawer.customers.map((c) => (
                                <div key={c.conversation_id} className="mkt-drawer-cu">
                                    <div className="mkt-task-top">
                                        <b>{c.name}</b>
                                        <span className={`hrm-chip ${c.window_open ? 'green' : 'red'}`}>
                                            {c.window_open ? t('Can be messaged') : t('24 hours have passed')}
                                        </span>
                                    </div>
                                    {c.last_message && <div className="mkt-cu-msg">{c.last_message}</div>}
                                    <div className="mkt-cu-foot">
                                        <span className="hrm-person-sub">
                                            {c.channel}
                                            {c.hours_since !== null && c.hours_since !== undefined
                                                ? ` · ${t(':hours hours ago', { hours: fmtNum(c.hours_since) })}`
                                                : ''}
                                            {c.phone ? ` · ${c.phone}` : ''}
                                        </span>
                                        <div className="hrm-row-actions">
                                            <button type="button" className="sn-btn sn-btn-sm" onClick={() => loadWhy(c)}>
                                                <HelpCircle size={12} /> {t('Why this stage?')}
                                            </button>
                                            <button
                                                type="button"
                                                className="sn-btn sn-btn-primary sn-btn-sm"
                                                disabled={!c.window_open || c.drafted || busy}
                                                onClick={() => draftOne(drawer.task, c)}
                                            >
                                                {c.drafted ? t('Done') : t('Draft')}
                                            </button>
                                            <button type="button" className="sn-btn sn-btn-sm" onClick={() => logCall(drawer.task, c)}>
                                                <Phone size={12} /> {t('Call')}
                                            </button>
                                        </div>
                                    </div>
                                    {why[c.conversation_id] && (
                                        <div className="mkt-why-box">
                                            {why[c.conversation_id].length === 0 && <div>{t('No recorded reason yet.')}</div>}
                                            {why[c.conversation_id].map((e, i) => (
                                                <div key={i}>
                                                    {t(REASON_LABELS[e.reason] || e.reason)}
                                                    {e.evidence?.intent ? ` · ${e.evidence.intent}` : ''}
                                                </div>
                                            ))}
                                        </div>
                                    )}
                                </div>
                            ))}
                        </div>
                    </div>
                </div>
            )}

            {auditList.length > 0 && (
                <div className="sn-card cust-list-card" style={{ marginTop: 16 }}>
                    <div className="hrm-payroll-head">
                        <div>
                            <h4>{t('Accuracy Audit Queue')}</h4>
                            <p>{t('Confirm the right stage for each chat to reach the 50-chat 90% accuracy gate.')}</p>
                        </div>
                    </div>
                    <div className="cust-tbl-desktop">
                        <table className="sn-table cust-table">
                            <thead>
                                <tr>
                                    <th>{t('Customer')}</th>
                                    <th>{t('Channel')}</th>
                                    <th>{t('Detected Stage')}</th>
                                    <th>{t('Verify')}</th>
                                </tr>
                            </thead>
                            <tbody>
                                {auditList.slice(0, 8).map((item) => (
                                    <tr key={item.conversation_id}>
                                        <td style={{ fontWeight: 600 }}>{item.customer_name}</td>
                                        <td style={{ textTransform: 'capitalize' }}>{item.channel}</td>
                                        <td><span className="hrm-chip grey">Stage {item.actual_stage}</span></td>
                                        <td>
                                            <div style={{ display: 'flex', gap: 6, flexWrap: 'wrap' }}>
                                                <button type="button" className="sn-btn sn-btn-primary sn-btn-sm" onClick={() => submitAudit(item.conversation_id, item.actual_stage)}>
                                                    {t('Correct')}
                                                </button>
                                                {[0, 1, 2, 3].filter((st) => st !== item.actual_stage).map((st) => (
                                                    <button key={st} type="button" className="sn-btn sn-btn-sm" onClick={() => submitAudit(item.conversation_id, st)}>
                                                        S{st}
                                                    </button>
                                                ))}
                                            </div>
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                </div>
            )}

            {toast && <div className="mkt-toast">{toast}</div>}
        </AppLayout>
    );
}
