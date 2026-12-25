import { Link } from '@inertiajs/react';
import {
    BarChart3,
    LayoutDashboard,
    Megaphone,
    Tag,
    TrendingUp,
    Users,
    Zap,
} from 'lucide-react';

const ITEMS = [
    { key: 'overview', label: 'ওভারভিউ', href: '/marketing/overview', Icon: LayoutDashboard },
    { key: 'customers', label: 'কাস্টমার', href: '/marketing/customers', Icon: Users },
    { key: 'campaigns', label: 'ক্যাম্পেইন', href: '/marketing/sms', Icon: Megaphone },
    { key: 'coupons', label: 'কুপন', href: '/marketing/coupons', Icon: Tag },
    { key: 'automation', label: 'অটোমেশন', href: '/marketing', Icon: Zap },
    { key: 'report', label: 'রিপোর্ট', href: '/marketing/report', Icon: BarChart3 },
    { key: 'growth', label: 'বিক্রি বাড়ান', href: '/marketing/growth', Icon: TrendingUp },
];

export default function MarketingStudioNav({ active = 'overview' }) {
    return (
        <nav
            aria-label="Marketing Studio sections"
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
                            padding: '7px 12px',
                            borderRadius: 9,
                            fontSize: 13,
                            fontWeight: isActive ? 700 : 500,
                            textDecoration: 'none',
                            background: isActive ? '#411550' : 'transparent',
                            color: isActive ? '#FFFFFF' : '#411550',
                            transition: 'all 0.15s ease',
                        }}
                    >
                        <Icon size={14} strokeWidth={2} />
                        <span>{label}</span>
                    </Link>
                );
            })}
        </nav>
    );
}
