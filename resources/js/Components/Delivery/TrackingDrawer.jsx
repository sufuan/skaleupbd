import { Link, router } from '@inertiajs/react';
import { Check, Clock, ExternalLink, MapPin, Printer, RefreshCw, Truck, XCircle } from 'lucide-react';
import { Drawer, Money, Button } from '@/Components/UI/DesignSystem';
import { CopyButton, StatusPill } from '@/Pages/Orders/ui';
import { CourierChip } from './CourierBadge';
import { buildTrackingTimeline, resolveEffectiveParcelStatus } from '@/Pages/Delivery/deliveryHelpers';
import { t } from '@/lib/i18n';
import { toLocaleDigits } from '@/lib/money';

export default function TrackingDrawer({ parcel, onClose }) {
    if (!parcel) {
        return <Drawer open={false} onClose={onClose} title="" />;
    }

    const resolved = resolveEffectiveParcelStatus(parcel);
    const steps = buildTrackingTimeline(parcel);
    const trackingCode = parcel.tracking_id || parcel.consignment_id || '';

    const stepIcon = (step) => {
        if (step.tone === 'bad') return <XCircle size={13} strokeWidth={2.2} />;
        if (step.done) return <Check size={13} strokeWidth={2.5} />;
        if (step.active) return <Truck size={12} strokeWidth={2.2} />;
        return <Clock size={12} strokeWidth={2} />;
    };

    return (
        <Drawer
            open={Boolean(parcel)}
            onClose={onClose}
            title={`${t('Tracking Timeline')} — ${parcel.invoice}`}
            subtitle={`${parcel.customer_name || ''} · ${parcel.district || ''}`}
            footer={(
                <>
                    <a
                        href={`/orders/${parcel.id}/packing-slip`}
                        target="_blank"
                        rel="noreferrer"
                        className="sn-btn sn-btn-sm"
                    >
                        <Printer size={14} aria-hidden="true" />
                        <span>{t('Print Slip')}</span>
                    </a>
                    <Link href={`/orders/${parcel.id}`} className="sn-btn sn-btn-sm">
                        <ExternalLink size={14} aria-hidden="true" />
                        <span>{t('Order Details')}</span>
                    </Link>
                    <Button
                        variant="primary"
                        size="sm"
                        onClick={() => router.post(`/delivery/${parcel.id}/force-check`, {}, { preserveScroll: true })}
                    >
                        <RefreshCw size={13} aria-hidden="true" />
                        <span>{t('Sync Status')}</span>
                    </Button>
                </>
            )}
        >
            <div className="space-y-4">
                {/* Summary Header Box */}
                <div className="rounded-[12px] border border-[var(--line)] bg-[var(--track-bg)] p-3.5 space-y-3">
                    <div className="flex flex-wrap items-center justify-between gap-2">
                        <CourierChip name={parcel.courier_label || parcel.courier} />
                        <div className="flex flex-wrap items-center gap-1.5">
                            <StatusPill status={resolved.effectiveStatus} />
                            {resolved.autoResolved && (
                                <span className="dlv-auto-tag">{t('Auto-synced')}</span>
                            )}
                        </div>
                    </div>

                    <div className="grid grid-cols-2 gap-2.5 pt-2 border-t border-[var(--line)]">
                        <div className="min-w-0">
                            <div className="text-[11px] font-bold uppercase tracking-wide text-[var(--mut)]">{t('Tracking ID')}</div>
                            <div className="mt-0.5 flex items-center gap-1.5">
                                <span className="sn-mono text-[13px] font-bold text-[var(--ink)] truncate">
                                    {trackingCode || '—'}
                                </span>
                                {trackingCode && <CopyButton value={trackingCode} label={t('Copy Tracking ID')} compact />}
                            </div>
                        </div>
                        <div className="text-right">
                            <div className="text-[11px] font-bold uppercase tracking-wide text-[var(--mut)]">{t('COD Amount')}</div>
                            <div className="mt-0.5 text-[15px] font-extrabold text-[var(--ink)]">
                                <Money value={parcel.cod} />
                            </div>
                        </div>
                    </div>

                    {(parcel.address || parcel.customer_phone) && (
                        <div className="pt-2 border-t border-[var(--line)] flex flex-col gap-1 text-[12px] text-[var(--mut)]">
                            {parcel.customer_phone && (
                                <div className="flex items-center justify-between gap-2">
                                    <span>{t('Customer')}: <strong className="text-[var(--ink)]">{parcel.customer_name}</strong></span>
                                    <span className="ord-phone-row">
                                        <span className="sn-mono">{toLocaleDigits(parcel.customer_phone)}</span>
                                        <CopyButton value={parcel.customer_phone} label={t('Copy phone')} compact />
                                    </span>
                                </div>
                            )}
                            {parcel.address && (
                                <div className="flex items-start gap-1.5">
                                    <MapPin size={13} className="mt-0.5 shrink-0" aria-hidden="true" />
                                    <span>{parcel.address}</span>
                                </div>
                            )}
                        </div>
                    )}
                </div>

                {/* Vertical Chronological Timeline */}
                <div>
                    <div className="text-[11.5px] font-bold uppercase tracking-wide text-[var(--mut)] mb-2">
                        {t('Delivery Milestones')}
                    </div>
                    <div className="dlv-timeline">
                        {steps.map((step, idx) => (
                            <div key={step.key} className={`dlv-tl-step is-${step.tone}`}>
                                <div className="dlv-tl-rail">
                                    <span className="dlv-tl-dot" aria-hidden="true">{stepIcon(step)}</span>
                                    {idx < steps.length - 1 && <span className="dlv-tl-line" aria-hidden="true" />}
                                </div>
                                <div className="dlv-tl-body">
                                    <div className="dlv-tl-head">
                                        <span className="dlv-tl-title">{t(step.title)}</span>
                                        {step.time && <span className="dlv-tl-time sn-num">{toLocaleDigits(step.time)}</span>}
                                    </div>
                                    {step.subtitle && <div className="dlv-tl-sub">{step.subtitle}</div>}
                                </div>
                            </div>
                        ))}
                    </div>
                </div>
            </div>
        </Drawer>
    );
}
