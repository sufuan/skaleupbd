import { useMemo, useState } from 'react';
import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import { AlertTriangle, CheckCircle2, Eye, RotateCcw, ShieldCheck, Sparkles } from 'lucide-react';
import AppLayout from '@/Layouts/AppLayout';
import { confirmDialog } from '@/lib/confirm';
import {
    canApproveClaim,
    getClaimDuplicateInfo,
    getRegistrationApprovalCredit,
} from '@/lib/finalStepModules';
import { t } from '@/lib/i18n';
import { tk, toLocaleDigits } from '@/lib/money';
import './PlatformAdmin.css';

const num = (n) => toLocaleDigits(Number(n || 0).toLocaleString('en-IN'));

function ClaimActions({ c, allClaims }) {
    const reject = useForm({ admin_note: '' });
    const [showReject, setShowReject] = useState(false);
    const guard = canApproveClaim(c, allClaims);
    const dupInfo = getClaimDuplicateInfo(c, allClaims);

    const approve = async () => {
        if (!guard.allowed) return;
        const isCallMinutes = c.kind === 'call_minutes';
        const msg = isCallMinutes
            ? `${t('Approve this payment and credit')} ${num(c.call_minutes)} ${t('call minutes to this seller?')}`
            : ((c.seller_pending
                ? `${t('Approve this payment, credit')} ${num(c.pack_credits)} ${t('points and activate this seller? Their account is still pending - this one approval opens it.')}`
                : `${t('Approve this payment and credit')} ${num(c.pack_credits)} ${t('points to this seller?')}`)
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
            <div style={{ display: 'inline-flex', gap: 6, alignItems: 'center', flexWrap: 'wrap' }}>
                <button
                    type="button"
                    className="btn pri"
                    disabled={!guard.allowed}
                    title={!guard.allowed ? t('Duplicate TrxID detected. Reject instead of double-crediting.') : ''}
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
            </div>
            {dupInfo.isDuplicate && (
                <div className="pa-muted" style={{ color: 'var(--bad)', marginTop: 4 }}>
                    {dupInfo.alreadyApproved
                        ? t('Blocked: TrxID was already approved earlier.')
                        : t('Warning: Duplicate TrxID found in another claim.')}
                </div>
            )}
            {showReject && (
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

function ApprovalCard({ seller, regCredit }) {
    const reject = useForm({ status_note: '' });
    const [showReject, setShowReject] = useState(false);
    const [showReset, setShowReset] = useState(false);
    const [resetMode, setResetMode] = useState('selective');
    const [resetCats, setResetCats] = useState(['orders']);
    const [resetConfirm, setResetConfirm] = useState('');
    const [resetBusy, setResetBusy] = useState(false);
    const st = seller.approval_status || 'approved';

    const RESET_CATEGORIES = [
        { key: 'orders', label: 'Orders & Invoices' },
        { key: 'products', label: 'Products & Stock' },
        { key: 'customers', label: 'Customers' },
        { key: 'messages', label: 'Inbox Messages & AI Logs' },
        { key: 'finance', label: 'Finance Transactions' },
    ];

    const toggleResetCat = (key) => {
        setResetCats((cur) => (cur.includes(key) ? cur.filter((x) => x !== key) : [...cur, key]));
    };

    const doReset = (e) => {
        e.preventDefault();
        if (resetConfirm.trim() !== 'RESET') return;
        if (resetMode === 'selective' && resetCats.length === 0) return;
        setResetBusy(true);
        router.post(
            `/admin/sellers/${seller.id}/reset-data`,
            {
                mode: resetMode,
                categories: resetMode === 'full' ? ['orders', 'products', 'customers', 'messages', 'finance'] : resetCats,
                confirm_text: resetConfirm.trim(),
            },
            {
                preserveScroll: true,
                onSuccess: () => {
                    setShowReset(false);
                    setResetConfirm('');
                },
                onFinish: () => setResetBusy(false),
            },
        );
    };

    const approve = async () => {
        const creditText = regCredit.hasPackage && regCredit.credits > 0
            ? ` ${t('It also credits')} ${num(regCredit.credits)} ${t('points from')} ${regCredit.packName} ${t('in one click.')}`
            : '';
        const msg = st === 'rejected'
            ? `${t('Restore this seller? Their full dashboard opens right away.')}`
            : `${t('Approve this seller? Their full dashboard opens right away.')}${creditText}`;
        if (await confirmDialog(msg)) {
            router.post(`/admin/sellers/${seller.id}/approve`, {}, { preserveScroll: true });
        }
    };

    const doReject = (e) => {
        e.preventDefault();
        if (!reject.data.status_note.trim()) return;
        reject.post(`/admin/sellers/${seller.id}/reject`, {
            preserveScroll: true,
            onSuccess: () => {
                reject.reset();
                setShowReject(false);
            },
        });
    };

    return (
        <div
            className="pa-card pa-card-pad"
            style={st === 'pending' ? { borderColor: 'var(--warn-line)' } : st === 'rejected' ? { borderColor: 'var(--bad-line)' } : undefined}
        >
            <div style={{ display: 'flex', alignItems: 'center', justifyContent: 'space-between', gap: 10, flexWrap: 'wrap' }}>
                <h2 className="pa-card-title" style={{ display: 'flex', alignItems: 'center', gap: 8 }}>
                    <ShieldCheck size={17} aria-hidden="true" />
                    <span>{t('Account approval')}</span>
                </h2>
                <div style={{ display: 'flex', alignItems: 'center', gap: 6, flexWrap: 'wrap' }}>
                    {st === 'approved' && <span className="pill green">{t('Approved')}</span>}
                    {st === 'pending' && <span className="pill amber">{t('Pending approval')}</span>}
                    {st === 'rejected' && <span className="pill red">{t('Suspended')}</span>}
                    {seller.previously_rejected && <span className="pill red">{t('Previously rejected')}</span>}
                </div>
            </div>

            {st === 'approved' && seller.approved_at && (
                <div className="pa-muted" style={{ marginTop: 6 }}>{t('Approved on')}: {seller.approved_at}</div>
            )}
            {st === 'rejected' && seller.status_note && (
                <div className="pa-alert is-bad" style={{ marginTop: 10 }}>
                    <div className="pa-alert-main">
                        <AlertTriangle size={16} className="pa-alert-ic" aria-hidden="true" />
                        <span>{seller.status_note}</span>
                    </div>
                </div>
            )}

            {/* Clear 1-click registration package points rule */}
            <div className="pa-rule-box">
                <Sparkles size={17} aria-hidden="true" style={{ color: 'var(--sn-acc)', flexShrink: 0, marginTop: 2 }} />
                <div>
                    <strong>{t('One-click approval rule')}:</strong>{' '}
                    {regCredit.hasPackage && regCredit.credits > 0 ? (
                        <>
                            {t('Approving a new seller activates the account and credits')}{' '}
                            <strong className="sn-num">{num(regCredit.credits)} {t('points')}</strong>{' '}
                            {t('from their registration package')} (<strong>{regCredit.packName}</strong>
                            {regCredit.price > 0 ? ` · ${tk(regCredit.price)}` : ''}) {t('in a single click.')}
                        </>
                    ) : (
                        t('Approving a new seller activates the account and credits the selected registration package points in a single click.')
                    )}
                </div>
            </div>

            <div style={{ marginTop: 12, display: 'flex', gap: 8, flexWrap: 'wrap', alignItems: 'center' }}>
                {st !== 'approved' && (
                    <button type="button" className="btn pri" onClick={approve}>
                        <CheckCircle2 size={15} aria-hidden="true" />
                        <span>
                            {st === 'rejected'
                                ? t('Restore seller')
                                : regCredit.credits > 0
                                    ? `${t('Approve seller')} (+${num(regCredit.credits)} ${t('points')})`
                                    : t('Approve seller')}
                        </span>
                    </button>
                )}
                <button
                    type="button"
                    className="pa-btn-danger"
                    onClick={() => { setShowReject((s) => !s); setShowReset(false); }}
                >
                    {st === 'approved' ? t('Suspend seller') : st === 'rejected' ? t('Update suspension note') : t('Reject')}
                </button>
                <button
                    type="button"
                    className="btn"
                    style={{ borderColor: 'var(--bad-line, #fecaca)', color: 'var(--bad, #b91c1c)' }}
                    onClick={() => { setShowReset((s) => !s); setShowReject(false); }}
                >
                    <RotateCcw size={14} aria-hidden="true" />
                    <span>{t('Reset Shop Data')}</span>
                </button>
            </div>

            {showReset && (
                <form
                    onSubmit={doReset}
                    style={{
                        marginTop: 12,
                        padding: 16,
                        borderRadius: 10,
                        border: '1px solid var(--bad-line, #fecaca)',
                        background: 'var(--bad-bg, rgba(220, 38, 38, 0.06))',
                    }}
                >
                    <div style={{ fontWeight: 700, fontSize: 14, color: 'var(--bad, #b91c1c)', marginBottom: 4 }}>
                        {t('Reset Shop Data')} ({seller.name})
                    </div>
                    <div className="pa-muted" style={{ marginBottom: 12 }}>
                        {t('This removes operational records for this shop only. Login accounts, wallet balance and other sellers are never affected.')}
                    </div>

                    <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap', marginBottom: 12 }}>
                        <button
                            type="button"
                            className={`btn ${resetMode === 'selective' ? 'pri' : ''}`}
                            onClick={() => setResetMode('selective')}
                        >
                            {t('Selective Reset')}
                        </button>
                        <button
                            type="button"
                            className={`btn ${resetMode === 'full' ? 'pri' : ''}`}
                            onClick={() => setResetMode('full')}
                        >
                            {t('Full Reset (Start from zero)')}
                        </button>
                    </div>

                    {resetMode === 'selective' && (
                        <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap', marginBottom: 12 }}>
                            {RESET_CATEGORIES.map((cat) => {
                                const on = resetCats.includes(cat.key);
                                return (
                                    <label
                                        key={cat.key}
                                        style={{
                                            display: 'inline-flex',
                                            alignItems: 'center',
                                            gap: 6,
                                            padding: '6px 10px',
                                            borderRadius: 8,
                                            border: `1px solid ${on ? 'var(--bad, #dc2626)' : 'var(--line)'}`,
                                            background: on ? 'var(--bad-bg, rgba(220, 38, 38, 0.08))' : 'var(--card)',
                                            fontSize: 12.5,
                                            fontWeight: 600,
                                            cursor: 'pointer',
                                        }}
                                    >
                                        <input
                                            type="checkbox"
                                            checked={on}
                                            onChange={() => toggleResetCat(cat.key)}
                                        />
                                        <span>{t(cat.label)}</span>
                                    </label>
                                );
                            })}
                        </div>
                    )}

                    <div style={{ display: 'flex', gap: 8, alignItems: 'center', flexWrap: 'wrap' }}>
                        <input
                            className="pa-fld pa-fld-sm"
                            placeholder={t('Type RESET to confirm')}
                            value={resetConfirm}
                            onChange={(e) => setResetConfirm(e.target.value)}
                            required
                        />
                        <button
                            type="submit"
                            className="pa-btn-danger"
                            disabled={resetBusy || resetConfirm.trim() !== 'RESET' || (resetMode === 'selective' && resetCats.length === 0)}
                        >
                            {resetBusy ? t('Resetting...') : t('Confirm Reset')}
                        </button>
                        <button type="button" className="btn" onClick={() => { setShowReset(false); setResetConfirm(''); }}>
                            {t('Cancel')}
                        </button>
                    </div>
                </form>
            )}

            {showReject && (
                <form onSubmit={doReject} className="pa-reject-form">
                    <input
                        className="pa-fld pa-fld-sm"
                        placeholder={t('Why? The seller sees this note')}
                        value={reject.data.status_note}
                        onChange={(e) => reject.setData('status_note', e.target.value)}
                        required
                    />
                    <button
                        type="submit"
                        className="pa-btn-danger"
                        disabled={reject.processing || !reject.data.status_note.trim()}
                    >
                        {st === 'approved' ? t('Confirm suspend') : t('Confirm reject')}
                    </button>
                </form>
            )}

            {st === 'approved' && (
                <div className="pa-muted" style={{ marginTop: 8 }}>
                    {t('Suspending stops their dashboard, storefront and API until you approve them again.')}
                </div>
            )}
        </div>
    );
}

export default function SellerDetail({
    seller = {},
    purchaseHistory = [],
    payments = [],
    packages = [],
    customers = [],
    wallet = {},
    tokenLedger = [],
    claims = [],
}) {
    const profile = useForm({
        name: seller.name || '',
        owner_name: seller.owner_name || '',
        phone: seller.phone || '',
        email: seller.email || '',
        address: seller.address || '',
    });
    const sub = useForm({
        package_id: packages[0]?.id || '',
        amount: '',
        method: 'bKash',
        note: '',
    });
    const pay = useForm({ amount: '', method: 'bKash', note: '' });
    const credit = useForm({ amount: '', note: '' });

    const regCredit = useMemo(
        () => getRegistrationApprovalCredit(seller, packages),
        [seller, packages],
    );

    const saveProfile = (e) => {
        e.preventDefault();
        profile.patch(`/admin/sellers/${seller.id}`, { preserveScroll: true });
    };

    const doSubscribe = async (e) => {
        e.preventDefault();
        const pack = packages.find((x) => String(x.id) === String(sub.data.package_id));
        const bal = num(wallet?.balance || 0);
        const msg = pack?.validity_type === 'monthly' || pack?.validity_type === 'custom'
            ? `${t('Record this purchase? It credits')} ${num(pack.credits)} ${t('points and replaces the current balance of')} ${bal} ${t('points - leftover points do not carry over.')}`
            : `${t('Record this purchase? It credits')} ${num(pack?.credits || 0)} ${t('points. Current balance:')} ${bal} ${t('points.')}`;
        if (await confirmDialog(msg)) {
            sub.post(`/admin/sellers/${seller.id}/subscribe`, {
                preserveScroll: true,
                onSuccess: () => sub.reset('amount', 'note'),
            });
        }
    };

    const doCredit = (e) => {
        e.preventDefault();
        credit.post(`/admin/sellers/${seller.id}/points`, {
            preserveScroll: true,
            onSuccess: () => credit.reset(),
        });
    };

    const doPay = (e) => {
        e.preventDefault();
        pay.post(`/admin/sellers/${seller.id}/payments`, {
            preserveScroll: true,
            onSuccess: () => pay.reset(),
        });
    };

    const doRefund = async () => {
        if (await confirmDialog(t("Refund this seller's first purchase? Their points go to zero and the money rows are reversed. This can be done only once."))) {
            router.post(`/admin/sellers/${seller.id}/refund-first-purchase`, {}, { preserveScroll: true });
        }
    };

    const pkgPrice = packages.find((p) => String(p.id) === String(sub.data.package_id))?.price;
    const isSuspended = seller.approval_status === 'rejected';

    return (
        <AppLayout>
            <Head title={seller.name || t('Seller')} />
            <div className="pa-page">
                <div className="pa-head">
                    <div className="pa-head-left">
                        <div className="pa-title-row">
                            <Link href="/admin/sellers" className="btn-ghost">{t('Back to Sellers')}</Link>
                            <h1 className="pa-title">{seller.name}</h1>
                            {isSuspended
                                ? <span className="pill red">{t('Suspended')}</span>
                                : seller.status === 'active'
                                    ? <span className="pill green">{t('Active')}</span>
                                    : seller.status === 'expired'
                                        ? <span className="pill red">{t('Expired')}</span>
                                        : <span className="pill amber">{t('No package')}</span>}
                        </div>
                        <p className="pa-sub">
                            {seller.owner_name || '—'} · <span dir="ltr">{seller.phone || '—'}</span> · {t('Joined')} {seller.joined || '—'}
                        </p>
                    </div>
                    {Boolean(usePage().props.auth?.user?.is_platform_admin) && (
                        <div className="pa-actions">
                            <button
                                type="button"
                                className="btn pri"
                                onClick={() => router.post(`/admin/sellers/${seller.id}/view`, {}, { preserveState: false })}
                            >
                                <Eye size={15} aria-hidden="true" />
                                <span>{t('View shop')}</span>
                            </button>
                        </div>
                    )}
                </div>

                <div className="pa-kpi-grid">
                    <div className="pa-kpi">
                        <div className="pa-kpi-lbl">{t('POINTS BALANCE')}</div>
                        <div className="pa-kpi-val">{num(wallet?.balance ?? 0)}</div>
                        <div className="pa-kpi-sub">
                            {wallet?.pack
                                ? `${wallet.pack} · ${wallet.cycle_end ? `${t('resets')} ${wallet.cycle_end}` : wallet.wallet_expires_at ? `${t('until')} ${wallet.wallet_expires_at}` : ''}`
                                : t('No pack yet')}
                        </div>
                    </div>
                    <div className="pa-kpi">
                        <div className="pa-kpi-lbl">{t('PAID TO US')}</div>
                        <div className="pa-kpi-val">{tk(seller.paid_total)}</div>
                        <div className="pa-kpi-sub">{t('All time')}</div>
                    </div>
                    <div className="pa-kpi">
                        <div className="pa-kpi-lbl">{t('SHOP BOOKED ORDER VALUE')}</div>
                        <div className="pa-kpi-val">{tk(seller.revenue)}</div>
                        <div className="pa-kpi-sub sn-num">{toLocaleDigits(seller.orders)} {t('orders')}</div>
                    </div>
                    <div className="pa-kpi">
                        <div className="pa-kpi-lbl">{t('SHOP CUSTOMERS')}</div>
                        <div className="pa-kpi-val">{toLocaleDigits(seller.customers)}</div>
                        <div className="pa-kpi-sub">{t('People who buy from this shop')}</div>
                    </div>
                </div>

                <ApprovalCard seller={seller} regCredit={regCredit} />

                <div className="pa-2col">
                    <div className="pa-card pa-card-pad">
                        <h2 className="pa-card-title" style={{ marginBottom: 12 }}>{t('Seller details')}</h2>
                        <form onSubmit={saveProfile}>
                            <label className="pa-lbl">{t('Shop name')}</label>
                            <input className="pa-fld" name="name" value={profile.data.name} onChange={(e) => profile.setData('name', e.target.value)} required />
                            <label className="pa-lbl">{t('Owner name')}</label>
                            <input className="pa-fld" name="owner_name" value={profile.data.owner_name} onChange={(e) => profile.setData('owner_name', e.target.value)} />
                            <label className="pa-lbl">{t('Phone')}</label>
                            <input className="pa-fld" name="phone" value={profile.data.phone} onChange={(e) => profile.setData('phone', e.target.value)} />
                            <label className="pa-lbl">{t('Email')}</label>
                            <input className="pa-fld" name="email" type="email" value={profile.data.email} onChange={(e) => profile.setData('email', e.target.value)} />
                            <label className="pa-lbl">{t('Address')}</label>
                            <input className="pa-fld" name="address" value={profile.data.address} onChange={(e) => profile.setData('address', e.target.value)} />
                            <button type="submit" className="btn-primary" disabled={profile.processing} style={{ marginTop: 14 }}>
                                {t('Save')}
                            </button>
                        </form>
                    </div>

                    <div style={{ display: 'flex', flexDirection: 'column', gap: 12 }}>
                        <div className="pa-card pa-card-pad">
                            <h2 className="pa-card-title" style={{ marginBottom: 10 }}>{t('Record a pack purchase')}</h2>
                            <form onSubmit={doSubscribe}>
                                <label className="pa-lbl">{t('Pack')}</label>
                                <select className="pa-fld" name="package_id" value={sub.data.package_id} onChange={(e) => sub.setData('package_id', e.target.value)}>
                                    {packages.map((p) => (
                                        <option key={p.id} value={p.id}>
                                            {p.name} - {tk(p.price)} · {num(p.credits)} {t('points')} · {p.validity_type === 'custom' ? `${t('Custom')} - ${toLocaleDigits(p.validity_days || 30)} ${t('days')}` : p.validity_type === 'monthly' ? t('Monthly') : t('Yearly wallet')}
                                        </option>
                                    ))}
                                </select>
                                <label className="pa-lbl">
                                    {t('Amount received')} ({t('blank = pack price')}{pkgPrice ? ` ${tk(pkgPrice)}` : ''})
                                </label>
                                <input className="pa-fld" name="amount" type="number" min="0" value={sub.data.amount} onChange={(e) => sub.setData('amount', e.target.value)} placeholder={pkgPrice || ''} />
                                <label className="pa-lbl">{t('Payment method')}</label>
                                <select className="pa-fld" name="method" value={sub.data.method} onChange={(e) => sub.setData('method', e.target.value)}>
                                    <option>bKash</option>
                                    <option>Nagad</option>
                                    <option>Bank</option>
                                    <option>Cash</option>
                                </select>
                                <label className="pa-lbl">{t('Note')}</label>
                                <input className="pa-fld" name="note" value={sub.data.note} onChange={(e) => sub.setData('note', e.target.value)} />
                                <button type="submit" className="btn-primary" disabled={sub.processing} style={{ marginTop: 14 }}>
                                    {t('Credit points + record payment')}
                                </button>
                            </form>
                            {wallet?.first_purchase_at && (
                                <div className="pa-muted" style={{ marginTop: 12 }}>
                                    {t('First purchase')}: {wallet.first_purchase_at}
                                    {wallet.refunded_at && <> · {t('Refunded')}: {wallet.refunded_at}</>}
                                </div>
                            )}
                            {wallet?.refund_eligible && (
                                <button type="button" className="pa-btn-danger" style={{ marginTop: 10 }} onClick={doRefund}>
                                    {t('Refund first purchase (7-day)')}
                                </button>
                            )}
                        </div>

                        <div className="pa-card pa-card-pad">
                            <h2 className="pa-card-title" style={{ marginBottom: 10 }}>{t('Record a payment')}</h2>
                            <form onSubmit={doPay}>
                                <label className="pa-lbl">{t('Amount')}</label>
                                <input className="pa-fld" name="amount" type="number" min="1" value={pay.data.amount} onChange={(e) => pay.setData('amount', e.target.value)} required />
                                <label className="pa-lbl">{t('Payment method')}</label>
                                <select className="pa-fld" name="method" value={pay.data.method} onChange={(e) => pay.setData('method', e.target.value)}>
                                    <option>bKash</option>
                                    <option>Nagad</option>
                                    <option>Bank</option>
                                    <option>Cash</option>
                                </select>
                                <label className="pa-lbl">{t('Note')}</label>
                                <input className="pa-fld" name="note" value={pay.data.note} onChange={(e) => pay.setData('note', e.target.value)} />
                                <button type="submit" className="btn-primary" disabled={pay.processing} style={{ marginTop: 14 }}>
                                    {t('Record payment')}
                                </button>
                            </form>
                        </div>

                        <div className="pa-card pa-card-pad">
                            <h2 className="pa-card-title" style={{ marginBottom: 10 }}>{t('Add points')}</h2>
                            <form onSubmit={doCredit}>
                                <label className="pa-lbl">{t('Amount')}</label>
                                <input className="pa-fld" name="amount" type="number" min="1" step="1" value={credit.data.amount} onChange={(e) => credit.setData('amount', e.target.value)} required />
                                <label className="pa-lbl">{t('Note')}</label>
                                <input className="pa-fld" name="note" value={credit.data.note} onChange={(e) => credit.setData('note', e.target.value)} required />
                                <button type="submit" className="btn-primary" disabled={credit.processing} style={{ marginTop: 14 }}>
                                    {t('Add points')}
                                </button>
                            </form>
                        </div>
                    </div>

                    <div className="pa-card">
                        <div className="pa-card-head">
                            <h2 className="pa-card-title">{t('Package history')}</h2>
                        </div>
                        <div className="pa-table-wrap">
                            <table className="pa-table">
                                <thead>
                                    <tr>
                                        <th>{t('Package')}</th>
                                        <th>{t('Amount')}</th>
                                        <th>{t('Method')}</th>
                                        <th>{t('When')}</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {purchaseHistory.map((p) => (
                                        <tr key={p.id}>
                                            <td style={{ fontWeight: 700 }}>{p.label}</td>
                                            <td className="sn-num">{tk(p.amount)}</td>
                                            <td>{p.method || '—'}</td>
                                            <td className="pa-muted" style={{ whiteSpace: 'nowrap' }}>{p.when}</td>
                                        </tr>
                                    ))}
                                    {purchaseHistory.length === 0 && (
                                        <tr><td colSpan={4} className="pa-empty">{t('No purchases yet')}</td></tr>
                                    )}
                                </tbody>
                            </table>
                        </div>
                    </div>

                    <div className="pa-card">
                        <div className="pa-card-head">
                            <h2 className="pa-card-title">{t('Payments from this seller')}</h2>
                        </div>
                        <div className="pa-table-wrap">
                            <table className="pa-table">
                                <thead>
                                    <tr>
                                        <th>{t('When')}</th>
                                        <th>{t('Amount')}</th>
                                        <th>{t('Method')}</th>
                                        <th>{t('Note')}</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {payments.map((p) => (
                                        <tr key={p.id}>
                                            <td className="pa-muted" style={{ whiteSpace: 'nowrap' }}>{p.when}</td>
                                            <td className="sn-num" style={{ fontWeight: 700 }}>{tk(p.amount)}</td>
                                            <td>{p.method}</td>
                                            <td>{p.note || '—'}</td>
                                        </tr>
                                    ))}
                                    {payments.length === 0 && (
                                        <tr><td colSpan={4} className="pa-empty">{t('No payments yet')}</td></tr>
                                    )}
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>

                {(claims || []).length > 0 && (
                    <div className="pa-card">
                        <div className="pa-card-head">
                            <h2 className="pa-card-title">{t('Payment claims')}</h2>
                        </div>
                        <div className="pa-table-wrap">
                            <table className="pa-table">
                                <thead>
                                    <tr>
                                        <th>{t('When')}</th>
                                        <th>{t('Pack')}</th>
                                        <th>{t('Total')}</th>
                                        <th>{t('Payment')}</th>
                                        <th>{t('Status')}</th>
                                        <th></th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {claims.map((c) => {
                                        const dupInfo = getClaimDuplicateInfo(c, claims);
                                        return (
                                            <tr key={c.id} className={dupInfo.isDuplicate ? 'pa-row-dup' : c.status === 'pending_review' ? 'pa-row-pending' : ''}>
                                                <td className="pa-muted" style={{ whiteSpace: 'nowrap' }}>{c.when}</td>
                                                <td>
                                                    <div style={{ fontWeight: 700 }}>{c.pack_name}</div>
                                                    <div className="pa-muted sn-num">
                                                        {c.kind === 'call_minutes'
                                                            ? `${num(c.call_minutes)} ${t('call minutes')}`
                                                            : `${num(c.pack_credits)} ${t('points')}`}
                                                    </div>
                                                </td>
                                                <td className="sn-num" style={{ fontWeight: 800 }}>{tk(c.total_bdt)}</td>
                                                <td>
                                                    {c.method ? (
                                                        <>
                                                            <div>{c.method}</div>
                                                            <div className="pa-muted sn-num" dir="ltr">{c.sender_number}</div>
                                                            <div className="pa-mono">TrxID {c.trx_id}</div>
                                                        </>
                                                    ) : '—'}
                                                </td>
                                                <td>
                                                    {c.status === 'approved'
                                                        ? <span className="pill green">{t('Approved')}</span>
                                                        : c.status === 'rejected'
                                                            ? <span className="pill red">{t('Rejected')}</span>
                                                            : c.status === 'pending_review'
                                                                ? <span className="pill amber">{t('Waiting for review')}</span>
                                                                : <span className="pill amber">{t('Waiting for payment')}</span>}
                                                    {dupInfo.isDuplicate && (
                                                        <div style={{ marginTop: 4 }}>
                                                            <span className="pill red">{t('Duplicate TrxID')}</span>
                                                        </div>
                                                    )}
                                                    {c.status === 'rejected' && c.admin_note && (
                                                        <div className="pa-muted" style={{ marginTop: 4 }}>{c.admin_note}</div>
                                                    )}
                                                </td>
                                                <td style={{ whiteSpace: 'nowrap' }}>
                                                    {c.status === 'pending_review' && <ClaimActions c={c} allClaims={claims} />}
                                                </td>
                                            </tr>
                                        );
                                    })}
                                </tbody>
                            </table>
                        </div>
                    </div>
                )}

                <div className="pa-card">
                    <div className="pa-card-head">
                        <h2 className="pa-card-title">{t('Points history')}</h2>
                    </div>
                    <div className="pa-table-wrap">
                        <table className="pa-table">
                            <thead>
                                <tr>
                                    <th>{t('When')}</th>
                                    <th>{t('Kind')}</th>
                                    <th>{t('Points')}</th>
                                    <th>{t('Balance')}</th>
                                    <th>{t('Note')}</th>
                                </tr>
                            </thead>
                            <tbody>
                                {(tokenLedger || []).map((r) => (
                                    <tr key={r.id}>
                                        <td className="pa-muted" style={{ whiteSpace: 'nowrap' }}>{r.when}</td>
                                        <td>{t(r.kind)}</td>
                                        <td className={`sn-num ${Number(r.amount) < 0 ? 'pa-neg' : 'pa-pos'}`}>
                                            {Number(r.amount) > 0 ? '+' : ''}{num(r.amount)}
                                        </td>
                                        <td className="sn-num">{num(r.balance_after)}</td>
                                        <td>{r.invoice ? `${t('Order')} ${r.invoice}` : (r.note || '—')}</td>
                                    </tr>
                                ))}
                                {(!tokenLedger || tokenLedger.length === 0) && (
                                    <tr><td colSpan={5} className="pa-empty">{t('No points activity yet')}</td></tr>
                                )}
                            </tbody>
                        </table>
                    </div>
                </div>

                <div className="pa-card">
                    <div className="pa-card-head">
                        <h2 className="pa-card-title">{t("This seller's customers")}</h2>
                    </div>
                    <div className="pa-table-wrap">
                        <table className="pa-table">
                            <thead>
                                <tr>
                                    <th>{t('Customer')}</th>
                                    <th>{t('Phone')}</th>
                                    <th>{t('Orders')}</th>
                                    <th>{t('Total Spent')}</th>
                                    <th>{t('Last Order')}</th>
                                </tr>
                            </thead>
                            <tbody>
                                {customers.map((c) => (
                                    <tr key={c.id}>
                                        <td>
                                            <div style={{ fontWeight: 700 }}>{c.name || '—'}</div>
                                            <div className="pa-muted">{c.address || ''}</div>
                                        </td>
                                        <td className="sn-num" dir="ltr">{c.phone}</td>
                                        <td className="sn-num">{toLocaleDigits(c.delivered)} / {toLocaleDigits(c.orders)}</td>
                                        <td className="sn-num" style={{ fontWeight: 700 }}>{tk(c.spent)}</td>
                                        <td className="pa-muted">{c.last_order || '—'}</td>
                                    </tr>
                                ))}
                                {customers.length === 0 && (
                                    <tr><td colSpan={5} className="pa-empty">{t('This seller has no customers yet')}</td></tr>
                                )}
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </AppLayout>
    );
}
