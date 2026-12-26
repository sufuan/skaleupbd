import { useMemo, useState } from 'react';
import { Head, Link, router, useForm } from '@inertiajs/react';
import { AlertTriangle, Search, ShieldAlert } from 'lucide-react';
import AppLayout from '@/Layouts/AppLayout';
import { confirmDialog } from '@/lib/confirm';
import {
    canApproveClaim,
    detectDuplicateTrxIds,
    filterPlatformClaims,
    getClaimDuplicateInfo,
    normalizeTrxId,
} from '@/lib/finalStepModules';
import { t } from '@/lib/i18n';
import { tk, toLocaleDigits } from '@/lib/money';
import './PlatformAdmin.css';

const num = (n) => toLocaleDigits(Number(n || 0).toLocaleString('en-IN'));

const STATUS_META = {
    pending_payment: ['Waiting for payment', 'amber'],
    pending_review: ['Waiting for review', 'amber'],
    approved: ['Approved', 'green'],
    rejected: ['Rejected', 'red'],
};

function ClaimActionControls({ c, allClaims }) {
    const reject = useForm({ admin_note: '' });
    const [showReject, setShowReject] = useState(false);
    const guard = canApproveClaim(c, allClaims);
    const dupInfo = getClaimDuplicateInfo(c, allClaims);

    const approve = async () => {
        if (!guard.allowed) return;
        const isCallMinutes = c.kind === 'call_minutes';
        const msg = isCallMinutes
            ? `${t('Approve this payment and credit')} ${num(c.call_minutes)} ${t('call minutes to')} ${c.shop}?`
            : ((c.seller_pending
                ? `${t('Approve this payment, credit')} ${num(c.pack_credits)} ${t('points and activate')} ${c.shop}? ${t('Their account is still pending - this one approval opens it.')}`
                : `${t('Approve this payment and credit')} ${num(c.pack_credits)} ${t('points to')} ${c.shop}?`)
                + (c.validity_type === 'monthly' || c.validity_type === 'custom'
                    ? ` ${t('Their current balance of')} ${num(c.current_balance)} ${t('points will be replaced by the pack points - leftover points do not carry over.')}`
                    : ` ${t('Their current balance is')} ${num(c.current_balance)} ${t('points.')}`));
        if (await confirmDialog(msg)) {
            router.post(`/admin/claims/${c.id}/approve`, {}, { preserveScroll: true });
        }
    };

    const doReject = (e) => {
        e.preventDefault();
        if (!reject.data.admin_note.trim()) return;
        reject.post(`/admin/claims/${c.id}/reject`, {
            preserveScroll: true,
            onSuccess: () => {
                reject.reset();
                setShowReject(false);
            },
        });
    };

    return (
        <div>
            <div style={{ display: 'flex', gap: 6, alignItems: 'center', flexWrap: 'wrap' }}>
                <Link className="btn-ghost" href={`/admin/sellers/${c.business_id}`}>{t('Seller')}</Link>
                {c.status === 'pending_review' && (
                    <>
                        <button
                            type="button"
                            className="btn pri"
                            disabled={!guard.allowed}
                            title={!guard.allowed ? t('Duplicate TrxID detected. Reject instead of approving twice.') : ''}
                            onClick={approve}
                        >
                            {c.seller_pending ? t('Approve payment & activate seller') : t('Approve')}
                        </button>
                        <button
                            type="button"
                            className="pa-btn-danger"
                            onClick={() => setShowReject((s) => !s)}
                        >
                            {t('Reject')}
                        </button>
                    </>
                )}
            </div>
            {c.status === 'pending_review' && dupInfo.isDuplicate && (
                <div className="pa-muted" style={{ color: 'var(--bad)', marginTop: 4 }}>
                    {dupInfo.alreadyApproved
                        ? t('Approval blocked: this TrxID was already credited to another claim.')
                        : t('Duplicate TrxID detected across multiple claims. Verify before deciding.')}
                </div>
            )}
            {c.status === 'pending_review' && showReject && (
                <form onSubmit={doReject} className="pa-reject-form">
                    <input
                        className="pa-fld pa-fld-sm"
                        placeholder={t('Why? The seller sees this note')}
                        value={reject.data.admin_note}
                        onChange={(e) => reject.setData('admin_note', e.target.value)}
                        required
                    />
                    <button
                        type="submit"
                        className="pa-btn-danger"
                        disabled={reject.processing || !reject.data.admin_note.trim()}
                    >
                        {t('Confirm reject')}
                    </button>
                </form>
            )}
        </div>
    );
}

