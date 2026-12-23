// Pure helpers for the Scalenow Bd Messages module (Inbox, Comments, AI Activity).
// Kept framework-free so unit tests run directly via node:test / tsx.

export const INBOX_FILTER_KEYS = ['all', 'unread', 'ai_handled', 'needs_human', 'order_taken'];

export function isProductOutOfStock(product) {
    if (!product) return false;
    const raw = product.available !== undefined && product.available !== null
        ? product.available
        : product.stock;
    const stock = Number(raw);
    return Number.isFinite(stock) && stock <= 0;
}

export function canCreateOrderFromChat(product, canEditOrders = true) {
    if (!canEditOrders) {
        return { allowed: false, reason: 'no_permission' };
    }
    if (isProductOutOfStock(product)) {
        return { allowed: false, reason: 'out_of_stock' };
    }
    return { allowed: true, reason: null };
}

export function matchesInboxFilter(conversation, filterKey = 'all') {
    if (!conversation) return false;
    switch (filterKey) {
        case 'unread':
            return Number(conversation.unread || 0) > 0;
        case 'ai_handled':
            return Boolean(conversation.ai_replied) && !conversation.needs_human;
        case 'needs_human':
            return Boolean(conversation.needs_human) || Boolean(conversation.has_draft) || Boolean(conversation.handoff);
        case 'order_taken':
            return Boolean(conversation.order_taken);
        case 'all':
        default:
            return true;
    }
}

export function matchesConversationSearch(conversation, query = '') {
    const q = String(query || '').trim().toLowerCase();
    if (!q) return true;
    const haystack = [
        conversation.customer_name,
        conversation.phone,
        conversation.customer_phone,
        conversation.product_name,
        conversation.product_sku,
        conversation.snippet,
    ]
        .filter(Boolean)
        .join(' ')
        .toLowerCase();
    return haystack.includes(q);
}

export function filterConversations(conversations = [], { filterKey = 'all', channel = 'all', search = '' } = {}) {
    return (conversations || []).filter((c) => {
        if (channel !== 'all' && c.channel !== channel) return false;
        if (!matchesInboxFilter(c, filterKey)) return false;
        if (!matchesConversationSearch(c, search)) return false;
        return true;
    });
}

export function countConversationTabs(conversations = [], channel = 'all') {
    const scoped = channel === 'all'
        ? (conversations || [])
        : (conversations || []).filter((c) => c.channel === channel);
    return {
        all: scoped.length,
        unread: scoped.filter((c) => matchesInboxFilter(c, 'unread')).length,
        ai_handled: scoped.filter((c) => matchesInboxFilter(c, 'ai_handled')).length,
        needs_human: scoped.filter((c) => matchesInboxFilter(c, 'needs_human')).length,
        order_taken: scoped.filter((c) => matchesInboxFilter(c, 'order_taken')).length,
    };
}

export function evaluateDraftMoneyGuard(draft, product = null) {
    if (!draft) {
        return { passed: true, flagged: false, expectedTotal: null, listedTotal: null, reason: null };
    }
    const flaggedByServer = draft.status === 'flagged';
    const summary = draft.money_check || null;
    if (!summary) {
        return {
            passed: !flaggedByServer,
            flagged: flaggedByServer,
            expectedTotal: null,
            listedTotal: null,
            reason: flaggedByServer ? 'mismatch' : null,
        };
    }
    const unitPrice = Number(summary.unit_price ?? product?.price ?? 0);
    const qty = Math.max(1, Number(summary.qty || 1));
    const delivery = Number(summary.delivery_charge || 0);
    const discount = Number(summary.discount || 0);
    const expectedTotal = Math.max(0, (unitPrice * qty) + delivery - discount);
    const listedTotal = summary.draft_total !== undefined && summary.draft_total !== null
        ? Number(summary.draft_total)
        : expectedTotal;
    const diff = Math.abs(expectedTotal - listedTotal);
    const flagged = flaggedByServer || diff > 0.01;
    return {
        passed: !flagged,
        flagged,
        expectedTotal,
        listedTotal,
        unitPrice,
        qty,
        delivery,
        discount,
        reason: flagged ? 'mismatch' : null,
    };
}

