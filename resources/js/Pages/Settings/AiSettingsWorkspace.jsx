import { useMemo, useState } from 'react';
import { router, useForm } from '@inertiajs/react';
import {
    BookOpen,
    Bot,
    Check,
    ChevronDown,
    ChevronUp,
    Clock,
    Cpu,
    Link2,
    MessageSquare,
    Percent,
    Play,
    Plus,
    Search,
    Send,
    ShieldCheck,
    Sparkles,
    Trash2,
    Truck,
    Wand2,
} from 'lucide-react';
import { confirmDialog } from '@/lib/confirm';
import { t } from '@/lib/i18n';
import { toLocaleDigits } from '@/lib/money';
import { computeNegotiationLadder } from '@/lib/step14Modules';
import SmartSecretInput from '../../Components/SmartSecretInput';

function SaveBar({ processing = false, saved = false, label = 'Save Changes' }) {
    return (
        <div className="flex mt16" style={{ alignItems: 'center', gap: 10 }}>
            {saved && <span className="sm" style={{ color: 'var(--sx-ok)', fontWeight: 600 }}>{t('Saved')}</span>}
            <span className="spacer" />
            <button type="submit" className="btn pri" disabled={processing}>
                {processing ? t('Saving...') : t(label)}
            </button>
        </div>
    );
}

function ShopScopeNotice() {
    return (
        <div className="card setx-card">
            <h3>{t('Shop Settings Only')}</h3>
            <div className="sm mut">
                {t('Open a seller shop with View as Seller to review or adjust AI settings for that shop.')}
            </div>
        </div>
    );
}

/* ── Compact Top Overview Strip across all AI tabs ── */
function AiOverviewBar({ ai, tab, onTab }) {
    const autonomy = ai?.autonomy || {};
    const channels = ['facebook', 'whatsapp', 'instagram', 'tiktok', 'comment'];
    const activeChannels = channels.filter((c) => ['auto', 'full_auto'].includes(autonomy[c])).length;
    const shopRulesCount = (ai?.training?.shop_rules || []).length;
    const activeBrainRules = (ai?.rules || []).filter((r) => r.active).length;
    const totalBrainRules = (ai?.rules || []).length;
    const knowledgeCount = (ai?.knowledge || []).length + (ai?.policies || []).length;
    const maxDisc = Number(ai?.negotiation?.max ?? 15);

    const tiles = [
        {
            id: 'ailvl',
            icon: Bot,
            label: 'AI Reply',
            value: `${toLocaleDigits(activeChannels)} / 5 ${t('Auto')}`,
            sub: t('Channel modes & hours'),
        },
        {
            id: 'training',
            icon: Sparkles,
            label: 'AI Training',
            value: `${toLocaleDigits(shopRulesCount)} ${t('rules')}`,
            sub: t('Plain rules, Q&A & test'),
        },
        {
            id: 'brain',
            icon: Cpu,
            label: 'Rule Brain',
            value: `${toLocaleDigits(activeBrainRules)} / ${toLocaleDigits(totalBrainRules)}`,
            sub: t('Intent & keyword triggers'),
        },
        {
            id: 'negotiation',
            icon: Percent,
            label: 'Negotiation',
            value: `${t('Up to')} ${toLocaleDigits(maxDisc)}%`,
            sub: t('Floor-locked ladder'),
        },
        {
            id: 'knowledge',
            icon: BookOpen,
            label: 'Knowledge',
            value: `${toLocaleDigits(knowledgeCount)} ${t('items')}`,
            sub: t('Policies, notes & posts'),
        },
    ];

    return (
        <div className="setx-ai-overview" role="navigation" aria-label={t('AI overview')}>
            {tiles.map((item) => {
                const Icon = item.icon;
                const active = tab === item.id;
                return (
                    <button
                        key={item.id}
                        type="button"
                        className={`setx-ai-tile ${active ? 'is-act' : ''}`}
                        onClick={() => onTab && onTab(item.id)}
                    >
                        <div className="setx-ai-tile-top">
                            <span className="setx-ai-tile-ic"><Icon size={15} strokeWidth={1.9} /></span>
                            <span className="setx-ai-tile-label">{t(item.label)}</span>
                        </div>
                        <div className="setx-ai-tile-val">{item.value}</div>
                        <div className="setx-ai-tile-sub">{item.sub}</div>
                    </button>
                );
            })}
        </div>
    );
}

