import { useEffect, useRef, useState } from 'react';
import { t } from '@/lib/i18n';

const PATHS = {
    layout: <><rect width="7" height="9" x="3" y="3" rx="1" /><rect width="7" height="5" x="14" y="3" rx="1" /><rect width="7" height="9" x="14" y="12" rx="1" /><rect width="7" height="5" x="3" y="16" rx="1" /></>,
    settings: <><line x1="21" x2="14" y1="4" y2="4" /><line x1="10" x2="3" y1="4" y2="4" /><line x1="21" x2="12" y1="12" y2="12" /><line x1="8" x2="3" y1="12" y2="12" /><line x1="21" x2="16" y1="20" y2="20" /><line x1="12" x2="3" y1="20" y2="20" /><line x1="14" x2="14" y1="2" y2="6" /><line x1="8" x2="8" y1="10" y2="14" /><line x1="16" x2="16" y1="18" y2="22" /></>,
    phone: <path d="M22 16.92v3a2 2 0 0 1-2.18 2 19.79 19.79 0 0 1-8.63-3.07 19.5 19.5 0 0 1-6-6 19.79 19.79 0 0 1-3.07-8.67A2 2 0 0 1 4.11 2h3a2 2 0 0 1 2 1.72 12.84 12.84 0 0 0 .7 2.81 2 2 0 0 1-.45 2.11L8.09 9.91a16 16 0 0 0 6 6l1.27-1.27a2 2 0 0 1 2.11-.45 12.84 12.84 0 0 0 2.81.7A2 2 0 0 1 22 16.92z" />,
    missed: <><path d="M22 16.92v3a2 2 0 0 1-2.18 2 19.79 19.79 0 0 1-8.63-3.07 19.5 19.5 0 0 1-6-6 19.79 19.79 0 0 1-3.07-8.67A2 2 0 0 1 4.11 2h3a2 2 0 0 1 2 1.72 12.84 12.84 0 0 0 .7 2.81 2 2 0 0 1-.45 2.11L8.09 9.91a16 16 0 0 0 6 6l1.27-1.27a2 2 0 0 1 2.11-.45 12.84 12.84 0 0 0 2.81.7A2 2 0 0 1 22 16.92z" /><line x1="22" x2="16" y1="2" y2="8" /><line x1="16" x2="22" y1="2" y2="8" /></>,
    history: <><path d="M3 12a9 9 0 1 0 9-9 9.75 9.75 0 0 0-6.74 2.74L3 8" /><path d="M3 3v5h5" /><path d="M12 7v5l4 2" /></>,
    chart: <><path d="M3 3v18h18" /><path d="M18 17V9" /><path d="M13 17V5" /><path d="M8 17v-3" /></>,
    list: <><line x1="8" x2="21" y1="6" y2="6" /><line x1="8" x2="21" y1="12" y2="12" /><line x1="8" x2="21" y1="18" y2="18" /><line x1="3" x2="3.01" y1="6" y2="6" /><line x1="3" x2="3.01" y1="12" y2="12" /><line x1="3" x2="3.01" y1="18" y2="18" /></>,
    users: <><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2" /><circle cx="9" cy="7" r="4" /><path d="M22 21v-2a4 4 0 0 0-3-3.87" /><path d="M16 3.13a4 4 0 0 1 0 7.75" /></>,
    wallet: <><path d="M19 7V4a1 1 0 0 0-1-1H5a2 2 0 0 0 0 4h15a1 1 0 0 1 1 1v4h-3a2 2 0 0 0 0 4h3a1 1 0 0 0 1-1v-2a1 1 0 0 0-1-1" /><path d="M3 5v14a2 2 0 0 0 2 2h15a1 1 0 0 0 1-1v-4" /></>,
    check: <path d="M20 6 9 17l-5-5" />,
    x: <><path d="M18 6 6 18" /><path d="m6 6 12 12" /></>,
    plus: <><path d="M5 12h14" /><path d="M12 5v14" /></>,
    copy: <><rect width="14" height="14" x="8" y="8" rx="2" /><path d="M4 16c-1.1 0-2-.9-2-2V4c0-1.1.9-2 2-2h10c1.1 0 2 .9 2 2" /></>,
    clock: <><circle cx="12" cy="12" r="10" /><polyline points="12 6 12 12 16 14" /></>,
    lock: <><rect width="18" height="11" x="3" y="11" rx="2" /><path d="M7 11V7a5 5 0 0 1 10 0v4" /></>,
    info: <><circle cx="12" cy="12" r="10" /><path d="M12 16v-4" /><path d="M12 8h.01" /></>,
    play: <polygon points="6 3 20 12 6 21 6 3" />,
    bell: <><path d="M6 8a6 6 0 0 1 12 0c0 7 3 9 3 9H3s3-2 3-9" /><path d="M10.3 21a1.94 1.94 0 0 0 3.4 0" /></>,
    trash: <><path d="M3 6h18" /><path d="M19 6v14c0 1-1 2-2 2H7c-1 0-2-1-2-2V6" /><path d="M8 6V4c0-1 1-2 2-2h4c1 0 2 1 2 2v2" /></>,
    alert: <><path d="m21.73 18-8-14a2 2 0 0 0-3.48 0l-8 14A2 2 0 0 0 4 21h16a2 2 0 0 0 1.73-3Z" /><path d="M12 9v4" /><path d="M12 17h.01" /></>,
    zap: <polygon points="13 2 3 14 12 14 11 22 21 10 12 10 13 2" />,
    back: <><path d="m12 19-7-7 7-7" /><path d="M19 12H5" /></>,
};

