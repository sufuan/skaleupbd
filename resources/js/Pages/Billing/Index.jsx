import { useEffect, useMemo, useState } from 'react';
import { Head, Link, router, useForm } from '@inertiajs/react';
import {
    AlertTriangle,
    ArrowRight,
    Check,
    CheckCircle2,
    Clock,
    Coins,
    Copy,
    ExternalLink,
    FileText,
    Info,
    Lock,
    Package,
    Printer,
    Receipt,
    Send,
    ShieldAlert,
    Sparkles,
    Wallet,
    X,
    XCircle,
} from 'lucide-react';
import AppLayout from '@/Layouts/AppLayout';
import { t } from '@/lib/i18n';
import { tk, toLocaleDigits } from '@/lib/money';
import {
    computeDaysLeft,
    computePackTotal,
    normalizeLedgerKind,
    validateManualClaimSubmission,
} from '@/lib/step11Modules';

const num = (n) => Number(n || 0).toLocaleString('en-IN');

const KIND_META = {
    purchase: { label: 'Pack purchase', tone: 'green' },
    deduct: { label: 'Order', tone: 'neutral' },
    reset: { label: 'Cycle reset', tone: 'amber' },
    refund: { label: 'Refund', tone: 'red' },
    manual_credit: { label: 'Manual credit', tone: 'green' },
    adjust: { label: 'Adjustment', tone: 'neutral' },
};

const CLAIM_META = {
    pending_payment: { label: 'Waiting for your payment', tone: 'amber', Icon: Clock },
    pending_review: { label: 'Waiting for confirmation', tone: 'blue', Icon: Clock },
    approved: { label: 'Approved', tone: 'green', Icon: CheckCircle2 },
    rejected: { label: 'Not approved', tone: 'red', Icon: XCircle },
};

function ClaimBreakdown({ claim }) {
    return (
        <div className="bill-breakdown">
            <div className="bill-breakdown-row">
                <span>
                    {claim.pack_name} ({num(claim.pack_credits)} {t('points')})
                </span>
                <b>{tk(claim.amount_bdt)}</b>
            </div>
            {Number(claim.onboarding_fee_bdt) > 0 && (
                <div className="bill-breakdown-row">
                    <span>{t('Onboarding fee (one-time)')}</span>
                    <b>{tk(claim.onboarding_fee_bdt)}</b>
                </div>
            )}
            <div className="bill-breakdown-row bill-breakdown-total">
                <span>{t('Total to pay')}</span>
                <b>{tk(claim.total_bdt)}</b>
            </div>
        </div>
    );
}

function CopyNumberRow({ item }) {
    const [copied, setCopied] = useState(false);
    const copy = async () => {
        try {
            if (navigator.clipboard?.writeText) {
                await navigator.clipboard.writeText(String(item.number || ''));
            }
            setCopied(true);
            setTimeout(() => setCopied(false), 1800);
        } catch {
            setCopied(false);
        }
    };
    return (
        <div className="bill-pay-num-row">
            <span className="bill-pay-num-label">{item.label}</span>
            <code className="bill-pay-num-code">{item.number}</code>
            <button
                type="button"
                className="btn sm bill-copy-btn"
                onClick={copy}
                aria-label={`${t('Copy')} ${item.label}`}
            >
                {copied ? <Check size={14} /> : <Copy size={14} />}
                <span>{copied ? t('Copied') : t('Copy')}</span>
            </button>
        </div>
    );
}

