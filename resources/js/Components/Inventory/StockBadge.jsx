import { AlertTriangle, CheckCircle2, MinusCircle, XOctagon } from 'lucide-react';
import { t } from '@/lib/i18n';
import { toLocaleDigits } from '@/lib/money';
import { getStockHealth } from '@/Pages/Inventory/inventoryHelpers';

export default function StockBadge({ item, showIcon = true, compact = false }) {
    const h = getStockHealth(item);

    const Icon = h.state === 'out' || h.state === 'negative'
        ? XOctagon
        : (h.state === 'critical' || h.state === 'low')
            ? AlertTriangle
            : h.state === 'healthy'
                ? CheckCircle2
                : MinusCircle;

    const text = h.state === 'out'
        ? `${t('Out of Stock')} · ${toLocaleDigits(0)}`
        : h.state === 'negative'
            ? `${t('Negative')} · ${toLocaleDigits(h.available)}`
            : h.state === 'critical'
                ? `${t('Critical')} · ${toLocaleDigits(h.available)}`
                : h.state === 'low'
                    ? `${t('Low Stock')} · ${toLocaleDigits(h.available)}`
                    : h.state === 'untracked'
                        ? t('Untracked')
                        : `${toLocaleDigits(h.available)} ${t('in stock')}`;

    return (
        <span className={`inv-stock-badge is-${h.state} ${compact ? 'is-sm' : ''}`}>
            {showIcon && <Icon size={compact ? 11 : 12} strokeWidth={2.4} aria-hidden="true" />}
            <span>{text}</span>
        </span>
    );
}
