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
import '@/../css/finance-ui.css';
import { Badge } from '@/Components/shadcn/badge';
import { Button } from '@/Components/shadcn/button';
import { Card, CardContent } from '@/Components/shadcn/card';
import { t } from '@/lib/i18n';
import { toLocaleDigits } from '@/lib/money';
import { normalizeAccountStatus } from '@/lib/step11Modules';

const STATUS_CONFIG = {
    pending: {
        headTitle: 'Account under review',
        heading: 'Your account is under review',
        badge: 'Pending approval',
        badgeVariant: 'warning',
        Icon: Clock,
    },
    approved: {
        headTitle: 'Account approved',
        heading: 'Your account is active and ready',
        badge: 'Approved',
        badgeVariant: 'success',
        Icon: CheckCircle2,
    },
    expired: {
        headTitle: 'Plan or points expired',
        heading: 'Your points cycle has ended',
        badge: 'Expired',
        badgeVariant: 'warning',
        Icon: AlertTriangle,
    },
    suspended: {
        headTitle: 'Account paused',
        heading: 'Your account is currently suspended',
        badge: 'Suspended',
        badgeVariant: 'destructive',
        Icon: ShieldAlert,
    },
    rejected: {
        headTitle: 'Account not approved',
        heading: 'Your account was not approved',
        badge: 'Not approved',
        badgeVariant: 'destructive',
        Icon: XCircle,
    },
};

const TONE_ICON_BOX = {
    amber: 'fin-warn-bg',
    green: 'fin-ok-bg',
    red: 'bg-destructive/15 text-destructive',
    blue: 'bg-primary/10 text-primary',
};

export default function Status({ status = 'pending', note = null, shopName = '' }) {
    const info = normalizeAccountStatus(status);
    const cfg = STATUS_CONFIG[info.key] || STATUS_CONFIG.pending;
    const StatusIcon = cfg.Icon;
    const iconBox = TONE_ICON_BOX[info.tone] || 'bg-primary/10 text-primary';

    return (
        <AppLayout>
            <Head title={t(cfg.headTitle)} />

            <div className="fin-ui w-full py-6 sm:py-10 flex justify-center">
                <Card className="w-full max-w-xl shadow-md">
                    <CardContent className="p-6 sm:p-8 flex flex-col items-center text-center space-y-5">
                        <div className={`flex h-16 w-16 items-center justify-center rounded-2xl ${iconBox}`}>
                            <StatusIcon className="h-8 w-8" />
                        </div>

                        <Badge variant={cfg.badgeVariant}>{t(cfg.badge)}</Badge>

                        <h1 className="text-xl sm:text-2xl font-bold tracking-tight text-foreground">
                            {t(cfg.heading)}
                        </h1>

                        {info.key === 'pending' && (
                            <div className="w-full space-y-4 text-left">
                                <p className="text-sm text-muted-foreground text-center leading-relaxed">
                                    {t('Thanks for joining Scalenow Bd. Our team is checking')}{' '}
                                    <b className="text-foreground">{shopName || t('your shop')}</b>{' '}
                                    {t('now. This usually takes a short time.')}
                                </p>

                                <ol className="space-y-2.5 rounded-xl border border-border bg-muted/30 p-4 text-sm text-foreground">
                                    {[
                                        t('We verify your shop details and contact information.'),
                                        t('As soon as we approve, your full seller dashboard unlocks.'),
                                        t('You can buy a points pack now so your shop is ready the moment it is approved.'),
                                    ].map((line, i) => (
                                        <li key={i} className="flex items-start gap-3">
                                            <span className="flex h-6 w-6 shrink-0 items-center justify-center rounded-full bg-primary text-primary-foreground text-xs font-bold">
                                                {toLocaleDigits(i + 1)}
                                            </span>
                                            <span className="leading-relaxed pt-0.5">{line}</span>
                                        </li>
                                    ))}
                                </ol>
                            </div>
                        )}

                        {info.key === 'approved' && (
                            <p className="text-sm text-muted-foreground leading-relaxed">
                                <b className="text-foreground">{shopName || t('Your shop')}</b>{' '}
                                {t('is approved and active on Scalenow Bd. Open your dashboard to manage orders, courier bookings, and inventory.')}
                            </p>
                        )}

                        {info.key === 'expired' && (
                            <p className="text-sm text-muted-foreground leading-relaxed">
                                <b className="text-foreground">{shopName || t('Your shop')}</b>{' '}
                                {t('needs a points pack top-up before taking new orders. All your previous orders and customer records are completely safe.')}
                            </p>
                        )}

                        {info.key === 'suspended' && (
                            <p className="text-sm text-muted-foreground leading-relaxed">
                                {t('Access for')} <b className="text-foreground">{shopName || t('your shop')}</b>{' '}
                                {t('is temporarily paused. Review the note below or contact Scalenow Bd support to restore access.')}
                            </p>
                        )}

                        {info.key === 'rejected' && (
                            <p className="text-sm text-muted-foreground leading-relaxed">
                                {t('We could not approve')} <b className="text-foreground">{shopName || t('your shop')}</b>{' '}
                                {t('right now.')}{' '}
                                {t('If you think this is a mistake, contact us and we will review your shop again.')}
                            </p>
                        )}

                        {note && (
                            <div
                                className="w-full rounded-xl border border-border bg-muted/40 p-3.5 text-left text-sm space-y-1"
                                role="note"
                            >
                                <div className="text-xs font-semibold text-foreground">{t('Note from our team')}:</div>
                                <p className="text-xs text-muted-foreground leading-relaxed">{note}</p>
                            </div>
                        )}

                        <div className="flex flex-wrap items-center justify-center gap-2.5 pt-2 w-full">
                            {info.canAccessDashboard && (
                                <Button asChild>
                                    <Link href="/dashboard">
                                        <LayoutDashboard className="h-4 w-4" />
                                        <span>{t('Open Dashboard')}</span>
                                        <ArrowRight className="h-4 w-4" />
                                    </Link>
                                </Button>
                            )}
                            {info.canGoBilling && (
                                <Button asChild variant={info.canAccessDashboard ? 'outline' : 'default'}>
                                    <Link href="/billing">
                                        <Coins className="h-4 w-4" />
                                        <span>{t('Go to Points & Billing')}</span>
                                    </Link>
                                </Button>
                            )}
                            <Button type="button" variant="outline" onClick={() => router.post('/logout')}>
                                <LogOut className="h-4 w-4" />
                                <span>{t('Log out')}</span>
                            </Button>
                        </div>
                    </CardContent>
                </Card>
            </div>
        </AppLayout>
    );
}
