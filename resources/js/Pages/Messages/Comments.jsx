import { useEffect, useMemo, useRef, useState } from 'react';
import { Head, Link, router } from '@inertiajs/react';
import {
    Bot,
    CheckCheck,
    ExternalLink,
    Eye,
    EyeOff,
    MessageCircle,
    MessageSquarePlus,
    Search,
    Settings,
    ShieldAlert,
    Sparkles,
    ThumbsUp,
    Trash2,
} from 'lucide-react';
import { confirmDialog } from '@/lib/confirm';
import AppLayout from '@/Layouts/AppLayout';
import {
    Button,
    EmptyState,
    PageHeader,
    SelectInput,
    StatCard,
    StatusBadge,
} from '@/Components/UI/DesignSystem';
import { t } from '@/lib/i18n';
import { filterComments } from './messagesHelpers';

const CH = {
    facebook: { label: 'Facebook', tone: 'info', avatar: '#411550' },
    instagram: { label: 'Instagram', tone: 'plum', avatar: '#be185d' },
};

const STATUS = {
    awaiting: { label: 'Awaiting reply', tone: 'warn' },
    replied: { label: 'Replied', tone: 'ok' },
    private_sent: { label: 'Private reply sent', tone: 'info' },
    hidden: { label: 'Hidden', tone: 'neutral' },
    done: { label: 'No reply needed', tone: 'neutral' },
};

function DraftReply({ reply }) {
    const [editing, setEditing] = useState(false);
    const [body, setBody] = useState(reply.body);
    const isFlagged = reply.status === 'flagged';

    return (
        <div className={`msg-draft-card ${isFlagged ? 'is-flagged' : ''}`.trim()}>
            <div className="flex flex-wrap items-center gap-2">
                <Bot size={14} style={{ color: isFlagged ? 'var(--bad)' : 'var(--sn-acc)' }} aria-hidden="true" />
                <strong className="text-[13px] text-[var(--ink)]">{t('AI Draft')}</strong>
                {isFlagged ? (
                    <StatusBadge label={t('Money figures did not match - check before sending')} tone="bad" />
                ) : (
                    <StatusBadge label={t('Draft ready')} tone="warn" />
                )}
            </div>

            {isFlagged && (
                <div className="msg-guard-alert">
                    <ShieldAlert size={14} className="shrink-0 mt-0.5" aria-hidden="true" />
                    <span>{t('Money Guard blocked auto-reply on this comment — verify price before sending publicly.')}</span>
                </div>
            )}

            {editing ? (
                <textarea
                    rows={3}
                    value={body}
                    onChange={(e) => setBody(e.target.value)}
                    className="sn-input my-2 !h-auto"
                    aria-label={t('Edit comment reply')}
                />
            ) : (
                <p className="my-2 text-[13.5px] leading-relaxed text-[var(--ink)]">{reply.body}</p>
            )}

            <div className="mb-2.5 text-[12px] text-[var(--mut)]">
                {t('Rule')}: <strong className="text-[var(--ink)]">{reply.rule}</strong> ·{' '}
                {t('comments are a public place - check before sending')} ·{' '}
                <Link href="/settings?group=ai" className="font-bold text-[var(--acc-ink)] hover:underline">
                    {t('Settings')}
                </Link>
            </div>

            <div className="flex flex-wrap gap-2">
                <Button
                    variant="primary"
                    size="sm"
                    onClick={() => router.post(`/messages/comment-replies/${reply.id}/approve`, editing ? { body } : {}, { preserveScroll: true })}
                >
                    {t('Approve & Send')}
                </Button>
                <Button variant="secondary" size="sm" onClick={() => setEditing(!editing)}>
                    {editing ? t('Done editing') : t('Edit')}
                </Button>
                <Button
                    variant="ghost"
                    size="sm"
                    onClick={() => router.post(`/messages/comment-replies/${reply.id}/reject`, {}, { preserveScroll: true })}
                >
                    {t('Reject')}
                </Button>
            </div>
        </div>
    );
}

