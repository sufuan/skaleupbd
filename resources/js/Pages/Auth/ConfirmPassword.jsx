import GuestLayout from '@/Layouts/GuestLayout';
import { t } from '@/lib/i18n';
import { Head, useForm } from '@inertiajs/react';
import { Eye, EyeOff, Lock } from 'lucide-react';
import { useEffect, useState } from 'react';

export default function ConfirmPassword() {
    const { data, setData, post, processing, errors, reset } = useForm({ password: '' });
    const [showPass, setShowPass] = useState(false);

    useEffect(() => () => reset('password'), []);

    const submit = (e) => {
        e.preventDefault();
        post(route('password.confirm'), { onFinish: () => reset() });
    };

    return (
        <GuestLayout>
            <Head title={t('Confirm password')} />
            <h1 className="sn-auth-title">{t('Confirm password')}</h1>
            <p className="sn-auth-sub">
                {t('This is a secure area. Please confirm your password before continuing.')}
            </p>

            <form onSubmit={submit}>
                <div className="sn-auth-field">
                    <label className="sn-auth-lbl" htmlFor="password">{t('Password')}</label>
                    <div className="sn-auth-inp-wrap">
                        <input
                            id="password"
                            type={showPass ? 'text' : 'password'}
                            name="password"
                            value={data.password}
                            className="sn-auth-inp has-icon"
                            autoComplete="current-password"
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

                <button type="submit" className="sn-auth-submit" disabled={processing}>
                    <Lock size={16} />
                    <span>{processing ? t('Confirming...') : t('Confirm')}</span>
                </button>
            </form>
        </GuestLayout>
    );
}
