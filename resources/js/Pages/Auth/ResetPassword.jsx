import GuestLayout from '@/Layouts/GuestLayout';
import { t } from '@/lib/i18n';
import { Head, Link, useForm } from '@inertiajs/react';
import { Eye, EyeOff, KeyRound } from 'lucide-react';
import { useEffect, useState } from 'react';

export default function ResetPassword({ token, email }) {
    const { data, setData, post, processing, errors, reset } = useForm({
        token: token || '',
        email: email || '',
        password: '',
        password_confirmation: '',
    });
    const [showPass, setShowPass] = useState(false);
    const [showConfirm, setShowConfirm] = useState(false);

    useEffect(() => () => reset('password', 'password_confirmation'), []);

    const mismatch = data.password_confirmation.length > 0 && data.password !== data.password_confirmation;

    const submit = (e) => {
        e.preventDefault();
        post(route('password.store'));
    };

    return (
        <GuestLayout>
            <Head title={t('Reset password')} />
            <h1 className="sn-auth-title">{t('Reset password')}</h1>
            <p className="sn-auth-sub">{t('Set a new password for your account')}</p>

            <form onSubmit={submit}>
                <input type="hidden" name="token" value={data.token} />
                <div className="sn-auth-field">
                    <label className="sn-auth-lbl" htmlFor="email">{t('Email')}</label>
                    <input
                        id="email"
                        type="email"
                        name="email"
                        value={data.email}
                        className="sn-auth-inp"
                        autoComplete="username"
                        onChange={(e) => setData('email', e.target.value)}
                    />
                    {errors.email && <div className="sn-auth-err">{errors.email}</div>}
                </div>

                <div className="sn-auth-field">
                    <label className="sn-auth-lbl" htmlFor="password">{t('Password')}</label>
                    <div className="sn-auth-inp-wrap">
                        <input
                            id="password"
                            type={showPass ? 'text' : 'password'}
                            name="password"
                            value={data.password}
                            className="sn-auth-inp has-icon"
                            autoComplete="new-password"
                            autoFocus
                            onChange={(e) => setData('password', e.target.value)}
                        />
                        <button
                            type="button"
                            className="sn-auth-eye"
                            onClick={() => setShowPass((v) => !v)}
                            aria-label={showPass ? t('Hide password') : t('Show password')}
                        >
                            {showPass ? <EyeOff size={16} /> : <Eye size={16} />}
                        </button>
                    </div>
                    {errors.password && <div className="sn-auth-err">{errors.password}</div>}
                </div>

                <div className="sn-auth-field">
                    <label className="sn-auth-lbl" htmlFor="password_confirmation">{t('Confirm password')}</label>
                    <div className="sn-auth-inp-wrap">
                        <input
                            id="password_confirmation"
                            type={showConfirm ? 'text' : 'password'}
                            name="password_confirmation"
                            value={data.password_confirmation}
                            className="sn-auth-inp has-icon"
                            autoComplete="new-password"
                            onChange={(e) => setData('password_confirmation', e.target.value)}
                        />
                        <button
                            type="button"
                            className="sn-auth-eye"
                            onClick={() => setShowConfirm((v) => !v)}
                            aria-label={showConfirm ? t('Hide password') : t('Show password')}
                        >
                            {showConfirm ? <EyeOff size={16} /> : <Eye size={16} />}
                        </button>
                    </div>
                    {mismatch && <div className="sn-auth-err">{t('Passwords do not match yet.')}</div>}
                    {errors.password_confirmation && <div className="sn-auth-err">{errors.password_confirmation}</div>}
                </div>

                <button type="submit" className="sn-auth-submit" disabled={processing || mismatch}>
                    <KeyRound size={17} />
                    <span>{processing ? t('Saving...') : t('Reset password')}</span>
                </button>
            </form>

            <p className="sn-auth-foot">
                <Link href={route('login')} className="sn-auth-link">{t('Back to log in')}</Link>
            </p>
        </GuestLayout>
    );
}