export default function Claims({ claims = [], counts = {} }) {
    const [statusTab, setStatusTab] = useState('all');
    const [query, setQuery] = useState('');

    const list = Array.isArray(claims) ? claims : [];
    const dupMap = useMemo(() => detectDuplicateTrxIds(list), [list]);
    const duplicateClaimCount = useMemo(
        () => list.filter((c) => dupMap.has(normalizeTrxId(c?.trx_id))).length,
        [list, dupMap],
    );

    const liveCounts = useMemo(() => {
        if (list.length === 0) {
            return {
                all: 0,
                pending_review: Number(counts?.pending_review || 0),
                pending_payment: Number(counts?.pending_payment || 0),
                approved: Number(counts?.approved || 0),
                rejected: Number(counts?.rejected || 0),
                duplicate: 0,
            };
        }
        return {
            all: list.length,
            pending_review: list.filter((c) => c.status === 'pending_review').length,
            pending_payment: list.filter((c) => c.status === 'pending_payment').length,
            approved: list.filter((c) => c.status === 'approved').length,
            rejected: list.filter((c) => c.status === 'rejected').length,
            duplicate: duplicateClaimCount,
        };
    }, [list, counts, duplicateClaimCount]);

    const visible = useMemo(
        () => filterPlatformClaims(list, { status: statusTab, query }),
        [list, statusTab, query],
    );

    const tabs = [
        { key: 'all', label: t('All'), count: liveCounts.all },
        { key: 'pending_review', label: t('Waiting for review'), count: liveCounts.pending_review },
        { key: 'pending_payment', label: t('Waiting for payment'), count: liveCounts.pending_payment },
        { key: 'approved', label: t('Approved'), count: liveCounts.approved },
        { key: 'rejected', label: t('Rejected'), count: liveCounts.rejected },
        ...(duplicateClaimCount > 0 ? [{ key: 'duplicate', label: t('Duplicate TrxID'), count: duplicateClaimCount }] : []),
    ];

    return (
        <AppLayout>
            <Head title={t('Seller Verification')} />
            <div className="pa-page">
                <div className="pa-head">
                    <div className="pa-head-left">
                        <div className="pa-title-row">
                            <h1 className="pa-title">{t('Seller Verification')}</h1>
                            <span className="pill amber">{toLocaleDigits(liveCounts.pending_review)} {t('waiting for review')}</span>
                        </div>
                        <p className="pa-sub">
                            {t('Sellers pay by bKash / Nagad and submit the payment here. Approving credits the pack points to their shop - and when the account is still pending, the same approval activates the seller.')}
                        </p>
                    </div>
                </div>

                {duplicateClaimCount > 0 && (
                    <div className="pa-alert is-bad">
                        <div className="pa-alert-main">
                            <ShieldAlert size={18} className="pa-alert-ic" aria-hidden="true" style={{ flexShrink: 0, marginTop: 1 }} />
                            <div>
                                <strong>{t('Duplicate TrxID protection active')}:</strong>{' '}
                                {toLocaleDigits(duplicateClaimCount)} {t('claims share the same TrxID. Duplicate approval is locked to prevent double crediting points.')}
                            </div>
                        </div>
                        <button type="button" className="pa-btn-danger" onClick={() => setStatusTab('duplicate')}>
                            {t('Inspect duplicates')}
                        </button>
                    </div>
                )}

                <section className="pa-card">
                    <div className="pa-toolbar">
                        <div className="pa-tabs" role="tablist" aria-label={t('Filter payment claims')}>
                            {tabs.map((tab) => (
                                <button
                                    key={tab.key}
                                    type="button"
                                    role="tab"
                                    aria-selected={statusTab === tab.key}
                                    className={`pa-tab ${statusTab === tab.key ? 'active' : ''}`}
                                    onClick={() => setStatusTab(tab.key)}
                                >
                                    <span>{tab.label}</span>
                                    <span className="pa-tab-cnt">{toLocaleDigits(tab.count)}</span>
                                </button>
                            ))}
                        </div>
                        <div className="pa-search">
                            <Search size={15} className="pa-search-ic" aria-hidden="true" />
                            <input
                                type="search"
                                className="pa-search-inp"
                                value={query}
                                onChange={(e) => setQuery(e.target.value)}
                                placeholder={t('Search shop, TrxID or sender number...')}
                                aria-label={t('Search payment claims')}
                            />
                        </div>
                    </div>

                    {visible.length === 0 ? (
                        <div className="pa-empty">{t('No payment claims match this filter')}</div>
                    ) : (
                        <>
                            <div className="pa-desk-only">
                                <div className="pa-table-wrap">
                                    <table className="pa-table">
                                        <thead>
                                            <tr>
                                                <th>{t('Seller (Shop)')}</th>
                                                <th>{t('Pack')}</th>
                                                <th>{t('Total')}</th>
                                                <th>{t('Payment')}</th>
                                                <th>{t('Status')}</th>
                                                <th>{t('Actions')}</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            {visible.map((c) => {
                                                const meta = STATUS_META[c.status] || [c.status, ''];
                                                const dupInfo = getClaimDuplicateInfo(c, list);
                                                return (
                                                    <tr
                                                        key={c.id}
                                                        className={dupInfo.isDuplicate ? 'pa-row-dup' : c.status === 'pending_review' ? 'pa-row-pending' : ''}
                                                    >
                                                        <td>
                                                            <div style={{ fontWeight: 700 }}>{c.shop || '—'}</div>
                                                            <div className="pa-muted">{c.when}</div>
                                                        </td>
                                                        <td>
                                                            <div style={{ fontWeight: 700 }}>{c.pack_name}</div>
                                                            <div className="pa-muted sn-num">
                                                                {c.kind === 'call_minutes'
                                                                    ? `${num(c.call_minutes)} ${t('call minutes')}`
                                                                    : `${num(c.pack_credits)} ${t('points')} · ${c.validity_type === 'custom' ? `${t('Custom')} - ${toLocaleDigits(c.validity_days || 30)} ${t('days')}` : c.validity_type === 'monthly' ? t('Monthly') : t('Yearly wallet')}`}
                                                            </div>
                                                            {c.status === 'approved' && c.kind !== 'call_minutes' && (
                                                                <div className="pa-muted sn-num">
                                                                    {t('Balance now')} {num(c.current_balance)} {t('points')}
                                                                </div>
                                                            )}
                                                        </td>
                                                        <td>
                                                            <div className="sn-num" style={{ fontWeight: 800 }}>{tk(c.total_bdt)}</div>
                                                            {Number(c.onboarding_fee_bdt) > 0 && (
                                                                <div className="pa-muted sn-num">
                                                                    {tk(c.amount_bdt)} + {tk(c.onboarding_fee_bdt)} {t('onboarding')}
                                                                </div>
                                                            )}
                                                        </td>
                                                        <td>
                                                            {c.method ? (
                                                                <>
                                                                    <div style={{ fontWeight: 600 }}>{c.method}</div>
                                                                    <div className="pa-muted sn-num" dir="ltr">{c.sender_number}</div>
                                                                    <div className="pa-mono" style={{ display: 'flex', alignItems: 'center', gap: 4, flexWrap: 'wrap' }}>
                                                                        <span>TrxID {c.trx_id}</span>
                                                                        {dupInfo.isDuplicate && (
                                                                            <AlertTriangle size={13} style={{ color: 'var(--bad)' }} aria-hidden="true" />
                                                                        )}
                                                                    </div>
                                                                </>
                                                            ) : '—'}
                                                        </td>
                                                        <td>
                                                            <span className={`pill ${meta[1]}`}>{t(meta[0])}</span>
                                                            {c.seller_pending && (
                                                                <div style={{ marginTop: 4 }}>
                                                                    <span className="pill amber">{t('Account pending')}</span>
                                                                </div>
                                                            )}
                                                            {dupInfo.isDuplicate && (
                                                                <div style={{ marginTop: 4 }}>
                                                                    <span className="pill red">{t('Duplicate TrxID')}</span>
                                                                </div>
                                                            )}
                                                            {c.status === 'rejected' && c.admin_note && (
                                                                <div className="pa-muted" style={{ marginTop: 4 }}>{c.admin_note}</div>
                                                            )}
                                                        </td>
                                                        <td>
                                                            <ClaimActionControls c={c} allClaims={list} />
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
                                    {visible.map((c) => {
                                        const meta = STATUS_META[c.status] || [c.status, ''];
                                        const dupInfo = getClaimDuplicateInfo(c, list);
                                        return (
                                            <article
                                                key={c.id}
                                                className={`pa-mob-card ${dupInfo.isDuplicate ? 'is-bad' : c.status === 'pending_review' ? 'is-warn' : ''}`}
                                            >
                                                <div className="pa-mob-top">
                                                    <div>
                                                        <div style={{ fontWeight: 800 }}>{c.shop || '—'}</div>
                                                        <div className="pa-muted">{c.when}</div>
                                                    </div>
                                                    <span className={`pill ${meta[1]}`}>{t(meta[0])}</span>
                                                </div>
                                                <div className="pa-mob-grid">
                                                    <div>
                                                        <div className="pa-mob-lbl">{t('Pack')}</div>
                                                        <strong>{c.pack_name} ({num(c.pack_credits)})</strong>
                                                    </div>
                                                    <div>
                                                        <div className="pa-mob-lbl">{t('Total')}</div>
                                                        <strong className="sn-num">{tk(c.total_bdt)}</strong>
                                                    </div>
                                                    <div>
                                                        <div className="pa-mob-lbl">{t('Method')}</div>
                                                        <strong>{c.method || '—'}</strong>
                                                    </div>
                                                    <div>
                                                        <div className="pa-mob-lbl">TrxID</div>
                                                        <strong className="pa-mono" dir="ltr">{c.trx_id || '—'}</strong>
                                                    </div>
                                                </div>
                                                {dupInfo.isDuplicate && (
                                                    <div>
                                                        <span className="pill red">{t('Duplicate TrxID')}</span>
                                                    </div>
                                                )}
                                                {c.status === 'rejected' && c.admin_note && (
                                                    <div className="pa-muted">{c.admin_note}</div>
                                                )}
                                                <div className="pa-mob-actions">
                                                    <ClaimActionControls c={c} allClaims={list} />
                                                </div>
                                            </article>
                                        );
                                    })}
                                </div>
                            </div>
                        </>
                    )}
                </section>
            </div>
        </AppLayout>
    );
}
