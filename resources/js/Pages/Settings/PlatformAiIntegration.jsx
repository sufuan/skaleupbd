import { useState } from 'react';
import { router, useForm } from '@inertiajs/react';
import { Activity, AlertTriangle, Bot, CheckCircle2, Cpu, KeyRound, Play, ShieldCheck, Sliders, Users } from 'lucide-react';
import { t } from '@/lib/i18n';
import { toLocaleDigits } from '@/lib/money';

/**
 * Platform Admin — AI Integration Control Panel.
 * Strictly platform-admin only (never rendered or accessible for sellers).
 * Matches the existing Settings card / form / table style identically.
 */
export default function PlatformAiIntegration({ platformDynamic = null, aiAnalytics = null }) {
    const ai = platformDynamic?.ai_integration || {};
    const analytics = aiAnalytics || { summary: {}, by_model: [], sellers: [], broken_tokens: [], force_legacy_all: false, audit_logs: [] };
    const summary = analytics.summary || {};
    const byModel = Array.isArray(analytics.by_model) ? analytics.by_model : [];
    const sellers = Array.isArray(analytics.sellers) ? analytics.sellers : [];
    const brokenTokens = Array.isArray(analytics.broken_tokens) ? analytics.broken_tokens : [];
    const forceLegacyAll = Boolean(analytics.force_legacy_all);
    const auditLogs = Array.isArray(analytics.audit_logs) ? analytics.audit_logs : [];

    const form = useForm({
        enabled: ai.enabled !== false,
        provider: ai.provider || 'gemini',
        gemini_api_key: '',
        claude_api_key: '',
        heavy_model: ai.heavy_model || 'gemini-4-hydrogen',
        heavy_fallback: ai.heavy_fallback ?? 'gemini-3.5-flash-lite',
        light_model: ai.light_model || 'gemini-3.5-flash-lite',
        light_fallback: ai.light_fallback ?? '',
        vision_model: ai.vision_model || 'gemini-4-hydrogen',
        vision_fallback: ai.vision_fallback ?? 'gemini-3.5-flash-lite',
        training_model: ai.training_model || 'gemini-4-hydrogen',
        training_fallback: ai.training_fallback ?? 'gemini-3.5-flash-lite',
        comment_model: ai.comment_model || 'gemini-3.5-flash-lite',
        comment_fallback: ai.comment_fallback ?? '',
        temperature: ai.temperature ?? 0.4,
        max_output_tokens: ai.max_output_tokens ?? 300,
        default_monthly_conversation_limit: ai.default_monthly_conversation_limit ?? 0,
        default_monthly_cost_limit_bdt: ai.default_monthly_cost_limit_bdt ?? 0,
        default_over_limit_action: ai.default_over_limit_action || 'template',
        usd_to_bdt: ai.usd_to_bdt ?? 122,
    });

    const [testBusy, setTestBusy] = useState(false);
    const [testResult, setTestResult] = useState(null);
    const [testModel, setTestModel] = useState(ai.light_model || 'gemini-3.5-flash-lite');

    // Admin sandbox test message state
    const [simBizId, setSimBizId] = useState(sellers[0]?.business_id ? String(sellers[0].business_id) : '');
    const [simMsg, setSimMsg] = useState('ভাই এইটার দাম কত? ডেলিভারি চার্জ কত?');
    const [simBusy, setSimBusy] = useState(false);
    const [simResult, setSimResult] = useState(null);

    // Inline per-seller limit editing
    const [editingSeller, setEditingSeller] = useState(null);
    const sellerForm = useForm({
        ai_enabled: true,
        monthly_conversation_limit: 0,
        monthly_cost_limit_bdt: 0,
        over_limit_action: 'template',
    });

    // Per-seller pipeline mode & budget cap modal (with explicit confirmation)
    const [pipelineSeller, setPipelineSeller] = useState(null);
    const [pipelineModeDraft, setPipelineModeDraft] = useState('legacy');
    const [pipelineConfirmed, setPipelineConfirmed] = useState(false);
    const [dailyCapDraft, setDailyCapDraft] = useState(0);
    const [shadowGenDraft, setShadowGenDraft] = useState(true);
    const [controlBusy, setControlBusy] = useState(false);

    // Global emergency switch confirmation
    const [forceLegacyConfirm, setForceLegacyConfirm] = useState(false);
    const [forceLegacyBusy, setForceLegacyBusy] = useState(false);

    const openPipelineModal = (s) => {
        setPipelineSeller(s);
        setPipelineModeDraft(s.pipeline_mode || 'legacy');
        setPipelineConfirmed(false);
        setDailyCapDraft(Number(s.daily_llm_cap || 0));
        setShadowGenDraft(s.shadow_generate_replies !== false);
    };

    const submitPipelineMode = (e) => {
        e.preventDefault();
        if (!pipelineSeller || !pipelineConfirmed) return;
        setControlBusy(true);
        router.post(
            `/admin/settings/ai-integration/seller/${pipelineSeller.business_id}/pipeline-mode`,
            { mode: pipelineModeDraft, confirmed: true },
            {
                preserveScroll: true,
                onSuccess: () => setPipelineConfirmed(false),
                onFinish: () => setControlBusy(false),
            },
        );
    };

    const submitSellerControls = (e) => {
        e.preventDefault();
        if (!pipelineSeller) return;
        setControlBusy(true);
        router.post(
            `/admin/settings/ai-integration/seller/${pipelineSeller.business_id}/controls`,
            { daily_llm_cap: Number(dailyCapDraft) || 0, shadow_generate_replies: Boolean(shadowGenDraft) },
            {
                preserveScroll: true,
                onSuccess: () => setPipelineSeller(null),
                onFinish: () => setControlBusy(false),
            },
        );
    };

    const toggleForceLegacy = () => {
        if (!forceLegacyConfirm) return;
        setForceLegacyBusy(true);
        router.post(
            '/admin/settings/ai-integration/force-legacy',
            { enabled: !forceLegacyAll, confirmed: true },
            {
                preserveScroll: true,
                onSuccess: () => setForceLegacyConfirm(false),
                onFinish: () => setForceLegacyBusy(false),
            },
        );
    };

    const csrf = () => document.querySelector('meta[name="csrf-token"]')?.content || '';

    const save = (e) => {
        e.preventDefault();
        form.post('/admin/settings/ai-integration', {
            preserveScroll: true,
            onSuccess: () => {
                form.setData('gemini_api_key', '');
                form.setData('claude_api_key', '');
            },
        });
    };

    const runKeyTest = async () => {
        if (testBusy) return;
        setTestBusy(true);
        setTestResult(null);
        try {
            const typedKey = form.data.provider === 'claude' ? form.data.claude_api_key : form.data.gemini_api_key;
            const res = await fetch('/admin/settings/ai-integration/test', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    Accept: 'application/json',
                    'X-CSRF-TOKEN': csrf(),
                    'X-Requested-With': 'XMLHttpRequest',
                },
                credentials: 'same-origin',
                body: JSON.stringify({
                    provider: form.data.provider,
                    api_key: typedKey || undefined,
                    model: testModel || form.data.light_model,
                }),
            });
            const json = await res.json().catch(() => ({ ok: false, detail: 'Unexpected response' }));
            setTestResult(json);
        } catch (err) {
            setTestResult({ ok: false, detail: String(err?.message || 'Request failed') });
        } finally {
            setTestBusy(false);
        }
    };

    const runAdminTestMessage = async (e) => {
        e.preventDefault();
        if (simBusy || !simBizId || !simMsg.trim()) return;
        setSimBusy(true);
        setSimResult(null);
        try {
            const res = await fetch('/admin/settings/ai-integration/test-message', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    Accept: 'application/json',
                    'X-CSRF-TOKEN': csrf(),
                    'X-Requested-With': 'XMLHttpRequest',
                },
                credentials: 'same-origin',
                body: JSON.stringify({ business_id: Number(simBizId), message: simMsg }),
            });
            const json = await res.json().catch(() => ({ ok: false, error: 'Failed to run test' }));
            setSimResult(json);
        } catch (err) {
            setSimResult({ ok: false, error: String(err?.message || 'Network error') });
        } finally {
            setSimBusy(false);
        }
    };

    const openSellerEdit = (s) => {
        setEditingSeller(s);
        sellerForm.setData({
            ai_enabled: s.ai_enabled !== false,
            monthly_conversation_limit: Number(s.monthly_conversation_limit || 0),
            monthly_cost_limit_bdt: Number(s.monthly_cost_limit_bdt || 0),
            over_limit_action: s.over_limit_action || 'template',
        });
    };

    const saveSellerLimit = (e) => {
        e.preventDefault();
        if (!editingSeller) return;
        sellerForm.post(`/admin/settings/ai-integration/seller/${editingSeller.business_id}`, {
            preserveScroll: true,
            onSuccess: () => setEditingSeller(null),
        });
    };

    const fmtBdt = (n) => `৳${toLocaleDigits(Number(n || 0).toFixed(2))}`;

    return (
        <div style={{ display: 'flex', flexDirection: 'column', gap: 16 }}>
            {/* Global Emergency Switch: Force Legacy For All Shops (Note 5: crystal-clear AI vs Legacy status) */}
            <div className="card setx-card" style={{ borderColor: forceLegacyAll ? 'var(--bad)' : undefined }}>
                <div style={{ display: 'flex', alignItems: 'center', justifyContent: 'space-between', flexWrap: 'wrap', gap: 10 }}>
                    <div>
                        <div style={{ display: 'flex', alignItems: 'center', gap: 8 }}>
                            <AlertTriangle size={18} style={{ color: forceLegacyAll ? 'var(--bad)' : (form.data.enabled ? 'var(--ok)' : 'var(--warn)') }} aria-hidden="true" />
                            <h3 style={{ margin: 0 }}>{t('AI Mode vs Legacy Mode (Global Switch)')}</h3>
                        </div>
                        <div className="sm mut" style={{ marginTop: 4 }} data-testid="ai-legacy-status-desc">
                            {forceLegacyAll
                                ? t('Legacy Mode is ON for all shops. AI auto-replies are currently disabled globally and every shop uses legacy rule replies.')
                                : form.data.enabled
                                    ? t('AI Mode is ON (Legacy override is OFF). Shops are using AI auto-replies based on their own AI settings.')
                                    : t('Platform AI is currently OFF. Shops are using legacy/template replies until AI is enabled below.')}
                        </div>
                    </div>
                    <span
                        className={`pill ${forceLegacyAll ? 'red' : (form.data.enabled ? 'green' : 'amber')}`}
                        data-testid="ai-legacy-status-pill"
                    >
                        {forceLegacyAll
                            ? t('Legacy Mode ON — AI Disabled Globally')
                            : form.data.enabled
                                ? t('AI Mode ON — Legacy Override OFF')
                                : t('AI Mode OFF — Legacy/Templates Only')}
                    </span>
                </div>
                <div style={{ display: 'flex', flexWrap: 'wrap', alignItems: 'center', gap: 12, marginTop: 12 }}>
                    <label style={{ display: 'inline-flex', alignItems: 'center', gap: 6, fontSize: 13, cursor: 'pointer' }}>
                        <input
                            type="checkbox"
                            checked={forceLegacyConfirm}
                            onChange={(e) => setForceLegacyConfirm(e.target.checked)}
                        />
                        <span>{t('Confirm switching global AI / Legacy mode (audit-logged)')}</span>
                    </label>
                    <button
                        type="button"
                        className={`btn ${forceLegacyAll ? 'pri' : ''}`}
                        disabled={!forceLegacyConfirm || forceLegacyBusy}
                        onClick={toggleForceLegacy}
                    >
                        {forceLegacyAll ? t('Turn OFF Legacy Override (Enable AI Mode)') : t('Turn ON Legacy Mode for All Shops (Disable AI)')}
                    </button>
                </div>
            </div>

            {/* Live Cost & Speed Telemetry Summary */}
            <div className="card setx-card">
                <div style={{ display: 'flex', alignItems: 'center', justifyContent: 'space-between', flexWrap: 'wrap', gap: 10, marginBottom: 12 }}>
                    <div style={{ display: 'flex', alignItems: 'center', gap: 8 }}>
                        <Activity size={18} style={{ color: 'var(--acc)' }} aria-hidden="true" />
                        <h3 style={{ margin: 0 }}>{t('AI Usage, Cost & Speed')}</h3>
                    </div>
                    <span className={`pill ${form.data.enabled ? 'green' : 'red'}`}>
                        {form.data.enabled ? t('Platform AI Active') : t('Platform AI Paused (Templates Only)')}
                    </span>
                </div>
                <div className="grid" style={{ gridTemplateColumns: 'repeat(auto-fit, minmax(150px, 1fr))', gap: 12 }}>
                    <div style={{ padding: 12, borderRadius: 10, border: '1px solid var(--line)' }}>
                        <div className="sm mut">{t('Today Cost')}</div>
                        <div style={{ fontSize: 20, fontWeight: 800, marginTop: 4 }}>{fmtBdt(summary.today_cost_bdt)}</div>
                        <div className="sm mut">{toLocaleDigits(summary.today_calls || 0)} {t('calls')}</div>
                    </div>
                    <div style={{ padding: 12, borderRadius: 10, border: '1px solid var(--line)' }}>
                        <div className="sm mut">{t('This Month Cost')}</div>
                        <div style={{ fontSize: 20, fontWeight: 800, marginTop: 4 }}>{fmtBdt(summary.month_cost_bdt)}</div>
                        <div className="sm mut">{toLocaleDigits(summary.month_calls || 0)} {t('calls')} · {toLocaleDigits(summary.month_tokens || 0)} {t('tokens')}</div>
                    </div>
                    <div style={{ padding: 12, borderRadius: 10, border: '1px solid var(--line)' }}>
                        <div className="sm mut">{t('Avg Response Speed')}</div>
                        <div style={{ fontSize: 20, fontWeight: 800, marginTop: 4 }}>{toLocaleDigits(summary.avg_latency_ms || 0)} ms</div>
                        <div className="sm mut">{fmtBdt(summary.avg_cost_per_conversation_bdt)} / {t('conversation')}</div>
                    </div>
                    <div style={{ padding: 12, borderRadius: 10, border: '1px solid var(--line)' }}>
                        <div className="sm mut">{t('Failures / Fallbacks')}</div>
                        <div style={{ fontSize: 20, fontWeight: 800, marginTop: 4, color: (summary.month_failures || 0) > 0 ? 'var(--bad)' : 'var(--ink)' }}>
                            {toLocaleDigits(summary.month_failures || 0)} / {toLocaleDigits(summary.month_fallbacks || 0)}
                        </div>
                        <div className="sm mut">{t('Fallback keeps replies flowing')}</div>
                    </div>
                </div>

                {brokenTokens.length > 0 && (
                    <div className="sx-alert is-danger" style={{ marginTop: 12 }}>
                        <AlertTriangle size={16} style={{ flexShrink: 0 }} aria-hidden="true" />
                        <div className="sm">
                            <strong>{t('Broken Meta Page Tokens')}:</strong>{' '}
                            {brokenTokens.map((b) => `${b.name}${b.meta_error ? ` (${b.meta_error})` : ''}`).join(', ')}
                        </div>
                    </div>
                )}
            </div>

            {/* Provider, Encrypted API Keys & One-Click Live Test */}
            <form onSubmit={save} className="card setx-card">
                <div style={{ display: 'flex', alignItems: 'center', justifyContent: 'space-between', flexWrap: 'wrap', gap: 10, marginBottom: 14 }}>
                    <div style={{ display: 'flex', alignItems: 'center', gap: 8 }}>
                        <KeyRound size={18} style={{ color: 'var(--acc)' }} aria-hidden="true" />
                        <h3 style={{ margin: 0 }}>{t('Provider, API Keys & Models')}</h3>
                    </div>
                    <label style={{ display: 'inline-flex', alignItems: 'center', gap: 8, fontSize: 13.5, fontWeight: 600, cursor: 'pointer' }}>
                        <input
                            type="checkbox"
                            checked={Boolean(form.data.enabled)}
                            onChange={(e) => form.setData('enabled', e.target.checked)}
                        />
                        <span>{t('Enable Platform AI')}</span>
                    </label>
                </div>

                <div className="grid" style={{ gridTemplateColumns: 'repeat(auto-fit, minmax(240px, 1fr))', gap: 12 }}>
                    <div className="frow">
                        <label className="fl">{t('Primary AI Provider')}</label>
                        <select className="inp" value={form.data.provider} onChange={(e) => form.setData('provider', e.target.value)}>
                            <option value="gemini">Google Gemini (Interactions API)</option>
                            <option value="claude">Anthropic Claude</option>
                        </select>
                    </div>
                    <div className="frow">
                        <label className="fl">
                            {t('Gemini API Key')} {ai.gemini_key_set ? <span className="pill green" style={{ marginLeft: 6 }}>{ai.gemini_key_masked} ({ai.gemini_key_source})</span> : <span className="pill amber" style={{ marginLeft: 6 }}>{t('Not set')}</span>}
                        </label>
                        <input
                            className="inp"
                            type="password"
                            autoComplete="new-password"
                            value={form.data.gemini_api_key}
                            onChange={(e) => form.setData('gemini_api_key', e.target.value)}
                            placeholder={ai.gemini_key_set ? t('Leave blank to keep saved key') : t('Paste Gemini API key')}
                        />
                    </div>
                    <div className="frow">
                        <label className="fl">
                            {t('Claude API Key (Optional)')} {ai.claude_key_set ? <span className="pill green" style={{ marginLeft: 6 }}>{ai.claude_key_masked}</span> : null}
                        </label>
                        <input
                            className="inp"
                            type="password"
                            autoComplete="new-password"
                            value={form.data.claude_api_key}
                            onChange={(e) => form.setData('claude_api_key', e.target.value)}
                            placeholder={ai.claude_key_set ? t('Leave blank to keep saved key') : t('Paste Claude API key')}
                        />
                    </div>
                </div>

                {/* One-Click Live Key Test */}
                <div style={{ display: 'flex', flexWrap: 'wrap', gap: 8, alignItems: 'center', padding: '10px 12px', borderRadius: 10, border: '1px solid var(--line)', marginBottom: 16 }}>
                    <input
                        className="inp"
                        style={{ maxWidth: 260 }}
                        value={testModel}
                        onChange={(e) => setTestModel(e.target.value)}
                        placeholder="gemini-3.5-flash-lite"
                    />
                    <button type="button" className="btn" onClick={runKeyTest} disabled={testBusy}>
                        <Play size={14} aria-hidden="true" />
                        <span>{testBusy ? t('Testing live API...') : t('Test API Key (Live Call)')}</span>
                    </button>
                    {testResult && (
                        <span className={`pill ${testResult.ok ? 'green' : 'red'}`}>
                            {testResult.detail || (testResult.ok ? 'OK' : 'Failed')}
                        </span>
                    )}
                </div>

                {/* Task-Based Models & Fallbacks (Free-Text — any new model name works immediately) */}
                <div style={{ display: 'flex', alignItems: 'center', gap: 8, marginBottom: 8 }}>
                    <Cpu size={16} style={{ color: 'var(--acc)' }} aria-hidden="true" />
                    <strong style={{ fontSize: 14 }}>{t('Task-Based Model Routing & Fallbacks')}</strong>
                </div>
                <p className="sm mut" style={{ marginTop: 0, marginBottom: 12 }}>
                    {t('Type any model name directly — new models work immediately even if not in a preset list. If the primary model fails, the fallback runs automatically; if both fail, Rule Brain template answers so customers never wait.')}
                </p>

                <div className="grid" style={{ gridTemplateColumns: 'repeat(auto-fit, minmax(260px, 1fr))', gap: 12 }}>
                    {[
                        ['heavy_model', 'heavy_fallback', 'Heavy Tasks (Bargaining, Angry, Long)', 'gemini-4-hydrogen', 'gemini-3.5-flash-lite'],
                        ['light_model', 'light_fallback', 'Light Tasks (Greeting, Price, Stock, Delivery)', 'gemini-3.5-flash-lite', ''],
                        ['vision_model', 'vision_fallback', 'Vision Tasks (Product Photo Recognition)', 'gemini-4-hydrogen', 'gemini-3.5-flash-lite'],
                        ['training_model', 'training_fallback', 'Training Tasks (Correction → Draft Rule)', 'gemini-4-hydrogen', 'gemini-3.5-flash-lite'],
                        ['comment_model', 'comment_fallback', 'Comment First Reply', 'gemini-3.5-flash-lite', ''],
                    ].map(([mKey, fKey, label, mPh, fPh]) => (
                        <div key={mKey} style={{ padding: 12, borderRadius: 10, border: '1px solid var(--line)' }}>
                            <div className="fl" style={{ marginBottom: 8 }}>{t(label)}</div>
                            <div className="frow" style={{ marginBottom: 8 }}>
                                <label className="sm mut">{t('Primary Model')}</label>
                                <input className="inp" value={form.data[mKey]} onChange={(e) => form.setData(mKey, e.target.value)} placeholder={mPh} />
                            </div>
                            <div className="frow" style={{ marginBottom: 0 }}>
                                <label className="sm mut">{t('Fallback Model (blank = template)')}</label>
                                <input className="inp" value={form.data[fKey]} onChange={(e) => form.setData(fKey, e.target.value)} placeholder={fPh || t('Template fallback')} />
                            </div>
                        </div>
                    ))}
                </div>

                {/* Parameters & Default Monthly Quotas */}
                <div style={{ display: 'flex', alignItems: 'center', gap: 8, margin: '16px 0 8px' }}>
                    <Sliders size={16} style={{ color: 'var(--acc)' }} aria-hidden="true" />
                    <strong style={{ fontSize: 14 }}>{t('Generation Parameters & Default Monthly Limits')}</strong>
                </div>
                <div className="grid" style={{ gridTemplateColumns: 'repeat(auto-fit, minmax(180px, 1fr))', gap: 12 }}>
                    <div className="frow">
                        <label className="fl">{t('Temperature (0–1.5)')}</label>
                        <input className="inp" type="number" step="0.1" min="0" max="1.5" value={form.data.temperature} onChange={(e) => form.setData('temperature', e.target.value)} />
                        <div className="sm mut" style={{ marginTop: 3 }}>{t('Money & stock rules stay strictly locked')}</div>
                    </div>
                    <div className="frow">
                        <label className="fl">{t('Max Reply Tokens')}</label>
                        <input className="inp" type="number" min="50" max="2000" value={form.data.max_output_tokens} onChange={(e) => form.setData('max_output_tokens', e.target.value)} />
                    </div>
                    <div className="frow">
                        <label className="fl">{t('Default Monthly Conversations (0=∞)')}</label>
                        <input className="inp" type="number" min="0" value={form.data.default_monthly_conversation_limit} onChange={(e) => form.setData('default_monthly_conversation_limit', e.target.value)} />
                    </div>
                    <div className="frow">
                        <label className="fl">{t('Default Monthly Cost Cap (৳, 0=∞)')}</label>
                        <input className="inp" type="number" min="0" step="10" value={form.data.default_monthly_cost_limit_bdt} onChange={(e) => form.setData('default_monthly_cost_limit_bdt', e.target.value)} />
                    </div>
                    <div className="frow">
                        <label className="fl">{t('When Limit Reached')}</label>
                        <select className="inp" value={form.data.default_over_limit_action} onChange={(e) => form.setData('default_over_limit_action', e.target.value)}>
                            <option value="template">{t('Continue with Rule Brain templates')}</option>
                            <option value="off">{t('Stop AI replies for that shop')}</option>
                        </select>
                    </div>
                    <div className="frow">
                        <label className="fl">{t('USD → BDT Rate')}</label>
                        <input className="inp" type="number" min="1" step="0.5" value={form.data.usd_to_bdt} onChange={(e) => form.setData('usd_to_bdt', e.target.value)} />
                    </div>
                </div>

                <div style={{ display: 'flex', justifyContent: 'flex-end', marginTop: 10 }}>
                    <button type="submit" className="btn pri" disabled={form.processing}>
                        <ShieldCheck size={15} aria-hidden="true" />
                        <span>{t('Save AI Integration Settings')}</span>
                    </button>
                </div>
            </form>

            {/* Per-Model Performance Table */}
            <div className="card setx-card">
                <h3 style={{ marginBottom: 10 }}>{t('Model Speed, Reliability & Cost (This Month)')}</h3>
                {byModel.length > 0 ? (
                    <div style={{ overflowX: 'auto' }}>
                        <table className="tbl">
                            <thead>
                                <tr>
                                    <th>{t('Model')}</th>
                                    <th>{t('Provider')}</th>
                                    <th>{t('Calls')}</th>
                                    <th>{t('Failures')}</th>
                                    <th>{t('Avg Speed')}</th>
                                    <th>{t('Tokens')}</th>
                                    <th>{t('Cost (৳)')}</th>
                                </tr>
                            </thead>
                            <tbody>
                                {byModel.map((m) => (
                                    <tr key={`${m.provider}-${m.model}`}>
                                        <td><strong>{m.model}</strong> {m.slow && <span className="pill amber" style={{ marginLeft: 6 }}>{t('Slow')}</span>}</td>
                                        <td>{m.provider}</td>
                                        <td>{toLocaleDigits(m.calls)}</td>
                                        <td style={{ color: m.failures > 0 ? 'var(--bad)' : undefined }}>{toLocaleDigits(m.failures)}</td>
                                        <td>{toLocaleDigits(m.avg_latency_ms)} ms</td>
                                        <td>{toLocaleDigits(m.tokens)}</td>
                                        <td>{fmtBdt(m.cost_bdt)}</td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                ) : (
                    <div className="sm mut">{t('No AI model calls recorded this month yet.')}</div>
                )}
            </div>

            {/* Per-Seller AI Control, Limits & Token Health */}
            <div className="card setx-card">
                <div style={{ display: 'flex', alignItems: 'center', gap: 8, marginBottom: 10 }}>
                    <Users size={18} style={{ color: 'var(--acc)' }} aria-hidden="true" />
                    <h3 style={{ margin: 0 }}>{t('Per-Seller AI Status, Cost & Limits')}</h3>
                </div>
                <div style={{ overflowX: 'auto' }}>
                    <table className="tbl">
                        <thead>
                            <tr>
                                <th>{t('Shop')}</th>
                                <th>{t('AI')}</th>
                                <th>{t('Pipeline Mode')}</th>
                                <th>{t('Today Runs / Daily Cap')}</th>
                                <th>{t('AI Runs / Meter Cost')}</th>
                                <th>{t('Meta Page')}</th>
                                <th>{t('Month Convs / Limit')}</th>
                                <th>{t('Month Cost / Cap')}</th>
                                <th></th>
                            </tr>
                        </thead>
                        <tbody>
                            {sellers.map((s) => (
                                <tr key={s.business_id}>
                                    <td><strong>{s.name}</strong></td>
                                    <td><span className={`pill ${s.ai_enabled ? 'green' : 'red'}`}>{s.ai_enabled ? t('On') : t('Off')}</span></td>
                                    <td>
                                        <span className={`pill ${s.effective_pipeline_mode === 'ai_first' ? 'green' : s.effective_pipeline_mode === 'shadow' ? 'blue' : 'amber'}`}>
                                            {s.effective_pipeline_mode}
                                        </span>
                                        {forceLegacyAll && s.pipeline_mode !== 'legacy' && (
                                            <div className="sm mut">({t('saved')}: {s.pipeline_mode})</div>
                                        )}
                                    </td>
                                    <td>{toLocaleDigits(s.meter_today_runs || 0)} / {s.daily_llm_cap > 0 ? toLocaleDigits(s.daily_llm_cap) : '∞'}</td>
                                    <td>{toLocaleDigits(s.ai_runs_count || 0)} · {fmtBdt(s.meter_month_cost_bdt)}</td>
                                    <td>
                                        {s.meta_status === 'connected' && <span className="pill green">{s.meta_page_name || t('Connected')}</span>}
                                        {s.meta_status === 'error' && <span className="pill red" title={s.meta_error}>{t('Token Broken')}</span>}
                                        {s.meta_status !== 'connected' && s.meta_status !== 'error' && <span className="sm mut">{t('Not connected')}</span>}
                                    </td>
                                    <td>{toLocaleDigits(s.conversations)} / {s.monthly_conversation_limit > 0 ? toLocaleDigits(s.monthly_conversation_limit) : '∞'}</td>
                                    <td>{fmtBdt(s.cost_bdt)} / {s.monthly_cost_limit_bdt > 0 ? fmtBdt(s.monthly_cost_limit_bdt) : '∞'}</td>
                                    <td style={{ display: 'flex', gap: 6 }}>
                                        <button type="button" className="btn" onClick={() => openPipelineModal(s)}>{t('Pipeline & Cap')}</button>
                                        <button type="button" className="btn" onClick={() => openSellerEdit(s)}>{t('Limit')}</button>
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            </div>

            {/* Admin Test Message Sandbox */}
            <form onSubmit={runAdminTestMessage} className="card setx-card">
                <div style={{ display: 'flex', alignItems: 'center', gap: 8, marginBottom: 8 }}>
                    <Bot size={18} style={{ color: 'var(--acc)' }} aria-hidden="true" />
                    <h3 style={{ margin: 0 }}>{t('Admin AI Test Message Sandbox')}</h3>
                </div>
                <p className="sm mut" style={{ marginTop: 0, marginBottom: 12 }}>
                    {t('Send a test customer message against any seller shop to verify Rule Brain, live inventory price, model selection, latency and cost — nothing is sent to Facebook.')}
                </p>
                <div className="sx-sandbox-grid">
                    <div className="frow" style={{ marginBottom: 0 }}>
                        <label className="fl">{t('Seller Shop')}</label>
                        <select className="inp" value={simBizId} onChange={(e) => setSimBizId(e.target.value)}>
                            {sellers.map((s) => (
                                <option key={s.business_id} value={s.business_id}>{s.name}</option>
                            ))}
                        </select>
                    </div>
                    <div className="frow" style={{ marginBottom: 0 }}>
                        <label className="fl">{t('Customer Message')}</label>
                        <input className="inp" value={simMsg} onChange={(e) => setSimMsg(e.target.value)} placeholder={t('Type Bangla, Banglish or English message...')} />
                    </div>
                    <button type="submit" className="btn pri" disabled={simBusy || !simBizId}>
                        <Play size={14} aria-hidden="true" />
                        <span>{simBusy ? t('Running...') : t('Run Test')}</span>
                    </button>
                </div>
                {simResult && (
                    <div style={{ marginTop: 12, padding: 12, borderRadius: 10, border: '1px solid var(--line)' }}>
                        <div style={{ display: 'flex', flexWrap: 'wrap', gap: 8, marginBottom: 6 }}>
                            <span className="pill">{t('Model')}: {simResult.model || 'Template'}</span>
                            {simResult.rule && <span className="pill blue">{t('Rule')}: {simResult.rule}</span>}
                            <span className="pill">{toLocaleDigits(simResult.latency_ms || 0)} ms</span>
                            <span className="pill">{toLocaleDigits(simResult.tokens || 0)} {t('tokens')} · {fmtBdt(simResult.cost_bdt)}</span>
                            {simResult.fallback_used && <span className="pill amber">{t('Fallback used')}</span>}
                            {simResult.needs_human && <span className="pill red">{t('Handed to human')}</span>}
                        </div>
                        <div style={{ fontSize: 14, whiteSpace: 'pre-wrap' }}>
                            {simResult.reply || simResult.error || t('No automatic reply (handed to human)')}
                        </div>
                    </div>
                )}
            </form>

            {/* Recent AI Pipeline & Governance Audit Log */}
            <div className="card setx-card">
                <h3 style={{ marginBottom: 10 }}>{t('AI Governance Audit Log')}</h3>
                {auditLogs.length > 0 ? (
                    <div style={{ overflowX: 'auto' }}>
                        <table className="tbl">
                            <thead>
                                <tr>
                                    <th>{t('When')}</th>
                                    <th>{t('Who')}</th>
                                    <th>{t('Action')}</th>
                                    <th>{t('From')}</th>
                                    <th>{t('To')}</th>
                                </tr>
                            </thead>
                            <tbody>
                                {auditLogs.map((l) => (
                                    <tr key={l.id}>
                                        <td className="sm mut">{l.created_at}</td>
                                        <td><strong>{l.actor_name}</strong></td>
                                        <td><code>{l.action}</code></td>
                                        <td className="sm">{l.from_value || '—'}</td>
                                        <td className="sm">{l.to_value || '—'}</td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                ) : (
                    <div className="sm mut">{t('No AI governance changes logged yet.')}</div>
                )}
            </div>

            {/* Per-Seller Pipeline Mode, Shadow Gen & Daily Cap Modal */}
            {pipelineSeller && (
                <div className="modal-overlay" onClick={() => setPipelineSeller(null)}>
                    <div className="modal" onClick={(e) => e.stopPropagation()} style={{ maxWidth: 480 }}>
                        <h3 style={{ marginBottom: 12 }}>{t('Pipeline & Budget Controls')} — {pipelineSeller.name}</h3>
                        <form onSubmit={submitPipelineMode} style={{ paddingBottom: 14, marginBottom: 14, borderBottom: '1px solid var(--line)' }}>
                            <div className="frow">
                                <label className="fl">{t('AI Pipeline Mode')}</label>
                                <select className="inp" value={pipelineModeDraft} onChange={(e) => setPipelineModeDraft(e.target.value)}>
                                    <option value="legacy">legacy — {t('Existing RuleBrainService only')}</option>
                                    <option value="shadow">shadow — {t('Legacy answers; new pipeline logs shadow runs')}</option>
                                    <option value="ai_first">ai_first — {t('New AI-first pipeline handles replies')}</option>
                                </select>
                            </div>
                            <label style={{ display: 'flex', gap: 8, alignItems: 'center', marginBottom: 10, fontSize: 13, cursor: 'pointer' }}>
                                <input type="checkbox" checked={pipelineConfirmed} onChange={(e) => setPipelineConfirmed(e.target.checked)} />
                                <span>{t('I confirm switching this shop\'s AI pipeline mode (audit-logged)')}</span>
                            </label>
                            <button type="submit" className="btn pri" disabled={!pipelineConfirmed || controlBusy}>
                                {t('Apply Pipeline Mode')}
                            </button>
                        </form>

                        <form onSubmit={submitSellerControls}>
                            <div className="frow">
                                <label className="fl">{t('Daily LLM Run Cap (0 = unlimited)')}</label>
                                <input className="inp" type="number" min="0" value={dailyCapDraft} onChange={(e) => setDailyCapDraft(e.target.value)} />
                            </div>
                            <label style={{ display: 'flex', gap: 8, alignItems: 'center', marginBottom: 12, fontSize: 13.5, fontWeight: 600, cursor: 'pointer' }}>
                                <input type="checkbox" checked={Boolean(shadowGenDraft)} onChange={(e) => setShadowGenDraft(e.target.checked)} />
                                <span>{t('Generate candidate replies in Shadow mode')}</span>
                            </label>
                            <div style={{ display: 'flex', justifyContent: 'flex-end', gap: 8 }}>
                                <button type="button" className="btn" onClick={() => setPipelineSeller(null)}>{t('Close')}</button>
                                <button type="submit" className="btn pri" disabled={controlBusy}>{t('Save Controls')}</button>
                            </div>
                        </form>
                    </div>
                </div>
            )}

            {/* Per-Seller Limit Edit Modal */}
            {editingSeller && (
                <div className="modal-overlay" onClick={() => setEditingSeller(null)}>
                    <div className="modal" onClick={(e) => e.stopPropagation()} style={{ maxWidth: 460 }}>
                        <h3 style={{ marginBottom: 12 }}>{t('AI Limits')} — {editingSeller.name}</h3>
                        <form onSubmit={saveSellerLimit}>
                            <label style={{ display: 'flex', gap: 8, alignItems: 'center', marginBottom: 12, fontSize: 13.5, fontWeight: 600 }}>
                                <input type="checkbox" checked={Boolean(sellerForm.data.ai_enabled)} onChange={(e) => sellerForm.setData('ai_enabled', e.target.checked)} />
                                <span>{t('AI Enabled for this seller')}</span>
                            </label>
                            <div className="frow">
                                <label className="fl">{t('Monthly Conversation Limit (0 = default/unlimited)')}</label>
                                <input className="inp" type="number" min="0" value={sellerForm.data.monthly_conversation_limit} onChange={(e) => sellerForm.setData('monthly_conversation_limit', e.target.value)} />
                            </div>
                            <div className="frow">
                                <label className="fl">{t('Monthly Cost Cap (৳, 0 = default/unlimited)')}</label>
                                <input className="inp" type="number" min="0" step="10" value={sellerForm.data.monthly_cost_limit_bdt} onChange={(e) => sellerForm.setData('monthly_cost_limit_bdt', e.target.value)} />
                            </div>
                            <div className="frow">
                                <label className="fl">{t('Action when limit exceeded')}</label>
                                <select className="inp" value={sellerForm.data.over_limit_action} onChange={(e) => sellerForm.setData('over_limit_action', e.target.value)}>
                                    <option value="template">{t('Fallback to Rule Brain templates')}</option>
                                    <option value="off">{t('Turn AI Off for this shop')}</option>
                                </select>
                            </div>
                            <div style={{ display: 'flex', justifyContent: 'flex-end', gap: 8, marginTop: 14 }}>
                                <button type="button" className="btn" onClick={() => setEditingSeller(null)}>{t('Cancel')}</button>
                                <button type="submit" className="btn pri" disabled={sellerForm.processing}>{t('Save Limit')}</button>
                            </div>
                        </form>
                    </div>
                </div>
            )}
        </div>
    );
}