export function Icon({ name, size = 16 }) {
    return (
        <svg
            className="cc2-ic"
            width={size}
            height={size}
            viewBox="0 0 24 24"
            fill="none"
            stroke="currentColor"
            strokeWidth="2"
            strokeLinecap="round"
            strokeLinejoin="round"
            aria-hidden="true"
        >
            {PATHS[name] || null}
        </svg>
    );
}

export function Badge({ tone = 'mu', children }) {
    return <span className={`cc2-badge ${tone}`}>{children}</span>;
}

export function PageHeader({ title, subtitle, action }) {
    return (
        <div className="cc2-ph">
            <div>
                <h1>{title}</h1>
                {subtitle ? <p>{subtitle}</p> : null}
            </div>
            {action ? <div>{action}</div> : null}
        </div>
    );
}

export function Card({ title, description, action, children }) {
    return (
        <section className="cc2-card">
            {title ? (
                <div className="cc2-ch">
                    <div>
                        <h3>{title}</h3>
                        {description ? <p>{description}</p> : null}
                    </div>
                    {action || null}
                </div>
            ) : null}
            <div className="cc2-cc">{children}</div>
        </section>
    );
}

export function StatCard({ label, icon, value, footer, warn = false }) {
    return (
        <div className={`cc2-card cc2-stat ${warn ? 'warn' : ''}`}>
            <div className="sl">
                <span>{label}</span>
                {icon ? <Icon name={icon} size={16} /> : null}
            </div>
            <div className="sv">{value}</div>
            <div className="sf">{footer || '\u00A0'}</div>
        </div>
    );
}

export function Tabs({ items, value, onChange, style }) {
    return (
        <div className="cc2-tabs" role="tablist" style={style}>
            {items.map(([key, label]) => (
                <button
                    key={key}
                    type="button"
                    role="tab"
                    aria-selected={value === key}
                    className={`cc2-tab ${value === key ? 'on' : ''}`}
                    onClick={() => onChange(key)}
                >
                    {label}
                </button>
            ))}
        </div>
    );
}

export function Switch({ checked, onChange, disabled = false, label }) {
    return (
        <label className="cc2-sw" aria-label={label}>
            <input
                type="checkbox"
                checked={!!checked}
                disabled={disabled}
                onChange={(e) => onChange(e.target.checked)}
            />
            <span />
        </label>
    );
}

export function AlertBox({ tone = 'in', icon = 'info', action, children }) {
    return (
        <div className={`cc2-al ${tone}`} role={tone === 'er' ? 'alert' : 'status'}>
            <Icon name={icon} size={18} />
            <div className="ab">{children}</div>
            {action || null}
        </div>
    );
}

export function EmptyState({ icon = 'info', title, description, action }) {
    return (
        <div className="cc2-emp">
            <div className="cc2-ei"><Icon name={icon} size={20} /></div>
            <b>{title}</b>
            {description ? <p style={{ marginTop: 4 }}>{description}</p> : null}
            {action ? <div>{action}</div> : null}
        </div>
    );
}

export function HelpTip({ text }) {
    const [open, setOpen] = useState(false);
    const ref = useRef(null);

    useEffect(() => {
        if (!open) return undefined;
        const onDoc = (e) => {
            if (ref.current && !ref.current.contains(e.target)) setOpen(false);
        };
        const onKey = (e) => {
            if (e.key === 'Escape') setOpen(false);
        };
        document.addEventListener('mousedown', onDoc);
        window.addEventListener('keydown', onKey);
        return () => {
            document.removeEventListener('mousedown', onDoc);
            window.removeEventListener('keydown', onKey);
        };
    }, [open]);

    return (
        <span className="cc2-hp-wrap" ref={ref}>
            <button
                type="button"
                className="cc2-hp"
                title={text}
                aria-label={text}
                aria-expanded={open}
                onClick={(e) => {
                    e.stopPropagation();
                    setOpen((v) => !v);
                }}
            >
                ?
            </button>
            {open ? <span className="cc2-hp-pop" role="tooltip">{text}</span> : null}
        </span>
    );
}

export function Modal({ title, description, onClose, children }) {
    useEffect(() => {
        const onKey = (e) => {
            if (e.key === 'Escape') onClose?.();
        };
        window.addEventListener('keydown', onKey);
        return () => window.removeEventListener('keydown', onKey);
    }, [onClose]);

    return (
        <div className="cc2-portal">
            <div
                className="cc2-ov"
                onClick={(e) => {
                    if (e.target === e.currentTarget) onClose?.();
                }}
            >
                <div className="cc2-modal" role="dialog" aria-modal="true" aria-label={title}>
                    {title ? <h3>{title}</h3> : null}
                    {description ? <div className="dsc">{description}</div> : null}
                    {children}
                </div>
            </div>
        </div>
    );
}

/**
 * Confirmation dialog following Section 12 & call-center-seller.html:
 * Safe "No, go back" button on the LEFT, primary/destructive action on the RIGHT.
 */
export function ConfirmDialog({ title, body, confirmLabel, danger = false, busy = false, onConfirm, onCancel }) {
    return (
        <Modal title={title} onClose={busy ? undefined : onCancel}>
            <div className="dsc">{body}</div>
            <div className="cc2-mact">
                <button type="button" className="cc2-btn out" disabled={busy} onClick={onCancel}>
                    {t('No, go back')}
                </button>
                <button
                    type="button"
                    className={`cc2-btn ${danger ? 'des' : ''}`}
                    disabled={busy}
                    onClick={onConfirm}
                >
                    {confirmLabel}
                </button>
            </div>
        </Modal>
    );
}