export function formatSuccessVerdict(successRate) {
    if (successRate === null || successRate === undefined || successRate === '') {
        return { tone: 'neutral', key: 'New' };
    }
    const num = Number(successRate);
    if (!Number.isFinite(num)) {
        return { tone: 'neutral', key: 'New' };
    }
    if (num >= 85) return { tone: 'ok', key: 'Trusted' };
    if (num >= 65) return { tone: 'warn', key: 'Moderate' };
    return { tone: 'bad', key: 'High return risk' };
}

export function buildProductReplyText(product, deliveryCharge = 60, locale = 'en', deliveryOutside = 120) {
    if (!product) return '';
    const price = Number(product.price || 0);
    const stock = Number(product.available ?? product.stock ?? 0);
    const out = stock <= 0;
    if (locale === 'bn') {
        if (out) {
            return `${product.name} (${product.sku ? product.sku + ' · ' : ''}৳${price.toLocaleString('en-IN')}) — বর্তমানে স্টক শেষ। রিস্টক হলে জানিয়ে দেওয়া হবে।`;
        }
        return `${product.name}${product.sku ? ' (' + product.sku + ')' : ''}\nদাম: ৳${price.toLocaleString('en-IN')} | স্টক: ${stock}টি আছে\nডেলিভারি চার্জ: ঢাকার ভিতরে ৳${deliveryCharge}, বাইরে ৳${deliveryOutside}\nঅর্ডার করতে আপনার নাম, ফোন নম্বর ও ঠিকানা দিন।`;
    }
    if (out) {
        return `${product.name} (${product.sku ? product.sku + ' · ' : ''}৳${price.toLocaleString('en-IN')}) is currently Out of Stock. We will notify you as soon as it restocks.`;
    }
    return `${product.name}${product.sku ? ' (' + product.sku + ')' : ''}\nPrice: ৳${price.toLocaleString('en-IN')} | Stock: ${stock} available\nDelivery: Inside Dhaka ৳${deliveryCharge}, Outside Dhaka ৳${deliveryOutside}\nReply with your name, mobile number, and full address to confirm.`;
}

export function getSavedReplies(product = null, deliveryCharge = 60, locale = 'en') {
    const prodName = product?.name || (locale === 'bn' ? 'পণ্যটি' : 'the item');
    const prodPrice = Number(product?.price || 0);
    if (locale === 'bn') {
        return [
            {
                id: 'delivery',
                label: 'ডেলিভারি চার্জ ও সময়',
                body: `ডেলিভারি চার্জ ঢাকার ভিতরে ৳${deliveryCharge} (১-২ দিন) এবং ঢাকার বাইরে ৳১২০ (২-৩ দিন)। ক্যাশ অন ডেলিভারি সুবিধা আছে।`,
            },
            {
                id: 'price_stock',
                label: 'দাম ও স্টক তথ্য',
                body: prodPrice > 0
                    ? `${prodName} এর দাম ৳${prodPrice.toLocaleString('en-IN')}। অর্ডার কনফার্ম করতে আপনার নাম, মোবাইল নম্বর ও ঠিকানা পাঠান।`
                    : 'পণ্যটি স্টকে আছে। অর্ডার কনফার্ম করতে আপনার নাম, মোবাইল নম্বর ও ঠিকানা পাঠান।',
            },
            {
                id: 'ask_address',
                label: 'ঠিকানা ও ফোন চান',
                body: 'অর্ডারটি কনফার্ম করার জন্য অনুগ্রহ করে আপনার পুরো নাম, সচল মোবাইল নম্বর এবং সম্পূর্ণ ঠিকানা দিন।',
            },
            {
                id: 'exchange',
                label: 'রিটার্ন ও এক্সচেঞ্জ',
                body: 'ডেলিভারি ম্যানের সামনে প্রোডাক্ট চেক করে রিসিভ করতে পারবেন। সাইজ বা কোনো সমস্যা হলে ৩ দিনের মধ্যে এক্সচেঞ্জ করা যাবে।',
            },
        ];
    }
    return [
        {
            id: 'delivery',
            label: 'Delivery charge & time',
            body: `Delivery charge is ৳${deliveryCharge} inside Dhaka (1-2 days) and ৳120 outside Dhaka (2-3 days). Cash on Delivery available.`,
        },
        {
            id: 'price_stock',
            label: 'Price & order prompt',
            body: prodPrice > 0
                ? `${prodName} is ৳${prodPrice.toLocaleString('en-IN')}. Please share your name, phone number, and delivery address to confirm.`
                : 'The item is in stock. Please share your name, phone number, and delivery address to confirm.',
        },
        {
            id: 'ask_address',
            label: 'Request details',
            body: 'To confirm your order right away, please share your full name, active phone number, and complete delivery address.',
        },
        {
            id: 'exchange',
            label: 'Return & exchange',
            body: 'You can check the parcel in front of the rider. Easy 3-day size or defect exchange is available.',
        },
    ];
}

