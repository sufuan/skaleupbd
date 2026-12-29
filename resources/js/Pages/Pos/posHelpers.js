/**
 * Pure counter math, barcode resolution, stock guards, split/partial payment,
 * customer due lookup, category filtering, return/exchange math, and held-bill helpers for POS.
 * Never fabricates stock numbers when a prop only supplies a boolean, never allows
 * selling stock-0 items or exceeding available quantity, and never bypasses tokenGate.
 */

export const LOW_STOCK_THRESHOLD = 5;
export const HELD_STORAGE_PREFIX = 'sn_pos_held_v1_';

export function resolveStockState(entity) {
    if (!entity) {
        return { qty: 0, known: true, inStock: false, low: false };
    }
    const raw = entity.available;
    if (raw === false || raw === null || raw === undefined || raw === '') {
        return { qty: 0, known: true, inStock: false, low: false };
    }
    if (raw === true) {
        return { qty: 9999, known: false, inStock: true, low: false };
    }
    const num = Math.max(0, Math.floor(Number(raw) || 0));
    return {
        qty: num,
        known: true,
        inStock: num > 0,
        low: num > 0 && num <= LOW_STOCK_THRESHOLD,
    };
}

export function getProductSummaryStock(product) {
    if (!product) {
        return { qty: 0, known: true, inStock: false, low: false, hasVariants: false };
    }
    const variants = Array.isArray(product.variants) ? product.variants : [];
    if (variants.length === 0) {
        return { ...resolveStockState(product), hasVariants: false };
    }

    const states = variants.map(resolveStockState);
    const anyInStock = states.some((s) => s.inStock);
    const allKnown = states.every((s) => s.known);
    const totalQty = allKnown ? states.reduce((sum, s) => sum + s.qty, 0) : 0;
    const anyLow = states.some((s) => s.low);
    return {
        qty: totalQty,
        known: allKnown,
        inStock: anyInStock,
        low: anyInStock && (anyLow || (allKnown && totalQty <= LOW_STOCK_THRESHOLD)),
        hasVariants: true,
    };
}

export function getCartLineKey(productId, variantId = null) {
    return variantId ? `${productId}-${variantId}` : `${productId}`;
}

/**
 * Matches scanned code in exact counter precedence:
 * 1. product.barcode
 * 2. variant.barcode or variant.sku
 * 3. product.sku
 */
export function resolveScanCode(products = [], rawCode = '') {
    const code = String(rawCode ?? '').trim().toLowerCase();
    if (!code) return null;

    for (const p of products) {
        if (String(p.barcode ?? '').trim().toLowerCase() === code) {
            return { product: p, variant: null };
        }
    }

    for (const p of products) {
        const variants = Array.isArray(p.variants) ? p.variants : [];
        const v = variants.find(
            (x) =>
                String(x.barcode ?? '').trim().toLowerCase() === code ||
                String(x.sku ?? '').trim().toLowerCase() === code,
        );
        if (v) return { product: p, variant: v };
    }

    for (const p of products) {
        if (String(p.sku ?? '').trim().toLowerCase() === code) {
            return { product: p, variant: null };
        }
    }

    return null;
}

export function addCartLine(cart = [], product, variant = null) {
    if (!product) return { cart, status: 'not_found' };
    const variants = Array.isArray(product.variants) ? product.variants : [];
    if (!variant && variants.length > 0) {
        return { cart, status: 'choose_variant' };
    }

    const stock = resolveStockState(variant || product);
    if (!stock.inStock) {
        return { cart, status: 'out_of_stock' };
    }

    const key = getCartLineKey(product.id, variant ? variant.id : null);
    const existing = cart.find((l) => l.key === key);

    if (existing) {
        if (existing.qty >= stock.qty) {
            return { cart, status: 'max_stock' };
        }
        return {
            cart: cart.map((l) => (l.key === key ? { ...l, qty: l.qty + 1 } : l)),
            status: 'added',
        };
    }

    const unitPrice = Number(variant ? variant.price : product.price) || 0;
    const nextLine = {
        key,
        product_id: product.id,
        variant_id: variant ? variant.id : null,
        name: product.name,
        variant_name: variant ? variant.name : null,
        sku: (variant ? variant.sku : product.sku) || product.sku || '',
        image: product.image || null,
        price: unitPrice,
        catalogPrice: unitPrice,
        customPriceEdited: false,
        qty: 1,
        max: stock.qty,
        stockKnown: stock.known,
    };

    return {
        cart: [...cart, nextLine],
        status: 'added',
    };
}

