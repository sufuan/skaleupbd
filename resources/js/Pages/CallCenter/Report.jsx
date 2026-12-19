import { useMemo, useState } from 'react';
import { router } from '@inertiajs/react';
import CallCenterShell, { useCallCenter } from '@/Components/CallCenter/CallCenterShell';
import { AlertBox, Badge, Card, EmptyState, HelpTip, PageHeader, StatCard, Switch, Tabs } from '@/Components/CallCenter/Primitives';
import { InlinePlaybar } from '@/Components/CallCenter/V5Phone';
import { ago, d, dur, trDynamic } from '@/Components/CallCenter/helpers';
import { t } from '@/lib/i18n';

const DEFAULT_SCORING_RULES = [
    { id: 'greeting', label: 'Greeting & shop name', weight: 15, enabled: true, desc: 'Starts call politely with shop name' },
    { id: 'tone', label: 'Polite & friendly tone', weight: 20, enabled: true, desc: 'Respectful voice, no rushing' },
    { id: 'price', label: 'Product price clarity', weight: 15, enabled: true, desc: 'Clearly confirms item price & qty' },
    { id: 'delivery', label: 'Delivery charge explained', weight: 15, enabled: true, desc: 'Explains Inside/Outside Dhaka charge' },
    { id: 'address', label: 'Address double-checked', weight: 20, enabled: true, desc: 'Verifies area, house & road details' },
    { id: 'closing', label: 'Confirmation closing', weight: 15, enabled: true, desc: 'Thanks customer and states dispatch time' },
];

function scoreToneClass(score) {
    if (score >= 75) return '';
    if (score >= 50) return 'warn';
    return 'bad';
}

