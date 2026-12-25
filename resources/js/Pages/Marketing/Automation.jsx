import { Head, Link, router } from '@inertiajs/react';
import { useState } from 'react';
import {
    Edit3,
    FileText,
    MessageSquareText,
    Plus,
    Send,
    ShoppingBag,
    Trash2,
    Wallet,
    X,
    Zap,
} from 'lucide-react';
import { confirmDialog } from '@/lib/confirm';
import AppLayout from '@/Layouts/AppLayout';
import MarketingStudioNav from '@/Components/MarketingStudioNav';
import ModuleSettingsShortcut from '@/Components/ModuleSettingsShortcut';
import { fmt, fmtNum } from './parts';
import { calculateSmsMetrics } from '@/lib/step10Modules';

const GROUPS = [
    ['order', 'অর্ডার সংক্রান্ত'],
    ['delivery', 'ডেলিভারি সংক্রান্ত'],
    ['winback', 'কাস্টমার ফিরিয়ে আনা'],
];

function FlowCard({ flow }) {
    const [enabled, setEnabled] = useState(Boolean(flow.enabled));
    const [timing, setTiming] = useState(flow.timing || {});
    const isSuggestionOnly = Boolean(flow.suggestion_only);

    const save = (en, tm) => router.post(`/marketing/flows/${flow.key}`, { enabled: en, timing: tm }, { preserveScroll: true });
    const toggle = () => {
        if (isSuggestionOnly) return;
        const en = !enabled;
        setEnabled(en);
        save(en, timing);
    };
    const setT = (k, v) => setTiming((p) => ({ ...p, [k]: v }));
    const saveTiming = () => save(isSuggestionOnly ? false : enabled, timing);
    const metrics = calculateSmsMetrics(flow.body || '');

    return (
        <div className={`sn-card mkt-flow-card${!isSuggestionOnly && enabled ? ' on' : ''}`}>
            <div className="mkt-flow-main">
                <div className="mkt-flow-top">
                    <div className="mkt-flow-title">{flow.title}</div>
                    <span className={`hrm-chip ${metrics.isUnicode ? 'amber' : 'blue'}`}>
                        {metrics.isUnicode ? 'বাংলা' : 'EN'} · {metrics.parts} পার্ট
                    </span>
                    {isSuggestionOnly && (
                        <span className="hrm-chip violet">শুধু সাজেশন (অটো যায় না)</span>
                    )}
                </div>
                <div className="mkt-flow-when">{flow.when}</div>
                <div className="mkt-flow-tpl">{flow.body}</div>

                {flow.key === 'reminder' && (
                    <div className="mkt-flow-time">
                        <b>সময় ঠিক করুন:</b> প্রথমটি
                        <input type="number" className="mkt-ft-in sn-mono" min="1" value={timing.first_hours ?? 2} onChange={(e) => setT('first_hours', e.target.value)} onBlur={saveTiming} />
                        ঘণ্টা পর · দ্বিতীয়টি
                        <input type="number" className="mkt-ft-in sn-mono" min="1" value={timing.second_hours ?? 20} onChange={(e) => setT('second_hours', e.target.value)} onBlur={saveTiming} />
                        ঘণ্টা পর
                    </div>
                )}

                {flow.key === 'winback' && (
                    <div className="mkt-flow-time">
                        <b>কত দিন পর সাজেস্ট করবে:</b>
                        <input type="number" className="mkt-ft-in sn-mono" min="1" value={timing.dormant_days ?? 60} onChange={(e) => setT('dormant_days', e.target.value)} onBlur={saveTiming} />
                        দিন অর্ডার না থাকলে লিস্টে দেখাবে
                    </div>
                )}

                {flow.key === 'post_return' && (
                    <div className="mkt-flow-time">
                        <b>সময় ঠিক করুন:</b> রিটার্নের
                        <input type="number" className="mkt-ft-in sn-mono" min="1" value={timing.days ?? 3} onChange={(e) => setT('days', e.target.value)} onBlur={saveTiming} />
                        দিন পর যাবে
                    </div>
                )}
            </div>

            <div className="mkt-flow-side" style={{ gap: 8 }}>
                {isSuggestionOnly ? (
                    <>
                        <div className="mkt-flow-runs sn-mono" style={{ textAlign: 'right' }}>
                            এখন প্রস্তুত: <b>{fmtNum(flow.sendable_count ?? 0)} জন</b>
                        </div>
                        <Link href={flow.send_url || '/marketing/sms?audience=dormant_60d'} className="sn-btn sn-btn-primary sn-btn-sm">
                            <Send size={13} /> এখনই SMS পাঠান
                        </Link>
                    </>
                ) : (
                    <>
                        <div className="mkt-switch-wrap">
                            <span className={`mkt-onoff-lbl ${enabled ? 'on' : 'off'}`}>{enabled ? 'চালু' : 'বন্ধ'}</span>
                            <button
                                type="button"
                                role="switch"
                                aria-checked={enabled}
                                aria-label={flow.title}
                                className={`hrm-switch${enabled ? ' on' : ''}`}
                                onClick={toggle}
                            >
                                <span className="hrm-switch-knob" />
                            </button>
                        </div>
                        <div className="mkt-flow-runs sn-mono">
                            {flow.key === 'reminder'
                                ? `আজ গেছে: ${fmtNum(flow.sent_today)} জন`
                                : `মোট গেছে: ${fmtNum(flow.sent_total)} বার`}
                        </div>
                        {flow.send_url && (
                            <Link href={flow.send_url} className="sn-btn sn-btn-ghost sn-btn-sm">
                                <Send size={12} /> এখনই পাঠান
                            </Link>
                        )}
                    </>
                )}
            </div>
        </div>
    );
}

