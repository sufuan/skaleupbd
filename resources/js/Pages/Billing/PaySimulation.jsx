import { useState } from 'react';
import { Head, Link, router } from '@inertiajs/react';
import { ArrowLeft, CheckCircle2, FlaskConical, KeyRound, Loader2, ShieldCheck, Smartphone } from 'lucide-react';
import { t } from '@/lib/i18n';
import { tk } from '@/lib/money';
import { normalizeBdMobile, validatePaySimStep } from '@/lib/step11Modules';

const num = (n) => Number(n || 0).toLocaleString('en-IN');

/**
 * Production-style bKash merchant checkout SIMULATION.
 * No real payment gateway is connected and no real money moves:
 * completing the 3-step walk submits the claim to the admin approval
 * queue via POST /billing/pay/{claim}/complete with { wallet_number }.
 */
export default function PaySimulation({ claim = {}, shopName = '' }) {
    const [step, setStep] = useState('number'); // number | otp | pin | processing
    const [wallet, setWallet] = useState('');
    const [otp, setOtp] = useState('');
    const [pin, setPin] = useState('');
    const [error, setError] = useState('');

    const stepNo = { number: 1, otp: 2, pin: 3, processing: 3 }[step];

    const nextFromNumber = (e) => {
        if (e) e.preventDefault();
        const check = validatePaySimStep('number', wallet);
        if (!check.ok) {
            setError(t(check.error));
            return;
        }
        setError('');
        setStep('otp');
    };

    const nextFromOtp = (e) => {
        if (e) e.preventDefault();
        const check = validatePaySimStep('otp', otp);
        if (!check.ok) {
            setError(t(check.error));
            return;
        }
        setError('');
        setStep('pin');
    };

    const confirm = (e) => {
        if (e) e.preventDefault();
        const check = validatePaySimStep('pin', pin);
        if (!check.ok) {
            setError(t(check.error));
            return;
        }
        setError('');
        setStep('processing');
        setTimeout(() => {
            router.post(`/billing/pay/${claim.id}/complete`, {
                wallet_number: normalizeBdMobile(wallet),
            });
        }, 1200);
    };

    return (
        <div className="psim-shell">
            <Head title={`${t('bKash Payment')} - Scalenow Bd`} />

            <div className="psim-wrap">
                <div className="psim-test-banner" role="status">
                    <FlaskConical size={16} />
                    <span>{t('TEST MODE — this is a payment simulation. No real money will move.')}</span>
                </div>

                <div className="psim-card">
                    <div className="psim-header">
                        <div className="psim-brand-row">
                            <div className="psim-brand">
                                bKash <span>{t('Payment')}</span>
                            </div>
                            <span className="psim-step-badge">
                                {t('Step')} {stepNo}/3
                            </span>
                        </div>
                        <div className="psim-merchant">
                            {t('Merchant')}: <b>Scalenow Bd</b>
                            {shopName ? (
                                <>
                                    {' '}
                                    · {t('Shop')}: <b>{shopName}</b>
                                </>
                            ) : null}
                        </div>
                    </div>

                    <div className="psim-body">
                        <div className="psim-summary">
                            <div className="psim-summary-row">
                                <span>
                                    {claim.pack_name} ({num(claim.pack_credits)} {t('points')})
                                </span>
                                <b>{tk(claim.amount_bdt)}</b>
                            </div>
                            {Number(claim.onboarding_fee_bdt) > 0 && (
                                <div className="psim-summary-row">
                                    <span>{t('Onboarding fee (one-time)')}</span>
                                    <b>{tk(claim.onboarding_fee_bdt)}</b>
                                </div>
                            )}
                            <div className="psim-summary-row psim-summary-total">
                                <span>{t('Total')}</span>
                                <b>{tk(claim.total_bdt)}</b>
                            </div>
                        </div>

                        <div className="psim-stepper" aria-hidden="true">
                            {[1, 2, 3].map((n) => (
                                <div
                                    key={n}
                                    className={`psim-step-dot ${stepNo > n ? 'done' : stepNo === n ? 'active' : ''}`}
                                >
                                    {stepNo > n ? <CheckCircle2 size={14} /> : n}
                                </div>
                            ))}
                        </div>

                        {step === 'number' && (
                            <form onSubmit={nextFromNumber} className="psim-form">
                                <label htmlFor="psim-wallet" className="psim-lbl">
                                    <Smartphone size={15} />
                                    <span>{t('Your bKash account number')}</span>
                                </label>
                                <input
                                    id="psim-wallet"
                                    className="psim-input"
                                    value={wallet}
                                    onChange={(e) => {
                                        setWallet(e.target.value);
                                        setError('');
                                    }}
                                    placeholder="01XXXXXXXXX"
                                    inputMode="numeric"
                                    autoFocus
                                />
                                <p className="psim-hint">
                                    {t('By continuing, you agree to submit a test payment of')}{' '}
                                    <b>{tk(claim.total_bdt)}</b> {t('for admin review.')}
                                </p>
                                <button type="submit" className="psim-btn">
                                    {t('Proceed')}
                                </button>
                            </form>
                        )}

                        {step === 'otp' && (
                            <form onSubmit={nextFromOtp} className="psim-form">
                                <label htmlFor="psim-otp" className="psim-lbl">
                                    <ShieldCheck size={15} />
                                    <span>
                                        {t('Verification code sent to')} {normalizeBdMobile(wallet)}
                                    </span>
                                </label>
                                <input
                                    id="psim-otp"
                                    className="psim-input psim-input-code"
                                    value={otp}
                                    onChange={(e) => {
                                        setOtp(e.target.value.replace(/\D/g, '').slice(0, 6));
                                        setError('');
                                    }}
                                    placeholder="------"
                                    inputMode="numeric"
                                    autoFocus
                                />
                                <p className="psim-hint">{t('Simulation: enter any 6 digits.')}</p>
                                <div className="psim-btn-row">
                                    <button
                                        type="button"
                                        className="psim-btn-sec"
                                        onClick={() => {
                                            setError('');
                                            setStep('number');
                                        }}
                                    >
                                        <ArrowLeft size={15} />
                                        <span>{t('Back')}</span>
                                    </button>
                                    <button type="submit" className="psim-btn">
                                        {t('Verify')}
                                    </button>
                                </div>
                            </form>
                        )}

                        {step === 'pin' && (
                            <form onSubmit={confirm} className="psim-form">
                                <label htmlFor="psim-pin" className="psim-lbl">
                                    <KeyRound size={15} />
                                    <span>{t('Your bKash PIN')}</span>
                                </label>
                                <input
                                    id="psim-pin"
                                    className="psim-input psim-input-code"
                                    type="password"
                                    value={pin}
                                    onChange={(e) => {
                                        setPin(e.target.value.replace(/\D/g, '').slice(0, 5));
                                        setError('');
                                    }}
                                    placeholder="•••••"
                                    inputMode="numeric"
                                    autoFocus
                                />
                                <p className="psim-hint">{t('Simulation: enter any 4 or 5 digits.')}</p>
                                <div className="psim-btn-row">
                                    <button
                                        type="button"
                                        className="psim-btn-sec"
                                        onClick={() => {
                                            setError('');
                                            setStep('otp');
                                        }}
                                    >
                                        <ArrowLeft size={15} />
                                        <span>{t('Back')}</span>
                                    </button>
                                    <button type="submit" className="psim-btn">
                                        {t('Confirm Payment')} · {tk(claim.total_bdt)}
                                    </button>
                                </div>
                            </form>
                        )}

                        {step === 'processing' && (
                            <div className="psim-processing">
                                <Loader2 size={32} className="psim-spin" />
                                <h4>{t('Processing payment...')}</h4>
                                <p>{t('Do not close this page.')}</p>
                            </div>
                        )}

                        {error && (
                            <div className="psim-error" role="alert">
                                {error}
                            </div>
                        )}

                        <div className="psim-cancel-wrap">
                            <Link href="/billing" className="psim-cancel-link">
                                <ArrowLeft size={14} />
                                <span>{t('Cancel and return to Scalenow Bd')}</span>
                            </Link>
                        </div>
                    </div>
                </div>

                <div className="psim-footnote">{t('Secured by Scalenow Bd checkout simulation')}</div>
            </div>
        </div>
    );
}
