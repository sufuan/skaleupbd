export function normalizeMetaAccountId(raw) {
    const clean = String(raw || '').trim().replace(/^act_/i, '');
    return clean;
}

export function validateMetaConnect({ ad_account_id, token }) {
    const cleanId = normalizeMetaAccountId(ad_account_id);
    const cleanToken = String(token || '').trim();
    if (!cleanId) {
        return { ok: false, field: 'ad_account_id', error: 'Enter your Meta ad account ID (numbers only, without act_).' };
    }
    if (!/^\d{5,22}$/.test(cleanId)) {
        return { ok: false, field: 'ad_account_id', error: 'Ad account ID should contain digits only (for example 1234567890).' };
    }
    if (!cleanToken) {
        return { ok: false, field: 'token', error: 'Paste your Meta access token with ads_read permission.' };
    }
    if (cleanToken.length < 20) {
        return { ok: false, field: 'token', error: 'That token looks incomplete. Meta access tokens are usually over 100 characters long.' };
    }
    return { ok: true, cleanId: `act_${cleanId}`, numericId: cleanId };
}

export function validatePlatformConnect({ advertiser_id, token, connected = false }) {
    const cleanId = String(advertiser_id || '').trim();
    const cleanToken = String(token || '').trim();
    if (!cleanId) {
        return { ok: false, field: 'advertiser_id', error: 'Enter your advertiser or customer ID.' };
    }
    if (!connected && !cleanToken) {
        return { ok: false, field: 'token', error: 'Paste your access token to save this account.' };
    }
    return { ok: true, cleanId };
}

export function validateAdSpendEntry({ platform, amount, txn_date }) {
    const amt = Number(amount);
    if (!platform) {
        return { ok: false, field: 'platform', error: 'Choose an ad platform.' };
    }
    if (!Number.isFinite(amt) || amt <= 0) {
        return { ok: false, field: 'amount', error: 'Enter a spend amount greater than 0.' };
    }
    if (!txn_date || !/^\d{4}-\d{2}-\d{2}$/.test(String(txn_date))) {
        return { ok: false, field: 'txn_date', error: 'Select a valid spend date.' };
    }
    return { ok: true, amount: Number(amt.toFixed(2)) };
}

export function reconcileAdsSummary({
    metaSpend = 0,
    recordedSpend = 0,
    revenue = 0,
    cogs = 0,
    delivery = 0,
    orders = 0,
}) {
    const meta = Math.max(0, Number(metaSpend || 0));
    const recorded = Math.max(0, Number(recordedSpend || 0));
    const totalSpend = Number((meta + recorded).toFixed(2));
    const rev = Number(revenue || 0);
    const cost = Number(cogs || 0);
    const del = Number(delivery || 0);
    const ord = Math.max(0, Number(orders || 0));
    const profit = Number((rev - cost - del - totalSpend).toFixed(2));
    const roas = totalSpend > 0 ? Number((rev / totalSpend).toFixed(2)) : null;
    const costPerOrder = ord > 0 && totalSpend > 0 ? Math.round(totalSpend / ord) : null;
    const marginPct = rev > 0 ? Number(((profit / rev) * 100).toFixed(1)) : null;

    return {
        metaSpend: meta,
        recordedSpend: recorded,
        totalSpend,
        revenue: rev,
        cogs: cost,
        delivery: del,
        orders: ord,
        profit,
        roas,
        costPerOrder,
        marginPct,
    };
}

export function reconcileCampaignRows(campaigns = []) {
    const list = Array.isArray(campaigns) ? campaigns : [];
    let activeCount = 0;
    let pausedCount = 0;
    let totalSpend = 0;
    let totalImpressions = 0;
    let totalClicks = 0;

    for (const c of list) {
        const st = String(c?.status || '').toUpperCase();
        if (st === 'ACTIVE') activeCount += 1;
        else if (st === 'PAUSED') pausedCount += 1;
        totalSpend += Number(c?.spend || 0);
        totalImpressions += Number(c?.impressions || 0);
        totalClicks += Number(c?.clicks || 0);
    }

    const ctrPct = totalImpressions > 0 ? Number(((totalClicks / totalImpressions) * 100).toFixed(2)) : null;
    return {
        count: list.length,
        activeCount,
        pausedCount,
        totalSpend: Number(totalSpend.toFixed(2)),
        totalImpressions,
        totalClicks,
        ctrPct,
    };
}

export function reconcileAdProfitRows(rows = [], metaSpend = 0) {
    const list = Array.isArray(rows) ? rows : [];
    let dailyOrders = 0;
    let dailyRevenue = 0;
    let dailyCogs = 0;
    let dailyDelivery = 0;
    let dailyRecordedSpend = 0;

    const computedRows = list.map((r) => {
        const ord = Number(r?.orders || 0);
        const rev = Number(r?.revenue || 0);
        const cogs = Number(r?.cogs || 0);
        const del = Number(r?.delivery || 0);
        const spd = Number(r?.spend || 0);
        const profit = Number((rev - cogs - del - spd).toFixed(2));
        const roas = spd > 0 ? Number((rev / spd).toFixed(2)) : null;
        dailyOrders += ord;
        dailyRevenue += rev;
        dailyCogs += cogs;
        dailyDelivery += del;
        dailyRecordedSpend += spd;
        return { ...r, orders: ord, revenue: rev, cogs, delivery: del, spend: spd, profit, roas };
    });

    const summary = reconcileAdsSummary({
        metaSpend,
        recordedSpend: dailyRecordedSpend,
        revenue: dailyRevenue,
        cogs: dailyCogs,
        delivery: dailyDelivery,
        orders: dailyOrders,
    });

    return {
        rows: computedRows,
        dailyOrders,
        dailyRevenue: Number(dailyRevenue.toFixed(2)),
        dailyCogs: Number(dailyCogs.toFixed(2)),
        dailyDelivery: Number(dailyDelivery.toFixed(2)),
        dailyRecordedSpend: Number(dailyRecordedSpend.toFixed(2)),
        ...summary,
    };
}

