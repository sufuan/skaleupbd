import { useMemo, useState } from 'react';
import { router, useForm } from '@inertiajs/react';
import * as TabsPrimitive from '@radix-ui/react-tabs';
import * as DialogPrimitive from '@radix-ui/react-dialog';
import {
    Activity,
    AlertTriangle,
    ArrowUpDown,
    BarChart3,
    Bot,
    CheckCircle2,
    Clock,
    Cpu,
    Eye,
    EyeOff,
    Filter,
    FlaskConical,
    FolderKanban,
    KeyRound,
    Layers,
    Pencil,
    Play,
    Plus,
    Power,
    RefreshCw,
    Search,
    ShieldCheck,
    Sliders,
    Sparkles,
    Star,
    Trash2,
    Users,
    X,
    XCircle,
    Zap,
} from 'lucide-react';
import { t } from '@/lib/i18n';
import { toLocaleDigits } from '@/lib/money';

const HEALTH_META = {
    healthy: { label: 'Healthy', tone: 'green' },
    unknown: { label: 'Not Tested', tone: 'neutral' },
    degraded: { label: 'Degraded', tone: 'amber' },
    rate_limited: { label: 'Rate Limited', tone: 'amber' },
    quota_exhausted: { label: 'Quota Exhausted', tone: 'red' },
    auth_failed: { label: 'Auth Failed', tone: 'red' },
    disabled: { label: 'Disabled', tone: 'neutral' },
};

const POOL_HEALTH_META = {
    healthy: { label: 'Pool Healthy', tone: 'green' },
    partial: { label: 'Pool Partially Degraded', tone: 'amber' },
    degraded: { label: 'Pool Degraded', tone: 'red' },
    exhausted: { label: 'All Keys Quota Exhausted', tone: 'red' },
    no_apis: { label: 'No Active Gemini APIs', tone: 'red' },
    paused: { label: 'Platform AI Paused', tone: 'amber' },
};

const BLANK_API_FORM = {
    id: null,
    display_name: '',
    account_label: '',
    project_identifier: '',
    api_key: '',
    api_protocol: 'interactions_v1beta',
    endpoint_base: 'https://generativelanguage.googleapis.com/v1beta',
    default_model: 'gemini-3.5-flash-lite',
    priority: 1,
    daily_platform_cap: 0,
    monthly_platform_cap: 0,
    enabled: true,
    supports_vision: true,
};

function PillBadge({ tone = 'neutral', children, className = '' }) {
    const styles = {
        green: 'bg-emerald-50 text-emerald-700 border-emerald-200 dark:bg-emerald-950/40 dark:text-emerald-300 dark:border-emerald-800',
        amber: 'bg-amber-50 text-amber-800 border-amber-200 dark:bg-amber-950/40 dark:text-amber-300 dark:border-amber-800',
        red: 'bg-rose-50 text-rose-700 border-rose-200 dark:bg-rose-950/40 dark:text-rose-300 dark:border-rose-800',
        plum: 'bg-purple-50 text-[#411550] border-purple-200 dark:bg-purple-950/40 dark:text-purple-200 dark:border-purple-800',
        neutral: 'bg-slate-100 text-slate-700 border-slate-200 dark:bg-slate-800/70 dark:text-slate-300 dark:border-slate-700',
    }[tone] || 'bg-slate-100 text-slate-700 border-slate-200';

    return (
        <span className={`inline-flex items-center gap-1.5 rounded-full border px-2.5 py-0.5 text-[11.5px] font-semibold leading-tight whitespace-nowrap ${styles} ${className}`}>
            {children}
        </span>
    );
}

function MetricCard({ label, value, sub, icon: Icon, tone = 'default' }) {
    const valColor = {
        green: 'text-emerald-600 dark:text-emerald-400',
        red: 'text-rose-600 dark:text-rose-400',
        amber: 'text-amber-600 dark:text-amber-400',
        plum: 'text-[#411550] dark:text-purple-300',
        default: 'text-[var(--ink)]',
    }[tone] || 'text-[var(--ink)]';

    return (
        <div className="rounded-xl border border-[var(--line)] bg-[var(--card)] p-4 shadow-[0_1px_2px_rgba(0,0,0,0.03)]">
            <div className="flex items-center justify-between gap-2">
                <span className="text-[12px] font-medium text-[var(--mut)]">{label}</span>
                {Icon && <Icon size={15} className="text-[var(--mut)] shrink-0" aria-hidden="true" />}
            </div>
            <div className={`mt-1.5 text-[22px] font-bold tracking-tight tabular-nums ${valColor}`}>
                {value}
            </div>
            {sub && <div className="mt-1 text-[11.5px] text-[var(--mut)] leading-snug">{sub}</div>}
        </div>
    );
}

function SectionCard({ title, subtitle, action, children, className = '' }) {
    return (
        <section className={`rounded-xl border border-[var(--line)] bg-[var(--card)] p-5 shadow-[0_1px_2px_rgba(0,0,0,0.03)] ${className}`}>
            {(title || subtitle || action) && (
                <div className="mb-4 flex flex-wrap items-start justify-between gap-3">
                    <div className="min-w-0">
                        {title && <h3 className="m-0 text-[15px] font-semibold text-[var(--ink)]">{title}</h3>}
                        {subtitle && <p className="mt-0.5 mb-0 text-[12.5px] text-[var(--mut)]">{subtitle}</p>}
                    </div>
                    {action && <div className="flex flex-wrap items-center gap-2 shrink-0">{action}</div>}
                </div>
            )}
            {children}
        </section>
    );
}

function SimpleDailyBarChart({ series }) {
    if (!series || series.length === 0) {
        return (
            <div className="flex h-44 items-center justify-center rounded-lg border border-dashed border-[var(--line)] text-[12.5px] text-[var(--mut)]">
                {t('No recorded requests in this date range.')}
            </div>
        );
    }
    const maxTotal = Math.max(1, ...series.map((d) => Number(d.total || 0)));

    return (
        <div className="space-y-2">
            <div className="flex h-44 items-end gap-2 rounded-lg border border-[var(--line)] bg-[var(--bg)]/50 px-3 pt-4 pb-2 overflow-x-auto">
                {series.map((d) => {
                    const okH = Math.round(((Number(d.success || 0)) / maxTotal) * 124);
                    const failH = Math.round(((Number(d.failed || 0)) / maxTotal) * 124);
                    return (
                        <div key={d.day} className="flex min-w-[34px] flex-1 flex-col items-center gap-1" title={`${d.day}: ${d.success} ok, ${d.failed} failed, avg ${d.avg_latency_ms}ms`}>
                            <span className="text-[10px] font-semibold tabular-nums text-[var(--mut)]">{d.total}</span>
                            <div className="flex w-full max-w-[28px] flex-col justify-end overflow-hidden rounded-t bg-slate-200/40 dark:bg-slate-800/40" style={{ height: 126 }}>
                                {failH > 0 && <div className="w-full bg-rose-500/85" style={{ height: Math.max(2, failH) }} />}
                                {okH > 0 && <div className="w-full bg-[#411550]" style={{ height: Math.max(2, okH) }} />}
                            </div>
                            <span className="text-[10px] text-[var(--mut)] whitespace-nowrap">{String(d.day).slice(5)}</span>
                        </div>
                    );
                })}
            </div>
            <div className="flex items-center gap-4 text-[11.5px] text-[var(--mut)]">
                <span className="inline-flex items-center gap-1.5"><span className="h-2.5 w-2.5 rounded-sm bg-[#411550]" /> {t('Success')}</span>
                <span className="inline-flex items-center gap-1.5"><span className="h-2.5 w-2.5 rounded-sm bg-rose-500" /> {t('Failed')}</span>
            </div>
        </div>
    );
}

/**
 * V2-Only Platform AI Control Center & Dynamic Multi-Gemini API Pool Dashboard.
 * Mounted directly at `/settings?group=platform_ai` (Platform Admin ONLY).
 * ZERO Legacy Mode switches, badges, tabs, or controls anywhere.
 */
