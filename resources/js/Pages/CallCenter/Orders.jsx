import { useMemo, useState } from 'react';
import { Link, router } from '@inertiajs/react';
import CallCenterShell, { useCallCenter } from '@/Components/CallCenter/CallCenterShell';
import { AlertBox, Badge, Card, ConfirmDialog, EmptyState, Icon, PageHeader, Switch, Tabs } from '@/Components/CallCenter/Primitives';
import { ago, d } from '@/Components/CallCenter/helpers';
import { t } from '@/lib/i18n';

const KEY_OPTIONS = [
    ['confirm', 'Order will be confirmed'],
    ['tag', 'Only add a tag'],
    ['agent', 'Transfer to staff'],
    ['none', 'Do nothing'],
];

function statusLabelForOrder(row) {
    if (row.state === 'done') return t('Confirmed');
    if (row.state === 'owner') return t('With owner');
    if (row.category === 'nocall') return row.late ? t('Late, not called') : t('To call');
    return `${t('Retry')} ${d(row.tries)}/${d(3)}`;
}

function noteForOrder(row) {
    if (row.state === 'done') {
        return row.first_call_delay !== null
            ? t(':min min to first call', { min: d(row.first_call_delay) })
            : '';
    }
    if (row.state === 'owner') return t('3 tries, no answer');
    if (row.category === 'nocall') return `${t('Ordered')} ${ago(row.age_minutes)}`;
    return t('Customer did not answer');
}

function actionBadgeLabel(action) {
    if (action === 'confirm') return t('Order will be confirmed');
    if (action === 'tag') return t('Only add a tag');
    if (action === 'agent') return t('Transfer to staff');
    return t('Do nothing');
}