/* ── Tab 1: AI Training (Simplified 2-column shadcn studio) ── */
function AiTrainingPanel({ ai }) {
    const tr = ai?.training || {};
    const rules = tr.shop_rules || [];
    const suggestions = tr.suggestions || [];
    const qa = (ai?.knowledge || []).filter((e) => e.title !== 'Delivery & COD');

    const ruleForm = useForm({ rule: '' });
    const qaForm = useForm({ title: '', body: '' });
    const delivery = useForm({
        delivery_inside: tr.delivery_inside ?? 60,
        delivery_outside: tr.delivery_outside ?? 120,
    });

    const [showAddQa, setShowAddQa] = useState(qa.length === 0);
    const [question, setQuestion] = useState('');
    const [channel, setChannel] = useState('tiktok');
    const [answer, setAnswer] = useState(null);
    const [feedbackMode, setFeedbackMode] = useState(null); // null | 'right' | 'wrong'
    const [correctionType, setCorrectionType] = useState('saved_qa');
    const [teach, setTeach] = useState('');
    const [busy, setBusy] = useState(false);

    const runTest = async () => {
        if (!question.trim()) return;
        setBusy(true);
        setAnswer(null);
        setFeedbackMode(null);
        const token = document.querySelector('meta[name="csrf-token"]')?.content || '';
        try {
            const res = await fetch('/settings/ai-training/test', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': token,
                    'X-Requested-With': 'XMLHttpRequest',
                },
                body: JSON.stringify({ text: question, channel }),
            });
            setAnswer(await res.json());
        } catch {
            setAnswer({ matched: false, note: t('Check failed. Please try again.') });
        }
        setBusy(false);
    };

    return (
        <div className="setx-ai-split">
            <div className="setx-ai-col">
                <div className="card setx-card">
                    <div className="setx-ai-card-head">
                        <div>
                            <h3>{t('Shop Rules')}</h3>
                            <div className="card-sub">{t('Write simple shop instructions in plain language. The AI follows them on every reply.')}</div>
                        </div>
                        <button
                            type="button"
                            className="btn"
                            onClick={() => router.post('/settings/ai-training/learn', {}, { preserveScroll: true })}
                        >
                            <Wand2 size={14} strokeWidth={1.9} />
                            <span>{t('Learn from chats')}</span>
                        </button>
                    </div>

                    <div className="setx-ai-list">
                        {rules.map((r, i) => (
                            <div key={i} className="setx-ai-list-row">
                                <span className="setx-ai-num">{toLocaleDigits(i + 1)}</span>
                                <span className="setx-ai-list-text">{r}</span>
                                <button
                                    type="button"
                                    className="setx-icon-btn"
                                    aria-label={t('Delete')}
                                    onClick={async () => {
                                        if (await confirmDialog(t('Delete this rule?'))) {
                                            router.delete(`/settings/ai-training/rules/${i}`, { preserveScroll: true });
                                        }
                                    }}
                                >
                                    <Trash2 size={14} />
                                </button>
                            </div>
                        ))}
                        {rules.length === 0 && (
                            <div className="setx-ai-empty">{t('No shop rules yet. Add your first rule below, such as Free delivery on 2+ items.')}</div>
                        )}
                    </div>

                    <form
                        onSubmit={(e) => {
                            e.preventDefault();
                            ruleForm.post('/settings/ai-training/rules', {
                                preserveScroll: true,
                                onSuccess: () => ruleForm.reset(),
                            });
                        }}
                        className="flex mt12"
                        style={{ gap: 8 }}
                    >
                        <input
                            className="inp"
                            style={{ flex: 1 }}
                            placeholder={t('e.g. Free delivery on 2+ items')}
                            value={ruleForm.data.rule}
                            onChange={(e) => ruleForm.setData('rule', e.target.value)}
                            required
                        />
                        <button type="submit" className="btn pri" disabled={ruleForm.processing}>
                            <Plus size={14} />
                            <span>{t('Add')}</span>
                        </button>
                    </form>

                    {suggestions.length > 0 && (
                        <div className="mt12">
                            <div className="sm b" style={{ marginBottom: 8 }}>
                                {t('Pending Suggestions')} ({toLocaleDigits(suggestions.length)})
                            </div>
                            {suggestions.map((s, i) => (
                                <div key={i} className="rule-card">
                                    <span className="pill">{s.type === 'rule' ? t('Suggested shop rule') : t('Suggested saved answer')}</span>
                                    {s.type === 'rule'
                                        ? <div className="b mt8">{s.rule}</div>
                                        : <><div className="b mt8">{s.question}</div><div className="sm mut mt4">{s.answer}</div></>}
                                    <div className="flex mt8" style={{ gap: 8 }}>
                                        <button type="button" className="btn pri" onClick={() => router.post(`/settings/ai-training/suggestions/${i}/approve`, {}, { preserveScroll: true })}>{t('Approve')}</button>
                                        <button type="button" className="btn" onClick={() => router.post(`/settings/ai-training/suggestions/${i}/reject`, {}, { preserveScroll: true })}>{t('Reject')}</button>
                                    </div>
                                </div>
                            ))}
                        </div>
                    )}
                </div>

                <form
                    onSubmit={(e) => {
                        e.preventDefault();
                        delivery.post('/settings/ai-training/profile', { preserveScroll: true });
                    }}
                    className="card setx-card"
                >
                    <div className="setx-ai-card-head">
                        <div>
                            <h3>{t('Delivery Charges')}</h3>
                            <div className="card-sub">{t('Exact fees the AI quotes to customers, synced with your order rates.')}</div>
                        </div>
                        <Truck size={18} strokeWidth={1.8} className="mut" />
                    </div>
                    <div className="setx-form2">
                        <div className="frow">
                            <label className="fl">{t('Inside Dhaka (৳)')}</label>
                            <input
                                className="inp"
                                type="number"
                                min="0"
                                value={delivery.data.delivery_inside}
                                onChange={(e) => delivery.setData('delivery_inside', e.target.value)}
                                required
                            />
                        </div>
                        <div className="frow">
                            <label className="fl">{t('Outside Dhaka (৳)')}</label>
                            <input
                                className="inp"
                                type="number"
                                min="0"
                                value={delivery.data.delivery_outside}
                                onChange={(e) => delivery.setData('delivery_outside', e.target.value)}
                                required
                            />
                        </div>
                    </div>
                    <SaveBar processing={delivery.processing} saved={delivery.recentlySuccessful} />
                </form>
            </div>

            <div className="setx-ai-col">
                <div className="card setx-card">
                    <div className="setx-ai-card-head">
                        <div>
                            <h3>{t('Live AI Test Bench')}</h3>
                            <div className="card-sub">{t('Runs the exact Unified AI v2 Pipeline in strict dry-run mode (zero real messages or orders).')}</div>
                        </div>
                        <span className="pill">{t('Dry-run · AI v2')}</span>
                    </div>
                    <div className="flex" style={{ gap: 8, flexWrap: 'wrap' }}>
                        <select
                            className="inp"
                            style={{ width: 132 }}
                            value={channel}
                            onChange={(e) => setChannel(e.target.value)}
                            aria-label={t('Channel')}
                        >
                            <option value="tiktok">TikTok</option>
                            <option value="facebook">Messenger</option>
                            <option value="instagram">Instagram</option>
                            <option value="whatsapp">WhatsApp</option>
                        </select>
                        <input
                            className="inp"
                            style={{ flex: 1, minWidth: 180 }}
                            placeholder={t('e.g. 3 piece er dam koto?')}
                            value={question}
                            onChange={(e) => setQuestion(e.target.value)}
                            onKeyDown={(e) => { if (e.key === 'Enter') runTest(); }}
                        />
                        <button type="button" className="btn pri" disabled={busy} onClick={runTest}>
                            <Send size={14} />
                            <span>{busy ? t('Checking...') : t('Ask')}</span>
                        </button>
                    </div>

                    {answer && (
                        <div className="setx-ai-reply-box mt12">
                            <div className="flex" style={{ justifyContent: 'space-between', alignItems: 'center', marginBottom: 6, gap: 6, flexWrap: 'wrap' }}>
                                <span className="sm b">{t('AI Preview')} ({(answer.channel || channel).toUpperCase()})</span>
                                <div className="flex" style={{ gap: 6 }}>
                                    {answer.diagnostics?.final_action && (
                                        <span className="pill">{answer.diagnostics.final_action}</span>
                                    )}
                                    {answer.matched && (
                                        <span className={`pill ${answer.verified ? 'green' : 'amber'}`}>
                                            {answer.verified ? t('Verified figures') : t('Flagged draft')}
                                        </span>
                                    )}
                                </div>
                            </div>
                            <div className="sm">{answer.matched ? answer.reply : answer.note}</div>

                            {answer.diagnostics && (
                                <details className="mt8" style={{ borderTop: '1px solid var(--border, #e5e7eb)', paddingTop: 8 }}>
                                    <summary className="sm mut" style={{ cursor: 'pointer', userSelect: 'none' }}>
                                        {t('Decision Trace & Diagnostics')} {answer.latency_ms ? `(${toLocaleDigits(answer.latency_ms)} ms)` : ''}
                                    </summary>
                                    <div className="sm mt8" style={{ display: 'grid', gridTemplateColumns: 'repeat(auto-fit, minmax(180px, 1fr))', gap: '6px 12px', fontSize: 12 }}>
                                        <div><span className="mut">{t('Intent')}:</span> {(answer.diagnostics.intent || []).join(', ') || '—'}</div>
                                        <div><span className="mut">{t('Product')}:</span> {answer.diagnostics.product?.name || '—'} {answer.diagnostics.product?.source ? `(${answer.diagnostics.product.source})` : ''}</div>
                                        <div><span className="mut">{t('Quantity')}:</span> {answer.diagnostics.quantity?.order_qty ?? '—'}</div>
                                        <div><span className="mut">{t('Brain Rule')}:</span> {answer.diagnostics.applied_brain_rules?.rule?.name || (answer.diagnostics.applied_brain_rules?.source !== 'none' ? answer.diagnostics.applied_brain_rules?.source : '—')}</div>
                                        <div><span className="mut">{t('Knowledge')}:</span> {answer.diagnostics.knowledge_source?.saved_qa?.title || `${toLocaleDigits(answer.diagnostics.knowledge_source?.retrieved_chunks?.length || 0)} chunks / ${toLocaleDigits(answer.diagnostics.knowledge_source?.shop_rules_count || 0)} shop rules`}</div>
                                        <div><span className="mut">{t('Price')}:</span> {answer.diagnostics.pricing_decision?.payable_total ? `৳${toLocaleDigits(answer.diagnostics.pricing_decision.payable_total)}` : (answer.diagnostics.product?.price ? `৳${toLocaleDigits(answer.diagnostics.product.price)}` : '—')}</div>
                                        <div><span className="mut">{t('State')}:</span> {answer.diagnostics.conversation_state?.before} → {answer.diagnostics.conversation_state?.after}</div>
                                        <div><span className="mut">{t('Order')}:</span> {answer.diagnostics.order_decision?.status || '—'}</div>
                                        <div><span className="mut">{t('Validation')}:</span> {answer.diagnostics.validation_result?.passed ? t('Passed') : (answer.diagnostics.validation_result?.violations || []).join(', ')}</div>
                                        {answer.diagnostics.customer_info?.name && (
                                            <div><span className="mut">{t('Customer')}:</span> {answer.diagnostics.customer_info.name} {answer.diagnostics.customer_info.phone || ''}</div>
                                        )}
                                        {answer.diagnostics.error_reason && (
                                            <div><span className="mut">{t('Reason')}:</span> {answer.diagnostics.error_reason}</div>
                                        )}
                                    </div>
                                </details>
                            )}

                            <div className="setx-ai-teach">
                                <div className="flex" style={{ justifyContent: 'space-between', alignItems: 'center', gap: 8, flexWrap: 'wrap' }}>
                                    <span className="sm b">{t('Was this reply right?')}</span>
                                    <div className="flex" style={{ gap: 6 }}>
                                        <button
                                            type="button"
                                            className={`btn ${feedbackMode === 'right' ? 'pri' : ''}`}
                                            onClick={() => {
                                                setFeedbackMode('right');
                                                router.post('/settings/ai-training/teach', { feedback: 'right', question }, { preserveScroll: true });
                                            }}
                                        >
                                            {t('Right')}
                                        </button>
                                        <button
                                            type="button"
                                            className={`btn ${feedbackMode === 'wrong' ? 'pri' : ''}`}
                                            onClick={() => setFeedbackMode('wrong')}
                                        >
                                            {t('Wrong · Teach')}
                                        </button>
                                    </div>
                                </div>

                                {(feedbackMode === 'wrong' || !answer.matched) && (
                                    <div className="mt8">
                                        <div className="frow" style={{ marginBottom: 6 }}>
                                            <label className="fl" style={{ fontSize: 12 }}>{t('Save correction to')}</label>
                                            <select
                                                className="inp"
                                                value={correctionType}
                                                onChange={(e) => setCorrectionType(e.target.value)}
                                            >
                                                <option value="saved_qa">{t('Saved Q&A (All Channels)')}</option>
                                                <option value="brain_rule">{t('Brain Rule (Keyword Match)')}</option>
                                                <option value="shop_rule">{t('Shop Rule (General Instruction)')}</option>
                                                <option value="price_product">{t('Product / Price Correction (Proposal)')}</option>
                                                <option value="style">{t('Response Style / Tone')}</option>
                                                <option value="order_parsing">{t('Order / Parsing Issue (Proposal)')}</option>
                                            </select>
                                        </div>
                                        <textarea
                                            className="inp"
                                            rows="2"
                                            placeholder={t('Write the exact reply or rule you want the Unified AI to follow')}
                                            value={teach}
                                            onChange={(e) => setTeach(e.target.value)}
                                        />
                                        <div className="flex mt8">
                                            <span className="spacer" />
                                            <button
                                                type="button"
                                                className="btn pri"
                                                disabled={!teach.trim()}
                                                onClick={() => router.post(
                                                    '/settings/ai-training/teach',
                                                    { feedback: 'wrong', correction_type: correctionType, question, answer: teach },
                                                    { preserveScroll: true, onSuccess: () => { setTeach(''); setFeedbackMode(null); runTest(); } },
                                                )}
                                            >
                                                {t('Save & teach')}
                                            </button>
                                        </div>
                                    </div>
                                )}
                            </div>
                        </div>
                    )}
                </div>

                <div className="card setx-card">
                    <div className="setx-ai-card-head">
                        <div>
                            <h3>{t('Saved Q&A')} ({toLocaleDigits(qa.length)})</h3>
                            <div className="card-sub">{t('Common questions answered once and reused across every channel.')}</div>
                        </div>
                        <button type="button" className="btn" onClick={() => setShowAddQa((v) => !v)}>
                            <Plus size={14} />
                            <span>{showAddQa ? t('Hide form') : t('Add Q&A')}</span>
                        </button>
                    </div>

                    {showAddQa && (
                        <form
                            onSubmit={(e) => {
                                e.preventDefault();
                                qaForm.post('/settings/ai-knowledge', {
                                    preserveScroll: true,
                                    onSuccess: () => { qaForm.reset(); setShowAddQa(false); },
                                });
                            }}
                            className="rule-card"
                            style={{ marginBottom: 12 }}
                        >
                            <div className="frow">
                                <label className="fl">{t('Customer asks')}</label>
                                <input className="inp" value={qaForm.data.title} onChange={(e) => qaForm.setData('title', e.target.value)} placeholder={t('e.g. Return policy ki?')} required />
                            </div>
                            <div className="frow">
                                <label className="fl">{t('AI replies')}</label>
                                <textarea className="inp" rows="2" value={qaForm.data.body} onChange={(e) => qaForm.setData('body', e.target.value)} placeholder={t('Write the clear answer')} required />
                            </div>
                            <SaveBar processing={qaForm.processing} label="Save Q&A" />
                        </form>
                    )}

                    <div className="setx-ai-list">
                        {qa.map((e) => (
                            <div key={e.id} className="setx-ai-qa-item">
                                <div style={{ flex: 1, minWidth: 0 }}>
                                    <div className="b" style={{ fontSize: 13.5 }}>{e.title}</div>
                                    <div className="sm mut mt4">{e.body}</div>
                                </div>
                                <button
                                    type="button"
                                    className="setx-icon-btn"
                                    aria-label={t('Delete')}
                                    onClick={async () => {
                                        if (await confirmDialog(t('Delete this answer?'))) {
                                            router.delete(`/settings/ai-knowledge/${e.id}`, { preserveScroll: true });
                                        }
                                    }}
                                >
                                    <Trash2 size={14} />
                                </button>
                            </div>
                        ))}
                        {qa.length === 0 && !showAddQa && (
                            <div className="setx-ai-empty">{t('No saved answers yet.')}</div>
                        )}
                    </div>
                </div>
            </div>
        </div>
    );
}

