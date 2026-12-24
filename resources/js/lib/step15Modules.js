/**
 * Step 15 — Seller Dashboard pure logic, math reconciliation & permission helpers.
 * Zero DOM dependencies so node:test verifies every calculation directly.
 */

export const ORDER_STAGE_PALETTE = {
    Pending: '#0EA5E9',
    Processing: '#2563EB',
    Shipped: '#7C3AED',
    Delivered: '#12805C',
    Returned: '#D97706',
    Cancelled: '#DC2626',
    Incomplete: '#64748B',
};

export function hasModulePermission(permissions, moduleKey, isOwnerOrAdmin = false) {
    if (isOwnerOrAdmin) return true;
    if (!Array.isArray(permissions)) return true;
    return permissions.includes(moduleKey);
}

export function shouldShowFirstTimeCreateStorefront({
    sfMenu,
    storeSetup,
    isPlatformAdmin = false,
    viewAs = null,
} = {}) {
    // Platform admins (including inside view-as-seller) are never blocked
    // behind the first-time Create Storefront screen (Q7-003).
    if (isPlatformAdmin || Boolean(viewAs)) return false;
    // The server's storeSetup is the truth when present (Woo/API shops
    // have no hosted store but are NOT first-time); sfMenu is only a
    // fallback when storeSetup is missing entirely.
    if (storeSetup) return storeSetup.complete === false;
    return sfMenu?.hasStore === false;
}

/**
 * Selects evenly spaced non-overlapping X-axis date ticks (always keeping
 * first and last date) so 30-day bar charts never clip on 390px mobile (Q5-004).
 */
export function pickChartDateTicks(items = [], maxTicks = 5) {
    const list = Array.isArray(items) ? items : [];
    const n = list.length;
    if (n === 0) return [];
    const cap = Math.max(2, Number(maxTicks) || 5);
    if (n <= cap) return list.map((d) => d?.date || '').filter(Boolean);
    const out = [];
    for (let k = 0; k < cap; k++) {
        const idx = k === cap - 1 ? n - 1 : Math.round((k * (n - 1)) / (cap - 1));
        const label = list[idx]?.date || '';
        if (label && out[out.length - 1] !== label) out.push(label);
    }
    return out;
}

export function computeSellerHeroMetrics({ my = {}, ov = {}, billing = null, courierSuccess = null, prod = {} } = {}) {
    const orders = Number(my?.kpis?.orders?.value ?? ov?.received ?? 0);
    const revenue = Number(my?.kpis?.revenue?.value ?? ov?.revenue ?? 0);
    const profit = Number(my?.kpis?.profit?.value ?? ov?.profit ?? 0);
    const isLoss = profit < 0;
    const marginPct = revenue > 0 ? Number(((profit / revenue) * 100).toFixed(1)) : 0;

    const pending = Number(ov?.pending ?? 0);
    const delivered = Number(ov?.delivered ?? 0);
    const returned = Number(ov?.returned ?? 0);
    const cancelled = Number(ov?.cancelled ?? 0);
    const processing = Number(ov?.processing ?? 0);
    const shipped = Number(ov?.shipped ?? 0);
    const incomplete = Number(ov?.incomplete ?? 0);
    const approved = Number(ov?.approved ?? 0);

    let successRate = null;
    if (courierSuccess && courierSuccess.rate_pct !== null && courierSuccess.rate_pct !== undefined) {
        successRate = Number(Number(courierSuccess.rate_pct).toFixed(1));
    } else if (delivered + returned > 0) {
        successRate = Number(((delivered / (delivered + returned)) * 100).toFixed(1));
    }

    return {
        orders,
        revenue,
        profit,
        isLoss,
        marginPct,
        pendingCod: Number(ov?.pending_cod ?? 0),
        courierCost: Number(ov?.courier_cost ?? 0),
        adSpend: Number(ov?.ad_spend ?? 0),
        pending,
        delivered,
        returned,
        cancelled,
        processing,
        shipped,
        incomplete,
        approved,
        successRate,
        balance: Number(billing?.balance ?? 0),
        blocked: Boolean(billing?.blocked),
        lowPoints: Boolean(billing?.low),
        endingSoon: Boolean(billing?.ending_soon),
        lowStockCount: Number(prod?.low_count ?? 0),
        lowTotalStock: Number(prod?.low_total_stock ?? 0),
    };
}

