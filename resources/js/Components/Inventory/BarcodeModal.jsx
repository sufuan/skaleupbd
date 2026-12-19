import { useMemo, useState } from 'react';
import { Printer, QrCode, X } from 'lucide-react';
import Barcode128 from '@/Components/Barcode128';
import { CopyButton } from '@/Pages/Orders/ui';
import { t } from '@/lib/i18n';
import { tk, toLocaleDigits } from '@/lib/money';
import { normalizeBarcodeValue } from '@/Pages/Inventory/inventoryHelpers';

export default function BarcodeModal({ product, variants = [], businessName = 'Scalenow Bd', close }) {
    const variantOptions = useMemo(() => ([
        {
            key: 'base',
            label: `${product.name} (${t('Base SKU')})`,
            sku: product.sku,
            barcode: normalizeBarcodeValue(product.barcode, product.sku),
            price: product.price,
        },
        ...(variants || []).map((v) => ({
            key: `v-${v.id}`,
            label: `${v.name} (${v.sku || product.sku})`,
            sku: v.sku || product.sku,
            barcode: normalizeBarcodeValue(v.barcode, v.sku || product.sku),
            price: v.price ?? product.price,
        })),
    ]), [product, variants]);

    const [selectedKey, setSelectedKey] = useState('base');
    const [qty, setQty] = useState(6);
    const [showPrice, setShowPrice] = useState(true);
    const [showShop, setShowShop] = useState(true);

    const chosen = variantOptions.find((o) => o.key === selectedKey) || variantOptions[0];
    const safeQty = Math.max(1, Math.min(40, Math.floor(Number(qty) || 1)));

    return (
        <div className="overlay inv-barcode-overlay" onClick={close}>
            <div className="modal sn-modal inv-barcode-modal" style={{ maxWidth: 680, width: '94vw', padding: 0 }} onClick={(e) => e.stopPropagation()}>
                <div className="sn-modal-head no-print">
                    <div className="flex items-center gap-2">
                        <span className="inv-modal-ic"><QrCode size={17} aria-hidden="true" /></span>
                        <div>
                            <h3 className="sn-modal-title">{t('Print Barcode Labels')}</h3>
                            <div className="sn-modal-sub">{product.name}</div>
                        </div>
                    </div>
                    <button type="button" className="sn-icon-btn" onClick={close} aria-label={t('Close')}>
                        <X size={16} aria-hidden="true" />
                    </button>
                </div>

                <div className="sn-modal-body space-y-4">
                    <div className="inv-bc-controls no-print">
                        {variantOptions.length > 1 && (
                            <div className="inv-field">
                                <label className="inv-label">{t('Product / Variant')}</label>
                                <select className="sn-select" value={selectedKey} onChange={(e) => setSelectedKey(e.target.value)}>
                                    {variantOptions.map((o) => (
                                        <option key={o.key} value={o.key}>{o.label}</option>
                                    ))}
                                </select>
                            </div>
                        )}
                        <div className="inv-bc-ctrl-row">
                            <div className="inv-field" style={{ maxWidth: 130 }}>
                                <label className="inv-label">{t('Label Qty')}</label>
                                <input
                                    className="sn-input"
                                    type="number"
                                    min="1"
                                    max="40"
                                    value={qty}
                                    onChange={(e) => setQty(e.target.value)}
                                />
                            </div>
                            <div className="inv-field" style={{ flex: 1, minWidth: 160 }}>
                                <label className="inv-label">{t('Barcode Value')}</label>
                                <div className="inv-bc-code-chip">
                                    <span className="sn-num inv-mono">{chosen.barcode || '—'}</span>
                                    <CopyButton value={chosen.barcode} label={t('Copy barcode')} compact />
                                </div>
                            </div>
                        </div>
                        <div className="inv-bc-toggles">
                            <label className="inv-chk-lbl">
                                <input type="checkbox" checked={showShop} onChange={(e) => setShowShop(e.target.checked)} />
                                <span>{t('Show Store Name')}</span>
                            </label>
                            <label className="inv-chk-lbl">
                                <input type="checkbox" checked={showPrice} onChange={(e) => setShowPrice(e.target.checked)} />
                                <span>{t('Show Selling Price')}</span>
                            </label>
                        </div>
                    </div>

                    <div className="inv-bc-preview-wrap">
                        <div className="inv-bc-preview-lbl no-print">
                            {t('Label Preview')} ({toLocaleDigits(safeQty)} {t('labels')})
                        </div>
                        <div className="inv-bc-sheet">
                            {Array.from({ length: safeQty }).map((_, i) => (
                                <div key={i} className="inv-bc-tag">
                                    {showShop && <div className="inv-bc-shop">{businessName}</div>}
                                    <div className="inv-bc-name">{chosen.key === 'base' ? product.name : `${product.name} · ${chosen.label.split(' (')[0]}`}</div>
                                    <div className="inv-bc-bars">
                                        <Barcode128 value={chosen.barcode} height={34} />
                                    </div>
                                    <div className="inv-bc-meta">
                                        <span className="sn-num">{chosen.sku}</span>
                                        {showPrice && <b className="sn-num">{tk(chosen.price)}</b>}
                                    </div>
                                </div>
                            ))}
                        </div>
                    </div>
                </div>

                <div className="sn-modal-foot no-print">
                    <button type="button" className="sn-btn" onClick={close}>{t('Close')}</button>
                    <button type="button" className="sn-btn pri" onClick={() => window.print()}>
                        <Printer size={14} aria-hidden="true" />
                        <span>{t('Print Labels')}</span>
                    </button>
                </div>
            </div>
        </div>
    );
}
