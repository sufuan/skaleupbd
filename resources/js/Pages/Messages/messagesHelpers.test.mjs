import test from 'node:test';
import assert from 'node:assert/strict';
import {
    isProductOutOfStock,
    canCreateOrderFromChat,
    filterConversations,
    countConversationTabs,
    evaluateDraftMoneyGuard,
    formatSuccessVerdict,
    buildProductReplyText,
    getSavedReplies,
    filterComments,
    canApproveAiActivityDraft,
    formatHandoffSla,
    friendlyDeliveryError,
    friendlyHandoffReason,
    sortHandoffsQueue,
} from './messagesHelpers.js';

test('Stock 0 blocks order creation strictly', () => {
    assert.equal(isProductOutOfStock({ id: 102, stock: 0 }), true);
    assert.equal(isProductOutOfStock({ id: 102, stock: 5, available: 0 }), true);
    assert.equal(isProductOutOfStock({ id: 101, stock: 24, available: 20 }), false);

    assert.deepEqual(canCreateOrderFromChat({ id: 102, stock: 0 }, true), {
        allowed: false,
        reason: 'out_of_stock',
    });
    assert.deepEqual(canCreateOrderFromChat({ id: 101, stock: 12 }, false), {
        allowed: false,
        reason: 'no_permission',
    });
    assert.deepEqual(canCreateOrderFromChat({ id: 101, stock: 12 }, true), {
        allowed: true,
        reason: null,
    });
});

test('Inbox 1-tap filters and search across name, phone, and product work cleanly on busy lists', () => {
    const sample = [
        { id: 1, channel: 'facebook', customer_name: 'Nusrat Jahan', phone: '01711223344', product_name: 'Cotton Three Piece', unread: 2, ai_replied: true, needs_human: false, order_taken: false, has_draft: false, snippet: 'Size L' },
        { id: 2, channel: 'facebook', customer_name: 'Tariqul Islam', phone: '01819445566', product_name: 'White Chikankari Panjabi', unread: 0, ai_replied: false, needs_human: true, order_taken: false, has_draft: true, snippet: 'Confirm panjabi' },
        { id: 3, channel: 'facebook', customer_name: 'Meher Afroz', phone: '01911778899', product_name: 'Dhakai Jamdani', unread: 0, ai_replied: true, needs_human: false, order_taken: true, has_draft: false, snippet: 'Order confirmed INV-26102' },
    ];

    const counts = countConversationTabs(sample);
    assert.equal(counts.all, 3);
    assert.equal(counts.unread, 1);
    assert.equal(counts.ai_handled, 2);
    assert.equal(counts.needs_human, 1);
    assert.equal(counts.order_taken, 1);

    assert.equal(filterConversations(sample, { filterKey: 'needs_human' }).length, 1);
    assert.equal(filterConversations(sample, { filterKey: 'order_taken' })[0].id, 3);
    assert.equal(filterConversations(sample, { search: '0181944' })[0].id, 2);
    assert.equal(filterConversations(sample, { search: 'Jamdani' })[0].id, 3);
    assert.equal(filterConversations(sample, { search: 'nusrat' })[0].id, 1);
});

test('Money Guard detects mismatched totals and approves clean math', () => {
    const clean = evaluateDraftMoneyGuard({
        status: 'draft',
        money_check: { unit_price: 1120, qty: 1, delivery_charge: 60, discount: 0, draft_total: 1180 },
    });
    assert.equal(clean.passed, true);
    assert.equal(clean.flagged, false);
    assert.equal(clean.expectedTotal, 1180);

    const broken = evaluateDraftMoneyGuard({
        status: 'draft',
        money_check: { unit_price: 1590, qty: 1, delivery_charge: 60, discount: 0, draft_total: 1500 },
    });
    assert.equal(broken.passed, false);
    assert.equal(broken.flagged, true);
    assert.equal(broken.expectedTotal, 1650);
    assert.equal(broken.listedTotal, 1500);
});

