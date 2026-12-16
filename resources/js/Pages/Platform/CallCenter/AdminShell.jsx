import '../../../../css/callcenter-admin.css';
import { createContext, useCallback, useContext, useEffect, useState } from 'react';
import { Head, Link, router } from '@inertiajs/react';
import AppLayout from '@/Layouts/AppLayout';
import { t } from '@/lib/i18n';
import { Icon as BaseIcon } from '@/Components/CallCenter/Primitives';
import { d } from '@/Components/CallCenter/helpers';

// Lucide paths missing from Components/CallCenter/Primitives.
const EXTRA_PATHS = {
    inbox: <><polyline points="22 12 16 12 14 15 10 15 8 12 2 12" /><path d="M5.45 5.11 2 12v6a2 2 0 0 0 2 2h16a2 2 0 0 0 2-2v-6l-3.45-6.89A2 2 0 0 0 16.76 4H7.24a2 2 0 0 0-1.79 1.11z" /></>,
    tag: <><path d="M12.586 2.586A2 2 0 0 0 11.172 2H4a2 2 0 0 0-2 2v7.172a2 2 0 0 0 .586 1.414l8.704 8.704a2.426 2.426 0 0 0 3.42 0l6.58-6.58a2.426 2.426 0 0 0 0-3.42z" /><circle cx="7.5" cy="7.5" r=".5" fill="currentColor" /></>,
    msg: <path d="M7.9 20A9 9 0 1 0 4 16.1L2 22Z" />,
    log: <><rect width="8" height="4" x="8" y="2" rx="1" ry="1" /><path d="M16 4h2a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2h2" /><path d="M9 12h6" /><path d="M9 16h6" /></>,
    search: <><circle cx="11" cy="11" r="8" /><path d="m21 21-4.3-4.3" /></>,
    chev: <path d="m6 9 6 6 6-6" />,
    chevr: <path d="m9 18 6-6-6-6" />,
    eye: <><path d="M2.062 12.348a1 1 0 0 1 0-.696 10.75 10.75 0 0 1 19.876 0 1 1 0 0 1 0 .696 10.75 10.75 0 0 1-19.876 0" /><circle cx="12" cy="12" r="3" /></>,
    trend: <><polyline points="22 7 13.5 15.5 8.5 10.5 2 17" /><polyline points="16 7 22 7 22 13" /></>,
    shield: <path d="M20 13c0 5-3.5 7.5-7.66 8.95a1 1 0 0 1-.67-.01C7.5 20.5 4 18 4 13V6a1 1 0 0 1 1-1c2 0 4.5-1.2 6.24-2.72a1.17 1.17 0 0 1 1.52 0C14.51 3.81 17 5 19 5a1 1 0 0 1 1 1z" />,
    pkg: <><path d="M11 21.73a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 16V8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73z" /><path d="M12 22V12" /><path d="m3.3 7 7.703 4.734a2 2 0 0 0 1.994 0L20.7 7" /><path d="m7.5 4.27 9 5.15" /></>,
};

export function AIcon({ name, size = 16 }) {
    if (EXTRA_PATHS[name]) {
        return (
            <svg className="cca-ic" width={size} height={size} viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round" aria-hidden="true">
                {EXTRA_PATHS[name]}
            </svg>
        );
    }
    return <BaseIcon name={name} size={size} />;
}

export const CC_PAGES = [
    ['overview', 'Overview', 'layout', '/admin/call-center'],
    ['approvals', 'Approvals', 'inbox', '/admin/call-center/approvals'],
    ['sellers', 'Seller Accounts', 'users', '/admin/call-center/sellers'],
    ['numbers', 'Number Stock', 'phone', '/admin/call-center/number-stock'],
    ['pricing', 'Packages & Pricing', 'tag', '/admin/call-center/packages-pricing'],
    ['usage', 'Usage Reports', 'chart', '/admin/call-center/usage-reports'],
    ['leads', 'Contact Leads', 'msg', '/admin/call-center/contact-leads'],
    ['audit', 'Activity Log', 'log', '/admin/call-center/activity-log'],
];

const ToastCtx = createContext(() => {});
export const useCcaToast = () => useContext(ToastCtx);

/** Inertia write with preserveScroll; spec toast on success, first server error as error toast. */
export function useWrite() {
    const notify = useCcaToast();
    return useCallback((method, url, data, { toast, onSuccess, onError } = {}) => {
        router[method](url, data ?? {}, {
            preserveScroll: true,
            preserveState: true,
            onSuccess: (page) => {
                if (toast) notify(t(toast));
                onSuccess?.(page);
            },
            onError: (errors) => {
                const first = Object.values(errors || {})[0];
                if (first) notify(Array.isArray(first) ? first[0] : first, true);
                onError?.(errors);
            },
        });
    }, [notify]);
}

export function Badge({ tone = 'mu', children }) {
    return <span className={`cca-badge cca-${tone}`}>{children}</span>;
}

export function PageHeader({ title, subtitle, action }) {
    return (
        <div className="cca-ph">
            <div>
                <h1>{title}</h1>
                {subtitle ? <p>{subtitle}</p> : null}
            </div>
            {action ? <div className="cca-row">{action}</div> : null}
        </div>
    );
}

