import { t } from '@/lib/i18n';
import { ExternalLink, Monitor, Smartphone, X } from 'lucide-react';
import { forwardRef, useEffect, useImperativeHandle, useMemo, useRef, useState } from 'react';

/**
 * Mounts the exact Scalenow Bd Storefront Builder (/scalenow-bd-storefront-v2.html)
 * without rewriting or altering its visual design, themes, drag-and-drop editor,
 * AI guardrails, or Customer Shop. Bridges live Inertia props & save/publish events
 * cleanly via postMessage.
 */
const StorefrontBuilderFrame = forwardRef(function StorefrontBuilderFrame(
    {
        initialScreen = 'wizard',
        initialStep = null,
        flow = null,
        hideReturn = true,
        fullScreen = false,
        hydration = null,
        onEvent = null,
        minHeight = 'calc(100vh - 136px)',
        title = 'Scalenow Bd Storefront Builder',
        className = '',
    },
    ref,
) {
    const iframeRef = useRef(null);
    const readyRef = useRef(false);
    const hydrationRef = useRef(hydration);
    const fullScreenRef = useRef(fullScreen);
    hydrationRef.current = hydration;
    fullScreenRef.current = fullScreen;

    const src = useMemo(() => {
        const params = new URLSearchParams();
        params.set('embedded', '1');
        if (initialScreen) params.set('screen', initialScreen);
        if (initialStep) params.set('step', String(initialStep));
        if (flow) params.set('flow', flow);
        if (hideReturn) params.set('hideReturn', '1');
        return `/scalenow-bd-storefront-v2.html?${params.toString()}`;
    }, [initialScreen, initialStep, flow, hideReturn]);

    const sendHydration = () => {
        const win = iframeRef.current?.contentWindow;
        if (!win) return;
        win.postMessage({ type: 'scalenow:fullscreen', value: Boolean(fullScreenRef.current) }, '*');
        if (!hydrationRef.current) return;
        win.postMessage({ type: 'scalenow:hydrate', payload: hydrationRef.current }, '*');
    };

    useImperativeHandle(ref, () => ({
        navigate(screen) {
            iframeRef.current?.contentWindow?.postMessage({ type: 'scalenow:navigate', screen }, '*');
        },
        saveDraft() {
            iframeRef.current?.contentWindow?.postMessage({ type: 'scalenow:save-draft' }, '*');
        },
        publish() {
            iframeRef.current?.contentWindow?.postMessage({ type: 'scalenow:publish' }, '*');
        },
        hydrate(payload) {
            iframeRef.current?.contentWindow?.postMessage({ type: 'scalenow:hydrate', payload }, '*');
        },
        ack(action, ok, message = '') {
            iframeRef.current?.contentWindow?.postMessage({ type: 'scalenow:ack', action, ok, message }, '*');
        },
    }));

    useEffect(() => {
        const handleMessage = async (e) => {
            const msg = e.data;
            if (!msg || typeof msg !== 'object' || msg.type !== 'scalenow:event') return;
            if (iframeRef.current && e.source !== iframeRef.current.contentWindow) return;
            if (msg.event === 'ready') {
                readyRef.current = true;
                sendHydration();
            }
            // Bridge live Gemini AI Storefront commands from the builder iframe to Laravel
            if (msg.event === 'ai-command') {
                const payload = msg.payload || {};
                const csrfToken = document.querySelector('meta[name="csrf-token"]')?.content || '';
                try {
                    const res = await fetch('/storefront/ai/command', {
                        method: 'POST',
                        headers: {
                            'Content-Type': 'application/json',
                            'X-CSRF-TOKEN': csrfToken,
                            Accept: 'application/json',
                        },
                        body: JSON.stringify({
                            prompt: payload.prompt || '',
                            target_spot: payload.target_spot || '',
                            step: payload.step || 'editor',
                            business_name: payload.business_name || '',
                            business_type: payload.business_type || '',
                            current_design: payload.current_design || {},
                        }),
                    });
                    const json = await res.json().catch(() => ({}));
                    iframeRef.current?.contentWindow?.postMessage({
                        type: 'scalenow:ai-result',
                        requestId: payload.requestId || null,
                        result: res.ok ? json : { ok: false, summary: json.message || 'AI request failed.' },
                    }, '*');
                } catch {
                    iframeRef.current?.contentWindow?.postMessage({
                        type: 'scalenow:ai-result',
                        requestId: payload.requestId || null,
                        result: { ok: false, summary: 'Could not reach AI service.' },
                    }, '*');
                }
                return;
            }
            if (typeof onEvent === 'function') {
                onEvent(msg.event, msg.payload || {});
            }
        };
        window.addEventListener('message', handleMessage);
        return () => window.removeEventListener('message', handleMessage);
    }, [onEvent]);

    useEffect(() => {
        if (readyRef.current) sendHydration();
    }, [hydration]);

    useEffect(() => {
        if (readyRef.current) {
            iframeRef.current?.contentWindow?.postMessage({ type: 'scalenow:fullscreen', value: Boolean(fullScreen) }, '*');
        }
    }, [fullScreen]);

    return (
        <div className={`sf-builder-frame-wrap ${className}`} style={{ minHeight }}>
            <iframe
                ref={iframeRef}
                src={src}
                title={title}
                className="sf-builder-iframe"
                style={{ minHeight }}
                allow="clipboard-write"
            />
        </div>
    );
});