export default function Automation({ flows = [], templates = [], strip = {} }) {
    const [tab, setTab] = useState('auto');
    const [modal, setModal] = useState(false);
    const [editing, setEditing] = useState(null);
    const [tName, setTName] = useState('');
    const [tBody, setTBody] = useState('');

    const openNew = () => { setEditing(null); setTName(''); setTBody(''); setModal(true); };
    const openEdit = (tpl) => { setEditing(tpl); setTName(tpl.name); setTBody(tpl.body); setModal(true); };
    const saveTemplate = () => {
        const opts = { preserveScroll: true, onSuccess: () => setModal(false) };
        if (editing) router.patch(`/marketing/templates/${editing.id}`, { name: tName, body: tBody }, opts);
        else router.post('/marketing/templates', { name: tName, body: tBody }, opts);
    };
    const delTemplate = async (tpl) => {
        if (await confirmDialog('এই টেমপ্লেটটি মুছে ফেলবেন?')) {
            router.delete(`/marketing/templates/${tpl.id}`, { preserveScroll: true });
        }
    };

    const autoFlows = flows.filter((f) => !f.suggestion_only);
    const activeCount = autoFlows.filter((f) => f.enabled).length;
    const modalMetrics = calculateSmsMetrics(tBody);

    return (
        <AppLayout title="অটোমেটিক SMS">
            <Head title="মার্কেটিং - অটোমেটিক SMS" />
            <div className="sn-page mkt-page">
                <div className="sn-page-head">
                    <div>
                        <h1 className="sn-page-title">{tab === 'auto' ? 'অটোমেটিক SMS' : 'রেডি লেখা (টেমপ্লেট)'}</h1>
                        <p className="sn-page-sub">
                            {tab === 'auto'
                                ? 'যেগুলো চালু রাখবেন, সেগুলো নিজে থেকেই যাবে। তবে ঘুমন্ত কাস্টমারদের অফার কখনো নিজে যাবে না, শুধু বাটন দেখাবে।'
                                : 'এক জায়গায় লেখা বদলালে অটোমেটিক SMS ও ক্যাম্পেইন সব জায়গায় আপডেট হয়ে যাবে।'}
                        </p>
                    </div>
                    <div style={{ display: 'flex', gap: 8, alignItems: 'center', flexWrap: 'wrap' }}>
                        <ModuleSettingsShortcut href="/settings?group=api&tab=sms" label="SMS সেটিংস" />
                        {tab === 'templates' && (
                            <button type="button" className="sn-btn sn-btn-primary" onClick={openNew}>
                                <Plus size={15} strokeWidth={2.2} /> নতুন লেখা যোগ করুন
                            </button>
                        )}
                    </div>
                </div>

                <MarketingStudioNav active="automation" />

                <div className="hrm-tabs" role="tablist">
                    <button type="button" role="tab" aria-selected={tab === 'auto'} className={`hrm-tab${tab === 'auto' ? ' act' : ''}`} onClick={() => setTab('auto')}>
                        <Zap size={14} /> অটোমেটিক নিয়ম
                        <span className="hrm-tab-count sn-mono">{activeCount}/{autoFlows.length}</span>
                    </button>
                    <button type="button" role="tab" aria-selected={tab === 'templates'} className={`hrm-tab${tab === 'templates' ? ' act' : ''}`} onClick={() => setTab('templates')}>
                        <FileText size={14} /> রেডি লেখা
                        <span className="hrm-tab-count sn-mono">{templates.length}</span>
                    </button>
                </div>

                {tab === 'auto' ? (
                    <>
                        <div className="mkt-kpi-grid">
                            <div className="sn-card hrm-kpi">
                                <div className="hrm-kpi-top">
                                    <span className="hrm-kpi-lbl">এই মাসে অটোমেটিক SMS</span>
                                    <span className="hrm-kpi-ic violet"><MessageSquareText size={16} /></span>
                                </div>
                                <div className="hrm-kpi-val sn-mono">{fmtNum(strip.sent)}</div>
                                <div className="hrm-kpi-sub">{activeCount} টি চালু আছে</div>
                            </div>

                            <div className="sn-card hrm-kpi">
                                <div className="hrm-kpi-top">
                                    <span className="hrm-kpi-lbl">এই মাসে খরচ</span>
                                    <span className="hrm-kpi-ic blue"><Wallet size={16} /></span>
                                </div>
                                <div className="hrm-kpi-val sn-mono">{fmt(strip.cost)}</div>
                                <div className="hrm-kpi-sub">অটোমেটিক SMS বাবদ</div>
                            </div>

                            <div className="sn-card hrm-kpi">
                                <div className="hrm-kpi-top">
                                    <span className="hrm-kpi-lbl">এখান থেকে অর্ডার</span>
                                    <span className="hrm-kpi-ic green"><ShoppingBag size={16} /></span>
                                </div>
                                <div className="hrm-kpi-val green sn-mono">{fmtNum(strip.orders)} টি</div>
                                <div className="hrm-kpi-sub">মোট বিক্রি {fmt(strip.sales)}</div>
                            </div>
                        </div>

                        {GROUPS.map(([g, label]) => {
                            const list = flows.filter((f) => f.group === g);
                            if (list.length === 0) return null;
                            return (
                                <div key={g} className="mkt-group-section">
                                    <div className="mkt-group-title">{label}</div>
                                    <div className="mkt-flow-list">
                                        {list.map((f) => <FlowCard key={f.key} flow={f} />)}
                                    </div>
                                </div>
                            );
                        })}
                    </>
                ) : (
                    <div className="mkt-tpl-list">
                        {templates.map((tpl) => {
                            const m = calculateSmsMetrics(tpl.body || '');
                            return (
                                <div className="sn-card mkt-tpl-card" key={tpl.id}>
                                    <div className="mkt-tpl-main">
                                        <div className="mkt-flow-top">
                                            <div className="mkt-flow-title">{tpl.name}</div>
                                            <span className={`hrm-chip ${m.isUnicode ? 'amber' : 'blue'}`}>
                                                {m.isUnicode ? 'বাংলা' : 'EN'} · {m.chars} অক্ষর · {m.parts} পার্ট
                                            </span>
                                        </div>
                                        <div className="mkt-flow-tpl">{tpl.body}</div>
                                    </div>
                                    <div className="hrm-row-actions">
                                        <button type="button" className="sn-btn sn-btn-sm" onClick={() => openEdit(tpl)}>
                                            <Edit3 size={13} /> বদলান
                                        </button>
                                        {!tpl.standard && (
                                            <button type="button" className="sn-btn sn-btn-sm hrm-btn-bad" onClick={() => delTemplate(tpl)}>
                                                <Trash2 size={13} /> মুছুন
                                            </button>
                                        )}
                                    </div>
                                </div>
                            );
                        })}
                    </div>
                )}

                {modal && (
                    <div className="hrm-modal-overlay" role="presentation" onClick={() => setModal(false)}>
                        <div className="cust-modal" role="dialog" aria-modal="true" onClick={(e) => e.stopPropagation()}>
                            <div className="cust-modal-head">
                                <h3>{editing ? 'লেখা বদলান' : 'নতুন লেখা যোগ করুন'}</h3>
                                <button type="button" className="sn-btn sn-btn-sm" onClick={() => setModal(false)}><X size={15} /></button>
                            </div>
                            <div className="cust-modal-form">
                                <div className="hrm-fld">
                                    <label>শিরোনাম</label>
                                    <input className="sn-input" value={tName} onChange={(e) => setTName(e.target.value)} placeholder="যেমন: নতুন কালেকশন অফার" />
                                </div>
                                <div className="hrm-fld">
                                    <label>SMS লেখা</label>
                                    <textarea className="sn-input hrm-textarea" rows={4} value={tBody} onChange={(e) => setTBody(e.target.value)} placeholder="নাম বা কুপন বসাতে নিচের বাটনে চাপ দিন" />
                                    <div className="mkt-var-chips">
                                        {['{name}', '{invoice}', '{coupon}', '{discount}'].map((v) => (
                                            <button key={v} type="button" className="mkt-var-btn sn-mono" onClick={() => setTBody((b) => (b ? `${b} ${v}` : v))}>
                                                + {v}
                                            </button>
                                        ))}
                                    </div>
                                    <div className="mkt-modal-meter sn-mono">
                                        {modalMetrics.isUnicode ? 'বাংলা' : 'ইংরেজি'} · {modalMetrics.chars} অক্ষর · {modalMetrics.parts} পার্ট
                                    </div>
                                </div>
                                <div className="hrm-form-actions">
                                    <button type="button" className="sn-btn" onClick={() => setModal(false)}>বাতিল</button>
                                    <button type="button" className="sn-btn sn-btn-primary" disabled={!tName.trim() || !tBody.trim()} onClick={saveTemplate}>সেভ করুন</button>
                                </div>
                            </div>
                        </div>
                    </div>
                )}
            </div>
        </AppLayout>
    );
}