function PendingClaimCard({ claim, paymentInstructions, platformPayment }) {
    const form = useForm({ method: 'bKash', sender_number: '', trx_id: '' });
    const [localErrors, setLocalErrors] = useState({});

    const methodOptions = useMemo(() => {
        const fromProp = Array.isArray(platformPayment)
            ? platformPayment.map((p) => p.method || p.label).filter(Boolean)
            : [];
        const base = fromProp.length > 0 ? fromProp : ['bKash', 'Nagad'];
        return Array.from(new Set(base));
    }, [platformPayment]);

    const submit = (e) => {
        e.preventDefault();
        const check = validateManualClaimSubmission(form.data);
        if (!check.ok) {
            setLocalErrors(check.errors);
            return;
        }
        setLocalErrors({});
        form.post(`/billing/claims/${claim.id}/submit`, { preserveScroll: true });
    };

    if (claim.status === 'pending_review') {
        return (
            <section className="bill-claim-card bill-claim-review" aria-live="polite">
                <div className="bill-claim-head">
                    <div className="bill-claim-icon bill-claim-icon-blue">
                        <Clock size={20} />
                    </div>
                    <div className="bill-claim-head-copy">
                        <h3>{t('Payment submitted — waiting for confirmation')}</h3>
                        <p>
                            {t('We check payments by hand — your points appear here as soon as our team confirms.')}
                        </p>
                    </div>
                    <span className="bill-status-tag bill-tag-blue">{t('Waiting for confirmation')}</span>
                </div>

                <div className="bill-claim-review-grid">
                    <ClaimBreakdown claim={claim} />
                    <div className="bill-submitted-box">
                        <div className="bill-submitted-title">{t('Submitted payment details')}</div>
                        <div className="bill-submitted-kv">
                            <span>{t('Payment method')}</span>
                            <b>{claim.method || '—'}</b>
                        </div>
                        <div className="bill-submitted-kv">
                            <span>{t('Sender number')}</span>
                            <b>{claim.sender_number || '—'}</b>
                        </div>
                        <div className="bill-submitted-kv">
                            <span>{t('Transaction ID (TrxID)')}</span>
                            <code>{claim.trx_id || '—'}</code>
                        </div>
                    </div>
                </div>
            </section>
        );
    }

    return (
        <section className="bill-claim-card bill-claim-pending" aria-live="polite">
            <div className="bill-claim-head">
                <div className="bill-claim-icon bill-claim-icon-amber">
                    <Wallet size={20} />
                </div>
                <div className="bill-claim-head-copy">
                    <h3>{t('Complete your pending payment')}</h3>
                    <p>
                        {t('Send the exact total below via bKash, Nagad, or Bank and submit your TrxID so our team can approve and credit your points.')}
                    </p>
                </div>
                <span className="bill-status-tag bill-tag-amber">{t('Waiting for your payment')}</span>
            </div>

            <div className="bill-claim-steps-grid">
                <div className="bill-step-box">
                    <div className="bill-step-label">
                        <span className="bill-step-num">1</span>
                        <span>{t('Amount & payment numbers')}</span>
                    </div>
                    <ClaimBreakdown claim={claim} />

                    {Array.isArray(platformPayment) && platformPayment.length > 0 && (
                        <div className="bill-pay-nums">
                            <div className="bill-pay-nums-title">{t('Pay to these numbers (Personal)')}</div>
                            {platformPayment.map((n) => (
                                <CopyNumberRow key={n.method || n.label} item={n} />
                            ))}
                        </div>
                    )}

                    {paymentInstructions ? (
                        <div className="bill-instructions">{paymentInstructions}</div>
                    ) : null}

                    <div className="bill-sim-bar">
                        <Link href={`/billing/pay/${claim.id}`} className="bill-bkash-link">
                            <span>{t('Pay Now with bKash')}</span>
                            <ArrowRight size={16} />
                        </Link>
                        <span className="bill-sim-hint">
                            {(platformPayment && platformPayment.length > 0) || paymentInstructions
                                ? t('Or submit your manual bKash / Nagad TrxID on the right.')
                                : t('Continue to bKash payment.')}
                        </span>
                    </div>
                </div>

                <form onSubmit={submit} className="bill-step-box bill-manual-form" noValidate>
                    <div className="bill-step-label">
                        <span className="bill-step-num">2</span>
                        <span>{t('Submit your manual payment TrxID')}</span>
                    </div>

                    <div className="bill-field">
                        <label htmlFor="bill-method">{t('Payment method')}</label>
                        <select
                            id="bill-method"
                            value={form.data.method}
                            onChange={(e) => {
                                form.setData('method', e.target.value);
                                setLocalErrors((p) => ({ ...p, method: '' }));
                            }}
                        >
                            {methodOptions.map((m) => (
                                <option key={m} value={m}>
                                    {m}
                                </option>
                            ))}
                        </select>
                        {(localErrors.method || form.errors.method) && (
                            <div className="bill-err">{t(localErrors.method || form.errors.method)}</div>
                        )}
                    </div>

                    <div className="bill-field">
                        <label htmlFor="bill-sender">{t('Your mobile number (the one you paid from)')}</label>
                        <input
                            id="bill-sender"
                            type="tel"
                            inputMode="numeric"
                            value={form.data.sender_number}
                            onChange={(e) => {
                                form.setData('sender_number', e.target.value);
                                setLocalErrors((p) => ({ ...p, sender_number: '' }));
                            }}
                            placeholder="01XXXXXXXXX"
                            required
                        />
                        {(localErrors.sender_number || form.errors.sender_number) && (
                            <div className="bill-err">
                                {t(localErrors.sender_number || form.errors.sender_number)}
                            </div>
                        )}
                    </div>

                    <div className="bill-field">
                        <label htmlFor="bill-trx">{t('Transaction ID (TrxID)')}</label>
                        <input
                            id="bill-trx"
                            type="text"
                            value={form.data.trx_id}
                            onChange={(e) => {
                                form.setData('trx_id', e.target.value);
                                setLocalErrors((p) => ({ ...p, trx_id: '' }));
                            }}
                            placeholder="e.g. BK8X94M2Q1"
                            required
                        />
                        {(localErrors.trx_id || form.errors.trx_id) && (
                            <div className="bill-err">{t(localErrors.trx_id || form.errors.trx_id)}</div>
                        )}
                    </div>

                    <button
                        type="submit"
                        className="btn pri bill-submit-btn"
                        disabled={form.processing}
                    >
                        <Send size={15} />
                        <span>{form.processing ? t('Submitting...') : t('Submit payment details')}</span>
                    </button>
                </form>
            </div>
        </section>
    );
}

