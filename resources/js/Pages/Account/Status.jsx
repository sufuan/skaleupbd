import { Head, Link, router } from '@inertiajs/react';
import {
    AlertTriangle,
    ArrowRight,
    CheckCircle2,
    Clock,
    Coins,
    LayoutDashboard,
    LogOut,
    ShieldAlert,
    XCircle,
} from 'lucide-react';
import AppLayout from '@/Layouts/AppLayout';
import { t } from '@/lib/i18n';
import { normalizeAccountStatus } from '@/lib/step11Modules';

const STATUS_CONFIG = {
    pending: {
        headTitle: 'Account under review',
        heading: 'Your account is under review',
        badge: 'Pending approval',
        Icon: Clock,
    },
    approved: {
        headTitle: 'Account approved',
        heading: 'Your account is active and ready',
        badge: 'Approved',
        Icon: CheckCircle2,
    },
    expired: {
        headTitle: 'Plan or points expired',
        heading: 'Your points cycle has ended',
        badge: 'Expired',
        Icon: AlertTriangle,
    },
    suspended: {
        headTitle: 'Account paused',
        heading: 'Your account is currently suspended',
        badge: 'Suspended',
        Icon: ShieldAlert,
    },
    rejected: {
        headTitle: 'Account not approved',
        heading: 'Your account was not approved',
        badge: 'Not approved',
        Icon: XCircle,
    },
};

export default function Status({ status = 'pending', note = null, shopName = '' }) {
    const info = normalizeAccountStatus(status);
    const cfg = STATUS_CONFIG[info.key] || STATUS_CONFIG.pending;
    const StatusIcon = cfg.Icon;

    return (
        <AppLayout>
            <Head title={t(cfg.headTitle)} />

            <div className="acct-page">
                <section className={`card acct-card acct-tone-${info.tone}`}>
                    <div className={`acct-icon-wrap acct-ico-${info.tone}`}>
                        <StatusIcon size={30} />
                    </div>

                    <span className={`acct-badge acct-badge-${info.tone}`}>{t(cfg.badge)}</span>

                    <h1 className="acct-title">{t(cfg.heading)}</h1>

                    {info.key === 'pending' && (
                        <>
                            <p className="acct-desc">
                                {t('Thanks for joining Scalenow Bd. Our team is checking')}{' '}
                                <b>{shopName || t('your shop')}</b>{' '}
                                {t('now. This usually takes a short time.')}
                            </p>

                            <ol className="acct-steps">
                                <li>
                                    <span className="acct-step-num">1</span>
                                    <span>{t('We verify your shop details and contact information.')}</span>
                                </li>
                                <li>
                                    <span className="acct-step-num">2</span>
                                    <span>{t('As soon as we approve, your full seller dashboard unlocks.')}</span>
                                </li>
                                <li>
                                    <span className="acct-step-num">3</span>
                                    <span>
                                        {t('You can buy a points pack now so your shop is ready the moment it is approved.')}
                                    </span>
                                </li>
                            </ol>
                        </>
                    )}

                    {info.key === 'approved' && (
                        <p className="acct-desc">
                            <b>{shopName || t('Your shop')}</b>{' '}
                            {t('is approved and active on Scalenow Bd. Open your dashboard to manage orders, courier bookings, and inventory.')}
                        </p>
                    )}

                    {info.key === 'expired' && (
                        <p className="acct-desc">
                            <b>{shopName || t('Your shop')}</b>{' '}
                            {t('needs a points pack top-up before taking new orders. All your previous orders and customer records are completely safe.')}
                        </p>
                    )}

                    {info.key === 'suspended' && (
                        <p className="acct-desc">
                            {t('Access for')} <b>{shopName || t('your shop')}</b>{' '}
                            {t('is temporarily paused. Review the note below or contact Scalenow Bd support to restore access.')}
                        </p>
                    )}

                    {info.key === 'rejected' && (
                        <p className="acct-desc">
                            {t('We could not approve')} <b>{shopName || t('your shop')}</b> {t('right now.')}{' '}
                            {t('If you think this is a mistake, contact us and we will review your shop again.')}
                        </p>
                    )}

                    {note && (
                        <div className="acct-note-box" role="note">
                            <b>{t('Note from our team')}:</b>
                            <p>{note}</p>
                        </div>
                    )}

                    <div className="acct-actions">
                        {info.canAccessDashboard && (
                            <Link href="/dashboard" className="btn pri">
                                <LayoutDashboard size={15} />
                                <span>{t('Open Dashboard')}</span>
                                <ArrowRight size={14} />
                            </Link>
                        )}
                        {info.canGoBilling && (
                            <Link href="/billing" className={info.canAccessDashboard ? 'btn' : 'btn pri'}>
                                <Coins size={15} />
                                <span>{t('Go to Points & Billing')}</span>
                            </Link>
                        )}
                        <button
                            type="button"
                            className="btn"
                            onClick={() => router.post('/logout')}
                        >
                            <LogOut size={15} />
                            <span>{t('Log out')}</span>
                        </button>
                    </div>
                </section>
            </div>
        </AppLayout>
    );
}
