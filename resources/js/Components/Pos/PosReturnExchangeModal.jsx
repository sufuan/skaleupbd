import { useMemo, useState } from 'react';
import { router } from '@inertiajs/react';
import {
    ArrowLeftRight,
    CheckCircle2,
    PackageCheck,
    Plus,
    RotateCcw,
    Search,
    X,
} from 'lucide-react';
import { t } from '@/lib/i18n';
import { tk, toLocaleDigits } from '@/lib/money';
import {
    addCartLine,
    calcReturnExchangeTotals,
    filterPosProducts,
    getProductSummaryStock,
    resolveStockState,
    setCartLineQty,
} from '@/Pages/Pos/posHelpers';

const num = (n) => toLocaleDigits(Number(n || 0).toLocaleString('en-IN'));

const RETURN_REASONS = [
    'Size / Fit issue',
    'Color / Design mismatch',
    'Defective / Damaged',
    'Customer changed mind',
    'Wrong item billed',
];

function buildInitialReturnLines(receipt) {
    const raw = Array.isArray(receipt?.items_detail) ? receipt.items_detail : [];
    if (raw.length > 0) {
        return raw.map((it, idx) => ({
            key: `${it.product_id || idx}-${it.variant_id || 'base'}`,
            product_id: it.product_id ?? idx + 1,
            variant_id: it.variant_id ?? null,
            name: it.name || t('Item'),
            variant_name: it.variant_name || null,
            sku: it.sku || '',
            bought_qty: Math.max(1, Number(it.qty) || 1),
            qty: 0,
            unit_price: Math.max(0, Number(it.price ?? it.unit_price) || 0),
            restock: true,
        }));
    }
    return [
        {
            key: `receipt-${receipt?.id || 0}`,
            product_id: null,
            variant_id: null,
            name: typeof receipt?.items === 'string' ? receipt.items : `${receipt?.invoice || 'POS'} ${t('items')}`,
            variant_name: null,
            sku: '',
            bought_qty: 1,
            qty: 1,
            unit_price: Math.max(0, Number(receipt?.total) || 0),
            restock: true,
        },
    ];
}