function ReceiptModal({ claim, onClose }) {
    if (!claim) return null;
    const meta = CLAIM_META[claim.status] || { label: claim.status, tone: 'neutral' };
    return (
        <div className="sn-modal-backdrop bill-receipt-backdrop" onClick={onClose}>
            <div
                className="sn-modal bill-receipt-modal"
                role="dialog"
                aria-modal="true"
                aria-label={t('Payment Receipt')}
                onClick={(e) => e.stopPropagation()}
            >
                <div className="bill-receipt-head">
                    <div>
                        <div className="bill-receipt-kicker">SCALENOW BD</div>
                        <h4>{t('Payment Request Receipt')}</h4>
                    </div>
                    <button type="button" className="btn sm bill-no-print" onClick={onClose} aria-label={t('Close')}>
                        <X size={16} />
                    </button>
                </div>

                <div className="bill-receipt-body">
                    <div className="bill-receipt-meta">
                        <div>
                            <span>{t('Request ID')}</span>
                            <b>#{claim.id}</b>
                        </div>
                        <div>
                            <span>{t('Date')}</span>
                            <b>{claim.when || '—'}</b>
                        </div>
                        <div>
                            <span>{t('Status')}</span>
                            <span className={`bill-status-tag bill-tag-${meta.tone}`}>{t(meta.label)}</span>
                        </div>
                    </div>

                    <div className="bill-receipt-lines">
                        <div className="bill-receipt-line">
                            <span>
                                {claim.pack_name}
                                {claim.pack_credits ? ` (${num(claim.pack_credits)} ${t('points')})` : ''}
                            </span>
                            <b>{tk(claim.amount_bdt)}</b>
                        </div>
                        {Number(claim.onboarding_fee_bdt) > 0 && (
                            <div className="bill-receipt-line">
                                <span>{t('Onboarding fee (one-time)')}</span>
                                <b>{tk(claim.onboarding_fee_bdt)}</b>
                            </div>
                        )}
                        <div className="bill-receipt-line bill-receipt-total">
                            <span>{t('Total paid')}</span>
                            <b>{tk(claim.total_bdt)}</b>
                        </div>
                    </div>

                    {(claim.method || claim.sender_number || claim.trx_id) && (
                        <div className="bill-receipt-payinfo">
                            {claim.method && (
                                <div>
                                    <span>{t('Method')}</span>
                                    <b>{claim.method}</b>
                                </div>
                            )}
                            {claim.sender_number && (
                                <div>
                                    <span>{t('Sender')}</span>
                                    <b>{claim.sender_number}</b>
                                </div>
                            )}
                            {claim.trx_id && (
                                <div>
                                    <span>TrxID</span>
                                    <code>{claim.trx_id}</code>
                                </div>
                            )}
                        </div>
                    )}

                    {claim.admin_note && (
                        <div className="bill-receipt-note">
                            <b>{t('Team note')}:</b> {claim.admin_note}
                        </div>
                    )}
                </div>

                <div className="bill-receipt-foot bill-no-print">
                    <button type="button" className="btn" onClick={onClose}>
                        {t('Close')}
                    </button>
                    <button type="button" className="btn pri" onClick={() => window.print()}>
                        <Printer size={15} />
                        <span>{t('Print receipt')}</span>
                    </button>
                </div>
            </div>
        </div>
    );
}