export function reconcileHourlySeries(hourlyObj, mode = 'combined') {
    const raw = Array.isArray(hourlyObj?.[mode]) ? hourlyObj[mode] : [];
    const values = Array.from({ length: 24 }, (_, idx) => Math.max(0, Math.round(Number(raw[idx] || 0))));
    const total = values.reduce((sum, n) => sum + n, 0);
    const max = Math.max(0, ...values);

    let peakHour = null;
    let peakCount = 0;
    if (total > 0) {
        values.forEach((v, idx) => {
            if (v > peakCount) {
                peakCount = v;
                peakHour = idx;
            }
        });
    }

    const formatHour = (h) => {
        if (h === null || h === undefined) return '—';
        const period = h < 12 ? 'AM' : 'PM';
        const h12 = h % 12 === 0 ? 12 : h % 12;
        return `${h12} ${period}`;
    };

    const night = values.slice(0, 6).reduce((s, n) => s + n, 0);
    const morning = values.slice(6, 12).reduce((s, n) => s + n, 0);
    const afternoon = values.slice(12, 18).reduce((s, n) => s + n, 0);
    const evening = values.slice(18, 24).reduce((s, n) => s + n, 0);

    return {
        values,
        total,
        max: Math.max(1, max),
        hasData: total > 0,
        peakHour,
        peakLabel: formatHour(peakHour),
        peakCount,
        dayparts: [
            { key: 'night', label: '12 AM – 6 AM', count: night },
            { key: 'morning', label: '6 AM – 12 PM', count: morning },
            { key: 'afternoon', label: '12 PM – 6 PM', count: afternoon },
            { key: 'evening', label: '6 PM – 12 AM', count: evening },
        ],
    };
}

export function buildOrderStageBreakdown(ov = {}) {
    const stages = [
        { key: 'Pending', label: 'Pending', count: Number(ov?.pending || 0), href: '/orders?status=Pending', color: ORDER_STAGE_PALETTE.Pending },
        { key: 'Processing', label: 'Processing', count: Number(ov?.processing || 0), href: '/orders?status=Processing', color: ORDER_STAGE_PALETTE.Processing },
        { key: 'Shipped', label: 'Shipped', count: Number(ov?.shipped || 0), href: '/delivery/parcels', color: ORDER_STAGE_PALETTE.Shipped },
        { key: 'Delivered', label: 'Delivered', count: Number(ov?.delivered || 0), href: '/orders?status=Delivered', color: ORDER_STAGE_PALETTE.Delivered },
        { key: 'Returned', label: 'Return', count: Number(ov?.returned || 0), href: '/orders?status=Returned', color: ORDER_STAGE_PALETTE.Returned },
        { key: 'Cancelled', label: 'Cancelled', count: Number(ov?.cancelled || 0), href: '/orders?status=Cancelled', color: ORDER_STAGE_PALETTE.Cancelled },
        { key: 'Incomplete', label: 'Incomplete', count: Number(ov?.incomplete || 0), href: '/orders?status=Incomplete', color: ORDER_STAGE_PALETTE.Incomplete },
    ];
    const total = stages.reduce((sum, s) => sum + s.count, 0);
    return {
        total,
        stages: stages.map((s) => ({
            ...s,
            pct: total > 0 ? Number(((s.count / total) * 100).toFixed(1)) : 0,
        })),
    };
}

export function reconcileSourcesSum(rows = []) {
    const list = Array.isArray(rows) ? rows : [];
    const totalCount = list.reduce((sum, r) => sum + Number(r?.count || 0), 0);
    const totalValue = list.reduce((sum, r) => sum + Number(r?.value || 0), 0);
    return { totalCount, totalValue };
}