export function reconcileRecordSpendRows(rows = []) {
    const list = Array.isArray(rows) ? rows : [];
    const byPlatform = { Meta: 0, TikTok: 0, Google: 0, Other: 0 };
    let total = 0;
    for (const r of list) {
        const amt = Number(r?.amount || 0);
        total += amt;
        const p = byPlatform[r?.platform] !== undefined ? r.platform : 'Other';
        byPlatform[p] += amt;
    }
    return {
        count: list.length,
        total: Number(total.toFixed(2)),
        byPlatform,
    };
}

export function maskTokenDisplay(hasToken) {
    return hasToken
        ? 'Saved (encrypted) — leave blank to keep it'
        : 'Paste access token';
}

export function normalizePixelState(providerData) {
    const d = providerData || {};
    const h = d.health || {};
    const sent = Number(h.sent || 0);
    const pending = Number(h.pending || 0);
    const failed = Number(h.failed || 0);
    return {
        id: d.id || '',
        hasToken: Boolean(d.has_token),
        configured: Boolean(d.id && d.has_token),
        testEventCode: d.test_event_code || '',
        health: { sent, pending, failed, total: sent + pending + failed },
        last: d.last || null,
    };
}

export function computeChannelShares({ metaSpend = 0, recordedSpend = 0, tiktokSpend = 0, googleSpend = 0 } = {}) {
    const m = Math.max(0, Number(metaSpend || 0));
    const r = Math.max(0, Number(recordedSpend || 0));
    const tt = Math.max(0, Number(tiktokSpend || 0));
    const g = Math.max(0, Number(googleSpend || 0));
    const total = m + r + tt + g;
    const pct = (v) => (total > 0 ? Math.round((v / total) * 100) : 0);
    return {
        total: Number(total.toFixed(2)),
        metaPct: pct(m),
        recordedPct: pct(r),
        tiktokPct: pct(tt),
        googlePct: pct(g),
    };
}

export function computeProfitWaterfall({ revenue = 0, cogs = 0, delivery = 0, spend = 0, profit = 0, roas = null } = {}) {
    const rev = Math.max(0, Number(revenue || 0));
    const c = Math.max(0, Number(cogs || 0));
    const d = Math.max(0, Number(delivery || 0));
    const s = Math.max(0, Number(spend || 0));
    const p = Number(profit || 0);
    const denom = Math.max(rev, c + d + s, 1);

    const cogsPct = rev > 0 ? Number(((c / denom) * 100).toFixed(1)) : 0;
    const deliveryPct = rev > 0 ? Number(((d / denom) * 100).toFixed(1)) : 0;
    const spendPct = rev > 0 ? Number(((s / denom) * 100).toFixed(1)) : 0;
    const profitPct = rev > 0 && p > 0 ? Math.max(0, Number((100 - cogsPct - deliveryPct - spendPct).toFixed(1))) : 0;
    const isLoss = p < 0;

    // ROAS gauge fills 0..100% mapped smoothly against a 6x high-performance ceiling
    const roasNum = roas === null || roas === undefined ? 0 : Math.max(0, Number(roas));
    const roasGaugePct = roasNum > 0 ? Math.min(100, Math.round((roasNum / 6) * 100)) : 0;

    return {
        cogsPct,
        deliveryPct,
        spendPct,
        profitPct,
        isLoss,
        roasGaugePct,
        per100: rev > 0
            ? {
                cogs: Math.round((c / rev) * 100),
                delivery: Math.round((d / rev) * 100),
                spend: Math.round((s / rev) * 100),
                profit: Math.round((p / rev) * 100),
            }
            : { cogs: 0, delivery: 0, spend: 0, profit: 0 },
    };
}

export function filterCampaigns(campaigns = [], { status = 'all', query = '' } = {}) {
    const list = Array.isArray(campaigns) ? campaigns : [];
    const q = String(query || '').trim().toLowerCase();
    const st = String(status || 'all').toLowerCase();

    return list.filter((c) => {
        const cStatus = String(c?.status || '').toUpperCase();
        if (st === 'active' && cStatus !== 'ACTIVE') return false;
        if (st === 'paused' && cStatus === 'ACTIVE') return false;
        if (q) {
            const hay = `${c?.name || ''} ${c?.objective || ''} ${c?.id || ''}`.toLowerCase();
            if (!hay.includes(q)) return false;
        }
        return true;
    });
}

export function computeDailyChartBars(rows = []) {
    const list = Array.isArray(rows) ? rows : [];
    if (list.length === 0) return { maxAbs: 0, bars: [] };
    // Chronological order left -> right
    const ordered = [...list].reverse();
    const maxAbs = Math.max(
        1,
        ...ordered.map((r) => Math.max(Math.abs(Number(r?.profit || 0)), Number(r?.spend || 0))),
    );
    const bars = ordered.map((r) => {
        const profit = Number(r?.profit || 0);
        const spend = Number(r?.spend || 0);
        const revenue = Number(r?.revenue || 0);
        const label = String(r?.date || '').slice(5); // MM-DD
        return {
            date: r?.date || '',
            label,
            orders: Number(r?.orders || 0),
            revenue,
            spend,
            profit,
            roas: r?.roas ?? null,
            profitRatio: Math.min(1, Math.abs(profit) / maxAbs),
            spendRatio: Math.min(1, spend / maxAbs),
            isLoss: profit < 0,
        };
    });
    return { maxAbs, bars };
}

