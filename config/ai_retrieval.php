<?php

/**
 * Configurable parameters for the Phase 3 AI-first pipeline:
 * debounce window, context token budget, summary cadence, and hybrid retrieval weights.
 */
return [
    'debounce' => [
        'default_seconds' => 6,
        'min_seconds' => 5,
        'max_seconds' => 10,
        'recent_human_reply_minutes' => 10,
    ],

    'context' => [
        'recent_messages_limit' => 30,
        'min_newest_messages_protected' => 8,
        'single_message_max_chars' => 2000,
        'token_budget' => 6000,
    ],

    'summary' => [
        'rebuild_every_turns' => 20,
        'rebuild_history_limit' => 60,
    ],

    'retrieval' => [
        'max_tokens' => 800,
        'top_k' => 8,
        'weights' => [
            'exact' => 0.45,
            'lexical' => 0.35,
            'semantic' => 0.20,
        ],
    ],

    'tools' => [
        'timeout_seconds' => 5,
    ],
];
