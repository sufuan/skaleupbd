import GuestLayout from '@/Layouts/GuestLayout';
import { t } from '@/lib/i18n';
import { Head, Link, useForm } from '@inertiajs/react';
import { CheckCircle2, Mail, MailCheck } from 'lucide-react';

export default function VerifyEmail({ status }) {
    const { post, processing } = useForm({});

    const submit = (e) => {
        e.preventDefault();
        post(route('verification.send'));
    };

    return (
        <GuestLayout>
            <Head title={t('Verify your email')} />
            <div style={{ display: 'inline-flex', alignItems: 'center', justifyContent: 'center', width: 46, height: 46, borderRadius: 12, background: 'var(--sn-acc-soft)', color: 'var(--sn-acc)', marginBottom: 14 }}>
                <MailCheck size={22} />
            </div>
            <h1 className="sn-auth-title">{t('Verify your email')}</h1>
            <p className="sn-auth-sub">
                {t('We sent a verification link to your email. Please click it to finish setting up your account.')}
            </p>

            {status === 'verification-link-sent' && (
                <div className="sn-auth-banner is-ok" role="status">
                    <CheckCircle2 size={17} className="sn-auth-banner-ic" style={{ flexShrink: 0, marginTop: 2 }} />
                    <div>{t('A new verification link has been sent to your email.')}</div>
                </div>
            )}

            <form onSubmit={submit}>
                <button type="submit" className="sn-auth-submit" disabled={processing}>
                    <Mail size={16} />
                    <span>{processing ? t('Sending...') : t('Resend verification email')}</span>
                </button>
            </form>

            <p className="sn-auth-foot">
                <Link href={route('logout')} method="post" as="button" className="sn-auth-link">
                    {t('Log out')}
                </Link>
            </p>
        </GuestLayout>
    );
}
