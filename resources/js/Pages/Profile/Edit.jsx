import { useRef, useState } from 'react';
import { Head, Link, usePage } from '@inertiajs/react';
import {
    ArrowUpRight,
    Building2,
    Camera,
    Globe,
    Moon,
    ShieldCheck,
    Sun,
    Trash2,
    User,
} from 'lucide-react';
import AppLayout from '@/Layouts/AppLayout';
import LanguageSwitcher from '@/Components/LanguageSwitcher';
import { t } from '@/lib/i18n';
import DeleteUserForm from './Partials/DeleteUserForm';
import UpdatePasswordForm from './Partials/UpdatePasswordForm';
import UpdateProfileInformationForm from './Partials/UpdateProfileInformationForm';

const AVATAR_KEY = 'scalenow_profile_avatar_v1';

function getInitials(name) {
    const parts = String(name || 'S')
        .trim()
        .split(/\s+/)
        .filter(Boolean);
    if (parts.length === 0) return 'S';
    if (parts.length === 1) return parts[0].slice(0, 2).toUpperCase();
    return (parts[0][0] + parts[parts.length - 1][0]).toUpperCase();
}

export default function Edit({ mustVerifyEmail, status, shopName, roleLabel }) {
    const page = usePage();
    const user = page.props?.auth?.user || { name: 'Seller', email: '' };
    const fileInputRef = useRef(null);

    const [avatarUrl, setAvatarUrl] = useState(() => {
        try {
            return typeof localStorage !== 'undefined' ? localStorage.getItem(AVATAR_KEY) || '' : '';
        } catch {
            return '';
        }
    });

    const [theme, setTheme] = useState(() => {
        if (typeof document !== 'undefined' && document.documentElement.dataset.theme) {
            return document.documentElement.dataset.theme;
        }
        try {
            return typeof localStorage !== 'undefined' && localStorage.getItem('skaleup_theme') === 'dark'
                ? 'dark'
                : 'light';
        } catch {
            return 'light';
        }
    });

    const applyTheme = (next) => {
        setTheme(next);
        if (typeof document !== 'undefined') {
            document.documentElement.dataset.theme = next;
        }
        try {
            localStorage.setItem('skaleup_theme', next);
        } catch {
            // ignore storage errors
        }
    };

    const handleAvatarChange = (e) => {
        const file = e.target.files?.[0];
        if (!file) return;
        const reader = new FileReader();
        reader.onload = () => {
            const dataUrl = typeof reader.result === 'string' ? reader.result : '';
            setAvatarUrl(dataUrl);
            try {
                localStorage.setItem(AVATAR_KEY, dataUrl);
            } catch {
                // ignore quota errors
            }
        };
        reader.readAsDataURL(file);
        e.target.value = '';
    };

    const removeAvatar = () => {
        setAvatarUrl('');
        try {
            localStorage.removeItem(AVATAR_KEY);
        } catch {
            // ignore
        }
    };

    return (
        <AppLayout>
            <Head title={t('My Profile & Security')} />

            <div className="prof-page">
                <header className="sn-page-head">
                    <div className="sn-page-head-left">
                        <h1 className="sn-page-title">{t('My Profile & Security')}</h1>
                        <p className="sn-page-sub">
                            {t('Your sign-in name, email, password, two-factor protection, language, and theme preferences.')}
                        </p>
                    </div>
                    <div className="sn-page-head-actions">
                        <Link href="/settings" className="btn">
                            <Building2 size={15} />
                            <span>{t('Shop Settings')}</span>
                            <ArrowUpRight size={14} />
                        </Link>
                    </div>
                </header>

                {/* Identity Summary Banner */}
                <section className="card prof-hero-card">
                    <div className="prof-avatar-wrap">
                        {avatarUrl ? (
                            <img src={avatarUrl} alt={user.name || t('Profile photo')} className="prof-avatar-img" />
                        ) : (
                            <div className="prof-avatar-initials" aria-hidden="true">
                                {getInitials(user.name)}
                            </div>
                        )}
                        <input
                            ref={fileInputRef}
                            type="file"
                            accept="image/*"
                            className="sr-only"
                            onChange={handleAvatarChange}
                        />
                    </div>

                    <div className="prof-hero-info">
                        <div className="prof-hero-name-row">
                            <h2>{user.name || t('Shop Owner')}</h2>
                            {roleLabel && <span className="prof-tag prof-tag-purple">{t(roleLabel)}</span>}
                        </div>
                        <div className="prof-hero-meta">
                            <span>
                                <User size={13} />
                                {user.email || '—'}
                            </span>
                            <span>
                                <Building2 size={13} />
                                {shopName || t('Platform')}
                            </span>
                        </div>
                        <div className="prof-avatar-actions">
                            <button
                                type="button"
                                className="btn sm"
                                onClick={() => fileInputRef.current?.click()}
                            >
                                <Camera size={13} />
                                <span>{avatarUrl ? t('Change photo') : t('Upload photo')}</span>
                            </button>
                            {avatarUrl && (
                                <button type="button" className="btn sm" onClick={removeAvatar}>
                                    <Trash2 size={13} />
                                    <span>{t('Remove')}</span>
                                </button>
                            )}
                        </div>
                    </div>
                </section>

                <div className="prof-grid">
                    <div className="prof-main-col">
                        <UpdateProfileInformationForm
                            mustVerifyEmail={mustVerifyEmail}
                            status={status}
                            shopName={shopName}
                            roleLabel={roleLabel}
                        />

                        <UpdatePasswordForm />

                        <DeleteUserForm />
                    </div>

                    <aside className="prof-side-col">
                        {/* Language & Theme Preferences */}
                        <section className="card prof-side-card">
                            <div className="prof-card-head">
                                <Globe size={18} className="prof-head-ico" />
                                <div>
                                    <h3>{t('Language & Appearance')}</h3>
                                    <p>{t('Switch between English and Bangla or Light and Dark mode anytime.')}</p>
                                </div>
                            </div>

                            <div className="prof-pref-row">
                                <div className="prof-pref-copy">
                                    <b>{t('Language')}</b>
                                    <span>{t('Applies across your seller panel')}</span>
                                </div>
                                <LanguageSwitcher />
                            </div>

                            <div className="prof-pref-row">
                                <div className="prof-pref-copy">
                                    <b>{t('Appearance')}</b>
                                    <span>{t('Choose comfortable screen contrast')}</span>
                                </div>
                                <div className="prof-theme-switch" role="group" aria-label={t('Appearance')}>
                                    <button
                                        type="button"
                                        className={theme === 'light' ? 'on' : ''}
                                        onClick={() => applyTheme('light')}
                                    >
                                        <Sun size={13} />
                                        <span>{t('Light')}</span>
                                    </button>
                                    <button
                                        type="button"
                                        className={theme === 'dark' ? 'on' : ''}
                                        onClick={() => applyTheme('dark')}
                                    >
                                        <Moon size={13} />
                                        <span>{t('Dark')}</span>
                                    </button>
                                </div>
                            </div>
                        </section>

                        {/* Two-Factor Auth (real /totp/setup route) */}
                        <section className="card prof-side-card">
                            <div className="prof-card-head">
                                <ShieldCheck size={18} className="prof-head-ico" />
                                <div>
                                    <h3>{t('Two-Factor Security (2FA)')}</h3>
                                    <p>
                                        {t('Protect your shop sign-in with an authenticator app code on every new login.')}
                                    </p>
                                </div>
                            </div>
                            <Link href="/totp/setup" className="btn prof-side-link">
                                <span>{t('Manage Two-Factor Auth')}</span>
                                <ArrowUpRight size={14} />
                            </Link>
                        </section>

                        {/* Shop Information Shortcut (real /settings route) */}
                        <section className="card prof-side-card">
                            <div className="prof-card-head">
                                <Building2 size={18} className="prof-head-ico" />
                                <div>
                                    <h3>{t('Shop Profile & Branding')}</h3>
                                    <p>
                                        {t('Edit your shop name, hotline phone, business address, and invoice logo in Shop Settings.')}
                                    </p>
                                </div>
                            </div>
                            <Link href="/settings" className="btn prof-side-link">
                                <span>{t('Open Shop Settings')}</span>
                                <ArrowUpRight size={14} />
                            </Link>
                        </section>
                    </aside>
                </div>
            </div>
        </AppLayout>
    );
}