export function setCartLineQty(cart = [], key, qty) {
    const clean = Math.floor(Number(qty) || 0);
    return cart
        .map((l) => {
            if (l.key !== key) return l;
            const capped = Math.max(0, Math.min(clean, l.max));
            return { ...l, qty: capped };
        })
        .filter((l) => l.qty > 0);
}

export function calcPosTotals(cart = [], rawDiscount = 0) {
    const subtotal = cart.reduce((sum, l) => sum + (Number(l.price) || 0) * (Number(l.qty) || 0), 0);
    const reqDiscount = Math.max(0, Number(rawDiscount) || 0);
    const discount = Math.min(reqDiscount, subtotal);
    const total = Math.max(0, subtotal - discount);
    const itemCount = cart.reduce((sum, l) => sum + (Number(l.qty) || 0), 0);
    return { subtotal, discount, total, itemCount };
}

export function calcCashChange(total, receivedRaw) {
    if (receivedRaw === '' || receivedRaw === null || receivedRaw === undefined) {
        return { hasInput: false, received: 0, change: 0, short: 0 };
    }
    const received = Math.max(0, Number(receivedRaw) || 0);
    const cleanTotal = Math.max(0, Number(total) || 0);
    const diff = received - cleanTotal;
    return {
        hasInput: true,
        received,
        change: diff >= 0 ? diff : 0,
        short: diff < 0 ? Math.abs(diff) : 0,
    };
}

export function normalizePosCategories(products = [], explicitCategories = []) {
    const countsById = new Map();
    const countsByName = new Map();
    const derived = new Map();

    for (const p of products) {
        const cid = p.category_id ?? null;
        const cname = String(p.category_name || p.category || '').trim();
        if (cid !== null && cid !== undefined && cid !== '') {
            countsById.set(String(cid), (countsById.get(String(cid)) || 0) + 1);
        }
        if (cname) {
            countsByName.set(cname.toLowerCase(), (countsByName.get(cname.toLowerCase()) || 0) + 1);
            const key = cid !== null && cid !== undefined && cid !== '' ? String(cid) : cname.toLowerCase();
            if (!derived.has(key)) {
                derived.set(key, {
                    id: cid !== null && cid !== undefined && cid !== '' ? cid : cname,
                    name: cname,
                    slug: cname.toLowerCase().replace(/[^a-z0-9]+/g, '-'),
                });
            }
        }
    }

    const source = Array.isArray(explicitCategories) && explicitCategories.length > 0
        ? explicitCategories
        : Array.from(derived.values());

    return source.map((c) => {
        const idCount = c.id !== undefined && c.id !== null ? countsById.get(String(c.id)) : undefined;
        const nameCount = countsByName.get(String(c.name || '').trim().toLowerCase()) || 0;
        return {
            id: c.id ?? c.slug ?? c.name,
            name: c.name,
            slug: c.slug || String(c.name || '').toLowerCase().replace(/[^a-z0-9]+/g, '-'),
            count: idCount !== undefined ? idCount : nameCount,
        };
    });
}