export function Stat({ label, icon, value, footer }) {
    return (
        <div className="cca-card cca-stat">
            <div className="cca-sl"><span>{label}</span>{icon ? <AIcon name={icon} size={16} /> : null}</div>
            <div className="cca-sv">{value}</div>
            <div className="cca-sf">{footer || ' '}</div>
        </div>
    );
}

export function Tabs({ items, value, onChange }) {
    return (
        <div className="cca-tabs" role="tablist">
            {items.map(([key, label]) => (
                <button key={key} type="button" role="tab" aria-selected={value === key}
                    className={`cca-tab ${value === key ? 'cca-on' : ''}`} onClick={() => onChange(key)}>
                    {label}
                </button>
            ))}
        </div>
    );
}

export function Switch({ checked, onChange, label }) {
    return (
        <label className="cca-sw" aria-label={label}>
            <input type="checkbox" checked={!!checked} onChange={(e) => onChange(e.target.checked)} />
            <span />
        </label>
    );
}

export function Empty({ icon = 'check', title, action }) {
    return (
        <div className="cca-emp">
            <div className="cca-ei"><AIcon name={icon} size={20} /></div>
            <b>{title}</b>
            {action || null}
        </div>
    );
}

export function Who({ shop, sub }) {
    return (
        <div className="cca-who">
            <div className="cca-av">{String(shop || '?').trim().charAt(0)}</div>
            <div>
                <div className="cca-b6">{shop}</div>
                {sub ? <div className="cca-xs cca-mut">{sub}</div> : null}
            </div>
        </div>
    );
}

export function Modal({ title, description, wide = false, onClose, children }) {
    useEffect(() => {
        const onKey = (e) => { if (e.key === 'Escape') onClose?.(); };
        window.addEventListener('keydown', onKey);
        return () => window.removeEventListener('keydown', onKey);
    }, [onClose]);
    return (
        <div className="cca-ov" onClick={(e) => { if (e.target === e.currentTarget) onClose?.(); }}>
            <div className={`cca-modal ${wide ? 'cca-w' : ''}`} role="dialog" aria-modal="true" aria-label={typeof title === 'string' ? title : undefined}>
                {title ? <h3>{title}</h3> : null}
                {description ? <div className="cca-dsc">{description}</div> : null}
                {children}
            </div>
        </div>
    );
}

export function Confirm({ title, body, confirmLabel, danger = false, onConfirm, onCancel }) {
    return (
        <Modal title={title} onClose={onCancel}>
            <div className="cca-dsc">{body}</div>
            <div className="cca-mact">
                <button type="button" className="cca-btn cca-out" onClick={onCancel}>{t('No, go back')}</button>
                <button type="button" className={`cca-btn ${danger ? 'cca-des' : ''}`} onClick={onConfirm}>{confirmLabel}</button>
            </div>
        </Modal>
    );
}

export function Alert({ tone = 'er', icon = 'alert', children }) {
    return (
        <div className={`cca-al cca-${tone}`} role="alert">
            <AIcon name={icon} size={18} />
            <div className="cca-ab">{children}</div>
        </div>
    );
}

export default function AdminShell({ page, counts = {}, children }) {
    const [toasts, setToasts] = useState([]);
    const notify = useCallback((text, isError = false) => {
        const id = Date.now() + Math.random();
        setToasts((prev) => [...prev, { id, text, isError }]);
        setTimeout(() => setToasts((prev) => prev.filter((x) => x.id !== id)), 3400);
    }, []);
    const current = CC_PAGES.find(([key]) => key === page) || CC_PAGES[0];

    return (
        <AppLayout>
            <Head title={t(current[1])} />
            <ToastCtx.Provider value={notify}>
                <div className="cca">
                    <div className="cca-crumb">
                        <Link href="/admin/call-center">{t('Call Center')}</Link>
                        <AIcon name="chevr" size={14} />
                        <b>{t(current[1])}</b>
                    </div>
                    <nav className="cca-sub" aria-label={t('Call Center')}>
                        {CC_PAGES.map(([key, label, icon, href]) => (
                            <Link key={key} href={href} className={`cca-nv ${key === page ? 'cca-sel' : ''}`}>
                                <AIcon name={icon} size={16} />
                                {t(label)}
                                {key === 'approvals' && counts.pending > 0 ? <span className="cca-cnt">{d(counts.pending)}</span> : null}
                                {key === 'leads' && counts.leadsNew > 0 ? <span className="cca-cnt cca-b">{d(counts.leadsNew)}</span> : null}
                            </Link>
                        ))}
                    </nav>
                    {children}
                    {toasts.length > 0 ? (
                        <div className="cca-toast-stack" aria-live="polite">
                            {toasts.map((ts) => (
                                <div key={ts.id} className={`cca-ts ${ts.isError ? 'cca-err' : ''}`}>
                                    <AIcon name={ts.isError ? 'alert' : 'check'} size={18} />
                                    <span>{ts.text}</span>
                                </div>
                            ))}
                        </div>
                    ) : null}
                </div>
            </ToastCtx.Provider>
        </AppLayout>
    );
}
