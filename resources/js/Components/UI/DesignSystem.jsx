import { useState } from 'react';
import { Check, Copy, Inbox, X } from 'lucide-react';
import { t } from '@/lib/i18n';
import { toLocaleDigits } from '@/lib/money';
import Spinner from '@/Components/Spinner';

/**
 * Shared Scalenow Bd UI Primitives (Step 1).
 * Matched to the approved Seller Dashboard reference:
 * - #411550 deep plum primary accent, warm neutrals, Light & Dark theme.
 * - Status always renders colour + words, never colour alone.
 * - Tabular numerals on all currency/metric values; negative money in red with leading minus.
 * - Bangla & English i18n-safe via t(...).
 */

export const ORDER_STATUS_TONE = {
    Pending: 'warn',
    Processing: 'info',
    'Ready to Ship': 'info',
    Shipped: 'plum',
    Delivered: 'ok',
    Returned: 'bad',
    Cancelled: 'bad',
    Incomplete: 'neutral',
    'Pending Return': 'warn',
    'Pending Cancel': 'warn',
    Lost: 'bad',
    'On Hold': 'warn',
    Archived: 'neutral',
};

export function formatTaka(value, { decimals = 0 } = {}) {
    const n = Number(value) || 0;
    const neg = n < 0;
    const abs = Math.abs(n);
    const formatted = abs.toLocaleString('en-IN', {
        minimumFractionDigits: decimals,
        maximumFractionDigits: decimals,
    });
    return toLocaleDigits(`${neg ? '-' : ''}৳${formatted}`);
}

export function Money({ value, decimals = 0, className = '' }) {
    const n = Number(value) || 0;
    const neg = n < 0;
    return (
        <span className={`sn-num ${neg ? 'sn-money-neg' : ''} ${className}`.trim()}>
            {formatTaka(n, { decimals })}
        </span>
    );
}

export function StatusBadge({ label, tone, dot = true, className = '' }) {
    const resolvedTone = tone || ORDER_STATUS_TONE[label] || 'neutral';
    return (
        <span className={`sn-badge ${resolvedTone} ${className}`.trim()}>
            {dot && <span className="sn-badge-dot" aria-hidden="true" />}
            <span>{label}</span>
        </span>
    );
}

export function PageHeader({ title, subtitle, action, back }) {
    return (
        <div className="mb-4 flex flex-wrap items-start justify-between gap-3">
            <div className="min-w-0 flex-[1_1_240px]">
                {back && <div className="mb-1.5">{back}</div>}
                <h1 className="page-h">{title}</h1>
                {subtitle && <div className="page-sub" style={{ marginBottom: 0 }}>{subtitle}</div>}
            </div>
            {action && <div className="flex flex-wrap items-center gap-2 shrink-0 max-w-full">{action}</div>}
        </div>
    );
}

export function Card({ title, subtitle, action, children, className = '' }) {
    return (
        <section className={`sn-card ${className}`.trim()}>
            {(title || subtitle || action) && (
                <div className="mb-3 flex flex-wrap items-start justify-between gap-2">
                    <div className="min-w-0">
                        {title && <h3 className="m-0">{title}</h3>}
                        {subtitle && <div className="card-sub" style={{ marginBottom: 0 }}>{subtitle}</div>}
                    </div>
                    {action && <div className="flex items-center gap-2 shrink-0">{action}</div>}
                </div>
            )}
            {children}
        </section>
    );
}

export function StatCard({ label, value, sub, icon: IconComp, badge, className = '' }) {
    return (
        <div className={`sn-stat ${className}`.trim()}>
            <div className="sn-stat-top">
                <span className="sn-stat-lbl">{label}</span>
                {badge || (IconComp ? <IconComp size={16} strokeWidth={1.75} style={{ color: 'var(--mut)' }} aria-hidden="true" /> : null)}
            </div>
            <div className="sn-stat-val">{value}</div>
            {sub && <div className="sn-stat-sub">{sub}</div>}
        </div>
    );
}

