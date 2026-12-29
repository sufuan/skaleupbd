import { useState } from 'react';
import { Head, Link, useForm, usePage } from '@inertiajs/react';
import { AlertTriangle, Check, Clock, Copy, Smartphone, Wallet } from 'lucide-react';
import GuestLayout from '@/Layouts/GuestLayout';
import PasswordInput from '@/Components/PasswordInput';
import { resolveAuthEdgeState } from '@/lib/finalStepModules';
import { t } from '@/lib/i18n';
import { tk, toLocaleDigits } from '@/lib/money';

function Stepper({ current }) {
    return (
        <div className="sn-reg-steps" aria-label={t('Registration progress')}>
            <div className={`sn-reg-step ${current === 1 ? 'on' : 'done'}`}>
                <span className="sn-reg-dot">{current === 1 ? toLocaleDigits(1) : <Check size={13} strokeWidth={3} aria-hidden="true" />}</span>
                <span>{t('Choose a pack')}</span>
            </div>
            <div className={`sn-reg-line ${current === 2 ? 'done' : ''}`} />
            <div className={`sn-reg-step ${current === 2 ? 'on' : ''}`}>
                <span className="sn-reg-dot">{toLocaleDigits(2)}</span>
                <span>{t('Your details')}</span>
            </div>
        </div>
    );
}

