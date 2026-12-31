<?php

return [
    'vision' => [
        // Top-K closest seller product images sent to visual comparison
        'top_k' => (int) env('AI_VISION_TOP_K', 3),
        // Minimum vision confidence [0..1] for MATCH vs UNSURE vs NOT_FOUND
        'match_threshold' => (float) env('AI_VISION_MATCH_THRESHOLD', 0.78),
        'unsure_threshold' => (float) env('AI_VISION_UNSURE_THRESHOLD', 0.48),
        // Minimum cosine similarity when ranking product_image_embeddings
        'embedding_min_similarity' => (float) env('AI_VISION_EMBED_MIN_SIM', 0.30),
        // dHash fast shortlist thresholds (Hamming distance 0..64)
        'dhash_high_max' => (int) env('AI_VISION_DHASH_HIGH_MAX', 8),
        'dhash_shortlist_max' => (int) env('AI_VISION_DHASH_SHORTLIST_MAX', 24),
    ],
    'quantity' => [
        'max_reasonable_qty' => (int) env('AI_MAX_REASONABLE_QTY', 50),
    ],
    'human_takeover' => [
        // Minutes AI stays paused after a seller/staff replies in a conversation
        // (aligned with ai_retrieval.debounce.recent_human_reply_minutes; seller can override or resume instantly)
        'pause_minutes' => (int) env('AI_HUMAN_TAKEOVER_PAUSE_MINUTES', 10),
    ],
    'points' => [
        // Platform-admin-only default setting: refund 1 point when order cancelled BEFORE courier booking
        'default_refund_on_pre_courier_cancel' => true,
    ],
];
