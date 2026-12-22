import { useState } from 'react';
import { Head, Link, useForm } from '@inertiajs/react';
import { AlertTriangle, CheckCircle2, Eye, EyeOff, Lock } from 'lucide-react';
import GuestLayout from '@/Layouts/GuestLayout';
import { resolveAuthEdgeState } from '@/lib/finalStepModules';
import { t } from '@/lib/i18n';

export default function Login({
    status,
    canResetPassword = true,
    maintenance = false,
    registrationOpen = true,
    authState = '',
}) {
    const [showPassword, setShowPassword] = useState(false);
    const { data, setData, post, processing, errors, reset } = useForm({
        email: '',
        password: '',
        remember: false,
    });

    const edge = resolveAuthEdgeState({
        authState,
        maintenance,
        registrationOpen: registrationOpen === false ? false : true,
        errors,
    });

    // ONE pair of dev buttons, nowhere else. On localhost they hit the
    // local-only /dev-login route (creates/logs in the seeded test
    // account, so a drifted local password cannot break them). On
    // simulation that route 404s by design, so there they only fill
    // the form as before. Never shown on production.
    const isLocalHost = ['localhost', '127.0.0.1'].includes(window.location.hostname);
    const isDevHost = isLocalHost || window.location.hostname === 'simulation.scalenowbd.com';
    const fillDevLogin = (email) => setData((d) => ({ ...d, email, password: 'password' }));
    const devLogin = (role, email) => {
        if (isLocalHost) {
            window.location.href = `/dev-login/${role}`;
        } else {
            fillDevLogin(email);
        }
    };

    const submit = (e) => {
        e.preventDefault();
        post(route('login'), { onFinish: () => reset('password') });
    };

    return (
        <GuestLayout>
            <Head title={t('Log in')} />
            <h1 className="sn-auth-title">{t('Welcome back')}</h1>
            <p className="sn-auth-sub">{t('Log in to your shop dashboard')}</p>

            {status && (
                <div className="sn-auth-banner is-ok" role="status">
                    <CheckCircle2 size={17} className="sn-auth-banner-ic" aria-hidden="true" style={{ flexShrink: 0, marginTop: 2 }} />
                    <div>{status}</div>
                </div>
            )}

            {edge && (
                <div className={`sn-auth-banner is-${edge.tone}`} role="alert">
                    <AlertTriangle size={17} className="sn-auth-banner-ic" aria-hidden="true" style={{ flexShrink: 0, marginTop: 2 }} />
                    <div>
                        <div className="sn-auth-banner-title">{t(edge.title)}</div>
                        <div>{t(edge.body)}</div>
                        {(edge.actionHref || edge.secondaryHref) && (
                            <div className="sn-auth-banner-actions">
                                {edge.actionHref && (
                                    <Link href={edge.actionHref} className="sn-auth-link">{t(edge.actionLabel)}</Link>
                                )}
                                {edge.secondaryHref && (
                                    <Link href={edge.secondaryHref} className="sn-auth-link">{t(edge.secondaryLabel)}</Link>
                                )}
                            </div>
                        )}
                    </div>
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
                        onChange={(e) => setData('email', e.target.value)}
                        placeholder="you@shop.com"
                        required
                    />
                    {errors.email && <div className="sn-auth-err">{errors.email}</div>}
                </div>

                <div className="sn-auth-field">
                    <label className="sn-auth-lbl" htmlFor="password">{t('Password')}</label>
                    <div className="sn-auth-inp-wrap">
                        <input
                            id="password"
                            type={showPassword ? 'text' : 'password'}
                            name="password"
                            value={data.password}
                            className="sn-auth-inp has-icon"
                            autoComplete="current-password"
                            onChange={(e) => setData('password', e.target.value)}
                            placeholder="••••••••"
                            required
                        />
                        <button
                            type="button"
                            className="sn-auth-eye"
                            onClick={() => setShowPassword((v) => !v)}
                            aria-label={showPassword ? t('Hide password') : t('Show password')}
                        >
                            {showPassword ? <EyeOff size={16} aria-hidden="true" /> : <Eye size={16} aria-hidden="true" />}
                        </button>
                    </div>
                    {errors.password && <div className="sn-auth-err">{errors.password}</div>}
                </div>

                <div style={{ display: 'flex', alignItems: 'center', justifyContent: 'space-between', gap: 10, margin: '4px 0 18px', flexWrap: 'wrap' }}>
                    <label style={{ display: 'inline-flex', alignItems: 'center', gap: 8, cursor: 'pointer', fontSize: 13, color: 'var(--ink)' }}>
                        <input
                            type="checkbox"
                            name="remember"
                            checked={data.remember}
                            onChange={(e) => setData('remember', e.target.checked)}
                        />
                        <span>{t('Remember me')}</span>
                    </label>
                    {canResetPassword && (
                        <Link href={route('password.request')} className="sn-auth-link">
                            {t('Forgot your password?')}
                        </Link>
                    )}
                </div>

                <button type="submit" className="sn-auth-submit" disabled={processing}>
                    <Lock size={15} aria-hidden="true" />
                    <span>{t('Log in')}</span>
                </button>
            </form>

            {isDevHost && (
                <div style={{ display: 'flex', gap: 10, marginTop: 14 }}>
                    <button type="button" className="sn-auth-submit" style={{ flex: 1 }} onClick={() => devLogin('admin', 'platform@skaleup.test')}>Login as Admin</button>
                    <button type="button" className="sn-auth-submit" style={{ flex: 1 }} onClick={() => devLogin('seller', 'admin@skaleup.test')}>Login as Seller</button>
                </div>
            )}

            <p className="sn-auth-foot">
                {t('New to Scalenow Bd?')}{' '}
                <Link href={route('register')} className="sn-auth-link">{t('Create an account')}</Link>
            </p>
        </GuestLayout>
    );
}