function CommentCard({ c, shop_name }) {
    const [replyOpen, setReplyOpen] = useState(false);
    const [replyText, setReplyText] = useState('');
    const ch = CH[c.channel] || CH.facebook;
    const st = STATUS[c.status] || STATUS.awaiting;
    const drafts = (c.replies || []).filter((r) => r.status === 'draft' || r.status === 'flagged');
    const sent = (c.replies || []).filter((r) => r.status === 'sent');
    const post = (url, data = {}) => router.post(url, data, { preserveScroll: true });

    return (
        <article className={`sn-card transition ${c.status === 'hidden' ? 'opacity-65' : ''}`.trim()}>
            <div className="flex items-start gap-3">
                <div
                    className="flex h-9 w-9 shrink-0 items-center justify-center rounded-full text-[14px] font-extrabold text-white"
                    style={{ background: ch.avatar }}
                >
                    {c.author_name.charAt(0).toUpperCase()}
                </div>

                <div className="min-w-0 flex-1">
                    <div className="flex flex-wrap items-center gap-2">
                        <strong className="text-[14px] text-[var(--ink)]">{c.author_name}</strong>
                        <StatusBadge label={ch.label} tone={ch.tone} dot={false} />
                        <span className="text-[12px] text-[var(--mut)]">{c.post_label} · {c.time}</span>
                        <span className="ml-auto">
                            <StatusBadge label={t(st.label)} tone={st.tone} />
                        </span>
                    </div>

                    <p className="mt-2 text-[14px] leading-relaxed text-[var(--ink)]">"{c.body}"</p>

                    {sent.map((r) => (
                        <div key={r.id} className="msg-comment-reply">
                            <div className="flex flex-wrap items-center gap-1.5">
                                <strong>{shop_name}</strong>
                                <span className="text-[11.5px] text-[var(--mut)]">({t('your Page')})</span>
                                {r.rule && (
                                    <StatusBadge label={t('AI replied')} tone="plum" dot={false} />
                                )}
                            </div>
                            <div className="mt-1">{r.body}</div>
                            {r.rule && (
                                <div className="mt-1.5 text-[11.5px] text-[var(--mut)]">
                                    {t('Rule')}: <strong className="text-[var(--ink)]">{r.rule}</strong> ·{' '}
                                    <Link href="/settings?group=ai" className="font-bold text-[var(--acc-ink)] hover:underline">
                                        {t('See the rule in Settings')}
                                    </Link>
                                </div>
                            )}
                        </div>
                    ))}

                    {c.private_reply_body && (
                        <div className="msg-comment-private">
                            <span>
                                {t('Private reply sent')} · "{c.private_reply_body}"
                            </span>
                            <Link
                                href={c.conversation_id ? `/messages/inbox?c=${c.conversation_id}` : '/messages/inbox'}
                                className="inline-flex items-center gap-1 font-bold underline"
                            >
                                <span>{t('Open in Inbox')}</span>
                                <ExternalLink size={12} aria-hidden="true" />
                            </Link>
                        </div>
                    )}

                    {c.hidden_by_ai && (
                        <div className="mt-2 rounded-lg border border-[var(--warn-line)] bg-[var(--warn-bg)] px-3 py-2 text-[12px] font-semibold text-[var(--warn)]">
                            {t('The AI hid this - spam pattern matched · unhide it if it is wrong')} ·{' '}
                            <Link href="/messages/activity" className="underline font-bold">
                                {t('See it in AI Activity')}
                            </Link>
                        </div>
                    )}

                    {drafts.map((r) => (
                        <DraftReply key={r.id} reply={r} />
                    ))}

                    <div className="mt-3 flex flex-wrap gap-2">
                        {c.status === 'awaiting' && drafts.length === 0 && (
                            <Button
                                variant="primary"
                                size="sm"
                                onClick={() => post(`/messages/comments/${c.id}/ai-draft`)}
                            >
                                <Sparkles size={13} aria-hidden="true" />
                                <span>{t('AI Draft')}</span>
                            </Button>
                        )}
                        <Button variant="secondary" size="sm" onClick={() => setReplyOpen(!replyOpen)}>
                            <MessageSquarePlus size={13} aria-hidden="true" />
                            <span>{t('Reply')}</span>
                        </Button>
                        {c.private_reply_at ? (
                            <Button variant="secondary" size="sm" disabled>
                                {t('Private reply sent')}
                            </Button>
                        ) : (
                            <Button
                                variant="secondary"
                                size="sm"
                                onClick={() => post(`/messages/comments/${c.id}/private-reply`)}
                            >
                                {t('Private Reply')}
                            </Button>
                        )}
                        <Button
                            variant="secondary"
                            size="sm"
                            onClick={() => post(`/messages/comments/${c.id}/like`)}
                        >
                            <ThumbsUp size={13} aria-hidden="true" />
                            <span>{c.liked ? t('Liked') : t('Like')}</span>
                        </Button>
                        <Button
                            variant="secondary"
                            size="sm"
                            onClick={() => post(`/messages/comments/${c.id}/hide`)}
                        >
                            {c.status === 'hidden' ? <Eye size={13} aria-hidden="true" /> : <EyeOff size={13} aria-hidden="true" />}
                            <span>{c.status === 'hidden' ? t('Unhide') : t('Hide')}</span>
                        </Button>
                        <Button
                            variant="ghost"
                            size="sm"
                            onClick={async () => {
                                if (await confirmDialog(t('Delete this comment?'))) {
                                    router.delete(`/messages/comments/${c.id}`, { preserveScroll: true });
                                }
                            }}
                        >
                            <Trash2 size={13} aria-hidden="true" />
                            <span>{t('Delete')}</span>
                        </Button>
                        <Button
                            variant="ghost"
                            size="sm"
                            onClick={() => post(`/messages/comments/${c.id}/done`)}
                        >
                            <CheckCheck size={13} aria-hidden="true" />
                            <span>{t('Done - no reply needed')}</span>
                        </Button>
                    </div>

                    {replyOpen && (
                        <div className="mt-3 rounded-xl border border-[var(--line)] bg-[var(--track-bg)] p-3">
                            <textarea
                                rows={2}
                                value={replyText}
                                onChange={(e) => setReplyText(e.target.value)}
                                placeholder={t('Write your reply...')}
                                aria-label={t('Public comment reply')}
                                className="sn-input !h-auto"
                            />
                            <div className="mt-2 flex flex-wrap gap-2">
                                <Button
                                    variant="primary"
                                    size="sm"
                                    onClick={() => {
                                        if (!replyText.trim()) return;
                                        post(`/messages/comments/${c.id}/reply`, { body: replyText });
                                        setReplyOpen(false);
                                        setReplyText('');
                                    }}
                                >
                                    {t('Send reply')}
                                </Button>
                                <Button variant="ghost" size="sm" onClick={() => setReplyOpen(false)}>
                                    {t('Cancel')}
                                </Button>
                            </div>
                        </div>
                    )}
                </div>
            </div>
        </article>
    );
}

