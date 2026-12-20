import { useState } from 'react';
import { Head, Link, useForm, usePage } from '@inertiajs/react';
import { AlertTriangle, Check, Clock, Wallet } from 'lucide-react';
import GuestLayout from '@/Layouts/GuestLayout';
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
}) {
    const mobileRequired = verifyEnabled && verifyChannel !== 'email';
    const pageErrors = usePage().props.errors || {};
    const { data, setData, post, processing, errors, reset } = useForm({
        name: '',
        shop_name: '',
        email: '',
        mobile: '',
        password: '',
        password_confirmation: '',
        pack_id: pack?.id || '',
    });

    const [step, setStep] = useState(() => (pack || Object.keys(pageErrors).length > 0 ? 2 : 1));
    const num = (n) => toLocaleDigits(Number(n || 0).toLocaleString('en-IN'));
    const fee = Number(onboardingFee || 0);
    const noPacks = packs.length === 0;
    const closedEdge = resolveAuthEdgeState({
        maintenance,
        registrationOpen: !noPacks && registrationOpen !== false,
    });
    const chosen = packs.find((p) => Number(p.id) === Number(data.pack_id)) || pack || null;

    const submit = (e) => {
        e.preventDefault();
        post(route('register'), { onFinish: () => reset('password', 'password_confirmation') });
    };

    const pickPack = (p) => setData('pack_id', p.id);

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
                        <div>
                            <div className="sn-reg-grid" role="radiogroup" aria-label={t('Choose a pack')}>
                                {packs.map((p) => {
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
                                                {t('Total to pay after signup:')} <b className="sn-num">{tk(price + fee)}</b>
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
                                })}
                            </div>

                            {errors.pack_id && <div className="sn-auth-err">{errors.pack_id}</div>}

                            <div className="sn-manual-pay">
                                <div className="sn-manual-pay-title">
                                    <Wallet size={15} aria-hidden="true" style={{ color: 'var(--sn-acc)' }} />
                                    <span>{t('How manual payment works')}</span>
                                </div>
                                {paymentInstructions ? (
                                    <div style={{ color: 'var(--mut)' }}>{paymentInstructions}</div>
                                ) : (
                                    <ol>
                                        <li>{t('No card required now. Create your account first.')}</li>
                                        <li>{t('Send payment via bKash, Nagad, or Bank transfer from the Billing page and submit your TrxID.')}</li>
                                        <li>{t('Our team verifies your TrxID manually and activates your shop with your package points.')}</li>
                                    </ol>
                                )}
                            </div>

                            <div style={{ marginTop: 18 }}>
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
                                        <input id="password" type="password" name="password" value={data.password} className="sn-auth-inp" autoComplete="new-password" onChange={(e) => setData('password', e.target.value)} required />
                                        {errors.password && <div className="sn-auth-err">{errors.password}</div>}
                                    </div>
                                    <div className="sn-auth-field">
                                        <label className="sn-auth-lbl" htmlFor="password_confirmation">{t('Confirm password')}</label>
                                        <input id="password_confirmation" type="password" name="password_confirmation" value={data.password_confirmation} className="sn-auth-inp" autoComplete="new-password" onChange={(e) => setData('password_confirmation', e.target.value)} required />
                                        {errors.password_confirmation && <div className="sn-auth-err">{errors.password_confirmation}</div>}
                                    </div>
                                </div>

                                <div className="sn-auth-banner is-info" style={{ marginTop: 4 }}>
                                    <Clock size={16} className="sn-auth-banner-ic" aria-hidden="true" style={{ flexShrink: 0, marginTop: 2 }} />
                                    <div>
                                        {t('After signup, your account waits for manual approval. Pay from Billing via bKash/Nagad and submit your TrxID — no auto-renewal, no hidden card charges.')}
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
