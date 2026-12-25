import { Head, Link, router } from '@inertiajs/react';
import { useState } from 'react';
import {
    AlertCircle,
    ArrowRight,
    CheckCircle2,
    MessageCircle,
    Phone,
    Send,
    ShoppingBag,
    Truck,
    X,
} from 'lucide-react';
import AppLayout from '@/Layouts/AppLayout';
import MarketingStudioNav from '@/Components/MarketingStudioNav';
import { fmt, fmtNum } from './parts';
import { t } from '@/lib/i18n';

const PERIODS = [['today', 'Today'], ['7d', '7 days'], ['30d', '30 days']];
const TASK_TEXT = {
    complaint: {
        title: (n) => t(':count complaints waiting for a reply', { count: fmtNum(n) }),
        desc: 'They mentioned a wrong product, a delay or damage. Look at these first.',
        cta: 'See complaints',
        badge: 'Urgent',
        tone: 'red',
    },
    ready: {
        title: (n) => t(':count people are ready to order, but have not ordered', { count: fmtNum(n) }),
        desc: 'They shared contact details. A fast follow-up wins the sale.',
        cta: 'Message or Call',
        badge: 'Now',
        tone: 'amber',
    },
    interested: {
        title: (n) => t(':count people asked about price or delivery and stopped', { count: fmtNum(n) }),
        desc: 'They asked, then went quiet. A message can bring them back.',
        cta: 'Send Offer',
        badge: 'Today',
        tone: 'blue',
    },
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

export default function Growth({
    summary = {},
    phase2 = null,
    sms_suggestions = [],
    recent_campaign_results = [],
    tasks = [],
}) {
    const [period, setPeriod] = useState(summary.period || '30d');
    const [taskList, setTaskList] = useState(tasks || []);
    const [drawer, setDrawer] = useState(null);
    const [busy, setBusy] = useState(false);
    const [toast, setToast] = useState('');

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
        if (data?.created) {
            markDrafted(c.conversation_id);
            showToast(t('Draft created in Inbox. Review and send from Inbox.'));
        }
    };

    const draftAll = async (task) => {
        setBusy(true);
        const data = await api(`/marketing/growth/tasks/${task.id}/drafts`, { method: 'POST', body: '{}' });
        setBusy(false);
        if (data) {
            showToast(t('Drafts created for :count customers in Inbox.', { count: fmtNum(data.created || 0) }));
        }
    };

    const logCall = async (task, c) => {
        await api(`/marketing/growth/tasks/${task.id}/calls`, {
            method: 'POST',
            body: JSON.stringify({ conversation_id: c.conversation_id }),
        });
        showToast(t('Call logged'));
    };

    const r = summary.reached || {};
    const openInboxTasks = taskList.filter((item) => item.status !== 'done' && TASK_TEXT[item.kind]);

    return (
        <AppLayout title={t('Sales Growth')}>
            <Head title={t('Marketing - Sales Growth')} />
            <div className="sn-page mkt-page">
                <div className="sn-page-head">
                    <div>
                        <h1 className="sn-page-title">{t('Sales Growth')}</h1>
                        <p className="sn-page-sub">
                            {t('Everything tracks automatically. Click Send SMS below whenever you want to reach sleeping or undecided customers.')}
                        </p>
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

                {/* 1. At a glance */}
                {!summary.data_check ? (
                    <div className="mkt-kpi-grid four">
                        <div className="sn-card hrm-kpi">
                            <div className="hrm-kpi-top">
                                <span className="hrm-kpi-lbl">{t('Wrote to you')}</span>
                                <span className="hrm-kpi-ic violet"><MessageCircle size={16} /></span>
                            </div>
                            <div className="hrm-kpi-val sn-mono">{fmtNum(r[0] ?? 0)}</div>
                            <div className="hrm-kpi-sub">{t('New conversations')}</div>
                        </div>

                        <div className="sn-card hrm-kpi">
                            <div className="hrm-kpi-top">
                                <span className="hrm-kpi-lbl">{t('Asked price / info')}</span>
                                <span className="hrm-kpi-ic blue"><MessageCircle size={16} /></span>
                            </div>
                            <div className="hrm-kpi-val sn-mono">{fmtNum(r[1] ?? 0)}</div>
                            <div className="hrm-kpi-sub">{t('Showed interest')}</div>
                        </div>

                        <div className="sn-card hrm-kpi">
                            <div className="hrm-kpi-top">
                                <span className="hrm-kpi-lbl">{t('Shared phone')}</span>
                                <span className="hrm-kpi-ic violet"><Phone size={16} /></span>
                            </div>
                            <div className="hrm-kpi-val sn-mono">{fmtNum(r[2] ?? 0)}</div>
                            <div className="hrm-kpi-sub">{t('Ready to order')}</div>
                        </div>

                        <div className="sn-card hrm-kpi">
                            <div className="hrm-kpi-top">
                                <span className="hrm-kpi-lbl">{t('Ordered')}</span>
                                <span className="hrm-kpi-ic green"><ShoppingBag size={16} /></span>
                            </div>
                            <div className="hrm-kpi-val green sn-mono">{fmtNum(r[3] ?? 0)}</div>
                            <div className="hrm-kpi-sub">{t('Delivered: :count', { count: fmtNum(phase2?.delivered ?? 0) })}</div>
                        </div>
                    </div>
                ) : (
                    <div className="sn-card hrm-empty-card">
                        <AlertCircle size={26} strokeWidth={1.6} />
                        <h4>{t('Data check in progress')}</h4>
                        <p>{t('Numbers are being verified automatically and will appear shortly.')}</p>
                    </div>
                )}

                {/* 2. Suggested SMS Actions (3 equal-width cards) */}
                <div className="sn-card mkt-step-card">
                    <div className="hrm-card-head">
                        <div>
                            <h4>{t('Suggested SMS to send today')}</h4>
                            <p>{t('Nothing sends automatically. Click any button to open Send SMS with that group already picked.')}</p>
                        </div>
                    </div>
                    <div className="mkt-kpi-grid">
                        {sms_suggestions.map((sug) => (
                            <div key={sug.key} className="mkt-task-card" style={{ display: 'flex', flexDirection: 'column', gap: 10 }}>
                                <div className="mkt-task-top">
                                    <b>{t(sug.title)}</b>
                                    <span className={`hrm-chip ${sug.count > 0 ? sug.tone : 'grey'} sn-mono`}>
                                        {t(':count people', { count: fmtNum(sug.count) })}
                                    </span>
                                </div>
                                <p className="mkt-task-reason" style={{ margin: 0 }}>{t(sug.desc)}</p>
                                <div style={{ marginTop: 'auto', paddingTop: 6 }}>
                                    <Link href={sug.href} className="sn-btn sn-btn-primary sn-btn-sm">
                                        <Send size={13} /> {t(sug.cta)}
                                    </Link>
                                </div>
                            </div>
                        ))}
                    </div>
                </div>

                {/* 3. Inbox Follow-ups */}
                <div className="sn-card mkt-step-card">
                    <div className="hrm-card-head">
                        <div>
                            <h4>{t('Customers waiting in Inbox')}</h4>
                            <p>{t('Automatically detected from Messenger and WhatsApp chats.')}</p>
                        </div>
                    </div>
                    {openInboxTasks.length === 0 ? (
                        <div className="hrm-empty-inline">
                            <CheckCircle2 size={20} />
                            <span>{t('No pending inbox follow-ups right now.')}</span>
                        </div>
                    ) : (
                        <div className="mkt-task-list">
                            {openInboxTasks.map((task) => {
                                const tx = TASK_TEXT[task.kind];
                                return (
                                    <div key={task.id} className="mkt-task-card">
                                        <div className="mkt-task-top">
                                            <b>{tx.title(task.count)}</b>
                                            <span className={`hrm-chip ${tx.tone}`}>{t(tx.badge)}</span>
                                        </div>
                                        <p className="mkt-task-reason">{t(tx.desc)}</p>
                                        <div className="hrm-row-actions" style={{ marginTop: 10 }}>
                                            <button type="button" className="sn-btn sn-btn-primary sn-btn-sm" onClick={() => openTask(task)}>
                                                {t(tx.cta)} <ArrowRight size={13} />
                                            </button>
                                            <button type="button" className="sn-btn sn-btn-sm" onClick={() => setStatus(task, 'done')}>
                                                {t('Done')}
                                            </button>
                                        </div>
                                    </div>
                                );
                            })}
                        </div>
                    )}
                </div>

                {/* 4. SMS Campaign Results */}
                <div className="sn-card cust-list-card">
                    <div className="hrm-payroll-head">
                        <div>
                            <h4>{t('Who bought after reading SMS?')}</h4>
                            <p>{t('Automatically tracks delivered orders vs non-buyers for each campaign.')}</p>
                        </div>
                        <Link href="/marketing/report" className="sn-btn sn-btn-secondary sn-btn-sm">
                            {t('Full Report')}
                        </Link>
                    </div>
                    <div className="cust-tbl-desktop sn-table-wrap">
                        <table className="sn-table cust-table">
                            <thead>
                                <tr>
                                    <th>{t('Campaign')}</th>
                                    <th className="num">{t('Sent')}</th>
                                    <th className="num">{t('Delivered')}</th>
                                    <th className="num">{t('Pending')}</th>
                                    <th className="num">{t('Did not buy')}</th>
                                    <th>{t('Details')}</th>
                                </tr>
                            </thead>
                            <tbody>
                                {recent_campaign_results.map((rc) => (
                                    <tr key={rc.id}>
                                        <td>
                                            <div style={{ fontWeight: 600 }}>{rc.name}</div>
                                            <div className="hrm-person-sub sn-mono">{rc.date} · {t(rc.audience_label)}</div>
                                        </td>
                                        <td className="num sn-mono">{fmtNum(rc.sent)}</td>
                                        <td className="num sn-mono" style={{ color: 'var(--ok)', fontWeight: 700 }}>
                                            {fmtNum(rc.delivered)} ({fmt(rc.sales)})
                                        </td>
                                        <td className="num sn-mono">{fmtNum(rc.pending)}</td>
                                        <td className="num sn-mono">{fmtNum(rc.not_bought)}</td>
                                        <td>
                                            <Link href={`/marketing/campaigns/${rc.id}`} className="sn-btn sn-btn-secondary sn-btn-sm">
                                                {t('Who bought')}
                                            </Link>
                                        </td>
                                    </tr>
                                ))}
                                {recent_campaign_results.length === 0 && (
                                    <tr>
                                        <td colSpan={6} className="hrm-empty-cell">
                                            {t('No SMS campaigns sent yet.')}{' '}
                                            <Link href="/marketing/sms" className="sn-btn sn-btn-secondary sn-btn-sm" style={{ marginLeft: 8 }}>
                                                {t('Send SMS')}
                                            </Link>
                                        </td>
                                    </tr>
                                )}
                            </tbody>
                        </table>
                    </div>

                    <div className="cust-mob-list">
                        {recent_campaign_results.map((rc) => (
                            <div key={`m:${rc.id}`} className="cust-mob-card">
                                <div className="cust-mob-top">
                                    <div>
                                        <b>{rc.name}</b>
                                        <div className="hrm-person-sub sn-mono">{rc.date} · {fmtNum(rc.sent)} {t('sent')}</div>
                                    </div>
                                    <Link href={`/marketing/campaigns/${rc.id}`} className="sn-btn sn-btn-secondary sn-btn-sm">
                                        {t('Who bought')}
                                    </Link>
                                </div>
                                <div className="cust-mob-grid">
                                    <div><span>{t('Delivered')}</span><b className="sn-mono">{fmtNum(rc.delivered)}</b></div>
                                    <div><span>{t('Did not buy')}</span><b className="sn-mono">{fmtNum(rc.not_bought)}</b></div>
                                </div>
                            </div>
                        ))}
                        {recent_campaign_results.length === 0 && (
                            <div className="cust-empty-inline">{t('No SMS campaigns sent yet.')}</div>
                        )}
                    </div>
                </div>

                {/* 5. Channel Breakdown */}
                {phase2?.channels?.length > 0 && (
                    <div className="sn-card cust-list-card">
                        <div className="hrm-payroll-head">
                            <div>
                                <h4>{t('Orders by Channel')}</h4>
                                <p>{t('Compare Messenger and WhatsApp performance.')}</p>
                            </div>
                        </div>
                        <div className="cust-tbl-desktop sn-table-wrap">
                            <table className="sn-table cust-table">
                                <thead>
                                    <tr>
                                        <th>{t('Channel')}</th>
                                        <th className="num">{t('Messaged')}</th>
                                        <th className="num">{t('Interested')}</th>
                                        <th className="num">{t('Shared phone')}</th>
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

                {phase2?.leak && (
                    <div className="mkt-gateway-banner">
                        <Truck size={16} />
                        <span>
                            <b>{t('Tip')}:</b> {phase2.leak.tip}
                        </span>
                    </div>
                )}
            </div>

            {drawer && (
                <div className="hrm-modal-overlay" role="presentation" onClick={() => setDrawer(null)}>
                    <div className="cust-modal" role="dialog" aria-modal="true" style={{ maxWidth: 560 }} onClick={(e) => e.stopPropagation()}>
                        <div className="cust-modal-head">
                            <h3>{TASK_TEXT[drawer.task.kind]?.title(drawer.task.count)}</h3>
                            <button type="button" className="sn-btn sn-btn-sm" onClick={() => setDrawer(null)}><X size={15} /></button>
                        </div>
                        <div className="cust-modal-form">
                            <p className="hrm-note" style={{ margin: 0 }}>
                                {t('Clicking Draft places a reply in Inbox for you to review and send. Nothing sends automatically.')}
                            </p>
                            <button type="button" className="sn-btn sn-btn-primary" style={{ width: '100%' }} disabled={busy} onClick={() => draftAll(drawer.task)}>
                                {t('Create Drafts for All in Inbox')}
                            </button>
                            <div className="mkt-drawer-list">
                                {drawer.customers.map((c) => (
                                    <div key={c.conversation_id} className="mkt-drawer-cu">
                                        <div className="mkt-task-top">
                                            <b>{c.name}</b>
                                            <span className={`hrm-chip ${c.window_open ? 'green' : 'amber'}`}>
                                                {c.window_open ? t('Can message') : t('Call recommended')}
                                            </span>
                                        </div>
                                        {c.last_message && <div className="mkt-cu-msg">{c.last_message}</div>}
                                        <div className="mkt-cu-foot">
                                            <span className="hrm-person-sub">{c.channel}{c.phone ? ` · ${c.phone}` : ''}</span>
                                            <div className="hrm-row-actions">
                                                <button type="button" className="sn-btn sn-btn-primary sn-btn-sm" disabled={!c.window_open || c.drafted || busy} onClick={() => draftOne(drawer.task, c)}>
                                                    {c.drafted ? t('Drafted') : t('Draft')}
                                                </button>
                                                <button type="button" className="sn-btn sn-btn-secondary sn-btn-sm" onClick={() => logCall(drawer.task, c)}>
                                                    <Phone size={12} /> {t('Call')}
                                                </button>
                                            </div>
                                        </div>
                                    </div>
                                ))}
                            </div>
                        </div>
                    </div>
                </div>
            )}

            {toast && <div className="mkt-toast">{toast}</div>}
        </AppLayout>
    );
}