function buildProductSearchHaystack(p) {
    const parts = [
        p.name,
        p.sku,
        p.barcode,
        p.category_name,
        p.category,
        p.brand,
        p.aliases,
        Array.isArray(p.tags) ? p.tags.join(' ') : p.tags,
        p.short_description,
    ];
    const variants = Array.isArray(p.variants) ? p.variants : [];
    for (const v of variants) {
        parts.push(v.name, v.sku, v.barcode);
    }
    return parts
        .filter((x) => x !== null && x !== undefined && String(x).trim() !== '')
        .join(' ')
        .toLowerCase();
}

export function filterPosProducts(products = [], { query = '', tab = 'all', category = 'all' } = {}) {
    const q = String(query || '').trim().toLowerCase();
    const tokens = q ? q.split(/\s+/).filter(Boolean) : [];
    const cat = category === null || category === undefined || category === '' ? 'all' : String(category);

    return products.filter((p) => {
        if (cat !== 'all') {
            const matchesId = p.category_id !== undefined && p.category_id !== null && String(p.category_id) === cat;
            const matchesName = String(p.category_name || p.category || '').trim().toLowerCase() === cat.toLowerCase();
            if (!matchesId && !matchesName) return false;
        }

        const stock = getProductSummaryStock(p);
        if (tab === 'in_stock' && !stock.inStock) return false;
        if (tab === 'low_stock' && !stock.low) return false;
        if (tab === 'out_of_stock' && stock.inStock) return false;
        if (tab === 'variants' && !stock.hasVariants) return false;
        if (tokens.length === 0) return true;

        const haystack = buildProductSearchHaystack(p);
        return tokens.every((tok) => haystack.includes(tok));
    });
}

/**
 * Smart product suggestions for POS sellers with or without a barcode scanner.
 * - Empty query: suggests top in-stock (featured first) products for 1-click add.
 * - Non-empty query: ranks across barcode, SKU, name, tags/aliases, brand, category, variants & description.
 */
export function suggestPosProducts(products = [], rawQuery = '', limit = 6) {
    const list = Array.isArray(products) ? products : [];
    if (list.length === 0) return [];

    const q = String(rawQuery || '').trim().toLowerCase();
    if (!q) {
        return list
            .map((p) => {
                const stock = getProductSummaryStock(p);
                return { product: p, variant: null, stock, score: (stock.inStock ? 50 : 0) + (p.featured ? 20 : 0) + Math.min(stock.qty, 20) };
            })
            .filter((item) => item.stock.inStock)
            .sort((a, b) => b.score - a.score || String(a.product.name || '').localeCompare(String(b.product.name || '')))
            .slice(0, limit)
            .map(({ product, variant, stock }) => ({
                product,
                variant,
                inStock: stock.inStock,
                stockQty: stock.qty,
                stockKnown: stock.known,
                matchTag: product.category || product.sku || '',
            }));
    }

    const tokens = q.split(/\s+/).filter(Boolean);
    const scored = [];

    for (const p of list) {
        const haystack = buildProductSearchHaystack(p);
        if (!tokens.every((tok) => haystack.includes(tok))) continue;

        const stock = getProductSummaryStock(p);
        const nameL = String(p.name || '').toLowerCase();
        const skuL = String(p.sku || '').toLowerCase();
        const bcL = String(p.barcode || '').toLowerCase();
        const aliasesL = String(p.aliases || (Array.isArray(p.tags) ? p.tags.join(', ') : p.tags) || '').toLowerCase();
        const catL = String(p.category_name || p.category || '').toLowerCase();
        const brandL = String(p.brand || '').toLowerCase();
        const variants = Array.isArray(p.variants) ? p.variants : [];

        let score = 40;
        let matchedVariant = null;
        let matchTag = '';

        const exactVariant = variants.find(
            (v) =>
                String(v.barcode || '').toLowerCase() === q ||
                String(v.sku || '').toLowerCase() === q,
        );
        if (bcL === q || skuL === q) {
            score = 130;
            matchTag = bcL === q ? 'Barcode' : 'SKU';
        } else if (exactVariant) {
            score = 125;
            matchedVariant = exactVariant;
            matchTag = exactVariant.sku || exactVariant.name || 'Variant';
        } else if (nameL === q) {
            score = 115;
            matchTag = p.sku || p.category || '';
        } else if (nameL.startsWith(q)) {
            score = 100;
            matchTag = p.sku || p.category || '';
        } else if (skuL.includes(q) || bcL.includes(q)) {
            score = 92;
            matchTag = p.sku || p.barcode || '';
        } else if (nameL.includes(q)) {
            score = 85;
            matchTag = p.category || p.sku || '';
        } else if (aliasesL.includes(q) || tokens.some((tok) => aliasesL.includes(tok))) {
            score = 78;
            matchTag = p.aliases ? String(p.aliases).split(',')[0].trim() : 'Tag';
        } else if (catL.includes(q) || brandL.includes(q)) {
            score = 68;
            matchTag = p.category || p.brand || '';
        } else {
            const partialVar = variants.find(
                (v) =>
                    String(v.name || '').toLowerCase().includes(q) ||
                    String(v.sku || '').toLowerCase().includes(q),
            );
            if (partialVar) {
                score = 72;
                matchedVariant = partialVar;
                matchTag = partialVar.name || partialVar.sku || '';
            }
        }

        if (stock.inStock) score += 15;
        if (p.featured) score += 3;

        scored.push({
            product: p,
            variant: matchedVariant,
            inStock: stock.inStock,
            stockQty: stock.qty,
            stockKnown: stock.known,
            matchTag: matchTag || p.category || p.sku || '',
            score,
        });
    }

    scored.sort((a, b) => b.score - a.score || String(a.product.name || '').localeCompare(String(b.product.name || '')));
    return scored.slice(0, limit);
}

