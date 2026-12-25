import { Link } from '@inertiajs/react';
import {
    BarChart3,
    Megaphone,
    Tag,
    TrendingUp,
    Zap,
} from 'lucide-react';

const ITEMS = [
    { key: 'campaigns', label: 'SMS পাঠান', href: '/marketing/sms', Icon: Megaphone },
    { key: 'coupons', label: 'কুপন', href: '/marketing/coupons', Icon: Tag },
    { key: 'automation', label: 'অটোমেটিক SMS', href: '/marketing', Icon: Zap },
    { key: 'growth', label: 'বিক্রি বাড়ান', href: '/marketing/growth', Icon: TrendingUp },
    { key: 'report', label: 'রিপোর্ট', href: '/marketing/report', Icon: BarChart3 },
];

export default function MarketingStudioNav({ active = 'campaigns' }) {
    return (
        <nav
            aria-label="Marketing menu"
            style={{
                display: 'flex',
                gap: 6,
                flexWrap: 'wrap',
                marginBottom: 16,
                padding: 4,
                background: '#F5F3F7',
                borderRadius: 12,
                border: '1px solid #E8E1EE',
            }}
        >
            {ITEMS.map(({ key, label, href, Icon }) => {
                const isActive = active === key;
                return (
                    <Link
                        key={key}
                        href={href}
                        style={{
                            display: 'inline-flex',
                            alignItems: 'center',
                            gap: 6,
                            padding: '8px 14px',
                            borderRadius: 9,
                            fontSize: 13.5,
                            fontWeight: isActive ? 700 : 500,
                            textDecoration: 'none',
                            background: isActive ? '#411550' : 'transparent',
                            color: isActive ? '#FFFFFF' : '#411550',
                            transition: 'all 0.15s ease',
                        }}
                    >
                        <Icon size={15} strokeWidth={2} />
                        <span>{label}</span>
                    </Link>
                );
            })}
        </nav>
    );
}