export default StorefrontBuilderFrame;

/**
 * Full interactive Customer Shop Preview Modal — lets sellers & admins open any
 * storefront's live Customer Shop (Home, Categories, Search, Load More pagination,
 * Product Detail with Variants & Stock-0 block, Cart, COD Checkout, Order Tracking)
 * in Desktop or Mobile viewport right inside the dashboard.
 */
export function CustomerShopModal({ open, onClose, storeName, storeUrl, slug, themeColor, products, setup, design, previewUrl = null }) {
    const [device, setDevice] = useState('desktop');

    useEffect(() => {
        if (!open) return undefined;
        const onKey = (e) => {
            if (e.key === 'Escape') onClose?.();
        };
        window.addEventListener('keydown', onKey);
        return () => window.removeEventListener('keydown', onKey);
    }, [open, onClose]);

    if (!open) return null;

    const hydration = {
        storeName: storeName || '',
        slug: slug || '',
        themeColor: themeColor || '#411550',
        products: Array.isArray(products) ? products : [],
        ...(setup ? { setup } : {}),
        ...(design ? { design } : {}),
        screen: 'customer',
    };

    return (
        <div className="sf-modal-backdrop" role="presentation" onClick={onClose}>
            <div
                className="sf-shop-modal"
                role="dialog"
                aria-modal="true"
                aria-label={t('Customer shop preview')}
                onClick={(e) => e.stopPropagation()}
            >
                <div className="sf-shop-modal-head">
                    <div className="sf-shop-modal-meta">
                        <strong>{storeName || t('Customer Shop')}</strong>
                        {storeUrl && (
                            <span className="sf-shop-modal-url" dir="ltr">
                                {storeUrl}
                            </span>
                        )}
                    </div>
                    <div className="sf-shop-modal-actions">
                        <div className="sf-seg" role="group" aria-label={t('Preview device')}>
                            <button
                                type="button"
                                className={device === 'desktop' ? 'active' : ''}
                                onClick={() => setDevice('desktop')}
                            >
                                <Monitor size={14} strokeWidth={1.9} aria-hidden="true" />
                                <span>{t('Desktop')}</span>
                            </button>
                            <button
                                type="button"
                                className={device === 'mobile' ? 'active' : ''}
                                onClick={() => setDevice('mobile')}
                            >
                                <Smartphone size={14} strokeWidth={1.9} aria-hidden="true" />
                                <span>{t('Mobile')}</span>
                            </button>
                        </div>
                        {storeUrl && storeUrl.startsWith('http') && (
                            <a
                                className="sn-btn sn-btn-ghost sn-btn-sm"
                                href={storeUrl}
                                target="_blank"
                                rel="noreferrer"
                            >
                                <ExternalLink size={14} strokeWidth={1.9} aria-hidden="true" />
                                <span>{t('Open URL')}</span>
                            </a>
                        )}
                        <button
                            type="button"
                            className="sn-btn sn-btn-ghost sn-btn-sm"
                            onClick={onClose}
                            aria-label={t('Close')}
                        >
                            <X size={16} strokeWidth={2} aria-hidden="true" />
                        </button>
                    </div>
                </div>
                <div className={`sf-shop-modal-body ${device === 'mobile' ? 'is-mobile' : ''}`}>
                    <div className={`sf-shop-device-shell ${device === 'mobile' ? 'is-mobile' : ''}`}>
                        {previewUrl ? (
                            <iframe
                                src={previewUrl}
                                title={`${storeName || 'Store'} Customer Preview`}
                                className="sf-builder-iframe"
                                style={{ minHeight: device === 'mobile' ? '680px' : 'calc(88vh - 64px)', width: '100%', border: 0 }}
                            />
                        ) : (
                            <StorefrontBuilderFrame
                                initialScreen="customer"
                                hideReturn
                                hydration={hydration}
                                minHeight={device === 'mobile' ? '680px' : 'calc(88vh - 64px)'}
                                title={`${storeName || 'Store'} Customer Preview`}
                            />
                        )}
                    </div>
                </div>
            </div>
        </div>
    );
}