export function normalizeBdPhone(raw = '') {
    const digits = String(raw || '').replace(/\D+/g, '');
    if (digits.startsWith('880') && digits.length >= 13) return `0${digits.slice(3)}`;
    return digits;
}

export function lookupPosCustomers(customers = [], rawQuery = '', limit = 8) {
    const list = Array.isArray(customers) ? customers : [];
    const trimmed = String(rawQuery || '').trim();
    if (!trimmed) return [];

    const qLower = trimmed.toLowerCase();
    const qDigits = normalizeBdPhone(trimmed);
    const scored = [];

    for (const c of list) {
        const phoneDigits = normalizeBdPhone(c.phone || '');
        const nameLower = String(c.name || '').toLowerCase();
        let score = 0;

        if (qDigits && phoneDigits === qDigits) score = 100;
        else if (qDigits && phoneDigits.startsWith(qDigits)) score = 80;
        else if (qDigits && phoneDigits.includes(qDigits)) score = 60;
        else if (nameLower === qLower) score = 55;
        else if (nameLower.startsWith(qLower)) score = 45;
        else if (nameLower.includes(qLower)) score = 30;

        if (score > 0) {
            scored.push({ customer: c, score });
        }
    }

    scored.sort((a, b) => b.score - a.score || (Number(b.customer.previous_due) || 0) - (Number(a.customer.previous_due) || 0));
    return scored.slice(0, limit).map((x) => x.customer);
}

