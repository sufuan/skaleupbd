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

const PERIODS = [['today', 'আজ'], ['7d', '৭ দিন'], ['30d', '৩০ দিন']];
const TASK_TEXT = {
    complaint: {
        title: (n) => `${fmtNum(n)} জন অভিযোগ জানিয়েছেন`,
        desc: 'ভুল পণ্য, দেরি বা সমস্যার কথা বলেছেন। আগে এদের উত্তর দিন।',
        cta: 'দেখুন',
        badge: 'জরুরি',
        tone: 'red',
    },
    ready: {
        title: (n) => `${fmtNum(n)} জন অর্ডার করতে চেয়ে থেমে আছেন`,
        desc: 'এরা ফোন বা ঠিকানা দিয়েছেন, কিন্তু এখনো অর্ডার হয়নি। দ্রুত যোগাযোগ করুন।',
        cta: 'মেসেজ / কল করুন',
        badge: 'এখনই',
        tone: 'amber',
    },
    interested: {
        title: (n) => `${fmtNum(n)} জন দাম জেনে আর রিপ্লাই দেননি`,
        desc: 'এদের একবার সহজ করে অফার বা রিমাইন্ডার দিলে অর্ডার আসতে পারে।',
        cta: 'মেসেজ দিন',
        badge: 'আজকে',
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
            showToast('ইনবক্সে ড্রাফট তৈরি হয়েছে। দেখে পাঠিয়ে দিন।');
        }
    };

    const draftAll = async (task) => {
        setBusy(true);
        const data = await api(`/marketing/growth/tasks/${task.id}/drafts`, { method: 'POST', body: '{}' });
        setBusy(false);
        if (data) {
            showToast(`${fmtNum(data.created || 0)} জনের জন্য ইনবক্সে ড্রাফট তৈরি হয়েছে।`);
        }
    };

    const logCall = async (task, c) => {
        await api(`/marketing/growth/tasks/${task.id}/calls`, {
            method: 'POST',
            body: JSON.stringify({ conversation_id: c.conversation_id }),
        });
        showToast('কল লগ সেভ হয়েছে।');
    };

    const r = summary.reached || {};
    const openInboxTasks = taskList.filter((t) => t.status !== 'done' && TASK_TEXT[t.kind]);

    return (
        <AppLayout title="বিক্রি বাড়ান">
            <Head title="মার্কেটিং - বিক্রি বাড়ান" />
            <div className="sn-page mkt-page">
                <div className="sn-page-head">
                    <div>
                        <h1 className="sn-page-title">বিক্রি বাড়ান</h1>
                        <p className="sn-page-sub">
                            সব হিসাব অটোমেটিক হয়। আজকে কাদের মেসেজ বা কল করলে অর্ডার বাড়তে পারে, নিচে সরাসরি বাটন দেওয়া আছে।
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
                                {label}
                            </button>
                        ))}
                    </div>
                </div>

                <MarketingStudioNav active="growth" />

                {/* ১. এক নজরে ব্যবসা */}
                {!summary.data_check && (
                    <div className="mkt-kpi-grid" style={{ gridTemplateColumns: 'repeat(auto-fit, minmax(170px, 1fr))', marginBottom: 18 }}>
                        <div className="sn-card hrm-kpi">
                            <div className="hrm-kpi-top">
                                <span className="hrm-kpi-lbl">মেসেজ দিয়েছেন</span>
                                <span className="hrm-kpi-ic violet"><MessageCircle size={16} /></span>
                            </div>
                            <div className="hrm-kpi-val sn-mono">{fmtNum(r[0] ?? 0)}</div>
                            <div className="hrm-kpi-sub">নতুন কাস্টমার</div>
                        </div>

                        <div className="sn-card hrm-kpi">
                            <div className="hrm-kpi-top">
                                <span className="hrm-kpi-lbl">দাম / বিস্তারিত চেয়েছেন</span>
                                <span className="hrm-kpi-ic blue"><MessageCircle size={16} /></span>
                            </div>
                            <div className="hrm-kpi-val sn-mono">{fmtNum(r[1] ?? 0)}</div>
                            <div className="hrm-kpi-sub">আগ্রহী কাস্টমার</div>
                        </div>

                        <div className="sn-card hrm-kpi">
                            <div className="hrm-kpi-top">
                                <span className="hrm-kpi-lbl">নম্বর / ঠিকানা দিয়েছেন</span>
                                <span className="hrm-kpi-ic amber"><Phone size={16} /></span>
                            </div>
                            <div className="hrm-kpi-val sn-mono">{fmtNum(r[2] ?? 0)}</div>
                            <div className="hrm-kpi-sub">কেনার জন্য তৈরি</div>
                        </div>

                        <div className="sn-card hrm-kpi">
                            <div className="hrm-kpi-top">
                                <span className="hrm-kpi-lbl">অর্ডার হয়েছে</span>
                                <span className="hrm-kpi-ic green"><ShoppingBag size={16} /></span>
                            </div>
                            <div className="hrm-kpi-val green sn-mono">{fmtNum(r[3] ?? 0)}</div>
                            <div className="hrm-kpi-sub">ডেলিভারি: {fmtNum(phase2?.delivered ?? 0)} টি</div>
                        </div>
                    </div>
                )}

                {summary.data_check && (
                    <div className="sn-card hrm-empty-card" style={{ marginBottom: 16 }}>
                        <AlertCircle size={26} strokeWidth={1.6} />
                        <h4>হিসাব যাচাই চলছে</h4>
                        <p>সব তথ্য অটোমেটিক মিললেই এখানে দেখা যাবে।</p>
                    </div>
                )}

                {/* ২. আজকে কাদের SMS পাঠাবেন (সাজেশন, অটোমেটিক SMS যাবে না!) */}
                <div className="sn-card" style={{ padding: 18, marginBottom: 16 }}>
                    <div style={{ marginBottom: 12 }}>
                        <h3 style={{ margin: 0, fontSize: 16 }}>আজকে যাদের SMS পাঠাতে পারেন</h3>
                        <p className="hrm-muted" style={{ margin: '4px 0 0', fontSize: 13 }}>
                            কোনো SMS নিজে থেকে যাবে না। বাটনে চাপ দিলে ঠিক কাস্টমারগুলো বাছাই করা থাকবে, আপনি দেখে পাঠাবেন।
                        </p>
                    </div>
                    <div style={{ display: 'grid', gridTemplateColumns: 'repeat(auto-fit, minmax(250px, 1fr))', gap: 12 }}>
                        {sms_suggestions.map((sug) => (
                            <div
                                key={sug.key}
                                style={{
                                    border: '1px solid #E8E1EE',
                                    borderRadius: 12,
                                    padding: 14,
                                    background: '#FCFBFE',
                                    display: 'flex',
                                    flexDirection: 'column',
                                    gap: 8,
                                }}
                            >
                                <div style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'center', gap: 8 }}>
                                    <b style={{ fontSize: 14 }}>{sug.title}</b>
                                    <span className={`hrm-chip ${sug.count > 0 ? 'violet' : 'grey'} sn-mono`}>
                                        {fmtNum(sug.count)} জন
                                    </span>
                                </div>
                                <p className="hrm-muted" style={{ margin: 0, fontSize: 12.5, lineHeight: 1.5 }}>{sug.desc}</p>
                                <div style={{ marginTop: 'auto', paddingTop: 6 }}>
                                    <Link
                                        href={sug.href}
                                        className={`sn-btn ${sug.count > 0 ? 'sn-btn-primary' : 'sn-btn-ghost'} sn-btn-sm`}
                                        style={{ display: 'inline-flex', alignItems: 'center', gap: 6 }}
                                    >
                                        <Send size={13} /> {sug.cta}
                                    </Link>
                                </div>
                            </div>
                        ))}
                    </div>
                </div>

                {/* ৩. ইনবক্সে যারা থেমে আছেন */}
                <div className="sn-card" style={{ padding: 18, marginBottom: 16 }}>
                    <div style={{ marginBottom: 12 }}>
                        <h3 style={{ margin: 0, fontSize: 16 }}>ইনবক্সে যারা থেমে আছেন</h3>
                        <p className="hrm-muted" style={{ margin: '4px 0 0', fontSize: 13 }}>
                            Messenger ও WhatsApp চ্যাট থেকে অটোমেটিক খুঁজে বের করা তালিকা।
                        </p>
                    </div>
                    {openInboxTasks.length === 0 ? (
                        <div className="hrm-empty-inline">
                            <CheckCircle2 size={20} />
                            <span>এখন ইনবক্সে বাকি কোনো ফলো-আপ নেই।</span>
                        </div>
                    ) : (
                        <div className="mkt-task-list">
                            {openInboxTasks.map((task) => {
                                const tx = TASK_TEXT[task.kind];
                                return (
                                    <div key={task.id} className="mkt-task-card">
                                        <div className="mkt-task-top">
                                            <b>{tx.title(task.count)}</b>
                                            <span className={`hrm-chip ${tx.tone}`}>{tx.badge}</span>
                                        </div>
                                        <p className="mkt-task-reason">{tx.desc}</p>
                                        <div className="hrm-row-actions" style={{ marginTop: 10 }}>
                                            <button type="button" className="sn-btn sn-btn-primary sn-btn-sm" onClick={() => openTask(task)}>
                                                {tx.cta} <ArrowRight size={13} />
                                            </button>
                                            <button type="button" className="sn-btn sn-btn-sm" onClick={() => setStatus(task, 'done')}>
                                                হয়ে গেছে
                                            </button>
                                        </div>
                                    </div>
                                );
                            })}
                        </div>
                    )}
                </div>

                {/* ৪. SMS পাঠানোর পর কে কিনল, কে কিনল না */}
                <div className="sn-card cust-list-card" style={{ marginBottom: 16 }}>
                    <div className="hrm-payroll-head">
                        <div>
                            <h4>SMS পাঠানোর পর কী হলো?</h4>
                            <p>কোন মেসেজ দেখে কতজন অর্ডার ডেলিভারি নিলেন আর কতজন কিনলেন না, তা অটোমেটিক হিসাব হচ্ছে।</p>
                        </div>
                        <Link href="/marketing/report" className="sn-btn sn-btn-ghost sn-btn-sm">
                            সব রিপোর্ট দেখুন
                        </Link>
                    </div>
                    <div className="cust-tbl-desktop">
                        <table className="sn-table cust-table">
                            <thead>
                                <tr>
                                    <th>কোন SMS</th>
                                    <th className="num">পাঠানো</th>
                                    <th className="num">কিনেছেন (ডেলিভারি)</th>
                                    <th className="num">অর্ডার চলছে</th>
                                    <th className="num">কিনেননি</th>
                                    <th>দেখুন</th>
                                </tr>
                            </thead>
                            <tbody>
                                {recent_campaign_results.map((rc) => (
                                    <tr key={rc.id}>
                                        <td>
                                            <div style={{ fontWeight: 600 }}>{rc.name}</div>
                                            <div className="hrm-person-sub sn-mono">{rc.date} · {rc.audience_label}</div>
                                        </td>
                                        <td className="num sn-mono">{fmtNum(rc.sent)} জন</td>
                                        <td className="num sn-mono" style={{ color: '#15803D', fontWeight: 700 }}>
                                            {fmtNum(rc.delivered)} জন ({fmt(rc.sales)})
                                        </td>
                                        <td className="num sn-mono">{fmtNum(rc.pending)} জন</td>
                                        <td className="num sn-mono">{fmtNum(rc.not_bought)} জন</td>
                                        <td>
                                            <Link href={`/marketing/campaigns/${rc.id}`} className="sn-btn sn-btn-ghost sn-btn-sm">
                                                কে কিনল দেখুন
                                            </Link>
                                        </td>
                                    </tr>
                                ))}
                                {recent_campaign_results.length === 0 && (
                                    <tr>
                                        <td colSpan={6} className="hrm-empty-cell">
                                            এখনো কোনো ক্যাম্পেইন SMS পাঠানো হয়নি। উপরের বাটন থেকে পাঠালেই এখানে ফলাফল দেখা যাবে।
                                        </td>
                                    </tr>
                                )}
                            </tbody>
                        </table>
                    </div>
                </div>

                {/* ৫. কোন চ্যানেল থেকে কেমন আসছে */}
                {phase2?.channels?.length > 0 && (
                    <div className="sn-card cust-list-card">
                        <div className="hrm-payroll-head">
                            <div>
                                <h4>কোন চ্যানেল থেকে কেমন কাস্টমার আসছে</h4>
                                <p>Messenger ও WhatsApp পাশাপাশি তুলনা।</p>
                            </div>
                        </div>
                        <div className="cust-tbl-desktop">
                            <table className="sn-table cust-table">
                                <thead>
                                    <tr>
                                        <th>চ্যানেল</th>
                                        <th className="num">মেসেজ দিয়েছেন</th>
                                        <th className="num">আগ্রহী</th>
                                        <th className="num">নম্বর দিয়েছেন</th>
                                        <th className="num">অর্ডার হয়েছে</th>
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
                    <div className="sn-card" style={{ padding: 14, marginTop: 14, display: 'flex', alignItems: 'center', gap: 10, fontSize: 13 }}>
                        <Truck size={16} style={{ color: '#411550', flexShrink: 0 }} />
                        <span>
                            <b>টিপস:</b> সবচেয়ে বেশি কাস্টমার ({fmtNum(phase2.leak.drop)} জন) <b>{phase2.leak.from}</b> থেকে <b>{phase2.leak.to}</b> ধাপে থেমে যাচ্ছে। {phase2.leak.tip}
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
                            <p className="hrm-note" style={{ marginTop: 0 }}>
                                বাটনে চাপ দিলে ইনবক্সে মেসেজ ড্রাফট তৈরি হবে। আপনি নিজে দেখে পাঠাবেন, কিছু নিজে থেকে যাবে না।
                            </p>
                            <button type="button" className="sn-btn sn-btn-primary" style={{ width: '100%', justifyContent: 'center', marginBottom: 12 }} disabled={busy} onClick={() => draftAll(drawer.task)}>
                                সবার জন্য ইনবক্সে ড্রাফট বানান
                            </button>
                            <div className="mkt-drawer-list">
                                {drawer.customers.map((c) => (
                                    <div key={c.conversation_id} className="mkt-drawer-cu">
                                        <div className="mkt-task-top">
                                            <b>{c.name}</b>
                                            <span className={`hrm-chip ${c.window_open ? 'green' : 'red'}`}>
                                                {c.window_open ? 'মেসেজ করা যাবে' : 'কল করুন'}
                                            </span>
                                        </div>
                                        {c.last_message && <div className="mkt-cu-msg">{c.last_message}</div>}
                                        <div className="mkt-cu-foot">
                                            <span className="hrm-person-sub">{c.channel}{c.phone ? ` · ${c.phone}` : ''}</span>
                                            <div className="hrm-row-actions">
                                                <button type="button" className="sn-btn sn-btn-primary sn-btn-sm" disabled={!c.window_open || c.drafted || busy} onClick={() => draftOne(drawer.task, c)}>
                                                    {c.drafted ? 'হয়ে গেছে' : 'ড্রাফট'}
                                                </button>
                                                <button type="button" className="sn-btn sn-btn-sm" onClick={() => logCall(drawer.task, c)}>
                                                    <Phone size={12} /> কল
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
