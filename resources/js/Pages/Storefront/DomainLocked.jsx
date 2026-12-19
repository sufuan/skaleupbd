import { Link } from '@inertiajs/react';
import { Lock } from 'lucide-react';
import { t } from '@/lib/i18n';

/** Rule 2 lock banner: shown on Storefront pages until the seller's
 *  first pack payment is confirmed. */
export default function DomainLocked() {
    return (
        <div className="sf-lock-banner" role="status">
            <div className="sf-lock-icon" aria-hidden="true">
                <Lock size={16} strokeWidth={2} />
            </div>
            <div className="sf-lock-copy">
                {t('Your shop address unlocks after your first pack payment is confirmed.')}
            </div>
            <Link className="sn-btn sn-btn-primary sn-btn-sm" href="/billing">
                {t('Go to Points & Billing')}
            </Link>
        </div>
    );
}