export function calcSplitPaymentSummary({ grandTotal = 0, payments = [], allowPartial = false } = {}) {
    const cleanTotal = Math.max(0, Number(grandTotal) || 0);
    const cleanLines = (Array.isArray(payments) ? payments : []).map((p) => ({
        method: String(p.method || 'Cash'),
        amount: Math.max(0, Number(p.amount) || 0),
        reference: String(p.reference || '').trim(),
    }));
    const activeLines = cleanLines.filter((p) => p.amount > 0);
    const totalPaid = activeLines.reduce((sum, p) => sum + p.amount, 0);
    const remainingDue = Math.max(0, cleanTotal - totalPaid);
    const changeDue = Math.max(0, totalPaid - cleanTotal);
    const isSplit = activeLines.length > 1;

    let primaryMethod = 'Due';
    if (activeLines.length === 1) primaryMethod = activeLines[0].method;
    else if (activeLines.length > 1) primaryMethod = 'Split';
    else if (cleanLines.length > 0 && cleanTotal === 0) primaryMethod = cleanLines[0].method;

    let valid = true;
    let error = null;
    if (cleanTotal > 0 && !allowPartial && remainingDue > 0) {
        valid = false;
        error = 'payment_short';
    }

    return {
        grandTotal: cleanTotal,
        totalPaid,
        effectivePaid: Math.min(cleanTotal, totalPaid),
        remainingDue,
        changeDue,
        isSplit,
        primaryMethod,
        activeLines,
        valid,
        error,
    };
}

export function canCompletePosSale({
    cart = [],
    tokenGateBlocked = false,
    processing = false,
    dueAmount = 0,
    customerName = '',
    customerPhone = '',
    paymentValid = true,
    paymentError = null,
}) {
    if (tokenGateBlocked) return { ok: false, reason: 'points_blocked' };
    if (processing) return { ok: false, reason: 'processing' };
    if (!Array.isArray(cart) || cart.length === 0) return { ok: false, reason: 'empty_cart' };
    if (!paymentValid) return { ok: false, reason: paymentError || 'payment_short' };
    const cleanDue = Math.max(0, Number(dueAmount) || 0);
    if (cleanDue > 0) {
        const hasName = String(customerName || '').trim().length > 0;
        const hasPhone = normalizeBdPhone(customerPhone).length >= 6;
        if (!hasName || !hasPhone) {
            return { ok: false, reason: 'due_requires_customer' };
        }
    }
    return { ok: true, reason: null };
}

export function calcReturnExchangeTotals({ returnItems = [], exchangeItems = [] } = {}) {
    let returnValue = 0;
    let returnQty = 0;
    for (const item of Array.isArray(returnItems) ? returnItems : []) {
        const q = Math.max(0, Math.floor(Number(item.qty) || 0));
        const unit = Math.max(0, Number(item.unit_price ?? item.price) || 0);
        returnQty += q;
        returnValue += q * unit;
    }

    let exchangeValue = 0;
    let exchangeQty = 0;
    for (const item of Array.isArray(exchangeItems) ? exchangeItems : []) {
        const q = Math.max(0, Math.floor(Number(item.qty) || 0));
        const unit = Math.max(0, Number(item.unit_price ?? item.price) || 0);
        exchangeQty += q;
        exchangeValue += q * unit;
    }

    const netDiff = exchangeValue - returnValue;
    let direction = 'even';
    let settlementAmount = 0;
    if (netDiff > 0) {
        direction = 'collect';
        settlementAmount = netDiff;
    } else if (netDiff < 0) {
        direction = 'refund';
        settlementAmount = Math.abs(netDiff);
    }

    return {
        returnQty,
        returnValue,
        exchangeQty,
        exchangeValue,
        netDiff,
        direction,
        settlementAmount,
        mode: exchangeQty > 0 ? 'exchange' : 'return',
        canSubmit: returnQty > 0,
    };
}

export function classifyPosPaymentStatus(grandTotal = 0, paid = 0) {
    const cleanTotal = Math.max(0, Number(grandTotal) || 0);
    const cleanPaid = Math.max(0, Number(paid) || 0);
    if (cleanTotal <= 0 || cleanPaid >= cleanTotal - 0.005) return 'full_paid';
    if (cleanPaid > 0.005) return 'partially_paid';
    return 'unpaid';
}