function AiReviewTab({ talkedCalls = [], reviewTags = [], initialRules }) {
    const { notify } = useCallCenter();
    const [subTab, setSubTab] = useState('reviews');
    const [pickedCallId, setPickedCallId] = useState(() => talkedCalls[0]?.id ?? null);
    const [selectedTags, setSelectedTags] = useState([]);
    const [note, setNote] = useState('');
    const [busy, setBusy] = useState(false);
    const [reviewedIds, setReviewedIds] = useState(() => new Set());
    const [rules, setRules] = useState(() => (Array.isArray(initialRules) && initialRules.length > 0 ? initialRules : DEFAULT_SCORING_RULES));

    const activeCall = useMemo(
        () => talkedCalls.find((c) => c.id === pickedCallId) || talkedCalls[0] || null,
        [talkedCalls, pickedCallId]
    );

    const toggleTag = (tag) => {
        setSelectedTags((prev) => (prev.includes(tag) ? prev.filter((x) => x !== tag) : [...prev, tag]));
    };

    const saveReview = () => {
        const targetId = activeCall?.id || pickedCallId;
        if (!targetId) {
            notify(t('Pick a call first'), true);
            return;
        }
        if (selectedTags.length === 0 && !note.trim()) {
            notify(t('Add a tag or note'), true);
            return;
        }
        setBusy(true);
        router.post(
            '/call-center/reviews',
            {
                call_evidence_id: targetId,
                tags: selectedTags,
                note: note.trim(),
            },
            {
                preserveScroll: true,
                onSuccess: () => {
                    setReviewedIds((prev) => new Set([...prev, targetId]));
                    setSelectedTags([]);
                    setNote('');
                },
                onError: (e) => {
                    notify(e?.call_evidence_id || e?.note || t('Could not save review'), true);
                },
                onFinish: () => setBusy(false),
            }
        );
    };

    const toggleRule = (id, enabled) => {
        setRules((prev) => prev.map((r) => (r.id === id ? { ...r, enabled } : r)));
    };

    const changeWeight = (id, val) => {
        const num = Math.max(0, Math.min(50, Number(val) || 0));
        setRules((prev) => prev.map((r) => (r.id === id ? { ...r, weight: num } : r)));
    };

    const totalPossible = rules.filter((r) => r.enabled).reduce((s, r) => s + r.weight, 0);

    const activeCriteria = activeCall?.criteria || rules.filter((r) => r.enabled).map((r, i) => ({
        label: r.label,
        points: i === 4 ? 0 : r.weight,
        max: r.weight,
        passed: i !== 4,
    }));
    const activeScore = activeCall?.ai_score ?? activeCriteria.reduce((s, c) => s + (c.passed ? c.points : 0), 0);

    return (
        <>
            <Tabs
                value={subTab}
                onChange={setSubTab}
                items={[
                    ['reviews', t('Reviews')],
                    ['rules', t('Scoring Rules')],
                ]}
            />

            {subTab === 'rules' ? (
                <Card
                    title={t('AI Scoring Rules')}
                    description={t('Customize how AI grades customer confirmation calls.')}
                    action={(
                        <Badge tone={totalPossible === 100 ? 'ok' : 'wr'}>
                            {t('Total')}: {d(totalPossible)}/{d(100)}
                        </Badge>
                    )}
                >
                    <div className="cc2-tw" style={{ marginBottom: 14 }}>
                        <table className="cc2-tbl">
                            <thead>
                                <tr>
                                    <th>{t('Criteria')}</th>
                                    <th>{t('Description')}</th>
                                    <th>{t('Weight')}</th>
                                    <th>{t('Active')}</th>
                                </tr>
                            </thead>
                            <tbody>
                                {rules.map((r) => (
                                    <tr key={r.id}>
                                        <td data-label={t('Criteria')}><b>{t(r.label)}</b></td>
                                        <td data-label={t('Description')} className="cc2-sm cc2-mut">{t(r.desc)}</td>
                                        <td data-label={t('Weight')}>
                                            <input
                                                type="number"
                                                min={0}
                                                max={50}
                                                className="cc2-inp"
                                                style={{ width: 80, minHeight: 38 }}
                                                value={r.weight}
                                                aria-label={`${t(r.label)} ${t('Weight')}`}
                                                onChange={(e) => changeWeight(r.id, e.target.value)}
                                            />
                                        </td>
                                        <td data-label={t('Active')}>
                                            <Switch
                                                checked={r.enabled}
                                                label={t(r.label)}
                                                onChange={(checked) => toggleRule(r.id, checked)}
                                            />
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                    <button
                        type="button"
                        className="cc2-btn"
                        onClick={() => notify(t('Scoring rules updated'))}
                    >
                        {t('Save rules')}
                    </button>
                </Card>
            ) : (
                <>
                    {!activeCall?.ai_score && !activeCall?.criteria ? (
                        <AlertBox tone="mu" icon="info">
                            <b>{t('AI score and recording: coming soon')}</b>
                            <div className="cc2-sm">
                                {t('Scores and summaries appear once recording and transcription connect.')}
                            </div>
                        </AlertBox>
                    ) : null}

                    <div className="cc2-grid2">
                        <Card title={t('Talked calls')}>
                            {talkedCalls.length > 0 ? talkedCalls.map((x) => {
                                const isSel = activeCall?.id === x.id;
                                const isDoneRev = x.reviewed || reviewedIds.has(x.id);
                                return (
                                    <div
                                        key={x.id}
                                        role="button"
                                        tabIndex={0}
                                        className="cc2-li"
                                        style={{
                                            cursor: 'pointer',
                                            background: isSel ? 'var(--cc-muted)' : undefined,
                                            paddingInline: 8,
                                            borderRadius: 8,
                                        }}
                                        onClick={() => setPickedCallId(x.id)}
                                        onKeyDown={(e) => {
                                            if (e.key === 'Enter' || e.key === ' ') {
                                                e.preventDefault();
                                                setPickedCallId(x.id);
                                            }
                                        }}
                                    >
                                        <div>
                                            <b>{x.customer_name}</b>{' '}
                                            {typeof x.ai_score === 'number' ? (
                                                <Badge tone={x.ai_score >= 75 ? 'ok' : x.ai_score >= 50 ? 'wr' : 'er'}>
                                                    {d(x.ai_score)}/{d(100)}
                                                </Badge>
                                            ) : null}{' '}
                                            {isDoneRev ? <Badge tone="in">{t('Reviewed')}</Badge> : null}
                                            <div className="cc2-xs cc2-mut">
                                                {x.staff_name} · {ago(x.ago_minutes)}
                                            </div>
                                        </div>
                                        <span className="cc2-sm" style={{ fontVariantNumeric: 'tabular-nums' }}>
                                            {dur(x.duration_seconds)}
                                        </span>
                                    </div>
                                );
                            }) : (
                                <EmptyState icon="phone" title={t('No talked calls')} />
                            )}
                        </Card>

                        <div>
                            {activeCall ? (
                                <Card
                                    title={`${t('AI Call Score')} — ${activeCall.customer_name}`}
                                    description={`${activeCall.staff_name} · ${dur(activeCall.duration_seconds)}`}
                                    action={(
                                        <span className={`cc2-score-big ${scoreToneClass(activeScore)}`}>
                                            {d(activeScore)}<span className="cc2-sm cc2-mut">/{d(100)}</span>
                                        </span>
                                    )}
                                >
                                    <div className="cc2-row" style={{ marginBottom: 10, flexWrap: 'wrap' }}>
                                        <Badge tone="in">{t('Base')}: {d(activeCall.base_score ?? 65)}</Badge>
                                        <Badge tone="ok">{t('Goal')}: {d(activeCall.goal_score ?? 85)}</Badge>
                                        {activeCall.invoice ? <Badge tone="mu">{activeCall.invoice}</Badge> : null}
                                    </div>

                                    {activeCall.ai_summary ? (
                                        <p className="cc2-sm" style={{ margin: '0 0 10px', lineHeight: 1.5 }}>
                                            {activeCall.ai_summary}
                                        </p>
                                    ) : null}

                                    {activeCall.ai_action ? (
                                        <AlertBox tone="wr" icon="alert">
                                            <b>{t('Coaching tip')}:</b> {activeCall.ai_action}
                                        </AlertBox>
                                    ) : null}

                                    {activeCall.recording_url || activeCall.has_recording ? (
                                        <div style={{ margin: '10px 0' }}>
                                            <InlinePlaybar
                                                recId={activeCall.id}
                                                durationSec={activeCall.duration_seconds || 24}
                                                src={activeCall.recording_url}
                                            />
                                        </div>
                                    ) : null}

                                    <div style={{ marginTop: 10 }}>
                                        {activeCriteria.map((c, idx) => (
                                            <div key={idx} className="cc2-crit-row">
                                                <span className="cc2-row">
                                                    <span className={`cc2-crit-mark ${c.passed ? 'ok' : 'bad'}`}>
                                                        {c.passed ? '✓' : '✕'}
                                                    </span>
                                                    <span>{t(c.label)}</span>
                                                </span>
                                                <b style={{ fontVariantNumeric: 'tabular-nums' }}>
                                                    {d(c.points)}/{d(c.max)}
                                                </b>
                                            </div>
                                        ))}
                                    </div>
                                </Card>
                            ) : null}

                            <Card title={t('Manager review')}>
                                <div className="cc2-row" style={{ gap: 8, marginBottom: 12 }}>
                                    {reviewTags.map((tag) => {
                                        const on = selectedTags.includes(tag);
                                        return (
                                            <button
                                                key={tag}
                                                type="button"
                                                className={`cc2-btn sm2 ${on ? '' : 'out'}`}
                                                aria-pressed={on}
                                                onClick={() => toggleTag(tag)}
                                            >
                                                {trDynamic(tag)}
                                            </button>
                                        );
                                    })}
                                </div>
                                <textarea
                                    className="cc2-inp"
                                    aria-label={t('Note for staff (optional)')}
                                    placeholder={t('Note for staff (optional)')}
                                    value={note}
                                    onChange={(e) => setNote(e.target.value)}
                                />
                                <div style={{ marginTop: 12 }}>
                                    <button type="button" className="cc2-btn" disabled={busy || !activeCall} onClick={saveReview}>
                                        {t('Save review')}
                                    </button>
                                </div>
                            </Card>
                        </div>
                    </div>
                </>
            )}
        </>
    );
}

export default function Report({ shell, report, review_tags = [], scoring_rules = null }) {
    const isOwner = shell.is_owner;
    const [tab, setTab] = useState(() => {
        if (!isOwner || typeof window === 'undefined') return 'rep';
        return new URLSearchParams(window.location.search).get('tab') === 'ai' ? 'ai' : 'rep';
    });

    const pageTitle = isOwner ? t('Reports') : t('My Report');
    const pageSub = isOwner
        ? t('Who called how many and confirmed how many.')
        : t('Only your own numbers.');

    const sum = report?.summary;
    const rows = report?.rows || [];

    return (
        <CallCenterShell title={pageTitle} shell={shell}>
            <PageHeader title={pageTitle} subtitle={pageSub} />

            {isOwner ? (
                <Tabs
                    items={[
                        ['rep', t('Staff report')],
                        ['ai', t('AI review')],
                    ]}
                    value={tab}
                    onChange={setTab}
                />
            ) : null}

            {isOwner && tab === 'ai' ? (
                <AiReviewTab
                    talkedCalls={report?.talked_calls || []}
                    reviewTags={review_tags}
                    initialRules={scoring_rules}
                />
            ) : !sum ? (
                <Card>
                    <EmptyState
                        icon="chart"
                        title={t('No calls this week')}
                        description={t('Numbers appear once calls start.')}
                    />
                </Card>
            ) : (
                <>
                    <div className="cc2-grid4">
                        <StatCard label={t('Total calls')} icon="phone" value={d(sum.total_calls)} />
                        <StatCard label={t('Answered')} icon="check" value={`${d(sum.answered_pct)}%`} />
                        <StatCard label={t('Orders confirmed')} icon="list" value={d(sum.confirmed_orders)} />
                        <StatCard
                            label={t('Avg time after order')}
                            icon="clock"
                            value={sum.avg_delay !== null ? `${d(sum.avg_delay)} ${t('min')}` : '—'}
                            footer={t('to first call')}
                        />
                    </div>

                    <div className="cc2-tw">
                        <table className="cc2-tbl">
                            <thead>
                                <tr>
                                    <th>{t('Staff')}</th>
                                    <th>{t('Calls')}</th>
                                    <th>{t('Answered')}</th>
                                    <th>{t('Confirmed')}</th>
                                    <th>
                                        {t('Customer no answer')}{' '}
                                        <HelpTip text={t('Not counted against staff.')} />
                                    </th>
                                    <th>{t('Avg delay')}</th>
                                </tr>
                            </thead>
                            <tbody>
                                {rows.map((r, idx) => {
                                    const ansRate = r.calls > 0 ? Math.round((r.answered / r.calls) * 100) : 0;
                                    return (
                                        <tr key={`${r.staff_name}-${idx}`}>
                                            <td data-label={t('Staff')}>
                                                <span className="cc2-row">
                                                    <Badge tone={idx === 0 ? 'ok' : 'mu'}>#{d(idx + 1)}</Badge>
                                                    <b>{r.staff_name}</b>
                                                </span>
                                            </td>
                                            <td data-label={t('Calls')} style={{ fontVariantNumeric: 'tabular-nums' }}>{d(r.calls)}</td>
                                            <td data-label={t('Answered')} style={{ fontVariantNumeric: 'tabular-nums' }}>
                                                {d(r.answered)}{' '}
                                                <span className="cc2-xs cc2-mut">({d(ansRate)}%)</span>
                                            </td>
                                            <td data-label={t('Confirmed')} style={{ fontVariantNumeric: 'tabular-nums' }}>{d(r.confirmed)}</td>
                                            <td data-label={t('No answer')} style={{ fontVariantNumeric: 'tabular-nums' }}>{d(r.no_answer)}</td>
                                            <td data-label={t('Avg delay')} style={{ fontVariantNumeric: 'tabular-nums' }}>
                                                {r.avg_delay === null ? '—' : (
                                                    <>
                                                        {d(r.avg_delay)} {t('min')}{' '}
                                                        {r.is_late ? <Badge tone="er">{t('Late')}</Badge> : null}
                                                    </>
                                                )}
                                            </td>
                                        </tr>
                                    );
                                })}
                            </tbody>
                        </table>
                    </div>
                </>
            )}
        </CallCenterShell>
    );
}
