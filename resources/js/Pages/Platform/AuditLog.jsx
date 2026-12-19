import { useMemo, useState } from 'react';
import { Head, Link } from '@inertiajs/react';
import { Search } from 'lucide-react';
import AppLayout from '@/Layouts/AppLayout';
import {
    filterAuditDecisions,
    filterAuditViews,
    formatAuditDuration,
    formatAuditTimestamp,
    normalizeAuditAction,
    normalizeAuditState,
} from '@/lib/finalStepModules';
import { t } from '@/lib/i18n';
import { toLocaleDigits } from '@/lib/money';
import './PlatformAdmin.css';

export default function AuditLog({ rows = [], pagination = {}, decisions = [] }) {
    const [decisionAction, setDecisionAction] = useState('all');
    const [viewState, setViewState] = useState('all');
    const [query, setQuery] = useState('');

    const safeRows = Array.isArray(rows) ? rows : [];
    const safeDecisions = Array.isArray(decisions) ? decisions : [];

    const page = Number(pagination?.page || 1);
    const lastPage = Number(pagination?.last_page || 1);
    const total = Number(pagination?.total ?? safeRows.length);
    const from = Number(pagination?.from ?? (safeRows.length > 0 ? 1 : 0));
    const to = Number(pagination?.to ?? safeRows.length);

    const visibleDecisions = useMemo(
        () => filterAuditDecisions(safeDecisions, { action: decisionAction, query }),
        [safeDecisions, decisionAction, query],
    );
    const visibleViews = useMemo(
        () => filterAuditViews(safeRows, { state: viewState, query }),
        [safeRows, viewState, query],
    );

    const decisionTabs = [
        { key: 'all', label: 'All' },
        { key: 'approved', label: 'Approved' },
        { key: 'rejected', label: 'Rejected' },
        { key: 'suspended', label: 'Suspended' },
        { key: 'restored', label: 'Restored' },
    ];

    const viewTabs = [
        { key: 'all', label: 'All' },
        { key: 'open', label: 'Still open' },
        { key: 'closed', label: 'Closed' },
        { key: 'expired', label: 'Auto-expired' },
        { key: 'replaced', label: 'Replaced' },
    ];

    return (
        <AppLayout>
            <Head title={t('Audit Log')} />
            <div className="pa-page">
                <div className="pa-head">
                    <div className="pa-head-left">
                        <div className="pa-title-row">
                            <h1 className="pa-title">{t('Audit Log')}</h1>
                            <span className="pill">{toLocaleDigits(total)} {t('views recorded')}</span>
                        </div>
                        <p className="pa-sub">
                            {t('Every admin decision and shop view recorded with who acted, what changed, and when.')}
                        </p>
                    </div>
                    <div className="pa-search">
                        <Search size={15} className="pa-search-ic" aria-hidden="true" />
                        <input
                            type="search"
                            className="pa-search-inp"
                            value={query}
                            onChange={(e) => setQuery(e.target.value)}
                            placeholder={t('Search admin, shop or note...')}
                            aria-label={t('Search audit log')}
                        />
                    </div>
                </div>

                {/* Seller decisions */}
                <section className="pa-card">
                    <div className="pa-card-head">
                        <div>
                            <h2 className="pa-card-title">{t('Seller decisions')}</h2>
                            <div className="pa-muted" style={{ marginTop: 2 }}>
                                {t('Every approval, rejection, and suspension of a shop stays here permanently with the admin note.')}
                            </div>
                        </div>
                        <div className="pa-tabs" role="tablist" aria-label={t('Filter decisions')}>
                            {decisionTabs.map((tab) => (
                                <button
                                    key={tab.key}
                                    type="button"
                                    role="tab"
                                    aria-selected={decisionAction === tab.key}
                                    className={`pa-tab ${decisionAction === tab.key ? 'active' : ''}`}
                                    onClick={() => setDecisionAction(tab.key)}
                                >
                                    {t(tab.label)}
                                </button>
                            ))}
                        </div>
                    </div>

                    {visibleDecisions.length === 0 ? (
                        <div className="pa-empty">{t('No seller decisions recorded yet')}</div>
                    ) : (
                        <>
                            <div className="pa-desk-only">
                                <div className="pa-table-wrap">
                                    <table className="pa-table">
                                        <thead>
                                            <tr>
                                                <th>{t('Admin')}</th>
                                                <th>{t('Shop')}</th>
                                                <th>{t('Decision')}</th>
                                                <th>{t('Note')}</th>
                                                <th>{t('When')}</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            {visibleDecisions.map((d, i) => {
                                                const meta = normalizeAuditAction(d.action);
                                                return (
                                                    <tr key={`${d.shop}-${i}`}>
                                                        <td>
                                                            <div style={{ fontWeight: 700 }}>{d.admin_name}</div>
                                                            <div className="pa-muted" dir="ltr">{d.admin_email}</div>
                                                        </td>
                                                        <td style={{ fontWeight: 600 }}>{d.shop}</td>
                                                        <td><span className={`pill ${meta.tone}`}>{t(meta.label)}</span></td>
                                                        <td>{d.note || '—'}</td>
                                                        <td className="pa-muted" style={{ whiteSpace: 'nowrap' }}>{formatAuditTimestamp(d.when)}</td>
                                                    </tr>
                                                );
                                            })}
                                        </tbody>
                                    </table>
                                </div>
                            </div>

                            <div className="pa-mob-only">
                                <div className="pa-mob-list">
                                    {visibleDecisions.map((d, i) => {
                                        const meta = normalizeAuditAction(d.action);
                                        return (
                                            <article key={`${d.shop}-${i}`} className="pa-mob-card">
                                                <div className="pa-mob-top">
                                                    <div>
                                                        <div style={{ fontWeight: 800 }}>{d.shop}</div>
                                                        <div className="pa-muted">{d.admin_name}</div>
                                                    </div>
                                                    <span className={`pill ${meta.tone}`}>{t(meta.label)}</span>
                                                </div>
                                                <div style={{ fontSize: 13 }}>{d.note || '—'}</div>
                                                <div className="pa-muted">{formatAuditTimestamp(d.when)}</div>
                                            </article>
                                        );
                                    })}
                                </div>
                            </div>
                        </>
                    )}
                </section>

                {/* Shop views */}
                <section className="pa-card">
                    <div className="pa-card-head">
                        <div>
                            <h2 className="pa-card-title">{t('Shop views')}</h2>
                            <div className="pa-muted" style={{ marginTop: 2 }}>
                                {t('Shop views by platform admins, with the time in and out.')}
                            </div>
                        </div>
                        <div className="pa-tabs" role="tablist" aria-label={t('Filter shop views')}>
                            {viewTabs.map((tab) => (
                                <button
                                    key={tab.key}
                                    type="button"
                                    role="tab"
                                    aria-selected={viewState === tab.key}
                                    className={`pa-tab ${viewState === tab.key ? 'active' : ''}`}
                                    onClick={() => setViewState(tab.key)}
                                >
                                    {t(tab.label)}
                                </button>
                            ))}
                        </div>
                    </div>

                    {visibleViews.length === 0 ? (
                        <div className="pa-empty">{t('No shop views recorded yet')}</div>
                    ) : (
                        <>
                            <div className="pa-desk-only">
                                <div className="pa-table-wrap">
                                    <table className="pa-table">
                                        <thead>
                                            <tr>
                                                <th>{t('Admin')}</th>
                                                <th>{t('Shop')}</th>
                                                <th>{t('Entered')}</th>
                                                <th>{t('Exited')}</th>
                                                <th>{t('Duration')}</th>
                                                <th>{t('Status')}</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            {visibleViews.map((r, i) => {
                                                const st = normalizeAuditState(r.state);
                                                const blockedCount = Number(r.blocked || 0);
                                                return (
                                                    <tr key={`${r.shop}-${i}`}>
                                                        <td>
                                                            <div style={{ fontWeight: 700 }}>{r.admin_name}</div>
                                                            <div className="pa-muted" dir="ltr">{r.admin_email}</div>
                                                        </td>
                                                        <td style={{ fontWeight: 600 }}>{r.shop}</td>
                                                        <td className="pa-muted" style={{ whiteSpace: 'nowrap' }}>{formatAuditTimestamp(r.entered_at)}</td>
                                                        <td className="pa-muted" style={{ whiteSpace: 'nowrap' }}>{r.exited_at ? formatAuditTimestamp(r.exited_at) : '—'}</td>
                                                        <td className="sn-num">{formatAuditDuration(r.duration)}</td>
                                                        <td>
                                                            <span className={`pill ${st.tone}`}>{t(st.label)}</span>
                                                            {blockedCount > 0 && (
                                                                <div className="pa-muted" style={{ marginTop: 4 }}>
                                                                    {toLocaleDigits(blockedCount)} {t(blockedCount === 1 ? 'write blocked' : 'writes blocked')}
                                                                </div>
                                                            )}
                                                        </td>
                                                    </tr>
                                                );
                                            })}
                                        </tbody>
                                    </table>
                                </div>
                            </div>

                            <div className="pa-mob-only">
                                <div className="pa-mob-list">
                                    {visibleViews.map((r, i) => {
                                        const st = normalizeAuditState(r.state);
                                        return (
                                            <article key={`${r.shop}-${i}`} className="pa-mob-card">
                                                <div className="pa-mob-top">
                                                    <div>
                                                        <div style={{ fontWeight: 800 }}>{r.shop}</div>
                                                        <div className="pa-muted">{r.admin_name}</div>
                                                    </div>
                                                    <span className={`pill ${st.tone}`}>{t(st.label)}</span>
                                                </div>
                                                <div className="pa-mob-grid">
                                                    <div>
                                                        <div className="pa-mob-lbl">{t('Entered')}</div>
                                                        <span>{formatAuditTimestamp(r.entered_at)}</span>
                                                    </div>
                                                    <div>
                                                        <div className="pa-mob-lbl">{t('Duration')}</div>
                                                        <strong className="sn-num">{formatAuditDuration(r.duration)}</strong>
                                                    </div>
                                                </div>
                                            </article>
                                        );
                                    })}
                                </div>
                            </div>
                        </>
                    )}

                    {lastPage > 1 && (
                        <div className="pa-pager">
                            <span className="sn-num">
                                {t('Showing')} {toLocaleDigits(from)} - {toLocaleDigits(to)} {t('of')} {toLocaleDigits(total)}
                            </span>
                            <div style={{ display: 'flex', gap: 8 }}>
                                {page > 1 && <Link className="sn-btn sn-btn-sm" href={`/admin/audit-log?page=${page - 1}`}>{t('Previous')}</Link>}
                                {page < lastPage && <Link className="sn-btn sn-btn-sm" href={`/admin/audit-log?page=${page + 1}`}>{t('Next')}</Link>}
                            </div>
                        </div>
                    )}
                </section>
            </div>
        </AppLayout>
    );
}