export function Button({ variant = 'secondary', size = 'md', loading = false, disabled, children, className = '', type = 'button', ...rest }) {
    const vClass = {
        primary: 'sn-btn-pri',
        secondary: '',
        ghost: 'sn-btn-ghost',
        danger: 'sn-btn-danger',
    }[variant] || '';
    const sClass = size === 'sm' ? 'sn-btn-sm' : size === 'lg' ? 'sn-btn-lg' : '';
    return (
        <button
            type={type}
            disabled={disabled || loading}
            className={`sn-btn ${vClass} ${sClass} ${className}`.trim()}
            {...rest}
        >
            {loading && <Spinner size={14} />}
            {children}
        </button>
    );
}

export function EmptyState({ icon: IconComp = Inbox, title, description, action }) {
    return (
        <div className="sn-empty">
            <div className="sn-empty-ic" aria-hidden="true">
                <IconComp size={22} strokeWidth={1.75} />
            </div>
            <div className="sn-empty-title">{title}</div>
            {description && <p className="sn-empty-desc">{description}</p>}
            {action && <div>{action}</div>}
        </div>
    );
}

export function Skeleton({ rows = 4, height = 16, className = '' }) {
    return (
        <div className={`space-y-2.5 ${className}`.trim()} aria-busy="true" aria-label={t('Loading')}>
            {Array.from({ length: rows }).map((_, i) => (
                <div
                    key={i}
                    className="sn-skel"
                    style={{ height, width: i === rows - 1 ? '68%' : '100%' }}
                />
            ))}
        </div>
    );
}

export function Tabs({ items, active, onChange }) {
    return (
        <div className="sn-tabs" role="tablist">
            {items.map((it) => {
                const isAct = it.key === active;
                return (
                    <button
                        key={it.key}
                        type="button"
                        role="tab"
                        aria-selected={isAct}
                        className={`sn-tab ${isAct ? 'act' : ''}`}
                        onClick={() => onChange(it.key)}
                    >
                        <span>{it.label}</span>
                        {it.count !== undefined && it.count !== null && (
                            <span className="sn-tab-cnt">{it.count}</span>
                        )}
                    </button>
                );
            })}
        </div>
    );
}

export function Pagination({ currentPage = 1, lastPage = 1, total = 0, from = 0, to = 0, onPage }) {
    if (lastPage <= 1 && !total) return null;
    const pages = [];
    const start = Math.max(1, currentPage - 2);
    const end = Math.min(lastPage, currentPage + 2);
    for (let p = start; p <= end; p++) pages.push(p);

    return (
        <nav className="sn-pagination" aria-label={t('Pagination')}>
            <span className="sn-num">
                {total > 0 ? `${from}–${to} / ${total.toLocaleString('en-IN')}` : ''}
            </span>
            {lastPage > 1 && (
                <div className="sn-page-list">
                    <button
                        type="button"
                        className="sn-page-btn"
                        disabled={currentPage <= 1}
                        onClick={() => onPage?.(currentPage - 1)}
                    >
                        {t('Previous')}
                    </button>
                    {pages.map((p) => (
                        <button
                            key={p}
                            type="button"
                            className={`sn-page-btn ${p === currentPage ? 'act' : ''}`}
                            aria-current={p === currentPage ? 'page' : undefined}
                            onClick={() => onPage?.(p)}
                        >
                            {p}
                        </button>
                    ))}
                    <button
                        type="button"
                        className="sn-page-btn"
                        disabled={currentPage >= lastPage}
                        onClick={() => onPage?.(currentPage + 1)}
                    >
                        {t('Next')}
                    </button>
                </div>
            )}
        </nav>
    );
}

export function Drawer({ open, onClose, title, subtitle, footer, children }) {
    if (!open) return null;
    return (
        <>
            <div className="overlay" style={{ padding: 0 }} onClick={onClose} />
            <div className="sn-drawer" role="dialog" aria-modal="true" aria-label={title}>
                <div className="sn-drawer-head">
                    <div className="min-w-0 flex-1">
                        <div className="b" style={{ fontSize: 15 }}>{title}</div>
                        {subtitle && <div className="sm mut">{subtitle}</div>}
                    </div>
                    <button type="button" className="icon-btn" onClick={onClose} aria-label={t('Close')}>
                        <X size={18} strokeWidth={1.75} />
                    </button>
                </div>
                <div className="sn-drawer-body">{children}</div>
                {footer && <div className="sn-drawer-foot">{footer}</div>}
            </div>
        </>
    );
}