/* ── Tab 2: Rule Brain (Decluttered searchable rule table + proposals + tester) ── */
function RuleRow({ rule }) {
    const form = useForm({
        name: rule.name,
        trigger_type: rule.trigger_type,
        match_text: rule.match_text || '',
        action: rule.action,
        reply_template: rule.reply_template || '',
        active: rule.active,
    });
    const [open, setOpen] = useState(false);

    const actionLabels = {
        answer: 'Answer',
        draft: 'Draft',
        hide: 'Hide',
        handover: 'Handover',
    };

    const submit = (e) => {
        e.preventDefault();
        form.patch(`/settings/ai-rules/${rule.id}`, { preserveScroll: true, onSuccess: () => setOpen(false) });
    };

    return (
        <div className={`setx-ai-rule-row ${open ? 'is-open' : ''}`}>
            <div className="setx-ai-rule-head">
                <div style={{ flex: 1, minWidth: 0 }}>
                    <div className="flex" style={{ alignItems: 'center', gap: 8, flexWrap: 'wrap' }}>
                        <span className="b" style={{ fontSize: 13.5 }}>{rule.name}</span>
                        <span className="pill">{rule.trigger_type === 'intent' ? t('Intent') : t('Keywords')}</span>
                        <span className={`pill ${rule.action === 'answer' ? 'green' : rule.action === 'handover' ? 'amber' : ''}`}>
                            {t(actionLabels[rule.action] || rule.action)}
                        </span>
                    </div>
                    <div className="sm mut mt4" style={{ overflow: 'hidden', textOverflow: 'ellipsis', whiteSpace: 'nowrap' }}>
                        {rule.match_text}{rule.reply_template ? ` · ${rule.reply_template}` : ''}
                    </div>
                </div>

                <div className="flex" style={{ alignItems: 'center', gap: 8 }}>
                    <button
                        type="button"
                        className={`switch ${form.data.active ? 'on' : ''}`}
                        aria-label={t('Toggle rule')}
                        onClick={() => {
                            const next = !form.data.active;
                            form.setData('active', next);
                            router.patch(`/settings/ai-rules/${rule.id}`, { ...form.data, active: next }, { preserveScroll: true });
                        }}
                    />
                    <button type="button" className="btn" onClick={() => setOpen((v) => !v)}>
                        {open ? <ChevronUp size={14} /> : <ChevronDown size={14} />}
                        <span>{open ? t('Close') : t('Edit')}</span>
                    </button>
                    <button
                        type="button"
                        className="setx-icon-btn"
                        aria-label={t('Delete')}
                        onClick={async () => {
                            if (await confirmDialog(t('Delete this rule?'))) {
                                router.delete(`/settings/ai-rules/${rule.id}`, { preserveScroll: true });
                            }
                        }}
                    >
                        <Trash2 size={14} />
                    </button>
                </div>
            </div>

            {open && (
                <form onSubmit={submit} className="setx-ai-rule-editor">
                    <div className="setx-form2">
                        <div className="frow">
                            <label className="fl">{t('Rule name')}</label>
                            <input className="inp" value={form.data.name} onChange={(e) => form.setData('name', e.target.value)} />
                        </div>
                        <div className="frow">
                            <label className="fl">{t('Trigger')}</label>
                            <select className="inp" value={form.data.trigger_type} onChange={(e) => form.setData('trigger_type', e.target.value)}>
                                <option value="intent">{t('Intent')}</option>
                                <option value="keyword">{t('Keywords')}</option>
                            </select>
                        </div>
                    </div>
                    <div className="setx-form2">
                        <div className="frow">
                            <label className="fl">{t('Intent / Keywords')}</label>
                            <input className="inp" value={form.data.match_text} onChange={(e) => form.setData('match_text', e.target.value)} />
                        </div>
                        <div className="frow">
                            <label className="fl">{t('Action')}</label>
                            <select className="inp" value={form.data.action} onChange={(e) => form.setData('action', e.target.value)}>
                                <option value="answer">{t('Answer')}</option>
                                <option value="draft">{t('Draft')}</option>
                                <option value="hide">{t('Hide (comments)')}</option>
                                <option value="handover">{t('Hand to human')}</option>
                            </select>
                        </div>
                    </div>
                    <div className="frow">
                        <label className="fl">{t('Reply template')}</label>
                        <textarea className="inp" rows="2" value={form.data.reply_template} onChange={(e) => form.setData('reply_template', e.target.value)} />
                        <div className="sm mut mt4">{'{product} · {price} · {stock} · {delivery_inside} · {delivery_outside} '}{t('are filled in from live data')}</div>
                    </div>
                    <SaveBar processing={form.processing} />
                </form>
            )}
        </div>
    );
}

