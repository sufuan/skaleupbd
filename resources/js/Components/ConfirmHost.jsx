import { useEffect, useState } from 'react';
import { AlertTriangle } from 'lucide-react';
import { setConfirmListener } from '@/lib/confirm';
import { t } from '@/lib/i18n';

// Renders the in-page confirmation dialog used by confirmDialog().
// Mounted once in AppLayout.
export default function ConfirmHost() {
    const [current, setCurrent] = useState(null);

    useEffect(() => {
        setConfirmListener((req) => setCurrent(req));
        return () => setConfirmListener(null);
    }, []);

    useEffect(() => {
        if (!current) return undefined;
        const onKey = (e) => {
            if (e.key === 'Escape') {
                current.resolve(false);
                setCurrent(null);
            }
        };
        window.addEventListener('keydown', onKey);
        return () => window.removeEventListener('keydown', onKey);
    }, [current]);

    if (!current) return null;

    const answer = (value) => {
        current.resolve(value);
        setCurrent(null);
    };

    return (
        <div className="overlay" onClick={() => answer(false)}>
            <div
                className="modal"
                role="alertdialog"
                aria-modal="true"
                aria-label={t('Please confirm')}
                style={{ maxWidth: 430 }}
                onClick={(e) => e.stopPropagation()}
            >
                <div style={{ display: 'flex', alignItems: 'flex-start', gap: 12, marginBottom: 18 }}>
                    <span
                        aria-hidden="true"
                        style={{
                            width: 38,
                            height: 38,
                            borderRadius: 10,
                            background: 'var(--bad-bg)',
                            color: 'var(--bad)',
                            display: 'inline-flex',
                            alignItems: 'center',
                            justifyContent: 'center',
                            flexShrink: 0,
                        }}
                    >
                        <AlertTriangle size={19} strokeWidth={1.9} />
                    </span>
                    <div style={{ minWidth: 0, flex: 1 }}>
                        <div className="b" style={{ fontSize: 15, marginBottom: 4 }}>{t('Please confirm')}</div>
                        <p style={{ fontSize: 13.5, lineHeight: 1.55, margin: 0, color: 'var(--mut)' }}>
                            {current.message}
                        </p>
                    </div>
                </div>
                <div style={{ display: 'flex', gap: 8, justifyContent: 'flex-end', flexWrap: 'wrap' }}>
                    <button type="button" className="btn" data-confirm-no onClick={() => answer(false)}>
                        {t('Cancel')}
                    </button>
                    <button
                        type="button"
                        className="btn sn-btn-danger"
                        data-confirm-yes
                        onClick={() => answer(true)}
                    >
                        {t('Yes, continue')}
                    </button>
                </div>
            </div>
        </div>
    );
}
