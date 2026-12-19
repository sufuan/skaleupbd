import { getCourierBrand } from '@/Pages/Delivery/deliveryHelpers';
import { t } from '@/lib/i18n';

/**
 * Shared Courier logo + name chip for Delivery, Settings, and Reports.
 * Renders local /images/courier/*.webp logos when available, falling back
 * to a brand-colored monogram badge (e.g. "PF" for Paperfly).
 */
export function CourierChip({ name, label, compact = false, showLabel = true, className = '' }) {
    const raw = label || name || '';
    if (!raw) {
        return <span className="mut sm">—</span>;
    }
    const brand = getCourierBrand(name || label);
    const displayLabel = label || brand.label;

    return (
        <span className={`dlv-courier-chip ${compact ? 'is-sm' : ''} ${className}`.trim()}>
            <span
                className="dlv-courier-logo"
                style={{ '--cb-color': brand.color }}
                aria-hidden="true"
            >
                {brand.logo ? (
                    <img src={brand.logo} alt="" loading="lazy" />
                ) : (
                    <span>{brand.monogram}</span>
                )}
            </span>
            {showLabel && (
                <span className="dlv-courier-name">{t(displayLabel)}</span>
            )}
        </span>
    );
}
