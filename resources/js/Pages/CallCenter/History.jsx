import { useState } from 'react';
import { router } from '@inertiajs/react';
import CallCenterShell from '@/Components/CallCenter/CallCenterShell';
import { Badge, Card, EmptyState, Icon, Modal, PageHeader, Tabs } from '@/Components/CallCenter/Primitives';
import { ago, d, dur } from '@/Components/CallCenter/helpers';
import { t } from '@/lib/i18n';

export default function History({
    shell,
    filters = { status: 'all', staff: 'all' },
    staff_options = [],
    rows = [],
    pagination = { current: 1, last: 1, total: 0 },
}) {
    const [playingUrl, setPlayingUrl] = useState(null);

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

    return (
        <CallCenterShell title={t('Call History')} shell={shell}>
            <PageHeader
                title={t('Call History')}
                subtitle={t('Every call: who, when, how long.')}
            />

            <div className="cc2-row" style={{ marginBottom: 14 }}>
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

            {rows.length === 0 ? (
                <Card>
                    <EmptyState
                        icon="history"
                        title={t('No calls yet')}
                        description={t('Calls will be listed here.')}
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
                                    <th />
                                </tr>
                            </thead>
                            <tbody>
                                {rows.map((x) => (
                                    <tr key={x.id}>
                                        <td data-label={t('Customer')}>
                                            <span>
                                                <b>{x.customer_name}</b>
                                                <br />
                                                <span className="cc2-xs cc2-mut">
                                                    {x.customer_phone}
                                                    {x.invoice ? ` · ${x.invoice}` : ''}
                                                </span>
                                            </span>
                                        </td>
                                        <td data-label={t('Staff')}>{x.staff_name}</td>
                                        <td data-label={t('Type')}>
                                            {x.direction === 'in' ? t('Incoming') : t('Outgoing')}
                                        </td>
                                        <td data-label={t('Time')}>{ago(x.ago_minutes)}</td>
                                        <td data-label={t('Duration')}>{dur(x.duration_seconds)}</td>
                                        <td data-label={t('Status')}>
                                            {x.status === 'answered' ? (
                                                <Badge tone="ok">{t('Answered')}</Badge>
                                            ) : (
                                                <Badge tone="er">{t('Missed')}</Badge>
                                            )}
                                        </td>
                                        <td className="cc2-tr" data-label="">
                                            {x.recording_url ? (
                                                <button
                                                    type="button"
                                                    className="cc2-btn sm2 out"
                                                    onClick={() => setPlayingUrl(x.recording_url)}
                                                >
                                                    <Icon name="play" size={13} /> {t('Play')}
                                                </button>
                                            ) : null}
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

            {playingUrl ? (
                <Modal title={t('Call recording')} onClose={() => setPlayingUrl(null)}>
                    <audio controls autoPlay src={playingUrl} style={{ width: '100%', marginTop: 8 }} />
                    <div className="cc2-mact">
                        <button type="button" className="cc2-btn out" onClick={() => setPlayingUrl(null)}>
                            {t('Close')}
                        </button>
                    </div>
                </Modal>
            ) : null}
        </CallCenterShell>
    );
}