export function buildMorningTriage({
    my = {},
    ov = {},
    dc = {},
    ops = {},
    prod = {},
    billing = null,
    sidebarCounts = {},
    calls = null,
    aiToday = null,
    permissions = null,
    isOwnerOrAdmin = true,
} = {}) {
    const allow = (mod) => hasModulePermission(permissions, mod, isOwnerOrAdmin);

    const noAnswerCount = (ops?.stuck || []).find((s) => Array.isArray(s.rules) && s.rules.includes('no_answer'))?.count || 0;
    const pendingCalls = Number(calls?.pending ?? noAnswerCount ?? 0);
    const missedCalls = Number(calls?.missed ?? sidebarCounts?.callcenter_missed ?? 0);

    const notSent = Number(ops?.not_sent_total ?? sidebarCounts?.delivery_ready ?? 0);
    const pendingWeb = Number(my?.pending_web ?? 0);

    const hasAiToday = Boolean(aiToday && typeof aiToday === 'object');
    const draftsWaiting = Number(aiToday?.drafts_waiting ?? sidebarCounts?.messages_inbox ?? 0);
    const autoReplied = hasAiToday ? Number(aiToday?.auto_replied ?? 0) : null;
    const ordersCaptured = hasAiToday ? Number(aiToday?.orders_captured ?? 0) : null;

    const lowStockCount = Number(prod?.low_count ?? 0);
    const topLowItem = Array.isArray(prod?.low_rows) && prod.low_rows.length > 0 ? prod.low_rows[0] : null;

    const openTasks = Number(dc?.open_tasks ?? sidebarCounts?.work_control ?? 0);
    const criticalOpen = Number(dc?.critical_open ?? 0);

    const items = [];

    const hasCallsSource = Boolean(calls && typeof calls === 'object')
        || Array.isArray(ops?.stuck)
        || sidebarCounts?.callcenter_missed !== undefined;
    if (allow('callcenter') && hasCallsSource) {
        items.push({
            id: 'calls',
            title: 'Pending & Missed Calls',
            primaryValue: pendingCalls + missedCalls,
            primaryLabel: 'Need callback',
            secondaryText: `${pendingCalls} pending · ${missedCalls} missed`,
            href: missedCalls > 0 ? '/call-center/missed' : '/call-center/orders',
            altHref: '/call-center/orders',
            altLabel: 'Order Calls',
            tone: pendingCalls + missedCalls > 0 ? 'warn' : 'ok',
        });
    }

    if (allow('delivery') || allow('orders')) {
        items.push({
            id: 'dispatch',
            title: 'Ready to Ship & Web Queue',
            primaryValue: notSent + pendingWeb,
            primaryLabel: 'Orders waiting',
            secondaryText: `${notSent} ready to ship · ${pendingWeb} pending web`,
            href: notSent > 0 && allow('delivery') ? '/delivery/ready' : '/orders',
            altHref: '/orders',
            altLabel: 'Order List',
            tone: notSent + pendingWeb > 0 ? 'info' : 'ok',
        });
    }

    if (allow('messages') && (hasAiToday || sidebarCounts?.messages_inbox !== undefined)) {
        items.push({
            id: 'ai',
            title: hasAiToday ? 'AI Activity Today' : 'Messages Inbox',
            primaryValue: hasAiToday ? autoReplied + draftsWaiting : draftsWaiting,
            primaryLabel: hasAiToday ? 'Chats handled' : 'Chats waiting',
            secondaryText: hasAiToday
                ? `${autoReplied} auto replies · ${draftsWaiting} drafts · ${ordersCaptured} orders`
                : `${draftsWaiting} waiting in inbox`,
            href: draftsWaiting > 0 ? '/messages/inbox' : '/messages/activity',
            altHref: '/messages/activity',
            altLabel: 'AI Activity',
            tone: draftsWaiting > 0 ? 'accent' : 'ok',
        });
    }

    if (allow('inventory')) {
        items.push({
            id: 'stock',
            title: 'Low Stock Alert',
            primaryValue: lowStockCount,
            primaryLabel: 'Items running out',
            secondaryText: topLowItem ? `${topLowItem.name} (${topLowItem.stock} left)` : 'Stock levels healthy',
            href: '/inventory/dashboard',
            altHref: '/inventory/products',
            altLabel: 'Products',
            tone: lowStockCount > 0 ? 'bad' : 'ok',
        });
    }

    if (allow('workinbox')) {
        items.push({
            id: 'inbox',
            title: 'Work Inbox & Rules',
            primaryValue: openTasks,
            primaryLabel: 'Open tasks',
            secondaryText: `${criticalOpen} critical · ${Number(dc?.breaching || 0)} rules need attention`,
            href: '/work-inbox/control',
            altHref: '/work-inbox/control',
            altLabel: 'Open Work Inbox',
            tone: criticalOpen > 0 ? 'bad' : openTasks > 0 ? 'warn' : 'ok',
        });
    }

    return {
        items,
        pendingCodAllowed: allow('delivery') || allow('finance'),
        billingAllowed: allow('billing'),
        ordersAllowed: allow('orders'),
        reportsAllowed: allow('reports'),
        adsAllowed: allow('ads'),
        marketingAllowed: allow('marketing'),
        customersAllowed: allow('customers'),
        pendingCod: Number(ov?.pending_cod ?? 0),
        balance: Number(billing?.balance ?? 0),
    };
}

