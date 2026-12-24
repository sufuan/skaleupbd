import { useEffect, useRef, useState } from 'react';
import { useForm } from '@inertiajs/react';
import {
    Check,
    FileText,
    MessageSquareText,
    Printer,
    Receipt,
    RotateCcw,
    Tag,
    Truck,
} from 'lucide-react';
import Barcode128 from '@/Components/Barcode128';
import { t } from '@/lib/i18n';
import { toLocaleDigits } from '@/lib/money';
import { previewSmsTemplate } from '@/lib/step14Modules';

const TABS = [
    { id: 'invoice', label: 'Invoice', icon: FileText },
    { id: 'sticker', label: 'Sticker', icon: Tag },
    { id: 'voucher', label: 'Purchase Voucher', icon: Receipt },
    { id: 'label', label: 'Shipping Label', icon: Truck },
    { id: 'message', label: 'Message SMS', icon: MessageSquareText },
];

const PAPER_CATALOG = {
    a4: { label: 'A4 Full Page', dims: '210 × 297 mm', printer: 'Laser / Inkjet', ratio: 'wide', sheetW: 36, sheetH: 48 },
    a5: { label: 'A5 Half Page', dims: '148 × 210 mm', printer: 'Laser / Inkjet', ratio: 'medium', sheetW: 32, sheetH: 42 },
    thermal: { label: 'Label 4.5 × 3.5"', dims: '115 × 89 mm', printer: 'Thermal Label', ratio: 'label', sheetW: 42, sheetH: 32 },
    label: { label: 'Courier Label 100 × 150mm', dims: '100 × 150 mm', printer: 'Thermal Label', ratio: 'label', sheetW: 32, sheetH: 46 },
    t80: { label: 'Thermal Roll 80mm', dims: '80 mm roll', printer: 'POS Thermal', ratio: 'roll80', sheetW: 26, sheetH: 46 },
    t58: { label: 'Thermal Roll 58mm', dims: '58 mm roll', printer: 'POS Thermal', ratio: 'roll58', sheetW: 20, sheetH: 46 },
};

const DEFAULT_REMINDER = 'Dear {name}, your order {invoice} (total ৳{amount}) from {shop} is confirmed and being prepared for delivery.';
const DEFAULT_ADVANCE = 'Dear {name}, please send ৳{advance} advance to confirm your order {invoice} with {shop}.';
const DEFAULT_POS_DUE = 'প্রিয় {name}, {shop}-এ আপনার ইনভয়েস {invoice}-এ ৳{due} বাকি রয়েছে। অনুগ্রহ করে পরিশোধ করুন। যোগাযোগ: {phone}';

function smsStats(text) {
    const str = String(text || '');
    const chars = str.length;
    const isUnicode = /[^\x00-\x7F]/.test(str);
    const singleLimit = isUnicode ? 70 : 160;
    const multiLimit = isUnicode ? 67 : 153;
    const segments = chars === 0 ? 0 : chars <= singleLimit ? 1 : Math.ceil(chars / multiLimit);
    return { chars, segments, encoding: isUnicode ? 'Unicode' : 'GSM-7', singleLimit };
}

function PaperPicker({ value, options, onChange }) {
    return (
        <div className="setx-tpl-papers" role="radiogroup">
            {options.map((key) => {
                const meta = PAPER_CATALOG[key] || PAPER_CATALOG.a4;
                const active = value === key;
                return (
                    <button
                        key={key}
                        type="button"
                        role="radio"
                        aria-checked={active}
                        className={`setx-tpl-paper-card ${active ? 'is-act' : ''}`}
                        onClick={() => onChange(key)}
                    >
                        <div className="setx-tpl-paper-thumb">
                            <span
                                className="setx-tpl-paper-mini"
                                style={{ width: meta.sheetW, height: meta.sheetH }}
                            />
                        </div>
                        <div className="setx-tpl-paper-meta">
                            <div className="b" style={{ fontSize: 12.5 }}>{t(meta.label)}</div>
                            <div className="sm mut">{meta.dims}</div>
                            <div className="sm mut" style={{ fontSize: 11 }}>{t(meta.printer)}</div>
                        </div>
                        {active && (
                            <span className="setx-tpl-paper-check" aria-hidden="true">
                                <Check size={12} strokeWidth={2.5} />
                            </span>
                        )}
                    </button>
                );
            })}
        </div>
    );
}

