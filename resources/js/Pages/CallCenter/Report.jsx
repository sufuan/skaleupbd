import { useState } from 'react';
import { router } from '@inertiajs/react';
import CallCenterShell, { useCallCenter } from '@/Components/CallCenter/CallCenterShell';
import { AlertBox, Badge, Card, EmptyState, HelpTip, PageHeader, StatCard, Tabs } from '@/Components/CallCenter/Primitives';
import { ago, d, dur, trDynamic } from '@/Components/CallCenter/helpers';
import { t } from '@/lib/i18n';

function AiReviewTab({ talkedCalls = [], reviewTags = [] }) {
    const { notify } = useCallCenter();
    const [pickedCallId, setPickedCallId] = useState(null);
    const [selectedTags, setSelectedTags] = useState([]);
    const [note, setNote] = useState('');
    const [busy, setBusy] = useState(false);

    const toggleTag = (tag) => {
        setSelectedTags((prev) => (prev.includes(tag) ? prev.filter((x) => x !== tag) : [...prev, tag]));
    };

    const saveReview = () => {
        if (!pickedCallId) {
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
                call_evidence_id: pickedCallId,
                tags: selectedTags,
                note: note.trim(),
            },
            {
                preserveScroll: true,
                onSuccess: () => {
                    setPickedCallId(null);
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

    return (
        <>
            <AlertBox tone="mu" icon="info">
                <b>{t('AI score and recording: coming soon')}</b>
                <div className="cc2-sm">
                    {t('Scores and summaries appear once recording and transcription connect.')}
                </div>
            </AlertBox>

            <div className="cc2-grid2e">
                <Card title={t('Talked calls')}>
                    {talkedCalls.length > 0 ? talkedCalls.map((x) => (
                        <div
                            key={x.id}
                            role="button"
                            tabIndex={0}
                            className="cc2-li"
                            style={{ cursor: 'pointer' }}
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
                                {pickedCallId === x.id ? <Badge tone="in">{t('Selected')}</Badge> : null}
                                <div className="cc2-xs cc2-mut">
                                    {x.staff_name} · {ago(x.ago_minutes)}
                                </div>
                            </div>
                            <span className="cc2-sm">{dur(x.duration_seconds)}</span>
                        </div>
                    )) : (
                        <EmptyState icon="phone" title={t('No talked calls')} />
                    )}
                </Card>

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
                        <button type="button" className="cc2-btn" disabled={busy} onClick={saveReview}>
                            {t('Save review')}
                        </button>
                    </div>
                </Card>
            </div>
        </>
    );
}

export default function Report({ shell, report, review_tags = [] }) {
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
                <AiReviewTab talkedCalls={report?.talked_calls || []} reviewTags={review_tags} />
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
                                {rows.map((r, idx) => (
                                    <tr key={`${r.staff_name}-${idx}`}>
                                        <td data-label={t('Staff')}><b>{r.staff_name}</b></td>
                                        <td data-label={t('Calls')}>{d(r.calls)}</td>
                                        <td data-label={t('Answered')}>{d(r.answered)}</td>
                                        <td data-label={t('Confirmed')}>{d(r.confirmed)}</td>
                                        <td data-label={t('No answer')}>{d(r.no_answer)}</td>
                                        <td data-label={t('Avg delay')}>
                                            {r.avg_delay === null ? '—' : (
                                                <>
                                                    {d(r.avg_delay)} {t('min')}{' '}
                                                    {r.is_late ? <Badge tone="er">{t('Late')}</Badge> : null}
                                                </>
                                            )}
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                </>
            )}
        </CallCenterShell>
    );
}
