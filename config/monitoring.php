<?php

return [
    'enabled' => filter_var(env('MONITOR_ENABLED', true), FILTER_VALIDATE_BOOLEAN),

    // Optional alert destinations (used when `monitor:health --alert` finds WARN/CRITICAL).
    'alert_email' => env('MONITOR_ALERT_EMAIL'),
    'webhook_url' => env('MONITOR_WEBHOOK_URL'),
    'webhook_secret' => env('MONITOR_WEBHOOK_SECRET'),

    // Server paths & thresholds.
    'backup_dir' => env('MONITOR_BACKUP_DIR', '/home/scalenow/backups'),
    'backup_max_age_hours' => (int) env('MONITOR_BACKUP_MAX_AGE_HOURS', 26),
    'disk_warn_pct' => (int) env('MONITOR_DISK_WARN_PCT', 85),
    'disk_critical_pct' => (int) env('MONITOR_DISK_CRITICAL_PCT', 93),
    'cooldown_minutes' => (int) env('MONITOR_ALERT_COOLDOWN_MINUTES', 60),
];
