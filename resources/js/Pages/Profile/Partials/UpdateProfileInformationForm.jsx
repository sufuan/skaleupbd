import { Link, useForm, usePage } from '@inertiajs/react';
import { CheckCircle2, MailWarning, Save, User } from 'lucide-react';
import { t } from '@/lib/i18n';

export default function UpdateProfileInformation({
    mustVerifyEmail,
    status,
    shopName,
    roleLabel,
}) {
    const user = usePage().props.auth?.user || { name: '', email: '', email_verified_at: null };

    const { data, setData, patch, errors, processing, recentlySuccessful } = useForm({
        name: user.name || '',
        email: user.email || '',
    });

    const submit = (e) => {
        e.preventDefault();
        patch(route('profile.update'));
    };

    return (
        <section className="card prof-card">
            <div className="prof-card-head">
                <User size={18} className="prof-head-ico" />
                <div>
                    <h3>{t('Profile Information')}</h3>
                    <p>{t("Update your account's display name and sign-in email address.")}</p>
                </div>
            </div>

            <div className="prof-kv-strip">
                <div className="prof-kv-box">
                    <span>{t('Shop')}</span>
                    <b>{shopName || t('Platform')}</b>
                </div>
                <div className="prof-kv-box">
                    <span>{t('Role')}</span>
                    <b>{roleLabel ? t(roleLabel) : '—'}</b>
                </div>
            </div>

            <form onSubmit={submit} className="prof-form">
                <div className="prof-field">
                    <label htmlFor="name">{t('Name')}</label>
                    <input
                        id="name"
                        className="inp"
                        value={data.name}
                        onChange={(e) => setData('name', e.target.value)}
                        required
                        autoComplete="name"
                    />
                    {errors.name && <div className="prof-err">{errors.name}</div>}
                </div>

                <div className="prof-field">
                    <label htmlFor="email">{t('Email')}</label>
                    <input
                        id="email"
                        type="email"
                        className="inp"
                        value={data.email}
                        onChange={(e) => setData('email', e.target.value)}
                        required
                        autoComplete="username"
                    />
                    {errors.email && <div className="prof-err">{errors.email}</div>}
                </div>

                {mustVerifyEmail && user.email_verified_at === null && (
                    <div className="prof-verify-box">
                        <MailWarning size={16} />
                        <div>
                            <div>
                                {t('Your email address is unverified.')}{' '}
                                <Link
                                    href={route('verification.send')}
                                    method="post"
                                    as="button"
                                    className="prof-verify-link"
                                >
                                    {t('Click here to re-send the verification email.')}
                                </Link>
                            </div>
                            {status === 'verification-link-sent' && (
                                <div className="prof-verify-sent">
                                    {t('A new verification link has been sent to your email address.')}
                                </div>
                            )}
                        </div>
                    </div>
                )}

                <div className="prof-form-foot">
                    <button type="submit" className="btn pri" disabled={processing}>
                        <Save size={15} />
                        <span>{t('Save')}</span>
                    </button>
                    {recentlySuccessful && (
                        <span className="prof-saved-msg">
                            <CheckCircle2 size={15} />
                            <span>{t('Saved.')}</span>
                        </span>
                    )}
                </div>
            </form>
        </section>
    );
}
