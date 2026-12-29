import { useForm } from '@inertiajs/react';
import { useRef, useState } from 'react';
import { AlertTriangle, Trash2, X } from 'lucide-react';
import { t } from '@/lib/i18n';
import PasswordInput from '@/Components/PasswordInput';

export default function DeleteUserForm() {
    const [confirmingUserDeletion, setConfirmingUserDeletion] = useState(false);
    const passwordInput = useRef();

    const {
        data,
        setData,
        delete: destroy,
        processing,
        reset,
        errors,
        clearErrors,
    } = useForm({
        password: '',
    });

    const confirmUserDeletion = () => {
        setConfirmingUserDeletion(true);
    };

    const closeModal = () => {
        setConfirmingUserDeletion(false);
        clearErrors();
        reset();
    };

    const deleteUser = (e) => {
        e.preventDefault();

        destroy(route('profile.destroy'), {
            preserveScroll: true,
            onSuccess: () => closeModal(),
            onError: () => passwordInput.current?.focus(),
            onFinish: () => reset(),
        });
    };

    return (
        <section className="card prof-card prof-danger-card">
            <div className="prof-card-head">
                <AlertTriangle size={18} className="prof-danger-ico" />
                <div>
                    <h3>{t('Delete Account')}</h3>
                    <p>
                        {t('Once your account is deleted, all of its resources and data will be permanently deleted. Before deleting your account, please download any data or information that you wish to retain.')}
                    </p>
                </div>
            </div>

            <div>
                <button type="button" className="btn prof-danger-btn" onClick={confirmUserDeletion}>
                    <Trash2 size={15} />
                    <span>{t('Delete Account')}</span>
                </button>
            </div>

            {confirmingUserDeletion && (
                <div className="sn-modal-backdrop" onClick={closeModal}>
                    <form
                        className="sn-modal prof-delete-modal"
                        role="dialog"
                        aria-modal="true"
                        aria-label={t('Delete Account')}
                        onClick={(e) => e.stopPropagation()}
                        onSubmit={deleteUser}
                    >
                        <div className="prof-del-head">
                            <h4>{t('Are you sure you want to delete your account?')}</h4>
                            <button
                                type="button"
                                className="btn sm"
                                onClick={closeModal}
                                aria-label={t('Close')}
                            >
                                <X size={16} />
                            </button>
                        </div>

                        <p className="prof-del-copy">
                            {t('Once your account is deleted, all of its resources and data will be permanently deleted. Please enter your password to confirm you would like to permanently delete your account.')}
                        </p>

                        <div className="prof-field">
                            <label htmlFor="delete_account_password">{t('Password')}</label>
                            <PasswordInput
                                id="delete_account_password"
                                name="password"
                                ref={passwordInput}
                                className="inp"
                                value={data.password}
                                onChange={(e) => setData('password', e.target.value)}
                                autoFocus
                                placeholder={t('Password')}
                            />
                            {errors.password && <div className="prof-err">{errors.password}</div>}
                        </div>

                        <div className="prof-del-foot">
                            <button type="button" className="btn" onClick={closeModal}>
                                {t('Cancel')}
                            </button>
                            <button type="submit" className="btn prof-danger-solid" disabled={processing}>
                                <Trash2 size={14} />
                                <span>{t('Delete Account')}</span>
                            </button>
                        </div>
                    </form>
                </div>
            )}
        </section>
    );
}
