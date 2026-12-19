import GuestLayout from '@/Layouts/GuestLayout';
import { t } from '@/lib/i18n';
import { Head, Link, useForm } from '@inertiajs/react';
import { ArrowLeft, CheckCircle2, Mail } from 'lucide-react';

export default function ForgotPassword({ status }) {
    const { data, setData, post, processing, errors } = useForm({ email: '' });

    const submit = (e) => {
        e.preventDefault();
        post(route('password.email'));
    };

    return (
        <GuestLayout>
            <Head title={t('Forgot your password?')} />
            <h1 className="sn-auth-title">{t('Forgot your password?')}</h1>
            <p className="sn-auth-sub">
                {t('No problem. Give us your email and we will send you a link to set a new password.')}
            </p>

            {status && (
                <div className="sn-auth-banner is-ok" role="status">
                    <CheckCircle2 size={17} className="sn-auth-banner-ic" style={{ flexShrink: 0, marginTop: 2 }} />
                    <div>{status}</div>
                </div>
            )}

            <form onSubmit={submit}>
                <div className="sn-auth-field">
                    <label className="sn-auth-lbl" htmlFor="email">{t('Email')}</label>
                    <input
                        id="email"
                        type="email"
                        name="email"
                        value={data.email}
                        className="sn-auth-inp"
                        autoComplete="username"
                        autoFocus
                        placeholder="owner@yourshop.com"
                        onChange={(e) => setData('email', e.target.value)}
                    />
                    {errors.email && <div className="sn-auth-err">{errors.email}</div>}
                </div>

                <button type="submit" className="sn-auth-submit" disabled={processing}>
                    <Mail size={17} />
                    <span>{processing ? t('Sending...') : t('Email password reset link')}</span>
                </button>
            </form>

            <p className="sn-auth-foot">
                <Link href={route('login')} className="sn-auth-link" style={{ display: 'inline-flex', alignItems: 'center', gap: 5 }}>
                    <ArrowLeft size={14} />
                    <span>{t('Back to log in')}</span>
                </Link>
            </p>
        </GuestLayout>
    );
}