export function filterComments(comments = [], { channel = 'all', status = 'all', post = 'all', search = '' } = {}) {
    const q = String(search || '').trim().toLowerCase();
    return (comments || []).filter((c) => {
        if (channel !== 'all' && c.channel !== channel) return false;
        if (status !== 'all' && c.status !== status) return false;
        if (post !== 'all' && c.post_label !== post) return false;
        if (q) {
            const hay = `${c.author_name || ''} ${c.body || ''} ${c.post_label || ''}`.toLowerCase();
            if (!hay.includes(q)) return false;
        }
        return true;
    });
}

export function canApproveAiActivityDraft(draft) {
    if (!draft) return { allowed: false, reason: 'missing' };
    if (draft.kind === 'chat' && draft.summary_kind === 'order_summary' && isProductOutOfStock(draft.product)) {
        return { allowed: false, reason: 'out_of_stock' };
    }
    return { allowed: true, reason: null };
}

function formatDurationCompact(totalMins, locale = 'en') {
    const mins = Math.max(1, Math.round(Math.abs(Number(totalMins) || 0)));
    const bn = locale === 'bn';
    if (mins < 60) return bn ? `${mins} মি.` : `${mins}m`;
    const hours = Math.floor(mins / 60);
    const remMins = mins % 60;
    if (hours < 24) {
        if (remMins === 0) return bn ? `${hours} ঘ.` : `${hours}h`;
        return bn ? `${hours} ঘ. ${remMins} মি.` : `${hours}h ${remMins}m`;
    }
    const days = Math.floor(hours / 24);
    const remHours = hours % 24;
    if (remHours === 0) return bn ? `${days} দিন` : `${days}d`;
    return bn ? `${days} দিন ${remHours} ঘ.` : `${days}d ${remHours}h`;
}

export function formatHandoffSla(handoff, locale = 'en') {
    if (!handoff) return { label: '', tone: 'neutral', overdue: false };
    const mins = handoff.sla_minutes_left;
    if (mins === null || mins === undefined || !Number.isFinite(Number(mins))) {
        return { label: locale === 'bn' ? 'SLA নির্ধারিত নেই' : 'No SLA', tone: 'neutral', overdue: false };
    }
    const n = Number(mins);
    if (n < 0) {
        const dur = formatDurationCompact(n, locale);
        return {
            label: locale === 'bn' ? `SLA শেষ (${dur})` : `Overdue (${dur})`,
            tone: 'bad',
            overdue: true,
        };
    }
    const dur = formatDurationCompact(n, locale);
    if (n <= 10) {
        return {
            label: locale === 'bn' ? `${dur} বাকি` : `${dur} left`,
            tone: 'warn',
            overdue: false,
        };
    }
    return {
        label: locale === 'bn' ? `${dur} বাকি` : `${dur} left`,
        tone: 'info',
        overdue: false,
    };
}

