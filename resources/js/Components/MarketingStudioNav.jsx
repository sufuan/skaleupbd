import { Link } from '@inertiajs/react';
import {
    BarChart3,
    Megaphone,
    Tag,
    TrendingUp,
    Zap,
} from 'lucide-react';
import { t } from '@/lib/i18n';

const ITEMS = [
    { key: 'campaigns', label: 'Send SMS', href: '/marketing/sms', Icon: Megaphone },
    { key: 'coupons', label: 'Coupons', href: '/marketing/coupons', Icon: Tag },
    { key: 'automation', label: 'Automatic SMS', href: '/marketing', Icon: Zap },
    { key: 'growth', label: 'Sales Growth', href: '/marketing/growth', Icon: TrendingUp },
    { key: 'report', label: 'SMS Report', href: '/marketing/report', Icon: BarChart3 },
];

export default function MarketingStudioNav({ active = 'campaigns' }) {
    return (
        <nav aria-label={t('Marketing')} className="hrm-tabs" style={{ marginBottom: 4 }}>
            {ITEMS.map(({ key, label, href, Icon }) => (
                <Link
                    key={key}
                    href={href}
                    className={`hrm-tab${active === key ? ' act' : ''}`}
                >
                    <Icon size={15} strokeWidth={2} />
                    <span>{t(label)}</span>
                </Link>
            ))}
        </nav>
    );
}