export default function PlatformAiIntegration({ platformDynamic = null, aiAnalytics = null, aiPoolData = null }) {
    const ai = platformDynamic?.ai_integration || {};
    const analytics = aiAnalytics || { summary: {}, sellers: [], broken_tokens: [], audit_logs: [] };
    const sellers = Array.isArray(analytics.sellers) ? analytics.sellers : [];
    const brokenTokens = Array.isArray(analytics.broken_tokens) ? analytics.broken_tokens : [];
    const auditLogs = Array.isArray(analytics.audit_logs) ? analytics.audit_logs : [];

    const [activeTab, setActiveTab] = useState('overview');
    const [poolState, setPoolState] = useState(
        aiPoolData || {
            overview: {},
            apis: [],
            project_groups: [],
            analytics: { range: '7d', range_label: 'Last 7 Days', by_api: [], daily_series: [], models: [], tasks: [] },
            recent_failovers: [],
            recent_errors: [],
        },
    );
    const [notice, setNotice] = useState(null);
    const [refreshing, setRefreshing] = useState(false);

    // API Management filters
    const [searchQuery, setSearchQuery] = useState('');
    const [healthFilter, setHealthFilter] = useState('all');
    const [sortBy, setSortBy] = useState('priority');

    // Add / Edit API Dialog state
    const [apiDialogOpen, setApiDialogOpen] = useState(false);
    const [apiForm, setApiForm] = useState(BLANK_API_FORM);
    const [showKey, setShowKey] = useState(false);
    const [modalBusy, setModalBusy] = useState(false);
    const [modalError, setModalError] = useState(null);
    const [modalTestBusy, setModalTestBusy] = useState(false);
    const [modalTestResult, setModalTestResult] = useState(null);

    // Row actions & dialogs
    const [rowBusyId, setRowBusyId] = useState(null);
    const [deleteTarget, setDeleteTarget] = useState(null);
    const [usageDialogOpen, setUsageDialogOpen] = useState(false);
    const [usageLoading, setUsageLoading] = useState(false);
    const [usageData, setUsageData] = useState(null);

    // Analytics filters
    const [anRange, setAnRange] = useState(poolState?.analytics?.range || '7d');
    const [anFrom, setAnFrom] = useState('');
    const [anTo, setAnTo] = useState('');
    const [anApiId, setAnApiId] = useState('');
    const [anModel, setAnModel] = useState('');
    const [anBizId, setAnBizId] = useState('');
    const [anTask, setAnTask] = useState('');

    // Testing & Logs state
    const [quickTestApiId, setQuickTestApiId] = useState('');
    const [quickTestModel, setQuickTestModel] = useState('');
    const [quickTestBusy, setQuickTestBusy] = useState(false);
    const [quickTestRes, setQuickTestRes] = useState(null);
    const [poolTestBusy, setPoolTestBusy] = useState(false);
    const [poolTestRes, setPoolTestRes] = useState(null);
    const [simBizId, setSimBizId] = useState(sellers[0]?.business_id ? String(sellers[0].business_id) : '');
    const [simChannel, setSimChannel] = useState('tiktok');
    const [simMsg, setSimMsg] = useState('ভাই এইটার দাম কত? ডেলিভারি চার্জ কত?');
    const [simBusy, setSimBusy] = useState(false);
    const [simResult, setSimResult] = useState(null);

    // Model Routing & Platform Parameters form
    const routingForm = useForm({
        enabled: ai.enabled !== false,
        provider: 'gemini',
        rotation_policy: ai.rotation_policy || poolState?.overview?.rotation_policy || 'priority_failover',
        heavy_model: ai.heavy_model || 'gemini-3.5-flash-lite',
        heavy_fallback: ai.heavy_fallback ?? 'gemini-2.5-flash',
        light_model: ai.light_model || 'gemini-3.5-flash-lite',
        light_fallback: ai.light_fallback ?? 'gemini-2.5-flash',
        vision_model: ai.vision_model || 'gemini-3.5-flash-lite',
        vision_fallback: ai.vision_fallback ?? 'gemini-2.5-flash',
        training_model: ai.training_model || 'gemini-3.5-flash-lite',
        training_fallback: ai.training_fallback ?? 'gemini-2.5-flash',
        comment_model: ai.comment_model || 'gemini-3.5-flash-lite',
        comment_fallback: ai.comment_fallback ?? '',
        embedding_model: ai.embedding_model || 'gemini-embedding-001',
        temperature: ai.temperature ?? 0.4,
        max_output_tokens: ai.max_output_tokens ?? 300,
        default_monthly_conversation_limit: ai.default_monthly_conversation_limit ?? 0,
        default_monthly_cost_limit_bdt: ai.default_monthly_cost_limit_bdt ?? 0,
        default_over_limit_action: ai.default_over_limit_action || 'template',
        usd_to_bdt: ai.usd_to_bdt ?? 122,
    });

    // Per-Seller Limit Edit Dialog
    const [editingSeller, setEditingSeller] = useState(null);
    const [sellerBusy, setSellerBusy] = useState(false);
    const [sellerDraft, setSellerDraft] = useState({
        ai_enabled: true,
        daily_llm_cap: 0,
        monthly_conversation_limit: 0,
        monthly_cost_limit_bdt: 0,
        over_limit_action: 'template',
    });

    const overview = poolState?.overview || {};
    const apis = Array.isArray(poolState?.apis) ? poolState.apis : [];
    const projectGroups = Array.isArray(poolState?.project_groups) ? poolState.project_groups : [];
    const poolAnalytics = poolState?.analytics || { by_api: [], daily_series: [], models: [], tasks: [] };
    const recentFailovers = Array.isArray(poolState?.recent_failovers) ? poolState.recent_failovers : [];
    const recentErrors = Array.isArray(poolState?.recent_errors) ? poolState.recent_errors : [];

    const csrf = () => document.querySelector('meta[name="csrf-token"]')?.content || '';
    const fmtBdt = (n) => `৳${toLocaleDigits(Number(n || 0).toFixed(2))}`;
    const fmtNum = (n) => toLocaleDigits(Number(n || 0).toLocaleString('en-IN'));

    const flash = (type, text) => {
        setNotice({ type, text });
    };

    const apiJson = async (url, { method = 'GET', body = null } = {}) => {
        const res = await fetch(url, {
            method,
            headers: {
                Accept: 'application/json',
                ...(body ? { 'Content-Type': 'application/json' } : {}),
                'X-CSRF-TOKEN': csrf(),
                'X-Requested-With': 'XMLHttpRequest',
            },
            credentials: 'same-origin',
            ...(body ? { body: JSON.stringify(body) } : {}),
        });
        const json = await res.json().catch(() => ({ ok: false, message: 'Unexpected server response' }));
        return { status: res.status, ok: res.ok, json };
    };

    const refreshPool = async (customFilters = null) => {
        setRefreshing(true);
        try {
            const f = customFilters || {
                range: anRange,
                from: anFrom,
                to: anTo,
                api_id: anApiId,
                model: anModel,
                business_id: anBizId,
                task_type: anTask,
            };
            const qs = new URLSearchParams();
            Object.entries(f).forEach(([k, v]) => {
                if (v !== undefined && v !== null && String(v).trim() !== '') qs.set(k, String(v));
            });
            const { ok, json } = await apiJson(`/admin/settings/ai-integration/pool?${qs.toString()}`);
            if (ok && json.data) {
                setPoolState(json.data);
            }
        } finally {
            setRefreshing(false);
        }
    };

    // Filtered & sorted API table
    const filteredApis = useMemo(() => {
        const q = searchQuery.trim().toLowerCase();
        const list = apis.filter((item) => {
            if (healthFilter !== 'all' && item.health_status !== healthFilter) return false;
            if (!q) return true;
            return (
                String(item.display_name || '').toLowerCase().includes(q)
                || String(item.account_label || '').toLowerCase().includes(q)
                || String(item.project_identifier || '').toLowerCase().includes(q)
                || String(item.default_model || '').toLowerCase().includes(q)
                || String(item.masked_key || '').toLowerCase().includes(q)
            );
        });
        return [...list].sort((a, b) => {
            if (sortBy === 'usage') return (b.today_calls || 0) - (a.today_calls || 0);
            if (sortBy === 'last_used') return (b.last_used_ts || 0) - (a.last_used_ts || 0);
            return (a.priority || 999) - (b.priority || 999) || a.id - b.id;
        });
    }, [apis, searchQuery, healthFilter, sortBy]);

    // Open Add Modal
    const openAddApiModal = () => {
        const nextNum = apis.length + 1;
        const maxPriority = apis.reduce((m, a) => Math.max(m, Number(a.priority || 0)), 0);
        setApiForm({
            ...BLANK_API_FORM,
            display_name: `Gemini API ${String(nextNum).padStart(2, '0')}`,
            default_model: routingForm.data.light_model || 'gemini-3.5-flash-lite',
            priority: maxPriority + 1,
        });
        setShowKey(false);
        setModalError(null);
        setModalTestResult(null);
        setApiDialogOpen(true);
    };

    // Open Edit Modal
    const openEditApiModal = (item) => {
        setApiForm({
            id: item.id,
            display_name: item.display_name || '',
            account_label: item.account_label || '',
            project_identifier: item.project_identifier || '',
            api_key: '',
            api_protocol: item.api_protocol || 'interactions_v1beta',
            endpoint_base: item.endpoint_base || 'https://generativelanguage.googleapis.com/v1beta',
            default_model: item.default_model || 'gemini-3.5-flash-lite',
            priority: Number(item.priority || 1),
            daily_platform_cap: Number(item.daily_platform_cap || 0),
            monthly_platform_cap: Number(item.monthly_platform_cap || 0),
            enabled: Boolean(item.enabled),
            supports_vision: item.supports_vision !== false,
        });
        setShowKey(false);
        setModalError(null);
        setModalTestResult(null);
        setApiDialogOpen(true);
    };

    // Test API inside Add/Edit dialog BEFORE saving
    const runModalApiTest = async () => {
        if (modalTestBusy) return;
        setModalTestBusy(true);
        setModalTestResult(null);
        setModalError(null);
        try {
            const { json } = await apiJson('/admin/settings/ai-integration/pool/test-raw', {
                method: 'POST',
                body: {
                    api_key: apiForm.api_key || undefined,
                    api_config_id: apiForm.id || undefined,
                    model: apiForm.default_model,
                    api_protocol: apiForm.api_protocol,
                    endpoint_base: apiForm.endpoint_base || undefined,
                },
            });
            setModalTestResult(json.result || { ok: Boolean(json.ok), detail: json.detail || json.message || 'Test finished' });
        } catch (err) {
            setModalTestResult({ ok: false, detail: String(err?.message || 'Test request failed') });
        } finally {
            setModalTestBusy(false);
        }
    };

    // Save Add / Edit API
    const submitApiForm = async (e) => {
        e.preventDefault();
        if (modalBusy) return;
        setModalError(null);

        if (!apiForm.display_name.trim()) {
            setModalError(t('API Display Name is required.'));
            return;
        }
        if (!apiForm.id && !apiForm.api_key.trim()) {
            setModalError(t('Gemini API Key is required for a new configuration.'));
            return;
        }

        setModalBusy(true);
        try {
            const isEdit = Boolean(apiForm.id);
            const payload = {
                display_name: apiForm.display_name.trim(),
                account_label: apiForm.account_label.trim() || null,
                project_identifier: apiForm.project_identifier.trim() || null,
                api_protocol: apiForm.api_protocol,
                endpoint_base: apiForm.endpoint_base.trim() || null,
                default_model: apiForm.default_model.trim(),
                priority: Number(apiForm.priority) || 1,
                daily_platform_cap: Math.max(0, Number(apiForm.daily_platform_cap) || 0),
                monthly_platform_cap: Math.max(0, Number(apiForm.monthly_platform_cap) || 0),
                enabled: Boolean(apiForm.enabled),
                supports_vision: Boolean(apiForm.supports_vision),
                ...(apiForm.api_key.trim() ? { api_key: apiForm.api_key.trim() } : {}),
            };
            const url = isEdit ? `/admin/settings/ai-integration/pool/${apiForm.id}` : '/admin/settings/ai-integration/pool';
            const { ok, json } = await apiJson(url, { method: isEdit ? 'PUT' : 'POST', body: payload });
            if (!ok || !json.ok) {
                const firstErr = json?.errors ? Object.values(json.errors).flat()[0] : (json?.message || t('Failed to save API configuration.'));
                setModalError(String(firstErr));
                return;
            }
            if (json.data) setPoolState(json.data);
            setApiDialogOpen(false);
            flash('success', json.message || (isEdit ? t('API configuration updated.') : t('Gemini API added to pool.')));
        } finally {
            setModalBusy(false);
        }
    };

    const runSingleRowTest = async (item) => {
        if (rowBusyId) return;
        setRowBusyId(item.id);
        try {
            const { ok, json } = await apiJson(`/admin/settings/ai-integration/pool/${item.id}/test`, { method: 'POST', body: {} });
            if (json.data) setPoolState(json.data);
            const r = json.result || {};
            flash(ok && r.ok ? 'success' : 'error', `${item.display_name}: ${r.detail || (ok ? 'OK' : 'Test failed')}`);
        } finally {
            setRowBusyId(null);
        }
    };

    const toggleRowEnabled = async (item) => {
        if (rowBusyId) return;
        setRowBusyId(item.id);
        try {
            const { ok, json } = await apiJson(`/admin/settings/ai-integration/pool/${item.id}/toggle`, { method: 'POST', body: {} });
            if (ok && json.data) {
                setPoolState(json.data);
                flash('success', `${item.display_name}: ${json.message}`);
            } else {
                flash('error', json.message || t('Could not update API status.'));
            }
        } finally {
            setRowBusyId(null);
        }
    };

    const promotePrimary = async (item) => {
        if (rowBusyId) return;
        setRowBusyId(item.id);
        try {
            const { ok, json } = await apiJson(`/admin/settings/ai-integration/pool/${item.id}/primary`, { method: 'POST', body: {} });
            if (ok && json.data) {
                setPoolState(json.data);
                flash('success', json.message || t('Primary API updated.'));
            } else {
                flash('error', json.message || t('Could not change priority.'));
            }
        } finally {
            setRowBusyId(null);
        }
    };

    const confirmDeleteApi = async () => {
        if (!deleteTarget || rowBusyId) return;
        setRowBusyId(deleteTarget.id);
        try {
            const { ok, json } = await apiJson(`/admin/settings/ai-integration/pool/${deleteTarget.id}`, { method: 'DELETE' });
            if (ok && json.data) {
                setPoolState(json.data);
                setDeleteTarget(null);
                flash('success', json.message || t('API deleted (historical usage preserved).'));
            } else {
                flash('error', json.message || t('Could not delete API configuration.'));
            }
        } finally {
            setRowBusyId(null);
        }
    };

    const openUsageModal = async (item) => {
        setUsageDialogOpen(true);
        setUsageLoading(true);
        setUsageData(null);
        try {
            const { ok, json } = await apiJson(`/admin/settings/ai-integration/pool/${item.id}/usage`);
            if (ok && json.data) setUsageData(json.data);
        } finally {
            setUsageLoading(false);
        }
    };

    const updateRotationPolicy = async (nextPolicy) => {
        routingForm.setData('rotation_policy', nextPolicy);
        const { ok } = await apiJson('/admin/settings/ai-integration', {
            method: 'POST',
            body: { rotation_policy: nextPolicy },
        });
        if (ok) {
            await refreshPool();
            flash('success', t('Rotation policy updated.'));
        }
    };

    const togglePlatformAiEnabled = async () => {
        const nextVal = !routingForm.data.enabled;
        routingForm.setData('enabled', nextVal);
        const { ok } = await apiJson('/admin/settings/ai-integration', {
            method: 'POST',
            body: { enabled: nextVal },
        });
        if (ok) {
            await refreshPool();
            flash('success', nextVal ? t('Platform V2 AI enabled.') : t('Platform V2 AI paused.'));
        }
    };

    const saveRoutingSettings = (e) => {
        e.preventDefault();
        routingForm.post('/admin/settings/ai-integration', {
            preserveScroll: true,
            onSuccess: () => {
                refreshPool();
                flash('success', t('V2 Model Routing & platform parameters saved.'));
            },
        });
    };

    const runQuickSingleTest = async (e) => {
        e.preventDefault();
        const targetId = Number(quickTestApiId || apis[0]?.id || 0);
        if (!targetId || quickTestBusy) return;
        setQuickTestBusy(true);
        setQuickTestRes(null);
        try {
            const { json } = await apiJson(`/admin/settings/ai-integration/pool/${targetId}/test`, {
                method: 'POST',
                body: quickTestModel.trim() ? { model: quickTestModel.trim() } : {},
            });
            if (json.data) setPoolState(json.data);
            setQuickTestRes(json.result || { ok: Boolean(json.ok), detail: json.detail || 'Test completed' });
        } finally {
            setQuickTestBusy(false);
        }
    };

    const runFullPoolTest = async () => {
        if (poolTestBusy) return;
        setPoolTestBusy(true);
        setPoolTestRes(null);
        try {
            const { json } = await apiJson('/admin/settings/ai-integration/pool/test-pool', {
                method: 'POST',
                body: { include_live_probe: true },
            });
            if (json.data) setPoolState(json.data);
            setPoolTestRes(json.result || { ok: Boolean(json.ok), steps: [] });
        } finally {
            setPoolTestBusy(false);
        }
    };

    const runSandboxMessage = async (e) => {
        e.preventDefault();
        if (simBusy || !simBizId || !simMsg.trim()) return;
        setSimBusy(true);
        setSimResult(null);
        try {
            const { json } = await apiJson('/admin/settings/ai-integration/test-message', {
                method: 'POST',
                body: { business_id: Number(simBizId), channel: simChannel, message: simMsg },
            });
            setSimResult(json);
        } finally {
            setSimBusy(false);
        }
    };

    const openSellerEdit = (s) => {
        setEditingSeller(s);
        setSellerDraft({
            ai_enabled: s.ai_enabled !== false,
            daily_llm_cap: Number(s.daily_llm_cap || 0),
            monthly_conversation_limit: Number(s.monthly_conversation_limit || 0),
            monthly_cost_limit_bdt: Number(s.monthly_cost_limit_bdt || 0),
            over_limit_action: s.over_limit_action || 'template',
        });
    };

    const saveSellerLimits = async (e) => {
        e.preventDefault();
        if (!editingSeller || sellerBusy) return;
        setSellerBusy(true);
        try {
            const r1 = await apiJson(`/admin/settings/ai-integration/seller/${editingSeller.business_id}`, {
                method: 'POST',
                body: {
                    ai_enabled: Boolean(sellerDraft.ai_enabled),
                    monthly_conversation_limit: Number(sellerDraft.monthly_conversation_limit) || 0,
                    monthly_cost_limit_bdt: Number(sellerDraft.monthly_cost_limit_bdt) || 0,
                    over_limit_action: sellerDraft.over_limit_action,
                },
            });
            const r2 = await apiJson(`/admin/settings/ai-integration/seller/${editingSeller.business_id}/controls`, {
                method: 'POST',
                body: { daily_llm_cap: Number(sellerDraft.daily_llm_cap) || 0 },
            });
            if (r1.ok && r2.ok) {
                setEditingSeller(null);
                router.reload({ only: ['aiAnalytics', 'aiPoolData'], preserveScroll: true });
                flash('success', t('Seller AI limits updated.'));
            } else {
                flash('error', t('Failed to update seller AI limits.'));
            }
        } finally {
            setSellerBusy(false);
        }
    };

    const poolHealthBadge = POOL_HEALTH_META[overview.pool_health] || POOL_HEALTH_META.healthy;

    return (
        <div className="space-y-5" data-testid="platform-ai-control-center">
            {/* Main Control Center Header — Strictly V2-Only */}
            <div className="rounded-xl border border-[var(--line)] bg-[var(--card)] p-5 shadow-[0_1px_2px_rgba(0,0,0,0.03)]">
                <div className="flex flex-wrap items-start justify-between gap-4">
                    <div className="min-w-0">
                        <div className="flex flex-wrap items-center gap-2.5">
                            <div className="flex h-9 w-9 items-center justify-center rounded-lg bg-[#411550] text-white shrink-0">
                                <Sparkles size={18} aria-hidden="true" />
                            </div>
                            <div>
                                <h2 className="m-0 text-[18px] font-bold tracking-tight text-[var(--ink)]">
                                    {t('Platform AI Control Center')}
                                </h2>
                                <p className="m-0 text-[12.5px] text-[var(--mut)]">
                                    {t('Centralized V2 AI pipeline and Gemini infrastructure management.')}
                                </p>
                            </div>
                        </div>
                        <div className="mt-3 flex flex-wrap items-center gap-2">
                            <PillBadge tone={routingForm.data.enabled ? 'green' : 'amber'}>
                                <CheckCircle2 size={12} aria-hidden="true" />
                                {routingForm.data.enabled ? t('V2 AI Pipeline Active') : t('Platform AI Paused')}
                            </PillBadge>
                            <PillBadge tone={poolHealthBadge.tone}>
                                <Activity size={12} aria-hidden="true" />
                                {t(poolHealthBadge.label)}
                            </PillBadge>
                            <PillBadge tone="plum">
                                <KeyRound size={12} aria-hidden="true" />
                                {fmtNum(overview.active_apis || 0)} / {fmtNum(overview.total_apis || 0)} {t('Active Gemini APIs')}
                            </PillBadge>
                            <PillBadge tone="neutral">
                                <Layers size={12} aria-hidden="true" />
                                {overview.rotation_policy === 'round_robin' ? t('Round-Robin Rotation') : t('Priority Failover')}
                            </PillBadge>
                        </div>
                    </div>

                    <div className="flex flex-wrap items-center gap-2">
                        <button
                            type="button"
                            onClick={togglePlatformAiEnabled}
                            className="inline-flex items-center gap-1.5 rounded-lg border border-[var(--line)] bg-[var(--bg)] px-3 py-2 text-[12.5px] font-semibold text-[var(--ink)] hover:opacity-90"
                        >
                            <Power size={14} aria-hidden="true" />
                            {routingForm.data.enabled ? t('Pause Platform AI') : t('Enable Platform AI')}
                        </button>
                        <button
                            type="button"
                            onClick={() => refreshPool()}
                            disabled={refreshing}
                            className="inline-flex items-center gap-1.5 rounded-lg border border-[var(--line)] bg-[var(--bg)] px-3 py-2 text-[12.5px] font-semibold text-[var(--ink)] hover:opacity-90 disabled:opacity-50"
                        >
                            <RefreshCw size={14} className={refreshing ? 'animate-spin' : ''} aria-hidden="true" />
                            {t('Refresh')}
                        </button>
                        <button
                            type="button"
                            onClick={openAddApiModal}
                            className="inline-flex items-center gap-1.5 rounded-lg bg-[#411550] px-3.5 py-2 text-[12.5px] font-semibold text-white hover:opacity-95"
                        >
                            <Plus size={15} aria-hidden="true" />
                            {t('Add New Gemini API')}
                        </button>
                    </div>
                </div>

                {notice && (
                    <div
                        className={`mt-4 flex items-center justify-between gap-2 rounded-lg border px-3.5 py-2.5 text-[12.5px] font-medium ${
                            notice.type === 'success'
                                ? 'border-emerald-200 bg-emerald-50 text-emerald-800 dark:border-emerald-800 dark:bg-emerald-950/40 dark:text-emerald-200'
                                : 'border-rose-200 bg-rose-50 text-rose-800 dark:border-rose-800 dark:bg-rose-950/40 dark:text-rose-200'
                        }`}
                    >
                        <span>{notice.text}</span>
                        <button type="button" onClick={() => setNotice(null)} className="opacity-70 hover:opacity-100" aria-label={t('Dismiss')}>
                            <X size={14} />
                        </button>
                    </div>
                )}
            </div>

            {/* 5 Main Navigation Tabs (Radix UI Tabs) */}
            <TabsPrimitive.Root value={activeTab} onValueChange={setActiveTab}>
                <TabsPrimitive.List
                    className="flex flex-wrap gap-1 rounded-xl border border-[var(--line)] bg-[var(--card)] p-1.5"
                    aria-label={t('Platform AI sections')}
                >
                    {[
                        { id: 'overview', label: t('Overview'), icon: Activity },
                        { id: 'pool', label: t('API Management'), icon: KeyRound, count: apis.length },
                        { id: 'routing', label: t('Model Routing'), icon: Cpu },
                        { id: 'analytics', label: t('Analytics'), icon: BarChart3 },
                        { id: 'testing', label: t('Testing & Logs'), icon: FlaskConical },
                    ].map(({ id, label, icon: Icon, count }) => (
                        <TabsPrimitive.Trigger
                            key={id}
                            value={id}
                            className={`inline-flex items-center gap-2 rounded-lg px-3.5 py-2 text-[13px] font-semibold transition-colors ${
                                activeTab === id
                                    ? 'bg-[#411550] text-white shadow-sm'
                                    : 'text-[var(--mut)] hover:bg-[var(--bg)] hover:text-[var(--ink)]'
                            }`}
                        >
                            <Icon size={14} aria-hidden="true" />
                            <span>{label}</span>
                            {typeof count === 'number' && (
                                <span className={`rounded-full px-1.5 py-0.5 text-[10.5px] tabular-nums ${activeTab === id ? 'bg-white/20 text-white' : 'bg-[var(--bg)] text-[var(--mut)]'}`}>
                                    {count}
                                </span>
                            )}
                        </TabsPrimitive.Trigger>
                    ))}
                </TabsPrimitive.List>

                {/* ==================== TAB 1: OVERVIEW ==================== */}
                <TabsPrimitive.Content value="overview" className="mt-4 space-y-5 outline-none">
                    <div className="grid grid-cols-2 gap-3 md:grid-cols-4">
                        <MetricCard
                            label={t('Configured Gemini APIs')}
                            value={fmtNum(overview.total_apis || 0)}
                            sub={`${fmtNum(overview.active_apis || 0)} active · ${fmtNum(overview.disabled_apis || 0)} disabled`}
                            icon={KeyRound}
                            tone="plum"
                        />
                        <MetricCard
                            label={t('Healthy / Quota Exhausted')}
                            value={`${fmtNum(overview.healthy_apis || 0)} / ${fmtNum(overview.quota_exhausted_apis || 0)}`}
                            sub={overview.degraded_apis > 0 ? `${fmtNum(overview.degraded_apis)} degraded/auth failed` : t('Automatic failover armed')}
                            icon={ShieldCheck}
                            tone={(overview.quota_exhausted_apis || 0) > 0 ? 'amber' : 'green'}
                        />
                        <MetricCard
                            label={t("Today's Requests")}
                            value={fmtNum(overview.today_requests || 0)}
                            sub={`${fmtNum(overview.today_success || 0)} ok · ${fmtNum(overview.today_failed || 0)} failed`}
                            icon={Activity}
                        />
                        <MetricCard
                            label={t('Automatic Failovers (Today)')}
                            value={fmtNum(overview.today_failovers || 0)}
                            sub={`${fmtNum(overview.today_avg_latency_ms || 0)} ms avg · ${fmtBdt(overview.today_cost_bdt)}`}
                            icon={Zap}
                            tone={(overview.today_failovers || 0) > 0 ? 'amber' : 'default'}
                        />
                    </div>

                    {brokenTokens.length > 0 && (
                        <div className="flex items-start gap-2.5 rounded-xl border border-rose-200 bg-rose-50 p-3.5 text-[12.5px] text-rose-800 dark:border-rose-800 dark:bg-rose-950/40 dark:text-rose-200">
                            <AlertTriangle size={16} className="mt-0.5 shrink-0" aria-hidden="true" />
                            <div>
                                <strong>{t('Channel Token Attention Required')}:</strong>{' '}
                                {brokenTokens.map((b) => `${b.name}${b.meta_error ? ` (${b.meta_error})` : ''}`).join(', ')}
                            </div>
                        </div>
                    )}

                    {/* Google Project Quota Groups */}
                    <SectionCard
                        title={t('Google Project Quota Visibility')}
                        subtitle={t('Google Gemini quotas apply per Google project. Keys sharing the same Project Identifier are grouped together so quota capacity is never double-counted.')}
                        action={
                            <button type="button" onClick={() => setActiveTab('pool')} className="text-[12.5px] font-semibold text-[#411550] hover:underline">
                                {t('Manage API Pool →')}
                            </button>
                        }
                    >
                        {projectGroups.length === 0 ? (
                            <div className="rounded-lg border border-dashed border-[var(--line)] p-6 text-center text-[13px] text-[var(--mut)]">
                                {t('No Gemini API accounts configured yet. Click "+ Add New Gemini API" above to add your first key.')}
                            </div>
                        ) : (
                            <div className="grid gap-3 md:grid-cols-2 lg:grid-cols-3">
                                {projectGroups.map((pg, idx) => (
                                    <div key={idx} className="rounded-lg border border-[var(--line)] bg-[var(--bg)]/40 p-3.5">
                                        <div className="flex items-start justify-between gap-2">
                                            <div className="min-w-0">
                                                <div className="flex items-center gap-1.5 text-[13px] font-semibold text-[var(--ink)] truncate">
                                                    <FolderKanban size={14} className="shrink-0 text-[var(--mut)]" />
                                                    <span className="truncate">{pg.project_identifier}</span>
                                                </div>
                                                <div className="mt-0.5 text-[11.5px] text-[var(--mut)] truncate">
                                                    {pg.api_names.join(', ')}
                                                </div>
                                            </div>
                                            <PillBadge tone={pg.has_active_quota_block ? 'red' : (pg.is_shared_project ? 'amber' : 'green')}>
                                                {pg.has_active_quota_block ? t('Quota Block') : (pg.is_shared_project ? `${pg.api_count} Keys Shared` : t('Independent'))}
                                            </PillBadge>
                                        </div>
                                        <div className="mt-3 flex items-center justify-between border-t border-[var(--line)] pt-2 text-[11.5px] text-[var(--mut)] tabular-nums">
                                            <span>Today: <strong className="text-[var(--ink)]">{fmtNum(pg.today_calls)}</strong></span>
                                            <span>Month: <strong className="text-[var(--ink)]">{fmtNum(pg.month_calls)}</strong></span>
                                            <span>429s: <strong className={pg.quota_exhausted_events > 0 ? 'text-rose-600' : 'text-[var(--ink)]'}>{fmtNum(pg.quota_exhausted_events)}</strong></span>
                                        </div>
                                    </div>
                                ))}
                            </div>
                        )}
                    </SectionCard>

                    {/* Recent Failovers & Recent Provider Errors */}
                    <div className="grid gap-4 lg:grid-cols-2">
                        <SectionCard title={t('Recent Automatic Failovers')} subtitle={t('Recorded provider rotation events across the Gemini API pool.')}>
                            {recentFailovers.length === 0 ? (
                                <p className="m-0 py-4 text-center text-[12.5px] text-[var(--mut)]">{t('No failover events recorded yet.')}</p>
                            ) : (
                                <div className="space-y-2 max-h-72 overflow-y-auto pr-1">
                                    {recentFailovers.slice(0, 8).map((ev) => (
                                        <div key={ev.id} className="rounded-lg border border-[var(--line)] p-2.5 text-[12px]">
                                            <div className="flex items-center justify-between gap-2">
                                                <span className="font-semibold text-[var(--ink)]">
                                                    {ev.from_api} → {ev.to_api}
                                                </span>
                                                <div className="flex items-center gap-1.5">
                                                    {ev.is_test && <PillBadge tone="neutral">Test</PillBadge>}
                                                    <PillBadge tone={ev.succeeded ? 'green' : 'red'}>{ev.succeeded ? 'Recovered' : 'Failed'}</PillBadge>
                                                </div>
                                            </div>
                                            <div className="mt-1 flex flex-wrap items-center gap-2 text-[11px] text-[var(--mut)]">
                                                <span>{ev.trigger_error_type}{ev.http_status ? ` (HTTP ${ev.http_status})` : ''}</span>
                                                <span>·</span>
                                                <span>{ev.task_type}</span>
                                                <span>·</span>
                                                <span>{ev.at}</span>
                                            </div>
                                        </div>
                                    ))}
                                </div>
                            )}
                        </SectionCard>

                        <SectionCard title={t('Recent Provider Errors')} subtitle={t('Latest failed LLM / embedding / vision calls recorded in ai_usage_logs.')}>
                            {recentErrors.length === 0 ? (
                                <p className="m-0 py-4 text-center text-[12.5px] text-[var(--mut)]">{t('No provider errors in the selected window.')}</p>
                            ) : (
                                <div className="space-y-2 max-h-72 overflow-y-auto pr-1">
                                    {recentErrors.slice(0, 8).map((er) => (
                                        <div key={er.id} className="rounded-lg border border-[var(--line)] p-2.5 text-[12px]">
                                            <div className="flex items-center justify-between gap-2">
                                                <span className="font-semibold text-[var(--ink)] truncate">{er.api_name} · {er.model}</span>
                                                <PillBadge tone="red">{er.error_type || 'failed'}</PillBadge>
                                            </div>
                                            <div className="mt-1 text-[11px] text-[var(--mut)] truncate">
                                                {er.error_reason || 'Provider error'} · {er.task_type} · {er.seller} · {er.at}
                                            </div>
                                        </div>
                                    ))}
                                </div>
                            )}
                        </SectionCard>
                    </div>
                </TabsPrimitive.Content>

                {/* ==================== TAB 2: API MANAGEMENT ==================== */}
                <TabsPrimitive.Content value="pool" className="mt-4 space-y-4 outline-none">
                    <SectionCard
                        title={t('Gemini API Pool')}
                        subtitle={t('Manage multiple Google Gemini API accounts and automatically rotate between available configurations. Supports unlimited database-backed accounts.')}
                        action={
                            <div className="flex flex-wrap items-center gap-2">
                                <select
                                    value={routingForm.data.rotation_policy}
                                    onChange={(e) => updateRotationPolicy(e.target.value)}
                                    className="rounded-lg border border-[var(--line)] bg-[var(--bg)] px-2.5 py-1.5 text-[12.5px] font-medium text-[var(--ink)]"
                                    aria-label={t('Rotation Policy')}
                                >
                                    <option value="priority_failover">{t('Policy: Priority Failover (Default)')}</option>
                                    <option value="round_robin">{t('Policy: Round-Robin (Healthy Pool)')}</option>
                                </select>
                                <button
                                    type="button"
                                    onClick={openAddApiModal}
                                    className="inline-flex items-center gap-1.5 rounded-lg bg-[#411550] px-3.5 py-1.5 text-[12.5px] font-semibold text-white hover:opacity-95"
                                >
                                    <Plus size={14} aria-hidden="true" />
                                    {t('Add New Gemini API')}
                                </button>
                            </div>
                        }
                    >
                        {/* Search, Health Filter & Sort */}
                        <div className="mb-4 flex flex-wrap items-center gap-2.5">
                            <div className="relative flex-1 min-w-[200px]">
                                <Search size={14} className="pointer-events-none absolute left-3 top-1/2 -translate-y-1/2 text-[var(--mut)]" />
                                <input
                                    type="text"
                                    value={searchQuery}
                                    onChange={(e) => setSearchQuery(e.target.value)}
                                    placeholder={t('Search API name, Google account, project ID, or model...')}
                                    className="w-full rounded-lg border border-[var(--line)] bg-[var(--bg)] py-1.5 pl-8 pr-3 text-[12.5px] text-[var(--ink)]"
                                />
                            </div>
                            <select
                                value={healthFilter}
                                onChange={(e) => setHealthFilter(e.target.value)}
                                className="rounded-lg border border-[var(--line)] bg-[var(--bg)] px-2.5 py-1.5 text-[12.5px] text-[var(--ink)]"
                            >
                                <option value="all">{t('All Health States')}</option>
                                <option value="healthy">{t('Healthy')}</option>
                                <option value="quota_exhausted">{t('Quota Exhausted')}</option>
                                <option value="rate_limited">{t('Rate Limited')}</option>
                                <option value="degraded">{t('Degraded')}</option>
                                <option value="auth_failed">{t('Auth Failed')}</option>
                                <option value="disabled">{t('Disabled')}</option>
                                <option value="unknown">{t('Not Tested')}</option>
                            </select>
                            <div className="inline-flex items-center gap-1.5">
                                <ArrowUpDown size={13} className="text-[var(--mut)]" />
                                <select
                                    value={sortBy}
                                    onChange={(e) => setSortBy(e.target.value)}
                                    className="rounded-lg border border-[var(--line)] bg-[var(--bg)] px-2.5 py-1.5 text-[12.5px] text-[var(--ink)]"
                                >
                                    <option value="priority">{t('Sort: Priority')}</option>
                                    <option value="usage">{t('Sort: Today Usage')}</option>
                                    <option value="last_used">{t('Sort: Last Used')}</option>
                                </select>
                            </div>
                        </div>

                        {/* Dynamic API Table */}
                        {filteredApis.length === 0 ? (
                            <div className="rounded-xl border border-dashed border-[var(--line)] p-8 text-center">
                                <KeyRound size={24} className="mx-auto text-[var(--mut)]" />
                                <div className="mt-2 text-[14px] font-semibold text-[var(--ink)]">{t('No matching Gemini API configurations')}</div>
                                <p className="mt-1 text-[12.5px] text-[var(--mut)]">
                                    {apis.length === 0
                                        ? t('Add your first Google Gemini API key to activate the centralized failover pool.')
                                        : t('Try clearing your search or health filter.')}
                                </p>
                            </div>
                        ) : (
                            <div className="overflow-x-auto">
                                <table className="w-full border-collapse text-left text-[12.5px]">
                                    <thead>
                                        <tr className="border-b border-[var(--line)] text-[11px] font-semibold uppercase tracking-wide text-[var(--mut)]">
                                            <th className="py-2.5 pr-3">{t('API Name & Key')}</th>
                                            <th className="py-2.5 px-3">{t('Account / Project')}</th>
                                            <th className="py-2.5 px-3">{t('Model')}</th>
                                            <th className="py-2.5 px-3">{t('Priority')}</th>
                                            <th className="py-2.5 px-3">{t('Health & Status')}</th>
                                            <th className="py-2.5 px-3">{t('Today Usage')}</th>
                                            <th className="py-2.5 px-3">{t('Quota Info')}</th>
                                            <th className="py-2.5 px-3">{t('Activity')}</th>
                                            <th className="py-2.5 pl-3 text-right">{t('Actions')}</th>
                                        </tr>
                                    </thead>
                                    <tbody className="divide-y divide-[var(--line)]">
                                        {filteredApis.map((item) => {
                                            const hm = HEALTH_META[item.health_status] || HEALTH_META.unknown;
                                            const busy = rowBusyId === item.id;
                                            return (
                                                <tr key={item.id} className="hover:bg-[var(--bg)]/40 align-top">
                                                    <td className="py-3 pr-3">
                                                        <div className="font-semibold text-[var(--ink)]">{item.display_name}</div>
                                                        <div className="mt-0.5 font-mono text-[11px] text-[var(--mut)]">{item.masked_key}</div>
                                                        <div className="mt-1 flex flex-wrap gap-1">
                                                            <span className="rounded bg-[var(--bg)] px-1.5 py-0.5 text-[10px] text-[var(--mut)]">
                                                                {item.api_protocol === 'generate_content_v1beta' ? 'generateContent' : 'Interactions API'}
                                                            </span>
                                                            {item.supports_vision && (
                                                                <span className="rounded bg-purple-50 px-1.5 py-0.5 text-[10px] font-medium text-[#411550] dark:bg-purple-950/40 dark:text-purple-200">
                                                                    Vision
                                                                </span>
                                                            )}
                                                        </div>
                                                    </td>
                                                    <td className="py-3 px-3">
                                                        <div className="font-medium text-[var(--ink)]">{item.account_label || '—'}</div>
                                                        <div className="mt-0.5 text-[11px] text-[var(--mut)]">
                                                            {item.project_identifier ? `Project: ${item.project_identifier}` : t('Project not specified')}
                                                        </div>
                                                    </td>
                                                    <td className="py-3 px-3 font-mono text-[11.5px] text-[var(--ink)]">
                                                        {item.default_model}
                                                    </td>
                                                    <td className="py-3 px-3 tabular-nums">
                                                        <div className="inline-flex items-center gap-1 font-semibold text-[var(--ink)]">
                                                            #{item.priority}
                                                            {item.priority === 1 && <PillBadge tone="plum">{t('Primary')}</PillBadge>}
                                                        </div>
                                                    </td>
                                                    <td className="py-3 px-3">
                                                        <div className="flex flex-col items-start gap-1">
                                                            <PillBadge tone={hm.tone}>{t(hm.label)}</PillBadge>
                                                            {item.cooldown_until && (
                                                                <span className="text-[10.5px] text-amber-700 dark:text-amber-300">
                                                                    Cooldown until {item.cooldown_until}
                                                                </span>
                                                            )}
                                                            {item.last_error_code && (
                                                                <span className="max-w-[180px] truncate text-[10.5px] text-rose-600" title={item.last_error_message || item.last_error_code}>
                                                                    {item.last_error_code}
                                                                </span>
                                                            )}
                                                        </div>
                                                    </td>
                                                    <td className="py-3 px-3 tabular-nums">
                                                        <div className="font-semibold text-[var(--ink)]">{fmtNum(item.today_calls)} {t('calls')}</div>
                                                        <div className="text-[11px] text-[var(--mut)]">
                                                            <span className="text-emerald-600">{fmtNum(item.today_ok)} ok</span> · <span className={item.today_failed > 0 ? 'text-rose-600' : ''}>{fmtNum(item.today_failed)} fail</span>
                                                        </div>
                                                        {item.avg_latency_ms > 0 && (
                                                            <div className="text-[10.5px] text-[var(--mut)]">{fmtNum(item.avg_latency_ms)} ms avg</div>
                                                        )}
                                                    </td>
                                                    <td className="py-3 px-3 text-[11px] text-[var(--mut)]">
                                                        <div>{t('Official quota')}: <span className="italic">{t('Not available via API')}</span></div>
                                                        <div className="mt-0.5 tabular-nums">
                                                            {item.quota?.daily_cap > 0
                                                                ? `${t('Daily cap')}: ${fmtNum(item.quota.platform_observed_today)} / ${fmtNum(item.quota.daily_cap)} (est. ${fmtNum(item.quota.estimated_daily_remaining)} left)`
                                                                : `${t('Daily cap')}: ${t('Unlimited (platform side)')}`}
                                                        </div>
                                                        {item.quota?.reset_hint && (
                                                            <div className="mt-0.5 font-medium text-rose-600">{item.quota.reset_hint}</div>
                                                        )}
                                                    </td>
                                                    <td className="py-3 px-3 text-[11px] text-[var(--mut)] whitespace-nowrap">
                                                        <div>{t('Tested')}: {item.last_tested_at || '—'}</div>
                                                        <div className="mt-0.5">{t('Used')}: {item.last_used_at || '—'}</div>
                                                    </td>
                                                    <td className="py-3 pl-3 text-right">
                                                        <div className="flex flex-wrap justify-end gap-1">
                                                            <button
                                                                type="button"
                                                                disabled={busy}
                                                                onClick={() => runSingleRowTest(item)}
                                                                className="inline-flex items-center gap-1 rounded-md border border-[var(--line)] bg-[var(--bg)] px-2 py-1 text-[11.5px] font-medium text-[var(--ink)] hover:opacity-90 disabled:opacity-50"
                                                                title={t('Test API live')}
                                                            >
                                                                <Play size={11} /> {t('Test')}
                                                            </button>
                                                            <button
                                                                type="button"
                                                                disabled={busy}
                                                                onClick={() => openEditApiModal(item)}
                                                                className="inline-flex items-center gap-1 rounded-md border border-[var(--line)] bg-[var(--bg)] px-2 py-1 text-[11.5px] font-medium text-[var(--ink)] hover:opacity-90"
                                                                title={t('Edit API')}
                                                            >
                                                                <Pencil size={11} /> {t('Edit')}
                                                            </button>
                                                            <button
                                                                type="button"
                                                                disabled={busy}
                                                                onClick={() => toggleRowEnabled(item)}
                                                                className="inline-flex items-center gap-1 rounded-md border border-[var(--line)] bg-[var(--bg)] px-2 py-1 text-[11.5px] font-medium text-[var(--ink)] hover:opacity-90"
                                                            >
                                                                {item.enabled ? t('Disable') : t('Enable')}
                                                            </button>
                                                            {item.priority !== 1 && (
                                                                <button
                                                                    type="button"
                                                                    disabled={busy}
                                                                    onClick={() => promotePrimary(item)}
                                                                    className="inline-flex items-center gap-1 rounded-md border border-[var(--line)] bg-[var(--bg)] px-2 py-1 text-[11.5px] font-medium text-[#411550] hover:opacity-90"
                                                                    title={t('Set as Primary')}
                                                                >
                                                                    <Star size={11} /> {t('Primary')}
                                                                </button>
                                                            )}
                                                            <button
                                                                type="button"
                                                                onClick={() => openUsageModal(item)}
                                                                className="inline-flex items-center gap-1 rounded-md border border-[var(--line)] bg-[var(--bg)] px-2 py-1 text-[11.5px] font-medium text-[var(--ink)] hover:opacity-90"
                                                            >
                                                                <BarChart3 size={11} /> {t('Usage')}
                                                            </button>
                                                            <button
                                                                type="button"
                                                                disabled={busy}
                                                                onClick={() => setDeleteTarget(item)}
                                                                className="inline-flex items-center gap-1 rounded-md border border-rose-200 bg-rose-50 px-2 py-1 text-[11.5px] font-medium text-rose-700 hover:opacity-90 dark:border-rose-800 dark:bg-rose-950/40 dark:text-rose-300"
                                                                title={t('Delete API')}
                                                            >
                                                                <Trash2 size={11} />
                                                            </button>
                                                        </div>
                                                    </td>
                                                </tr>
                                            );
                                        })}
                                    </tbody>
                                </table>
                            </div>
                        )}
                    </SectionCard>
                </TabsPrimitive.Content>

                {/* ==================== TAB 3: MODEL ROUTING ==================== */}
                <TabsPrimitive.Content value="routing" className="mt-4 space-y-5 outline-none">
                    <form onSubmit={saveRoutingSettings} className="space-y-5">
                        <SectionCard
                            title={t('V2 Task-Based Model Routing')}
                            subtitle={t('Model selection is decoupled from API credentials: every V2 task automatically selects the highest-priority healthy Gemini API from your pool.')}
                        >
                            <div className="grid gap-3 md:grid-cols-2 lg:grid-cols-3">
                                {[
                                    ['heavy_model', 'heavy_fallback', t('Heavy Tasks (Bargaining, Angry, Complex)'), false],
                                    ['light_model', 'light_fallback', t('Light Tasks (Greeting, Price, Stock, Delivery)'), false],
                                    ['vision_model', 'vision_fallback', t('Vision Tasks (Product Photo Recognition)'), true],
                                    ['training_model', 'training_fallback', t('Training Tasks (Correction → Rule Proposal)'), false],
                                    ['comment_model', 'comment_fallback', t('Comment First Reply'), false],
                                ].map(([mKey, fKey, label, isVision]) => (
                                    <div key={mKey} className="rounded-lg border border-[var(--line)] bg-[var(--bg)]/40 p-3.5 space-y-2.5">
                                        <div className="flex items-center justify-between gap-2">
                                            <span className="text-[12.5px] font-semibold text-[var(--ink)]">{label}</span>
                                            {isVision && <PillBadge tone="plum">Vision Capable Only</PillBadge>}
                                        </div>
                                        <div>
                                            <label className="block text-[11px] font-medium text-[var(--mut)] mb-1">{t('Primary Gemini Model')}</label>
                                            <input
                                                className="w-full rounded-lg border border-[var(--line)] bg-[var(--card)] px-2.5 py-1.5 font-mono text-[12px] text-[var(--ink)]"
                                                value={routingForm.data[mKey]}
                                                onChange={(e) => routingForm.setData(mKey, e.target.value)}
                                                placeholder="gemini-3.5-flash-lite"
                                            />
                                        </div>
                                        <div>
                                            <label className="block text-[11px] font-medium text-[var(--mut)] mb-1">{t('Secondary Model Fallback (Optional)')}</label>
                                            <input
                                                className="w-full rounded-lg border border-[var(--line)] bg-[var(--card)] px-2.5 py-1.5 font-mono text-[12px] text-[var(--ink)]"
                                                value={routingForm.data[fKey]}
                                                onChange={(e) => routingForm.setData(fKey, e.target.value)}
                                                placeholder="gemini-2.5-flash"
                                            />
                                        </div>
                                    </div>
                                ))}
                                <div className="rounded-lg border border-[var(--line)] bg-[var(--bg)]/40 p-3.5 space-y-2.5">
                                    <div className="text-[12.5px] font-semibold text-[var(--ink)]">{t('Knowledge Embeddings')}</div>
                                    <div>
                                        <label className="block text-[11px] font-medium text-[var(--mut)] mb-1">{t('Embedding Model')}</label>
                                        <input
                                            className="w-full rounded-lg border border-[var(--line)] bg-[var(--card)] px-2.5 py-1.5 font-mono text-[12px] text-[var(--ink)]"
                                            value={routingForm.data.embedding_model}
                                            onChange={(e) => routingForm.setData('embedding_model', e.target.value)}
                                            placeholder="gemini-embedding-001"
                                        />
                                    </div>
                                    <p className="m-0 text-[11px] text-[var(--mut)]">
                                        {t('Used by HybridRetriever & KnowledgeIndexer across all sellers through the shared Gemini pool.')}
                                    </p>
                                </div>
                            </div>
                        </SectionCard>

                        <SectionCard title={t('Generation Parameters & Default Seller Limits')} subtitle={t('Applies to all V2 pipeline runs unless overridden per seller below.')}>
                            <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                                <div>
                                    <label className="block text-[12px] font-medium text-[var(--ink)] mb-1">{t('Temperature (0–1.5)')}</label>
                                    <input type="number" step="0.1" min="0" max="1.5" className="w-full rounded-lg border border-[var(--line)] bg-[var(--bg)] px-3 py-1.5 text-[13px]" value={routingForm.data.temperature} onChange={(e) => routingForm.setData('temperature', e.target.value)} />
                                </div>
                                <div>
                                    <label className="block text-[12px] font-medium text-[var(--ink)] mb-1">{t('Max Output Tokens')}</label>
                                    <input type="number" min="50" max="2000" className="w-full rounded-lg border border-[var(--line)] bg-[var(--bg)] px-3 py-1.5 text-[13px]" value={routingForm.data.max_output_tokens} onChange={(e) => routingForm.setData('max_output_tokens', e.target.value)} />
                                </div>
                                <div>
                                    <label className="block text-[12px] font-medium text-[var(--ink)] mb-1">{t('USD → BDT Exchange Rate')}</label>
                                    <input type="number" min="1" step="0.5" className="w-full rounded-lg border border-[var(--line)] bg-[var(--bg)] px-3 py-1.5 text-[13px]" value={routingForm.data.usd_to_bdt} onChange={(e) => routingForm.setData('usd_to_bdt', e.target.value)} />
                                </div>
                                <div>
                                    <label className="block text-[12px] font-medium text-[var(--ink)] mb-1">{t('Default Monthly Conversations (0 = Unlimited)')}</label>
                                    <input type="number" min="0" className="w-full rounded-lg border border-[var(--line)] bg-[var(--bg)] px-3 py-1.5 text-[13px]" value={routingForm.data.default_monthly_conversation_limit} onChange={(e) => routingForm.setData('default_monthly_conversation_limit', e.target.value)} />
                                </div>
                                <div>
                                    <label className="block text-[12px] font-medium text-[var(--ink)] mb-1">{t('Default Monthly Cost Cap (৳, 0 = Unlimited)')}</label>
                                    <input type="number" min="0" step="10" className="w-full rounded-lg border border-[var(--line)] bg-[var(--bg)] px-3 py-1.5 text-[13px]" value={routingForm.data.default_monthly_cost_limit_bdt} onChange={(e) => routingForm.setData('default_monthly_cost_limit_bdt', e.target.value)} />
                                </div>
                                <div>
                                    <label className="block text-[12px] font-medium text-[var(--ink)] mb-1">{t('When Seller Cap Reached')}</label>
                                    <select className="w-full rounded-lg border border-[var(--line)] bg-[var(--bg)] px-3 py-1.5 text-[13px]" value={routingForm.data.default_over_limit_action} onChange={(e) => routingForm.setData('default_over_limit_action', e.target.value)}>
                                        <option value="template">{t('Safe holding reply + human handoff')}</option>
                                        <option value="off">{t('Pause AI replies for that shop')}</option>
                                    </select>
                                </div>
                            </div>
                            <div className="mt-4 flex justify-end">
                                <button
                                    type="submit"
                                    disabled={routingForm.processing}
                                    className="inline-flex items-center gap-2 rounded-lg bg-[#411550] px-4 py-2 text-[13px] font-semibold text-white hover:opacity-95 disabled:opacity-50"
                                >
                                    <Sliders size={14} aria-hidden="true" />
                                    {routingForm.processing ? t('Saving...') : t('Save Model Routing & Limits')}
                                </button>
                            </div>
                        </SectionCard>
                    </form>

                    {/* Per-Seller V2 Status & Limits (Platform Managed Pool by Default — NO Legacy controls!) */}
                    <SectionCard
                        title={t('Per-Seller V2 AI Status & Limits')}
                        subtitle={t('All sellers automatically run on the Unified V2 Pipeline using the Platform Managed Gemini API Pool with strict tenant isolation.')}
                    >
                        <div className="overflow-x-auto">
                            <table className="w-full border-collapse text-left text-[12.5px]">
                                <thead>
                                    <tr className="border-b border-[var(--line)] text-[11px] font-semibold uppercase tracking-wide text-[var(--mut)]">
                                        <th className="py-2 pr-3">{t('Seller Shop')}</th>
                                        <th className="py-2 px-3">{t('API Assignment')}</th>
                                        <th className="py-2 px-3">{t('Status')}</th>
                                        <th className="py-2 px-3">{t('Today / Month Calls')}</th>
                                        <th className="py-2 px-3">{t('Month Cost')}</th>
                                        <th className="py-2 px-3">{t('Caps (Daily / Monthly)')}</th>
                                        <th className="py-2 pl-3 text-right">{t('Action')}</th>
                                    </tr>
                                </thead>
                                <tbody className="divide-y divide-[var(--line)]">
                                    {sellers.map((s) => (
                                        <tr key={s.business_id} className="hover:bg-[var(--bg)]/40">
                                            <td className="py-2.5 pr-3 font-semibold text-[var(--ink)]">{s.name}</td>
                                            <td className="py-2.5 px-3"><PillBadge tone="plum">{t('Platform Managed Pool')}</PillBadge></td>
                                            <td className="py-2.5 px-3">
                                                <PillBadge tone={s.ai_enabled !== false ? 'green' : 'neutral'}>
                                                    {s.ai_enabled !== false ? t('V2 Active') : t('Disabled')}
                                                </PillBadge>
                                            </td>
                                            <td className="py-2.5 px-3 tabular-nums">{fmtNum(s.today_calls || 0)} / {fmtNum(s.month_calls || 0)}</td>
                                            <td className="py-2.5 px-3 tabular-nums">{fmtBdt(s.month_cost_bdt)}</td>
                                            <td className="py-2.5 px-3 text-[11.5px] text-[var(--mut)] tabular-nums">
                                                {s.daily_llm_cap > 0 ? `${fmtNum(s.daily_llm_cap)}/day` : '∞/day'} · {s.monthly_cost_limit_bdt > 0 ? fmtBdt(s.monthly_cost_limit_bdt) : '∞/mo'}
                                            </td>
                                            <td className="py-2.5 pl-3 text-right">
                                                <button
                                                    type="button"
                                                    onClick={() => openSellerEdit(s)}
                                                    className="rounded-md border border-[var(--line)] bg-[var(--bg)] px-2.5 py-1 text-[11.5px] font-medium text-[var(--ink)] hover:opacity-90"
                                                >
                                                    {t('Limits')}
                                                </button>
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    </SectionCard>
                </TabsPrimitive.Content>

                {/* ==================== TAB 4: ANALYTICS ==================== */}
                <TabsPrimitive.Content value="analytics" className="mt-4 space-y-5 outline-none">
                    {/* Filters */}
                    <SectionCard title={t('Usage & Reliability Filters')} subtitle={t('Filter recorded provider calls by timeframe, API configuration, model, seller, or task category.')}>
                        <div className="flex flex-wrap items-end gap-2.5">
                            <div>
                                <label className="block text-[11px] font-medium text-[var(--mut)] mb-1">{t('Range')}</label>
                                <select value={anRange} onChange={(e) => setAnRange(e.target.value)} className="rounded-lg border border-[var(--line)] bg-[var(--bg)] px-2.5 py-1.5 text-[12.5px]">
                                    <option value="today">{t('Today')}</option>
                                    <option value="7d">{t('Last 7 Days')}</option>
                                    <option value="30d">{t('Last 30 Days')}</option>
                                    <option value="custom">{t('Custom Range')}</option>
                                </select>
                            </div>
                            {anRange === 'custom' && (
                                <>
                                    <div>
                                        <label className="block text-[11px] font-medium text-[var(--mut)] mb-1">{t('From')}</label>
                                        <input type="date" value={anFrom} onChange={(e) => setAnFrom(e.target.value)} className="rounded-lg border border-[var(--line)] bg-[var(--bg)] px-2.5 py-1.5 text-[12.5px]" />
                                    </div>
                                    <div>
                                        <label className="block text-[11px] font-medium text-[var(--mut)] mb-1">{t('To')}</label>
                                        <input type="date" value={anTo} onChange={(e) => setAnTo(e.target.value)} className="rounded-lg border border-[var(--line)] bg-[var(--bg)] px-2.5 py-1.5 text-[12.5px]" />
                                    </div>
                                </>
                            )}
                            <div>
                                <label className="block text-[11px] font-medium text-[var(--mut)] mb-1">{t('API Configuration')}</label>
                                <select value={anApiId} onChange={(e) => setAnApiId(e.target.value)} className="rounded-lg border border-[var(--line)] bg-[var(--bg)] px-2.5 py-1.5 text-[12.5px]">
                                    <option value="">{t('All APIs')}</option>
                                    {apis.map((a) => <option key={a.id} value={a.id}>{a.display_name}</option>)}
                                </select>
                            </div>
                            <div>
                                <label className="block text-[11px] font-medium text-[var(--mut)] mb-1">{t('Model')}</label>
                                <select value={anModel} onChange={(e) => setAnModel(e.target.value)} className="rounded-lg border border-[var(--line)] bg-[var(--bg)] px-2.5 py-1.5 text-[12.5px]">
                                    <option value="">{t('All Models')}</option>
                                    {(poolAnalytics.models || []).map((m) => <option key={m} value={m}>{m}</option>)}
                                </select>
                            </div>
                            <div>
                                <label className="block text-[11px] font-medium text-[var(--mut)] mb-1">{t('Seller')}</label>
                                <select value={anBizId} onChange={(e) => setAnBizId(e.target.value)} className="rounded-lg border border-[var(--line)] bg-[var(--bg)] px-2.5 py-1.5 text-[12.5px]">
                                    <option value="">{t('All Sellers')}</option>
                                    {sellers.map((s) => <option key={s.business_id} value={s.business_id}>{s.name}</option>)}
                                </select>
                            </div>
                            <div>
                                <label className="block text-[11px] font-medium text-[var(--mut)] mb-1">{t('Task Category')}</label>
                                <select value={anTask} onChange={(e) => setAnTask(e.target.value)} className="rounded-lg border border-[var(--line)] bg-[var(--bg)] px-2.5 py-1.5 text-[12.5px]">
                                    <option value="">{t('All Tasks')}</option>
                                    {(poolAnalytics.tasks || []).map((tk) => <option key={tk} value={tk}>{tk}</option>)}
                                </select>
                            </div>
                            <button
                                type="button"
                                onClick={() => refreshPool()}
                                disabled={refreshing}
                                className="inline-flex items-center gap-1.5 rounded-lg bg-[#411550] px-3.5 py-1.5 text-[12.5px] font-semibold text-white hover:opacity-95"
                            >
                                <Filter size={13} /> {refreshing ? t('Loading...') : t('Apply Filters')}
                            </button>
                        </div>
                    </SectionCard>

                    {/* Daily Usage Chart */}
                    <SectionCard
                        title={`${t('Daily Request Volume & Reliability')} (${poolAnalytics.range_label || 'Last 7 Days'})`}
                        subtitle={t('Based strictly on recorded ai_usage_logs rows.')}
                    >
                        <SimpleDailyBarChart series={poolAnalytics.daily_series || []} />
                    </SectionCard>

                    {/* Per-API Performance, Token & Cost Breakdown */}
                    <SectionCard
                        title={t('API Speed, Reliability & Cost Breakdown')}
                        subtitle={t('Historical records are preserved even when an API configuration is disabled or deleted.')}
                    >
                        <div className="overflow-x-auto">
                            <table className="w-full border-collapse text-left text-[12.5px]">
                                <thead>
                                    <tr className="border-b border-[var(--line)] text-[11px] font-semibold uppercase tracking-wide text-[var(--mut)]">
                                        <th className="py-2 pr-3">{t('API Configuration')}</th>
                                        <th className="py-2 px-2">{t('Google Project')}</th>
                                        <th className="py-2 px-2">{t('Model')}</th>
                                        <th className="py-2 px-2 text-right">{t('Requests')}</th>
                                        <th className="py-2 px-2 text-right">{t('Success')}</th>
                                        <th className="py-2 px-2 text-right">{t('Failures')}</th>
                                        <th className="py-2 px-2 text-right">{t('Failovers')}</th>
                                        <th className="py-2 px-2 text-right">{t('Avg Latency')}</th>
                                        <th className="py-2 px-2 text-right">{t('In / Out Tokens')}</th>
                                        <th className="py-2 px-2 text-right">{t('Est. Cost')}</th>
                                        <th className="py-2 pl-2 text-right">{t('Last Used')}</th>
                                    </tr>
                                </thead>
                                <tbody className="divide-y divide-[var(--line)] tabular-nums">
                                    {(poolAnalytics.by_api || []).length === 0 ? (
                                        <tr><td colSpan={11} className="py-6 text-center text-[var(--mut)]">{t('No usage records match your filter.')}</td></tr>
                                    ) : (
                                        (poolAnalytics.by_api || []).map((row, i) => (
                                            <tr key={i} className="hover:bg-[var(--bg)]/40">
                                                <td className="py-2.5 pr-3 font-semibold text-[var(--ink)]">{row.api_name}</td>
                                                <td className="py-2.5 px-2 text-[var(--mut)]">{row.project_identifier}</td>
                                                <td className="py-2.5 px-2 font-mono text-[11.5px]">{row.model}</td>
                                                <td className="py-2.5 px-2 text-right font-semibold">{fmtNum(row.requests)}</td>
                                                <td className="py-2.5 px-2 text-right text-emerald-600">{fmtNum(row.successes)}</td>
                                                <td className={`py-2.5 px-2 text-right ${row.failures > 0 ? 'text-rose-600 font-semibold' : ''}`}>{fmtNum(row.failures)}</td>
                                                <td className="py-2.5 px-2 text-right">{fmtNum(row.failovers)}</td>
                                                <td className="py-2.5 px-2 text-right">{fmtNum(row.avg_latency_ms)} ms</td>
                                                <td className="py-2.5 px-2 text-right text-[11.5px] text-[var(--mut)]">{fmtNum(row.input_tokens)} / {fmtNum(row.output_tokens)}</td>
                                                <td className="py-2.5 px-2 text-right font-semibold">{fmtBdt(row.cost_bdt)}</td>
                                                <td className="py-2.5 pl-2 text-right text-[11.5px] text-[var(--mut)] whitespace-nowrap">{row.last_used_at}</td>
                                            </tr>
                                        ))
                                    )}
                                </tbody>
                            </table>
                        </div>
                    </SectionCard>
                </TabsPrimitive.Content>

                {/* ==================== TAB 5: TESTING & LOGS ==================== */}
                <TabsPrimitive.Content value="testing" className="mt-4 space-y-5 outline-none">
                    <div className="grid gap-4 lg:grid-cols-2">
                        {/* Individual API Live Test */}
                        <SectionCard title={t('Test Individual API')} subtitle={t('Send a minimal live probe to verify authentication, model availability, and response latency.')}>
                            <form onSubmit={runQuickSingleTest} className="space-y-3">
                                <div className="grid gap-2.5 sm:grid-cols-2">
                                    <div>
                                        <label className="block text-[11.5px] font-medium text-[var(--mut)] mb-1">{t('Select Saved API')}</label>
                                        <select
                                            value={quickTestApiId || (apis[0]?.id ? String(apis[0].id) : '')}
                                            onChange={(e) => setQuickTestApiId(e.target.value)}
                                            className="w-full rounded-lg border border-[var(--line)] bg-[var(--bg)] px-2.5 py-1.5 text-[12.5px]"
                                        >
                                            {apis.map((a) => <option key={a.id} value={a.id}>{a.display_name} ({a.masked_key})</option>)}
                                        </select>
                                    </div>
                                    <div>
                                        <label className="block text-[11.5px] font-medium text-[var(--mut)] mb-1">{t('Model Override (Optional)')}</label>
                                        <input
                                            value={quickTestModel}
                                            onChange={(e) => setQuickTestModel(e.target.value)}
                                            placeholder={t('Use API default model')}
                                            className="w-full rounded-lg border border-[var(--line)] bg-[var(--bg)] px-2.5 py-1.5 font-mono text-[12px]"
                                        />
                                    </div>
                                </div>
                                <button
                                    type="submit"
                                    disabled={quickTestBusy || apis.length === 0}
                                    className="inline-flex items-center gap-1.5 rounded-lg bg-[#411550] px-3.5 py-2 text-[12.5px] font-semibold text-white hover:opacity-95 disabled:opacity-50"
                                >
                                    <Play size={13} /> {quickTestBusy ? t('Running live test...') : t('Test API')}
                                </button>
                                {quickTestRes && (
                                    <div className={`rounded-lg border p-3 text-[12px] ${quickTestRes.ok ? 'border-emerald-200 bg-emerald-50 text-emerald-900 dark:border-emerald-800 dark:bg-emerald-950/40 dark:text-emerald-200' : 'border-rose-200 bg-rose-50 text-rose-900 dark:border-rose-800 dark:bg-rose-950/40 dark:text-rose-200'}`}>
                                        <div className="font-semibold">{quickTestRes.ok ? t('Connection Succeeded') : t('Connection Failed')}</div>
                                        <div className="mt-1">{quickTestRes.detail}</div>
                                        <div className="mt-1 text-[11px] opacity-80">
                                            HTTP {quickTestRes.http_status || 0} · {quickTestRes.latency_ms || 0} ms · Model: {quickTestRes.model}
                                        </div>
                                    </div>
                                )}
                            </form>
                        </SectionCard>

                        {/* Full API Pool Failover Test */}
                        <SectionCard title={t('Full API Pool & Failover Test')} subtitle={t('Verifies priority routing, controlled 429→503 failover recovery, and primary API probe without wasting real quota.')}>
                            <button
                                type="button"
                                onClick={runFullPoolTest}
                                disabled={poolTestBusy}
                                className="inline-flex items-center gap-1.5 rounded-lg bg-[#411550] px-3.5 py-2 text-[12.5px] font-semibold text-white hover:opacity-95 disabled:opacity-50"
                            >
                                <FlaskConical size={14} /> {poolTestBusy ? t('Running Pool Test...') : t('Run API Pool Test')}
                            </button>
                            {poolTestRes && (
                                <div className="mt-3 space-y-2">
                                    {(poolTestRes.steps || []).map((st, idx) => (
                                        <div key={idx} className="rounded-lg border border-[var(--line)] bg-[var(--bg)]/50 p-2.5 text-[12px]">
                                            <div className="flex items-center justify-between gap-2">
                                                <span className="font-semibold text-[var(--ink)]">{st.name}</span>
                                                <PillBadge tone={st.ok ? 'green' : 'red'}>{st.ok ? 'PASS' : 'FAIL'}</PillBadge>
                                            </div>
                                            <div className="mt-1 text-[11.5px] text-[var(--mut)]">{st.detail}</div>
                                            {Array.isArray(st.trace) && st.trace.length > 0 && (
                                                <div className="mt-1.5 flex flex-wrap gap-1.5">
                                                    {st.trace.map((hop, hi) => (
                                                        <span key={hi} className={`rounded border px-2 py-0.5 text-[10.5px] font-mono ${hop.status === 'ok' ? 'border-emerald-300 bg-emerald-50 text-emerald-800' : 'border-amber-300 bg-amber-50 text-amber-800'}`}>
                                                            {hop.display_name}: {hop.status === 'ok' ? '200 OK' : `${hop.http_status} ${hop.error_type}`}
                                                        </span>
                                                    ))}
                                                </div>
                                            )}
                                        </div>
                                    ))}
                                </div>
                            )}
                        </SectionCard>
                    </div>

                    {/* Admin V2 AI Test Message Sandbox */}
                    <SectionCard title={t('Admin V2 AI Test Message Sandbox')} subtitle={t('Runs a zero-side-effect dry-run through the Unified V2 AI Brain using the live Gemini API pool.')}>
                        <form onSubmit={runSandboxMessage} className="space-y-3">
                            <div className="grid gap-2.5 md:grid-cols-3">
                                <div>
                                    <label className="block text-[11.5px] font-medium text-[var(--mut)] mb-1">{t('Seller Shop')}</label>
                                    <select value={simBizId} onChange={(e) => setSimBizId(e.target.value)} className="w-full rounded-lg border border-[var(--line)] bg-[var(--bg)] px-2.5 py-1.5 text-[12.5px]">
                                        {sellers.map((s) => <option key={s.business_id} value={s.business_id}>{s.name}</option>)}
                                    </select>
                                </div>
                                <div>
                                    <label className="block text-[11.5px] font-medium text-[var(--mut)] mb-1">{t('Channel')}</label>
                                    <select value={simChannel} onChange={(e) => setSimChannel(e.target.value)} className="w-full rounded-lg border border-[var(--line)] bg-[var(--bg)] px-2.5 py-1.5 text-[12.5px]">
                                        <option value="tiktok">TikTok</option>
                                        <option value="facebook">Facebook Messenger</option>
                                        <option value="instagram">Instagram DM</option>
                                        <option value="whatsapp">WhatsApp</option>
                                    </select>
                                </div>
                                <div>
                                    <label className="block text-[11.5px] font-medium text-[var(--mut)] mb-1">{t('Customer Test Message')}</label>
                                    <input value={simMsg} onChange={(e) => setSimMsg(e.target.value)} className="w-full rounded-lg border border-[var(--line)] bg-[var(--bg)] px-2.5 py-1.5 text-[12.5px]" />
                                </div>
                            </div>
                            <button
                                type="submit"
                                disabled={simBusy || !simBizId}
                                className="inline-flex items-center gap-1.5 rounded-lg bg-[#411550] px-3.5 py-2 text-[12.5px] font-semibold text-white hover:opacity-95 disabled:opacity-50"
                            >
                                <Bot size={14} /> {simBusy ? t('Running V2 Dry-Run...') : t('Send Test Message (Dry-Run)')}
                            </button>
                        </form>
                        {simResult && (
                            <div className="mt-3 rounded-lg border border-[var(--line)] bg-[var(--bg)]/60 p-3.5 text-[12.5px]">
                                <div className="flex flex-wrap items-center gap-2 mb-2">
                                    <PillBadge tone="plum">Runtime: {simResult.runtime || 'unified_ai_v2'}</PillBadge>
                                    <PillBadge tone="neutral">Model: {simResult.model || '—'}</PillBadge>
                                    <PillBadge tone="neutral">{fmtNum(simResult.latency_ms || 0)} ms</PillBadge>
                                    <PillBadge tone="neutral">{fmtNum(simResult.tokens || 0)} tokens</PillBadge>
                                </div>
                                <div className="whitespace-pre-wrap text-[var(--ink)]">{simResult.reply || simResult.error || t('No reply generated')}</div>
                            </div>
                        )}
                    </SectionCard>

                    {/* AI Governance Audit Log */}
                    <SectionCard title={t('AI Governance Audit Log')} subtitle={t('Immutable audit trail for all API credential additions, updates, priority changes, and seller limit updates.')}>
                        <div className="overflow-x-auto">
                            <table className="w-full border-collapse text-left text-[12px]">
                                <thead>
                                    <tr className="border-b border-[var(--line)] text-[11px] font-semibold uppercase tracking-wide text-[var(--mut)]">
                                        <th className="py-2 pr-3">{t('Time')}</th>
                                        <th className="py-2 px-2">{t('Action')}</th>
                                        <th className="py-2 px-2">{t('Actor')}</th>
                                        <th className="py-2 pl-2">{t('Change')}</th>
                                    </tr>
                                </thead>
                                <tbody className="divide-y divide-[var(--line)]">
                                    {auditLogs.length === 0 ? (
                                        <tr><td colSpan={4} className="py-5 text-center text-[var(--mut)]">{t('No audit records yet.')}</td></tr>
                                    ) : (
                                        auditLogs.slice(0, 25).map((log, i) => (
                                            <tr key={log.id || i}>
                                                <td className="py-2 pr-3 whitespace-nowrap text-[var(--mut)]">{log.at || log.created_at}</td>
                                                <td className="py-2 px-2 font-mono text-[11px] font-semibold text-[var(--ink)]">{log.action}</td>
                                                <td className="py-2 px-2 text-[var(--mut)]">{log.actor || 'System'}</td>
                                                <td className="py-2 pl-2 text-[var(--ink)]">{log.from ? `${log.from} → ` : ''}{log.to || '—'}</td>
                                            </tr>
                                        ))
                                    )}
                                </tbody>
                            </table>
                        </div>
                    </SectionCard>
                </TabsPrimitive.Content>
            </TabsPrimitive.Root>

            {/* ==================== ADD / EDIT GEMINI API DIALOG (Radix Dialog) ==================== */}
            <DialogPrimitive.Root open={apiDialogOpen} onOpenChange={setApiDialogOpen}>
                <DialogPrimitive.Portal>
                    <DialogPrimitive.Overlay className="fixed inset-0 z-50 bg-black/50 backdrop-blur-[1px]" />
                    <DialogPrimitive.Content className="fixed left-1/2 top-1/2 z-50 max-h-[90vh] w-[94vw] max-w-xl -translate-x-1/2 -translate-y-1/2 overflow-y-auto rounded-xl border border-[var(--line)] bg-[var(--card)] p-5 shadow-2xl">
                        <div className="flex items-start justify-between gap-2 pb-3 border-b border-[var(--line)]">
                            <div>
                                <DialogPrimitive.Title className="m-0 text-[16px] font-bold text-[var(--ink)]">
                                    {apiForm.id ? t('Edit Gemini API Configuration') : t('Add New Gemini API')}
                                </DialogPrimitive.Title>
                                <DialogPrimitive.Description className="mt-0.5 mb-0 text-[12px] text-[var(--mut)]">
                                    {t('API keys are encrypted at rest and never exposed back to the browser after saving.')}
                                </DialogPrimitive.Description>
                            </div>
                            <DialogPrimitive.Close className="rounded-md p-1 text-[var(--mut)] hover:bg-[var(--bg)]">
                                <X size={16} />
                            </DialogPrimitive.Close>
                        </div>

                        <form onSubmit={submitApiForm} className="mt-4 space-y-3.5">
                            {modalError && (
                                <div className="rounded-lg border border-rose-200 bg-rose-50 px-3 py-2 text-[12px] text-rose-700 dark:border-rose-800 dark:bg-rose-950/40 dark:text-rose-200">
                                    {modalError}
                                </div>
                            )}

                            <div className="grid gap-3 sm:grid-cols-2">
                                <div>
                                    <label className="block text-[12px] font-semibold text-[var(--ink)] mb-1">{t('API Display Name')} *</label>
                                    <input
                                        required
                                        value={apiForm.display_name}
                                        onChange={(e) => setApiForm({ ...apiForm, display_name: e.target.value })}
                                        placeholder="Gemini API 01"
                                        className="w-full rounded-lg border border-[var(--line)] bg-[var(--bg)] px-3 py-1.5 text-[13px]"
                                    />
                                </div>
                                <div>
                                    <label className="block text-[12px] font-semibold text-[var(--ink)] mb-1">{t('Google Account Label')}</label>
                                    <input
                                        value={apiForm.account_label}
                                        onChange={(e) => setApiForm({ ...apiForm, account_label: e.target.value })}
                                        placeholder="Main Google Account"
                                        className="w-full rounded-lg border border-[var(--line)] bg-[var(--bg)] px-3 py-1.5 text-[13px]"
                                    />
                                </div>
                            </div>

                            <div className="grid gap-3 sm:grid-cols-2">
                                <div>
                                    <label className="block text-[12px] font-semibold text-[var(--ink)] mb-1">{t('Google Project Identifier (Optional)')}</label>
                                    <input
                                        value={apiForm.project_identifier}
                                        onChange={(e) => setApiForm({ ...apiForm, project_identifier: e.target.value })}
                                        placeholder="e.g. scalenow-prod-proj-1"
                                        className="w-full rounded-lg border border-[var(--line)] bg-[var(--bg)] px-3 py-1.5 text-[13px]"
                                    />
                                    <div className="mt-0.5 text-[10.5px] text-[var(--mut)]">{t('Used to group shared project quotas accurately.')}</div>
                                </div>
                                <div>
                                    <label className="block text-[12px] font-semibold text-[var(--ink)] mb-1">{t('Default Model')} *</label>
                                    <input
                                        required
                                        value={apiForm.default_model}
                                        onChange={(e) => setApiForm({ ...apiForm, default_model: e.target.value })}
                                        placeholder="gemini-3.5-flash-lite"
                                        className="w-full rounded-lg border border-[var(--line)] bg-[var(--bg)] px-3 py-1.5 font-mono text-[12.5px]"
                                    />
                                </div>
                            </div>

                            <div>
                                <label className="block text-[12px] font-semibold text-[var(--ink)] mb-1">
                                    {t('Gemini API Key')} {apiForm.id ? `(${t('leave blank to keep existing key')})` : '*'}
                                </label>
                                <div className="relative">
                                    <input
                                        type={showKey ? 'text' : 'password'}
                                        autoComplete="new-password"
                                        value={apiForm.api_key}
                                        onChange={(e) => setApiForm({ ...apiForm, api_key: e.target.value })}
                                        placeholder={apiForm.id ? t('Leave blank to preserve saved encrypted key') : t('Paste Google Gemini API Key')}
                                        className="w-full rounded-lg border border-[var(--line)] bg-[var(--bg)] py-1.5 pl-3 pr-9 font-mono text-[12.5px]"
                                    />
                                    <button
                                        type="button"
                                        onClick={() => setShowKey((s) => !s)}
                                        className="absolute right-2.5 top-1/2 -translate-y-1/2 text-[var(--mut)] hover:text-[var(--ink)]"
                                        aria-label={showKey ? t('Hide key') : t('Show key')}
                                    >
                                        {showKey ? <EyeOff size={15} /> : <Eye size={15} />}
                                    </button>
                                </div>
                            </div>

                            <div className="grid gap-3 sm:grid-cols-2">
                                <div>
                                    <label className="block text-[12px] font-semibold text-[var(--ink)] mb-1">{t('API Protocol')}</label>
                                    <select
                                        value={apiForm.api_protocol}
                                        onChange={(e) => setApiForm({ ...apiForm, api_protocol: e.target.value })}
                                        className="w-full rounded-lg border border-[var(--line)] bg-[var(--bg)] pl-3 pr-8 py-1.5 text-[12.5px]"
                                    >
                                        <option value="interactions_v1beta">{t('Google Gemini Interactions API (Default)')}</option>
                                        <option value="generate_content_v1beta">{t('Google Gemini generateContent API')}</option>
                                    </select>
                                </div>
                                <div>
                                    <label className="block text-[12px] font-semibold text-[var(--ink)] mb-1">{t('Priority (1 = Highest)')}</label>
                                    <input
                                        type="number"
                                        min="1"
                                        max="10000"
                                        value={apiForm.priority}
                                        onChange={(e) => setApiForm({ ...apiForm, priority: e.target.value })}
                                        className="w-full rounded-lg border border-[var(--line)] bg-[var(--bg)] px-3 py-1.5 text-[13px]"
                                    />
                                </div>
                            </div>

                            <div className="grid gap-3 sm:grid-cols-2">
                                <div>
                                    <label className="block text-[12px] font-semibold text-[var(--ink)] mb-1">{t('Daily Platform Safety Cap (0 = Unlimited)')}</label>
                                    <input
                                        type="number"
                                        min="0"
                                        value={apiForm.daily_platform_cap}
                                        onChange={(e) => setApiForm({ ...apiForm, daily_platform_cap: e.target.value })}
                                        className="w-full rounded-lg border border-[var(--line)] bg-[var(--bg)] px-3 py-1.5 text-[13px]"
                                    />
                                </div>
                                <div>
                                    <label className="block text-[12px] font-semibold text-[var(--ink)] mb-1">{t('Monthly Platform Safety Cap (0 = Unlimited)')}</label>
                                    <input
                                        type="number"
                                        min="0"
                                        value={apiForm.monthly_platform_cap}
                                        onChange={(e) => setApiForm({ ...apiForm, monthly_platform_cap: e.target.value })}
                                        className="w-full rounded-lg border border-[var(--line)] bg-[var(--bg)] px-3 py-1.5 text-[13px]"
                                    />
                                </div>
                            </div>

                            <div className="flex flex-wrap items-center gap-5 pt-1">
                                <label className="inline-flex items-center gap-2 text-[12.5px] font-medium cursor-pointer">
                                    <input type="checkbox" checked={Boolean(apiForm.enabled)} onChange={(e) => setApiForm({ ...apiForm, enabled: e.target.checked })} />
                                    <span>{t('Enabled in active failover pool')}</span>
                                </label>
                                <label className="inline-flex items-center gap-2 text-[12.5px] font-medium cursor-pointer">
                                    <input type="checkbox" checked={Boolean(apiForm.supports_vision)} onChange={(e) => setApiForm({ ...apiForm, supports_vision: e.target.checked })} />
                                    <span>{t('Supports Vision / Image tasks')}</span>
                                </label>
                            </div>

                            {modalTestResult && (
                                <div className={`rounded-lg border px-3 py-2 text-[12px] ${modalTestResult.ok ? 'border-emerald-200 bg-emerald-50 text-emerald-800' : 'border-rose-200 bg-rose-50 text-rose-800'}`}>
                                    <strong>{modalTestResult.ok ? t('Test Passed') : t('Test Failed')}:</strong> {modalTestResult.detail}
                                </div>
                            )}

                            <div className="flex flex-wrap items-center justify-between gap-2 pt-3 border-t border-[var(--line)]">
                                <button
                                    type="button"
                                    onClick={runModalApiTest}
                                    disabled={modalTestBusy}
                                    className="inline-flex items-center gap-1.5 rounded-lg border border-[var(--line)] bg-[var(--bg)] px-3 py-1.5 text-[12.5px] font-semibold text-[var(--ink)] hover:opacity-90 disabled:opacity-50"
                                >
                                    <Play size={13} /> {modalTestBusy ? t('Testing...') : t('Test API')}
                                </button>
                                <div className="flex items-center gap-2">
                                    <DialogPrimitive.Close className="rounded-lg border border-[var(--line)] px-3 py-1.5 text-[12.5px] font-medium text-[var(--mut)] hover:bg-[var(--bg)]">
                                        {t('Cancel')}
                                    </DialogPrimitive.Close>
                                    <button
                                        type="submit"
                                        disabled={modalBusy}
                                        className="rounded-lg bg-[#411550] px-4 py-1.5 text-[12.5px] font-semibold text-white hover:opacity-95 disabled:opacity-50"
                                    >
                                        {modalBusy ? t('Saving...') : t('Save API')}
                                    </button>
                                </div>
                            </div>
                        </form>
                    </DialogPrimitive.Content>
                </DialogPrimitive.Portal>
            </DialogPrimitive.Root>

            {/* ==================== DELETE CONFIRMATION DIALOG ==================== */}
            <DialogPrimitive.Root open={Boolean(deleteTarget)} onOpenChange={(o) => !o && setDeleteTarget(null)}>
                <DialogPrimitive.Portal>
                    <DialogPrimitive.Overlay className="fixed inset-0 z-50 bg-black/50 backdrop-blur-[1px]" />
                    <DialogPrimitive.Content className="fixed left-1/2 top-1/2 z-50 w-[92vw] max-w-md -translate-x-1/2 -translate-y-1/2 rounded-xl border border-[var(--line)] bg-[var(--card)] p-5 shadow-2xl">
                        <DialogPrimitive.Title className="m-0 text-[15px] font-bold text-[var(--ink)]">
                            {t('Delete Gemini API Configuration?')}
                        </DialogPrimitive.Title>
                        <DialogPrimitive.Description className="mt-2 text-[12.5px] text-[var(--mut)]">
                            {t('Removing')} <strong>{deleteTarget?.display_name}</strong> ({deleteTarget?.masked_key}) {t('will take it out of the active routing pool. Historical usage logs and analytics will be safely preserved.')}
                        </DialogPrimitive.Description>
                        <div className="mt-4 flex justify-end gap-2">
                            <button type="button" onClick={() => setDeleteTarget(null)} className="rounded-lg border border-[var(--line)] px-3 py-1.5 text-[12.5px] font-medium text-[var(--mut)]">
                                {t('Cancel')}
                            </button>
                            <button type="button" onClick={confirmDeleteApi} disabled={Boolean(rowBusyId)} className="rounded-lg bg-rose-600 px-3.5 py-1.5 text-[12.5px] font-semibold text-white hover:bg-rose-700 disabled:opacity-50">
                                {rowBusyId ? t('Deleting...') : t('Confirm Delete')}
                            </button>
                        </div>
                    </DialogPrimitive.Content>
                </DialogPrimitive.Portal>
            </DialogPrimitive.Root>

            {/* ==================== VIEW INDIVIDUAL API USAGE DIALOG ==================== */}
            <DialogPrimitive.Root open={usageDialogOpen} onOpenChange={setUsageDialogOpen}>
                <DialogPrimitive.Portal>
                    <DialogPrimitive.Overlay className="fixed inset-0 z-50 bg-black/50 backdrop-blur-[1px]" />
                    <DialogPrimitive.Content className="fixed left-1/2 top-1/2 z-50 max-h-[85vh] w-[94vw] max-w-2xl -translate-x-1/2 -translate-y-1/2 overflow-y-auto rounded-xl border border-[var(--line)] bg-[var(--card)] p-5 shadow-2xl">
                        <div className="flex items-start justify-between gap-2 pb-3 border-b border-[var(--line)]">
                            <div>
                                <DialogPrimitive.Title className="m-0 text-[15px] font-bold text-[var(--ink)]">
                                    {usageData?.api?.display_name || t('API Usage History')}
                                </DialogPrimitive.Title>
                                <DialogPrimitive.Description className="mt-0.5 mb-0 text-[12px] text-[var(--mut)]">
                                    {usageData?.api ? `${usageData.api.masked_key} · ${usageData.api.default_model}` : t('Loading individual request logs...')}
                                </DialogPrimitive.Description>
                            </div>
                            <DialogPrimitive.Close className="rounded-md p-1 text-[var(--mut)] hover:bg-[var(--bg)]"><X size={16} /></DialogPrimitive.Close>
                        </div>
                        {usageLoading ? (
                            <div className="py-8 text-center text-[12.5px] text-[var(--mut)]">{t('Loading usage history...')}</div>
                        ) : usageData ? (
                            <div className="mt-4 space-y-4">
                                <div className="grid grid-cols-2 gap-2.5 sm:grid-cols-4 text-[12px] tabular-nums">
                                    <div className="rounded-lg border border-[var(--line)] p-2.5"><div className="text-[var(--mut)]">{t('Total')}</div><div className="text-[16px] font-bold">{fmtNum(usageData.api.total_requests)}</div></div>
                                    <div className="rounded-lg border border-[var(--line)] p-2.5"><div className="text-[var(--mut)]">{t('Success')}</div><div className="text-[16px] font-bold text-emerald-600">{fmtNum(usageData.api.successful_requests)}</div></div>
                                    <div className="rounded-lg border border-[var(--line)] p-2.5"><div className="text-[var(--mut)]">{t('Failed / 429s')}</div><div className="text-[16px] font-bold text-rose-600">{fmtNum(usageData.api.failed_requests)} / {fmtNum(usageData.api.rate_limit_failures)}</div></div>
                                    <div className="rounded-lg border border-[var(--line)] p-2.5"><div className="text-[var(--mut)]">{t('Avg Latency')}</div><div className="text-[16px] font-bold">{fmtNum(usageData.api.avg_latency_ms)} ms</div></div>
                                </div>
                                <div className="overflow-x-auto">
                                    <table className="w-full border-collapse text-left text-[11.5px]">
                                        <thead>
                                            <tr className="border-b border-[var(--line)] text-[10.5px] uppercase text-[var(--mut)]">
                                                <th className="py-1.5 pr-2">{t('Time')}</th>
                                                <th className="py-1.5 px-2">{t('Seller')}</th>
                                                <th className="py-1.5 px-2">{t('Task')}</th>
                                                <th className="py-1.5 px-2">{t('Status')}</th>
                                                <th className="py-1.5 px-2 text-right">{t('Tokens')}</th>
                                                <th className="py-1.5 pl-2 text-right">{t('Latency')}</th>
                                            </tr>
                                        </thead>
                                        <tbody className="divide-y divide-[var(--line)] tabular-nums">
                                            {(usageData.logs || []).length === 0 ? (
                                                <tr><td colSpan={6} className="py-5 text-center text-[var(--mut)]">{t('No individual calls recorded on this configuration yet.')}</td></tr>
                                            ) : (
                                                usageData.logs.map((l) => (
                                                    <tr key={l.id}>
                                                        <td className="py-1.5 pr-2 whitespace-nowrap text-[var(--mut)]">{l.at}</td>
                                                        <td className="py-1.5 px-2">{l.seller}</td>
                                                        <td className="py-1.5 px-2 font-mono">{l.task_type}</td>
                                                        <td className="py-1.5 px-2"><PillBadge tone={l.status === 'ok' ? 'green' : 'red'}>{l.error_type || l.status}</PillBadge></td>
                                                        <td className="py-1.5 px-2 text-right">{fmtNum(l.input_tokens + l.output_tokens)}</td>
                                                        <td className="py-1.5 pl-2 text-right">{fmtNum(l.latency_ms)} ms</td>
                                                    </tr>
                                                ))
                                            )}
                                        </tbody>
                                    </table>
                                </div>
                            </div>
                        ) : null}
                    </DialogPrimitive.Content>
                </DialogPrimitive.Portal>
            </DialogPrimitive.Root>

            {/* ==================== SELLER LIMITS EDIT DIALOG ==================== */}
            <DialogPrimitive.Root open={Boolean(editingSeller)} onOpenChange={(o) => !o && setEditingSeller(null)}>
                <DialogPrimitive.Portal>
                    <DialogPrimitive.Overlay className="fixed inset-0 z-50 bg-black/50 backdrop-blur-[1px]" />
                    <DialogPrimitive.Content className="fixed left-1/2 top-1/2 z-50 w-[92vw] max-w-md -translate-x-1/2 -translate-y-1/2 rounded-xl border border-[var(--line)] bg-[var(--card)] p-5 shadow-2xl">
                        <DialogPrimitive.Title className="m-0 text-[15px] font-bold text-[var(--ink)]">
                            {t('Seller V2 AI Limits')} — {editingSeller?.name}
                        </DialogPrimitive.Title>
                        <form onSubmit={saveSellerLimits} className="mt-4 space-y-3">
                            <label className="inline-flex items-center gap-2 text-[13px] font-medium cursor-pointer">
                                <input type="checkbox" checked={Boolean(sellerDraft.ai_enabled)} onChange={(e) => setSellerDraft({ ...sellerDraft, ai_enabled: e.target.checked })} />
                                <span>{t('Enable V2 AI for this seller')}</span>
                            </label>
                            <div>
                                <label className="block text-[12px] font-medium mb-1">{t('Daily Run Cap (0 = Unlimited)')}</label>
                                <input type="number" min="0" value={sellerDraft.daily_llm_cap} onChange={(e) => setSellerDraft({ ...sellerDraft, daily_llm_cap: e.target.value })} className="w-full rounded-lg border border-[var(--line)] bg-[var(--bg)] px-3 py-1.5 text-[13px]" />
                            </div>
                            <div>
                                <label className="block text-[12px] font-medium mb-1">{t('Monthly Conversation Cap (0 = Unlimited)')}</label>
                                <input type="number" min="0" value={sellerDraft.monthly_conversation_limit} onChange={(e) => setSellerDraft({ ...sellerDraft, monthly_conversation_limit: e.target.value })} className="w-full rounded-lg border border-[var(--line)] bg-[var(--bg)] px-3 py-1.5 text-[13px]" />
                            </div>
                            <div>
                                <label className="block text-[12px] font-medium mb-1">{t('Monthly Cost Cap (৳, 0 = Unlimited)')}</label>
                                <input type="number" min="0" step="10" value={sellerDraft.monthly_cost_limit_bdt} onChange={(e) => setSellerDraft({ ...sellerDraft, monthly_cost_limit_bdt: e.target.value })} className="w-full rounded-lg border border-[var(--line)] bg-[var(--bg)] px-3 py-1.5 text-[13px]" />
                            </div>
                            <div className="flex justify-end gap-2 pt-3 border-t border-[var(--line)]">
                                <button type="button" onClick={() => setEditingSeller(null)} className="rounded-lg border border-[var(--line)] px-3 py-1.5 text-[12.5px] font-medium text-[var(--mut)]">{t('Cancel')}</button>
                                <button type="submit" disabled={sellerBusy} className="rounded-lg bg-[#411550] px-4 py-1.5 text-[12.5px] font-semibold text-white hover:opacity-95 disabled:opacity-50">
                                    {sellerBusy ? t('Saving...') : t('Save Limits')}
                                </button>
                            </div>
                        </form>
                    </DialogPrimitive.Content>
                </DialogPrimitive.Portal>
            </DialogPrimitive.Root>
        </div>
    );
}