export function friendlyHandoffReason(handoff, locale = 'en') {
    if (!handoff) return '';
    if (handoff.reason_label) return handoff.reason_label;
    const c = String(handoff.reason_code || '').trim().toLowerCase();
    const bn = locale === 'bn';
    const map = {
        voice_transcription_failed: bn ? 'ভয়েস বার্তা শোনা যায়নি' : 'Voice message needs review',
        validator_failed_twice: bn ? 'মানুষের উত্তর প্রয়োজন' : 'Needs human reply',
        llm_failure: bn ? 'মানুষের উত্তর প্রয়োজন' : 'Needs human reply',
        ai_fallback: bn ? 'মানুষের উত্তর প্রয়োজন' : 'Needs human reply',
        two_clarifications_no_progress: bn ? 'মানুষের উত্তর প্রয়োজন' : 'Needs human reply',
        provider_send_failed: bn ? 'বার্তা পাঠানো যায়নি' : 'Delivery issue',
        window_closed_24h: bn ? '২৪ ঘণ্টার সময় শেষ' : '24h window closed',
        zero_points: bn ? 'পয়েন্ট ব্যালেন্স শেষ' : 'Points balance low',
        refund: bn ? 'রিফান্ড অনুরোধ' : 'Refund request',
        return: bn ? 'রিটার্ন অনুরোধ' : 'Return request',
        complaint: bn ? 'গ্রাহকের অভিযোগ' : 'Customer complaint',
        angry_customer: bn ? 'গ্রাহকের অভিযোগ' : 'Customer complaint',
        human_requested: bn ? 'মানুষের সাহায্য চান' : 'Asked for human',
        wholesale: bn ? 'পাইকারি অর্ডার' : 'Bulk order inquiry',
    };
    return map[c] || (bn ? 'মানুষের সাহায্য প্রয়োজন' : 'Needs human attention');
}

export function friendlyDeliveryError(rawError, locale = 'en') {
    const raw = String(rawError || '').trim();
    const low = raw.toLowerCase();
    const bn = locale === 'bn';
    if (low.includes('pages_messaging') || low.includes('admins, developers or testers')) {
        return bn
            ? 'ডেলিভারি হয়নি — Meta অ্যাপ রিভিউ সম্পন্ন হওয়ার আগে শুধু টেস্ট ইউজারের কাছে বার্তা যাবে।'
            : 'Not delivered — recipient is outside the Meta app tester list while app review is pending.';
    }
    if (low.includes('outside') && (low.includes('window') || low.includes('24'))) {
        return bn
            ? 'ডেলিভারি হয়নি — গ্রাহকের শেষ বার্তার ২৪ ঘণ্টা পেরিয়ে গেছে।'
            : 'Not delivered — 24-hour customer messaging window has expired.';
    }
    if (low.includes('token') || low.includes('expired') || low.includes('oauth') || low.includes('190')) {
        return bn
            ? 'ডেলিভারি হয়নি — চ্যানেল সংযোগ পুনরায় যাচাই প্রয়োজন।'
            : 'Not delivered — channel connection needs reconnect in Settings.';
    }
    return bn ? 'বার্তাটি চ্যানেলে পৌঁছায়নি।' : 'Message could not be delivered by the channel.';
}

export function sortHandoffsQueue(handoffs = []) {
    const rank = { urgent: 1, high: 2, normal: 3, low: 4 };
    return [...(handoffs || [])].sort((a, b) => {
        const pa = rank[a?.priority] ?? 3;
        const pb = rank[b?.priority] ?? 3;
        if (pa !== pb) return pa - pb;
        const ta = a?.sla_due_at ? Date.parse(a.sla_due_at) : Number.MAX_SAFE_INTEGER;
        const tb = b?.sla_due_at ? Date.parse(b.sla_due_at) : Number.MAX_SAFE_INTEGER;
        if (ta !== tb) return ta - tb;
        return Number(a?.id || 0) - Number(b?.id || 0);
    });
}
