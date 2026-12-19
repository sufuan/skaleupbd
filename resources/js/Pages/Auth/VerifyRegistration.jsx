import OtpBoxes from '@/Components/Auth/OtpBoxes';
import GuestLayout from '@/Layouts/GuestLayout';
import { t } from '@/lib/i18n';
import { Head, router, useForm, usePage } from '@inertiajs/react';
import { AlertCircle, CheckCircle2, MailCheck, RefreshCw, ShieldCheck } from 'lucide-react';
import { useEffect, useState } from 'react';

export default function VerifyRegistration({ shopName = '', channels = 'email', maskedEmail = '', maskedPhone = '', cooldown = 0 }) {
    const { flash } = usePage().props;
    const { data, setData, post, processing, errors } = useForm({ code: '' });
    const [wait, setWait] = useState(cooldown || 0);
    const [resending, setResending] = useState(false);

    useEffect(() => { setWait(cooldown || 0); }, [cooldown]);
    useEffect(() => {
        if (wait <= 0) return undefined;
        const id = setInterval(() => setWait((w) => Math.max(0, w - 1)), 1000);
        return () => clearInterval(id);
    }, [wait > 0]);

    const submit = (e) => {
        e.preventDefault();
        post(route('registration.verify.store'));
    };

    const resend = () => {
        setResending(true);
        router.post(route('registration.verify.resend'), {}, {
            preserveScroll: true,
            onFinish: () => setResending(false),
        });
    };

    const sentTo = channels === 'both'
        ? t('We sent a 6-digit code to your email :email and your mobile :phone.', { email: maskedEmail, phone: maskedPhone })
        : channels === 'sms'
            ? t('We sent a 6-digit code to your mobile :phone.', { phone: maskedPhone })
            : t('We sent a 6-digit code to your email :email.', { email: maskedEmail });

    return (
        <GuestLayout>
            <Head title={t('Enter your code')} />
            <h1 className="sn-auth-title">{t('Enter your code')}</h1>
            <p className="sn-auth-sub">
                {shopName
                    ? t('One last step for :shop - check that the shop is really yours.', { shop: shopName })
                    : t('One last step - check that the account is really yours.')}
            </p>

            <div className="sn-auth-banner is-info">
                <MailCheck size={17} className="sn-auth-banner-ic" style={{ flexShrink: 0, marginTop: 2 }} />
                <div>{sentTo}</div>
            </div>

            {flash?.success && (
                <div className="sn-auth-banner is-ok" role="status">
                    <CheckCircle2 size={17} className="sn-auth-banner-ic" style={{ flexShrink: 0, marginTop: 2 }} />
                    <div>{flash.success}</div>
                </div>
            )}
            {flash?.error && (
                <div className="sn-auth-banner is-bad" role="alert">
                    <AlertCircle size={17} className="sn-auth-banner-ic" style={{ flexShrink: 0, marginTop: 2 }} />
                    <div>{flash.error}</div>
                </div>
            )}

            <form onSubmit={submit}>
                <div className="sn-auth-field">
                    <label className="sn-auth-lbl" htmlFor="code">{t('Code from the message')}</label>
                    <OtpBoxes
                        idPrefix="code"
                        value={data.code}
                        onChange={(val) => setData('code', val)}
                        length={6}
                    />
                    {errors.code && <div className="sn-auth-err">{errors.code}</div>}
                </div>

                <button
                    type="submit"
                    className="sn-auth-submit"
                    disabled={processing || data.code.length !== 6}
                >
                    <ShieldCheck size={17} />
                    <span>{processing ? t('Verifying...') : t('Verify and continue')}</span>
                </button>
            </form>

            <div style={{ textAlign: 'center', marginTop: 18 }}>
                {wait > 0 ? (
                    <span className="sm mut">
                        {t('You can ask for a new code in :count seconds.', { count: wait })}
                    </span>
                ) : (
                    <button
                        type="button"
                        className="sn-auth-link"
                        style={{ display: 'inline-flex', alignItems: 'center', gap: 6, minHeight: 40, padding: '6px 12px' }}
                        onClick={resend}
                        disabled={resending}
                    >
                        <RefreshCw size={14} />
                        <span>{resending ? t('Sending...') : t('Send a new code')}</span>
                    </button>
                )}
            </div>

            <p className="sn-auth-foot" style={{ marginTop: 8 }}>
                {t('The code works for 10 minutes. Never share it with anyone.')}
            </p>
            <p className="sn-auth-foot" style={{ marginTop: 12 }}>
                <button
                    type="button"
                    className="sn-auth-link"
                    onClick={() => router.post(route('logout'))}
                >
                    {t('Log out')}
                </button>
            </p>
        </GuestLayout>
    );
}