function RuleBrainPanel({ ai }) {
    const rules = ai?.rules || [];
    const proposals = (ai?.proposals || []).filter((p) => p.status === 'pending');

    const [filter, setFilter] = useState('all');
    const [q, setQ] = useState('');
    const [showAdd, setShowAdd] = useState(false);
    const [showProposals, setShowProposals] = useState(proposals.length > 0);
    const [testText, setTestText] = useState('');
    const [testResult, setTestResult] = useState(null);

    const addForm = useForm({ name: '', trigger_type: 'keyword', match_text: '', action: 'answer', reply_template: '' });

    const filteredRules = useMemo(() => {
        const needle = q.trim().toLowerCase();
        return rules.filter((r) => {
            if (filter === 'active' && !r.active) return false;
            if (filter === 'intent' && r.trigger_type !== 'intent') return false;
            if (filter === 'keyword' && r.trigger_type !== 'keyword') return false;
            if (needle) {
                const hay = `${r.name || ''} ${r.match_text || ''} ${r.reply_template || ''}`.toLowerCase();
                if (!hay.includes(needle)) return false;
            }
            return true;
        });
    }, [rules, filter, q]);

    const runTest = async () => {
        if (!testText.trim()) return;
        const token = document.querySelector('meta[name="csrf-token"]')?.content || '';
        try {
            const res = await fetch('/settings/ai-rules/test', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': token,
                    'X-Requested-With': 'XMLHttpRequest',
                },
                body: JSON.stringify({ text: testText }),
            });
            setTestResult(await res.json());
        } catch {
            setTestResult({ matched: false, note: t('Check failed. Please try again.') });
        }
    };

    return (
        <div className="space-y-4">
            <div className="card setx-card">
                <div className="setx-ai-card-head">
                    <div>
                        <h3>{t('Rule Brain')}</h3>
                        <div className="card-sub">{t('Deterministic triggers and replies backed by live inventory and delivery numbers.')}</div>
                    </div>
                    <button type="button" className="btn pri" onClick={() => setShowAdd((v) => !v)}>
                        <Plus size={14} />
                        <span>{showAdd ? t('Close') : t('Add Rule')}</span>
                    </button>
                </div>

                {showAdd && (
                    <form
                        onSubmit={(e) => {
                            e.preventDefault();
                            addForm.post('/settings/ai-rules', {
                                preserveScroll: true,
                                onSuccess: () => { addForm.reset(); setShowAdd(false); },
                            });
                        }}
                        className="rule-card"
                        style={{ marginBottom: 14 }}
                    >
                        <div className="setx-form2">
                            <div className="frow">
                                <label className="fl">{t('Rule name')}</label>
                                <input className="inp" value={addForm.data.name} onChange={(e) => addForm.setData('name', e.target.value)} required />
                            </div>
                            <div className="frow">
                                <label className="fl">{t('Trigger')}</label>
                                <select className="inp" value={addForm.data.trigger_type} onChange={(e) => addForm.setData('trigger_type', e.target.value)}>
                                    <option value="intent">{t('Intent')}</option>
                                    <option value="keyword">{t('Keywords')}</option>
                                </select>
                            </div>
                        </div>
                        <div className="setx-form2">
                            <div className="frow">
                                <label className="fl">{t('Intent / Keywords')}</label>
                                <input className="inp" value={addForm.data.match_text} onChange={(e) => addForm.setData('match_text', e.target.value)} placeholder={t('price, delivery, stock or comma-separated keywords')} />
                            </div>
                            <div className="frow">
                                <label className="fl">{t('Action')}</label>
                                <select className="inp" value={addForm.data.action} onChange={(e) => addForm.setData('action', e.target.value)}>
                                    <option value="answer">{t('Answer')}</option>
                                    <option value="draft">{t('Draft')}</option>
                                    <option value="hide">{t('Hide (comments)')}</option>
                                    <option value="handover">{t('Hand to human')}</option>
                                </select>
                            </div>
                        </div>
                        <div className="frow">
                            <label className="fl">{t('Reply template')}</label>
                            <textarea className="inp" rows="2" value={addForm.data.reply_template} onChange={(e) => addForm.setData('reply_template', e.target.value)} />
                        </div>
                        <SaveBar processing={addForm.processing} label="Create Rule" />
                    </form>
                )}

                <div className="setx-ai-toolbar">
                    <div className="setx-ai-search">
                        <Search size={14} className="mut" />
                        <input
                            value={q}
                            onChange={(e) => setQ(e.target.value)}
                            placeholder={t('Filter rules by name or keyword...')}
                        />
                    </div>
                    <div className="setx-tabs">
                        {[
                            ['all', 'All'],
                            ['active', 'Active'],
                            ['intent', 'Intent'],
                            ['keyword', 'Keywords'],
                        ].map(([k, lbl]) => (
                            <button
                                key={k}
                                type="button"
                                className={`setx-tab ${filter === k ? 'act' : ''}`}
                                onClick={() => setFilter(k)}
                            >
                                {t(lbl)}
                            </button>
                        ))}
                    </div>
                </div>

                <div className="setx-ai-rule-list">
                    {filteredRules.map((r) => <RuleRow key={r.id} rule={r} />)}
                    {filteredRules.length === 0 && (
                        <div className="setx-ai-empty">{t('No matching rules found.')}</div>
                    )}
                </div>
            </div>

            <div className="card setx-card">
                <div className="setx-ai-card-head" style={{ marginBottom: showProposals ? 12 : 0 }}>
                    <div>
                        <h3 style={{ display: 'flex', alignItems: 'center', gap: 8 }}>
                            <span>{t('Learning from your edits')}</span>
                            <span className={`pill ${proposals.length > 0 ? 'amber' : ''}`}>
                                {toLocaleDigits(proposals.length)} {t('waiting')}
                            </span>
                        </h3>
                        <div className="card-sub">{t('No suggested rule ever turns on unless a human approves it.')}</div>
                    </div>
                    <button type="button" className="btn" onClick={() => setShowProposals((v) => !v)}>
                        {showProposals ? t('Hide') : t('Show')}
                    </button>
                </div>

                {showProposals && (
                    proposals.length > 0 ? (
                        <div className="setx-ai-list">
                            {proposals.map((p) => (
                                <div key={p.id} className="rule-card">
                                    <div className="b">{p.title}</div>
                                    <div className="sm mut mt4">{p.detail}</div>
                                    {p.actionable === false && (
                                        <div className="sm mut mt4">{t('This entry records a staff edit. No rule will change.')}</div>
                                    )}
                                    <div className="flex mt8" style={{ gap: 8 }}>
                                        <button type="button" className="btn pri" onClick={() => router.post(`/settings/ai-proposals/${p.id}/approve`, {}, { preserveScroll: true })}>
                                            {p.actionable === false ? t('Mark as noted') : t('Approve')}
                                        </button>
                                        <button type="button" className="btn" onClick={() => router.post(`/settings/ai-proposals/${p.id}/reject`, {}, { preserveScroll: true })}>
                                            {t('Reject')}
                                        </button>
                                    </div>
                                </div>
                            ))}
                        </div>
                    ) : (
                        <div className="setx-ai-empty">{t('No proposals are waiting right now.')}</div>
                    )
                )}
            </div>

            <div className="card setx-card">
                <h3>{t('Test Rule Matching')}</h3>
                <div className="card-sub">{t('Type any sample customer message to verify which rule triggers.')}</div>
                <div className="flex" style={{ gap: 8 }}>
                    <input
                        className="inp"
                        style={{ flex: 1 }}
                        placeholder={t('e.g. How much is this?')}
                        value={testText}
                        onChange={(e) => setTestText(e.target.value)}
                        onKeyDown={(e) => { if (e.key === 'Enter') runTest(); }}
                    />
                    <button type="button" className="btn pri" onClick={runTest}>
                        <Play size={14} />
                        <span>{t('Test')}</span>
                    </button>
                </div>
                {testResult && (
                    <div className="setx-ai-reply-box mt12">
                        {testResult.matched ? (
                            <>
                                <div className="flex" style={{ justifyContent: 'space-between', alignItems: 'center', marginBottom: 6 }}>
                                    <span className="b">{t('Rule')}: {testResult.rule} ({testResult.action})</span>
                                    <span className={`pill ${testResult.verified ? 'green' : 'amber'}`}>
                                        {testResult.verified ? t('Verified live data') : t('Flagged draft')}
                                    </span>
                                </div>
                                <div className="sm">{testResult.reply}</div>
                            </>
                        ) : (
                            <div className="sm mut">{testResult.note}</div>
                        )}
                    </div>
                )}
            </div>
        </div>
    );
}

