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
import { t } from '@/lib/i18n';
import { calculateSmsMetrics } from '@/lib/step10Modules';

const GROUPS = [
    ['order', 'Order updates'],
    ['delivery', 'Delivery updates'],
    ['winback', 'Bringing customers back'],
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
                    <div className="mkt-flow-title">{t(flow.title)}</div>
                    <span className={`hrm-chip ${metrics.isUnicode ? 'amber' : 'blue'}`}>
                        {metrics.isUnicode ? t('Bangla') : 'EN'} · {metrics.parts} {t('part')}
                    </span>
                    {isSuggestionOnly && (
                        <span className="hrm-chip violet">{t('Suggestion only (never auto-sends)')}</span>
                    )}
                </div>
                <div className="mkt-flow-when">{t(flow.when)}</div>
                <div className="mkt-flow-tpl">{flow.body}</div>

                {flow.key === 'reminder' && (
                    <div className="mkt-flow-time">
                        <b>{t('Timing')}:</b> {t('First')}
                        <input type="number" className="mkt-ft-in sn-mono" min="1" value={timing.first_hours ?? 2} onChange={(e) => setT('first_hours', e.target.value)} onBlur={saveTiming} />
                        {t('hours later')} · {t('Second')}
                        <input type="number" className="mkt-ft-in sn-mono" min="1" value={timing.second_hours ?? 20} onChange={(e) => setT('second_hours', e.target.value)} onBlur={saveTiming} />
                        {t('hours later')}
                    </div>
                )}

                {flow.key === 'winback' && (
                    <div className="mkt-flow-time">
                        <b>{t('Suggest after')}:</b>
                        <input type="number" className="mkt-ft-in sn-mono" min="1" value={timing.dormant_days ?? 60} onChange={(e) => setT('dormant_days', e.target.value)} onBlur={saveTiming} />
                        {t('days without an order')}
                    </div>
                )}

                {flow.key === 'post_return' && (
                    <div className="mkt-flow-time">
                        <b>{t('Timing')}:</b>
                        <input type="number" className="mkt-ft-in sn-mono" min="1" value={timing.days ?? 3} onChange={(e) => setT('days', e.target.value)} onBlur={saveTiming} />
                        {t('days after return')}
                    </div>
                )}
            </div>

            <div className="mkt-flow-side" style={{ gap: 8 }}>
                {isSuggestionOnly ? (
                    <>
                        <div className="mkt-flow-runs sn-mono">
                            {t('Ready now')}: <b>{fmtNum(flow.sendable_count ?? 0)}</b>
                        </div>
                        <Link href={flow.send_url || '/marketing/sms?audience=dormant_60d'} className="sn-btn sn-btn-primary sn-btn-sm">
                            <Send size={13} /> {t('Send SMS Now')}
                        </Link>
                    </>
                ) : (
                    <>
                        <div className="mkt-switch-wrap">
                            <span className={`mkt-onoff-lbl ${enabled ? 'on' : 'off'}`}>{enabled ? t('ON') : t('OFF')}</span>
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
                                ? t('Sent today: :count', { count: fmtNum(flow.sent_today) })
                                : t('Total sent: :count', { count: fmtNum(flow.sent_total) })}
                        </div>
                        {flow.send_url && (
                            <Link href={flow.send_url} className="sn-btn sn-btn-secondary sn-btn-sm">
                                <Send size={12} /> {t('Send Now')}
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
        if (await confirmDialog(t('Delete this template?'))) {
            router.delete(`/marketing/templates/${tpl.id}`, { preserveScroll: true });
        }
    };

    const autoFlows = flows.filter((f) => !f.suggestion_only);
    const activeCount = autoFlows.filter((f) => f.enabled).length;
    const modalMetrics = calculateSmsMetrics(tBody);

    return (
        <AppLayout title={t('Automatic SMS')}>
            <Head title={t('Marketing - Automatic SMS')} />
            <div className="sn-page mkt-page">
                <div className="sn-page-head">
                    <div>
                        <h1 className="sn-page-title">{tab === 'auto' ? t('Automatic SMS') : t('Message Templates')}</h1>
                        <p className="sn-page-sub">
                            {tab === 'auto'
                                ? t('Turn switches ON to send order news automatically. Sleeping customer offers only suggest a list and wait for your click.')
                                : t('Edit ready-made texts once and both automation and SMS campaigns update everywhere.')}
                        </p>
                    </div>
                    <div className="hrm-head-actions">
                        <ModuleSettingsShortcut href="/settings?group=api&tab=sms" label={t('SMS Settings')} />
                        {tab === 'templates' && (
                            <button type="button" className="sn-btn sn-btn-primary" onClick={openNew}>
                                <Plus size={15} strokeWidth={2.2} /> {t('New Template')}
                            </button>
                        )}
                    </div>
                </div>

                <MarketingStudioNav active="automation" />

                <div className="hrm-tabs" role="tablist">
                    <button type="button" role="tab" aria-selected={tab === 'auto'} className={`hrm-tab${tab === 'auto' ? ' act' : ''}`} onClick={() => setTab('auto')}>
                        <Zap size={14} /> {t('Automation Rules')}
                        <span className="hrm-tab-count sn-mono">{activeCount}/{autoFlows.length}</span>
                    </button>
                    <button type="button" role="tab" aria-selected={tab === 'templates'} className={`hrm-tab${tab === 'templates' ? ' act' : ''}`} onClick={() => setTab('templates')}>
                        <FileText size={14} /> {t('Templates')}
                        <span className="hrm-tab-count sn-mono">{templates.length}</span>
                    </button>
                </div>

                {tab === 'auto' ? (
                    <>
                        <div className="mkt-kpi-grid">
                            <div className="sn-card hrm-kpi">
                                <div className="hrm-kpi-top">
                                    <span className="hrm-kpi-lbl">{t('SMS sent this month')}</span>
                                    <span className="hrm-kpi-ic violet"><MessageSquareText size={16} /></span>
                                </div>
                                <div className="hrm-kpi-val sn-mono">{fmtNum(strip.sent)}</div>
                                <div className="hrm-kpi-sub">{t(':count rules active', { count: fmtNum(activeCount) })}</div>
                            </div>

                            <div className="sn-card hrm-kpi">
                                <div className="hrm-kpi-top">
                                    <span className="hrm-kpi-lbl">{t('SMS cost this month')}</span>
                                    <span className="hrm-kpi-ic blue"><Wallet size={16} /></span>
                                </div>
                                <div className="hrm-kpi-val sn-mono">{fmt(strip.cost)}</div>
                                <div className="hrm-kpi-sub">{t('From automatic SMS')}</div>
                            </div>

                            <div className="sn-card hrm-kpi">
                                <div className="hrm-kpi-top">
                                    <span className="hrm-kpi-lbl">{t('Orders from Automation')}</span>
                                    <span className="hrm-kpi-ic green"><ShoppingBag size={16} /></span>
                                </div>
                                <div className="hrm-kpi-val green sn-mono">{fmtNum(strip.orders)}</div>
                                <div className="hrm-kpi-sub">{t('Sales')}: {fmt(strip.sales)}</div>
                            </div>
                        </div>

                        {GROUPS.map(([g, label]) => {
                            const list = flows.filter((f) => f.group === g);
                            if (list.length === 0) return null;
                            return (
                                <div key={g} className="mkt-group-section">
                                    <div className="mkt-group-title">{t(label)}</div>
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
                                                {m.isUnicode ? t('Bangla') : 'EN'} · {m.chars} {t('chars')} · {m.parts} {t('part')}
                                            </span>
                                        </div>
                                        <div className="mkt-flow-tpl">{tpl.body}</div>
                                    </div>
                                    <div className="hrm-row-actions">
                                        <button type="button" className="sn-btn sn-btn-secondary sn-btn-sm" onClick={() => openEdit(tpl)}>
                                            <Edit3 size={13} /> {t('Edit')}
                                        </button>
                                        {!tpl.standard && (
                                            <button type="button" className="sn-btn sn-btn-sm hrm-btn-bad" onClick={() => delTemplate(tpl)}>
                                                <Trash2 size={13} /> {t('Delete')}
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
                                <h3>{editing ? t('Edit Template') : t('New Template')}</h3>
                                <button type="button" className="sn-btn sn-btn-sm" onClick={() => setModal(false)}><X size={15} /></button>
                            </div>
                            <div className="cust-modal-form">
                                <div className="hrm-fld">
                                    <label>{t('Title')}</label>
                                    <input className="sn-input" value={tName} onChange={(e) => setTName(e.target.value)} placeholder={t('e.g. New Collection Offer')} />
                                </div>
                                <div className="hrm-fld">
                                    <label>{t('Message Text')}</label>
                                    <textarea className="sn-input hrm-textarea" rows={4} value={tBody} onChange={(e) => setTBody(e.target.value)} placeholder={t('Use buttons below to insert name or coupon')} />
                                    <div className="mkt-var-chips">
                                        {['{name}', '{invoice}', '{coupon}', '{discount}'].map((v) => (
                                            <button key={v} type="button" className="mkt-var-btn sn-mono" onClick={() => setTBody((b) => (b ? `${b} ${v}` : v))}>
                                                + {v}
                                            </button>
                                        ))}
                                    </div>
                                    <div className="mkt-modal-meter sn-mono">
                                        {modalMetrics.isUnicode ? t('Bangla') : 'EN'} · {modalMetrics.chars} {t('chars')} · {modalMetrics.parts} {t('part')}
                                    </div>
                                </div>
                                <div className="hrm-form-actions">
                                    <button type="button" className="sn-btn" onClick={() => setModal(false)}>{t('Cancel')}</button>
                                    <button type="button" className="sn-btn sn-btn-primary" disabled={!tName.trim() || !tBody.trim()} onClick={saveTemplate}>{t('Save')}</button>
                                </div>
                            </div>
                        </div>
                    </div>
                )}
            </div>
        </AppLayout>
    );
}