export function computePosPaymentState({
    paymentMode = 'full_paid',
    grandTotal = 0,
    splitMode = false,
    splitLines = [],
    selectedMethod = 'Cash',
    singleRef = '',
    isCashMethod = false,
    cashInfo = { hasInput: false, received: 0 },
    partialPaidInput = '',
} = {}) {
    const cleanTotal = Math.max(0, Number(grandTotal) || 0);
    if (paymentMode === 'unpaid') {
        return {
            ...calcSplitPaymentSummary({
                grandTotal: cleanTotal,
                payments: [],
                allowPartial: true,
            }),
            paymentMode: 'unpaid',
            primaryMethod: 'Due',
            activeLines: [],
        };
    }

    if (paymentMode === 'partially_paid') {
        if (splitMode) {
            const summary = calcSplitPaymentSummary({
                grandTotal: cleanTotal,
                payments: splitLines,
                allowPartial: true,
            });
            let valid = summary.valid;
            let error = summary.error;
            if (cleanTotal > 0 && summary.totalPaid > cleanTotal + 0.005) {
                valid = false;
                error = 'payment_overpaid';
            } else if (cleanTotal > 0 && summary.totalPaid <= 0) {
                valid = false;
                error = 'partial_requires_amount';
            }
            return {
                ...summary,
                valid,
                error,
                paymentMode: 'partially_paid',
            };
        }
        const isEmpty = partialPaidInput === '' || partialPaidInput === null || partialPaidInput === undefined;
        const rawPaid = isEmpty ? 0 : Number(partialPaidInput);
        const paidNow = Number.isFinite(rawPaid) && rawPaid > 0 ? rawPaid : 0;
        const summary = calcSplitPaymentSummary({
            grandTotal: cleanTotal,
            payments: [{ method: selectedMethod, amount: paidNow, reference: singleRef }],
            allowPartial: true,
        });
        let valid = summary.valid;
        let error = summary.error;
        if (cleanTotal > 0 && Number.isFinite(rawPaid) && rawPaid > cleanTotal + 0.005) {
            valid = false;
            error = 'payment_overpaid';
        } else if (cleanTotal > 0 && (isEmpty || !Number.isFinite(rawPaid) || rawPaid <= 0)) {
            valid = false;
            error = 'partial_requires_amount';
        }
        return {
            ...summary,
            valid,
            error,
            paymentMode: 'partially_paid',
        };
    }

    if (splitMode) {
        return {
            ...calcSplitPaymentSummary({
                grandTotal: cleanTotal,
                payments: splitLines,
                allowPartial: false,
            }),
            paymentMode: 'full_paid',
        };
    }

    const paidFull = isCashMethod && cashInfo?.hasInput ? cashInfo.received : cleanTotal;
    return {
        ...calcSplitPaymentSummary({
            grandTotal: cleanTotal,
            payments: [{ method: selectedMethod, amount: paidFull, reference: singleRef }],
            allowPartial: false,
        }),
        paymentMode: 'full_paid',
    };
}

export function createHeldBillRecord({
    cart,
    discount,
    paymentMethod,
    customerName,
    customerPhone,
    customerId = null,
    splitMode = false,
    payments = null,
    allowPartial = false,
    paymentMode = null,
}) {
    const totals = calcPosTotals(cart, discount);
    const resolvedMode = paymentMode || (allowPartial ? 'partially_paid' : 'full_paid');
    return {
        id: `hold-${Date.now()}-${Math.random().toString(36).slice(2, 6)}`,
        createdAt: new Date().toLocaleTimeString('en-US', { hour: 'numeric', minute: '2-digit' }),
        cart,
        discount: Number(discount) || 0,
        payment_method: paymentMethod || 'Cash',
        customer_id: customerId,
        customer_name: customerName || '',
        customer_phone: customerPhone || '',
        splitMode: Boolean(splitMode),
        payments: Array.isArray(payments) ? payments : null,
        allowPartial: resolvedMode !== 'full_paid',
        paymentMode: resolvedMode,
        itemCount: totals.itemCount,
        total: totals.total,
    };
}