/* ── Tab 3: AI Reply (Visual Channel Mode Pills + Hours + Behaviour + Model) ── */
function AiReplyPanel({ ai, hasShop = true }) {
    const a = ai?.autonomy || {};
    const ss = ai?.seller_settings || {};
    const defaultDay = { open: true, start: '00:00', end: '23:59' };
    const DAY_KEYS = [
        ['sun', 'Sunday'],
        ['mon', 'Monday'],
        ['tue', 'Tuesday'],
        ['wed', 'Wednesday'],
        ['thu', 'Thursday'],
        ['fri', 'Friday'],
        ['sat', 'Saturday'],
    ];
    const initHours = {};
    DAY_KEYS.forEach(([k]) => {
        initHours[k] = ss.business_hours?.[k] ? { ...defaultDay, ...ss.business_hours[k] } : { ...defaultDay };
    });

    const form = useForm({
        facebook: a.facebook || 'draft',
        whatsapp: a.whatsapp || 'draft',
        instagram: a.instagram || 'draft',
        tiktok: a.tiktok || 'draft',
        comment: a.comment || 'draft',
        working_hours: ai?.working_hours || '',
        business_hours: initHours,
        tone: ss.tone || 'friendly',
        languages: Array.isArray(ss.languages) && ss.languages.length ? ss.languages : ['bn', 'banglish', 'en'],
        outside_hours_action: ss.outside_hours_action || 'auto',
        handoff_sla_minutes: ss.handoff_sla_minutes ?? 15,
        ai_disclosure_enabled: Boolean(ss.ai_disclosure_enabled),
        default_product_mode: ai?.default_product_mode || 'auto_single',
        default_product_id: ai?.default_product_id ? String(ai.default_product_id) : '',
    });

    const CHANNELS = [
        ['facebook', 'Messenger', 'Direct page inbox messages'],
        ['whatsapp', 'WhatsApp', 'WhatsApp Business customer chats'],
        ['instagram', 'Instagram', 'Instagram Direct messages'],
        ['tiktok', 'TikTok', 'TikTok business inbox messages'],
        ['comment', 'Comments', 'Public post comments (runs cautiously)'],
    ];
    const MODE_PILLS = [
        ['off', 'Off'],
        ['draft', 'Draft'],
        ['auto', 'Auto'],
        ['full_auto', 'Full Auto'],
    ];
    const LANGS = [['bn', 'Bangla (বাংলা)'], ['banglish', 'Banglish'], ['en', 'English']];

    const toggleLang = (code) => {
        const cur = form.data.languages || [];
        const next = cur.includes(code) ? cur.filter((x) => x !== code) : [...cur, code];
        if (next.length > 0) form.setData('languages', next);
    };

    const setDayField = (day, field, value) => {
        form.setData('business_hours', {
            ...form.data.business_hours,
            [day]: { ...form.data.business_hours[day], [field]: value },
        });
    };

    const applyHoursPreset = (preset) => {
        const next = {};
        DAY_KEYS.forEach(([k]) => {
            if (preset === '24x7') next[k] = { open: true, start: '00:00', end: '23:59' };
            else if (preset === 'sat_thu') next[k] = { open: k !== 'fri', start: '10:00', end: '22:00' };
            else next[k] = { open: true, start: '09:00', end: '23:00' };
        });
        form.setData('business_hours', next);
    };

    return (
        <div className="space-y-4">
            {hasShop && (
                <form onSubmit={(e) => { e.preventDefault(); form.post('/settings/ai-reply', { preserveScroll: true }); }}>
                    <div className="card setx-card">
                        <h3>{t('Channel Reply Modes')}</h3>
                        <div className="card-sub">{t('Choose how much autonomy the AI has on each channel. Starting a new channel in Draft for the first 7 days is recommended.')}</div>

                        <div className="setx-ai-channel-list">
                            {CHANNELS.map(([key, label, desc]) => (
                                <div key={key} className="setx-ai-channel-row">
                                    <div style={{ flex: 1, minWidth: 0 }}>
                                        <div className="b" style={{ fontSize: 13.5 }}>{t(label)}</div>
                                        <div className="sm mut">{t(desc)}</div>
                                    </div>
                                    <div className="setx-tabs" role="radiogroup" aria-label={label}>
                                        {MODE_PILLS.map(([val, lbl]) => (
                                            <button
                                                key={val}
                                                type="button"
                                                role="radio"
                                                aria-checked={form.data[key] === val}
                                                className={`setx-tab ${form.data[key] === val ? 'act' : ''}`}
                                                onClick={() => form.setData(key, val)}
                                            >
                                                {t(lbl)}
                                            </button>
                                        ))}
                                    </div>
                                </div>
                            ))}
                        </div>

                        <div className="setx-ai-divider" />

                        <div className="setx-form2">
                            <div className="frow">
                                <label className="fl">{t('Reply Tone')}</label>
                                <select className="inp" value={form.data.tone} onChange={(e) => form.setData('tone', e.target.value)}>
                                    <option value="friendly">{t('Friendly')}</option>
                                    <option value="professional">{t('Professional')}</option>
                                    <option value="short">{t('Short & direct')}</option>
                                </select>
                            </div>
                            <div className="frow">
                                <label className="fl">{t('Outside Business Hours Action')}</label>
                                <select className="inp" value={form.data.outside_hours_action} onChange={(e) => form.setData('outside_hours_action', e.target.value)}>
                                    <option value="auto">{t('Reply normally 24/7 (Recommended)')}</option>
                                    <option value="draft">{t('Save as draft for review')}</option>
                                    <option value="holding_reply">{t('Send polite outside-hours holding reply')}</option>
                                </select>
                            </div>
                        </div>

                        <div className="setx-form2">
                            <div className="frow">
                                <label className="fl">{t('Default Product for New Chats')}</label>
                                <select
                                    className="inp"
                                    value={form.data.default_product_mode}
                                    onChange={(e) => {
                                        const mode = e.target.value;
                                        form.setData((prev) => ({
                                            ...prev,
                                            default_product_mode: mode,
                                            default_product_id: mode === 'specific' ? prev.default_product_id : '',
                                        }));
                                    }}
                                >
                                    <option value="auto_single">{t('Auto (use single active product if shop has 1)')}</option>
                                    <option value="specific">{t('Use a specific default product')}</option>
                                    <option value="none">{t('None (always ask customer which product)')}</option>
                                </select>
                            </div>
                            {form.data.default_product_mode === 'specific' && (
                                <div className="frow">
                                    <label className="fl">{t('Choose Default Product')}</label>
                                    <select
                                        className="inp"
                                        value={form.data.default_product_id}
                                        onChange={(e) => form.setData('default_product_id', e.target.value)}
                                    >
                                        <option value="">{t('Select product...')}</option>
                                        {(ai?.products || []).map((p) => (
                                            <option key={p.id} value={String(p.id)}>
                                                {p.name} — ৳{Number(p.effective_price ?? p.price ?? 0).toLocaleString('en-IN')}
                                            </option>
                                        ))}
                                    </select>
                                </div>
                            )}
                        </div>

                        <div className="setx-form2">
                            <div className="frow">
                                <label className="fl">{t('Handoff SLA (minutes)')}</label>
                                <input
                                    className="inp"
                                    type="number"
                                    min="1"
                                    max="1440"
                                    value={form.data.handoff_sla_minutes}
                                    onChange={(e) => form.setData('handoff_sla_minutes', Number(e.target.value) || 15)}
                                />
                            </div>
                            <div className="frow">
                                <label className="fl">{t('Allowed Languages')}</label>
                                <div className="flex" style={{ gap: 8, flexWrap: 'wrap', paddingTop: 2 }}>
                                    {LANGS.map(([code, lbl]) => {
                                        const on = (form.data.languages || []).includes(code);
                                        return (
                                            <button
                                                key={code}
                                                type="button"
                                                className={`setx-ai-chip ${on ? 'is-on' : ''}`}
                                                onClick={() => toggleLang(code)}
                                            >
                                                {on && <Check size={12} />}
                                                <span>{t(lbl)}</span>
                                            </button>
                                        );
                                    })}
                                </div>
                            </div>
                        </div>

                        <div className="conn-row">
                            <div style={{ flex: 1 }}>
                                <div className="b">{t('Show AI disclosure on first reply')}</div>
                                <div className="sm mut">{t('Optional short note on the first automated reply letting customers know an assistant is replying (off by default).')}</div>
                            </div>
                            <button
                                type="button"
                                className={`switch ${form.data.ai_disclosure_enabled ? 'on' : ''}`}
                                aria-label={t('Show AI disclosure on first reply')}
                                onClick={() => form.setData('ai_disclosure_enabled', !form.data.ai_disclosure_enabled)}
                            />
                        </div>

                        <div className="rule-card mt12">
                            <div className="setx-ai-card-head" style={{ marginBottom: 10 }}>
                                <div>
                                    <div className="b" style={{ display: 'inline-flex', alignItems: 'center', gap: 6 }}>
                                        <Clock size={14} />
                                        <span>{t('Business Hours (Asia/Dhaka)')}</span>
                                    </div>
                                    <div className="sm mut">{t('Set open days and hours for automated replies.')}</div>
                                </div>
                                <div className="flex" style={{ gap: 6, flexWrap: 'wrap' }}>
                                    <button type="button" className="btn pri" onClick={() => applyHoursPreset('24x7')}>24/7</button>
                                    <button type="button" className="btn" onClick={() => applyHoursPreset('9_23')}>9 AM - 11 PM</button>
                                    <button type="button" className="btn" onClick={() => applyHoursPreset('sat_thu')}>Sat-Thu</button>
                                </div>
                            </div>
                            <div className="setx-ai-hours-grid">
                                {DAY_KEYS.map(([dayKey, dayLabel]) => {
                                    const cfg = form.data.business_hours[dayKey] || defaultDay;
                                    return (
                                        <div key={dayKey} className="setx-ai-hour-row">
                                            <label className="setx-ai-day-lbl">
                                                <input
                                                    type="checkbox"
                                                    checked={Boolean(cfg.open)}
                                                    onChange={(e) => setDayField(dayKey, 'open', e.target.checked)}
                                                />
                                                <span>{t(dayLabel)}</span>
                                            </label>
                                            <input className="inp" type="time" style={{ maxWidth: 126 }} value={cfg.start} disabled={!cfg.open} onChange={(e) => setDayField(dayKey, 'start', e.target.value)} />
                                            <span className="sm mut">to</span>
                                            <input className="inp" type="time" style={{ maxWidth: 126 }} value={cfg.end} disabled={!cfg.open} onChange={(e) => setDayField(dayKey, 'end', e.target.value)} />
                                            {!cfg.open && <span className="pill">{t('Closed')}</span>}
                                        </div>
                                    );
                                })}
                            </div>
                        </div>

                        {Object.keys(form.errors).length > 0 && (
                            <div className="sm" style={{ color: 'var(--sx-bad)', marginTop: 8 }}>
                                {Object.values(form.errors)[0]}
                            </div>
                        )}
                        <SaveBar processing={form.processing} saved={form.recentlySuccessful} />
                    </div>
                </form>
            )}

            {hasShop && <BehaviorCard ai={ai} />}
            <ModelStatusCard ai={ai} />
        </div>
    );
}

function BehaviorCard({ ai }) {
    const b = ai?.behavior || {};
    const form = useForm({
        angry_holding: !!b.angry_holding,
        honorific: b.honorific || 'auto',
        daily_llm_cap: b.daily_llm_cap ?? 0,
        debounce_seconds: b.debounce_seconds ?? 0,
    });

    return (
        <form onSubmit={(e) => { e.preventDefault(); form.post('/settings/ai-behavior', { preserveScroll: true }); }}>
            <div className="card setx-card">
                <h3>{t('AI Behaviour & Safety Limits')}</h3>
                <div className="card-sub">{t('Controls customer tone, burst message batching and daily call limits.')}</div>
                <div className="conn-row">
                    <div style={{ flex: 1 }}>
                        <div className="b">{t('Holding line for angry customers')}</div>
                        <div className="sm mut">{t('Sends one calm acknowledgement then hands over to staff. Off means silent handover.')}</div>
                    </div>
                    <button
                        type="button"
                        className={`switch ${form.data.angry_holding ? 'on' : ''}`}
                        aria-label={t('Holding line for angry customers')}
                        onClick={() => form.setData('angry_holding', !form.data.angry_holding)}
                    />
                </div>
                <div className="setx-form2 mt12">
                    <div className="frow">
                        <label className="fl">{t('How replies address the customer')}</label>
                        <select className="inp" value={form.data.honorific} onChange={(e) => form.setData('honorific', e.target.value)}>
                            <option value="auto">{t('Auto (from customer name)')}</option>
                            <option value="apu">{t('Everyone: আপু')}</option>
                            <option value="bhaiya">{t('Everyone: ভাইয়া')}</option>
                            <option value="none">{t('No honorific')}</option>
                        </select>
                    </div>
                    <div className="frow">
                        <label className="fl">{t('Daily AI model call limit (0 = no limit)')}</label>
                        <input className="inp" type="number" min="0" value={form.data.daily_llm_cap} onChange={(e) => form.setData('daily_llm_cap', e.target.value)} />
                    </div>
                </div>
                <div className="frow">
                    <label className="fl">{t('Wait seconds before answering a burst of messages (0 = off)')}</label>
                    <input className="inp" type="number" min="0" max="60" style={{ maxWidth: 220 }} value={form.data.debounce_seconds} onChange={(e) => form.setData('debounce_seconds', e.target.value)} />
                    <div className="sm mut mt4">{t('Customers often send 3-4 short messages in a row. When enabled, the AI waits and answers them together.')}</div>
                </div>
                <SaveBar processing={form.processing} saved={form.recentlySuccessful} />
            </div>
        </form>
    );
}

