import { AlertCircle, AlertTriangle, CheckCircle2, Clock, RefreshCw, ShieldOff } from 'lucide-react';
import { useEffect, useState } from 'react';

/**
 * Shows the live health of one integration connection in plain words.
 * Uses the Scalenow Bd design system (light & dark safe, zero emoji).
 */
export default function ConnectionHealthCard({ connectionId, topUpUrl, t }) {
    const [health, setHealth] = useState(null);
    const [loading, setLoading] = useState(true);
    const [error, setError] = useState(null);

    function load() {
        setLoading(true);
        fetch(`/storefront/integrations/connections/${connectionId}/health`, {
            headers: { 'X-Requested-With': 'XMLHttpRequest', Accept: 'application/json' },
        })
            .then((r) => {
                if (!r.ok) throw new Error(r.status);
                return r.json();
            })
            .then((data) => {
                setHealth(data);
                setError(null);
            })
            .catch(() => setError(t('Could not load connection status.')))
            .finally(() => setLoading(false));
    }

    useEffect(() => {
        load();
        const timer = setInterval(() => {
            if (typeof document !== 'undefined' && document.hidden) return;
            load();
        }, 120_000);
        const onVisible = () => {
            if (!document.hidden) load();
        };
        document.addEventListener('visibilitychange', onVisible);
        return () => {
            clearInterval(timer);
            document.removeEventListener('visibilitychange', onVisible);
        };
    }, [connectionId]);

    if (loading && !health) {
        return (
            <div className="sn-card sf-health-card">
                <Clock size={17} strokeWidth={1.9} className="sf-muted" aria-hidden="true" />
                <span className="sf-muted sf-sm">{t('Checking connection...')}</span>
            </div>
        );
    }

    if (error) {
        return (
            <div className="sf-alert sf-alert-danger" role="alert">
                <AlertCircle size={17} strokeWidth={2} aria-hidden="true" />
                <div style={{ flex: 1 }}>
                    <strong>{error}</strong>
                </div>
                <button type="button" className="sn-btn sn-btn-ghost sn-btn-xs" onClick={load}>
                    <RefreshCw size={13} strokeWidth={2} aria-hidden="true" />
                    <span>{t('Check again')}</span>
                </button>
            </div>
        );
    }

    const h = health || {};

    if (h.status_label === 'paused') {
        return (
            <div className="sf-alert sf-alert-warn" role="status">
                <AlertTriangle size={18} strokeWidth={2} aria-hidden="true" />
                <div style={{ flex: 1 }}>
                    <strong>{t('Your connection is paused.')}</strong>
                    <div className="sf-sm" style={{ marginTop: 3 }}>
                        {t('You have no points left. Your own website keeps taking customer orders normally, and paused orders will sync automatically when you top up.')}
                    </div>
                </div>
                <a href={topUpUrl} className="sn-btn sn-btn-primary sn-btn-sm">
                    {t('Buy more points')}
                </a>
            </div>
        );
    }

    if (h.status_label === 'error' || h.status_label === 'degraded') {
        const label = h.status_label === 'error'
            ? t('Connection error')
            : t('Connection issues detected');

        return (
            <div className="sf-alert sf-alert-danger" role="alert">
                <AlertCircle size={18} strokeWidth={2} aria-hidden="true" />
                <div style={{ flex: 1 }}>
                    <strong>{label}</strong>
                    {h.recent_failures > 0 && (
                        <div className="sf-sm" style={{ marginTop: 3 }}>
                            {t(':count webhook deliveries failed in the last 24 hours.', { count: h.recent_failures })}
                        </div>
                    )}
                    {h.failure_count >= 3 && (
                        <div className="sf-sm" style={{ marginTop: 2 }}>
                            {t('Repeated failures detected. Check that your website is reachable.')}
                        </div>
                    )}
                </div>
                <button type="button" className="sn-btn sn-btn-secondary sn-btn-xs" onClick={load}>
                    <RefreshCw size={13} strokeWidth={2} aria-hidden="true" />
                    <span>{t('Check again')}</span>
                </button>
            </div>
        );
    }

    if (h.status_label === 'disabled') {
        return (
            <div className="sn-card sf-health-card">
                <ShieldOff size={17} strokeWidth={1.9} className="sf-muted" aria-hidden="true" />
                <span className="sf-sm">{t('This connection is turned off. Reconnect to start receiving orders again.')}</span>
            </div>
        );
    }

    if (h.status_label === 'pending') {
        return (
            <div className="sn-card sf-health-card">
                <Clock size={17} strokeWidth={1.9} className="sf-muted" aria-hidden="true" />
                <span className="sf-sm">{t('Connection is being tested. This can take up to one minute.')}</span>
            </div>
        );
    }

    if (h.status_label === 'active') {
        const warnings = [];
        if (h.unmatched_products > 0) {
            warnings.push(
                <li key="unmatched">
                    {t(':count product(s) from your website are not matched yet. Match them so stock stays in step.', {
                        count: h.unmatched_products,
                    })}
                </li>,
            );
        }
        if (h.pending_outbound > 0) {
            warnings.push(
                <li key="outbound">
                    {t(':count status update(s) are queued to send to your website.', {
                        count: h.pending_outbound,
                    })}
                </li>,
            );
        }
        if (h.pending_inbound > 0) {
            warnings.push(
                <li key="inbound">
                    {t(':count order event(s) from your website are waiting to be processed.', {
                        count: h.pending_inbound,
                    })}
                </li>,
            );
        }

        if (warnings.length === 0) {
            return (
                <div className="sn-card sf-health-card is-ok">
                    <CheckCircle2 size={18} strokeWidth={2} className="sf-ic-ok" aria-hidden="true" />
                    <div style={{ flex: 1 }}>
                        <strong>{t('Connection is active.')}</strong>
                        {h.last_success_at && (
                            <div className="sf-muted sf-sm">
                                {t('Last successful sync: :time', { time: formatTime(h.last_success_at) })}
                            </div>
                        )}
                    </div>
                    <button type="button" className="sn-btn sn-btn-ghost sn-btn-xs" onClick={load}>
                        <RefreshCw size={13} strokeWidth={2} aria-hidden="true" />
                        <span>{t('Refresh')}</span>
                    </button>
                </div>
            );
        }

        return (
            <div className="sf-alert sf-alert-warn" role="status">
                <AlertTriangle size={18} strokeWidth={2} aria-hidden="true" />
                <div style={{ flex: 1 }}>
                    <strong>{t('Action needed')}</strong>
                    <ul className="sf-error-steps">{warnings}</ul>
                </div>
            </div>
        );
    }

    return (
        <div className="sn-card sf-health-card">
            <span className="sf-muted sf-sm">{t('Connection status unavailable.')}</span>
        </div>
    );
}

function formatTime(iso) {
    if (!iso) return '';
    try {
        return new Intl.DateTimeFormat(undefined, {
            dateStyle: 'medium',
            timeStyle: 'short',
        }).format(new Date(iso));
    } catch {
        return iso;
    }
}