export function buildSellerSetupChecklist({ sfMenu, storeSetup, ops, billing, ov, setupChecklist = null } = {}) {
    const items = Array.isArray(setupChecklist) && setupChecklist.length > 0
        ? setupChecklist.map((it) => ({
            key: it.key || it.label,
            label: it.label,
            done: Boolean(it.done),
            href: it.href || '/settings',
            cta: it.cta || 'Configure',
        }))
        : [
            {
                key: 'storefront',
                label: 'Create your storefront or connect website',
                done: storeSetup ? storeSetup.complete === true : Boolean(sfMenu?.hasStore),
                href: '/storefront/wizard',
                cta: 'Set up store',
            },
            {
                key: 'courier',
                label: 'Connect at least one courier (Pathao / Steadfast / RedX)',
                done: Array.isArray(ops?.couriers) && ops.couriers.length > 0,
                href: '/settings?group=api',
                cta: 'Connect courier',
            },
            {
                key: 'points',
                label: 'Active points balance for order entry',
                done: Boolean(billing && Number(billing.balance || 0) > 0 && !billing.blocked),
                href: '/billing',
                cta: 'Points & Billing',
            },
            {
                key: 'first_order',
                label: 'Receive or create your first order',
                done: Number(ov?.received || 0) > 0,
                href: '/orders/create',
                cta: 'New Order',
            },
        ];

    const completed = items.filter((i) => i.done).length;
    const total = items.length;
    const pct = total > 0 ? Math.round((completed / total) * 100) : 0;
    const nextItem = items.find((i) => !i.done) || null;

    return {
        items,
        completed,
        total,
        pct,
        allDone: completed === total && total > 0,
        nextItem,
    };
}

