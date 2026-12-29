import { useState } from 'react';
import { Head, Link, router } from '@inertiajs/react';
import { ArrowLeft, CheckCircle2, Eye, EyeOff, FlaskConical, KeyRound, Loader2, ShieldCheck, Smartphone } from 'lucide-react';
import '@/../css/finance-ui.css';
import { Alert, AlertDescription } from '@/Components/shadcn/alert';
import { Button } from '@/Components/shadcn/button';
import { Card, CardContent, CardFooter, CardHeader } from '@/Components/shadcn/card';
import { Input } from '@/Components/shadcn/input';
import { Label } from '@/Components/shadcn/label';
import { t } from '@/lib/i18n';
import { tk, toLocaleDigits } from '@/lib/money';
import { normalizeBdMobile, validatePaySimStep } from '@/lib/step11Modules';

const fmtNum = (n) => toLocaleDigits(Number(n || 0).toLocaleString('en-IN'));

/**
 * Production-style bKash merchant checkout simulation.
 * No real payment gateway is connected and no real money moves:
 * completing the 3-step walk submits the claim to the admin approval
 * queue via POST /billing/pay/{claim}/complete with { wallet_number }.
 */
export default function PaySimulation({ claim = {}, shopName = '' }) {
    const [step, setStep] = useState('number'); // number | otp | pin | processing
    const [wallet, setWallet] = useState('');
    const [otp, setOtp] = useState('');
    const [showPin, setShowPin] = useState(false);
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
        <div className="fin-ui min-h-screen bg-background text-foreground flex flex-col items-center justify-center px-4 py-8">
            <Head title={`${t('bKash Payment')} - Scalenow Bd`} />

            <div className="w-full max-w-md space-y-4">
                <Alert variant="warning">
                    <FlaskConical className="h-4 w-4 shrink-0 mt-0.5" />
                    <AlertDescription className="font-medium">
                        {t('TEST MODE: this is a payment simulation. No real money will move.')}
                    </AlertDescription>
                </Alert>

                <Card className="overflow-hidden border-border shadow-lg">
                    <CardHeader className="fin-hero-plum text-white p-5 space-y-2">
                        <div className="flex items-center justify-between gap-2">
                            <div className="text-lg font-extrabold tracking-tight">
                                bKash <span className="font-medium opacity-90">{t('Payment')}</span>
                            </div>
                            <span className="rounded-full bg-white/20 px-2.5 py-0.5 text-xs font-semibold tabular-nums">
                                {t('Step')} {toLocaleDigits(stepNo)}/{toLocaleDigits(3)}
                            </span>
                        </div>
                        <div className="text-xs text-white/85">
                            {t('Merchant')}: <b>Scalenow Bd</b>
                            {shopName ? (
                                <>
                                    {' '}
                                    | {t('Shop')}: <b>{shopName}</b>
                                </>
                            ) : null}
                        </div>
                    </CardHeader>

                    <CardContent className="p-5 space-y-5">
                        <div className="rounded-xl border border-border bg-muted/40 p-3.5 space-y-2 text-sm">
                            <div className="flex items-center justify-between gap-2">
                                <span className="text-muted-foreground">
                                    {claim.pack_name} ({fmtNum(claim.pack_credits)} {t('points')})
                                </span>
                                <span className="font-semibold tabular-nums">{tk(claim.amount_bdt)}</span>
                            </div>
                            {Number(claim.onboarding_fee_bdt) > 0 && (
                                <div className="flex items-center justify-between gap-2">
                                    <span className="text-muted-foreground">{t('Onboarding fee (one-time)')}</span>
                                    <span className="font-semibold tabular-nums">{tk(claim.onboarding_fee_bdt)}</span>
                                </div>
                            )}
                            <div className="flex items-center justify-between gap-2 border-t border-border pt-2 text-base font-bold">
                                <span>{t('Total')}</span>
                                <span className="tabular-nums text-primary">{tk(claim.total_bdt)}</span>
                            </div>
                        </div>

                        <div className="flex items-center justify-center gap-3" aria-hidden="true">
                            {[1, 2, 3].map((n) => (
                                <div
                                    key={n}
                                    className={`flex h-8 w-8 items-center justify-center rounded-full text-xs font-bold transition-colors ${
                                        stepNo > n
                                            ? 'bg-emerald-600 text-white'
                                            : stepNo === n
                                                ? 'bg-primary text-primary-foreground'
                                                : 'bg-muted text-muted-foreground'
                                    }`}
                                >
                                    {stepNo > n ? <CheckCircle2 className="h-4 w-4" /> : toLocaleDigits(n)}
                                </div>
                            ))}
                        </div>

                        {step === 'number' && (
                            <form onSubmit={nextFromNumber} className="space-y-4">
                                <div className="space-y-2">
                                    <Label htmlFor="psim-wallet" className="flex items-center gap-1.5">
                                        <Smartphone className="h-4 w-4 text-primary" />
                                        <span>{t('Your bKash account number')}</span>
                                    </Label>
                                    <Input
                                        id="psim-wallet"
                                        value={wallet}
                                        onChange={(e) => {
                                            setWallet(e.target.value);
                                            setError('');
                                        }}
                                        placeholder="01XXXXXXXXX"
                                        inputMode="numeric"
                                        autoFocus
                                    />
                                </div>
                                <p className="text-xs text-muted-foreground leading-relaxed">
                                    {t('By continuing, you agree to submit a test payment of')}{' '}
                                    <b className="text-foreground">{tk(claim.total_bdt)}</b> {t('for admin review.')}
                                </p>
                                <Button type="submit" className="w-full">
                                    {t('Proceed')}
                                </Button>
                            </form>
                        )}

                        {step === 'otp' && (
                            <form onSubmit={nextFromOtp} className="space-y-4">
                                <div className="space-y-2">
                                    <Label htmlFor="psim-otp" className="flex items-center gap-1.5">
                                        <ShieldCheck className="h-4 w-4 text-primary" />
                                        <span>
                                            {t('Verification code sent to')} {normalizeBdMobile(wallet)}
                                        </span>
                                    </Label>
                                    <Input
                                        id="psim-otp"
                                        className="text-center tracking-[0.35em] font-mono text-base"
                                        value={otp}
                                        onChange={(e) => {
                                            setOtp(e.target.value.replace(/\D/g, '').slice(0, 6));
                                            setError('');
                                        }}
                                        placeholder="------"
                                        inputMode="numeric"
                                        autoFocus
                                    />
                                </div>
                                <p className="text-xs text-muted-foreground">{t('Simulation: enter any 6 digits.')}</p>
                                <div className="grid grid-cols-2 gap-2.5">
                                    <Button
                                        type="button"
                                        variant="outline"
                                        onClick={() => {
                                            setError('');
                                            setStep('number');
                                        }}
                                    >
                                        <ArrowLeft className="h-4 w-4" />
                                        <span>{t('Back')}</span>
                                    </Button>
                                    <Button type="submit">{t('Verify')}</Button>
                                </div>
                            </form>
                        )}

                        {step === 'pin' && (
                            <form onSubmit={confirm} className="space-y-4">
                                <div className="space-y-2">
                                    <Label htmlFor="psim-pin" className="flex items-center gap-1.5">
                                        <KeyRound className="h-4 w-4 text-primary" />
                                        <span>{t('Your bKash PIN')}</span>
                                    </Label>
                                    <div className="relative">
                                        <Input
                                            id="psim-pin"
                                            className="text-center tracking-[0.35em] font-mono text-base pr-10"
                                            type={showPin ? 'text' : 'password'}
                                            value={pin}
                                            onChange={(e) => {
                                                setPin(e.target.value.replace(/\D/g, '').slice(0, 5));
                                                setError('');
                                            }}
                                            placeholder="*****"
                                            inputMode="numeric"
                                            autoFocus
                                        />
                                        <button
                                            type="button"
                                            onClick={() => setShowPin((v) => !v)}
                                            aria-label={showPin ? t('Hide password') : t('Show password')}
                                            className="absolute right-2.5 top-1/2 -translate-y-1/2 inline-flex h-7 w-7 items-center justify-center rounded text-slate-500 hover:text-slate-800"
                                        >
                                            {showPin ? <EyeOff size={16} aria-hidden="true" /> : <Eye size={16} aria-hidden="true" />}
                                        </button>
                                    </div>
                                </div>
                                <p className="text-xs text-muted-foreground">{t('Simulation: enter any 4 or 5 digits.')}</p>
                                <div className="grid grid-cols-2 gap-2.5">
                                    <Button
                                        type="button"
                                        variant="outline"
                                        onClick={() => {
                                            setError('');
                                            setStep('otp');
                                        }}
                                    >
                                        <ArrowLeft className="h-4 w-4" />
                                        <span>{t('Back')}</span>
                                    </Button>
                                    <Button type="submit">
                                        {t('Confirm Payment')} ({tk(claim.total_bdt)})
                                    </Button>
                                </div>
                            </form>
                        )}

                        {step === 'processing' && (
                            <div className="py-8 text-center space-y-2">
                                <Loader2 className="mx-auto h-8 w-8 animate-spin text-primary" />
                                <h4 className="font-semibold text-foreground">{t('Processing payment...')}</h4>
                                <p className="text-xs text-muted-foreground">{t('Do not close this page.')}</p>
                            </div>
                        )}

                        {error && (
                            <Alert variant="destructive">
                                <AlertDescription>{error}</AlertDescription>
                            </Alert>
                        )}
                    </CardContent>

                    <CardFooter className="border-t border-border bg-muted/20 px-5 py-3 justify-center">
                        <Link
                            href="/billing"
                            className="inline-flex items-center gap-1.5 text-xs font-medium text-muted-foreground hover:text-primary transition-colors"
                        >
                            <ArrowLeft className="h-3.5 w-3.5" />
                            <span>{t('Cancel and return to Scalenow Bd')}</span>
                        </Link>
                    </CardFooter>
                </Card>

                <p className="text-center text-xs text-muted-foreground">
                    {t('Secured by Scalenow Bd checkout simulation')}
                </p>
            </div>
        </div>
    );
}