export function CopyText({ text, label, mono = true }) {
    const [copied, setCopied] = useState(false);
    const copy = () => {
        if (!text) return;
        navigator.clipboard?.writeText(String(text)).then(() => {
            setCopied(true);
            setTimeout(() => setCopied(false), 1400);
        }).catch(() => {});
    };
    return (
        <button
            type="button"
            className={`sn-copy-btn ${mono ? 'sn-mono' : ''}`}
            onClick={copy}
            title={copied ? t('Copied') : t('Copy')}
        >
            <span>{label || text}</span>
            {copied
                ? <Check size={13} strokeWidth={2} style={{ color: 'var(--ok)' }} />
                : <Copy size={13} strokeWidth={1.75} style={{ color: 'var(--mut2)' }} />}
        </button>
    );
}

export function SelectInput({ className = '', children, ...props }) {
    return (
        <select {...props} className={`sn-select ${className}`.trim()}>
            {children}
        </select>
    );
}

export function DateRangeBar({ presets = [], active, onPreset, from, to, onFromChange, onToChange, className = '' }) {
    return (
        <div className={`flex flex-wrap items-center gap-2 ${className}`.trim()}>
            {presets.length > 0 && (
                <div className="inline-flex flex-wrap items-center gap-1 rounded-[10px] border border-[var(--line)] bg-[var(--track-bg)] p-1">
                    {presets.map((p) => {
                        const isAct = active === p.key;
                        return (
                            <button
                                key={p.key}
                                type="button"
                                onClick={() => onPreset?.(p.key)}
                                className={`rounded-[7px] px-2.5 py-1 text-[12.5px] font-semibold transition ${
                                    isAct
                                        ? 'bg-[#411550] text-white'
                                        : 'text-[var(--mut)] hover:bg-[var(--chip)] hover:text-[var(--ink)]'
                                }`}
                            >
                                {p.label}
                            </button>
                        );
                    })}
                </div>
            )}
            {(onFromChange || onToChange) && (
                <div className="flex items-center gap-1.5">
                    <input
                        type="date"
                        value={from || ''}
                        onChange={(e) => onFromChange?.(e.target.value)}
                        aria-label={t('From date')}
                        className="sn-input !w-auto !min-h-[34px] !py-1 !text-[12.5px]"
                    />
                    <span className="text-[12px] text-[var(--mut)]">–</span>
                    <input
                        type="date"
                        value={to || ''}
                        onChange={(e) => onToChange?.(e.target.value)}
                        aria-label={t('To date')}
                        className="sn-input !w-auto !min-h-[34px] !py-1 !text-[12.5px]"
                    />
                </div>
            )}
        </div>
    );
}

export function BarChartMini({ data = [], height = 140, formatValue }) {
    const max = Math.max(1, ...data.map((d) => Number(d.value) || 0));
    return (
        <div className="w-full" role="img" aria-label={t('Chart')}>
            <div
                className="flex items-end gap-1.5"
                style={{ height }}
            >
                {data.map((d, idx) => {
                    const val = Number(d.value) || 0;
                    const pct = Math.max(val > 0 ? 6 : 2, Math.round((val / max) * 100));
                    const titleText = `${d.label}: ${formatValue ? formatValue(val) : val.toLocaleString('en-IN')}`;
                    return (
                        <div key={`${d.label}-${idx}`} className="flex flex-1 flex-col items-center gap-1.5 min-w-0 h-full justify-end">
                            <div
                                title={titleText}
                                style={{
                                    height: `${pct}%`,
                                    background: d.highlight ? 'var(--sn-acc)' : 'var(--line-strong)',
                                }}
                                className="w-full max-w-[30px] rounded-t-[6px] transition-all"
                            />
                            <span className="text-[11px] font-medium text-[var(--mut)] truncate max-w-full">
                                {d.label}
                            </span>
                        </div>
                    );
                })}
            </div>
        </div>
    );
}