function ModelStatusCard({ ai }) {
    const tk = ai?.talker || {};
    const editable = ai?.talkerEditable === true;
    const [expanded, setExpanded] = useState(editable);
    const form = useForm({
        enabled: !!tk.enabled,
        normal_provider: tk.normal_provider || 'gemini',
        normal_model: tk.normal_model || 'gemini-3.5-flash',
        complex_provider: tk.complex_provider || 'claude',
        complex_model: tk.complex_model || 'claude-sonnet-4-5',
        route_angry: tk.route_angry !== false,
        route_long_bargain: tk.route_long_bargain !== false,
        gemini_key: '',
        claude_key: '',
    });
    const [checks, setChecks] = useState({});

    const runCheck = async (provider, typedKey) => {
        setChecks((c) => ({ ...c, [provider]: { busy: true } }));
        const token = document.querySelector('meta[name="csrf-token"]')?.content || '';
        try {
            const res = await fetch('/settings/ai-talker/test', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': token,
                    'X-Requested-With': 'XMLHttpRequest',
                },
                body: JSON.stringify({ provider, key: typedKey || '' }),
            });
            const json = await res.json();
            setChecks((c) => ({ ...c, [provider]: json }));
        } catch {
            setChecks((c) => ({ ...c, [provider]: { ok: false, detail: t('Check failed. Please try again.') } }));
        }
    };

    if (!editable) {
        return (
            <div className="card setx-card">
                <div className="conn-row" style={{ borderBottom: 'none', padding: 0 }}>
                    <div style={{ flex: 1 }}>
                        <div className="b" style={{ display: 'inline-flex', alignItems: 'center', gap: 6 }}>
                            <ShieldCheck size={15} />
                            <span>{t('Platform AI Engine')}</span>
                        </div>
                        <div className="sm mut mt4">
                            {t('Managed centrally by Scalenow Bd. Every price, stock figure and delivery fee is verified against your live shop data before sending.')}
                        </div>
                    </div>
                    <span className={`pill ${tk.enabled ? 'green' : ''}`}>{tk.enabled ? t('Active') : t('Rule Only')}</span>
                </div>
            </div>
        );
    }

    return (
        <form onSubmit={(e) => { e.preventDefault(); form.post('/settings/ai-talker', { preserveScroll: true, onSuccess: () => form.reset('gemini_key', 'claude_key') }); }}>
            <div className="card setx-card">
                <div className="setx-ai-card-head" style={{ marginBottom: expanded ? 12 : 0 }}>
                    <div>
                        <h3>{t('AI Model Configuration')}</h3>
                        <div className="card-sub">{t('Platform model routing and keys.')}</div>
                    </div>
                    <button type="button" className="btn" onClick={() => setExpanded((v) => !v)}>
                        {expanded ? t('Hide') : t('Configure')}
                    </button>
                </div>
                {expanded && (
                    <>
                        <div className="conn-row">
                            <div style={{ flex: 1 }}>
                                <div className="b">{t('Use AI model for replies')}</div>
                                <div className="sm mut">{t('When off, replies fall back strictly to scripted rule templates.')}</div>
                            </div>
                            <button type="button" className={`switch ${form.data.enabled ? 'on' : ''}`} aria-label={t('Use AI model for replies')} onClick={() => form.setData('enabled', !form.data.enabled)} />
                        </div>
                        {[['normal', 'Everyday replies'], ['complex', 'Complex replies']].map(([name, label]) => {
                            const provider = form.data[`${name}_provider`];
                            const keyField = `${provider}_key`;
                            const keySet = provider === 'gemini' ? tk.gemini_key_set : tk.claude_key_set;
                            const check = checks[provider];
                            return (
                                <div key={name} className="rule-card mt12">
                                    <div className="b" style={{ marginBottom: 8 }}>{t(label)}</div>
                                    <div className="setx-form2">
                                        <div className="frow">
                                            <label className="fl">{t('Provider')}</label>
                                            <select className="inp" value={provider} onChange={(e) => form.setData(`${name}_provider`, e.target.value)}>
                                                <option value="gemini">Gemini (Google)</option>
                                                <option value="claude">Claude (Anthropic)</option>
                                            </select>
                                        </div>
                                        <div className="frow">
                                            <label className="fl">{t('Model')}</label>
                                            <input className="inp" value={form.data[`${name}_model`]} onChange={(e) => form.setData(`${name}_model`, e.target.value)} />
                                        </div>
                                    </div>
                                    <div className="frow">
                                        <label className="fl">{t('API key')}</label>
                                        <div className="flex" style={{ gap: 8, alignItems: 'center' }}>
                                            <div style={{ flex: 1 }}>
                                                <SmartSecretInput
                                                    value={form.data[keyField]}
                                                    onChange={(val) => form.setData(keyField, val)}
                                                    saved={Boolean(keySet)}
                                                    placeholder={t('Paste API key')}
                                                />
                                            </div>
                                            <button type="button" className="btn" disabled={check?.busy} onClick={() => runCheck(provider, form.data[keyField])}>
                                                {t('Check connection')}
                                            </button>
                                        </div>
                                        {check && !check.busy && (
                                            <div className="sm mt4" style={{ color: check.ok ? 'var(--sx-ok)' : 'var(--sx-bad)' }}>{check.detail}</div>
                                        )}
                                    </div>
                                </div>
                            );
                        })}
                        <SaveBar processing={form.processing} saved={form.recentlySuccessful} />
                    </>
                )}
            </div>
        </form>
    );
}

