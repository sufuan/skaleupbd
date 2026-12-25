import { Head, router } from '@inertiajs/react';
import { useState } from 'react';
import {
    Edit3,
    FileText,
    MessageSquareText,
    Plus,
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
    ['order', 'Order news'],
    ['delivery', 'Delivery news'],
    ['winback', 'Bringing customers back'],
];

const USED_IN = {
    thankyou: 'Used in: Automation - when a new order comes',
    reminder: 'Used in: Automation - reminder',
    advance: 'Used in: Automation + the Send Advance SMS on the Order page',
    shipping: 'Used in: Automation - as soon as it is sent to the courier',
    delivered: 'Used in: Automation - when Delivered',
    back_in_stock: 'Used in: Automation - when stock returns',
    winback: 'Used in: Automation - sleeping customer offer',
    post_return: 'Used in: Automation - call after a return',
    offer: 'Used in: SMS Marketing campaigns',
};

function FlowCard({ flow }) {
    const [enabled, setEnabled] = useState(Boolean(flow.enabled));
    const [timing, setTiming] = useState(flow.timing || {});

    const save = (en, tm) => router.post(`/marketing/flows/${flow.key}`, { enabled: en, timing: tm }, { preserveScroll: true });
    const toggle = () => {
        const en = !enabled;
        setEnabled(en);
        save(en, timing);
    };
    const setT = (k, v) => setTiming((p) => ({ ...p, [k]: v }));
    const saveTiming = () => save(enabled, timing);
    const metrics = calculateSmsMetrics(flow.body || '');

    return (
        <div className={`sn-card mkt-flow-card${enabled ? ' on' : ''}`}>
            <div className="mkt-flow-main">
                <div className="mkt-flow-top">
                    <div className="mkt-flow-title">{flow.title}</div>
                    <span className={`hrm-chip ${metrics.isUnicode ? 'amber' : 'blue'}`}>
                        {metrics.isUnicode ? t('Bangla') : 'EN'} · {metrics.parts} {t('part')}
                    </span>
                </div>
                <div className="mkt-flow-when">{flow.when}</div>
                <div className="mkt-flow-tpl">{flow.body}</div>

                {flow.key === 'reminder' && (
                    <div className="mkt-flow-time">
                        <b>{t('Set the time yourself:')}</b> {t('the first one')}
                        <input
                            type="number"
                            className="mkt-ft-in sn-mono"
                            min="1"
                            value={timing.first_hours ?? 2}
                            onChange={(e) => setT('first_hours', e.target.value)}
                            onBlur={saveTiming}
                        />
                        {t('hours later')} · {t('the second one')}
                        <input
                            type="number"
                            className="mkt-ft-in sn-mono"
                            min="1"
                            value={timing.second_hours ?? 20}
                            onChange={(e) => setT('second_hours', e.target.value)}
                            onBlur={saveTiming}
                        />
                        {t('hours later')}
                        <span className="hrm-muted">{t('(the second one ≈ the next morning - you can give 36 or 48 too)')}</span>
                    </div>
                )}

                {flow.key === 'winback' && (
                    <div className="mkt-flow-time">
                        <b>{t('Set the time yourself:')}</b>
                        <input
                            type="number"
                            className="mkt-ft-in sn-mono"
                            min="1"
                            value={timing.dormant_days ?? 60}
                            onChange={(e) => setT('dormant_days', e.target.value)}
                            onBlur={saveTiming}
                        />
                        {t('days without buying triggers it')}
                        <span className="hrm-muted">{t('(once a month)')}</span>
                    </div>
                )}

                {flow.key === 'post_return' && (
                    <div className="mkt-flow-time">
                        <b>{t('Set the time yourself:')}</b> {t('after the return ends')}
                        <input
                            type="number"
                            className="mkt-ft-in sn-mono"
                            min="1"
                            value={timing.days ?? 3}
                            onChange={(e) => setT('days', e.target.value)}
                            onBlur={saveTiming}
                        />
                        {t('days later it goes')}
                    </div>
                )}
            </div>

            <div className="mkt-flow-side">
                <div className="mkt-switch-wrap">
                    <span className={`mkt-onoff-lbl ${enabled ? 'on' : 'off'}`}>
                        {enabled ? t('ON') : t('OFF')}
                    </span>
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
                        ? t('Went to :count people today', { count: fmtNum(flow.sent_today) })
                        : t('Has run :count times so far', { count: fmtNum(flow.sent_total) })}
                </div>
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

    const activeCount = flows.filter((f) => f.enabled).length;
    const modalMetrics = calculateSmsMetrics(tBody);

    return (
        <AppLayout title={t('Automation')}>
            <Head title={t('Marketing - Automation')} />
            <div className="sn-page mkt-page">
                <div className="sn-page-head">
                    <div>
                        <h1 className="sn-page-title">{tab === 'auto' ? t('Automation') : t('Templates')}</h1>
                        <p className="sn-page-sub">
                            {tab === 'auto'
                                ? t('The jobs that happen on their own - just keep the switch on. Every card says in simple words when what happens.')
                                : t('Ready-made texts - Automation and campaigns send these very texts. Change it in one place and it changes everywhere.')}
                        </p>
                    </div>
                    <div style={{ display: 'flex', gap: 8, alignItems: 'center', flexWrap: 'wrap' }}>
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
                    <button
                        type="button"
                        role="tab"
                        aria-selected={tab === 'auto'}
                        className={`hrm-tab${tab === 'auto' ? ' act' : ''}`}
                        onClick={() => setTab('auto')}
                    >
                        <Zap size={14} /> {t('Automation')}
                        <span className="hrm-tab-count sn-mono">{activeCount}/{flows.length}</span>
                    </button>
                    <button
                        type="button"
                        role="tab"
                        aria-selected={tab === 'templates'}
                        className={`hrm-tab${tab === 'templates' ? ' act' : ''}`}
                        onClick={() => setTab('templates')}
                    >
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
                                <div className="hrm-kpi-sub">{t(':active of :total rules currently ON', { active: activeCount, total: flows.length })}</div>
                            </div>

                            <div className="sn-card hrm-kpi">
                                <div className="hrm-kpi-top">
                                    <span className="hrm-kpi-lbl">{t('SMS cost this month')}</span>
                                    <span className="hrm-kpi-ic blue"><Wallet size={16} /></span>
                                </div>
                                <div className="hrm-kpi-val sn-mono">{fmt(strip.cost)}</div>
                                <div className="hrm-kpi-sub">{t('Billed from your own SMS gateway')}</div>
                            </div>

                            <div className="sn-card hrm-kpi">
                                <div className="hrm-kpi-top">
                                    <span className="hrm-kpi-lbl">{t('Orders from Automation')}</span>
                                    <span className="hrm-kpi-ic green"><ShoppingBag size={16} /></span>
                                </div>
                                <div className="hrm-kpi-val green sn-mono">{t(':count orders', { count: fmtNum(strip.orders) })}</div>
                                <div className="hrm-kpi-sub">{t('Came from Automation (:sales)', { sales: fmt(strip.sales) })}</div>
                            </div>
                        </div>

                        {flows.length === 0 ? (
                            <div className="sn-card hrm-empty-card">
                                <Zap size={26} strokeWidth={1.6} />
                                <h4>{t('No automation rules configured yet')}</h4>
                                <p>{t('Connect your SMS gateway to turn on automatic order confirmation, dispatch, and win-back SMS.')}</p>
                            </div>
                        ) : (
                            GROUPS.map(([g, label]) => {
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
                            })
                        )}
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
                                        <div className="mkt-tpl-used">{t(USED_IN[tpl.key] || 'Used in: SMS Marketing campaigns')}</div>
                                    </div>
                                    <div className="hrm-row-actions">
                                        <button type="button" className="sn-btn sn-btn-sm" onClick={() => openEdit(tpl)}>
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
                        {templates.length === 0 && (
                            <div className="sn-card hrm-empty-card">
                                <FileText size={26} strokeWidth={1.6} />
                                <h4>{t('No templates yet')}</h4>
                                <button type="button" className="sn-btn sn-btn-primary" onClick={openNew}>
                                    <Plus size={15} /> {t('New Template')}
                                </button>
                            </div>
                        )}
                    </div>
                )}

                {modal && (
                    <div className="hrm-modal-overlay" role="presentation" onClick={() => setModal(false)}>
                        <div className="cust-modal" role="dialog" aria-modal="true" onClick={(e) => e.stopPropagation()}>
                            <div className="cust-modal-head">
                                <h3>{editing ? t('Change Template') : t('New Template')}</h3>
                                <button type="button" className="sn-btn sn-btn-sm" onClick={() => setModal(false)} aria-label={t('Close')}>
                                    <X size={15} />
                                </button>
                            </div>
                            <div className="cust-modal-form">
                                <div className="hrm-fld">
                                    <label>{t('Name')}</label>
                                    <input
                                        className="sn-input"
                                        type="text"
                                        value={tName}
                                        onChange={(e) => setTName(e.target.value)}
                                        placeholder={t('e.g. News of the new collection')}
                                    />
                                </div>
                                <div className="hrm-fld">
                                    <label>{t('Text')}</label>
                                    <textarea
                                        className="sn-input hrm-textarea"
                                        rows={4}
                                        value={tBody}
                                        onChange={(e) => setTBody(e.target.value)}
                                        placeholder={t('The SMS text - you can use fields like {name}, {invoice}, {coupon}')}
                                    />
                                    <div className="mkt-var-chips">
                                        {['{name}', '{invoice}', '{coupon}', '{discount}'].map((v) => (
                                            <button
                                                key={v}
                                                type="button"
                                                className="mkt-var-btn sn-mono"
                                                onClick={() => setTBody((b) => (b ? `${b} ${v}` : v))}
                                            >
                                                + {v}
                                            </button>
                                        ))}
                                    </div>
                                    <div className="mkt-modal-meter sn-mono">
                                        {modalMetrics.isUnicode ? t('Bangla / Unicode') : 'English / GSM-7'} · {modalMetrics.chars} {t('chars')} · {modalMetrics.parts} {t('part')}
                                    </div>
                                </div>
                                <div className="hrm-form-actions">
                                    <button type="button" className="sn-btn" onClick={() => setModal(false)}>{t('Discard')}</button>
                                    <button
                                        type="button"
                                        className="sn-btn sn-btn-primary"
                                        disabled={!tName.trim() || !tBody.trim()}
                                        onClick={saveTemplate}
                                    >
                                        {t('Save')}
                                    </button>
                                </div>
                            </div>
                        </div>
                    </div>
                )}
            </div>
        </AppLayout>
    );
}