export default function Register({
    pack,
    packs = [],
    onboardingFee = 0,
    verifyEnabled = false,
    verifyChannel = 'email',
    registrationOpen = true,
    maintenance = false,
    paymentInstructions = '',
    platformPayment = [],
}) {
    const mobileRequired = verifyEnabled && verifyChannel !== 'email';
    const pageErrors = usePage().props.errors || {};
    const enabledPayments = Array.isArray(platformPayment)
        ? platformPayment.filter((m) => m && m.method && m.number)
        : [];
    const { data, setData, post, processing, errors, reset } = useForm({
        name: '',
        shop_name: '',
        email: '',
        mobile: '',
        password: '',
        password_confirmation: '',
        pack_id: pack?.id || '',
        payment_method: enabledPayments[0]?.label || '',
        sender_number: '',
        trx_id: '',
    });

    const [step, setStep] = useState(() => (pack || Object.keys(pageErrors).length > 0 ? 2 : 1));
    const [cycleFilter, setCycleFilter] = useState('all');
    const [copiedNum, setCopiedNum] = useState(false);
    const num = (n) => toLocaleDigits(Number(n || 0).toLocaleString('en-IN'));
    const fee = Number(onboardingFee || 0);
    const noPacks = packs.length === 0;
    const closedEdge = resolveAuthEdgeState({
        maintenance,
        registrationOpen: !noPacks && registrationOpen !== false,
    });
    const chosen = packs.find((p) => Number(p.id) === Number(data.pack_id)) || pack || null;
    const monthlyPacks = packs.filter((p) => p.validity_type !== 'yearly_wallet');
    const yearlyPacks = packs.filter((p) => p.validity_type === 'yearly_wallet');
    const hasBothCycles = monthlyPacks.length > 0 && yearlyPacks.length > 0;
    const selectedPayment = enabledPayments.find((m) => m.label === data.payment_method || m.method === data.payment_method) || enabledPayments[0] || null;

    const copyNum = async (val) => {
        try {
            if (navigator.clipboard?.writeText) await navigator.clipboard.writeText(val);
            setCopiedNum(true);
            setTimeout(() => setCopiedNum(false), 1800);
        } catch {
            setCopiedNum(false);
        }
    };

    const submit = (e) => {
        e.preventDefault();
        post(route('register'), { onFinish: () => reset('password', 'password_confirmation') });
    };

    const pickPack = (p) => setData('pack_id', p.id);

    const renderPackCard = (p) => {
        const selected = Number(data.pack_id) === Number(p.id);
        const price = Number(p.price_bdt ?? p.price ?? 0);
        return (
            <div
                key={p.id}
                className={`sn-reg-pack${selected ? ' sel' : ''}`}
                role="radio"
                aria-checked={selected}
                tabIndex={0}
                onClick={() => pickPack(p)}
                onKeyDown={(e) => {
                    if (e.key === 'Enter' || e.key === ' ') {
                        e.preventDefault();
                        pickPack(p);
                    }
                }}
            >
                <div className="sn-reg-pack-name">
                    <span>{p.name}</span>
                    <span className="sn-reg-radio"><i /></span>
                </div>
                <div className="sn-reg-price">
                    {tk(price)}
                    <span>
                        {' '}
                        {p.validity_type === 'custom'
                            ? `/ ${toLocaleDigits(p.validity_days || 30)} ${t('days')}`
                            : p.validity_type === 'monthly'
                                ? t('/ month')
                                : t('/ year')}
                    </span>
                </div>
                <div className="sn-reg-pts">
                    <b className="sn-num">{num(p.credits)}</b> {t('points')}
                </div>
                <div className="sn-reg-note">
                    {p.validity_type === 'custom'
                        ? `${t('Points reset after')} ${toLocaleDigits(p.validity_days || 30)} ${t('days')} - ${t('unused points do not carry over.')}`
                        : p.validity_type === 'monthly'
                            ? t('Points reset every 30 days - unused points do not carry over.')
                            : t('A wallet: points carry for the full 12 months.')}
                </div>
                <div className="sn-reg-total">
                    {t('Total payable:')} <b className="sn-num">{tk(price + fee)}</b>
                    {fee > 0 && (
                        <>
                            <br />
                            ({t('pack')} {tk(price)} + {t('one-time onboarding fee')} {tk(fee)})
                        </>
                    )}
                </div>
                <span className="sn-reg-pick-btn">{selected ? t('Selected') : t('Select')}</span>
            </div>
        );
    };

    return (
        <GuestLayout wide={step === 1 && !closedEdge}>
            <Head title={t('Create an account')} />
            <h1 className="sn-auth-title">{t('Create an account')}</h1>
            <p className="sn-auth-sub">{t('Start running your shop from one dashboard')}</p>

            {closedEdge ? (
                <div className={`sn-auth-banner is-${closedEdge.tone}`} role="alert">
                    <AlertTriangle size={18} className="sn-auth-banner-ic" aria-hidden="true" style={{ flexShrink: 0, marginTop: 2 }} />
                    <div>
                        <div className="sn-auth-banner-title">{t(closedEdge.title)}</div>
                        <div>{t(closedEdge.body)}</div>
                        {closedEdge.actionHref && (
                            <div className="sn-auth-banner-actions">
                                <Link href={closedEdge.actionHref} className="sn-auth-link">{t(closedEdge.actionLabel)}</Link>
                            </div>
                        )}
                    </div>
                </div>
            ) : (
                <>
                    <Stepper current={step} />
                    {step === 1 && (
                        <div className="fin-ui">
                            {/* Desktop/Laptop top Continue action + Monthly/Yearly filter (Notes 6 & 7) */}
                            <div className="mb-4 flex flex-wrap items-center justify-between gap-3">
                                {hasBothCycles ? (
                                    <div className="inline-flex items-center gap-1 rounded-lg border border-border bg-muted/50 p-1">
                                        {[
                                            { id: 'all', label: t('All Packs') },
                                            { id: 'monthly', label: t('Monthly') },
                                            { id: 'yearly', label: t('Yearly wallet') },
                                        ].map((tab) => (
                                            <button
                                                key={tab.id}
                                                type="button"
                                                onClick={() => setCycleFilter(tab.id)}
                                                className={`rounded-md px-3 py-1.5 text-xs font-semibold transition-colors ${
                                                    cycleFilter === tab.id
                                                        ? 'bg-primary text-primary-foreground shadow-sm'
                                                        : 'text-muted-foreground hover:text-foreground'
                                                }`}
                                            >
                                                {tab.label}
                                            </button>
                                        ))}
                                    </div>
                                ) : <div />}
                                <button
                                    type="button"
                                    className="sn-auth-submit hidden sm:inline-flex !w-auto !mt-0 px-5"
                                    disabled={!data.pack_id}
                                    onClick={() => setStep(2)}
                                >
                                    {t('Continue')}
                                </button>
                            </div>

                            <div className="space-y-5" role="radiogroup" aria-label={t('Choose a pack')}>
                                {(cycleFilter === 'all' || cycleFilter === 'monthly') && monthlyPacks.length > 0 && (
                                    <div>
                                        {hasBothCycles && (
                                            <div className="mb-2.5 flex items-center gap-2">
                                                <span className="rounded-md bg-primary/10 px-2.5 py-0.5 text-xs font-bold text-primary">
                                                    {t('Monthly Packs')}
                                                </span>
                                                <span className="h-px flex-1 bg-border" />
                                            </div>
                                        )}
                                        <div className="sn-reg-grid">
                                            {monthlyPacks.map(renderPackCard)}
                                        </div>
                                    </div>
                                )}

                                {(cycleFilter === 'all' || cycleFilter === 'yearly') && yearlyPacks.length > 0 && (
                                    <div>
                                        {hasBothCycles && (
                                            <div className="mb-2.5 flex items-center gap-2">
                                                <span className="rounded-md bg-emerald-500/10 px-2.5 py-0.5 text-xs font-bold text-emerald-700">
                                                    {t('Yearly wallet')}
                                                </span>
                                                <span className="h-px flex-1 bg-border" />
                                            </div>
                                        )}
                                        <div className="sn-reg-grid">
                                            {yearlyPacks.map(renderPackCard)}
                                        </div>
                                    </div>
                                )}
                            </div>

                            {errors.pack_id && <div className="sn-auth-err text-red-600">{errors.pack_id}</div>}

                            <div className="sn-manual-pay">
                                <div className="sn-manual-pay-title">
                                    <Wallet size={15} aria-hidden="true" style={{ color: 'var(--sn-acc)' }} />
                                    <span>{t('How manual payment works')}</span>
                                </div>
                                {paymentInstructions ? (
                                    <div style={{ color: 'var(--mut)' }}>{paymentInstructions}</div>
                                ) : (
                                    <ol>
                                        <li>{t('No card required. Pick your pack and fill in your shop details.')}</li>
                                        <li>{t('Send payment to the enabled account number and submit your TrxID.')}</li>
                                        <li>{t('Our team verifies your TrxID manually and activates your shop with your package points.')}</li>
                                    </ol>
                                )}
                            </div>

                            <div className="mt-4 sm:hidden">
                                <button
                                    type="button"
                                    className="sn-auth-submit"
                                    disabled={!data.pack_id}
                                    onClick={() => setStep(2)}
                                >
                                    {t('Continue')}
                                </button>
                            </div>
                        </div>
                    )}

                    {step === 2 && (
                        <div>
                            {chosen && (
                                <div className="sn-reg-summary">
                                    <div>
                                        <div style={{ fontSize: 11, letterSpacing: '0.06em', color: 'var(--sn-acc)', fontWeight: 800 }}>
                                            {t('YOUR CHOSEN PACK')}
                                        </div>
                                        <div style={{ fontSize: 15, fontWeight: 800, marginTop: 2, color: 'var(--ink)' }}>
                                            {chosen.name} - {tk(Number(chosen.price_bdt ?? chosen.price ?? 0))}
                                        </div>
                                        <div style={{ fontSize: 12.5, color: 'var(--mut)', marginTop: 2 }}>
                                            {num(chosen.credits)} {t('points')} · {chosen.validity_type === 'custom' ? `${t('Custom')} - ${toLocaleDigits(chosen.validity_days || 30)} ${t('days')}` : chosen.validity_type === 'monthly' ? t('Monthly') : t('Yearly wallet')}
                                        </div>
                                        <div style={{ fontSize: 13, marginTop: 6, color: 'var(--ink)' }}>
                                            {t('Total to pay after signup:')} <b className="sn-num">{tk(Number(chosen.price_bdt ?? chosen.price ?? 0) + fee)}</b>
                                            {fee > 0 && (
                                                <span style={{ color: 'var(--mut)' }}>
                                                    {' '}({t('pack')} {tk(Number(chosen.price_bdt ?? chosen.price ?? 0))} + {t('one-time onboarding fee')} {tk(fee)})
                                                </span>
                                            )}
                                        </div>
                                    </div>
                                    <button type="button" className="sn-auth-link" onClick={() => setStep(1)}>
                                        {t('Change pack')}
                                    </button>
                                </div>
                            )}

                            {errors.pack_id && <div className="sn-auth-err" style={{ marginBottom: 12 }}>{errors.pack_id}</div>}

                            <form onSubmit={submit}>
                                <div className="sn-auth-2col">
                                    <div className="sn-auth-field">
                                        <label className="sn-auth-lbl" htmlFor="name">{t('Name')}</label>
                                        <input id="name" type="text" name="name" value={data.name} className="sn-auth-inp" autoComplete="name" autoFocus onChange={(e) => setData('name', e.target.value)} required />
                                        {errors.name && <div className="sn-auth-err">{errors.name}</div>}
                                    </div>
                                    <div className="sn-auth-field">
                                        <label className="sn-auth-lbl" htmlFor="shop_name">{t('Shop name')}</label>
                                        <input id="shop_name" type="text" name="shop_name" value={data.shop_name} className="sn-auth-inp" autoComplete="organization" onChange={(e) => setData('shop_name', e.target.value)} required />
                                        {errors.shop_name && <div className="sn-auth-err">{errors.shop_name}</div>}
                                    </div>
                                </div>

                                <div className="sn-auth-field">
                                    <label className="sn-auth-lbl" htmlFor="email">{t('Email')}</label>
                                    <input id="email" type="email" name="email" value={data.email} className="sn-auth-inp" autoComplete="username" onChange={(e) => setData('email', e.target.value)} required />
                                    {errors.email && <div className="sn-auth-err">{errors.email}</div>}
                                </div>

                                <div className="sn-auth-field">
                                    <label className="sn-auth-lbl" htmlFor="mobile">{t('Mobile number')}{mobileRequired ? ' *' : ''}</label>
                                    <input id="mobile" type="tel" name="mobile" value={data.mobile} className="sn-auth-inp" autoComplete="tel" inputMode="tel" placeholder="01XXXXXXXXX" onChange={(e) => setData('mobile', e.target.value)} required={mobileRequired} />
                                    {verifyEnabled && (
                                        <div style={{ fontSize: 12, color: 'var(--mut)', marginTop: 4 }}>
                                            {t('After signup we send a short code to check it is really you.')}
                                        </div>
                                    )}
                                    {errors.mobile && <div className="sn-auth-err">{errors.mobile}</div>}
                                </div>

                                <div className="sn-auth-2col">
                                    <div className="sn-auth-field">
                                        <label className="sn-auth-lbl" htmlFor="password">{t('Password')}</label>
                                        <PasswordInput id="password" name="password" value={data.password} className={`sn-auth-inp${errors.password ? ' !border-red-500' : ''}`} autoComplete="new-password" onChange={(e) => setData('password', e.target.value)} required />
                                        {errors.password && <div className="sn-auth-err !text-red-600">{errors.password}</div>}
                                    </div>
                                    <div className="sn-auth-field">
                                        <label className="sn-auth-lbl" htmlFor="password_confirmation">{t('Confirm password')}</label>
                                        <PasswordInput id="password_confirmation" name="password_confirmation" value={data.password_confirmation} className={`sn-auth-inp${errors.password_confirmation ? ' !border-red-500' : ''}`} autoComplete="new-password" onChange={(e) => setData('password_confirmation', e.target.value)} required />
                                        {errors.password_confirmation && <div className="sn-auth-err !text-red-600">{errors.password_confirmation}</div>}
                                    </div>
                                </div>

                                {enabledPayments.length > 0 && (
                                    <div className="fin-ui rounded-xl border border-border bg-muted/30 p-3.5 mb-4 space-y-3">
                                        <div className="text-xs font-bold uppercase tracking-wide text-primary">
                                            {t('Payment details')}
                                        </div>
                                        <div className="flex flex-wrap gap-2">
                                            {enabledPayments.map((m) => {
                                                const active = selectedPayment?.method === m.method;
                                                return (
                                                    <button
                                                        key={m.method}
                                                        type="button"
                                                        onClick={() => setData('payment_method', m.label)}
                                                        className={`inline-flex items-center gap-1.5 rounded-lg border px-3 py-1.5 text-xs font-bold transition-colors ${
                                                            active
                                                                ? 'border-primary bg-primary text-primary-foreground'
                                                                : 'border-border bg-card text-foreground'
                                                        }`}
                                                    >
                                                        <Smartphone size={13} aria-hidden="true" />
                                                        <span>{m.label}</span>
                                                    </button>
                                                );
                                            })}
                                        </div>

                                        {selectedPayment && (
                                            <div className="flex items-center justify-between gap-2 rounded-lg border border-border bg-card px-3 py-2">
                                                <div>
                                                    <div className="text-[11px] text-muted-foreground">{selectedPayment.label}</div>
                                                    <code className="text-sm font-mono font-bold text-primary">{selectedPayment.number}</code>
                                                </div>
                                                <button
                                                    type="button"
                                                    onClick={() => copyNum(selectedPayment.number)}
                                                    className="inline-flex items-center gap-1 rounded-md border border-border px-2.5 py-1 text-xs font-semibold"
                                                >
                                                    {copiedNum ? <Check size={13} /> : <Copy size={13} />}
                                                    <span>{copiedNum ? t('Copied') : t('Copy')}</span>
                                                </button>
                                            </div>
                                        )}

                                        <div className="sn-auth-2col">
                                            <div className="sn-auth-field !mb-0">
                                                <label className="sn-auth-lbl" htmlFor="sender_number">{t('Sender number')} *</label>
                                                <input
                                                    id="sender_number"
                                                    type="tel"
                                                    name="sender_number"
                                                    inputMode="numeric"
                                                    placeholder="01XXXXXXXXX"
                                                    value={data.sender_number}
                                                    className={`sn-auth-inp${errors.sender_number ? ' !border-red-500' : ''}`}
                                                    onChange={(e) => setData('sender_number', e.target.value)}
                                                    required
                                                />
                                                {errors.sender_number && <div className="sn-auth-err !text-red-600">{errors.sender_number}</div>}
                                            </div>
                                            <div className="sn-auth-field !mb-0">
                                                <label className="sn-auth-lbl" htmlFor="trx_id">{t('Transaction ID (TrxID)')} *</label>
                                                <input
                                                    id="trx_id"
                                                    type="text"
                                                    name="trx_id"
                                                    placeholder="e.g. BK8X94M2Q1"
                                                    value={data.trx_id}
                                                    className={`sn-auth-inp${errors.trx_id ? ' !border-red-500' : ''}`}
                                                    onChange={(e) => setData('trx_id', e.target.value.toUpperCase())}
                                                    required
                                                />
                                                {errors.trx_id && <div className="sn-auth-err !text-red-600">{errors.trx_id}</div>}
                                            </div>
                                        </div>
                                    </div>
                                )}

                                <div className="sn-auth-banner is-info" style={{ marginTop: 4 }}>
                                    <Clock size={16} className="sn-auth-banner-ic" aria-hidden="true" style={{ flexShrink: 0, marginTop: 2 }} />
                                    <div>
                                        {enabledPayments.length > 0
                                            ? t('Once you submit your TrxID, it is locked for manual admin verification. Your shop and points activate upon approval.')
                                            : t('After signup, your account waits for manual approval. Pay from Billing and submit your TrxID — no auto-renewal, no hidden card charges.')}
                                    </div>
                                </div>

                                <button
                                    type="submit"
                                    className="sn-auth-submit"
                                    disabled={
                                        processing
                                        || !data.pack_id
                                        || !data.name.trim()
                                        || !data.shop_name.trim()
                                        || !data.email.trim()
                                        || (mobileRequired && !data.mobile.trim())
                                        || !data.password
                                        || !data.password_confirmation
                                        || (enabledPayments.length > 0 && (!data.sender_number.trim() || !data.trx_id.trim()))
                                    }
                                >
                                    {t('Create an account')}
                                </button>
                            </form>
                        </div>
                    )}
                </>
            )}

            <p className="sn-auth-foot">
                {t('Already have an account?')}{' '}
                <Link href={route('login')} className="sn-auth-link">{t('Log in')}</Link>
            </p>
        </GuestLayout>
    );
}