/* ── Tab 4: Price & Negotiation ── */
function NegotiationPanel({ ai }) {
    const n = ai?.negotiation || { max: 15, step: 5, free_delivery_min: 1000 };
    const products = Array.isArray(ai?.products) ? ai.products : [];
    const form = useForm({ max_discount: n.max, step: n.step, free_delivery_min: n.free_delivery_min });

    // Dynamic Live Price Ladder state (user can type any price OR pick any product from their catalog)
    const defaultSamplePrice = products.length > 0 && Number(products[0].effective_price) > 0
        ? Math.round(Number(products[0].effective_price))
        : 600;
    const [selectedProdId, setSelectedProdId] = useState(products.length > 0 ? String(products[0].id) : '');
    const [samplePrice, setSamplePrice] = useState(String(defaultSamplePrice));

    const [prodSearch, setProdSearch] = useState('');
    const [prodOverrides, setProdOverrides] = useState(() => {
        const init = {};
        products.forEach((p) => {
            init[p.id] = p.max_discount_pct !== null && p.max_discount_pct !== undefined ? String(p.max_discount_pct) : '';
        });
        return init;
    });
    const prodForm = useForm({ items: [] });

    const selectedProduct = products.find((p) => String(p.id) === String(selectedProdId)) || null;
    const overrideForSelected = selectedProduct ? prodOverrides[selectedProduct.id] : '';
    const effectiveMaxForPreview = overrideForSelected !== '' && overrideForSelected !== undefined
        ? Math.max(0, Math.min(90, Number(overrideForSelected) || 0))
        : Math.max(0, Math.min(90, Number(form.data.max_discount) || 0));

    const numericSample = Math.max(1, Number(samplePrice) || 600);
    const ladder = computeNegotiationLadder(numericSample, effectiveMaxForPreview, form.data.step);
    const isFixedPricePreview = effectiveMaxForPreview <= 0;

    const handlePickProduct = (val) => {
        setSelectedProdId(val);
        const p = products.find((x) => String(x.id) === String(val));
        if (p && Number(p.effective_price) > 0) {
            setSamplePrice(String(Math.round(Number(p.effective_price))));
        }
    };

    const filteredProducts = useMemo(() => {
        const q = prodSearch.trim().toLowerCase();
        if (!q) return products;
        return products.filter((p) => (p.name || '').toLowerCase().includes(q) || (p.sku || '').toLowerCase().includes(q));
    }, [products, prodSearch]);

    const saveProductDiscounts = (e) => {
        e.preventDefault();
        const items = products.map((p) => ({
            product_id: p.id,
            max_discount_pct: prodOverrides[p.id] === '' || prodOverrides[p.id] === undefined ? null : Number(prodOverrides[p.id]),
        }));
        prodForm.transform(() => ({ items }));
        prodForm.post('/settings/ai-negotiation/products', { preserveScroll: true });
    };

    return (
        <div className="space-y-4">
            <form onSubmit={(e) => { e.preventDefault(); form.post('/settings/ai-negotiation', { preserveScroll: true }); }}>
                <div className="card setx-card">
                    <h3>{t('Price & Negotiation')}</h3>
                    <div className="card-sub">{t('Default shop-wide bargaining rules. The AI lowers the price step by step and never goes below your floor price. You can also set custom discounts or Fixed Price (0%) per product below.')}</div>
                    <div className="setx-form2">
                        <div className="frow">
                            <label className="fl">{t('Shop default maximum discount (%)')}</label>
                            <input className="inp" type="number" min="0" max="90" value={form.data.max_discount} onChange={(e) => form.setData('max_discount', e.target.value)} />
                        </div>
                        <div className="frow">
                            <label className="fl">{t('Discount per step (%)')}</label>
                            <input className="inp" type="number" min="1" max="50" value={form.data.step} onChange={(e) => form.setData('step', e.target.value)} />
                        </div>
                    </div>

                    <div className="rule-card">
                        <div className="setx-ai-card-head" style={{ marginBottom: 10, gap: 10, flexWrap: 'wrap' }}>
                            <div>
                                <div className="b">{t('Live Price Ladder Simulator')}</div>
                                <div className="sm mut">
                                    {selectedProduct
                                        ? `${selectedProduct.name} — ${overrideForSelected !== '' ? `${t('Product override')}: ${toLocaleDigits(effectiveMaxForPreview)}%` : `${t('Shop default')}: ${toLocaleDigits(effectiveMaxForPreview)}%`}`
                                        : `${t('Enter any product price to preview exact AI counter-offers')} (${toLocaleDigits(effectiveMaxForPreview)}% ${t('max')})`}
                                </div>
                            </div>
                            <div className="flex" style={{ gap: 8, alignItems: 'center', flexWrap: 'wrap' }}>
                                <div style={{ display: 'inline-flex', alignItems: 'center', gap: 6 }}>
                                    <label className="sm mut" htmlFor="ladder-sample-price">{t('Price (৳)')}</label>
                                    <input
                                        id="ladder-sample-price"
                                        className="inp"
                                        type="number"
                                        min="1"
                                        max="9999999"
                                        style={{ width: 112 }}
                                        value={samplePrice}
                                        onChange={(e) => {
                                            setSamplePrice(e.target.value);
                                            setSelectedProdId('');
                                        }}
                                    />
                                </div>
                                {products.length > 0 && (
                                    <select
                                        className="inp"
                                        aria-label={t('Preview with shop product')}
                                        style={{ maxWidth: 220 }}
                                        value={selectedProdId}
                                        onChange={(e) => handlePickProduct(e.target.value)}
                                    >
                                        <option value="">{t('Custom price')}</option>
                                        {products.map((p) => (
                                            <option key={p.id} value={String(p.id)}>
                                                {p.name} (৳{toLocaleDigits(Math.round(Number(p.effective_price || p.price || 0)))})
                                            </option>
                                        ))}
                                    </select>
                                )}
                            </div>
                        </div>

                        {isFixedPricePreview ? (
                            <div className="setx-ladder-track">
                                <span className="setx-ladder-step is-floor">
                                    <span style={{ fontSize: 10.5, fontWeight: 700, textTransform: 'uppercase' }}>{t('Fixed Price (0% — No discount)')}</span>
                                    <strong style={{ fontSize: 14.5 }}>৳{toLocaleDigits(numericSample)}</strong>
                                </span>
                            </div>
                        ) : (
                            <div className="setx-ladder-track">
                                {ladder.rungs.map((x, i) => {
                                    const isLast = i === ladder.rungs.length - 1;
                                    const stepLabel = i === 0 ? t('Asking') : (isLast ? t('Locked floor') : `${t('Offer')} ${i}`);
                                    return (
                                        <span key={i} style={{ display: 'inline-flex', alignItems: 'center', gap: 6 }}>
                                            {i > 0 && <span className="mut">→</span>}
                                            <span className={`setx-ladder-step ${isLast ? 'is-floor' : ''}`}>
                                                <span style={{ fontSize: 10.5, fontWeight: 700, textTransform: 'uppercase' }}>{stepLabel}</span>
                                                <strong style={{ fontSize: 14.5 }}>৳{toLocaleDigits(x)}</strong>
                                            </span>
                                        </span>
                                    );
                                })}
                            </div>
                        )}
                    </div>

                    <div className="frow mt12">
                        <label className="fl">{t('Free delivery threshold (minimum order ৳)')}</label>
                        <input className="inp" type="number" min="0" style={{ maxWidth: 260 }} value={form.data.free_delivery_min} onChange={(e) => form.setData('free_delivery_min', e.target.value)} />
                    </div>
                    <SaveBar processing={form.processing} saved={form.recentlySuccessful} />
                </div>
            </form>

            {products.length > 0 && (
                <form onSubmit={saveProductDiscounts}>
                    <div className="card setx-card">
                        <div className="setx-ai-card-head" style={{ gap: 10, flexWrap: 'wrap' }}>
                            <div>
                                <h3>{t('Per-Product Discount Overrides')}</h3>
                                <div className="card-sub">{t('Different products can have different limits. Leave blank to use your shop default, enter 0 for Fixed Price (no discount), or enter a custom max % for that product.')}</div>
                            </div>
                            {products.length > 5 && (
                                <div className="flex" style={{ alignItems: 'center', gap: 6 }}>
                                    <Search size={14} className="mut" />
                                    <input
                                        className="inp"
                                        style={{ width: 200 }}
                                        placeholder={t('Filter products...')}
                                        value={prodSearch}
                                        onChange={(e) => setProdSearch(e.target.value)}
                                    />
                                </div>
                            )}
                        </div>

                        <div style={{ display: 'flex', flexDirection: 'column', gap: 8, marginTop: 10 }}>
                            {filteredProducts.map((p) => {
                                const rawVal = prodOverrides[p.id] ?? '';
                                const isDefault = rawVal === '';
                                const isFixed = !isDefault && Number(rawVal) === 0;
                                const effPct = isDefault ? Math.max(0, Number(form.data.max_discount) || 0) : Math.max(0, Math.min(90, Number(rawVal) || 0));
                                const pPrice = Math.max(0, Number(p.effective_price || p.price || 0));
                                const pFloor = Math.ceil(pPrice * (1 - effPct / 100));
                                const modeVal = isDefault ? 'default' : (isFixed ? 'fixed' : 'custom');

                                return (
                                    <div
                                        key={p.id}
                                        className="setx-ai-channel-row"
                                        style={{ gap: 10, alignItems: 'center', flexWrap: 'wrap' }}
                                    >
                                        <div style={{ flex: '1 1 200px', minWidth: 0 }}>
                                            <div className="b" style={{ fontSize: 13.5 }}>{p.name}</div>
                                            <div className="sm mut">
                                                {p.sku ? `${p.sku} · ` : ''}
                                                {t('Price')}: ৳{toLocaleDigits(Math.round(pPrice))} · {isFixed ? t('Fixed Price (No discount)') : `${t('Floor')}: ৳${toLocaleDigits(pFloor)} (${toLocaleDigits(effPct)}%)`}
                                            </div>
                                        </div>
                                        <div className="flex" style={{ gap: 8, alignItems: 'center', flexWrap: 'wrap' }}>
                                            <select
                                                className="inp"
                                                style={{ width: 155 }}
                                                value={modeVal}
                                                onChange={(e) => {
                                                    const v = e.target.value;
                                                    setProdOverrides((prev) => ({
                                                        ...prev,
                                                        [p.id]: v === 'default' ? '' : (v === 'fixed' ? '0' : String(form.data.max_discount || 10)),
                                                    }));
                                                }}
                                            >
                                                <option value="default">{t('Shop default')} ({toLocaleDigits(Number(form.data.max_discount) || 0)}%)</option>
                                                <option value="fixed">{t('Fixed Price (0%)')}</option>
                                                <option value="custom">{t('Custom %')}</option>
                                            </select>
                                            <input
                                                className="inp"
                                                type="number"
                                                min="0"
                                                max="90"
                                                style={{ width: 84 }}
                                                placeholder={t('Default')}
                                                value={rawVal}
                                                onChange={(e) => setProdOverrides((prev) => ({ ...prev, [p.id]: e.target.value }))}
                                            />
                                            <span className="sm mut">%</span>
                                        </div>
                                    </div>
                                );
                            })}
                        </div>
                        <SaveBar processing={prodForm.processing} saved={prodForm.recentlySuccessful} label="Save Product Discounts" />
                    </div>
                </form>
            )}
        </div>
    );
}

/* ── Tab 5: Knowledge (Shop Policies + Knowledge Base Notes + Post-to-Product Mapping) ── */
const POLICY_TYPES = [
    ['delivery', 'Delivery Policy'],
    ['payment', 'Payment Policy'],
    ['return', 'Return Policy'],
    ['exchange', 'Exchange Policy'],
    ['warranty', 'Warranty Policy'],
    ['sizing', 'Sizing Guide'],
    ['cod', 'Cash on Delivery (COD)'],
];

function KnowledgeNoteRow({ entry }) {
    const form = useForm({ title: entry.title, body: entry.body });
    const [open, setOpen] = useState(false);

    return (
        <div className={`setx-ai-rule-row ${open ? 'is-open' : ''}`}>
            <div className="setx-ai-rule-head">
                <div style={{ flex: 1, minWidth: 0 }}>
                    <div className="b" style={{ fontSize: 13.5 }}>{entry.title}</div>
                    <div className="sm mut mt4" style={{ overflow: 'hidden', textOverflow: 'ellipsis', whiteSpace: 'nowrap' }}>{entry.body}</div>
                </div>
                <div className="flex" style={{ gap: 8, alignItems: 'center' }}>
                    <button type="button" className="btn" onClick={() => setOpen((v) => !v)}>
                        {open ? t('Close') : t('Edit')}
                    </button>
                    <button
                        type="button"
                        className="setx-icon-btn"
                        aria-label={t('Delete')}
                        onClick={async () => {
                            if (await confirmDialog(t('Delete this note?'))) {
                                router.delete(`/settings/ai-knowledge/${entry.id}`, { preserveScroll: true });
                            }
                        }}
                    >
                        <Trash2 size={14} />
                    </button>
                </div>
            </div>
            {open && (
                <form
                    onSubmit={(e) => {
                        e.preventDefault();
                        form.patch(`/settings/ai-knowledge/${entry.id}`, { preserveScroll: true, onSuccess: () => setOpen(false) });
                    }}
                    className="setx-ai-rule-editor"
                >
                    <div className="frow">
                        <label className="fl">{t('Title')}</label>
                        <input className="inp" value={form.data.title} onChange={(e) => form.setData('title', e.target.value)} required />
                    </div>
                    <div className="frow">
                        <label className="fl">{t('Note')}</label>
                        <textarea className="inp" rows="3" value={form.data.body} onChange={(e) => form.setData('body', e.target.value)} required />
                    </div>
                    <SaveBar processing={form.processing} />
                </form>
            )}
        </div>
    );
}