function LiveDocumentPreview({ kind, sizeKey, form, shop, previewRef }) {
    const meta = PAPER_CATALOG[sizeKey] || PAPER_CATALOG.a4;
    const isRoll = sizeKey === 't80' || sizeKey === 't58';
    const isNarrow = sizeKey === 't58';
    const shopName = shop.name || 'Scalenow Bd';
    const shopPhone = shop.mobile || '01712-345678';
    const shopAddress = shop.address || 'House 12, Road 4, Dhanmondi, Dhaka';

    const sheetWidth = isNarrow ? 236 : isRoll ? 276 : (sizeKey === 'label' || sizeKey === 'thermal') ? 320 : 410;

    return (
        <div className="setx-tpl-canvas">
            <div className="setx-tpl-canvas-bar">
                <div>
                    <div className="b" style={{ fontSize: 13 }}>{t('Live Print Preview')}</div>
                    <div className="sm mut">{t(meta.label)} · {meta.dims}</div>
                </div>
                <button
                    type="button"
                    className="btn"
                    onClick={() => {
                        if (!previewRef.current) return;
                        const html = previewRef.current.outerHTML;
                        const frame = document.createElement('iframe');
                        frame.style.position = 'fixed';
                        frame.style.right = '0';
                        frame.style.bottom = '0';
                        frame.style.width = '0';
                        frame.style.height = '0';
                        frame.style.border = '0';
                        document.body.appendChild(frame);
                        const doc = frame.contentWindow?.document;
                        if (doc) {
                            doc.open();
                            doc.write(`<!doctype html><html><head><title>Print Test</title><style>body{margin:16px;font-family:system-ui,-apple-system,sans-serif;color:#111827;background:#fff}.setx-doc-sheet{margin:0 auto;box-shadow:none !important;border:1px solid #d4d4d8 !important}</style></head><body>${html}</body></html>`);
                            doc.close();
                            setTimeout(() => {
                                frame.contentWindow?.focus();
                                frame.contentWindow?.print();
                                setTimeout(() => frame.remove(), 1200);
                            }, 180);
                        }
                    }}
                >
                    <Printer size={14} strokeWidth={1.9} />
                    <span>{t('Print Test')}</span>
                </button>
            </div>

            <div className="setx-tpl-stage-wrap">
                <div
                    ref={previewRef}
                    className={`setx-doc-sheet ${isRoll ? 'is-roll' : ''}`}
                    style={{ maxWidth: sheetWidth }}
                    data-testid={`template-preview-${kind}`}
                >
                    {kind === 'invoice' && (
                        <>
                            <div className="setx-doc-head" style={{ flexDirection: isRoll ? 'column' : 'row' }}>
                                <div>
                                    {form.invoice_show_logo && shop.logo && (
                                        <img src={shop.logo} alt={shopName} style={{ maxHeight: 28, maxWidth: 100, objectFit: 'contain', marginBottom: 4, display: 'block' }} />
                                    )}
                                    <div style={{ fontWeight: 800, fontSize: isNarrow ? 13 : 15, color: '#09090b' }}>{shopName}</div>
                                    <div style={{ fontSize: 10.5, color: '#52525b', marginTop: 1 }}>{shopAddress}</div>
                                    {form.invoice_show_phone && (
                                        <div style={{ fontSize: 10.5, color: '#52525b', fontFamily: 'monospace' }}>{t('Phone')}: {shopPhone}</div>
                                    )}
                                    {form.invoice_header_note && (
                                        <div style={{ fontSize: 10, fontWeight: 600, color: '#18181b', marginTop: 4 }}>{form.invoice_header_note}</div>
                                    )}
                                </div>
                                <div style={{ textAlign: isRoll ? 'left' : 'right' }}>
                                    <div style={{ fontSize: 10, fontWeight: 800, letterSpacing: '0.08em', color: '#52525b' }}>INVOICE</div>
                                    <div style={{ fontSize: 13, fontWeight: 800, fontFamily: 'monospace', color: '#09090b' }}>#OB-1042</div>
                                    <div style={{ fontSize: 10, color: '#71717a' }}>24 Dec 2026</div>
                                </div>
                            </div>

                            <div className="setx-doc-box">
                                <div style={{ fontSize: 9.5, fontWeight: 700, textTransform: 'uppercase', color: '#71717a' }}>{t('Bill & Ship To')}</div>
                                <div style={{ fontSize: 12, fontWeight: 700, color: '#09090b' }}>Rahim Ahmed</div>
                                <div style={{ fontSize: 10.5, fontFamily: 'monospace', color: '#18181b' }}>01711-000123</div>
                                <div style={{ fontSize: 10.5, color: '#52525b' }}>House 14, Sector 7, Uttara, Dhaka</div>
                            </div>

                            <table className="setx-doc-tbl">
                                <thead>
                                    <tr>
                                        <th>{t('Item')}</th>
                                        <th style={{ textAlign: 'center' }}>{t('Qty')}</th>
                                        <th style={{ textAlign: 'right' }}>{t('Total')}</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <tr>
                                        <td>
                                            <div style={{ fontWeight: 600 }}>Cotton Panjabi (Blue, L)</div>
                                            {form.invoice_show_sku && <div style={{ fontSize: 9.5, fontFamily: 'monospace', color: '#71717a' }}>SKU: PNJ-BLU-L</div>}
                                        </td>
                                        <td style={{ textAlign: 'center' }}>1</td>
                                        <td style={{ textAlign: 'right', fontWeight: 700 }}>৳1,250</td>
                                    </tr>
                                    <tr>
                                        <td>
                                            <div style={{ fontWeight: 600 }}>Leather Wallet</div>
                                            {form.invoice_show_sku && <div style={{ fontSize: 9.5, fontFamily: 'monospace', color: '#71717a' }}>SKU: WLT-BRN-01</div>}
                                        </td>
                                        <td style={{ textAlign: 'center' }}>1</td>
                                        <td style={{ textAlign: 'right', fontWeight: 700 }}>৳650</td>
                                    </tr>
                                </tbody>
                            </table>

                            <div className="setx-doc-totals">
                                <div><span>{t('Subtotal')}</span><span>৳1,900</span></div>
                                <div><span>{t('Delivery')}</span><span>৳60</span></div>
                                <div className="is-grand"><span>{t('COD Due')}</span><span>৳1,960</span></div>
                            </div>

                            {form.invoice_show_barcode && (
                                <div className="setx-doc-barcode">
                                    <Barcode128 value="OB-1042" height={26} />
                                    <span>OB-1042</span>
                                </div>
                            )}

                            <div className="setx-doc-foot">
                                {form.invoice_footer_note || `${t('Thank you for shopping with')} ${shopName}.`}
                            </div>
                        </>
                    )}

                    {(kind === 'sticker' || kind === 'label') && (
                        <>
                            <div className="setx-doc-head">
                                <div>
                                    <div style={{ fontWeight: 800, fontSize: 13.5, color: '#09090b' }}>{shopName}</div>
                                    {form.label_show_phone && (
                                        <div style={{ fontSize: 10.5, fontFamily: 'monospace', color: '#52525b' }}>{shopPhone}</div>
                                    )}
                                </div>
                                <div style={{ textAlign: 'right' }}>
                                    <span style={{ display: 'inline-block', padding: '2px 7px', borderRadius: 4, background: '#411550', color: '#fff', fontSize: 10, fontWeight: 700 }}>
                                        STEADFAST
                                    </span>
                                    <div style={{ fontSize: 10, fontFamily: 'monospace', color: '#52525b', marginTop: 2 }}>#OB-1042</div>
                                </div>
                            </div>

                            <div className="setx-doc-barcode" style={{ border: '1px solid #e4e4e7', borderRadius: 6, padding: '6px 4px', margin: '8px 0' }}>
                                <Barcode128 value="SF-89041234" height={32} />
                                <span>SF-89041234</span>
                            </div>

                            <div className="setx-doc-box" style={{ borderColor: '#18181b' }}>
                                <div style={{ fontSize: 9.5, fontWeight: 700, textTransform: 'uppercase', color: '#71717a' }}>{t('Deliver To')}</div>
                                <div style={{ fontSize: 13, fontWeight: 800, color: '#09090b' }}>Rahim Ahmed</div>
                                <div style={{ fontSize: 12, fontWeight: 700, fontFamily: 'monospace', color: '#09090b' }}>01711-000123</div>
                                <div style={{ fontSize: 10.5, color: '#3f3f46', marginTop: 2 }}>House 14, Sector 7, Uttara, Dhaka</div>
                            </div>

                            {form.label_show_cod && (
                                <div style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'center', padding: '7px 10px', borderRadius: 6, background: '#411550', color: '#fff', marginBottom: 8 }}>
                                    <span style={{ fontSize: 10, fontWeight: 700, textTransform: 'uppercase' }}>{t('Cash on Delivery')}</span>
                                    <strong style={{ fontSize: 14 }}>৳1,960</strong>
                                </div>
                            )}

                            {form.label_show_items && (
                                <table className="setx-doc-tbl">
                                    <thead>
                                        <tr>
                                            <th>{t('Items to Pack')}</th>
                                            <th style={{ textAlign: 'right' }}>{t('Qty')}</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <tr><td>Cotton Panjabi (Blue, L)</td><td style={{ textAlign: 'right', fontWeight: 700 }}>×1</td></tr>
                                        <tr><td>Leather Wallet</td><td style={{ textAlign: 'right', fontWeight: 700 }}>×1</td></tr>
                                    </tbody>
                                </table>
                            )}

                            <div className="setx-doc-foot">
                                <div><strong>{t('Return')}:</strong> {shopName}, {shopAddress}</div>
                                {form.label_footer_note && <div style={{ marginTop: 2 }}>{form.label_footer_note}</div>}
                            </div>
                        </>
                    )}

                    {kind === 'voucher' && (
                        <>
                            <div className="setx-doc-head">
                                <div>
                                    <div style={{ fontWeight: 800, fontSize: 15, color: '#09090b' }}>{shopName}</div>
                                    <div style={{ fontSize: 10.5, color: '#52525b' }}>{shopAddress}</div>
                                    <div style={{ fontSize: 10.5, fontFamily: 'monospace', color: '#52525b' }}>{shopPhone}</div>
                                </div>
                                <div style={{ textAlign: 'right' }}>
                                    <div style={{ fontSize: 10.5, fontWeight: 800, letterSpacing: '0.07em', color: '#09090b' }}>PURCHASE VOUCHER</div>
                                    <div style={{ fontSize: 12, fontFamily: 'monospace', fontWeight: 700 }}>#PO-208</div>
                                    <div style={{ fontSize: 10, color: '#71717a' }}>24 Dec 2026</div>
                                </div>
                            </div>

                            <div className="setx-doc-box">
                                <div style={{ fontSize: 9.5, fontWeight: 700, textTransform: 'uppercase', color: '#71717a' }}>{t('Supplier')}</div>
                                <div style={{ fontSize: 12, fontWeight: 700, color: '#09090b' }}>Bengal Fabrics Wholesale</div>
                                <div style={{ fontSize: 10.5, fontFamily: 'monospace', color: '#52525b' }}>01819-223344</div>
                            </div>

                            <table className="setx-doc-tbl">
                                <thead>
                                    <tr>
                                        <th>{t('Product')}</th>
                                        <th style={{ textAlign: 'center' }}>{t('Qty')}</th>
                                        <th style={{ textAlign: 'right' }}>{t('Total')}</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <tr><td>Cotton Panjabi Fabric (Blue)</td><td style={{ textAlign: 'center' }}>20</td><td style={{ textAlign: 'right', fontWeight: 700 }}>৳14,000</td></tr>
                                    <tr><td>Leather Wallet Box</td><td style={{ textAlign: 'center' }}>15</td><td style={{ textAlign: 'right', fontWeight: 700 }}>৳5,250</td></tr>
                                </tbody>
                            </table>

                            <div className="setx-doc-totals">
                                <div><span>{t('Total')}</span><span>৳19,250</span></div>
                                <div><span>{t('Paid')}</span><span>৳15,000</span></div>
                                <div className="is-grand"><span>{t('Due')}</span><span>৳4,250</span></div>
                            </div>

                            <div className="setx-doc-foot">
                                {form.voucher_footer_note || t('Checked and verified by store manager.')}
                            </div>
                        </>
                    )}
                </div>
            </div>
        </div>
    );
}