export default function PosReturnExchangeModal({
    receipt,
    products = [],
    paymentMethods = ['Cash', 'bKash', 'Nagad', 'Card', 'Bank'],
    onClose,
    onCompleted,
}) {
    const safeMethods = useMemo(
        () => (Array.isArray(paymentMethods) && paymentMethods.length > 0 ? paymentMethods : ['Cash', 'bKash', 'Nagad', 'Card']),
        [paymentMethods],
    );

    const [mode, setMode] = useState('return');
    const [returnLines, setReturnLines] = useState(() => buildInitialReturnLines(receipt));
    const [exchangeCart, setExchangeCart] = useState([]);
    const [exQuery, setExQuery] = useState('');
    const [variantPicker, setVariantPicker] = useState(null);
    const [reason, setReason] = useState(RETURN_REASONS[0]);
    const [settlementMethod, setSettlementMethod] = useState(safeMethods[0] || 'Cash');
    const [note, setNote] = useState('');
    const [submitting, setSubmitting] = useState(false);

    const filteredExchangeProducts = useMemo(
        () => filterPosProducts(products, { query: exQuery, tab: 'all' }).slice(0, 18),
        [products, exQuery],
    );

    const activeReturnItems = useMemo(
        () => returnLines.filter((l) => l.qty > 0),
        [returnLines],
    );

    const activeExchangeItems = useMemo(
        () => (mode === 'exchange' ? exchangeCart : []),
        [mode, exchangeCart],
    );

    const settlement = useMemo(
        () =>
            calcReturnExchangeTotals({
                returnItems: activeReturnItems,
                exchangeItems: activeExchangeItems,
            }),
        [activeReturnItems, activeExchangeItems],
    );

    const updateReturnQty = (key, nextQty) => {
        setReturnLines((prev) =>
            prev.map((l) => {
                if (l.key !== key) return l;
                const clamped = Math.max(0, Math.min(l.bought_qty, Math.floor(Number(nextQty) || 0)));
                return { ...l, qty: clamped };
            }),
        );
    };

    const toggleRestock = (key) => {
        setReturnLines((prev) =>
            prev.map((l) => (l.key === key ? { ...l, restock: !l.restock } : l)),
        );
    };

    const selectAllForReturn = () => {
        setReturnLines((prev) => prev.map((l) => ({ ...l, qty: l.bought_qty })));
    };

    const handleAddExchange = (product, variant = null) => {
        const res = addCartLine(exchangeCart, product, variant);
        if (res.status === 'choose_variant') {
            setVariantPicker(product);
            return;
        }
        if (res.status === 'added') {
            setExchangeCart(res.cart);
        }
    };

    const handleSubmit = () => {
        if (!settlement.canSubmit || submitting) return;
        setSubmitting(true);
        const payload = {
            order_id: receipt.id,
            invoice: receipt.invoice,
            mode: settlement.mode,
            return_items: activeReturnItems.map((l) => ({
                product_id: l.product_id,
                variant_id: l.variant_id,
                name: l.name,
                variant_name: l.variant_name,
                qty: l.qty,
                unit_price: l.unit_price,
                restock: Boolean(l.restock),
            })),
            exchange_items: activeExchangeItems.map((l) => ({
                product_id: l.product_id,
                variant_id: l.variant_id,
                name: l.name,
                variant_name: l.variant_name,
                qty: l.qty,
                unit_price: l.price,
            })),
            reason,
            settlement_method: settlement.direction === 'even' ? null : settlementMethod,
            settlement_amount: settlement.settlementAmount,
            settlement_direction: settlement.direction,
            return_value: settlement.returnValue,
            exchange_value: settlement.exchangeValue,
            note: note.trim(),
        };

        if (!receipt?.id) {
            setSubmitting(false);
            return;
        }
        router.post(`/pos/orders/${receipt.id}/return`, payload, {
            preserveScroll: true,
            onSuccess: () => {
                setSubmitting(false);
                if (onCompleted) onCompleted(payload);
                onClose();
            },
            onFinish: () => {
                setSubmitting(false);
            },
        });
    };

    if (!receipt) return null;

    const customerName = receipt.customer || receipt.customer_name || t('Walk-in Customer');
    const customerPhone = receipt.phone || receipt.customer_phone || '';

    return (
        <div className="overlay" onClick={onClose}>
            <div
                className="modal sn-modal pos-ret-modal"
                role="dialog"
                aria-modal="true"
                aria-label={`${t('Return & Exchange')} ${receipt.invoice}`}
                data-testid="pos-return-modal"
                onClick={(e) => e.stopPropagation()}
            >
                <div className="sn-modal-head">
                    <div>
                        <h3 className="sn-modal-title">
                            {t('Return & Exchange')} · <span className="sn-mono">{receipt.invoice}</span>
                        </h3>
                        <div className="sn-modal-sub">
                            {customerName}
                            {customerPhone ? ` · ${toLocaleDigits(customerPhone)}` : ''}
                            {' · '}
                            <strong className="sn-num">{tk(receipt.total)}</strong>
                        </div>
                    </div>
                    <button type="button" className="sn-icon-btn" aria-label={t('Close')} onClick={onClose}>
                        <X size={16} />
                    </button>
                </div>

                <div className="sn-modal-body pos-ret-body">
                    {/* Mode Switcher */}
                    <div className="pos-ret-mode-bar" role="tablist" aria-label={t('Return or Exchange')}>
                        <button
                            type="button"
                            role="tab"
                            aria-selected={mode === 'return'}
                            className={`pos-ret-mode-btn ${mode === 'return' ? 'is-on' : ''}`}
                            onClick={() => setMode('return')}
                            data-testid="pos-ret-mode-return"
                        >
                            <RotateCcw size={15} aria-hidden="true" />
                            <span>{t('Return Only (Refund)')}</span>
                        </button>
                        <button
                            type="button"
                            role="tab"
                            aria-selected={mode === 'exchange'}
                            className={`pos-ret-mode-btn ${mode === 'exchange' ? 'is-on' : ''}`}
                            onClick={() => setMode('exchange')}
                            data-testid="pos-ret-mode-exchange"
                        >
                            <ArrowLeftRight size={15} aria-hidden="true" />
                            <span>{t('Exchange with New Items')}</span>
                        </button>
                    </div>

                    {/* Step 1: Select items to return */}
                    <section className="pos-ret-section">
                        <div className="pos-ret-sec-head">
                            <h4>{t('1. Select items being returned')}</h4>
                            <button type="button" className="pos-mini-reset" onClick={selectAllForReturn}>
                                {t('Select all')}
                            </button>
                        </div>

                        <div className="pos-ret-list">
                            {returnLines.map((l) => (
                                <div key={l.key} className={`pos-ret-item ${l.qty > 0 ? 'is-selected' : ''}`}>
                                    <div className="pos-ret-item-main">
                                        <div className="pos-ret-item-info">
                                            <div className="pos-ret-item-name">
                                                {l.name}
                                                {l.variant_name ? ` - ${l.variant_name}` : ''}
                                            </div>
                                            <div className="pos-ret-item-meta sn-num">
                                                {l.sku ? `${l.sku} · ` : ''}
                                                {tk(l.unit_price)} · {t('Sold')}: {num(l.bought_qty)}
                                            </div>
                                        </div>

                                        <div className="pos-stepper">
                                            <button
                                                type="button"
                                                className="pos-step-btn"
                                                disabled={l.qty <= 0}
                                                aria-label={`${t('Decrease quantity')} ${l.name}`}
                                                onClick={() => updateReturnQty(l.key, l.qty - 1)}
                                            >
                                                −
                                            </button>
                                            <span className="pos-step-val sn-num">{num(l.qty)}</span>
                                            <button
                                                type="button"
                                                className="pos-step-btn"
                                                disabled={l.qty >= l.bought_qty}
                                                aria-label={`${t('Increase quantity')} ${l.name}`}
                                                onClick={() => updateReturnQty(l.key, l.qty + 1)}
                                            >
                                                +
                                            </button>
                                        </div>
                                    </div>

                                    {l.qty > 0 && (
                                        <div className="pos-ret-item-foot">
                                            <label className="pos-ret-restock">
                                                <input
                                                    type="checkbox"
                                                    checked={l.restock}
                                                    onChange={() => toggleRestock(l.key)}
                                                />
                                                <PackageCheck size={13} aria-hidden="true" />
                                                <span>{t('Restock to inventory')}</span>
                                            </label>
                                            <strong className="sn-num pos-ret-credit">
                                                {t('Credit')}: {tk(l.qty * l.unit_price)}
                                            </strong>
                                        </div>
                                    )}
                                </div>
                            ))}
                        </div>
                    </section>

                    {/* Step 2: Optional Exchange Item Picker */}
                    {mode === 'exchange' && (
                        <section className="pos-ret-section" data-testid="pos-exchange-section">
                            <div className="pos-ret-sec-head">
                                <h4>{t('2. Choose replacement items')}</h4>
                                {exchangeCart.length > 0 && (
                                    <span className="sn-num pos-ret-pill">
                                        {num(settlement.exchangeQty)} {t('items')} · {tk(settlement.exchangeValue)}
                                    </span>
                                )}
                            </div>

                            {exchangeCart.length > 0 && (
                                <div className="pos-ret-chosen">
                                    {exchangeCart.map((ex) => (
                                        <div key={ex.key} className="pos-ret-chosen-row">
                                            <div className="pos-ret-item-info">
                                                <div className="pos-ret-item-name">
                                                    {ex.name}
                                                    {ex.variant_name ? ` - ${ex.variant_name}` : ''}
                                                </div>
                                                <div className="pos-ret-item-meta sn-num">
                                                    {tk(ex.price)} × {num(ex.qty)} = <strong>{tk(ex.price * ex.qty)}</strong>
                                                </div>
                                            </div>
                                            <div className="pos-stepper">
                                                <button
                                                    type="button"
                                                    className="pos-step-btn"
                                                    onClick={() => setExchangeCart((c) => setCartLineQty(c, ex.key, ex.qty - 1))}
                                                >
                                                    −
                                                </button>
                                                <span className="pos-step-val sn-num">{num(ex.qty)}</span>
                                                <button
                                                    type="button"
                                                    className="pos-step-btn"
                                                    disabled={ex.qty >= ex.max}
                                                    onClick={() => setExchangeCart((c) => setCartLineQty(c, ex.key, ex.qty + 1))}
                                                >
                                                    +
                                                </button>
                                            </div>
                                        </div>
                                    ))}
                                </div>
                            )}

                            <div className="pos-search-wrap" style={{ marginTop: 8 }}>
                                <Search size={15} className="pos-search-ic" aria-hidden="true" />
                                <input
                                    type="search"
                                    className="sn-input pos-search-inp"
                                    placeholder={t('Search replacement product by name, SKU, or barcode...')}
                                    value={exQuery}
                                    onChange={(e) => setExQuery(e.target.value)}
                                />
                            </div>

                            <div className="pos-ret-catalog">
                                {filteredExchangeProducts.length === 0 ? (
                                    <div className="pos-recent-empty" style={{ padding: '12px 0' }}>
                                        {products.length === 0
                                            ? t('Inventory catalog not loaded for this screen.')
                                            : t('No product matches your search.')}
                                    </div>
                                ) : (
                                    filteredExchangeProducts.map((p) => {
                                        const st = getProductSummaryStock(p);
                                        const out = !st.inStock;
                                        return (
                                            <button
                                                key={p.id}
                                                type="button"
                                                disabled={out}
                                                className={`pos-ret-pick-btn ${out ? 'is-out' : ''}`}
                                                onClick={() => handleAddExchange(p)}
                                            >
                                                <div className="pos-ret-pick-info">
                                                    <span className="pos-ret-pick-name">{p.name}</span>
                                                    <span className="pos-ret-pick-meta sn-num">
                                                        {p.sku ? `${p.sku} · ` : ''}
                                                        {out
                                                            ? t('Out of stock')
                                                            : st.hasVariants
                                                                ? `${num(p.variants.length)} ${t('variants')}`
                                                                : `${t('Stock')}: ${num(st.qty)}`}
                                                    </span>
                                                </div>
                                                <div className="pos-ret-pick-right">
                                                    <strong className="sn-num">{tk(p.price)}</strong>
                                                    {!out && <Plus size={14} aria-hidden="true" />}
                                                </div>
                                            </button>
                                        );
                                    })
                                )}
                            </div>

                            {variantPicker && (
                                <div className="pos-ret-var-box">
                                    <div className="pos-ret-sec-head">
                                        <span>{variantPicker.name} — {t('Choose size / colour')}</span>
                                        <button type="button" className="pos-mini-reset" onClick={() => setVariantPicker(null)}>
                                            {t('Cancel')}
                                        </button>
                                    </div>
                                    <div className="pos-ret-var-grid">
                                        {(variantPicker.variants || []).map((v) => {
                                            const vs = resolveStockState(v);
                                            return (
                                                <button
                                                    key={v.id}
                                                    type="button"
                                                    disabled={!vs.inStock}
                                                    className={`pos-ret-var-btn ${!vs.inStock ? 'is-out' : ''}`}
                                                    onClick={() => {
                                                        handleAddExchange(variantPicker, v);
                                                        setVariantPicker(null);
                                                    }}
                                                >
                                                    <b>{v.name}</b>
                                                    <span className="sn-num">
                                                        {tk(v.price)} · {vs.inStock ? `${t('Stock')}: ${num(vs.qty)}` : t('Out of stock')}
                                                    </span>
                                                </button>
                                            );
                                        })}
                                    </div>
                                </div>
                            )}
                        </section>
                    )}

                    {/* Reason & Note */}
                    <section className="pos-ret-section">
                        <div className="pos-ret-reason-grid">
                            <div>
                                <label htmlFor="pos-ret-reason" className="pos-pay-lbl">{t('Return Reason')}</label>
                                <select
                                    id="pos-ret-reason"
                                    className="sn-select"
                                    value={reason}
                                    onChange={(e) => setReason(e.target.value)}
                                >
                                    {RETURN_REASONS.map((r) => (
                                        <option key={r} value={r}>{t(r)}</option>
                                    ))}
                                </select>
                            </div>
                            <div>
                                <label htmlFor="pos-ret-note" className="pos-pay-lbl">{t('Note (optional)')}</label>
                                <input
                                    id="pos-ret-note"
                                    type="text"
                                    className="sn-input"
                                    placeholder={t('Short counter remark...')}
                                    value={note}
                                    onChange={(e) => setNote(e.target.value)}
                                />
                            </div>
                        </div>
                    </section>

                    {/* Settlement Summary */}
                    <section className="pos-ret-summary" data-testid="pos-ret-settlement">
                        <div className="pos-tot-row">
                            <span>{t('Returned items value')}</span>
                            <strong className="sn-num">{tk(settlement.returnValue)}</strong>
                        </div>
                        {mode === 'exchange' && (
                            <div className="pos-tot-row">
                                <span>{t('Exchange items total')}</span>
                                <strong className="sn-num">{tk(settlement.exchangeValue)}</strong>
                            </div>
                        )}

                        <div
                            className={`pos-ret-balance ${
                                settlement.direction === 'refund'
                                    ? 'is-refund'
                                    : settlement.direction === 'collect'
                                        ? 'is-collect'
                                        : 'is-even'
                            }`}
                        >
                            <span>
                                {settlement.direction === 'refund'
                                    ? t('Refund to customer')
                                    : settlement.direction === 'collect'
                                        ? t('Balance to collect')
                                        : t('Even exchange')}
                            </span>
                            <strong className="sn-num">{tk(settlement.settlementAmount)}</strong>
                        </div>

                        {settlement.direction !== 'even' && settlement.canSubmit && (
                            <div>
                                <div className="pos-pay-lbl">
                                    {settlement.direction === 'refund' ? t('Refund via') : t('Collect balance via')}
                                </div>
                                <div className="pos-pay-grid">
                                    {safeMethods.map((m) => (
                                        <button
                                            key={m}
                                            type="button"
                                            className={`pos-pay-btn ${settlementMethod === m ? 'is-on' : ''}`}
                                            onClick={() => setSettlementMethod(m)}
                                        >
                                            {t(m)}
                                        </button>
                                    ))}
                                </div>
                            </div>
                        )}
                    </section>
                </div>

                <div className="sn-modal-foot">
                    <button type="button" className="sn-btn" onClick={onClose}>
                        {t('Cancel')}
                    </button>
                    <button
                        type="button"
                        className="sn-btn sn-btn-pri"
                        disabled={!settlement.canSubmit || submitting}
                        onClick={handleSubmit}
                        data-testid="pos-ret-submit"
                    >
                        <CheckCircle2 size={15} aria-hidden="true" />
                        <span>
                            {submitting
                                ? t('Saving...')
                                : settlement.mode === 'exchange'
                                    ? t('Confirm Exchange')
                                    : t('Confirm Return & Refund')}
                        </span>
                    </button>
                </div>
            </div>
        </div>
    );
}
