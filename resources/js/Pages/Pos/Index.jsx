import { memo, useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { Head, Link, useForm, usePage } from '@inertiajs/react';
import {
    AlertCircle,
    AlertTriangle,
    Archive,
    ArrowLeftRight,
    CheckCircle2,
    ChevronDown,
    ChevronUp,
    Delete,
    History,
    PauseCircle,
    Play,
    Plus,
    Printer,
    QrCode,
    Receipt,
    RotateCcw,
    Search,
    ShoppingBag,
    ShoppingCart,
    Split,
    Trash2,
    User,
    Volume2,
    VolumeX,
    Wallet,
    X,
} from 'lucide-react';
import AppLayout from '@/Layouts/AppLayout';
import ModuleSettingsShortcut from '@/Components/ModuleSettingsShortcut';
import BarcodeModal from '@/Components/Inventory/BarcodeModal';
import PosReturnExchangeModal from '@/Components/Pos/PosReturnExchangeModal';
import { confirmDialog } from '@/lib/confirm';
import { t } from '@/lib/i18n';
import { tk, toLocaleDigits } from '@/lib/money';
import {
    HELD_STORAGE_PREFIX,
    addCartLine,
    calcCashChange,
    calcPosTotals,
    calcSplitPaymentSummary,
    canCompletePosSale,
    computePosPaymentState,
    createHeldBillRecord,
    filterPosProducts,
    getProductSummaryStock,
    lookupPosCustomers,
    normalizePosCategories,
    resolveScanCode,
    resolveStockState,
    setCartLineQty,
    suggestPosProducts,
} from './posHelpers';

const num = (n) => toLocaleDigits(Number(n || 0).toLocaleString('en-IN'));

const PosProductCard = memo(function PosProductCard({ product, inCartQty, onTap, onOpenBarcode }) {
    const stock = getProductSummaryStock(product);
    const out = !stock.inStock;

    return (
        <div className={`pos-prod-tile ${out ? 'is-out' : ''} ${inCartQty > 0 ? 'is-in-cart' : ''}`}>
            <button
                type="button"
                className="pos-prod-btn"
                disabled={out}
                onClick={() => onTap(product)}
                aria-label={`${product.name} ${tk(product.price)}`}
            >
                <div className="pos-prod-media">
                    {product.image ? (
                        <img
                            src={product.image}
                            alt={product.name}
                            loading="lazy"
                            referrerPolicy="no-referrer"
                            className="pos-prod-img"
                        />
                    ) : (
                        <div className="pos-prod-mono" aria-hidden="true">
                            {(product.name || '?').trim().slice(0, 2).toUpperCase()}
                        </div>
                    )}
                    {inCartQty > 0 && (
                        <span className="pos-qty-tag sn-num">×{num(inCartQty)}</span>
                    )}
                    {out && (
                        <span className="pos-out-tag">{t('Out of stock')}</span>
                    )}
                </div>

                <div className="pos-prod-body">
                    <div className="pos-prod-name">{product.name}</div>
                    {product.sku && <div className="pos-prod-sku sn-mono">{product.sku}</div>}
                    <div className="pos-prod-foot">
                        <span className="pos-prod-price sn-num">{tk(product.price)}</span>
                        <span className={`pos-prod-stock sn-num ${out ? 'is-bad' : stock.low ? 'is-warn' : ''}`}>
                            {out
                                ? t('Stock: 0')
                                : stock.hasVariants
                                    ? `${num(product.variants.length)} ${t('variants')}`
                                    : stock.known
                                        ? `${t('Stock')}: ${num(stock.qty)}`
                                        : t('In stock')}
                        </span>
                    </div>
                </div>
            </button>

            <button
                type="button"
                className="pos-prod-bc-btn"
                title={t('Print Barcode Labels')}
                aria-label={`${t('Print Barcode Labels')} - ${product.name}`}
                onClick={(e) => {
                    e.stopPropagation();
                    onOpenBarcode(product);
                }}
            >
                <QrCode size={14} strokeWidth={1.9} aria-hidden="true" />
            </button>
        </div>
    );
});

export default function Index({
    products = [],
    categories = [],
    paymentMethods = [],
    today = { count: 0, total: 0 },
    recent = [],
    sale = null,
}) {
    const pageProps = usePage().props || {};
    const businessName = pageProps.auth?.business?.name || 'Scalenow Bd';
    const businessId = pageProps.auth?.business?.id || 'default';
    // Owner rule (2026-12-29): POS counter sales do not consume points and
    // must never be paused or blocked when the web-order points balance is 0.
    const tokenGateBlocked = false;
    const pointsBalance = pageProps.pointsBalance ?? pageProps.tokenGate?.balance ?? null;
    const heldStorageKey = `${HELD_STORAGE_PREFIX}${businessId}`;

    const safeMethods = useMemo(
        () => (Array.isArray(paymentMethods) && paymentMethods.length > 0 ? paymentMethods : ['Cash', 'bKash', 'Nagad', 'Card', 'Bank']),
        [paymentMethods],
    );

    const normalizedCategories = useMemo(
        () => normalizePosCategories(products, categories),
        [products, categories],
    );

    const [cart, setCart] = useState([]);
    const [query, setQuery] = useState('');
    const [stockTab, setStockTab] = useState('all');
    const [categoryFilter, setCategoryFilter] = useState('all');
    const [variantOf, setVariantOf] = useState(null);
    const [barcodeOf, setBarcodeOf] = useState(null);
    const [returnOf, setReturnOf] = useState(null);
    const [heldOpen, setHeldOpen] = useState(false);
    const [heldList, setHeldList] = useState(() => {
        try {
            const raw = localStorage.getItem(heldStorageKey);
            return raw ? JSON.parse(raw) : [];
        } catch {
            return [];
        }
    });

    const [scan, setScan] = useState('');
    const [scanMsg, setScanMsg] = useState(null);
    const [scanOpen, setScanOpen] = useState(false);
    const [scanHighlight, setScanHighlight] = useState(0);
    const [soundOn, setSoundOn] = useState(() => {
        try {
            return localStorage.getItem('sn_pos_sound') !== '0';
        } catch {
            return true;
        }
    });

    // Payment state: 3 explicit modes (full_paid | partially_paid | unpaid) + optional split
    const [cashReceived, setCashReceived] = useState('');
    const [singleRef, setSingleRef] = useState('');
    const [splitMode, setSplitMode] = useState(false);
    const [paymentMode, setPaymentMode] = useState('full_paid');
    const allowPartial = paymentMode !== 'full_paid';
    const [partialPaidInput, setPartialPaidInput] = useState('');
    const [splitLines, setSplitLines] = useState(() => [
        { id: 'sp-1', method: 'Cash', amount: '', reference: '' },
        { id: 'sp-2', method: 'bKash', amount: '', reference: '' },
    ]);

    // Customer lookup & history state
    const [selectedCustomer, setSelectedCustomer] = useState(null);
    const [custDropdownOpen, setCustDropdownOpen] = useState(false);
    const [custHistoryOpen, setCustHistoryOpen] = useState(false);
    const [remoteCustomers, setRemoteCustomers] = useState([]);

    const [mobilePane, setMobilePane] = useState('catalog');

    const scanRef = useRef(null);
    const scanWrapRef = useRef(null);
    const queryRef = useRef(null);
    const audioRef = useRef(null);
    const msgTimer = useRef(null);

    const form = useForm({
        items: [],
        discount: 0,
        payment_method: safeMethods[0] || 'Cash',
        customer_name: '',
        customer_phone: '',
    });

    useEffect(() => {
        try {
            localStorage.setItem(heldStorageKey, JSON.stringify(heldList));
        } catch {
            /* ignore storage quota errors */
        }
    }, [heldList, heldStorageKey]);

    // Live backend customer lookup via GET /pos/customer?phone=
    useEffect(() => {
        const phone = (form.data.customer_phone || '').trim();
        const digits = phone.replace(/\D/g, '');
        if (digits.length < 6 || selectedCustomer) {
            setRemoteCustomers([]);
            return undefined;
        }
        const ctrl = new AbortController();
        const timer = setTimeout(() => {
            fetch(`/pos/customer?phone=${encodeURIComponent(phone)}`, {
                headers: { Accept: 'application/json' },
                signal: ctrl.signal,
            })
                .then((res) => (res.ok ? res.json() : null))
                .then((payload) => {
                    if (!payload) {
                        setRemoteCustomers([]);
                        return;
                    }
                    if (Array.isArray(payload)) {
                        setRemoteCustomers(payload);
                    } else if (Array.isArray(payload?.customers)) {
                        setRemoteCustomers(payload.customers);
                    } else if (payload?.customer && typeof payload.customer === 'object') {
                        setRemoteCustomers([payload.customer]);
                    } else if (payload?.found && (payload.name || payload.phone)) {
                        setRemoteCustomers([payload]);
                    } else if (payload?.name || payload?.phone) {
                        setRemoteCustomers([payload]);
                    } else {
                        setRemoteCustomers([]);
                    }
                })
                .catch(() => {});
        }, 220);
        return () => {
            clearTimeout(timer);
            ctrl.abort();
        };
    }, [form.data.customer_phone, selectedCustomer]);

    const mergedCustomers = remoteCustomers;

    const customerQuery = (form.data.customer_phone || form.data.customer_name || '').trim();
    const matchedCustomers = useMemo(
        () => (selectedCustomer ? [] : lookupPosCustomers(mergedCustomers, customerQuery, 6)),
        [mergedCustomers, customerQuery, selectedCustomer],
    );

    // Sync selectedCustomer if refreshed customer lookup changes due balance
    useEffect(() => {
        if (!selectedCustomer) return;
        const fresh = mergedCustomers.find(
            (c) => (selectedCustomer.phone && c.phone === selectedCustomer.phone)
                || (selectedCustomer.id && Number(c.id) === Number(selectedCustomer.id)),
        );
        if (fresh && fresh !== selectedCustomer) {
            setSelectedCustomer(fresh);
        }
    }, [mergedCustomers, selectedCustomer]);

    const toggleSound = () => {
        setSoundOn((prev) => {
            const next = !prev;
            try { localStorage.setItem('sn_pos_sound', next ? '1' : '0'); } catch {}
            return next;
        });
    };

    const beep = useCallback((kind) => {
        if (!soundOn) return;
        try {
            audioRef.current = audioRef.current || new (window.AudioContext || window.webkitAudioContext)();
            const ctx = audioRef.current;
            if (ctx.state === 'suspended') ctx.resume();
            const osc = ctx.createOscillator();
            const gain = ctx.createGain();
            gain.gain.value = 0.11;
            osc.frequency.value = kind === 'success' ? 880 : kind === 'warn' ? 520 : 180;
            osc.type = kind === 'failed' ? 'sawtooth' : 'sine';
            osc.connect(gain);
            gain.connect(ctx.destination);
            osc.start();
            osc.stop(ctx.currentTime + (kind === 'failed' ? 0.25 : 0.12));
        } catch {
            /* audio optional */
        }
    }, [soundOn]);

    const flash = useCallback((kind, text) => {
        setScanMsg({ kind, text });
        if (msgTimer.current) clearTimeout(msgTimer.current);
        msgTimer.current = setTimeout(() => setScanMsg(null), 4000);
    }, []);

    useEffect(() => () => {
        if (msgTimer.current) clearTimeout(msgTimer.current);
    }, []);

    const cartQtyByProduct = useMemo(() => {
        const map = new Map();
        for (const line of cart) {
            map.set(line.product_id, (map.get(line.product_id) || 0) + line.qty);
        }
        return map;
    }, [cart]);

    const categoryScopedProducts = useMemo(
        () => filterPosProducts(products, { category: categoryFilter }),
        [products, categoryFilter],
    );

    const tabCounts = useMemo(() => {
        let inStock = 0;
        let lowStock = 0;
        let outStock = 0;
        for (const p of categoryScopedProducts) {
            const s = getProductSummaryStock(p);
            if (!s.inStock) outStock += 1;
            else {
                inStock += 1;
                if (s.low) lowStock += 1;
            }
        }
        return { all: categoryScopedProducts.length, inStock, lowStock, outStock };
    }, [categoryScopedProducts]);

    const shown = useMemo(
        () => filterPosProducts(products, { query, tab: stockTab, category: categoryFilter }),
        [products, query, stockTab, categoryFilter],
    );

    const scanSuggestions = useMemo(
        () => suggestPosProducts(products, scan, 6),
        [products, scan],
    );

    const quickSuggestions = useMemo(
        () => suggestPosProducts(products, '', 4),
        [products],
    );

    useEffect(() => {
        setScanHighlight(0);
    }, [scan]);

    useEffect(() => {
        const onDocClick = (e) => {
            if (scanWrapRef.current && !scanWrapRef.current.contains(e.target)) {
                setScanOpen(false);
            }
        };
        document.addEventListener('mousedown', onDocClick);
        return () => document.removeEventListener('mousedown', onDocClick);
    }, []);

    const handleAddProduct = useCallback((product, variant = null) => {
        const res = addCartLine(cart, product, variant);
        if (res.status === 'choose_variant') {
            setVariantOf(product);
            flash('info', `${product.name} - ${t('choose size / colour')}`);
            return;
        }
        if (res.status === 'out_of_stock' || res.status === 'max_stock') {
            beep('warn');
            flash('warn', `${t('Out of stock')}: ${product.name}${variant ? ` - ${variant.name}` : ''}`);
            return;
        }
        if (res.status === 'added') {
            setCart(res.cart);
            beep('success');
            flash('ok', `${t('Added')}: ${product.name}${variant ? ` - ${variant.name}` : ''}`);
        }
    }, [cart, beep, flash]);

    const resolveScan = useCallback((raw) => {
        const clean = String(raw || '').trim();
        if (!clean) return false;
        const exactHit = resolveScanCode(products, clean);
        if (exactHit) {
            handleAddProduct(exactHit.product, exactHit.variant);
            setScanOpen(false);
            return true;
        }
        const candidates = suggestPosProducts(products, clean, 6);
        const picked = candidates[scanHighlight] || candidates[0];
        if (picked) {
            handleAddProduct(picked.product, picked.variant);
            setScanOpen(false);
            return true;
        }
        beep('failed');
        flash('error', `${t('No product found for')}: ${clean}`);
        return true;
    }, [products, scanHighlight, handleAddProduct, beep, flash]);

    const setQty = useCallback((key, qty) => {
        setDirectSellingPrice('');
        setCart((c) => setCartLineQty(c, key, qty));
    }, []);

    const [pricingMode, setPricingMode] = useState('discount'); // 'discount' | 'selling_price'
    const [discountType, setDiscountType] = useState('flat'); // 'flat' (৳) | 'percent' (%)
    const [discountPercent, setDiscountPercent] = useState('');
    const [directSellingPrice, setDirectSellingPrice] = useState('');

    const setLinePrice = useCallback((key, rawPrice) => {
        setDirectSellingPrice('');
        const cleaned = rawPrice === '' ? 0 : Math.max(0, Number(rawPrice) || 0);
        setCart((c) =>
            c.map((l) =>
                l.key === key
                    ? { ...l, price: cleaned, customPriceEdited: true }
                    : l,
            ),
        );
    }, []);

    const effectiveDiscountInput = useMemo(() => {
        if (pricingMode === 'discount' && discountType === 'percent') {
            const sub = cart.reduce((s, l) => s + Number(l.price || 0) * Number(l.qty || 0), 0);
            const pct = Math.min(100, Math.max(0, Number(discountPercent) || 0));
            return Math.round(sub * (pct / 100) * 100) / 100;
        }
        return form.data.discount;
    }, [pricingMode, discountType, discountPercent, cart, form.data.discount]);

    const baseTotals = useMemo(
        () => calcPosTotals(cart, effectiveDiscountInput),
        [cart, effectiveDiscountInput],
    );

    const totals = useMemo(() => {
        if (pricingMode !== 'selling_price' || directSellingPrice === '' || cart.length === 0) {
            return baseTotals;
        }
        const target = Math.max(0, Number(directSellingPrice) || 0);
        if (target <= baseTotals.subtotal) {
            const disc = Math.round((baseTotals.subtotal - target) * 100) / 100;
            return { ...baseTotals, discount: disc, total: target };
        }
        return { ...baseTotals, discount: 0, total: target };
    }, [baseTotals, pricingMode, directSellingPrice, cart.length]);

    const switchPricingMode = (nextMode) => {
        if (nextMode === pricingMode) return;
        setPricingMode(nextMode);
        if (nextMode === 'selling_price') {
            setDiscountPercent('');
            form.setData('discount', 0);
            setDirectSellingPrice('');
        } else {
            setDirectSellingPrice('');
            form.setData('discount', 0);
            setDiscountPercent('');
        }
    };

    const switchDiscountType = (nextType) => {
        if (nextType === discountType) return;
        setDiscountType(nextType);
        setDiscountPercent('');
        form.setData('discount', 0);
    };

    const handleDiscountChange = (rawVal) => {
        setDirectSellingPrice('');
        if (discountType === 'percent') {
            const cleaned = rawVal === '' ? '' : String(Math.min(100, Math.max(0, Number(rawVal) || 0)));
            setDiscountPercent(cleaned);
            const sub = cart.reduce((s, l) => s + Number(l.price || 0) * Number(l.qty || 0), 0);
            const pct = Math.min(100, Math.max(0, Number(cleaned) || 0));
            form.setData('discount', Math.round(sub * (pct / 100) * 100) / 100);
            return;
        }
        form.setData('discount', rawVal);
    };

    const handleDirectSellingPriceChange = (rawVal) => {
        setDirectSellingPrice(rawVal);
        if (rawVal === '') {
            form.setData('discount', 0);
            return;
        }
        const v = Math.max(0, Number(rawVal) || 0);
        if (v <= baseTotals.subtotal) {
            form.setData('discount', Math.round((baseTotals.subtotal - v) * 100) / 100);
        } else {
            form.setData('discount', 0);
        }
    };

    const selectedMethod = form.data.payment_method;
    const isCashMethod = String(selectedMethod || '').toLowerCase() === 'cash';

    const cashInfo = useMemo(
        () => calcCashChange(totals.total, cashReceived),
        [totals.total, cashReceived],
    );

    // Unified payment summary covering Full Paid, Partially Paid, Unpaid, and Split Payment
    const paymentSummary = useMemo(
        () =>
            computePosPaymentState({
                paymentMode,
                grandTotal: totals.total,
                splitMode,
                splitLines,
                selectedMethod,
                singleRef,
                isCashMethod,
                cashInfo,
                partialPaidInput,
            }),
        [paymentMode, totals.total, splitMode, splitLines, selectedMethod, singleRef, isCashMethod, cashInfo, partialPaidInput],
    );

    const submitGuard = useMemo(
        () =>
            canCompletePosSale({
                cart,
                tokenGateBlocked,
                processing: form.processing,
                dueAmount: paymentSummary.remainingDue,
                customerName: form.data.customer_name,
                customerPhone: form.data.customer_phone,
                paymentValid: paymentSummary.valid,
                paymentError: paymentSummary.error,
            }),
        [cart, tokenGateBlocked, form.processing, paymentSummary.remainingDue, paymentSummary.valid, paymentSummary.error, form.data.customer_name, form.data.customer_phone],
    );

    const toggleSplitMode = () => {
        setSplitMode((prev) => {
            const next = !prev;
            if (next) {
                const secondMethod = safeMethods.find((m) => m !== selectedMethod) || safeMethods[1] || 'bKash';
                setSplitLines([
                    { id: 'sp-1', method: selectedMethod || 'Cash', amount: totals.total > 0 ? String(Math.floor(totals.total / 2)) : '', reference: '' },
                    { id: 'sp-2', method: secondMethod, amount: totals.total > 0 ? String(totals.total - Math.floor(totals.total / 2)) : '', reference: '' },
                ]);
            }
            return next;
        });
    };

    const selectPaymentMode = (nextMode) => {
        setPaymentMode(nextMode);
        if (nextMode === 'full_paid') {
            setPartialPaidInput('');
        } else if (nextMode === 'partially_paid') {
            // Note 21: Partially Paid must ALWAYS start empty — never auto-fill half the bill.
            setPartialPaidInput('');
        } else if (nextMode === 'unpaid') {
            setSplitMode(false);
            setPartialPaidInput('0');
            setCashReceived('');
        }
    };

    const updateSplitLine = (id, patch) => {
        setSplitLines((prev) => prev.map((l) => (l.id === id ? { ...l, ...patch } : l)));
    };

    const addSplitLine = () => {
        const used = new Set(splitLines.map((l) => l.method));
        const nextMethod = safeMethods.find((m) => !used.has(m)) || safeMethods[0] || 'Cash';
        const remaining = Math.max(0, totals.total - splitLines.reduce((s, l) => s + (Math.max(0, Number(l.amount) || 0)), 0));
        setSplitLines((prev) => [
            ...prev,
            { id: `sp-${Date.now()}`, method: nextMethod, amount: remaining > 0 ? String(remaining) : '', reference: '' },
        ]);
    };

    const removeSplitLine = (id) => {
        setSplitLines((prev) => (prev.length <= 1 ? prev : prev.filter((l) => l.id !== id)));
    };

    const fillRemainingOnSplitLine = (id) => {
        const others = splitLines
            .filter((l) => l.id !== id)
            .reduce((s, l) => s + Math.max(0, Number(l.amount) || 0), 0);
        const rem = Math.max(0, totals.total - others);
        updateSplitLine(id, { amount: String(rem) });
    };

    const selectCustomerRecord = (cust) => {
        setSelectedCustomer(cust);
        setCustDropdownOpen(false);
        setCustHistoryOpen(false);
        form.setData({
            ...form.data,
            customer_name: cust.name || '',
            customer_phone: cust.phone || '',
        });
    };

    const resetCustomerToWalkIn = () => {
        setSelectedCustomer(null);
        setCustDropdownOpen(false);
        setCustHistoryOpen(false);
        form.setData({
            ...form.data,
            customer_name: '',
            customer_phone: '',
        });
    };

    const complete = useCallback(() => {
        if (!submitGuard.ok) return;
        const paymentsPayload = (paymentSummary.activeLines || []).map((line) => ({
            method: line.method,
            amount: Number(line.amount) || 0,
            reference: line.reference || '',
        }));
        form.transform((d) => ({
            discount: totals.discount,
            ...(directSellingPrice !== '' ? { selling_price: Math.max(0, Number(directSellingPrice) || 0) } : {}),
            payment_method: paymentSummary.primaryMethod,
            customer_name: d.customer_name || '',
            customer_phone: d.customer_phone || '',
            payments: paymentsPayload,
            items: cart.map((l) => ({
                product_id: l.product_id,
                variant_id: l.variant_id,
                qty: l.qty,
                ...(l.customPriceEdited ? { custom_price: Math.max(0, Number(l.price) || 0) } : {}),
            })),
        }));
        form.post('/pos', {
            onSuccess: () => {
                setCart([]);
                setDirectSellingPrice('');
                setDiscountPercent('');
                setCashReceived('');
                setSingleRef('');
                setSplitMode(false);
                setPaymentMode('full_paid');
                setPartialPaidInput('');
                setSelectedCustomer(null);
                setCustHistoryOpen(false);
                form.setData({
                    ...form.data,
                    discount: 0,
                    payment_method: safeMethods[0] || 'Cash',
                    customer_name: '',
                    customer_phone: '',
                });
                setMobilePane('catalog');
            },
        });
    }, [submitGuard.ok, form, totals.discount, directSellingPrice, paymentSummary, cart, safeMethods]);

    const handleHoldBill = useCallback(() => {
        if (cart.length === 0) return;
        const entry = createHeldBillRecord({
            cart,
            discount: form.data.discount,
            paymentMethod: form.data.payment_method,
            customerName: form.data.customer_name,
            customerPhone: form.data.customer_phone,
            splitMode,
            payments: splitMode ? splitLines : null,
            allowPartial,
            paymentMode,
        });
        setHeldList((prev) => [entry, ...prev].slice(0, 15));
        setCart([]);
        setCashReceived('');
        setSingleRef('');
        setSplitMode(false);
        setPaymentMode('full_paid');
        setPartialPaidInput('');
        setSelectedCustomer(null);
        form.setData({
            ...form.data,
            discount: 0,
            customer_name: '',
            customer_phone: '',
        });
        flash('info', t('Bill held — you can serve the next customer now.'));
        scanRef.current?.focus();
    }, [cart, form, splitMode, splitLines, allowPartial, flash]);

    const resumeHeldBill = (held) => {
        setCart(held.cart || []);
        setSplitMode(Boolean(held.splitMode));
        if (Array.isArray(held.payments) && held.payments.length > 0) {
            setSplitLines(held.payments);
        }
        setPaymentMode(held.paymentMode || (held.allowPartial ? 'partially_paid' : 'full_paid'));
        const matchedCust = held.customer_phone
            ? mergedCustomers.find((c) => c.phone === held.customer_phone) || null
            : null;
        setSelectedCustomer(matchedCust);
        form.setData({
            ...form.data,
            discount: held.discount || 0,
            payment_method: safeMethods.includes(held.payment_method) ? held.payment_method : safeMethods[0],
            customer_name: held.customer_name || '',
            customer_phone: held.customer_phone || '',
        });
        setHeldList((prev) => prev.filter((x) => x.id !== held.id));
        setHeldOpen(false);
        setMobilePane('bill');
        flash('ok', t('Held bill restored.'));
    };

    const handleClearCart = async () => {
        if (cart.length === 0) return;
        const ok = await confirmDialog(t('Clear all items from the current bill?'));
        if (!ok) return;
        setCart([]);
        setCashReceived('');
        setSingleRef('');
        setPartialPaidInput('');
        form.setData('discount', 0);
        scanRef.current?.focus();
    };

    // Keep scanner focused after modal dismissal & bind counter shortcuts
    useEffect(() => {
        if (!variantOf && !barcodeOf && !heldOpen && !returnOf) {
            scanRef.current?.focus();
        }
    }, [variantOf, barcodeOf, heldOpen, returnOf]);

    useEffect(() => {
        const onKey = (e) => {
            if (e.key === 'F2') {
                e.preventDefault();
                setMobilePane('catalog');
                scanRef.current?.focus();
                scanRef.current?.select();
            } else if (e.key === 'F4') {
                e.preventDefault();
                setMobilePane('catalog');
                queryRef.current?.focus();
                queryRef.current?.select();
            } else if (e.key === 'F8' && cart.length > 0 && !variantOf && !heldOpen && !returnOf) {
                e.preventDefault();
                handleHoldBill();
            } else if ((e.key === 'F9' || ((e.ctrlKey || e.metaKey) && e.key === 'Enter')) && !variantOf && !heldOpen && !returnOf) {
                e.preventDefault();
                complete();
            } else if (e.key === 'Escape') {
                if (variantOf) { setVariantOf(null); return; }
                if (barcodeOf) { setBarcodeOf(null); return; }
                if (heldOpen) { setHeldOpen(false); return; }
                if (returnOf) { setReturnOf(null); return; }
                if (custDropdownOpen) { setCustDropdownOpen(false); return; }
                scanRef.current?.focus();
            }
        };
        window.addEventListener('keydown', onKey);
        return () => window.removeEventListener('keydown', onKey);
    }, [cart.length, variantOf, barcodeOf, heldOpen, returnOf, custDropdownOpen, handleHoldBill, complete]);

    const prevDue = Number(selectedCustomer?.previous_due) || 0;
    const projectedTotalDue = prevDue + paymentSummary.remainingDue;

    return (
        <AppLayout title={t('POS')}>
            <Head title={t('POS')} />

            <div className="pos-pg">
                {/* Counter Top Strip */}
                <header className="pos-head">
                    <div className="pos-head-left">
                        <h1 className="page-h">{t('POS - Counter Sale')}</h1>
                        <p className="page-sub" style={{ marginBottom: 0 }}>
                            {t('Same inventory as online orders - scan barcode or search products to bill in seconds.')}
                        </p>
                    </div>

                    <div className="pos-head-right">
                        <button
                            type="button"
                            className="sn-btn sn-btn-sm"
                            onClick={toggleSound}
                            title={soundOn ? t('Mute scan beep') : t('Unmute scan beep')}
                        >
                            {soundOn ? <Volume2 size={14} aria-hidden="true" /> : <VolumeX size={14} aria-hidden="true" />}
                            <span>{soundOn ? t('Beep On') : t('Beep Off')}</span>
                        </button>

                        <button
                            type="button"
                            className={`sn-btn sn-btn-sm ${heldList.length > 0 ? 'pos-held-active' : ''}`}
                            onClick={() => setHeldOpen(true)}
                        >
                            <Archive size={14} aria-hidden="true" />
                            <span>{t('Held')} ({num(heldList.length)})</span>
                        </button>

                        <Link href="/orders/pos" className="sn-btn sn-btn-sm">
                            <Receipt size={14} aria-hidden="true" />
                            <span>{t('POS Orders')}</span>
                        </Link>

                        <ModuleSettingsShortcut href="/settings?group=calls" label="Receipt Settings" className="sn-btn sn-btn-sm" />

                        <div className="pos-today-stat" title={t("Today's counter sales")}>
                            <span className="pos-today-lbl">{t("Today's counter sales")}</span>
                            <strong className="pos-today-val sn-num">
                                {num(today.count)} · {tk(today.total)}
                            </strong>
                        </div>
                    </div>
                </header>

                {/* Completed Sale Receipt Strip */}
                {sale && (
                    <section className="pos-sale-done" role="status" data-testid="pos-sale-banner">
                        <div className="pos-sale-done-info">
                            <span className="pos-sale-done-ic" aria-hidden="true">
                                <CheckCircle2 size={22} strokeWidth={2.2} />
                            </span>
                            <div>
                                <div className="pos-sale-done-title">{t('Sale completed')}</div>
                                <div className="pos-sale-done-meta">
                                    <span className="sn-mono" style={{ fontWeight: 700 }}>{sale.invoice}</span>
                                    {' · '}
                                    <span className="sn-num">{num(sale.items)} {t('items')}</span>
                                    {' · '}
                                    <strong className="sn-num">{tk(sale.total)}</strong>
                                    {Number(sale.paid) > 0 && (
                                        <>
                                            {' · '}
                                            <span className="sn-num">{t('Paid')}: {tk(sale.paid)}</span>
                                        </>
                                    )}
                                    {Number(sale.due) > 0 && (
                                        <>
                                            {' · '}
                                            <span className="pos-sale-due-chip sn-num">
                                                {t('Due')}: {tk(sale.due)}
                                            </span>
                                        </>
                                    )}
                                </div>
                                {Array.isArray(sale.payments) && sale.payments.length > 1 && (
                                    <div className="pos-sale-split-meta sn-num">
                                        {sale.payments.map((p, idx) => (
                                            <span key={`${p.method}-${idx}`}>
                                                {idx > 0 ? ' + ' : ''}
                                                {t(p.method)} {tk(p.amount)}
                                            </span>
                                        ))}
                                    </div>
                                )}
                            </div>
                        </div>

                        <div className="pos-sale-done-acts">
                            <a
                                className="sn-btn sn-btn-sm"
                                href={`/orders/${sale.id}/invoice?size=80mm`}
                                target="_blank"
                                rel="noreferrer"
                            >
                                <Printer size={14} aria-hidden="true" />
                                <span>{t('Receipt 80mm')}</span>
                            </a>
                            <a
                                className="sn-btn sn-btn-sm"
                                href={`/orders/${sale.id}/invoice?size=58mm`}
                                target="_blank"
                                rel="noreferrer"
                            >
                                <Printer size={14} aria-hidden="true" />
                                <span>{t('Receipt 58mm')}</span>
                            </a>
                            <a
                                className="sn-btn sn-btn-sm"
                                href={`/orders/${sale.id}/invoice`}
                                target="_blank"
                                rel="noreferrer"
                            >
                                <span>{t('Print Receipt')}</span>
                            </a>
                            <Link className="sn-btn sn-btn-sm" href={`/orders/${sale.id}`}>
                                <span>{t('Open')}</span>
                            </Link>
                            <Link className="sn-btn sn-btn-pri sn-btn-sm" href="/pos">
                                <RotateCcw size={14} aria-hidden="true" />
                                <span>{t('New Sale')}</span>
                            </Link>
                        </div>
                    </section>
                )}

                {/* Tablet-first Two-Pane Counter Workspace */}
                <div className={`pos-workspace ${mobilePane === 'bill' ? 'is-mobile-bill' : 'is-mobile-catalog'}`}>
                    {/* Left Pane: Barcode + Search + Categories + Stock Tabs + Dense Catalog + Recent */}
                    <section className="pos-catalog-pane" aria-label={t('Product catalog')}>
                        {/* Unified Barcode Scanner + Instant Product Search & Suggestions */}
                        <div className="pos-scan-box" ref={scanWrapRef}>
                            <div className="pos-scan-row">
                                <span className="pos-scan-ic" aria-hidden="true">
                                    <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round">
                                        <path d="M4 7V5a2 2 0 0 1 2-2h2" />
                                        <path d="M16 3h2a2 2 0 0 1 2 2v2" />
                                        <path d="M20 17v2a2 2 0 0 1-2 2h-2" />
                                        <path d="M8 21H6a2 2 0 0 1-2-2v-2" />
                                        <line x1="7" y1="8" x2="7" y2="16" />
                                        <line x1="10.5" y1="8" x2="10.5" y2="16" />
                                        <line x1="14" y1="8" x2="14" y2="16" />
                                        <line x1="17" y1="8" x2="17" y2="16" />
                                    </svg>
                                </span>
                                <input
                                    ref={scanRef}
                                    type="text"
                                    className="pos-scan-inp"
                                    placeholder={t('Scan barcode or type product name, SKU, tag...')}
                                    aria-label={t('Scan barcode or type product name, SKU, tag...')}
                                    aria-expanded={scanOpen && scanSuggestions.length > 0}
                                    aria-autocomplete="list"
                                    value={scan}
                                    onFocus={() => setScanOpen(true)}
                                    onChange={(e) => {
                                        setScan(e.target.value);
                                        setScanOpen(true);
                                    }}
                                    onKeyDown={(e) => {
                                        if (e.key === 'ArrowDown' && scanSuggestions.length > 0) {
                                            e.preventDefault();
                                            setScanOpen(true);
                                            setScanHighlight((prev) => (prev + 1) % scanSuggestions.length);
                                        } else if (e.key === 'ArrowUp' && scanSuggestions.length > 0) {
                                            e.preventDefault();
                                            setScanOpen(true);
                                            setScanHighlight((prev) => (prev - 1 + scanSuggestions.length) % scanSuggestions.length);
                                        } else if (e.key === 'Escape') {
                                            setScanOpen(false);
                                        } else if (e.key === 'Enter') {
                                            e.preventDefault();
                                            if (scan.trim()) {
                                                resolveScan(scan);
                                                setScan('');
                                            } else if (scanOpen && scanSuggestions[scanHighlight]) {
                                                const item = scanSuggestions[scanHighlight];
                                                handleAddProduct(item.product, item.variant);
                                                setScanOpen(false);
                                            }
                                        }
                                    }}
                                />
                                {scan && (
                                    <button
                                        type="button"
                                        className="sn-icon-btn"
                                        aria-label={t('Clear')}
                                        onClick={() => { setScan(''); setScanOpen(true); scanRef.current?.focus(); }}
                                    >
                                        <X size={15} />
                                    </button>
                                )}
                                <kbd className="pos-kbd">F2</kbd>
                            </div>

                            {scanOpen && scanSuggestions.length > 0 && (
                                <div className="pos-suggest-pop" role="listbox" data-testid="pos-scan-suggestions">
                                    <div className="pos-suggest-head">
                                        <span>
                                            {scan.trim()
                                                ? `${t('Matching products')} (${num(scanSuggestions.length)})`
                                                : t('Suggested products (click or press Enter to add)')}
                                        </span>
                                        <span className="pos-suggest-hint">{t('Up/Down · Enter')}</span>
                                    </div>
                                    {scanSuggestions.map((item, idx) => {
                                        const isActive = idx === scanHighlight;
                                        const p = item.product;
                                        const v = item.variant;
                                        const price = v ? v.price : p.price;
                                        const title = v ? `${p.name} - ${v.name}` : p.name;
                                        return (
                                            <button
                                                key={`${p.id}-${v?.id || 'base'}`}
                                                type="button"
                                                role="option"
                                                aria-selected={isActive}
                                                disabled={!item.inStock}
                                                className={`pos-suggest-item ${isActive ? 'is-active' : ''} ${!item.inStock ? 'is-out' : ''}`}
                                                onMouseEnter={() => setScanHighlight(idx)}
                                                onMouseDown={(e) => {
                                                    e.preventDefault();
                                                    handleAddProduct(p, v);
                                                    setScan('');
                                                    setScanOpen(false);
                                                }}
                                            >
                                                <div className="pos-suggest-thumb">
                                                    {p.image ? (
                                                        <img src={p.image} alt="" referrerPolicy="no-referrer" />
                                                    ) : (
                                                        <span>{(p.name || '?').trim().slice(0, 2).toUpperCase()}</span>
                                                    )}
                                                </div>
                                                <div className="pos-suggest-main">
                                                    <div className="pos-suggest-name">{title}</div>
                                                    <div className="pos-suggest-meta">
                                                        {p.sku && <span className="sn-mono">{p.sku}</span>}
                                                        {item.matchTag && item.matchTag !== p.sku && (
                                                            <span className="pos-suggest-tag">{item.matchTag}</span>
                                                        )}
                                                        <span className={`pos-suggest-stock sn-num ${item.inStock ? '' : 'is-bad'}`}>
                                                            {!item.inStock
                                                                ? t('Out of stock')
                                                                : item.stockKnown
                                                                    ? `${t('Stock')}: ${num(item.stockQty)}`
                                                                    : t('In stock')}
                                                        </span>
                                                    </div>
                                                </div>
                                                <div className="pos-suggest-right">
                                                    <strong className="sn-num">{tk(price)}</strong>
                                                    <span className="pos-suggest-add">
                                                        <Plus size={12} aria-hidden="true" /> {t('Add')}
                                                    </span>
                                                </div>
                                            </button>
                                        );
                                    })}
                                </div>
                            )}

                            <div
                                className={`pos-scan-status ${scanMsg ? `is-${scanMsg.kind}` : ''}`}
                                aria-live="polite"
                            >
                                {scanMsg
                                    ? scanMsg.text
                                    : t('No barcode? Just type product name, SKU, tag or category to pick from instant suggestions.')}
                            </div>

                            {quickSuggestions.length > 0 && !scan.trim() && (
                                <div className="pos-quick-suggest" aria-label={t('Quick suggestions')}>
                                    <span className="pos-quick-suggest-lbl">{t('Quick add')}:</span>
                                    {quickSuggestions.map((item) => (
                                        <button
                                            key={item.product.id}
                                            type="button"
                                            className="pos-suggest-chip"
                                            onClick={() => handleAddProduct(item.product, item.variant)}
                                        >
                                            <Plus size={12} aria-hidden="true" />
                                            <span>{item.product.name}</span>
                                            <span className="pos-suggest-chip-price sn-num">{tk(item.product.price)}</span>
                                        </button>
                                    ))}
                                </div>
                            )}
                        </div>

                        {/* Search + Category Filter + Stock Tabs */}
                        <div className="pos-filter-bar">
                            <div className="pos-search-wrap">
                                <Search size={16} className="pos-search-ic" aria-hidden="true" />
                                <input
                                    ref={queryRef}
                                    type="search"
                                    className="sn-input pos-search-inp"
                                    placeholder={t('Filter catalog by name, SKU, tag, brand, category, or barcode...')}
                                    aria-label={t('Search product by name, SKU, tag, or code...')}
                                    value={query}
                                    onChange={(e) => setQuery(e.target.value)}
                                    onKeyDown={(e) => {
                                        if (e.key === 'Enter') {
                                            e.preventDefault();
                                            const hit = resolveScanCode(products, query);
                                            if (hit) {
                                                handleAddProduct(hit.product, hit.variant);
                                                setQuery('');
                                            } else if (shown.length > 0) {
                                                const top = suggestPosProducts(shown, query, 1)[0];
                                                if (top && top.inStock) {
                                                    handleAddProduct(top.product, top.variant);
                                                    setQuery('');
                                                }
                                            }
                                        }
                                    }}
                                />
                                <kbd className="pos-kbd pos-search-kbd">F4</kbd>
                            </div>

                            {/* Category Filter Bar */}
                            {normalizedCategories.length > 0 && (
                                <div className="pos-cat-strip" role="tablist" aria-label={t('Categories')} data-testid="pos-category-strip">
                                    <button
                                        type="button"
                                        role="tab"
                                        aria-selected={categoryFilter === 'all'}
                                        className={`pos-cat-btn ${categoryFilter === 'all' ? 'is-on' : ''}`}
                                        onClick={() => setCategoryFilter('all')}
                                    >
                                        <span>{t('All Categories')}</span>
                                        <span className="pos-cat-cnt sn-num">{num(products.length)}</span>
                                    </button>
                                    {normalizedCategories.map((cat) => (
                                        <button
                                            key={cat.id}
                                            type="button"
                                            role="tab"
                                            aria-selected={String(categoryFilter) === String(cat.id)}
                                            className={`pos-cat-btn ${String(categoryFilter) === String(cat.id) ? 'is-on' : ''}`}
                                            onClick={() => setCategoryFilter(String(cat.id))}
                                        >
                                            <span>{cat.name}</span>
                                            <span className="pos-cat-cnt sn-num">{num(cat.count)}</span>
                                        </button>
                                    ))}
                                </div>
                            )}

                            <div className="sn-tabs pos-tabs" role="tablist" aria-label={t('Stock filter')}>
                                {[
                                    { key: 'all', label: t('All'), count: tabCounts.all },
                                    { key: 'in_stock', label: t('In stock'), count: tabCounts.inStock },
                                    { key: 'low_stock', label: t('Low Stock'), count: tabCounts.lowStock },
                                    { key: 'out_of_stock', label: t('Out of stock'), count: tabCounts.outStock },
                                ].map((tb) => (
                                    <button
                                        key={tb.key}
                                        type="button"
                                        role="tab"
                                        aria-selected={stockTab === tb.key}
                                        className={`sn-tab ${stockTab === tb.key ? 'act' : ''}`}
                                        onClick={() => setStockTab(tb.key)}
                                    >
                                        <span>{tb.label}</span>
                                        <span className="sn-tab-cnt sn-num">{num(tb.count)}</span>
                                    </button>
                                ))}
                            </div>
                        </div>

                        {/* Product Grid or Honest Empty State */}
                        {shown.length === 0 ? (
                            <div className="sn-card pos-empty-card">
                                <ShoppingBag size={28} strokeWidth={1.6} style={{ color: 'var(--mut2)' }} aria-hidden="true" />
                                <div className="pos-empty-title">
                                    {products.length === 0
                                        ? t('No products yet. Add products in Inventory first.')
                                        : t('No product matches your search.')}
                                </div>
                                <div className="pos-empty-acts">
                                    {products.length === 0 ? (
                                        <Link href="/inventory/products" className="sn-btn sn-btn-pri sn-btn-sm">
                                            {t('Open Inventory')}
                                        </Link>
                                    ) : (
                                        <button
                                            type="button"
                                            className="sn-btn sn-btn-sm"
                                            onClick={() => { setQuery(''); setStockTab('all'); setCategoryFilter('all'); }}
                                        >
                                            {t('Reset')}
                                        </button>
                                    )}
                                </div>
                            </div>
                        ) : (
                            <div className="pos-prod-grid" data-testid="pos-product-grid">
                                {shown.map((p) => (
                                    <PosProductCard
                                        key={p.id}
                                        product={p}
                                        inCartQty={cartQtyByProduct.get(p.id) || 0}
                                        onTap={handleAddProduct}
                                        onOpenBarcode={setBarcodeOf}
                                    />
                                ))}
                            </div>
                        )}

                        {/* Today's Recent Counter Receipts */}
                        <div className="sn-card pos-recent-card">
                            <div className="pos-recent-head">
                                <h3>{t("Today's sales")}</h3>
                                <Link href="/orders/pos" className="auth-link" style={{ fontSize: 12.5 }}>
                                    {t('View all')} →
                                </Link>
                            </div>
                            {recent.length === 0 ? (
                                <p className="pos-recent-empty">
                                    {t('No counter receipts yet today. Completed POS sales will show here immediately.')}
                                </p>
                            ) : (
                                <div className="pos-recent-list">
                                    {recent.map((r) => (
                                        <div key={r.id} className="pos-recent-row">
                                            <div className="pos-recent-inv-wrap">
                                                <Link href={`/orders/${r.id}`} className="pos-recent-inv sn-mono">
                                                    {r.invoice}
                                                </Link>
                                                {r.payment_method && (
                                                    <span className="pos-recent-pay-tag">{t(r.payment_method)}</span>
                                                )}
                                                {Number(r.due) > 0 && (
                                                    <span className="pos-recent-due-tag sn-num">
                                                        {t('Due')} {tk(r.due)}
                                                    </span>
                                                )}
                                                {r.status && r.status !== 'Delivered' && (
                                                    <span className="pos-recent-ret-tag">{t(r.status)}</span>
                                                )}
                                            </div>
                                            <span className="pos-recent-items sn-num">
                                                {num(r.items)} {t('items')}
                                            </span>
                                            <span className="pos-recent-time sn-num">{toLocaleDigits(r.at || '')}</span>
                                            <strong className="pos-recent-total sn-num">{tk(r.total)}</strong>
                                            <div className="pos-recent-acts">
                                                <button
                                                    type="button"
                                                    className="pos-recent-print"
                                                    title={t('Return & Exchange')}
                                                    aria-label={`${t('Return & Exchange')} ${r.invoice}`}
                                                    onClick={() => setReturnOf(r)}
                                                >
                                                    <ArrowLeftRight size={14} aria-hidden="true" />
                                                </button>
                                                <a
                                                    href={`/orders/${r.id}/invoice?size=80mm`}
                                                    target="_blank"
                                                    rel="noreferrer"
                                                    className="pos-recent-print"
                                                    title={t('Print Receipt')}
                                                    aria-label={`${t('Print Receipt')} ${r.invoice}`}
                                                >
                                                    <Printer size={14} aria-hidden="true" />
                                                </a>
                                            </div>
                                        </div>
                                    ))}
                                </div>
                            )}
                        </div>
                    </section>

                    {/* Right Pane: Always-Visible Bill & Checkout */}
                    <aside className="sn-card pos-bill-card" aria-label={t('Bill')}>
                        <div className="pos-bill-head">
                            <div className="pos-bill-title-wrap">
                                <ShoppingCart size={18} strokeWidth={2} style={{ color: 'var(--sn-acc)' }} aria-hidden="true" />
                                <h2 className="pos-bill-title">{t('Bill')}</h2>
                                <span className="pos-bill-count sn-num">
                                    {num(totals.itemCount)} {t('items')}
                                </span>
                            </div>

                            <div className="pos-bill-head-acts">
                                <button
                                    type="button"
                                    className="sn-btn sn-btn-sm"
                                    disabled={cart.length === 0}
                                    onClick={handleHoldBill}
                                    title={`${t('Hold Bill')} (F8)`}
                                >
                                    <PauseCircle size={14} aria-hidden="true" />
                                    <span>{t('Hold')}</span>
                                </button>
                                <button
                                    type="button"
                                    className="sn-btn sn-btn-sm"
                                    disabled={cart.length === 0}
                                    onClick={handleClearCart}
                                    title={t('Clear Bill')}
                                >
                                    <Trash2 size={14} aria-hidden="true" />
                                    <span>{t('Clear')}</span>
                                </button>
                            </div>
                        </div>

                        {/* Cart Line Items */}
                        <div className="pos-cart-list">
                            {cart.length === 0 ? (
                                <div className="pos-cart-empty">
                                    <ShoppingCart size={24} strokeWidth={1.6} aria-hidden="true" />
                                    <div>{t('Tap a product to add it to the bill.')}</div>
                                    <small>{t('Or scan barcode with Enter key')}</small>
                                </div>
                            ) : (
                                cart.map((l) => (
                                    <div key={l.key} className="pos-cart-line">
                                        <div className="pos-cart-line-top">
                                            <div className="pos-cart-line-info">
                                                <div className="pos-cart-line-name">
                                                    {l.name}
                                                    {l.variant_name ? ` - ${l.variant_name}` : ''}
                                                </div>
                                                <div className="pos-cart-line-meta sn-num">
                                                    {l.sku ? `${l.sku} · ` : ''}
                                                    {tk(l.price)} × {num(l.qty)}
                                                </div>
                                            </div>
                                            <div className="pos-cart-line-right">
                                                <strong className="pos-cart-line-tot sn-num">{tk(l.price * l.qty)}</strong>
                                                <button
                                                    type="button"
                                                    className="pos-line-del"
                                                    aria-label={`${t('Remove')} ${l.name}`}
                                                    onClick={() => setQty(l.key, 0)}
                                                >
                                                    <X size={15} />
                                                </button>
                                            </div>
                                        </div>

                                        <div className="pos-cart-line-ctrl">
                                            <div className="pos-stepper">
                                                <button
                                                    type="button"
                                                    className="pos-step-btn"
                                                    aria-label={`${t('Decrease quantity')} ${l.name}`}
                                                    onClick={() => setQty(l.key, l.qty - 1)}
                                                >
                                                    −
                                                </button>
                                                <span className="pos-step-val sn-num">{num(l.qty)}</span>
                                                <button
                                                    type="button"
                                                    className="pos-step-btn"
                                                    disabled={l.qty >= l.max}
                                                    aria-label={`${t('Increase quantity')} ${l.name}`}
                                                    onClick={() => setQty(l.key, l.qty + 1)}
                                                >
                                                    +
                                                </button>
                                            </div>
                                            <div style={{ display: 'inline-flex', alignItems: 'center', gap: 4 }}>
                                                <span style={{ fontSize: 11, color: 'var(--mut)', fontWeight: 600 }}>৳</span>
                                                <input
                                                    type="number"
                                                    min="0"
                                                    step="any"
                                                    aria-label={`${t('Unit price')} ${l.name}`}
                                                    data-testid={`pos-line-price-${l.key}`}
                                                    className="sn-input sn-num"
                                                    style={{ width: 82, height: 28, padding: '2px 7px', fontSize: 12, textAlign: 'right' }}
                                                    value={l.price}
                                                    onChange={(e) => setLinePrice(l.key, e.target.value)}
                                                    title={t('Direct unit selling price')}
                                                />
                                            </div>
                                            {l.stockKnown && (
                                                <span className="pos-line-stock sn-num">
                                                    {t('Stock')}: {num(l.max)}
                                                </span>
                                            )}
                                        </div>
                                    </div>
                                ))
                            )}
                        </div>

                        {/* Customer Lookup + Discount + Split/Partial Payment + Totals Footer */}
                        <div className="pos-bill-foot">
                            {/* Customer Lookup by Phone / Name with Old Dues & Purchase History */}
                            <div className="pos-cust-strip" data-testid="pos-customer-lookup">
                                <div className="pos-cust-lbl">
                                    <User size={13} aria-hidden="true" />
                                    <span>
                                        {selectedCustomer || form.data.customer_name || form.data.customer_phone
                                            ? t('Customer')
                                            : t('Walk-in Customer')}
                                    </span>
                                    {(selectedCustomer || form.data.customer_name || form.data.customer_phone) && (
                                        <button
                                            type="button"
                                            className="pos-mini-reset"
                                            onClick={resetCustomerToWalkIn}
                                        >
                                            {t('Reset to walk-in')}
                                        </button>
                                    )}
                                </div>

                                <div className="pos-cust-inputs">
                                    <input
                                        type="tel"
                                        inputMode="tel"
                                        className="sn-input sn-mono"
                                        placeholder={t('Phone lookup (01XXXXXXXXX)')}
                                        aria-label={t('Mobile (if any)')}
                                        value={form.data.customer_phone}
                                        onFocus={() => setCustDropdownOpen(true)}
                                        onChange={(e) => {
                                            setSelectedCustomer(null);
                                            setCustDropdownOpen(true);
                                            form.setData({ ...form.data, customer_phone: e.target.value });
                                        }}
                                    />
                                    <input
                                        type="text"
                                        className="sn-input"
                                        placeholder={t('Customer name (if any)')}
                                        aria-label={t('Customer name (if any)')}
                                        value={form.data.customer_name}
                                        onFocus={() => setCustDropdownOpen(true)}
                                        onChange={(e) => {
                                            setSelectedCustomer(null);
                                            setCustDropdownOpen(true);
                                            form.setData({ ...form.data, customer_name: e.target.value });
                                        }}
                                    />
                                </div>

                                {/* Instant Customer Match Dropdown */}
                                {custDropdownOpen && matchedCustomers.length > 0 && (
                                    <div className="pos-cust-drop" role="listbox" aria-label={t('Matching customers')} data-testid="pos-customer-suggestions">
                                        {matchedCustomers.map((c) => (
                                            <button
                                                key={c.id || c.phone}
                                                type="button"
                                                role="option"
                                                className="pos-cust-opt"
                                                onClick={() => selectCustomerRecord(c)}
                                            >
                                                <div className="pos-cust-opt-main">
                                                    <b>{c.name}</b>
                                                    <span className="sn-mono">{toLocaleDigits(c.phone)}</span>
                                                </div>
                                                <div className="pos-cust-opt-meta sn-num">
                                                    <span>{num(c.total_orders || 0)} {t('orders')}</span>
                                                    {Number(c.previous_due) > 0 ? (
                                                        <span className="pos-cust-due-badge">
                                                            {t('Old due')}: {tk(c.previous_due)}
                                                        </span>
                                                    ) : (
                                                        <span className="pos-cust-clear-badge">{t('No due')}</span>
                                                    )}
                                                </div>
                                            </button>
                                        ))}
                                    </div>
                                )}

                                {/* Matched Customer Profile: Old Dues & Previous Purchases */}
                                {selectedCustomer && (
                                    <div className="pos-cust-card" data-testid="pos-customer-profile">
                                        <div className="pos-cust-card-top">
                                            <div className="pos-cust-stats sn-num">
                                                <span>{num(selectedCustomer.total_orders || 0)} {t('orders')}</span>
                                                <span aria-hidden="true">·</span>
                                                <span>{t('Spent')}: {tk(selectedCustomer.total_spent || 0)}</span>
                                            </div>
                                            {Array.isArray(selectedCustomer.recent_orders) && selectedCustomer.recent_orders.length > 0 && (
                                                <button
                                                    type="button"
                                                    className="pos-cust-hist-btn"
                                                    onClick={() => setCustHistoryOpen((v) => !v)}
                                                    data-testid="pos-customer-history-toggle"
                                                >
                                                    <History size={12} aria-hidden="true" />
                                                    <span>{t('History')}</span>
                                                    {custHistoryOpen ? <ChevronUp size={12} /> : <ChevronDown size={12} />}
                                                </button>
                                            )}
                                        </div>

                                        {prevDue > 0 && (
                                            <div className="pos-cust-old-due" role="status" data-testid="pos-customer-old-due">
                                                <AlertTriangle size={14} aria-hidden="true" />
                                                <span>{t('Previous due balance')}</span>
                                                <strong className="sn-num">{tk(prevDue)}</strong>
                                            </div>
                                        )}

                                        {custHistoryOpen && Array.isArray(selectedCustomer.recent_orders) && (
                                            <div className="pos-cust-history" data-testid="pos-customer-history-list">
                                                {selectedCustomer.recent_orders.map((o) => (
                                                    <div key={o.id || o.invoice} className="pos-cust-hist-row">
                                                        <div>
                                                            <div className="pos-cust-hist-inv sn-mono">
                                                                {o.invoice} · <span className="sn-num">{toLocaleDigits(o.date || '')}</span>
                                                            </div>
                                                            {o.items_summary && (
                                                                <div className="pos-cust-hist-sub">{o.items_summary}</div>
                                                            )}
                                                        </div>
                                                        <div className="pos-cust-hist-amt sn-num">
                                                            <strong>{tk(o.total)}</strong>
                                                            {Number(o.due) > 0 && (
                                                                <span className="pos-cust-due-badge">{t('Due')} {tk(o.due)}</span>
                                                            )}
                                                        </div>
                                                    </div>
                                                ))}
                                            </div>
                                        )}
                                    </div>
                                )}
                            </div>

                            {/* Pricing Mode Toggle: ONLY ONE active at a time (Discount ৳/% OR Direct Selling Price ৳) */}
                            <div style={{ display: 'flex', flexDirection: 'column', gap: 8 }}>
                                <div className="pos-pay-head" style={{ marginBottom: 0 }}>
                                    <div className="pos-pay-toggles" role="tablist" aria-label={t('Pricing mode')}>
                                        <button
                                            type="button"
                                            role="tab"
                                            aria-selected={pricingMode === 'discount'}
                                            className={`pos-mode-chip ${pricingMode === 'discount' ? 'is-on' : ''}`}
                                            onClick={() => switchPricingMode('discount')}
                                            data-testid="pos-mode-discount"
                                        >
                                            {t('Discount')}
                                        </button>
                                        <button
                                            type="button"
                                            role="tab"
                                            aria-selected={pricingMode === 'selling_price'}
                                            className={`pos-mode-chip ${pricingMode === 'selling_price' ? 'is-on' : ''}`}
                                            onClick={() => switchPricingMode('selling_price')}
                                            data-testid="pos-mode-selling-price"
                                        >
                                            {t('Selling Price')}
                                        </button>
                                    </div>
                                    {pricingMode === 'discount' && (
                                        <div className="pos-pay-toggles" role="group" aria-label={t('Discount type')}>
                                            <button
                                                type="button"
                                                aria-pressed={discountType === 'flat'}
                                                className={`pos-mode-chip ${discountType === 'flat' ? 'is-on' : ''}`}
                                                onClick={() => switchDiscountType('flat')}
                                                data-testid="pos-discount-type-flat"
                                            >
                                                ৳
                                            </button>
                                            <button
                                                type="button"
                                                aria-pressed={discountType === 'percent'}
                                                className={`pos-mode-chip ${discountType === 'percent' ? 'is-on' : ''}`}
                                                onClick={() => switchDiscountType('percent')}
                                                data-testid="pos-discount-type-percent"
                                            >
                                                %
                                            </button>
                                        </div>
                                    )}
                                </div>

                                {pricingMode === 'discount' ? (
                                    <div className="pos-discount-row">
                                        <label htmlFor="pos-discount-input" className="pos-discount-lbl">
                                            {discountType === 'percent' ? `${t('Discount')} (%)` : `${t('Discount')} (৳)`}
                                            {discountType === 'percent' && totals.discount > 0 && (
                                                <span style={{ marginLeft: 6, fontSize: 11, color: 'var(--mut)' }}>
                                                    (= {tk(totals.discount)})
                                                </span>
                                            )}
                                        </label>
                                        <input
                                            id="pos-discount-input"
                                            data-testid="pos-discount-input"
                                            type="number"
                                            min="0"
                                            max={discountType === 'percent' ? '100' : undefined}
                                            step="any"
                                            placeholder="0"
                                            className="sn-input sn-num pos-discount-inp"
                                            value={discountType === 'percent' ? discountPercent : form.data.discount}
                                            onChange={(e) => handleDiscountChange(e.target.value)}
                                        />
                                    </div>
                                ) : (
                                    <div className="pos-discount-row">
                                        <label htmlFor="pos-selling-price-input" className="pos-discount-lbl">
                                            {t('Selling Price')} (৳)
                                            {directSellingPrice !== '' && totals.discount > 0 && (
                                                <span style={{ marginLeft: 6, fontSize: 11, color: 'var(--mut)' }}>
                                                    ({t('Discount')} {tk(totals.discount)})
                                                </span>
                                            )}
                                        </label>
                                        <input
                                            id="pos-selling-price-input"
                                            data-testid="pos-selling-price-input"
                                            type="number"
                                            min="0"
                                            step="any"
                                            placeholder={cart.length > 0 ? String(totals.total) : '0'}
                                            className="sn-input sn-num pos-discount-inp"
                                            value={directSellingPrice}
                                            onChange={(e) => handleDirectSellingPriceChange(e.target.value)}
                                        />
                                    </div>
                                )}
                            </div>

                            {/* 3-Option Payment Status Selector (Full Paid | Partially Paid | Unpaid) */}
                            <div>
                                <div className="pos-pay-head">
                                    <span className="pos-pay-lbl" style={{ marginBottom: 0 }}>{t('Payment Status')}</span>
                                    {paymentMode !== 'unpaid' && (
                                        <div className="pos-pay-toggles">
                                            <button
                                                type="button"
                                                aria-pressed={splitMode}
                                                className={`pos-mode-chip ${splitMode ? 'is-on' : ''}`}
                                                onClick={toggleSplitMode}
                                                data-testid="pos-split-toggle"
                                            >
                                                <Split size={12} aria-hidden="true" />
                                                <span>{t('Split')}</span>
                                            </button>
                                        </div>
                                    )}
                                </div>

                                <div className="pos-pay-modes" role="radiogroup" aria-label={t('Payment Status')} data-testid="pos-payment-modes">
                                    <button
                                        type="button"
                                        role="radio"
                                        aria-checked={paymentMode === 'full_paid'}
                                        className={`pos-pay-mode-btn is-full ${paymentMode === 'full_paid' ? 'is-act' : ''}`}
                                        onClick={() => selectPaymentMode('full_paid')}
                                        data-testid="pos-mode-full"
                                    >
                                        <CheckCircle2 size={13} strokeWidth={2.2} aria-hidden="true" />
                                        <span>{t('Full Paid')}</span>
                                    </button>
                                    <button
                                        type="button"
                                        role="radio"
                                        aria-checked={paymentMode === 'partially_paid'}
                                        className={`pos-pay-mode-btn is-partial ${paymentMode === 'partially_paid' ? 'is-act' : ''}`}
                                        onClick={() => selectPaymentMode('partially_paid')}
                                        data-testid="pos-mode-partial"
                                    >
                                        <Wallet size={13} strokeWidth={2.2} aria-hidden="true" />
                                        <span>{t('Partially Paid')}</span>
                                    </button>
                                    <button
                                        type="button"
                                        role="radio"
                                        aria-checked={paymentMode === 'unpaid'}
                                        className={`pos-pay-mode-btn is-unpaid ${paymentMode === 'unpaid' ? 'is-act' : ''}`}
                                        onClick={() => selectPaymentMode('unpaid')}
                                        data-testid="pos-mode-unpaid"
                                    >
                                        <AlertCircle size={13} strokeWidth={2.2} aria-hidden="true" />
                                        <span>{t('Unpaid')}</span>
                                    </button>
                                </div>

                                {paymentMode === 'unpaid' ? (
                                    <div className="pos-unpaid-box" data-testid="pos-unpaid-box">
                                        <div className="pos-unpaid-row">
                                            <span>{t('Paid now')}</span>
                                            <strong className="sn-num">{tk(0)}</strong>
                                        </div>
                                        <div className="pos-change-readout is-due" data-testid="pos-due-readout">
                                            <span>{t('Total due balance')}</span>
                                            <strong className="sn-num">{tk(paymentSummary.remainingDue)}</strong>
                                        </div>
                                        {prevDue > 0 && paymentSummary.remainingDue > 0 && (
                                            <div className="pos-total-due-note sn-num">
                                                {t('New total customer due')}: <strong>{tk(projectedTotalDue)}</strong>
                                            </div>
                                        )}
                                        <div className="pos-unpaid-hint">
                                            {t('Customer name and mobile number are required for unpaid sales so you can track dues and send reminder SMS.')}
                                        </div>
                                    </div>
                                ) : !splitMode ? (
                                    <>
                                        <div className="pos-pay-grid" role="group" aria-label={t('Payment by')}>
                                            {safeMethods.map((m) => (
                                                <button
                                                    key={m}
                                                    type="button"
                                                    aria-pressed={selectedMethod === m}
                                                    className={`pos-pay-btn ${selectedMethod === m ? 'is-on' : ''}`}
                                                    onClick={() => form.setData('payment_method', m)}
                                                >
                                                    {t(m)}
                                                </button>
                                            ))}
                                        </div>

                                        {!isCashMethod && totals.total > 0 && (
                                            <div className="pos-ref-row">
                                                <input
                                                    type="text"
                                                    className="sn-input sn-mono"
                                                    placeholder={`${t(selectedMethod)} ${t('TrxID / Reference (optional)')}`}
                                                    value={singleRef}
                                                    onChange={(e) => setSingleRef(e.target.value)}
                                                />
                                            </div>
                                        )}

                                        {/* Partially Paid Box (Single Method) */}
                                        {paymentMode === 'partially_paid' && totals.total > 0 && (
                                            <div className="pos-partial-box" data-testid="pos-partial-box">
                                                <div className="pos-cash-top">
                                                    <label htmlFor="pos-partial-in" className="pos-cash-lbl">
                                                        {t('Paid now')} ({t(selectedMethod)})
                                                    </label>
                                                    <input
                                                        id="pos-partial-in"
                                                        type="text"
                                                        inputMode="decimal"
                                                        placeholder="0"
                                                        className="sn-input sn-num pos-cash-inp"
                                                        style={
                                                            paymentSummary.error === 'payment_overpaid'
                                                                ? { borderColor: '#dc2626', background: '#fef2f2', color: '#991b1b' }
                                                                : undefined
                                                        }
                                                        value={partialPaidInput}
                                                        onChange={(e) => {
                                                            const raw = String(e.target.value || '').replace(/[^\d.]/g, '');
                                                            const clean = raw.startsWith('0') && raw.length > 1 && raw[1] !== '.'
                                                                ? raw.replace(/^0+/, '') || '0'
                                                                : raw;
                                                            setPartialPaidInput(clean);
                                                        }}
                                                    />
                                                </div>
                                                {paymentSummary.error === 'payment_overpaid' && (
                                                    <div
                                                        className="text-xs font-semibold mt-1"
                                                        role="alert"
                                                        data-testid="pos-overpaid-error"
                                                        style={{ color: '#dc2626' }}
                                                    >
                                                        {t('Paid amount cannot exceed the bill total')} ({tk(totals.total)}).
                                                    </div>
                                                )}
                                                {paymentSummary.error === 'partial_requires_amount' && (
                                                    <div
                                                        className="text-xs font-medium mt-1"
                                                        role="status"
                                                        data-testid="pos-partial-empty-hint"
                                                        style={{ color: '#b45309' }}
                                                    >
                                                        {t('Enter an amount greater than 0 (up to')} {tk(totals.total)}).
                                                    </div>
                                                )}
                                                <div className="pos-cash-quick">
                                                    <button
                                                        type="button"
                                                        className="pos-quick-note"
                                                        onClick={() => setPartialPaidInput(String(Math.floor(totals.total * 0.25)))}
                                                    >
                                                        25%
                                                    </button>
                                                    <button
                                                        type="button"
                                                        className="pos-quick-note"
                                                        onClick={() => setPartialPaidInput(String(Math.floor(totals.total * 0.5)))}
                                                    >
                                                        50%
                                                    </button>
                                                    <button
                                                        type="button"
                                                        className="pos-quick-note"
                                                        onClick={() => setPartialPaidInput(String(Math.floor(totals.total * 0.75)))}
                                                    >
                                                        75%
                                                    </button>
                                                </div>
                                                <div className="pos-change-readout is-due" data-testid="pos-due-readout">
                                                    <span>{t('Due left')}</span>
                                                    <strong className="sn-num">{tk(paymentSummary.remainingDue)}</strong>
                                                </div>
                                                {prevDue > 0 && paymentSummary.remainingDue > 0 && (
                                                    <div className="pos-total-due-note sn-num">
                                                        {t('New total customer due')}: <strong>{tk(projectedTotalDue)}</strong>
                                                    </div>
                                                )}
                                            </div>
                                        )}

                                        {/* Cash Received & Instant Change Calculator (when full paid) */}
                                        {paymentMode === 'full_paid' && isCashMethod && totals.total > 0 && (
                                            <div className="pos-cash-box">
                                                <div className="pos-cash-top">
                                                    <label htmlFor="pos-cash-in" className="pos-cash-lbl">
                                                        {t('Cash received')}
                                                    </label>
                                                    <input
                                                        id="pos-cash-in"
                                                        type="number"
                                                        min="0"
                                                        placeholder={String(totals.total)}
                                                        className="sn-input sn-num pos-cash-inp"
                                                        value={cashReceived}
                                                        onChange={(e) => setCashReceived(e.target.value)}
                                                    />
                                                </div>
                                                <div className="pos-cash-quick">
                                                    <button
                                                        type="button"
                                                        className="pos-quick-note"
                                                        onClick={() => setCashReceived(String(totals.total))}
                                                    >
                                                        {t('Exact')}
                                                    </button>
                                                    {[100, 500, 1000].map((amt) => (
                                                        <button
                                                            key={amt}
                                                            type="button"
                                                            className="pos-quick-note sn-num"
                                                            onClick={() => setCashReceived(String((Number(cashReceived) || 0) + amt))}
                                                        >
                                                            +{tk(amt)}
                                                        </button>
                                                    ))}
                                                    {cashReceived !== '' && (
                                                        <button
                                                            type="button"
                                                            className="pos-quick-note"
                                                            aria-label={t('Clear cash received')}
                                                            onClick={() => setCashReceived('')}
                                                        >
                                                            <Delete size={12} aria-hidden="true" />
                                                        </button>
                                                    )}
                                                </div>
                                                {cashInfo.hasInput && (
                                                    <div className={`pos-change-readout ${cashInfo.short > 0 ? 'is-short' : 'is-ok'}`}>
                                                        <span>{cashInfo.short > 0 ? t('Short') : t('Change due')}</span>
                                                        <strong className="sn-num">
                                                            {tk(cashInfo.short > 0 ? cashInfo.short : cashInfo.change)}
                                                        </strong>
                                                    </div>
                                                )}
                                            </div>
                                        )}
                                    </>
                                ) : (
                                    /* Multi-Method Split Payment Panel */
                                    <div className="pos-split-box" data-testid="pos-split-box">
                                        {splitLines.map((line, idx) => {
                                            const isCashLine = String(line.method).toLowerCase() === 'cash';
                                            return (
                                                <div key={line.id} className="pos-split-row">
                                                    <div className="pos-split-row-top">
                                                        <select
                                                            className="sn-select pos-split-sel"
                                                            aria-label={`${t('Payment method')} ${idx + 1}`}
                                                            value={line.method}
                                                            onChange={(e) => updateSplitLine(line.id, { method: e.target.value })}
                                                        >
                                                            {safeMethods.map((m) => (
                                                                <option key={m} value={m}>{t(m)}</option>
                                                            ))}
                                                        </select>
                                                        <input
                                                            type="number"
                                                            min="0"
                                                            placeholder="0"
                                                            className="sn-input sn-num pos-split-amt"
                                                            aria-label={`${t('Amount')} ${idx + 1}`}
                                                            value={line.amount}
                                                            onChange={(e) => updateSplitLine(line.id, { amount: e.target.value })}
                                                        />
                                                        <button
                                                            type="button"
                                                            className="pos-quick-note"
                                                            title={t('Fill remaining amount')}
                                                            onClick={() => fillRemainingOnSplitLine(line.id)}
                                                        >
                                                            {t('Rem')}
                                                        </button>
                                                        {splitLines.length > 1 && (
                                                            <button
                                                                type="button"
                                                                className="pos-line-del"
                                                                aria-label={t('Remove')}
                                                                onClick={() => removeSplitLine(line.id)}
                                                            >
                                                                <X size={14} />
                                                            </button>
                                                        )}
                                                    </div>
                                                    {!isCashLine && (
                                                        <input
                                                            type="text"
                                                            className="sn-input sn-mono pos-split-ref"
                                                            placeholder={`${t(line.method)} ${t('TrxID / Reference (optional)')}`}
                                                            value={line.reference}
                                                            onChange={(e) => updateSplitLine(line.id, { reference: e.target.value })}
                                                        />
                                                    )}
                                                </div>
                                            );
                                        })}

                                        {splitLines.length < safeMethods.length && (
                                            <button
                                                type="button"
                                                className="pos-split-add"
                                                onClick={addSplitLine}
                                                data-testid="pos-split-add-line"
                                            >
                                                <Plus size={13} aria-hidden="true" />
                                                <span>{t('Add payment method')}</span>
                                            </button>
                                        )}

                                        {totals.total > 0 && (
                                            <div className="pos-split-summary">
                                                <div className="pos-tot-row">
                                                    <span>{t('Paid total')}</span>
                                                    <strong className="sn-num">{tk(paymentSummary.totalPaid)}</strong>
                                                </div>
                                                {paymentSummary.changeDue > 0 && (
                                                    <div className="pos-change-readout is-ok">
                                                        <span>{t('Change due')}</span>
                                                        <strong className="sn-num">{tk(paymentSummary.changeDue)}</strong>
                                                    </div>
                                                )}
                                                {paymentSummary.remainingDue > 0 && (
                                                    <div className={`pos-change-readout ${allowPartial ? 'is-due' : 'is-short'}`} data-testid="pos-split-remaining">
                                                        <span>{allowPartial ? t('Due left') : t('Remaining to allocate')}</span>
                                                        <strong className="sn-num">{tk(paymentSummary.remainingDue)}</strong>
                                                    </div>
                                                )}
                                            </div>
                                        )}
                                    </div>
                                )}
                            </div>

                            {/* Totals Summary */}
                            <div className="pos-totals">
                                <div className="pos-tot-row">
                                    <span>{t('Subtotal')}</span>
                                    <strong className="sn-num">{tk(totals.subtotal)}</strong>
                                </div>
                                {totals.discount > 0 && (
                                    <div className="pos-tot-row is-disc">
                                        <span>{t('Discount')}</span>
                                        <strong className="sn-num">− {tk(totals.discount)}</strong>
                                    </div>
                                )}
                                <div className="pos-tot-row is-grand">
                                    <span>{t('Total')}</span>
                                    <span className="sn-num">{tk(totals.total)}</span>
                                </div>
                            </div>

                            {/* Validation Guards: Points Zero or Due Without Customer */}
                            {tokenGateBlocked && (
                                <div className="pos-points-block" role="alert">
                                    <AlertCircle size={16} strokeWidth={2} aria-hidden="true" />
                                    <div className="pos-points-block-txt">
                                        <strong>
                                            {t('Points balance is')} {num(pointsBalance ?? 0)} — {t('POS checkout paused')}
                                        </strong>
                                        <Link href="/billing">{t('See Points & Billing')} →</Link>
                                    </div>
                                </div>
                            )}

                            {!tokenGateBlocked && submitGuard.reason === 'due_requires_customer' && (
                                <div className="pos-due-warn" role="alert" data-testid="pos-due-customer-guard">
                                    <AlertTriangle size={15} aria-hidden="true" />
                                    <span>{t('Enter customer phone and name to leave a due balance.')}</span>
                                </div>
                            )}

                            {!tokenGateBlocked && submitGuard.reason === 'payment_overpaid' && (
                                <div className="pos-due-warn" role="alert" data-testid="pos-overpaid-guard" style={{ borderColor: '#fecaca', background: '#fef2f2', color: '#991b1b' }}>
                                    <AlertCircle size={15} aria-hidden="true" />
                                    <span>{t('Paid amount cannot exceed the bill total')} ({tk(totals.total)}).</span>
                                </div>
                            )}

                            {!tokenGateBlocked && submitGuard.reason === 'partial_requires_amount' && (
                                <div className="pos-due-warn" role="alert" data-testid="pos-partial-amount-guard">
                                    <AlertCircle size={15} aria-hidden="true" />
                                    <span>{t('Enter the partial amount paid now before completing the sale.')}</span>
                                </div>
                            )}

                            {!tokenGateBlocked && submitGuard.reason === 'payment_short' && (
                                <div className="pos-due-warn" role="alert">
                                    <AlertCircle size={15} aria-hidden="true" />
                                    <span>{t('Payment is less than total. Enable Partial / Due to record a due balance.')}</span>
                                </div>
                            )}

                            {/* Giant Emerald Counter Checkout CTA */}
                            <button
                                type="button"
                                className="pos-complete-btn"
                                disabled={!submitGuard.ok}
                                onClick={complete}
                                data-testid="pos-complete-btn"
                            >
                                <span>
                                    {form.processing
                                        ? t('Saving...')
                                        : tokenGateBlocked
                                            ? t('Top up points to complete sale')
                                            : paymentSummary.remainingDue > 0 && allowPartial
                                                ? `${t('Complete with Due')} · ${tk(paymentSummary.effectivePaid)} ${t('paid')}`
                                                : `${t('Complete Sale')} · ${tk(totals.total)}`}
                                </span>
                                <kbd className="pos-cta-kbd">F9</kbd>
                            </button>

                            {form.errors.items && (
                                <div className="pos-form-err" role="alert">{form.errors.items}</div>
                            )}

                            <div className="pos-shortcuts-hint">
                                <span>F2 {t('Scan')}</span>
                                <span aria-hidden="true">·</span>
                                <span>F4 {t('Search')}</span>
                                <span aria-hidden="true">·</span>
                                <span>F8 {t('Hold')}</span>
                                <span aria-hidden="true">·</span>
                                <span>F9 {t('Complete')}</span>
                            </div>
                        </div>
                    </aside>
                </div>

                {/* Mobile Sticky Switch Bar (< 768px) */}
                <div className="pos-mobile-dock">
                    <button
                        type="button"
                        className={`pos-dock-tab ${mobilePane === 'catalog' ? 'is-on' : ''}`}
                        onClick={() => setMobilePane('catalog')}
                    >
                        <ShoppingBag size={16} aria-hidden="true" />
                        <span>{t('Products')} ({num(shown.length)})</span>
                    </button>
                    <button
                        type="button"
                        className={`pos-dock-tab is-bill ${mobilePane === 'bill' ? 'is-on' : ''}`}
                        onClick={() => setMobilePane('bill')}
                    >
                        <ShoppingCart size={16} aria-hidden="true" />
                        <span className="sn-num">
                            {t('Bill')} ({num(totals.itemCount)}) · {tk(totals.total)}
                        </span>
                    </button>
                </div>
            </div>

            {/* Variant Picker Modal */}
            {variantOf && (
                <div className="overlay" onClick={() => setVariantOf(null)}>
                    <div
                        className="modal sn-modal"
                        style={{ maxWidth: 460, width: '94vw', padding: 0 }}
                        role="dialog"
                        aria-modal="true"
                        aria-label={variantOf.name}
                        onClick={(e) => e.stopPropagation()}
                    >
                        <div className="sn-modal-head">
                            <div>
                                <h3 className="sn-modal-title">{variantOf.name}</h3>
                                <div className="sn-modal-sub">{t('Choose size / colour')}</div>
                            </div>
                            <button
                                type="button"
                                className="sn-icon-btn"
                                aria-label={t('Close')}
                                onClick={() => setVariantOf(null)}
                            >
                                <X size={16} />
                            </button>
                        </div>

                        <div className="sn-modal-body pos-variant-list">
                            {(variantOf.variants || []).map((v) => {
                                const vs = resolveStockState(v);
                                const vOut = !vs.inStock;
                                return (
                                    <button
                                        key={v.id}
                                        type="button"
                                        disabled={vOut}
                                        className={`pos-variant-row ${vOut ? 'is-out' : ''}`}
                                        onClick={() => {
                                            handleAddProduct(variantOf, v);
                                            setVariantOf(null);
                                        }}
                                    >
                                        <div className="pos-variant-left">
                                            <b>{v.name}</b>
                                            {v.sku && <span className="sn-mono">{v.sku}</span>}
                                        </div>
                                        <div className="pos-variant-right">
                                            <strong className="sn-num">{tk(v.price)}</strong>
                                            <span className={`sn-num ${vOut ? 'is-bad' : vs.low ? 'is-warn' : ''}`}>
                                                {vOut
                                                    ? t('Out of stock')
                                                    : vs.known
                                                        ? `${t('Stock')}: ${num(vs.qty)}`
                                                        : t('In stock')}
                                            </span>
                                        </div>
                                    </button>
                                );
                            })}
                        </div>

                        <div className="sn-modal-foot">
                            <button type="button" className="sn-btn" onClick={() => setVariantOf(null)}>
                                {t('Cancel')}
                            </button>
                        </div>
                    </div>
                </div>
            )}

            {/* Held Bills Modal */}
            {heldOpen && (
                <div className="overlay" onClick={() => setHeldOpen(false)}>
                    <div
                        className="modal sn-modal"
                        style={{ maxWidth: 500, width: '94vw', padding: 0 }}
                        role="dialog"
                        aria-modal="true"
                        aria-label={t('Held Bills')}
                        onClick={(e) => e.stopPropagation()}
                    >
                        <div className="sn-modal-head">
                            <div>
                                <h3 className="sn-modal-title">{t('Held Bills')}</h3>
                                <div className="sn-modal-sub">{t('Paused counter bills stored on this terminal')}</div>
                            </div>
                            <button
                                type="button"
                                className="sn-icon-btn"
                                aria-label={t('Close')}
                                onClick={() => setHeldOpen(false)}
                            >
                                <X size={16} />
                            </button>
                        </div>

                        <div className="sn-modal-body">
                            {heldList.length === 0 ? (
                                <div className="pos-cart-empty" style={{ padding: '24px 12px' }}>
                                    <Archive size={24} strokeWidth={1.6} aria-hidden="true" />
                                    <div>{t('No held bills right now.')}</div>
                                    <small>{t('Press Hold (F8) while billing to pause for the next customer.')}</small>
                                </div>
                            ) : (
                                <div className="pos-held-list">
                                    {heldList.map((h) => (
                                        <div key={h.id} className="pos-held-row">
                                            <div className="pos-held-info">
                                                <b>{h.customer_name || t('Walk-in Customer')}</b>
                                                <div className="sn-num">
                                                    {toLocaleDigits(h.createdAt || '')} · {num(h.itemCount)} {t('items')} ·{' '}
                                                    <strong>{tk(h.total)}</strong>
                                                </div>
                                            </div>
                                            <div className="pos-held-acts">
                                                <button
                                                    type="button"
                                                    className="sn-btn sn-btn-pri sn-btn-sm"
                                                    onClick={() => resumeHeldBill(h)}
                                                >
                                                    <Play size={13} aria-hidden="true" />
                                                    <span>{t('Resume')}</span>
                                                </button>
                                                <button
                                                    type="button"
                                                    className="sn-icon-btn"
                                                    aria-label={t('Delete')}
                                                    onClick={() => setHeldList((prev) => prev.filter((x) => x.id !== h.id))}
                                                >
                                                    <Trash2 size={15} />
                                                </button>
                                            </div>
                                        </div>
                                    ))}
                                </div>
                            )}
                        </div>

                        <div className="sn-modal-foot">
                            <button type="button" className="sn-btn" onClick={() => setHeldOpen(false)}>
                                {t('Close')}
                            </button>
                        </div>
                    </div>
                </div>
            )}

            {/* POS Return & Exchange Modal */}
            {returnOf && (
                <PosReturnExchangeModal
                    receipt={returnOf}
                    products={products}
                    paymentMethods={safeMethods}
                    onClose={() => setReturnOf(null)}
                    onCompleted={(res) => {
                        flash(
                            'ok',
                            res.mode === 'exchange'
                                ? `${t('Exchange recorded')} (${res.invoice})`
                                : `${t('Return & refund recorded')} (${res.invoice})`,
                        );
                    }}
                />
            )}

            {/* Real Inventory Barcode Label Modal */}
            {barcodeOf && (
                <BarcodeModal
                    product={barcodeOf}
                    variants={barcodeOf.variants || []}
                    businessName={businessName}
                    close={() => setBarcodeOf(null)}
                />
            )}
        </AppLayout>
    );
}
