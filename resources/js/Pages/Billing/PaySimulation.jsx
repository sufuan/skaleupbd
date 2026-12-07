import { useState } from 'react';
import { Head, Link, router } from '@inertiajs/react';
import { t } from '@/lib/i18n';
import { tk } from '@/lib/money';

const num = (n) => Number(n || 0).toLocaleString('en-IN');
const PINK = '#E2136E';

/**
 * Production-style bKash merchant checkout SIMULATION (owner order
 * 2026-12-07). No real gateway is connected yet and no real money
 * moves: the walk (number → OTP → PIN) mirrors the real bKash flow,
 * and finishing submits the claim to the admin approval queue with a
 * generated TrxID, exactly like the manual payment form.
 */
export default function PaySimulation({ claim, shopName }) {
    const [step, setStep] = useState('number'); // number | otp | pin | processing
    const [wallet, setWallet] = useState('');
    const [otp, setOtp] = useState('');
    const [pin, setPin] = useState('');
    const [error, setError] = useState('');

    const stepNo = { number: 1, otp: 2, pin: 3, processing: 3 }[step];

    const nextFromNumber = () => {
        if (!/^01[3-9]\d{8}$/.test(wallet.trim())) {
            setError(t('Enter a valid bKash account number (01XXXXXXXXX).'));
            return;
        }
        setError('');
        setStep('otp');
    };

    const nextFromOtp = () => {
        if (!/^\d{6}$/.test(otp.trim())) {
            setError(t('Enter the 6-digit verification code.'));
            return;
        }
        setError('');
        setStep('pin');
    };

    const confirm = () => {
        if (!/^\d{4,5}$/.test(pin.trim())) {
            setError(t('Enter your bKash PIN (4 or 5 digits).'));
            return;
        }
        setError('');
        setStep('processing');
        setTimeout(() => {
            router.post(`/billing/pay/${claim.id}/complete`, { wallet_number: wallet.trim() });
        }, 1400);
    };

    const inp = { width: '100%', height: 48, borderRadius: 10, border: '1px solid #D9CDE4', fontSize: 17, padding: '0 14px', boxSizing: 'border-box', fontFamily: 'inherit', letterSpacing: 1 };
    const bigBtn = { width: '100%', marginTop: 16, background: PINK, color: '#fff', border: 'none', borderRadius: 10, padding: '14px 0', fontSize: 16.5, fontWeight: 700, cursor: 'pointer', fontFamily: 'inherit' };

    return (
        <div style={{ minHeight: '100vh', background: '#F4F1F7', display: 'flex', alignItems: 'flex-start', justifyContent: 'center', padding: '28px 14px', fontFamily: 'inherit' }}>
            <Head title={`${t('bKash Payment')} - Scalenow Bd`} />
            <div style={{ width: '100%', maxWidth: 430 }}>
                <div style={{ background: '#FFF6E0', border: '1px solid #F0D48A', color: '#7A5200', borderRadius: 10, padding: '9px 12px', fontSize: 13, fontWeight: 600, textAlign: 'center', marginBottom: 12 }}>
                    {t('TEST MODE - this is a payment simulation. No real money will move.')}
                </div>
                <div style={{ background: '#fff', borderRadius: 16, overflow: 'hidden', boxShadow: '0 10px 34px rgba(65,21,80,0.14)' }}>
                    <div style={{ background: PINK, color: '#fff', padding: '18px 20px' }}>
                        <div style={{ fontSize: 21, fontWeight: 800, letterSpacing: 0.3 }}>bKash <span style={{ fontWeight: 500, fontSize: 15 }}>{t('Payment')}</span></div>
                        <div style={{ fontSize: 13, opacity: 0.92, marginTop: 2 }}>{t('Merchant:')} <b>Scalenow Bd</b>{shopName ? <> · {t('Shop:')} {shopName}</> : null}</div>
                    </div>
                    <div style={{ padding: '18px 20px 22px' }}>
                        <div style={{ display: 'grid', gap: 5, fontSize: 14, borderBottom: '1px dashed #E7DEF0', paddingBottom: 12, marginBottom: 14 }}>
                            <div style={{ display: 'flex', justifyContent: 'space-between', gap: 16 }}><span>{claim.pack_name} ({num(claim.pack_credits)} {t('points')})</span><b>{tk(claim.amount_bdt)}</b></div>
                            {Number(claim.onboarding_fee_bdt) > 0 && (
                                <div style={{ display: 'flex', justifyContent: 'space-between', gap: 16 }}><span>{t('Onboarding fee (one-time)')}</span><b>{tk(claim.onboarding_fee_bdt)}</b></div>
                            )}
                            <div style={{ display: 'flex', justifyContent: 'space-between', gap: 16, fontSize: 16 }}><span style={{ fontWeight: 800 }}>{t('Total')}</span><b>{tk(claim.total_bdt)}</b></div>
                        </div>

                        <div style={{ fontSize: 12.5, color: '#5D5266', fontWeight: 700, letterSpacing: 0.4, marginBottom: 10 }}>
                            {t('STEP')} {stepNo} {t('OF')} 3 — {step === 'number' ? t('YOUR BKASH NUMBER') : step === 'otp' ? t('VERIFICATION CODE') : t('CONFIRM WITH PIN')}
                        </div>

                        {step === 'number' && (
                            <>
                                <label style={{ display: 'block', fontSize: 13.5, fontWeight: 600, marginBottom: 6 }}>{t('Your bKash account number')}</label>
                                <input style={inp} value={wallet} onChange={(e) => setWallet(e.target.value)} placeholder="01XXXXXXXXX" inputMode="numeric" autoFocus />
                                <div style={{ fontSize: 12.5, color: '#5D5266', marginTop: 8 }}>{t('By continuing, you agree to pay')} <b>{tk(claim.total_bdt)}</b> {t('from this bKash account.')}</div>
                                <button style={bigBtn} onClick={nextFromNumber}>{t('Proceed')}</button>
                            </>
                        )}

                        {step === 'otp' && (
                            <>
                                <label style={{ display: 'block', fontSize: 13.5, fontWeight: 600, marginBottom: 6 }}>{t('Verification code sent to')} {wallet}</label>
                                <input style={{ ...inp, textAlign: 'center', fontSize: 20, letterSpacing: 6 }} value={otp} onChange={(e) => setOtp(e.target.value.replace(/\D/g, '').slice(0, 6))} placeholder="------" inputMode="numeric" autoFocus />
                                <div style={{ fontSize: 12.5, color: '#5D5266', marginTop: 8 }}>{t('Simulation: enter any 6 digits.')}</div>
                                <button style={bigBtn} onClick={nextFromOtp}>{t('Verify')}</button>
                            </>
                        )}

                        {step === 'pin' && (
                            <>
                                <label style={{ display: 'block', fontSize: 13.5, fontWeight: 600, marginBottom: 6 }}>{t('Your bKash PIN')}</label>
                                <input style={{ ...inp, textAlign: 'center', fontSize: 20, letterSpacing: 6 }} type="password" value={pin} onChange={(e) => setPin(e.target.value.replace(/\D/g, '').slice(0, 5))} placeholder="•••••" inputMode="numeric" autoFocus />
                                <div style={{ fontSize: 12.5, color: '#5D5266', marginTop: 8 }}>{t('Simulation: enter any 4 or 5 digits.')}</div>
                                <button style={bigBtn} onClick={confirm}>{t('Confirm Payment')} · {tk(claim.total_bdt)}</button>
                            </>
                        )}

                        {step === 'processing' && (
                            <div style={{ textAlign: 'center', padding: '22px 0 8px' }}>
                                <div style={{ fontSize: 17, fontWeight: 700 }}>{t('Processing payment...')}</div>
                                <div style={{ fontSize: 13, color: '#5D5266', marginTop: 6 }}>{t('Do not close this page.')}</div>
                            </div>
                        )}

                        {error && <div style={{ color: '#B91C1C', fontSize: 13, marginTop: 10, fontWeight: 600 }}>{error}</div>}

                        <div style={{ textAlign: 'center', marginTop: 18 }}>
                            <Link href="/billing" style={{ fontSize: 13.5, color: '#5D5266', fontWeight: 600 }}>{t('Cancel and return to Scalenow Bd')}</Link>
                        </div>
                    </div>
                </div>
                <div style={{ textAlign: 'center', fontSize: 12, color: '#8A7D96', marginTop: 12 }}>{t('Secured by Scalenow Bd checkout simulation')}</div>
            </div>
        </div>
    );
}
