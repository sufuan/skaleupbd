import { useEffect, useState } from 'react';
import { Check, Moon, ShieldCheck, Sun } from 'lucide-react';
import LanguageSwitcher from '@/Components/LanguageSwitcher';
import { t } from '@/lib/i18n';
import './Auth.css';

function readInitialTheme() {
    try {
        return document.documentElement.getAttribute('data-theme') === 'dark' ? 'dark' : 'light';
    } catch {
        return 'light';
    }
}

export default function GuestLayout({ children, wide = false }) {
    const [theme, setTheme] = useState(readInitialTheme);

    useEffect(() => {
        setTheme(readInitialTheme());
    }, []);

    const toggleTheme = () => {
        const next = theme === 'dark' ? 'light' : 'dark';
        setTheme(next);
        try {
            if (next === 'dark') {
                document.documentElement.setAttribute('data-theme', 'dark');
                localStorage.setItem('sn_theme', 'dark');
            } else {
                document.documentElement.removeAttribute('data-theme');
                localStorage.setItem('sn_theme', 'light');
            }
        } catch {
            // ignore storage errors
        }
    };

    return (
        <div className="sn-auth-shell">
            <aside className="sn-auth-brand" aria-hidden="false">
                <div className="sn-auth-brand-row">
                    <div className="sn-auth-mark">S</div>
                    <div>
                        <div className="sn-auth-bname">Scalenow Bd</div>
                        <div className="sn-auth-btag">{t('F-commerce seller platform')}</div>
                    </div>
                </div>

                <div className="sn-auth-hero">
                    <div className="sn-auth-kicker">
                        <ShieldCheck size={14} aria-hidden="true" />
                        <span>{t('Trusted commerce workspace')}</span>
                    </div>
                    <h1>{t('Orders, delivery and customer chats - one dashboard')}</h1>
                    <p className="sn-auth-lead">
                        {t('Run your whole shop from one place: website, Facebook, WhatsApp and phone orders together with transparent courier COD and profit tracking.')}
                    </p>
                    <div className="sn-auth-points">
                        <div className="sn-auth-point">
                            <span className="sn-auth-tick"><Check size={12} strokeWidth={3} aria-hidden="true" /></span>
                            <span>{t('All channels in one inbox - Messenger, WhatsApp, website')}</span>
                        </div>
                        <div className="sn-auth-point">
                            <span className="sn-auth-tick"><Check size={12} strokeWidth={3} aria-hidden="true" /></span>
                            <span>{t('Courier booking, COD ledger, and delivery tracking built in')}</span>
                        </div>
                        <div className="sn-auth-point">
                            <span className="sn-auth-tick"><Check size={12} strokeWidth={3} aria-hidden="true" /></span>
                            <span>{t('Simple points model - 1 point per unique order, manual bKash/Nagad top-up')}</span>
                        </div>
                    </div>
                </div>

                <div className="sn-auth-bfoot">
                    Scalenow Bd · {t('Made for sellers in Bangladesh')}
                </div>
            </aside>

            <main className="sn-auth-side">
                <div className="sn-auth-top">
                    <div className="sn-auth-mob-brand">
                        <div className="sn-auth-mob-mark">S</div>
                        <span className="sn-auth-mob-name">Scalenow Bd</span>
                    </div>
                    <div className="sn-auth-top-tools">
                        <button
                            type="button"
                            className="sn-auth-theme-btn"
                            onClick={toggleTheme}
                            aria-label={theme === 'dark' ? t('Switch to light mode') : t('Switch to dark mode')}
                            title={theme === 'dark' ? t('Switch to light mode') : t('Switch to dark mode')}
                        >
                            {theme === 'dark' ? <Sun size={16} aria-hidden="true" /> : <Moon size={16} aria-hidden="true" />}
                        </button>
                        <LanguageSwitcher />
                    </div>
                </div>
                <div className={`sn-auth-card${wide ? ' wide' : ''}`}>{children}</div>
            </main>
        </div>
    );
}