export default function TemplatesStudio({ m2 }) {
    const tpl = m2?.templates || {};
    const adv = m2?.advanced || {};
    const biz = m2?.business || {};

    const buildInitial = () => ({
        reminder: tpl.reminder || '',
        advance: tpl.advance || '',
        pos_due_reminder: tpl.pos_due_reminder || '',
        invoice_template: tpl.invoice_template || 'a4',
        slip_template: tpl.slip_template || 'a4',
        shipping_label_template: tpl.shipping_label_template || 'label',
        purchase_voucher_template: tpl.purchase_voucher_template || 'a4',
        invoice_show_sku: tpl.invoice_show_sku !== undefined ? Boolean(tpl.invoice_show_sku) : Boolean(adv.invoice_show_sku ?? true),
        invoice_show_logo: tpl.invoice_show_logo !== undefined ? Boolean(tpl.invoice_show_logo) : true,
        invoice_show_phone: tpl.invoice_show_phone !== undefined ? Boolean(tpl.invoice_show_phone) : true,
        invoice_show_barcode: tpl.invoice_show_barcode !== undefined ? Boolean(tpl.invoice_show_barcode) : true,
        invoice_header_note: tpl.invoice_header_note || '',
        invoice_footer_note: tpl.invoice_footer_note || '',
        label_show_items: tpl.label_show_items !== undefined ? Boolean(tpl.label_show_items) : true,
        label_show_cod: tpl.label_show_cod !== undefined ? Boolean(tpl.label_show_cod) : true,
        label_show_phone: tpl.label_show_phone !== undefined ? Boolean(tpl.label_show_phone) : true,
        label_footer_note: tpl.label_footer_note || '',
        voucher_footer_note: tpl.voucher_footer_note || '',
    });

    const form = useForm(buildInitial());
    useEffect(() => {
        form.setData(buildInitial());
    }, [m2?.templates]);

    const [tab, setTab] = useState('invoice');
    const previewRef = useRef(null);

    const shop = {
        name: biz.name || '',
        mobile: biz.mobile || '',
        address: biz.address || '',
        logo: biz.logo || '',
    };

    const insertVar = (field, token) => {
        const cur = form.data[field] || '';
        const sep = cur && !cur.endsWith(' ') ? ' ' : '';
        form.setData(field, `${cur}${sep}${token}`);
    };

    const remStats = smsStats(form.data.reminder || DEFAULT_REMINDER);
    const advStats = smsStats(form.data.advance || DEFAULT_ADVANCE);
    const posDueStats = smsStats(form.data.pos_due_reminder || DEFAULT_POS_DUE);

    return (
        <form
            className="card setx-card"
            onSubmit={(e) => {
                e.preventDefault();
                form.post('/settings/templates', { preserveScroll: true });
            }}
        >
            <div className="setx-ai-card-head">
                <div>
                    <h3>{t('Templates')}</h3>
                    <div className="card-sub">
                        {t('Configure print paper sizes, layout fields, custom notes and order SMS texts. Every change updates your live print sheets.')}
                    </div>
                </div>
                <button type="submit" className="btn pri" disabled={form.processing}>
                    {form.processing ? t('Saving...') : t('Save Changes')}
                </button>
            </div>

            <div className="setx-tabs" style={{ marginBottom: 16 }}>
                {TABS.map(({ id, label, icon: Icon }) => (
                    <button
                        type="button"
                        key={id}
                        className={`setx-tab ${tab === id ? 'act' : ''}`}
                        onClick={() => setTab(id)}
                    >
                        <Icon size={13.5} strokeWidth={1.9} />
                        <span>{t(label)}</span>
                    </button>
                ))}
            </div>

            {tab === 'invoice' && (
                <div className="setx-tpl-studio">
                    <div className="setx-tpl-controls">
                        <div className="frow">
                            <label className="fl">{t('Invoice Paper Size')}</label>
                            <PaperPicker
                                value={form.data.invoice_template}
                                options={['a4', 'a5', 'thermal', 't80', 't58']}
                                onChange={(v) => form.setData('invoice_template', v)}
                            />
                        </div>

                        <div className="rule-card">
                            <div className="b" style={{ marginBottom: 4 }}>{t('Invoice Layout Fields')}</div>
                            <div className="conn-row">
                                <div style={{ flex: 1 }}>
                                    <div className="b">{t('Show SKU on Invoice')}</div>
                                    <div className="sm mut">{t('Print each product SKU beside its name on order invoices.')}</div>
                                </div>
                                <button
                                    type="button"
                                    className={`switch ${form.data.invoice_show_sku ? 'on' : ''}`}
                                    aria-label="Show SKU on Invoice"
                                    onClick={() => form.setData('invoice_show_sku', !form.data.invoice_show_sku)}
                                />
                            </div>
                            <div className="conn-row">
                                <div style={{ flex: 1 }}>
                                    <div className="b">{t('Show Shop Logo')}</div>
                                    <div className="sm mut">{t('Display your shop logo at the top of printed invoices.')}</div>
                                </div>
                                <button
                                    type="button"
                                    className={`switch ${form.data.invoice_show_logo ? 'on' : ''}`}
                                    aria-label="Show Shop Logo"
                                    onClick={() => form.setData('invoice_show_logo', !form.data.invoice_show_logo)}
                                />
                            </div>
                            <div className="conn-row">
                                <div style={{ flex: 1 }}>
                                    <div className="b">{t('Show Shop Phone')}</div>
                                    <div className="sm mut">{t('Print your support phone number under the shop header.')}</div>
                                </div>
                                <button
                                    type="button"
                                    className={`switch ${form.data.invoice_show_phone ? 'on' : ''}`}
                                    aria-label="Show Shop Phone"
                                    onClick={() => form.setData('invoice_show_phone', !form.data.invoice_show_phone)}
                                />
                            </div>
                            <div className="conn-row" style={{ borderBottom: 'none', paddingBottom: 0 }}>
                                <div style={{ flex: 1 }}>
                                    <div className="b">{t('Show Order Barcode')}</div>
                                    <div className="sm mut">{t('Include a scannable Code-128 invoice barcode at the bottom.')}</div>
                                </div>
                                <button
                                    type="button"
                                    className={`switch ${form.data.invoice_show_barcode ? 'on' : ''}`}
                                    aria-label="Show Order Barcode"
                                    onClick={() => form.setData('invoice_show_barcode', !form.data.invoice_show_barcode)}
                                />
                            </div>
                        </div>

                        <div className="frow">
                            <label className="fl">{t('Header Note (optional)')}</label>
                            <input
                                className="inp"
                                value={form.data.invoice_header_note}
                                onChange={(e) => form.setData('invoice_header_note', e.target.value)}
                                placeholder={t('e.g. Original Customer Copy · Cash on Delivery')}
                                maxLength={200}
                            />
                        </div>
                        <div className="frow">
                            <label className="fl">{t('Footer Note / Return Policy (optional)')}</label>
                            <textarea
                                className="inp"
                                rows="2"
                                value={form.data.invoice_footer_note}
                                onChange={(e) => form.setData('invoice_footer_note', e.target.value)}
                                placeholder={t('e.g. Thank you for shopping with us. 7-day easy exchange with invoice.')}
                                maxLength={300}
                            />
                        </div>
                    </div>

                    <LiveDocumentPreview kind="invoice" sizeKey={form.data.invoice_template} form={form.data} shop={shop} previewRef={previewRef} />
                </div>
            )}

            {tab === 'sticker' && (
                <div className="setx-tpl-studio">
                    <div className="setx-tpl-controls">
                        <div className="frow">
                            <label className="fl">{t('Sticker / Packing Slip Paper Size')}</label>
                            <PaperPicker
                                value={form.data.slip_template}
                                options={['label', 't80', 'a5', 'a4']}
                                onChange={(v) => form.setData('slip_template', v)}
                            />
                        </div>

                        <div className="rule-card">
                            <div className="b" style={{ marginBottom: 4 }}>{t('Sticker & Label Content')}</div>
                            <div className="conn-row">
                                <div style={{ flex: 1 }}>
                                    <div className="b">{t('Show Item Checklist')}</div>
                                    <div className="sm mut">{t('Print ordered products and quantities for warehouse packing.')}</div>
                                </div>
                                <button
                                    type="button"
                                    className={`switch ${form.data.label_show_items ? 'on' : ''}`}
                                    aria-label="Show Item Checklist"
                                    onClick={() => form.setData('label_show_items', !form.data.label_show_items)}
                                />
                            </div>
                            <div className="conn-row">
                                <div style={{ flex: 1 }}>
                                    <div className="b">{t('Show COD Amount Box')}</div>
                                    <div className="sm mut">{t('Highlight the cash-on-delivery amount clearly for the rider.')}</div>
                                </div>
                                <button
                                    type="button"
                                    className={`switch ${form.data.label_show_cod ? 'on' : ''}`}
                                    aria-label="Show COD Amount Box"
                                    onClick={() => form.setData('label_show_cod', !form.data.label_show_cod)}
                                />
                            </div>
                            <div className="conn-row" style={{ borderBottom: 'none', paddingBottom: 0 }}>
                                <div style={{ flex: 1 }}>
                                    <div className="b">{t('Show Shop Phone')}</div>
                                    <div className="sm mut">{t('Include your hotline under the shop name on the parcel sticker.')}</div>
                                </div>
                                <button
                                    type="button"
                                    className={`switch ${form.data.label_show_phone ? 'on' : ''}`}
                                    aria-label="Show Label Shop Phone"
                                    onClick={() => form.setData('label_show_phone', !form.data.label_show_phone)}
                                />
                            </div>
                        </div>

                        <div className="frow">
                            <label className="fl">{t('Parcel Footer Instruction (optional)')}</label>
                            <input
                                className="inp"
                                value={form.data.label_footer_note}
                                onChange={(e) => form.setData('label_footer_note', e.target.value)}
                                placeholder={t('e.g. Handle with care. Call customer before delivery.')}
                                maxLength={200}
                            />
                        </div>
                    </div>

                    <LiveDocumentPreview kind="sticker" sizeKey={form.data.slip_template} form={form.data} shop={shop} previewRef={previewRef} />
                </div>
            )}

            {tab === 'label' && (
                <div className="setx-tpl-studio">
                    <div className="setx-tpl-controls">
                        <div className="frow">
                            <label className="fl">{t('Shipping Label Paper Size')}</label>
                            <PaperPicker
                                value={form.data.shipping_label_template}
                                options={['label', 't80', 'a5', 'a4']}
                                onChange={(v) => form.setData('shipping_label_template', v)}
                            />
                        </div>

                        <div className="rule-card">
                            <div className="b" style={{ marginBottom: 4 }}>{t('Shipping Label Options')}</div>
                            <div className="conn-row">
                                <div style={{ flex: 1 }}>
                                    <div className="b">{t('Show COD Amount Box')}</div>
                                    <div className="sm mut">{t('Print prominent COD amount or Prepaid badge on courier labels.')}</div>
                                </div>
                                <button
                                    type="button"
                                    className={`switch ${form.data.label_show_cod ? 'on' : ''}`}
                                    aria-label="Show COD Box on Label"
                                    onClick={() => form.setData('label_show_cod', !form.data.label_show_cod)}
                                />
                            </div>
                            <div className="conn-row" style={{ borderBottom: 'none', paddingBottom: 0 }}>
                                <div style={{ flex: 1 }}>
                                    <div className="b">{t('Show Item List on Label')}</div>
                                    <div className="sm mut">{t('Turn off for discreet packaging without item names on the outside.')}</div>
                                </div>
                                <button
                                    type="button"
                                    className={`switch ${form.data.label_show_items ? 'on' : ''}`}
                                    aria-label="Show Items on Label"
                                    onClick={() => form.setData('label_show_items', !form.data.label_show_items)}
                                />
                            </div>
                        </div>

                        <div className="frow">
                            <label className="fl">{t('Shipping Label Footer Note (optional)')}</label>
                            <input
                                className="inp"
                                value={form.data.label_footer_note}
                                onChange={(e) => form.setData('label_footer_note', e.target.value)}
                                placeholder={t('e.g. Open parcel in front of delivery rider.')}
                                maxLength={200}
                            />
                        </div>
                    </div>

                    <LiveDocumentPreview kind="label" sizeKey={form.data.shipping_label_template} form={form.data} shop={shop} previewRef={previewRef} />
                </div>
            )}

            {tab === 'voucher' && (
                <div className="setx-tpl-studio">
                    <div className="setx-tpl-controls">
                        <div className="frow">
                            <label className="fl">{t('Purchase Voucher Paper Size')}</label>
                            <PaperPicker
                                value={form.data.purchase_voucher_template}
                                options={['a4', 'a5', 't80']}
                                onChange={(v) => form.setData('purchase_voucher_template', v)}
                            />
                        </div>
                        <div className="frow">
                            <label className="fl">{t('Voucher Footer Note / Sign-off (optional)')}</label>
                            <textarea
                                className="inp"
                                rows="2"
                                value={form.data.voucher_footer_note}
                                onChange={(e) => form.setData('voucher_footer_note', e.target.value)}
                                placeholder={t('e.g. Checked & verified by store manager.')}
                                maxLength={300}
                            />
                        </div>
                    </div>

                    <LiveDocumentPreview kind="voucher" sizeKey={form.data.purchase_voucher_template} form={form.data} shop={shop} previewRef={previewRef} />
                </div>
            )}

            {tab === 'message' && (
                <div className="setx-ai-split">
                    <div className="rule-card" style={{ margin: 0 }}>
                        <div className="setx-ai-card-head" style={{ marginBottom: 8 }}>
                            <div>
                                <div className="b">{t('Order Reminder SMS')}</div>
                                <div className="sm mut">{t('Sent from an order to confirm or remind the customer.')}</div>
                            </div>
                            <button
                                type="button"
                                className="btn"
                                onClick={() => form.setData('reminder', DEFAULT_REMINDER)}
                            >
                                <RotateCcw size={13} />
                                <span>{t('Reset')}</span>
                            </button>
                        </div>

                        <div className="flex" style={{ gap: 6, flexWrap: 'wrap', marginBottom: 8 }}>
                            {['{name}', '{invoice}', '{amount}', '{shop}'].map((tok) => (
                                <button
                                    key={tok}
                                    type="button"
                                    className="setx-ai-chip"
                                    onClick={() => insertVar('reminder', tok)}
                                >
                                    {tok}
                                </button>
                            ))}
                        </div>

                        <textarea
                            className="inp"
                            rows="4"
                            value={form.data.reminder}
                            placeholder={DEFAULT_REMINDER}
                            onChange={(e) => form.setData('reminder', e.target.value)}
                        />
                        <div className="sm mut mt4">
                            {toLocaleDigits(remStats.chars)} {t('chars')} · {toLocaleDigits(remStats.segments)} {t('SMS segment')} ({remStats.encoding})
                        </div>

                        <div className="setx-sms-bubble mt12">
                            <div className="sm mut" style={{ fontWeight: 700, marginBottom: 4 }}>{t('Customer Phone Preview')}</div>
                            {previewSmsTemplate(form.data.reminder || DEFAULT_REMINDER, { shop: shop.name })}
                        </div>
                    </div>

                    <div className="rule-card" style={{ margin: 0 }}>
                        <div className="setx-ai-card-head" style={{ marginBottom: 8 }}>
                            <div>
                                <div className="b">{t('Advance Payment SMS')}</div>
                                <div className="sm mut">{t('Sent when requesting partial advance before dispatch.')}</div>
                            </div>
                            <button
                                type="button"
                                className="btn"
                                onClick={() => form.setData('advance', DEFAULT_ADVANCE)}
                            >
                                <RotateCcw size={13} />
                                <span>{t('Reset')}</span>
                            </button>
                        </div>

                        <div className="flex" style={{ gap: 6, flexWrap: 'wrap', marginBottom: 8 }}>
                            {['{name}', '{invoice}', '{advance}', '{shop}'].map((tok) => (
                                <button
                                    key={tok}
                                    type="button"
                                    className="setx-ai-chip"
                                    onClick={() => insertVar('advance', tok)}
                                >
                                    {tok}
                                </button>
                            ))}
                        </div>

                        <textarea
                            className="inp"
                            rows="4"
                            value={form.data.advance}
                            placeholder={DEFAULT_ADVANCE}
                            onChange={(e) => form.setData('advance', e.target.value)}
                        />
                        <div className="sm mut mt4">
                            {toLocaleDigits(advStats.chars)} {t('chars')} · {toLocaleDigits(advStats.segments)} {t('SMS segment')} ({advStats.encoding})
                        </div>

                        <div className="setx-sms-bubble mt12">
                            <div className="sm mut" style={{ fontWeight: 700, marginBottom: 4 }}>{t('Customer Phone Preview')}</div>
                            {previewSmsTemplate(form.data.advance || DEFAULT_ADVANCE, { shop: shop.name })}
                        </div>
                    </div>

                    <div className="rule-card" style={{ margin: 0, gridColumn: '1 / -1' }} data-testid="pos-due-sms-template-card">
                        <div className="setx-ai-card-head" style={{ marginBottom: 8 }}>
                            <div>
                                <div className="b">{t('POS Due Reminder SMS')}</div>
                                <div className="sm mut">{t('Sent from POS Orders to remind partially paid or unpaid counter customers about their remaining due.')}</div>
                            </div>
                            <button
                                type="button"
                                className="btn"
                                onClick={() => form.setData('pos_due_reminder', DEFAULT_POS_DUE)}
                            >
                                <RotateCcw size={13} />
                                <span>{t('Reset')}</span>
                            </button>
                        </div>

                        <div className="flex" style={{ gap: 6, flexWrap: 'wrap', marginBottom: 8 }}>
                            {['{name}', '{invoice}', '{due}', '{paid}', '{total}', '{shop}', '{phone}'].map((tok) => (
                                <button
                                    key={tok}
                                    type="button"
                                    className="setx-ai-chip"
                                    onClick={() => insertVar('pos_due_reminder', tok)}
                                >
                                    {tok}
                                </button>
                            ))}
                        </div>

                        <textarea
                            className="inp"
                            rows="3"
                            value={form.data.pos_due_reminder}
                            placeholder={DEFAULT_POS_DUE}
                            onChange={(e) => form.setData('pos_due_reminder', e.target.value)}
                        />
                        <div className="sm mut mt4">
                            {toLocaleDigits(posDueStats.chars)} {t('chars')} · {toLocaleDigits(posDueStats.segments)} {t('SMS segment')} ({posDueStats.encoding})
                        </div>

                        <div className="setx-sms-bubble mt12">
                            <div className="sm mut" style={{ fontWeight: 700, marginBottom: 4 }}>{t('Customer Phone Preview')}</div>
                            {previewSmsTemplate(form.data.pos_due_reminder || DEFAULT_POS_DUE, {
                                name: 'Rahim Ahmed',
                                invoice: 'OB325',
                                due: '950',
                                paid: '500',
                                total: '1,450',
                                shop: shop.name || 'Scalenow Bd',
                                phone: shop.mobile || '01712-345678',
                            })}
                        </div>
                    </div>
                </div>
            )}

            <div className="flex mt16" style={{ alignItems: 'center', gap: 10 }}>
                {form.recentlySuccessful && (
                    <span className="sm" style={{ color: 'var(--sx-ok)', fontWeight: 600 }}>
                        {t('Templates saved')}
                    </span>
                )}
                <span className="spacer" />
                <button type="submit" className="btn pri" disabled={form.processing}>
                    {form.processing ? t('Saving...') : t('Save Changes')}
                </button>
            </div>
        </form>
    );
}