export default function Index({
    balance = 0,
    pointsPerOrder = 1,
    threshold = 50,
    blocked = false,
    low = false,
    pendingApproval = false,
    pack = null,
    packs = [],
    onboardingFee = 0,
    firstPurchase = true,
    paymentInstructions = '',
    platformPayment = [],
    openClaim = null,
    pastClaims = [],
    pastClaimsTotal = 0,
    preselectedPackId = null,
    ledger = { data: [], current_page: 1, last_page: 1 },
}) {
    const safePacks = Array.isArray(packs) ? packs : [];
    const safePastClaims = Array.isArray(pastClaims) ? pastClaims : [];
    const safeLedger = ledger && Array.isArray(ledger.data) ? ledger : { data: [], current_page: 1, last_page: 1 };

    const [cartPack, setCartPack] = useState(null);
    const [receiptClaim, setReceiptClaim] = useState(null);
    const [ledgerFilter, setLedgerFilter] = useState('all');

    const pages = useMemo(() => {
        const arr = [];
        for (let p = 1; p <= (safeLedger.last_page || 1); p += 1) arr.push(p);
        return arr;
    }, [safeLedger.last_page]);

    const lastRejected =
        !openClaim && safePastClaims.length > 0 && safePastClaims[0].status === 'rejected'
            ? safePastClaims[0]
            : null;

    const expiryDate = pack
        ? pack.validity_type === 'yearly_wallet'
            ? pack.wallet_expires_at
            : pack.cycle_end
        : null;
    const daysLeft = useMemo(() => computeDaysLeft(expiryDate), [expiryDate]);

    const filteredLedger = useMemo(() => {
        if (ledgerFilter === 'all') return safeLedger.data;
        return safeLedger.data.filter((row) => {
            const k = normalizeLedgerKind(row.kind);
            if (ledgerFilter === 'deduct') return k === 'deduct';
            if (ledgerFilter === 'credits') return k === 'purchase' || k === 'manual_credit' || k === 'refund';
            return true;
        });
    }, [safeLedger.data, ledgerFilter]);

    useEffect(() => {
        if (preselectedPackId && !openClaim) {
            const el = document.getElementById(`pack-row-${preselectedPackId}`);
            if (el) el.scrollIntoView({ block: 'center', behavior: 'smooth' });
        }
    }, [preselectedPackId, openClaim]);

    const buy = (packId) => router.post('/billing/claims', { pack_id: packId }, { preserveScroll: true });

    const cartTotals = cartPack
        ? computePackTotal(cartPack.price_bdt, onboardingFee, firstPurchase)
        : { packPrice: 0, onboardingFee: 0, total: 0 };

    const balanceState = blocked || Number(balance) <= 0 ? 'zero' : low ? 'low' : 'healthy';

    const scrollToPacks = () => {
        document.getElementById('billing-packs')?.scrollIntoView({ behavior: 'smooth', block: 'start' });
    };

    return (
        <AppLayout>
            <Head title={t('Points & Billing')} />

            <div className="bill-page">
                <header className="sn-page-head">
                    <div className="sn-page-head-left">
                        <h1 className="sn-page-title">{t('Points & Billing')}</h1>
                        <p className="sn-page-sub">
                            {t('One point is spent every time a new unique order enters your shop. Points are never refunded — even if the order is later cancelled or returned.')}
                        </p>
                    </div>
                    <div className="sn-page-head-actions">
                        <Link href="/pricing" className="btn">
                            <span>{t('See full pricing')}</span>
                            <ExternalLink size={14} />
                        </Link>
                        {!openClaim && (
                            <button type="button" className="btn pri" onClick={scrollToPacks}>
                                <Coins size={15} />
                                <span>{pack ? t('Top Up / Change Pack') : t('Choose a Pack')}</span>
                            </button>
                        )}
                    </div>
                </header>

                {/* Status Banners — unmistakable, calm, never frightening */}
                {pendingApproval ? (
                    <div className="bill-banner bill-banner-blue" role="status">
                        <Info size={20} className="bill-banner-ico" />
                        <div className="bill-banner-copy">
                            <b>{t('Your account is under review')}</b>
                            <span>
                                {t('You can buy a points pack now so your shop is ready to take orders the moment our team approves your account.')}
                            </span>
                        </div>
                    </div>
                ) : blocked ? (
                    <div className="bill-banner bill-banner-red" role="alert">
                        <Lock size={20} className="bill-banner-ico" />
                        <div className="bill-banner-copy">
                            <b>{t('Your shop is view-only right now (0 points left).')}</b>
                            <span>
                                {t('New orders and edits are paused until you top up. All your past orders, customers, and products stay completely safe.')}
                            </span>
                        </div>
                        {!openClaim && (
                            <button type="button" className="btn pri sm" onClick={scrollToPacks}>
                                {t('Top Up Now')}
                            </button>
                        )}
                    </div>
                ) : null}

                {!pendingApproval && !blocked && low && (
                    <div className="bill-banner bill-banner-amber" role="status">
                        <AlertTriangle size={20} className="bill-banner-ico" />
                        <div className="bill-banner-copy">
                            <b>{t('Points are running low.')}</b>
                            <span>
                                {t('Top up soon so your orders never pause. Your warning threshold is')} {num(threshold)}{' '}
                                {t('points')}.
                            </span>
                        </div>
                        {!openClaim && (
                            <button type="button" className="btn sm" onClick={scrollToPacks}>
                                {t('Choose a Pack')}
                            </button>
                        )}
                    </div>
                )}

                {lastRejected && (
                    <div className="bill-banner bill-banner-red" role="alert">
                        <ShieldAlert size={20} className="bill-banner-ico" />
                        <div className="bill-banner-copy">
                            <b>{t('Your last payment request was not approved.')}</b>
                            {lastRejected.admin_note && (
                                <span className="bill-reject-reason">
                                    <b>{t('Our note')}:</b> {lastRejected.admin_note}
                                </span>
                            )}
                            <span>{t('Pick a pack below to start a new payment request with the correct TrxID.')}</span>
                        </div>
                    </div>
                )}

                {/* Hero KPI Strip: Points Balance + Current Pack & Days Left + Rate */}
                <section className="bill-kpis" aria-label={t('Points summary')}>
                    <div className={`card bill-kpi-card bill-kpi-balance bill-kpi-${balanceState}`}>
                        <div className="bill-kpi-top">
                            <span className="bill-kpi-label">{t('POINTS BALANCE')}</span>
                            <span className={`bill-status-tag bill-tag-${balanceState === 'zero' ? 'red' : balanceState === 'low' ? 'amber' : 'green'}`}>
                                {balanceState === 'zero'
                                    ? t('View-only block')
                                    : balanceState === 'low'
                                        ? t('Running low')
                                        : t('Active')}
                            </span>
                        </div>
                        <div className="bill-kpi-big">{num(balance)}</div>
                        <div className="bill-kpi-foot">
                            <span>{t('points left')}</span>
                            <span>
                                {t('Warning at')} {num(threshold)}
                            </span>
                        </div>
                    </div>

                    <div className="card bill-kpi-card">
                        <div className="bill-kpi-top">
                            <span className="bill-kpi-label">{t('CURRENT PACK')}</span>
                            {daysLeft !== null && (
                                <span className={`bill-status-tag ${daysLeft <= 5 ? 'bill-tag-amber' : 'bill-tag-purple'}`}>
                                    <Clock size={12} />
                                    <span>
                                        {daysLeft} {daysLeft === 1 ? t('day left') : t('days left')}
                                    </span>
                                </span>
                            )}
                        </div>
                        <div className="bill-kpi-mid">{pack ? pack.name : t('No pack yet')}</div>
                        <div className="bill-kpi-desc">
                            {pack && (pack.validity_type === 'monthly' || pack.validity_type === 'custom') && pack.cycle_end
                                ? `${t('Points reset on')} ${pack.cycle_end}`
                                : null}
                            {pack && pack.validity_type === 'yearly_wallet' && pack.wallet_expires_at
                                ? `${t('Wallet valid until')} ${pack.wallet_expires_at}`
                                : null}
                            {!pack && Number(balance) <= 0 ? t('Buy a pack below to start taking orders') : null}
                            {!pack && Number(balance) > 0 ? t('Points added by the Scalenow Bd team') : null}
                        </div>
                        {pack && Array.isArray(pack.feature_labels) && pack.feature_labels.length > 0 && (
                            <div className="bill-feature-line">
                                <Sparkles size={13} />
                                <span>
                                    {t('Includes')} {pack.feature_labels.join(', ')}
                                </span>
                            </div>
                        )}
                    </div>

                    <div className="card bill-kpi-card">
                        <div className="bill-kpi-top">
                            <span className="bill-kpi-label">{t('POINT RULE')}</span>
                            <Coins size={16} className="bill-kpi-ico" />
                        </div>
                        <div className="bill-kpi-mid">
                            {num(pointsPerOrder)}{' '}
                            {Number(pointsPerOrder) === 1 ? t('point per order') : t('points per order')}
                        </div>
                        <div className="bill-kpi-desc">
                            {t('Counted once per unique order. Cancelled or returned orders do not refund points.')}
                        </div>
                    </div>
                </section>

                {/* Open Claim Top-Up Journey */}
                {openClaim && (
                    <PendingClaimCard
                        claim={openClaim}
                        paymentInstructions={paymentInstructions}
                        platformPayment={platformPayment}
                    />
                )}

                {/* Main Two-Column Body: Packs + Past Requests | Points Usage History */}
                <div className="bill-2col">
                    <div className="bill-col-left">
                        <section className="card bill-section" id="billing-packs">
                            <div className="bill-section-head">
                                <div>
                                    <h3>{openClaim ? t('Available packs') : t('Choose a points pack')}</h3>
                                    <p>
                                        {t('Manual payment via bKash, Nagad, or Bank. Submit TrxID and our team approves your points.')}
                                    </p>
                                </div>
                                <Package size={18} className="bill-sec-ico" />
                            </div>

                            <div className="bill-notice-strip">
                                <Info size={15} />
                                <span>
                                    {t('A monthly pack replaces your current points balance when approved — leftover points do not carry over.')}
                                </span>
                            </div>

                            {!firstPurchase && Number(onboardingFee) > 0 && (
                                <div className="bill-onboarding-note">
                                    {t('A one-time onboarding fee of')} <b>{tk(onboardingFee)}</b>{' '}
                                    {t('applies to your first purchase.')}
                                </div>
                            )}

                            <div className="bill-packs-list">
                                {safePacks.map((p) => {
                                    const totals = computePackTotal(p.price_bdt, onboardingFee, firstPurchase);
                                    const isCurrent = pack && Number(pack.id) === Number(p.id);
                                    const isPreselected =
                                        preselectedPackId && Number(preselectedPackId) === Number(p.id) && !openClaim;
                                    return (
                                        <div
                                            key={p.id}
                                            id={`pack-row-${p.id}`}
                                            className={`bill-pack-item ${isPreselected ? 'is-selected' : ''} ${isCurrent ? 'is-current' : ''}`}
                                        >
                                            <div className="bill-pack-info">
                                                <div className="bill-pack-title-row">
                                                    <span className="bill-pack-name">{p.name}</span>
                                                    {isCurrent && (
                                                        <span className="bill-status-tag bill-tag-purple">
                                                            {t('Current')}
                                                        </span>
                                                    )}
                                                    <span className="bill-pack-validity">
                                                        {p.validity_type === 'custom'
                                                            ? `${t('Custom')} - ${toLocaleDigits(p.validity_days || 30)} ${t('days')}`
                                                            : p.validity_type === 'monthly'
                                                                ? t('Monthly')
                                                                : t('Yearly wallet')}
                                                    </span>
                                                </div>
                                                <div className="bill-pack-meta">
                                                    <b>
                                                        {num(p.credits)} {t('points')}
                                                    </b>
                                                    <span>·</span>
                                                    <span>
                                                        {tk(p.rate)} / {t('order')}
                                                    </span>
                                                </div>
                                                {Array.isArray(p.feature_labels) && p.feature_labels.length > 0 && (
                                                    <div className="bill-pack-feats">
                                                        {p.feature_labels.join(' · ')}
                                                    </div>
                                                )}
                                            </div>

                                            <div className="bill-pack-cta">
                                                <div className="bill-pack-price">{tk(p.price_bdt)}</div>
                                                {totals.onboardingFee > 0 && (
                                                    <div className="bill-pack-fee-sub">
                                                        {t('Total')}: <b>{tk(totals.total)}</b> ({t('incl.')}{' '}
                                                        {tk(totals.onboardingFee)})
                                                    </div>
                                                )}
                                                {!openClaim && (
                                                    <button
                                                        type="button"
                                                        className="btn pri sm"
                                                        onClick={() => setCartPack(p)}
                                                    >
                                                        {t('Buy')}
                                                    </button>
                                                )}
                                            </div>
                                        </div>
                                    );
                                })}

                                {safePacks.length === 0 && (
                                    <div className="bill-empty-box">
                                        <Package size={24} />
                                        <p>{t('No packs are on sale right now.')}</p>
                                    </div>
                                )}
                            </div>

                            {openClaim && (
                                <div className="bill-open-lock-note">
                                    {t('You already have a payment request in progress — finish it above before starting another.')}
                                </div>
                            )}

                            {!openClaim && Array.isArray(platformPayment) && platformPayment.length > 0 && (
                                <div className="bill-pay-nums bill-pay-nums-inline">
                                    <div className="bill-pay-nums-title">{t('Pay to these numbers (Personal)')}</div>
                                    {platformPayment.map((n) => (
                                        <CopyNumberRow key={n.method || n.label} item={n} />
                                    ))}
                                    {paymentInstructions ? (
                                        <div className="bill-instructions-muted">{paymentInstructions}</div>
                                    ) : null}
                                </div>
                            )}
                        </section>

                        {safePastClaims.length > 0 && (
                            <section className="card bill-section">
                                <div className="bill-section-head">
                                    <div>
                                        <h3>{t('Your payment requests')}</h3>
                                        <p>{t('Manual top-up history and team approval status.')}</p>
                                    </div>
                                    <Receipt size={18} className="bill-sec-ico" />
                                </div>

                                <div className="bill-claims-list">
                                    {safePastClaims.map((c) => {
                                        const meta = CLAIM_META[c.status] || {
                                            label: c.status,
                                            tone: 'neutral',
                                            Icon: FileText,
                                        };
                                        return (
                                            <div key={c.id} className="bill-past-row">
                                                <div className="bill-past-main">
                                                    <div className="bill-past-title">
                                                        <b>{c.pack_name}</b>
                                                        <span>— {tk(c.total_bdt)}</span>
                                                        {Number(c.onboarding_fee_bdt) > 0 && (
                                                            <small>
                                                                ({t('pack')} {tk(c.amount_bdt)} + {t('onboarding')}{' '}
                                                                {tk(c.onboarding_fee_bdt)})
                                                            </small>
                                                        )}
                                                    </div>
                                                    <div className="bill-past-sub">
                                                        <span>{c.when}</span>
                                                        {c.method && <span>· {c.method}</span>}
                                                        {c.trx_id && <code>{c.trx_id}</code>}
                                                    </div>
                                                    {c.status === 'rejected' && c.admin_note && (
                                                        <div className="bill-past-reject">
                                                            <b>{t('Reason')}:</b> {c.admin_note}
                                                        </div>
                                                    )}
                                                </div>

                                                <div className="bill-past-right">
                                                    <span className={`bill-status-tag bill-tag-${meta.tone}`}>
                                                        {t(meta.label)}
                                                    </span>
                                                    <button
                                                        type="button"
                                                        className="btn sm"
                                                        onClick={() => setReceiptClaim(c)}
                                                    >
                                                        <FileText size={13} />
                                                        <span>{t('Receipt')}</span>
                                                    </button>
                                                </div>
                                            </div>
                                        );
                                    })}
                                </div>

                                {pastClaimsTotal > safePastClaims.length && (
                                    <div className="bill-past-more">
                                        {t('Showing the latest :shown of :total payment requests', {
                                            shown: safePastClaims.length,
                                            total: pastClaimsTotal,
                                        })}
                                    </div>
                                )}
                            </section>
                        )}
                    </div>

                    {/* Right Column: Points Usage History (Desktop Table + 390px Phone Cards) */}
                    <section className="card bill-ledger-card">
                        <div className="bill-ledger-head">
                            <div>
                                <h3>{t('Points history')}</h3>
                                <p>{t('Every point deducted per order and every approved top-up.')}</p>
                            </div>
                            <div className="bill-ledger-tabs" role="tablist" aria-label={t('Filter history')}>
                                {[
                                    ['all', t('All')],
                                    ['deduct', t('Orders')],
                                    ['credits', t('Top-ups')],
                                ].map(([key, label]) => (
                                    <button
                                        key={key}
                                        type="button"
                                        role="tab"
                                        aria-selected={ledgerFilter === key}
                                        className={`bill-tab-btn ${ledgerFilter === key ? 'active' : ''}`}
                                        onClick={() => setLedgerFilter(key)}
                                    >
                                        {label}
                                    </button>
                                ))}
                            </div>
                        </div>

                        {/* Desktop Table */}
                        <div className="tbl-wrap bill-ledger-desktop">
                            <table className="tbl">
                                <thead>
                                    <tr>
                                        <th>{t('When')}</th>
                                        <th>{t('What')}</th>
                                        <th style={{ textAlign: 'right' }}>{t('Points')}</th>
                                        <th style={{ textAlign: 'right' }}>{t('Balance')}</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {filteredLedger.map((r) => {
                                        const nk = normalizeLedgerKind(r.kind);
                                        const meta = KIND_META[nk] || { label: r.kind, tone: 'neutral' };
                                        const isNeg = Number(r.amount) < 0;
                                        return (
                                            <tr key={r.id}>
                                                <td className="bill-td-when">{r.when}</td>
                                                <td>
                                                    <span className={`bill-status-tag bill-tag-${meta.tone}`}>
                                                        {t(meta.label)}
                                                    </span>
                                                    <div className="bill-td-note">
                                                        {r.invoice ? `${t('Order')} ${r.invoice}` : r.note || ''}
                                                    </div>
                                                </td>
                                                <td className={`bill-td-amt ${isNeg ? 'is-neg' : 'is-pos'}`}>
                                                    {Number(r.amount) > 0 ? '+' : ''}
                                                    {num(r.amount)}
                                                </td>
                                                <td className="bill-td-bal">{num(r.balance_after)}</td>
                                            </tr>
                                        );
                                    })}
                                    {filteredLedger.length === 0 && (
                                        <tr>
                                            <td colSpan={4}>
                                                <div className="bill-empty-box">
                                                    <Coins size={24} />
                                                    <p>{t('No points activity recorded yet.')}</p>
                                                </div>
                                            </td>
                                        </tr>
                                    )}
                                </tbody>
                            </table>
                        </div>

                        {/* Phone Cards (<= 767px) */}
                        <div className="bill-ledger-mobile">
                            {filteredLedger.map((r) => {
                                const nk = normalizeLedgerKind(r.kind);
                                const meta = KIND_META[nk] || { label: r.kind, tone: 'neutral' };
                                const isNeg = Number(r.amount) < 0;
                                return (
                                    <div key={r.id} className="bill-mcard">
                                        <div className="bill-mcard-top">
                                            <span className={`bill-status-tag bill-tag-${meta.tone}`}>
                                                {t(meta.label)}
                                            </span>
                                            <span className={`bill-mcard-amt ${isNeg ? 'is-neg' : 'is-pos'}`}>
                                                {Number(r.amount) > 0 ? '+' : ''}
                                                {num(r.amount)} {t('pts')}
                                            </span>
                                        </div>
                                        <div className="bill-mcard-note">
                                            {r.invoice ? `${t('Order')} ${r.invoice}` : r.note || '—'}
                                        </div>
                                        <div className="bill-mcard-foot">
                                            <span>{r.when}</span>
                                            <span>
                                                {t('Balance')}: <b>{num(r.balance_after)}</b>
                                            </span>
                                        </div>
                                    </div>
                                );
                            })}
                            {filteredLedger.length === 0 && (
                                <div className="bill-empty-box">
                                    <Coins size={24} />
                                    <p>{t('No points activity recorded yet.')}</p>
                                </div>
                            )}
                        </div>

                        {safeLedger.last_page > 1 && (
                            <div className="bill-pagination">
                                {pages.map((p) => (
                                    <button
                                        key={p}
                                        type="button"
                                        className={p === safeLedger.current_page ? 'btn pri sm' : 'btn sm'}
                                        onClick={() => router.get('/billing', { page: p }, { preserveScroll: true })}
                                    >
                                        {p}
                                    </button>
                                ))}
                            </div>
                        )}
                    </section>
                </div>
            </div>

            {/* Pack Purchase Cart Confirmation Modal */}
            {cartPack && (
                <div className="sn-modal-backdrop" onClick={() => setCartPack(null)}>
                    <div
                        className="sn-modal bill-cart-modal"
                        role="dialog"
                        aria-modal="true"
                        aria-label={t('Confirm pack order')}
                        onClick={(e) => e.stopPropagation()}
                    >
                        <div className="bill-cart-head">
                            <div>
                                <h3>{t('Confirm your points pack')}</h3>
                                <p>{t('Review the amount, then create your manual payment request.')}</p>
                            </div>
                            <button
                                type="button"
                                className="btn sm"
                                onClick={() => setCartPack(null)}
                                aria-label={t('Close')}
                            >
                                <X size={16} />
                            </button>
                        </div>

                        <div className="bill-breakdown bill-cart-breakdown">
                            <div className="bill-breakdown-row">
                                <span>
                                    {cartPack.name} ({num(cartPack.credits)} {t('points')})
                                </span>
                                <b>{tk(cartTotals.packPrice)}</b>
                            </div>
                            {cartTotals.onboardingFee > 0 && (
                                <div className="bill-breakdown-row">
                                    <span>{t('Onboarding fee (one-time)')}</span>
                                    <b>{tk(cartTotals.onboardingFee)}</b>
                                </div>
                            )}
                            <div className="bill-breakdown-row bill-breakdown-total">
                                <span>{t('Total to pay')}</span>
                                <b>{tk(cartTotals.total)}</b>
                            </div>
                        </div>

                        <div className="bill-cart-note">
                            <Info size={14} />
                            <span>
                                {t('No automatic charge. Next, you will see our bKash/Nagad numbers and submit your TrxID.')}
                            </span>
                        </div>

                        <div className="bill-cart-actions">
                            <button
                                type="button"
                                className="btn pri"
                                onClick={() => {
                                    const id = cartPack.id;
                                    setCartPack(null);
                                    buy(id);
                                }}
                            >
                                <span>{t('Proceed to Pay')}</span>
                                <ArrowRight size={15} />
                            </button>
                            <button type="button" className="btn" onClick={() => setCartPack(null)}>
                                {t('Cancel')}
                            </button>
                        </div>
                    </div>
                </div>
            )}

            {/* Printable Receipt Modal */}
            <ReceiptModal claim={receiptClaim} onClose={() => setReceiptClaim(null)} />
        </AppLayout>
    );
}