function AutoCallTab({ auto, orders }) {
    const { shell, notify } = useCallCenter();
    const canCall = !shell.block_reason;
    const [announcement, setAnnouncement] = useState(auto.announcement || '');
    const [selectedIds, setSelectedIds] = useState([]);
    const [confirmBatch, setConfirmBatch] = useState(false);
    const [busyBatch, setBusyBatch] = useState(false);
    const [liveRun, setLiveRun] = useState(null); // { queue: [...], cursor: 0, phase: 'calling'|'key'|'done' }
    const [recentRuns, setRecentRuns] = useState(() => auto.recent_runs || []);
    const [repOverride, setRepOverride] = useState(null);

    const waitingOrders = useMemo(
        () => orders.filter((o) => o.state !== 'done' && o.state !== 'owner'),
        [orders]
    );

    const allSelected = waitingOrders.length > 0 && waitingOrders.every((o) => selectedIds.includes(o.id));

    const toggleAll = (checked) => {
        setSelectedIds(checked ? waitingOrders.map((o) => o.id) : []);
    };

    const toggleOne = (id, checked) => {
        setSelectedIds((prev) => (checked ? [...new Set([...prev, id])] : prev.filter((x) => x !== id)));
    };

    const saveSetting = (payload) => {
        router.post('/call-center/auto/settings', payload, { preserveScroll: true });
    };

    const askStartAuto = () => {
        if (shell.block_reason) {
            notify(shell.block_reason, true);
            return;
        }
        if (!shell.is_admin && shell.minutes < selectedIds.length) {
            notify(t('Not enough balance'), true);
            return;
        }
        setConfirmBatch(true);
    };

    const runAuto = () => {
        setBusyBatch(true);
        router.post(
            '/call-center/auto/run',
            { order_ids: selectedIds },
            {
                preserveScroll: true,
                onSuccess: () => {
                    setSelectedIds([]);
                    setConfirmBatch(false);
                },
                onFinish: () => setBusyBatch(false),
            }
        );
    };

    const rep = repOverride || auto.today_report || { total: 0, talked: 0, confirmed: 0, retry: 0 };

    return (
        <>
            <Card title={t('Auto-call new orders')}>
                <div className="cc2-row cc2-spb">
                    <div className="cc2-sm cc2-mut" style={{ maxWidth: 520 }}>
                        {auto.enabled
                            ? t('On: customers hear the confirmation message. First free staff gets the order.')
                            : t('Off: new orders are not called.')}
                        {!canCall ? <div className="cc2-err">{shell.block_reason}</div> : null}
                    </div>
                    <Switch
                        checked={auto.enabled}
                        disabled={!canCall && !auto.enabled}
                        label={t('Auto-call new orders')}
                        onChange={(checked) => saveSetting({ auto_call_enabled: checked })}
                    />
                </div>
            </Card>

            <Card title={t('When the customer presses a key')}>
                {[
                    ['auto_key1_action', d(1), auto.key1_action],
                    ['auto_key2_action', d(2), auto.key2_action],
                ].map(([field, digitLabel, currentVal]) => (
                    <div key={field} className="cc2-row" style={{ margin: '10px 0' }}>
                        <span>{t('Customer')}</span>
                        <span className="cc2-key-pill">
                            <Icon name="phone" size={11} /> {t('Key')} {digitLabel}
                        </span>
                        <span>{t('presses')} →</span>
                        <select
                            className="cc2-inp"
                            style={{ maxWidth: 260 }}
                            value={currentVal}
                            aria-label={`${t('Customer')} ${digitLabel} ${t('presses')}`}
                            onChange={(e) => saveSetting({ [field]: e.target.value })}
                        >
                            {KEY_OPTIONS.map(([val, lbl]) => (
                                <option key={val} value={val}>{t(lbl)}</option>
                            ))}
                        </select>
                    </div>
                ))}
                <div className="cc2-sm cc2-mut" style={{ marginTop: 6 }}>
                    {t('If the customer does not answer, it is not counted against staff.')}
                </div>
            </Card>

            <Card title={t('What the customer hears')}>
                <textarea
                    className="cc2-inp"
                    maxLength={1000}
                    aria-label={t('What the customer hears')}
                    value={announcement}
                    onChange={(e) => setAnnouncement(e.target.value)}
                    onBlur={() => {
                        if (announcement !== (auto.announcement || '')) {
                            saveSetting({ auto_announcement: announcement });
                        }
                    }}
                />
                <div className="cc2-xs cc2-mut">{d(announcement.length)}/{d(1000)}</div>
                <div className="cc2-row" style={{ marginTop: 12 }}>
                    <Badge tone="mu">{t('Coming soon')}</Badge>
                    <button type="button" className="cc2-btn sm2 out" disabled>
                        {t('Upload recording')}
                    </button>
                    <button type="button" className="cc2-btn sm2 out" disabled>
                        {t('Record in browser')}
                    </button>
                </div>
            </Card>

            {liveRun ? (
                <Card
                    title={liveRun.phase === 'done' ? t('Auto-call run finished') : t('Auto-calling in progress')}
                    description={`${d(liveRun.queue.filter((x) => x.stepStatus === 'done').length)}/${d(liveRun.queue.length)} ${t('completed')}`}
                    action={liveRun.phase === 'done' ? (
                        <button type="button" className="cc2-btn sm2 out" onClick={() => setLiveRun(null)}>
                            {t('Close')}
                        </button>
                    ) : null}
                >
                    {liveRun.queue.map((item) => (
                        <div key={item.id} className={`cc2-run-step ${item.stepStatus === 'calling' ? 'active' : ''}`}>
                            <div style={{ flex: 1, minWidth: 0 }}>
                                <div className="cc2-row">
                                    <b>{item.customer_name}</b>
                                    <Badge tone="mu">{item.invoice}</Badge>
                                    <span className="cc2-xs cc2-mut">{item.customer_phone}</span>
                                </div>
                                {item.stepStatus === 'done' ? (
                                    <div className="cc2-xs cc2-mut" style={{ marginTop: 4 }}>
                                        {t('Pressed Key')} {d(item.keyPressed)} → <b>{item.resultText}</b>
                                    </div>
                                ) : null}
                            </div>
                            {item.stepStatus === 'calling' ? (
                                <Badge tone="in">{t('Calling…')}</Badge>
                            ) : item.stepStatus === 'done' ? (
                                <Badge tone="ok">{t('Done')}</Badge>
                            ) : (
                                <Badge tone="mu">{t('Queued')}</Badge>
                            )}
                        </div>
                    ))}
                </Card>
            ) : null}

            <Card
                title={t('Auto-call selected orders')}
                description={t('Pick orders; calls go one by one.')}
            >
                {waitingOrders.length > 0 ? (
                    <>
                        <label className="cc2-row" style={{ marginBottom: 10, cursor: 'pointer', minHeight: 44 }}>
                            <input
                                type="checkbox"
                                style={{ width: 18, height: 18 }}
                                checked={allSelected}
                                onChange={(e) => toggleAll(e.target.checked)}
                            />
                            <b>{t('Select all')}</b>
                        </label>
                        {waitingOrders.map((o) => (
                            <label key={o.id} className="cc2-li" style={{ cursor: 'pointer' }}>
                                <span className="cc2-row">
                                    <input
                                        type="checkbox"
                                        style={{ width: 18, height: 18 }}
                                        checked={selectedIds.includes(o.id)}
                                        onChange={(e) => toggleOne(o.id, e.target.checked)}
                                    />
                                    <span>
                                        <b>{o.customer_name}</b>{' '}
                                        <Link href={`/orders/${o.id}`} onClick={(e) => e.stopPropagation()} style={{ textDecoration: 'none' }}>
                                            <Badge tone="mu">{o.invoice}</Badge>
                                        </Link>
                                        <div className="cc2-xs cc2-mut">{o.customer_phone} · {o.source}</div>
                                    </span>
                                </span>
                                <Badge tone={o.tone}>{statusLabelForOrder(o)}</Badge>
                            </label>
                        ))}
                    </>
                ) : (
                    <EmptyState icon="check" title={t('No orders waiting')} />
                )}
            </Card>

            <details className="cc2-card" open={recentRuns.length > 0}>
                <summary className="cc2-cc cc2-b6" style={{ cursor: 'pointer' }}>
                    {t('Today auto-call report')}
                </summary>
                <div className="cc2-cc cc2-grid4" style={{ paddingTop: 0, margin: 0 }}>
                    {[
                        [t('Total'), rep.total],
                        [t('Talked'), rep.talked],
                        [t('Confirmed'), rep.confirmed],
                        [t('Retry'), rep.retry],
                    ].map(([lbl, val]) => (
                        <div key={lbl}>
                            <div className="cc2-sm cc2-mut">{lbl}</div>
                            <div className="cc2-b6" style={{ fontSize: 22, fontVariantNumeric: 'tabular-nums' }}>{d(val)}</div>
                        </div>
                    ))}
                </div>
                {recentRuns.length > 0 ? (
                    <div className="cc2-cc" style={{ borderTop: '1px solid var(--cc-bd)', paddingTop: 12 }}>
                        <div className="cc2-sm cc2-b6" style={{ marginBottom: 8 }}>{t('Recent Auto-Call Runs')}</div>
                        {recentRuns.map((run) => (
                            <div key={run.id} className="cc2-li">
                                <span className="cc2-sm">
                                    <b>{d(run.count)} {t('calls')}</b> · {ago(run.ago_minutes ?? 0)}
                                </span>
                                <Badge tone="ok">{d(run.confirmed)} {t('Confirmed')}</Badge>
                            </div>
                        ))}
                    </div>
                ) : null}
            </details>

            {selectedIds.length > 0 ? (
                <div className="cc2-sticky" role="region" aria-label={t('Auto-call selected orders')}>
                    <b>{d(selectedIds.length)} {t('orders selected')}</b>
                    <button type="button" className="cc2-btn lg" onClick={askStartAuto}>
                        <Icon name="zap" size={16} /> {t('Start calling')}
                    </button>
                </div>
            ) : null}

            {confirmBatch ? (
                <ConfirmDialog
                    title={t('Start auto calls?')}
                    confirmLabel={t('Yes, start')}
                    busy={busyBatch}
                    onCancel={() => setConfirmBatch(false)}
                    onConfirm={runAuto}
                    body={`${d(selectedIds.length)} ${t('calls go one by one. About')} ${d(selectedIds.length)} ${t('minutes will be used.')}`}
                />
            ) : null}
        </>
    );
}

