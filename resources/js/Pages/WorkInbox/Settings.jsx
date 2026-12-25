import { useState } from 'react';
import { router } from '@inertiajs/react';
import { Save, SlidersHorizontal } from 'lucide-react';
import { Badge } from '@/Components/shadcn/badge';
import { Button } from '@/Components/shadcn/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/Components/shadcn/card';
import { Input } from '@/Components/shadcn/input';
import { t } from '@/lib/i18n';
import { toLocaleDigits } from '@/lib/money';
import WorkInboxShell from './WorkInboxShell';

export default function Settings({
    groups = [],
    toggles = { notify_new: true, notify_overdue: true, auto_close: true, my_work_enabled: false },
    staff = [],
    priorities = {},
    assignees = {},
}) {
    const safeGroups = Array.isArray(groups) ? groups : [];
    const safeStaff = Array.isArray(staff) ? staff : [];

    const [ruleState, setRuleState] = useState(() => {
        const init = {};
        safeGroups.forEach((g) => {
            (g.rules || []).forEach((r) => {
                init[r.key] = {
                    enabled: !!r.enabled,
                    value: r.value,
                    unit: r.unit,
                    priority: r.priority,
                    push: !!r.push,
                    assign: r.assign,
                    assign_user: r.assign_user || '',
                };
            });
        });
        return init;
    });

    const [toggleState, setToggleState] = useState(toggles);
    const [saving, setSaving] = useState(false);

    const updateRule = (key, patch) => {
        setRuleState((prev) => ({
            ...prev,
            [key]: { ...prev[key], ...patch },
        }));
    };

    const saveAll = (e) => {
        e.preventDefault();
        setSaving(true);
        router.post(
            '/work-inbox/settings',
            { rules: ruleState, toggles: toggleState },
            {
                preserveScroll: true,
                onFinish: () => setSaving(false),
            },
        );
    };

    return (
        <WorkInboxShell
            title="Work Inbox Rules & Settings"
            subtitle="Configure which operational issues automatically create alerts, their urgency, and who receives them."
            active="settings"
            actions={
                <Button type="button" size="sm" disabled={saving} onClick={saveAll}>
                    <Save className="h-4 w-4" />
                    <span>{saving ? t('Saving...') : t('Save Settings')}</span>
                </Button>
            }
        >
            <form onSubmit={saveAll} className="space-y-5">
                {/* Global Toggles */}
                <Card>
                    <CardHeader>
                        <div className="flex items-start justify-between gap-3">
                            <div>
                                <CardTitle>{t('General Behavior')}</CardTitle>
                                <CardDescription className="mt-1">
                                    {t('Control notifications, automatic resolution, and the personal My Work view.')}
                                </CardDescription>
                            </div>
                            <SlidersHorizontal className="h-5 w-5 text-primary shrink-0" />
                        </div>
                    </CardHeader>
                    <CardContent className="grid grid-cols-1 gap-3 md:grid-cols-2">
                        {[
                            { key: 'notify_new', label: 'Notify on new alerts', desc: 'Send an in-app notification when a rule creates a new work item.' },
                            { key: 'notify_overdue', label: 'Notify when overdue', desc: 'Alert the team when an open work item passes its target time.' },
                            { key: 'auto_close', label: 'Auto-close resolved items', desc: 'Automatically close system alerts once the underlying issue is fixed.' },
                            { key: 'my_work_enabled', label: 'Enable My Work tab for staff', desc: 'Show the personal My Work queue for team members.' },
                        ].map((item) => (
                            <label
                                key={item.key}
                                className="flex items-start justify-between gap-3 rounded-xl border border-border bg-card p-3.5 cursor-pointer hover:border-primary/30"
                            >
                                <div className="space-y-0.5">
                                    <div className="text-sm font-semibold text-foreground">{t(item.label)}</div>
                                    <div className="text-xs text-muted-foreground">{t(item.desc)}</div>
                                </div>
                                <input
                                    type="checkbox"
                                    checked={!!toggleState[item.key]}
                                    onChange={(e) => setToggleState((prev) => ({ ...prev, [item.key]: e.target.checked }))}
                                    className="mt-1 h-4 w-4 accent-[#411550]"
                                />
                            </label>
                        ))}
                    </CardContent>
                </Card>

                {/* Grouped Rules */}
                {safeGroups.map((g) => (
                    <Card key={g.key}>
                        <CardHeader>
                            <div className="flex items-center justify-between gap-2">
                                <CardTitle>{t(g.label)}</CardTitle>
                                <Badge variant="outline">
                                    {toLocaleDigits(g.count)} {t('rules')}
                                </Badge>
                            </div>
                        </CardHeader>
                        <CardContent className="space-y-3">
                            {(g.rules || []).map((r) => {
                                const st = ruleState[r.key] || r;
                                return (
                                    <div
                                        key={r.key}
                                        className={`rounded-xl border p-3.5 space-y-3 transition-colors ${
                                            st.enabled ? 'border-border bg-card' : 'border-border/60 bg-muted/30 opacity-80'
                                        }`}
                                    >
                                        <div className="flex items-start justify-between gap-3">
                                            <div className="space-y-1 min-w-0">
                                                <div className="flex flex-wrap items-center gap-2">
                                                    <span className="text-xs font-bold text-primary tabular-nums">
                                                        #{toLocaleDigits(r.num)}
                                                    </span>
                                                    <span className="text-sm font-semibold text-foreground">{t(r.name)}</span>
                                                    <Badge variant={r.has_evaluator ? 'success' : 'muted'}>
                                                        {r.has_evaluator ? t('Auto-monitored') : t('Manual only')}
                                                    </Badge>
                                                </div>
                                                <p className="text-xs text-muted-foreground">{t(r.desc)}</p>
                                            </div>
                                            <input
                                                type="checkbox"
                                                checked={!!st.enabled}
                                                onChange={(e) => updateRule(r.key, { enabled: e.target.checked })}
                                                className="mt-1 h-4 w-4 accent-[#411550] shrink-0"
                                                aria-label={t(r.name)}
                                            />
                                        </div>

                                        {st.enabled && (
                                            <div className="grid grid-cols-1 gap-2 sm:grid-cols-2 lg:grid-cols-4 pt-2 border-t border-border">
                                                {!r.immediate && (
                                                    <div className="flex items-center gap-1.5">
                                                        <Input
                                                            type="number"
                                                            min="1"
                                                            value={st.value}
                                                            onChange={(e) => updateRule(r.key, { value: Number(e.target.value) })}
                                                            className="h-8 w-20 text-xs"
                                                        />
                                                        <select
                                                            value={st.unit}
                                                            onChange={(e) => updateRule(r.key, { unit: e.target.value })}
                                                            className="h-8 flex-1 rounded-md border border-input bg-card px-2 text-xs text-foreground"
                                                        >
                                                            <option value="minutes">{t('Minutes')}</option>
                                                            <option value="hours">{t('Hours')}</option>
                                                            <option value="days">{t('Days')}</option>
                                                        </select>
                                                    </div>
                                                )}

                                                <select
                                                    value={st.priority}
                                                    onChange={(e) => updateRule(r.key, { priority: e.target.value })}
                                                    className="h-8 rounded-md border border-input bg-card px-2 text-xs text-foreground"
                                                >
                                                    {Object.entries(priorities).map(([pk, pl]) => (
                                                        <option key={pk} value={pk}>
                                                            {t(pl)}
                                                        </option>
                                                    ))}
                                                </select>

                                                <select
                                                    value={st.assign}
                                                    onChange={(e) => updateRule(r.key, { assign: e.target.value })}
                                                    className="h-8 rounded-md border border-input bg-card px-2 text-xs text-foreground"
                                                >
                                                    {Object.entries(assignees).map(([ak, al]) => (
                                                        <option key={ak} value={ak}>
                                                            {t(al)}
                                                        </option>
                                                    ))}
                                                </select>

                                                {st.assign === 'staff' && (
                                                    <select
                                                        value={st.assign_user || ''}
                                                        onChange={(e) => updateRule(r.key, { assign_user: e.target.value })}
                                                        className="h-8 rounded-md border border-input bg-card px-2 text-xs text-foreground"
                                                    >
                                                        <option value="">{t('Choose staff')}</option>
                                                        {safeStaff.map((u) => (
                                                            <option key={u.id} value={u.id}>
                                                                {u.name}
                                                            </option>
                                                        ))}
                                                    </select>
                                                )}
                                            </div>
                                        )}
                                    </div>
                                );
                            })}
                        </CardContent>
                    </Card>
                ))}

                <div className="flex justify-end">
                    <Button type="submit" disabled={saving}>
                        <Save className="h-4 w-4" />
                        <span>{saving ? t('Saving...') : t('Save All Settings')}</span>
                    </Button>
                </div>
            </form>
        </WorkInboxShell>
    );
}