function KnowledgePanel({ ai }) {
    const policies = ai?.policies || [];
    const byType = {};
    policies.forEach((p) => { byType[p.type] = p; });

    const [activeType, setActiveType] = useState('delivery');
    const current = byType[activeType] || null;

    const polForm = useForm({
        type: 'delivery',
        title: current?.title || t('Delivery Policy'),
        content: current?.content || '',
        is_active: current ? Boolean(current.is_active) : true,
        inside_dhaka: current?.structured_json?.inside_dhaka ?? '',
        outside_dhaka: current?.structured_json?.outside_dhaka ?? '',
        free_delivery_min: current?.structured_json?.free_delivery_min ?? '',
    });

    const selectType = (typeKey, defaultTitle) => {
        setActiveType(typeKey);
        const found = byType[typeKey] || null;
        polForm.setData({
            type: typeKey,
            title: found?.title || t(defaultTitle),
            content: found?.content || '',
            is_active: found ? Boolean(found.is_active) : true,
            inside_dhaka: found?.structured_json?.inside_dhaka ?? '',
            outside_dhaka: found?.structured_json?.outside_dhaka ?? '',
            free_delivery_min: found?.structured_json?.free_delivery_min ?? '',
        });
    };

    const entries = ai?.knowledge || [];
    const [noteQuery, setNoteQuery] = useState('');
    const [showAddNote, setShowAddNote] = useState(entries.length === 0);
    const addNote = useForm({ title: '', body: '' });

    const filteredEntries = useMemo(() => {
        const needle = noteQuery.trim().toLowerCase();
        if (!needle) return entries;
        return entries.filter((e) => `${e.title || ''} ${e.body || ''}`.toLowerCase().includes(needle));
    }, [entries, noteQuery]);

    const mappings = ai?.post_mappings || [];
    const products = ai?.products || [];
    const addMapForm = useForm({ post_id: '', product_id: '' });

    const saveMapping = (postId, productId) => {
        router.post('/settings/ai-post-mappings', {
            post_id: postId,
            product_id: productId ? Number(productId) : null,
        }, { preserveScroll: true });
    };

    return (
        <div className="space-y-4">
            <div id="seller-ai-policies-card" className="card setx-card">
                <h3>{t('Shop Policies')}</h3>
                <div className="card-sub">{t('Structured shop policies the AI cites accurately during conversations.')}</div>

                <div className="setx-tabs" style={{ marginBottom: 12 }}>
                    {POLICY_TYPES.map(([key, lbl]) => (
                        <button
                            type="button"
                            key={key}
                            className={`setx-tab ${activeType === key ? 'act' : ''}`}
                            onClick={() => selectType(key, lbl)}
                        >
                            <span>{t(lbl)}</span>
                            {byType[key] && <Check size={12} style={{ marginLeft: 4 }} />}
                        </button>
                    ))}
                </div>

                <form onSubmit={(e) => { e.preventDefault(); polForm.post('/settings/ai-policies', { preserveScroll: true }); }} className="rule-card">
                    <div className="frow">
                        <label className="fl">{t('Policy title')}</label>
                        <input className="inp" value={polForm.data.title} onChange={(e) => polForm.setData('title', e.target.value)} required />
                    </div>
                    {activeType === 'delivery' && (
                        <div className="setx-form2">
                            <div className="frow">
                                <label className="fl">{t('Inside Dhaka charge (৳)')}</label>
                                <input className="inp" type="number" min="0" value={polForm.data.inside_dhaka} onChange={(e) => polForm.setData('inside_dhaka', e.target.value)} placeholder="60" />
                            </div>
                            <div className="frow">
                                <label className="fl">{t('Outside Dhaka charge (৳)')}</label>
                                <input className="inp" type="number" min="0" value={polForm.data.outside_dhaka} onChange={(e) => polForm.setData('outside_dhaka', e.target.value)} placeholder="120" />
                            </div>
                        </div>
                    )}
                    <div className="frow">
                        <label className="fl">{t('Policy details')}</label>
                        <textarea className="inp" rows="3" value={polForm.data.content} onChange={(e) => polForm.setData('content', e.target.value)} required placeholder={t('Write clear policy terms the AI should quote to customers...')} />
                    </div>
                    <label style={{ display: 'inline-flex', alignItems: 'center', gap: 8, fontSize: 13, cursor: 'pointer' }}>
                        <input type="checkbox" checked={Boolean(polForm.data.is_active)} onChange={(e) => polForm.setData('is_active', e.target.checked)} />
                        <span>{t('Active policy')}</span>
                    </label>
                    <SaveBar processing={polForm.processing} saved={polForm.recentlySuccessful} />
                </form>
            </div>

            <div className="card setx-card">
                <div className="setx-ai-card-head">
                    <div>
                        <h3>{t('Knowledge Base Notes')} ({toLocaleDigits(entries.length)})</h3>
                        <div className="card-sub">{t('Additional shop facts indexed automatically whenever you save.')}</div>
                    </div>
                    <button type="button" className="btn pri" onClick={() => setShowAddNote((v) => !v)}>
                        <Plus size={14} />
                        <span>{showAddNote ? t('Close') : t('Add Note')}</span>
                    </button>
                </div>

                {showAddNote && (
                    <form
                        onSubmit={(ev) => {
                            ev.preventDefault();
                            addNote.post('/settings/ai-knowledge', {
                                preserveScroll: true,
                                onSuccess: () => { addNote.reset(); setShowAddNote(false); },
                            });
                        }}
                        className="rule-card"
                        style={{ marginBottom: 12 }}
                    >
                        <div className="frow">
                            <label className="fl">{t('New note title')}</label>
                            <input className="inp" value={addNote.data.title} onChange={(e) => addNote.setData('title', e.target.value)} required />
                        </div>
                        <div className="frow">
                            <label className="fl">{t('Note')}</label>
                            <textarea className="inp" rows="3" value={addNote.data.body} onChange={(e) => addNote.setData('body', e.target.value)} required />
                        </div>
                        <SaveBar processing={addNote.processing} label="Save Note" />
                    </form>
                )}

                {entries.length > 3 && (
                    <div className="setx-ai-search" style={{ marginBottom: 10 }}>
                        <Search size={14} className="mut" />
                        <input
                            value={noteQuery}
                            onChange={(e) => setNoteQuery(e.target.value)}
                            placeholder={t('Search knowledge notes...')}
                        />
                    </div>
                )}

                <div className="setx-ai-rule-list">
                    {filteredEntries.map((e) => <KnowledgeNoteRow key={e.id} entry={e} />)}
                    {filteredEntries.length === 0 && (
                        <div className="setx-ai-empty">{t('No knowledge notes found.')}</div>
                    )}
                </div>
            </div>

            <div id="seller-ai-post-mapping-card" className="card setx-card">
                <div className="setx-ai-card-head">
                    <div>
                        <h3>{t('Post-to-Product Mapping')}</h3>
                        <div className="card-sub">{t('Link Facebook or Instagram posts and ads to a product so quick inquiries identify the exact item.')}</div>
                    </div>
                    <Link2 size={17} strokeWidth={1.8} className="mut" />
                </div>

                {mappings.length > 0 ? (
                    <div style={{ overflowX: 'auto', marginBottom: 12 }}>
                        <table className="tbl">
                            <thead>
                                <tr>
                                    <th>{t('Post / Ad ID')}</th>
                                    <th>{t('Status')}</th>
                                    <th>{t('Mapped Product')}</th>
                                </tr>
                            </thead>
                            <tbody>
                                {mappings.map((m) => (
                                    <tr key={m.post_id}>
                                        <td>
                                            <code className="sm">{m.post_id}</code>
                                            {m.last_seen && <div className="sm mut">{m.last_seen}</div>}
                                        </td>
                                        <td>
                                            <span className={`pill ${m.unmapped ? 'amber' : 'green'}`}>
                                                {m.unmapped ? t('Unmapped') : t('Mapped')}
                                            </span>
                                        </td>
                                        <td>
                                            <select
                                                className="inp"
                                                value={m.product_id || ''}
                                                onChange={(e) => saveMapping(m.post_id, e.target.value)}
                                            >
                                                <option value="">{t('Select product...')}</option>
                                                {products.map((p) => (
                                                    <option key={p.id} value={p.id}>{p.name}{p.sku ? ` (${p.sku})` : ''}</option>
                                                ))}
                                            </select>
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                ) : (
                    <div className="setx-ai-empty" style={{ marginBottom: 12 }}>
                        {t('No posts or ads detected yet. Add a Post or Ad ID below.')}
                    </div>
                )}

                <form
                    onSubmit={(e) => {
                        e.preventDefault();
                        addMapForm.post('/settings/ai-post-mappings', { preserveScroll: true, onSuccess: () => addMapForm.reset() });
                    }}
                    className="rule-card"
                >
                    <div className="setx-form2">
                        <div className="frow">
                            <label className="fl">{t('Post / Ad ID')}</label>
                            <input className="inp" value={addMapForm.data.post_id} onChange={(e) => addMapForm.setData('post_id', e.target.value)} placeholder="e.g. post_123456" required />
                        </div>
                        <div className="frow">
                            <label className="fl">{t('Product')}</label>
                            <select className="inp" value={addMapForm.data.product_id} onChange={(e) => addMapForm.setData('product_id', e.target.value)} required>
                                <option value="">{t('Select product...')}</option>
                                {products.map((p) => (
                                    <option key={p.id} value={p.id}>{p.name}{p.sku ? ` (${p.sku})` : ''}</option>
                                ))}
                            </select>
                        </div>
                    </div>
                    <SaveBar processing={addMapForm.processing} label="Save Mapping" />
                </form>
            </div>
        </div>
    );
}

export default function AiSettingsWorkspace({ tab, ai, hasShop = true, onTab }) {
    return (
        <div className="setx-ai-wrap">
            {hasShop && <AiOverviewBar ai={ai} tab={tab} onTab={onTab} />}

            {tab === 'training' && (hasShop ? <AiTrainingPanel ai={ai} /> : <ShopScopeNotice />)}
            {tab === 'brain' && (hasShop ? <RuleBrainPanel ai={ai} /> : <ShopScopeNotice />)}
            {tab === 'ailvl' && <AiReplyPanel ai={ai} hasShop={hasShop} />}
            {tab === 'negotiation' && (hasShop ? <NegotiationPanel ai={ai} /> : <ShopScopeNotice />)}
            {tab === 'knowledge' && (hasShop ? <KnowledgePanel ai={ai} /> : <ShopScopeNotice />)}
        </div>
    );
}