function OrderListTab({ orders, initialFilter, isOwner }) {
    const { startCall, shell, notify } = useCallCenter();
    const [filter, setFilter] = useState(initialFilter || 'all');

    const counts = useMemo(() => ({
        all: orders.length,
        nocall: orders.filter((x) => x.category === 'nocall').length,
        late: orders.filter((x) => x.late && x.state !== 'done').length,
        owner: orders.filter((x) => x.category === 'owner').length,
        done: orders.filter((x) => x.category === 'done').length,
    }), [orders]);

    const filterTabs = [
        ['all', `${t('All')} ${d(counts.all)}`],
        ['nocall', `${t('Not called')} ${d(counts.nocall)}`],
        ['late', `${t('Late')} ${d(counts.late)}`],
        ...(isOwner ? [['owner', `${t('With owner')} ${d(counts.owner)}`]] : []),
        ['done', `${t('Confirmed')} ${d(counts.done)}`],
    ];

    const filtered = useMemo(() => orders.filter((x) => {
        if (filter === 'all') return true;
        if (filter === 'late') return x.late && x.state !== 'done';
        return x.category === filter;
    }), [filter, orders]);

    return (
        <>
            <Tabs items={filterTabs} value={filter} onChange={setFilter} />

            {filtered.length === 0 ? (
                <Card>
                    <EmptyState
                        icon="check"
                        title={t('No orders here')}
                        description={t('All orders were called on time.')}
                    />
                </Card>
            ) : (
                <>
                    {shell.block_reason ? (
                        <AlertBox tone="wr" icon="alert">{shell.block_reason}</AlertBox>
                    ) : null}

                    <div className="cc2-tw">
                        {filtered.map((o) => {
                            const note = noteForOrder(o);
                            return (
                                <div key={o.id} className="cc2-list-row cc2-row cc2-spb">
                                    <div>
                                        <b>{o.customer_name}</b>{' '}
                                        <Link href={`/orders/${o.id}`} style={{ textDecoration: 'none' }}>
                                            <Badge tone="mu">{o.invoice}</Badge>
                                        </Link>{' '}
                                        <Badge tone={o.tone}>{statusLabelForOrder(o)}</Badge>{' '}
                                        {o.late && o.state === 'done' ? (
                                            <Badge tone="er">{t('Late call')}</Badge>
                                        ) : null}
                                        <div className="cc2-sm cc2-mut" style={{ marginTop: 3 }}>
                                            {o.customer_phone} · {o.source}
                                            {note ? ` · ${note}` : ''}
                                            {o.claimed_by_name ? ` · ${o.claimed_by_name} ${t('took it')}` : ''}
                                        </div>
                                    </div>

                                    {o.state !== 'done' ? (
                                        <button
                                            type="button"
                                            className="cc2-btn sm2"
                                            disabled={!!shell.block_reason || o.locked_by_other}
                                            onClick={() => {
                                                if (o.locked_by_other) {
                                                    notify(t('Another staff took this order'), true);
                                                    return;
                                                }
                                                startCall({
                                                    phone: o.customer_phone,
                                                    name: o.customer_name,
                                                    orderId: o.id,
                                                    invoice: o.invoice,
                                                });
                                            }}
                                        >
                                            <Icon name="phone" size={14} />{' '}
                                            {o.claimed_by_self ? t('Call again') : t('Take & call')}
                                        </button>
                                    ) : null}
                                </div>
                            );
                        })}
                    </div>
                </>
            )}
        </>
    );
}

export default function Orders({ shell, initial_tab = 'list', initial_filter = 'all', orders: propOrders = [], auto = null }) {
    const [tab, setTab] = useState(shell.is_owner ? initial_tab : 'list');
    const orders = propOrders;

    return (
        <CallCenterShell title={t('Order Calls')} shell={shell}>
            <PageHeader
                title={t('Order Calls')}
                subtitle={t('See how fast each order was called and which are still waiting.')}
            />

            {shell.is_owner ? (
                <Tabs
                    items={[
                        ['list', t('Orders')],
                        ['auto', t('Auto call')],
                    ]}
                    value={tab}
                    onChange={setTab}
                />
            ) : null}

            {shell.is_owner && tab === 'auto' && auto ? (
                <AutoCallTab auto={auto} orders={orders} />
            ) : (
                <OrderListTab orders={orders} initialFilter={initial_filter} isOwner={shell.is_owner} />
            )}
        </CallCenterShell>
    );
}
