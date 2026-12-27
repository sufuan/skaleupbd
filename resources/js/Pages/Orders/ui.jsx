import { useState } from 'react';
import { Check, Copy } from 'lucide-react';
import { t } from '@/lib/i18n';
import { toLocaleDigits } from '@/lib/money';
import { evaluateSuccessRate } from './orderHelpers';

export const STATUS_COLORS = {
    Pending:        { bg: '#FEF3C7', fg: '#92400E', line: '#FDE68A', dot: '#D97706' },
    Processing:     { bg: '#E0F2FE', fg: '#0369A1', line: '#BAE6FD', dot: '#0284C7' },
    'Ready to Ship': { bg: '#E0E7FF', fg: '#3730A3', line: '#C7D2FE', dot: '#4F46E5' },
    Shipped:        { bg: '#EDE9FE', fg: '#5B21B6', line: '#DDD6FE', dot: '#7C3AED' },
    Delivered:      { bg: '#DCFCE7', fg: '#166534', line: '#BBF7D0', dot: '#16A34A' },
    Returned:       { bg: '#FEE2E2', fg: '#991B1B', line: '#FECACA', dot: '#DC2626' },
    Cancelled:      { bg: '#F3F4F6', fg: '#4B5563', line: '#E5E7EB', dot: '#6B7280' },
    Incomplete:     { bg: '#FCE7F3', fg: '#9D174D', line: '#FBCFE8', dot: '#DB2777' },
    'Pending Return': { bg: '#FFEDD5', fg: '#9A3412', line: '#FED7AA', dot: '#EA580C' },
    'Pending Cancel': { bg: '#FEE2E2', fg: '#991B1B', line: '#FECACA', dot: '#EF4444' },
    Lost:           { bg: '#1F2937', fg: '#F9FAFB', line: '#374151', dot: '#9CA3AF' },
    Archived:       { bg: '#F1F5F9', fg: '#475569', line: '#CBD5E1', dot: '#64748B' },
    'In Transit':   { bg: '#EDE9FE', fg: '#5B21B6', line: '#DDD6FE', dot: '#7C3AED' },
    'Assigned for Delivery': { bg: '#E0F2FE', fg: '#0369A1', line: '#BAE6FD', dot: '#0284C7' },
    'Pending Entry': { bg: '#FEF3C7', fg: '#92400E', line: '#FDE68A', dot: '#D97706' },
    'Return Pending': { bg: '#FFEDD5', fg: '#9A3412', line: '#FED7AA', dot: '#EA580C' },
    'Damage & Lost': { bg: '#FEE2E2', fg: '#991B1B', line: '#FECACA', dot: '#DC2626' },
};

export function StatusPill({ status, small = false }) {
    const c = STATUS_COLORS[status] || { bg: '#F3F4F6', fg: '#374151', line: '#E5E7EB', dot: '#6B7280' };
    return (
        <span
            className={`ord-status-pill ${small ? 'is-sm' : ''}`}
            data-status={status || ''}
            style={{
                '--sp-bg': c.bg,
                '--sp-fg': c.fg,
                '--sp-line': c.line,
                '--sp-dot': c.dot,
            }}
        >
            <span className="ord-status-dot" aria-hidden="true" />
            <span>{t(status)}</span>
        </span>
    );
}

/**
 * Compact circular SVG progress ring + delivered/total + risk verdict.
 */
