import { forwardRef, useEffect, useImperativeHandle, useRef } from 'react';

/**
 * Mounts the storefront-ui builder (isolated bundle, own React + Tailwind,
 * built to /public/storefront-ui) in an iframe. Speaks the `scalenow:*`
 * postMessage protocol so Wizard & Editor share ONE unified header with zero
 * duplicate controls.
 */
const SfxBuilderFrame = forwardRef(function SfxBuilderFrame(
    {
        fullScreen = false,
        hydration = null,
        onEvent = null,
        minHeight = 'calc(100vh - 64px)',
        title = 'Scalenow Bd Storefront Builder',
        className = '',
    },
    ref,
) {
    const iframeRef = useRef(null);
    const readyRef = useRef(false);
    const hydrationRef = useRef(hydration);
    const fullScreenRef = useRef(fullScreen);
    const onEventRef = useRef(onEvent);
    hydrationRef.current = hydration;
    fullScreenRef.current = fullScreen;
    onEventRef.current = onEvent;

    const post = (message) => iframeRef.current?.contentWindow?.postMessage(message, window.location.origin);

    const sendHydration = () => {
        if (!hydrationRef.current) return;
        const csrf = document.querySelector('meta[name="csrf-token"]')?.content || '';
        post({
            type: 'scalenow:hydrate',
            payload: {
                ...hydrationRef.current,
                fullScreen: Boolean(fullScreenRef.current),
                csrf,
                platformDomain: hydrationRef.current.platformDomain || 'scalenowbd.com',
            },
        });
    };

    useImperativeHandle(ref, () => ({
        navigate() {},
        saveDraft() {
            post({ type: 'scalenow:save-draft' });
        },
        publish() {
            post({ type: 'scalenow:publish' });
        },
        hydrate() {
            sendHydration();
        },
        ack(action, ok, message = '') {
            post({ type: 'scalenow:ack', action, ok, message });
        },
    }));

    useEffect(() => {
        const handleMessage = (e) => {
            const msg = e.data;
            if (!msg || typeof msg !== 'object' || msg.type !== 'scalenow:event') return;
            if (iframeRef.current && e.source !== iframeRef.current.contentWindow) return;
            if (msg.event === 'ready') {
                readyRef.current = true;
                sendHydration();
                return;
            }
            if (typeof onEventRef.current === 'function') {
                onEventRef.current(msg.event, msg.payload || {});
            }
        };
        window.addEventListener('message', handleMessage);
        return () => window.removeEventListener('message', handleMessage);
    }, []);

    useEffect(() => {
        if (readyRef.current) {
            post({ type: 'scalenow:fullscreen', value: Boolean(fullScreen) });
        }
    }, [fullScreen]);

    return (
        <div className={`sf-builder-frame-wrap ${className}`} style={{ minHeight }}>
            <iframe
                ref={iframeRef}
                src="/storefront/builder-frame?embedded=1"
                title={title}
                className="sf-builder-iframe"
                style={{ minHeight }}
                allow="clipboard-write"
            />
        </div>
    );
});

export default SfxBuilderFrame;