test('Courier success rate verdicts and live product message builder match rules', () => {
    assert.equal(formatSuccessVerdict(null).key, 'New');
    assert.equal(formatSuccessVerdict(94).tone, 'ok');
    assert.equal(formatSuccessVerdict(72).tone, 'warn');
    assert.equal(formatSuccessVerdict(48).tone, 'bad');

    const inStockText = buildProductReplyText({ name: 'Cotton Three Piece', sku: 'SN-TP-101', price: 1590, stock: 24 }, 60, 'en');
    assert.match(inStockText, /1,590/);
    assert.match(inStockText, /Stock: 24/);

    const outText = buildProductReplyText({ name: 'White Chikankari Panjabi', sku: 'SN-PJ-102', price: 1650, stock: 0 }, 60, 'bn');
    assert.match(outText, /স্টক শেষ/);

    assert.equal(getSavedReplies({ name: 'Jamdani', price: 4650 }, 60, 'bn').length, 4);
});

test('Comment filtering handles channel, status, post, and search text', () => {
    const comments = [
        { id: 1, channel: 'facebook', status: 'awaiting', post_label: 'Maroon Post', author_name: 'Fatema', body: 'Dam koto?' },
        { id: 2, channel: 'instagram', status: 'replied', post_label: 'Saree Post', author_name: 'Sharmin', body: 'Blue hobe?' },
    ];
    assert.equal(filterComments(comments, { status: 'awaiting' }).length, 1);
    assert.equal(filterComments(comments, { channel: 'instagram' })[0].id, 2);
    assert.equal(filterComments(comments, { search: 'Dam' })[0].id, 1);
});

test('Phase 5: AiActivity stock-0 guard blocks order drafts and allows normal replies', () => {
    assert.deepEqual(
        canApproveAiActivityDraft({ kind: 'chat', summary_kind: 'order_summary', product: { id: 1, available: 0 } }),
        { allowed: false, reason: 'out_of_stock' },
    );
    assert.deepEqual(
        canApproveAiActivityDraft({ kind: 'chat', summary_kind: 'order_summary', product: { id: 1, available: 3 } }),
        { allowed: true, reason: null },
    );
    assert.deepEqual(
        canApproveAiActivityDraft({ kind: 'chat', summary_kind: null, product: { id: 1, available: 0 } }),
        { allowed: true, reason: null },
    );
});

test('Phase 5: Handoff SLA formatter and queue priority/SLA sorting', () => {
    const overdue = formatHandoffSla({ sla_minutes_left: -5 }, 'en');
    assert.equal(overdue.overdue, true);
    assert.equal(overdue.tone, 'bad');
    assert.match(overdue.label, /overdue/i);

    const longOverdue = formatHandoffSla({ sla_minutes_left: -1629 }, 'en');
    assert.match(longOverdue.label, /1d 3h/i);
    assert.doesNotMatch(longOverdue.label, /1629m/);

    assert.equal(friendlyHandoffReason({ reason_code: 'validator_failed_twice' }, 'en'), 'Needs human reply');
    assert.match(friendlyDeliveryError('Cannot message users until pages_messaging permission is approved', 'en'), /Meta app tester/i);

    const bnLeft = formatHandoffSla({ sla_minutes_left: 8 }, 'bn');
    assert.equal(bnLeft.tone, 'warn');
    assert.match(bnLeft.label, /8/);

    const sorted = sortHandoffsQueue([
        { id: 10, priority: 'normal', sla_due_at: '2026-12-22T12:00:00Z' },
        { id: 11, priority: 'urgent', sla_due_at: '2026-12-22T14:00:00Z' },
        { id: 12, priority: 'high', sla_due_at: '2026-12-22T11:00:00Z' },
        { id: 13, priority: 'high', sla_due_at: '2026-12-22T10:00:00Z' },
    ]);
    assert.deepEqual(sorted.map((x) => x.id), [11, 13, 12, 10]);
});