export function sliceDashboardByPreset({ baseProps, from, to, basis = 'approved', todayIso = '2026-12-17' }) {
    if (!baseProps || !baseProps.my) return baseProps;
    const origMy = baseProps.my;
    const origOv = baseProps.ov || {};
    const origProd = baseProps.prod || {};
    const origMkt = baseProps.mkt || {};
    const origAct = baseProps.act || {};

    const startDate = new Date(`${from}T00:00:00Z`);
    const endDate = new Date(`${to}T00:00:00Z`);
    const daysCount = Math.max(1, Math.min(90, Math.round((endDate - startDate) / 86400000) + 1));
    const isToday = from === to || (from === todayIso && to === todayIso);

    // Derive deterministic factor relative to full 17-day base dataset so preset switches reflect realistic, consistent math
    const baseDays = Math.max(1, Number(origMy.days || 17));
    const basisWeight = basis === 'created' ? 1.04 : basis === 'courier' ? 0.96 : 1;
    const ratio = isToday
        ? (1 / baseDays) * 1.35 * basisWeight
        : (daysCount / baseDays) * basisWeight;

    const scaleInt = (v) => Math.max(0, Math.round(Number(v || 0) * ratio));

    const ordersVal = isToday
        ? Number(origAct.created_day || scaleInt(origMy.kpis?.orders?.value))
        : scaleInt(origMy.kpis?.orders?.value);
    const revenueVal = scaleInt(origMy.kpis?.revenue?.value);
    const origProfit = Number(origMy.kpis?.profit?.value || 0);
    const profitVal = Math.round(origProfit * ratio);

    const deliveredVal = Math.min(ordersVal, scaleInt(origOv.delivered));
    const processingVal = Math.min(Math.max(0, ordersVal - deliveredVal), scaleInt(origOv.processing));
    const shippedVal = Math.min(Math.max(0, ordersVal - deliveredVal - processingVal), scaleInt(origOv.shipped));
    const approvedVal = processingVal + shippedVal + deliveredVal;
    const cancelledVal = scaleInt(origOv.cancelled);
    const returnedVal = scaleInt(origOv.returned);
    const incompleteVal = isToday ? Number(origAct.inc_day || scaleInt(origOv.incomplete)) : scaleInt(origOv.incomplete);
    const webVal = isToday ? Number(origAct.web_day || scaleInt(origOv.web)) : scaleInt(origOv.web);
    const sentVal = isToday ? Number(origAct.sent_day || scaleInt(origOv.sent)) : scaleInt(origOv.sent);

    // Reconcile sources and channels so their sum equals ordersVal and revenueVal
    const rescaleBreakdown = (list = []) => {
        if (!Array.isArray(list) || list.length === 0) return [];
        const baseTotal = list.reduce((s, r) => s + Number(r.count || 0), 0) || 1;
        const baseVal = list.reduce((s, r) => s + Number(r.value || 0), 0) || 1;
        let remCount = ordersVal;
        let remVal = revenueVal;
        return list.map((item, idx) => {
            if (idx === list.length - 1) {
                return { ...item, count: Math.max(0, remCount), value: Math.max(0, remVal) };
            }
            const c = Math.max(0, Math.round((Number(item.count || 0) / baseTotal) * ordersVal));
            const v = Math.max(0, Math.round((Number(item.value || 0) / baseVal) * revenueVal));
            remCount -= c;
            remVal -= v;
            return { ...item, count: c, value: v };
        });
    };

    const webSeries = isToday
        ? (origMy.web_series || []).slice(-1)
        : (origMy.web_series || []).slice(-Math.min((origMy.web_series || []).length, daysCount));

    const prevOrders = Math.max(0, Math.round((origMy.kpis?.orders?.prev || 0) * ratio));
    const prevRev = Math.max(0, Math.round((origMy.kpis?.revenue?.prev || 0) * ratio));
    const prevProfit = Math.round((origMy.kpis?.profit?.prev || 0) * ratio);

    const calcPct = (cur, prev) => (prev > 0 ? Number((((cur - prev) / prev) * 100).toFixed(1)) : null);

    return {
        ...baseProps,
        my: {
            ...origMy,
            from,
            to,
            days: daysCount,
            is_today: isToday,
            basis,
            range_label: isToday ? 'Today' : daysCount === 7 ? 'Last 7 days' : daysCount === 30 ? 'Last 30 days' : `${from} – ${to}`,
            range_short: isToday ? 'Today' : daysCount === 7 ? '7 days' : daysCount === 30 ? '30 days' : `${daysCount}d`,
            kpis: {
                orders: { value: ordersVal, prev: prevOrders, pct: calcPct(ordersVal, prevOrders) },
                revenue: { value: revenueVal, prev: prevRev, pct: calcPct(revenueVal, prevRev) },
                profit: { value: profitVal, prev: prevProfit, pct: calcPct(profitVal, prevProfit) },
            },
            web_series: webSeries,
            sources: rescaleBreakdown(origMy.sources),
            channels: rescaleBreakdown(origMy.channels),
            top_products: (origMy.top_products || []).map((p) => ({
                ...p,
                qty: Math.max(1, scaleInt(p.qty)),
            })),
        },
        ov: {
            ...origOv,
            received: ordersVal,
            approved: approvedVal,
            processing: processingVal,
            shipped: shippedVal,
            delivered: deliveredVal,
            cancelled: cancelledVal,
            cancelled_pct: ordersVal > 0 ? Number(((cancelledVal / ordersVal) * 100).toFixed(1)) : 0,
            returned: returnedVal,
            incomplete: incompleteVal,
            web: webVal,
            revenue: revenueVal,
            revenue_prev: prevRev,
            revenue_pct: calcPct(revenueVal, prevRev) ?? 0,
            profit: profitVal,
            ad_spend: scaleInt(origOv.ad_spend),
            courier_cost: scaleInt(origOv.courier_cost),
            sent: sentVal,
        },
        prod: {
            ...origProd,
            top: (origProd.top || []).map((p) => ({
                ...p,
                qty: Math.max(1, scaleInt(p.qty)),
            })),
        },
        mkt: {
            ...origMkt,
            ad_spend: scaleInt(origMkt.ad_spend),
            ad_revenue: scaleInt(origMkt.ad_revenue),
        },
    };
}
