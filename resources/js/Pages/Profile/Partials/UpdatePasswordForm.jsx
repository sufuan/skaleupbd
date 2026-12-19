import { useForm } from '@inertiajs/react';
import { useRef, useState } from 'react';
import { CheckCircle2, Eye, EyeOff, KeyRound, Save } from 'lucide-react';
import { t } from '@/lib/i18n';
import { evaluatePasswordStrength } from '@/lib/step11Modules';

export default function UpdatePasswordForm() {
    const passwordInput = useRef();
    const currentPasswordInput = useRef();
    const [showCurrent, setShowCurrent] = useState(false);
    const [showNew, setShowNew] = useState(false);
    const [showConfirm, setShowConfirm] = useState(false);

    const {
        data,
        setData,
        errors,
        put,
        reset,
        processing,
        recentlySuccessful,
    } = useForm({
        current_password: '',
        password: '',
        password_confirmation: '',
    });

    const strength = evaluatePasswordStrength(data.password);

    const updatePassword = (e) => {
        e.preventDefault();

        put(route('password.update'), {
            preserveScroll: true,
            onSuccess: () => reset(),
            onError: (errs) => {
                if (errs.password) {
                    reset('password', 'password_confirmation');
                    passwordInput.current?.focus();
                }

                if (errs.current_password) {
                    reset('current_password');
                    currentPasswordInput.current?.focus();
                }
            },
        });
    };

    return (
        <section className="card prof-card">
            <div className="prof-card-head">
                <KeyRound size={18} className="prof-head-ico" />
                <div>
                    <h3>{t('Update Password')}</h3>
                    <p>{t('Use a long, unique password to keep your shop orders and customer data safe.')}</p>
                </div>
            </div>

            <form onSubmit={updatePassword} className="prof-form">
                <div className="prof-field">
                    <label htmlFor="current_password">{t('Current Password')}</label>
                    <div className="prof-pw-wrap">
                        <input
                            id="current_password"
                            ref={currentPasswordInput}
                            type={showCurrent ? 'text' : 'password'}
                            className="inp"
                            value={data.current_password}
                            onChange={(e) => setData('current_password', e.target.value)}
                            autoComplete="current-password"
                        />
                        <button
                            type="button"
                            className="prof-pw-eye"
                            onClick={() => setShowCurrent((v) => !v)}
                            aria-label={showCurrent ? t('Hide password') : t('Show password')}
                        >
                            {showCurrent ? <EyeOff size={16} /> : <Eye size={16} />}
                        </button>
                    </div>
                    {errors.current_password && <div className="prof-err">{errors.current_password}</div>}
                </div>

                <div className="prof-field">
                    <label htmlFor="password">{t('New Password')}</label>
                    <div className="prof-pw-wrap">
                        <input
                            id="password"
                            ref={passwordInput}
                            type={showNew ? 'text' : 'password'}
                            className="inp"
                            value={data.password}
                            onChange={(e) => setData('password', e.target.value)}
                            autoComplete="new-password"
                        />
                        <button
                            type="button"
                            className="prof-pw-eye"
                            onClick={() => setShowNew((v) => !v)}
                            aria-label={showNew ? t('Hide password') : t('Show password')}
                        >
                            {showNew ? <EyeOff size={16} /> : <Eye size={16} />}
                        </button>
                    </div>
                    {strength.level !== 'empty' && (
                        <div className={`prof-strength prof-str-${strength.level}`}>
                            <div className="prof-str-bars" aria-hidden="true">
                                <span className={strength.score >= 1 ? 'on' : ''} />
                                <span className={strength.score >= 3 ? 'on' : ''} />
                                <span className={strength.score >= 4 ? 'on' : ''} />
                            </div>
                            <span>
                                {t('Strength')}: <b>{t(strength.label)}</b>
                            </span>
                        </div>
                    )}
                    {errors.password && <div className="prof-err">{errors.password}</div>}
                </div>

                <div className="prof-field">
                    <label htmlFor="password_confirmation">{t('Confirm Password')}</label>
                    <div className="prof-pw-wrap">
                        <input
                            id="password_confirmation"
                            type={showConfirm ? 'text' : 'password'}
                            className="inp"
                            value={data.password_confirmation}
                            onChange={(e) => setData('password_confirmation', e.target.value)}
                            autoComplete="new-password"
                        />
                        <button
                            type="button"
                            className="prof-pw-eye"
                            onClick={() => setShowConfirm((v) => !v)}
                            aria-label={showConfirm ? t('Hide password') : t('Show password')}
                        >
                            {showConfirm ? <EyeOff size={16} /> : <Eye size={16} />}
                        </button>
                    </div>
                    {errors.password_confirmation && (
                        <div className="prof-err">{errors.password_confirmation}</div>
                    )}
                </div>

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