export function SuccessRing({ rate, size = 40 }) {
    const pct = rate === null || rate === undefined ? null : Math.max(0, Math.min(100, Math.round(Number(rate))));
    const stroke = 3.5;
    const r = (size - stroke) / 2;
    const circ = 2 * Math.PI * r;
    const color = pct === null ? 'var(--mut2)' : pct >= 80 ? 'var(--ok)' : pct >= 50 ? 'var(--warn)' : 'var(--bad)';
    const offset = pct === null ? circ : circ * (1 - pct / 100);

    return (
        <span className="ord-ring" style={{ width: size, height: size }}>
            <svg width={size} height={size} viewBox={`0 0 ${size} ${size}`} aria-hidden="true">
                <circle
                    cx={size / 2}
                    cy={size / 2}
                    r={r}
                    fill="none"
                    stroke="var(--donut-track)"
                    strokeWidth={stroke}
                />
                {pct !== null && (
                    <circle
                        cx={size / 2}
                        cy={size / 2}
                        r={r}
                        fill="none"
                        stroke={color}
                        strokeWidth={stroke}
                        strokeLinecap="round"
                        strokeDasharray={circ}
                        strokeDashoffset={offset}
                        transform={`rotate(-90 ${size / 2} ${size / 2})`}
                    />
                )}
            </svg>
            <span className="ord-ring-val sn-num" style={{ color }}>
                {pct === null ? '—' : toLocaleDigits(`${pct}%`)}
            </span>
        </span>
    );
}

export function SuccessCell({ fraud, compact = false }) {
    const info = evaluateSuccessRate(fraud);
    if (!info.hasData) {
        return (
            <div className={`ord-sr is-new ${compact ? 'is-compact' : ''}`}>
                <SuccessRing rate={null} size={compact ? 34 : 38} />
                <div className="ord-sr-meta">
                    <span className="ord-sr-verdict">{t(info.verdictKey || 'Not checked')}</span>
                    <span className="ord-sr-sub">
                        {info.orders > 0
                            ? `${toLocaleDigits(`${info.delivered}/${info.orders}`)} ${t('del.')}`
                            : t('No history')}
                    </span>
                </div>
            </div>
        );
    }

    return (
        <div className={`ord-sr is-${info.tier} ${compact ? 'is-compact' : ''}`}>
            <SuccessRing rate={info.pct} size={compact ? 34 : 38} />
            <div className="ord-sr-meta">
                <span className={`ord-sr-verdict is-${info.tier}`}>{t(info.verdictKey)}</span>
                <span className="ord-sr-sub sn-num">
                    {toLocaleDigits(`${info.delivered}/${info.orders}`)} {t('del.')}
                </span>
            </div>
        </div>
    );
}

export function CopyButton({ value, label, compact = false, className = '' }) {
    const [copied, setCopied] = useState(false);

    const handleCopy = (e) => {
        e.preventDefault();
        e.stopPropagation();
        const text = String(value ?? '').trim();
        if (!text) return;
        const mark = () => {
            setCopied(true);
            setTimeout(() => setCopied(false), 1500);
        };
        if (typeof navigator !== 'undefined' && navigator.clipboard?.writeText) {
            navigator.clipboard.writeText(text).then(mark).catch(() => {
                fallbackCopy(text);
                mark();
            });
        } else {
            fallbackCopy(text);
            mark();
        }
    };

    return (
        <button
            type="button"
            className={`ord-copy-btn ${copied ? 'is-copied' : ''} ${compact ? 'is-sm' : ''} ${className}`}
            onClick={handleCopy}
            title={copied ? t('Copied') : (label || t('Copy'))}
            aria-label={copied ? t('Copied') : (label || t('Copy'))}
        >
            {copied ? <Check size={compact ? 11 : 12} strokeWidth={2.5} aria-hidden="true" /> : <Copy size={compact ? 11 : 12} strokeWidth={2} aria-hidden="true" />}
            {copied && <span className="ord-copy-tag">{t('Copied')}</span>}
        </button>
    );
}

function fallbackCopy(text) {
    try {
        const el = document.createElement('textarea');
        el.value = text;
        el.setAttribute('readonly', '');
        el.style.position = 'fixed';
        el.style.opacity = '0';
        document.body.appendChild(el);
        el.select();
        document.execCommand('copy');
        document.body.removeChild(el);
    } catch {
        // ignore copy errors in headless contexts
    }
}

export const fmt = (n) => toLocaleDigits(`৳${Number(n || 0).toLocaleString('en-IN', { maximumFractionDigits: 2 })}`);
export const fmtInt = (n) => toLocaleDigits(Number(n || 0).toLocaleString('en-IN'));
