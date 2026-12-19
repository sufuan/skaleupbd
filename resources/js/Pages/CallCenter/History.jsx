import { useMemo, useState } from 'react';
import { Link, router } from '@inertiajs/react';
import CallCenterShell from '@/Components/CallCenter/CallCenterShell';
import { Badge, Card, EmptyState, PageHeader, Tabs } from '@/Components/CallCenter/Primitives';
import { InlinePlaybar } from '@/Components/CallCenter/V5Phone';
import { ago, d, dur } from '@/Components/CallCenter/helpers';
import { t } from '@/lib/i18n';

export default function History({
    shell,
    filters = { status: 'all', staff: 'all' },
    staff_options = [],
    rows = [],
    pagination = { current: 1, last: 1, total: 0 },
}) {
    const [search, setSearch] = useState('');

    const applyFilter = (next) => {
        router.get(
            '/call-center/history',
            {
                status: next.status ?? filters.status,
                ...(shell.is_owner ? { staff: next.staff ?? filters.staff } : {}),
                page: next.page ?? 1,
            },
            { preserveState: true, preserveScroll: true }
        );
    };

    const visibleRows = useMemo(() => {
        const q = search.trim().toLowerCase();
        if (!q) return rows;
        return rows.filter((x) => (
            (x.customer_name || '').toLowerCase().includes(q)
            || (x.customer_phone || '').toLowerCase().includes(q)
            || (x.invoice || '').toLowerCase().includes(q)
            || (x.staff_name || '').toLowerCase().includes(q)
        ));
    }, [rows, search]);

    return (
        <CallCenterShell title={t('Call History')} shell={shell}>
            <PageHeader
                title={t('Call History')}
                subtitle={t('Every call: who, when, how long.')}
            />

            <div className="cc2-row cc2-spb" style={{ marginBottom: 14, flexWrap: 'wrap', gap: 10 }}>
                <div className="cc2-row" style={{ flexWrap: 'wrap', gap: 10 }}>
                    <Tabs
                        style={{ margin: 0 }}
                        value={filters.status}
                        onChange={(status) => applyFilter({ status, page: 1 })}
                        items={[
                            ['all', t('All')],
                            ['answered', t('Answered')],
                            ['missed', t('Missed')],
                        ]}
                    />

                    {shell.is_owner ? (
                        <select
                            className="cc2-inp"
                            style={{ maxWidth: 200 }}
                            aria-label={t('All staff')}
                            value={filters.staff}
                            onChange={(e) => applyFilter({ staff: e.target.value, page: 1 })}
                        >
                            <option value="all">{t('All staff')}</option>
                            {staff_options.map((opt) => (
                                <option key={opt.value} value={opt.value}>{opt.label}</option>
                            ))}
                        </select>
                    ) : null}
                </div>

                <input
                    type="search"
                    className="cc2-inp"
                    style={{ maxWidth: 250 }}
                    aria-label={t('Search calls')}
                    placeholder={t('Search name, phone, invoice…')}
                    value={search}
                    onChange={(e) => setSearch(e.target.value)}
                />
            </div>

            {visibleRows.length === 0 ? (
                <Card>
                    <EmptyState
                        icon="history"
                        title={search.trim() ? t('No matching calls') : t('No calls yet')}
                        description={search.trim() ? t('Try another name, phone, or invoice.') : t('Calls will be listed here.')}
                    />
                </Card>
            ) : (
                <>
                    <div className="cc2-tw">
                        <table className="cc2-tbl">
                            <thead>
                                <tr>
                                    <th>{t('Customer')}</th>
                                    <th>{t('Staff')}</th>
                                    <th>{t('Type')}</th>
                                    <th>{t('Time')}</th>
                                    <th>{t('Duration')}</th>
                                    <th>{t('Status')}</th>
                                    <th>{t('Recording')}</th>
                                </tr>
                            </thead>
                            <tbody>
                                {visibleRows.map((x) => (
                                    <tr key={x.id}>
                                        <td data-label={t('Customer')}>
                                            <span>
                                                <b>{x.customer_name}</b>
                                                <br />
                                                <span className="cc2-xs cc2-mut">
                                                    {x.customer_phone}
                                                    {x.invoice ? (
                                                        <>
                                                            {' · '}
                                                            {x.order_id ? (
                                                                <Link href={`/orders/${x.order_id}`} style={{ color: 'inherit' }}>
                                                                    {x.invoice}
                                                                </Link>
                                                            ) : x.invoice}
                                                        </>
                                                    ) : ''}
                                                </span>
                                            </span>
                                        </td>
                                        <td data-label={t('Staff')}>{x.staff_name}</td>
                                        <td data-label={t('Type')}>
                                            <Badge tone={x.direction === 'in' ? 'in' : 'mu'}>
                                                {x.direction === 'in' ? t('Incoming') : t('Outgoing')}
                                            </Badge>
                                        </td>
                                        <td data-label={t('Time')}>{ago(x.ago_minutes)}</td>
                                        <td data-label={t('Duration')} style={{ fontVariantNumeric: 'tabular-nums' }}>
                                            {dur(x.duration_seconds)}
                                        </td>
                                        <td data-label={t('Status')}>
                                            {x.status === 'answered' ? (
                                                <Badge tone="ok">{t('Answered')}</Badge>
                                            ) : (
                                                <Badge tone="er">{t('Missed')}</Badge>
                                            )}
                                        </td>
                                        <td data-label={t('Recording')}>
                                            {x.recording_url || x.has_recording ? (
                                                <InlinePlaybar
                                                    recId={x.id}
                                                    durationSec={x.duration_seconds || 18}
                                                    src={x.recording_url}
                                                />
                                            ) : (
                                                <span className="cc2-xs cc2-mut">—</span>
                                            )}
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>

                    <div className="cc2-row cc2-spb">
                        <span className="cc2-mut cc2-sm">
                            {t('Page')} {d(pagination.current)} / {d(pagination.last)}
                        </span>
                        <span className="cc2-row">
                            <button
                                type="button"
                                className="cc2-btn sm2 out"
                                disabled={pagination.current <= 1}
                                onClick={() => applyFilter({ page: pagination.current - 1 })}
                            >
                                {t('Prev')}
                            </button>
                            <button
                                type="button"
                                className="cc2-btn sm2 out"
                                disabled={pagination.current >= pagination.last}
                                onClick={() => applyFilter({ page: pagination.current + 1 })}
                            >
                                {t('Next')}
                            </button>
                        </span>
                    </div>
                </>
            )}
        </CallCenterShell>
    );
}