export default function Comments({ comments = [], counts = {}, posts = [], shop_name }) {
    const [channel, setChannel] = useState('all');
    const [status, setStatus] = useState('all');
    const [post, setPost] = useState('all');
    const [search, setSearch] = useState('');
    const pollingRef = useRef(false);

    useEffect(() => {
        const id = setInterval(() => {
            if (pollingRef.current) return;
            const activeTag = typeof document !== 'undefined' ? document.activeElement?.tagName : '';
            if (activeTag === 'TEXTAREA' || activeTag === 'INPUT') return;
            pollingRef.current = true;
            router.reload({
                only: ['comments', 'counts', 'posts'],
                preserveState: true,
                preserveScroll: true,
                onFinish: () => {
                    pollingRef.current = false;
                },
            });
        }, 15000);
        return () => clearInterval(id);
    }, []);

    const list = useMemo(
        () => filterComments(comments, { channel, status, post, search }),
        [comments, channel, status, post, search],
    );

    const statusOptions = [
        ['all', t('All')],
        ['awaiting', t('Awaiting reply')],
        ['replied', t('Replied')],
        ['private_sent', t('Private reply sent')],
        ['hidden', t('Hidden')],
        ['done', t('No reply needed')],
    ];

    return (
        <AppLayout title={t('Comments')}>
            <Head title={t('Comments')} />
            <div className="msg-pg">
                <PageHeader
                    title={t('Comments')}
                    subtitle={t('All Facebook and Instagram post comments in one place. No bargaining in public comments - a price question gets the fixed answer and is brought to the Inbox by Private Reply, bargaining happens there.')}
                    action={
                        <>
                            <Link href="/messages/inbox" className="sn-btn sn-btn-sm">
                                <MessageCircle size={14} aria-hidden="true" />
                                <span>{t('Inbox')}</span>
                            </Link>
                            <Link href="/messages/activity" className="sn-btn sn-btn-sm">
                                <Bot size={14} aria-hidden="true" />
                                <span>{t('AI Activity')}</span>
                            </Link>
                            <Link href="/settings?group=ai" className="sn-btn sn-btn-pri sn-btn-sm">
                                <Settings size={14} aria-hidden="true" />
                                <span>{t('AI Auto Reply')}</span>
                            </Link>
                        </>
                    }
                />

                <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-4">
                    <StatCard
                        label={t('Today')}
                        value={Number(counts.today || 0).toLocaleString('en-IN')}
                        sub={t('comments came in')}
                        icon={MessageCircle}
                    />
                    <StatCard
                        label={t('Awaiting reply')}
                        value={Number(counts.awaiting || 0).toLocaleString('en-IN')}
                        sub={t('reply left')}
                        icon={Sparkles}
                    />
                    <StatCard
                        label={t('Handled by AI')}
                        value={Number(counts.ai_handled || 0).toLocaleString('en-IN')}
                        sub={t('handled by AI')}
                        icon={Bot}
                    />
                    <Link
                        href="/settings?group=ai"
                        className="sn-stat group border-[var(--line)] transition hover:border-[var(--sn-acc)] no-underline"
                    >
                        <div className="sn-stat-top">
                            <span className="sn-stat-lbl">{t('Rule Brain')}</span>
                            <Settings size={16} className="text-[var(--acc-ink)]" aria-hidden="true" />
                        </div>
                        <div className="mt-1 text-[16px] font-extrabold text-[var(--acc-ink)] group-hover:underline">
                            {t('AI Auto Reply')}
                        </div>
                        <div className="sn-stat-sub">{t('Rule Brain settings - what the AI answers')}</div>
                    </Link>
                </div>

                {/* Filters */}
                <div className="sn-card !p-3.5 space-y-2.5">
                    <div className="flex flex-wrap items-center gap-2">
                        <div className="msg-filter-pills">
                            {[['all', t('All')], ['facebook', 'Facebook'], ['instagram', 'Instagram']].map(([v, l]) => (
                                <button
                                    key={v}
                                    type="button"
                                    className={`msg-filter-btn ${channel === v ? 'is-act' : ''}`}
                                    onClick={() => setChannel(v)}
                                >
                                    {l}
                                </button>
                            ))}
                        </div>

                        <div className="relative flex-1 min-w-[200px]">
                            <Search size={14} className="pointer-events-none absolute left-3 top-1/2 -translate-y-1/2 text-[var(--mut)]" aria-hidden="true" />
                            <input
                                type="search"
                                value={search}
                                onChange={(e) => setSearch(e.target.value)}
                                placeholder={t('Search comments or author...')}
                                aria-label={t('Search comments')}
                                className="sn-input !pl-8 !min-h-[36px] !text-[12.5px]"
                            />
                        </div>

                        <SelectInput
                            value={post}
                            onChange={(e) => setPost(e.target.value)}
                            aria-label={t('Filter by post')}
                            className="!w-auto min-w-[200px] max-w-full !min-h-[36px]"
                        >
                            <option value="all">{t('All posts')}</option>
                            {posts.map((p) => (
                                <option key={p} value={p}>{p}</option>
                            ))}
                        </SelectInput>
                    </div>

                    <div className="msg-filter-pills">
                        {statusOptions.map(([v, l]) => (
                            <button
                                key={v}
                                type="button"
                                className={`msg-filter-btn ${status === v ? 'is-act' : ''}`}
                                onClick={() => setStatus(v)}
                            >
                                {l}
                            </button>
                        ))}
                    </div>
                </div>

                {/* Comment Cards */}
                <div className="space-y-3">
                    {list.map((c) => (
                        <CommentCard key={c.id} c={c} shop_name={shop_name} />
                    ))}
                    {list.length === 0 && (
                        <div className="sn-card">
                            <EmptyState
                                icon={MessageCircle}
                                title={t('No comments in this filter.')}
                                description={comments.length === 0
                                    ? t('Comments from your connected Facebook and Instagram posts will appear here.')
                                    : t('Try clearing the status or post filter to see all comments.')}
                                action={
                                    (status !== 'all' || channel !== 'all' || post !== 'all' || search) && (
                                        <Button
                                            size="sm"
                                            onClick={() => {
                                                setChannel('all');
                                                setStatus('all');
                                                setPost('all');
                                                setSearch('');
                                            }}
                                        >
                                            {t('Reset filters')}
                                        </Button>
                                    )
                                }
                            />
                        </div>
                    )}
                </div>
            </div>
        </AppLayout>
    );
}
