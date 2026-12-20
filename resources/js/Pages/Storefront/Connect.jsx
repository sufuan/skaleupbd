import { Head, Link, router, usePage } from '@inertiajs/react';
import {
    AlertTriangle,
    ArrowLeft,
    Check,
    CheckCircle2,
    Clock,
    Code2,
    Copy,
    Download,
    Eye,
    EyeOff,
    KeyRound,
    Link2,
    RefreshCw,
    Send,
    Share2,
    ShieldCheck,
    X,
} from 'lucide-react';
import { useEffect, useMemo, useState } from 'react';
import AppLayout from '@/Layouts/AppLayout';
import { t } from '@/lib/i18n';
import { tk } from '@/lib/money';
import {
    buildCustomCodeSnippets,
    buildDeveloperHandoffPack,
    getStorefrontErrorGuidance,
} from '@/lib/storefrontOnboarding';
import ApiKeySection from './partials/ApiKeySection';
import ConnectionHealthCard from './partials/ConnectionHealthCard';
import ProductMappingSection from './partials/ProductMappingSection';
import WebhookSection from './partials/WebhookSection';
import WooConnectSection from './partials/WooConnectSection';
import WooStatusMapSection from './partials/WooStatusMapSection';

function getInitialTab(url, wooState, apiKey) {
    try {
        const qs = String(url || '').split('?')[1] || '';
        const qTab = new URLSearchParams(qs).get('tab');
        if (qTab === 'woo' || qTab === 'custom') return qTab;
    } catch {
        // ignore
    }
    return wooState?.configured || !apiKey ? 'woo' : 'custom';
}

export default function Connect({
    sf = {},
    endpoint = '',
    businessPublicId = '',
    apiKey = null,
    freshKey = null,
    apiOrders = [],
    wooState = {},
    healthConnections = [],
    topUpUrl = '/billing',
}) {
    const page = usePage();
    const [tab, setTab] = useState(() => getInitialTab(page.url, wooState, apiKey));
    const [busy, setBusy] = useState(false);
    const [copied, setCopied] = useState('');
    const [langTab, setLangTab] = useState('laravel');
    const [showKey, setShowKey] = useState(false);
    const [rotateConfirm, setRotateConfirm] = useState(false);
    const [testState, setTestState] = useState(() => (Array.isArray(apiOrders) && apiOrders.length > 0 ? 'connected' : 'waiting'));
    const [testErrorCode, setTestErrorCode] = useState(null);
    const [testErrorMessage, setTestErrorMessage] = useState('');
    const [testSuccessMessage, setTestSuccessMessage] = useState('');

    useEffect(() => {
        const qs = String(page.url || '').split('?')[1] || '';
        const qTab = new URLSearchParams(qs).get('tab');
        if (qTab === 'woo' || qTab === 'custom') setTab(qTab);
    }, [page.url]);

    const apiEndpoint = typeof endpoint === 'string' && endpoint.startsWith('http')
        ? endpoint
        : 'https://app.scalenowbd.com/api/external/v1/orders';
    const bizId = businessPublicId || '';
    const displayKey = freshKey || (apiKey?.last4 ? `sn_live_••••••••••••••••${apiKey.last4}` : '');

    const snippets = useMemo(
        () => buildCustomCodeSnippets({
            endpoint: apiEndpoint,
            businessPublicId: bizId,
            secretKey: freshKey || `sn_live_••••••••${apiKey?.last4 || 'key'}`,
        }),
        [apiEndpoint, bizId, freshKey, apiKey?.last4],
    );

    const handoffPack = useMemo(
        () => buildDeveloperHandoffPack({
            shopName: sf?.subdomain || '',
            endpoint: apiEndpoint,
            businessPublicId: bizId,
            secretKey: freshKey || `sn_live_••••••••${apiKey?.last4 || 'key'}`,
        }),
        [sf?.subdomain, apiEndpoint, bizId, freshKey, apiKey?.last4],
    );

    const copyText = async (key, val) => {
        try {
            await navigator.clipboard.writeText(val);
        } catch {
            // ignore clipboard errors in headless environments
        }
        setCopied(key);
        setTimeout(() => setCopied(''), 1800);
    };

    const downloadPluginFile = () => {
        const fileBody = `<?php\n/**\n * Scalenow Bd Order Bridge — Drop-in PHP / Laravel Helper\n * Endpoint: ${apiEndpoint}\n * Business ID: ${bizId}\n */\n\n${snippets.php}\n`;
        try {
            const blob = new Blob([fileBody], { type: 'text/plain;charset=utf-8' });
            const url = URL.createObjectURL(blob);
            const a = document.createElement('a');
            a.href = url;
            a.download = 'scalenow-order-bridge.php';
            document.body.appendChild(a);
            a.click();
            a.remove();
            URL.revokeObjectURL(url);
        } catch {
            // ignore
        }
        setCopied('download');
        setTimeout(() => setCopied(''), 2000);
    };

    const generateKey = () => {
        setRotateConfirm(false);
        setBusy(true);
        router.post('/storefront/connect/key', {}, { onFinish: () => setBusy(false) });
    };

    const runTestWebsite = (simulateKeyError = false) => {
        setTestState('testing');
        setTestErrorCode(null);
        setTestErrorMessage('');
        setTestSuccessMessage('');
        router.post('/storefront/connect/test-order', { simulate_error: simulateKeyError ? 'key_wrong' : null }, {
            preserveScroll: true,
            preserveState: true,
            onSuccess: (pg) => {
                const err = pg?.props?.flash?.error;
                if (err) {
                    setTestState('error');
                    setTestErrorCode('key_wrong');
                    setTestErrorMessage(err);
                } else {
                    setTestState('connected');
                    setTestErrorCode(null);
                    setTestSuccessMessage(pg?.props?.flash?.success || '');
                }
            },
            onError: () => {
                setTestState('error');
                setTestErrorCode('key_wrong');
                setTestErrorMessage(t('The test did not go through. Please try again.'));
            },
        });
    };

    const refreshOrders = () => {
        router.reload({ only: ['apiOrders'], preserveScroll: true });
    };

    const wooHealth = (Array.isArray(healthConnections) ? healthConnections : []).filter(
        (c) => String(c.platform || '').toLowerCase() === 'woo' || String(c.platform || '').toLowerCase() === 'woocommerce',
    );
    const customHealth = (Array.isArray(healthConnections) ? healthConnections : []).filter(
        (c) => String(c.platform || '').toLowerCase() === 'custom' || String(c.platform || '').toLowerCase() === 'api',
    );
    const orders = Array.isArray(apiOrders) ? apiOrders : [];
    const errGuide = testErrorCode ? getStorefrontErrorGuidance(testErrorCode) : null;

    return (
        <AppLayout>
            <Head title={t('Connect Website')} />

            <div className="sf-page">
                <div className="sf-head">
                    <div>
                        <div className="sf-crumb-row">
                            <Link href="/storefront" className="sf-link-btn">
                                <ArrowLeft size={14} strokeWidth={2} aria-hidden="true" />
                                <span>{t('Storefront Overview')}</span>
                            </Link>
                        </div>
                        <h1 className="sf-title">{t('Connect Website')}</h1>
                        <p className="sf-sub">
                            {t('Sync orders and stock automatically from your WordPress / WooCommerce store or your own Laravel / custom website.')}
                        </p>
                    </div>
                </div>

                {/* Two-Tab Platform Switcher (WooCommerce vs My own website) */}
                <div className="sf-connect-tabs" role="tablist" aria-label={t('Website platform')}>
                    <button
                        type="button"
                        role="tab"
                        aria-selected={tab === 'woo'}
                        className={`sf-connect-tab ${tab === 'woo' ? 'active' : ''}`}
                        onClick={() => setTab('woo')}
                    >
                        <Link2 size={16} strokeWidth={1.9} aria-hidden="true" />
                        <span>{t('WooCommerce')}</span>
                        {wooState?.configured && (
                            <span className="sf-badge sf-badge-ok">{t('Connected')}</span>
                        )}
                    </button>
                    <button
                        type="button"
                        role="tab"
                        aria-selected={tab === 'custom'}
                        className={`sf-connect-tab ${tab === 'custom' ? 'active' : ''}`}
                        onClick={() => setTab('custom')}
                    >
                        <Code2 size={16} strokeWidth={1.9} aria-hidden="true" />
                        <span>{t('My own website')}</span>
                        {apiKey?.last4 && (
                            <span className="sf-badge sf-badge-info">••{apiKey.last4}</span>
                        )}
                    </button>
                </div>

                {/* TAB 1: WOOCOMMERCE */}
                {tab === 'woo' && (
                    <div className="sf-connect-body">
                        {wooState?.configured && (
                            <div className="sn-card sf-woo-connected-banner">
                                <div className="sf-woo-connected-left">
                                    <span className="sf-path-ic ok" aria-hidden="true">
                                        <ShieldCheck size={20} strokeWidth={1.9} />
                                    </span>
                                    <div>
                                        <strong>{t('WooCommerce store connected')}</strong>
                                        <div className="sf-muted sf-sm">
                                            {t('Your store keeps selling normally even if points hit zero. Orders and status updates stay synced automatically.')}
                                        </div>
                                    </div>
                                </div>
                                <span className="sf-badge sf-badge-ok">{t('Auto-sync active')}</span>
                            </div>
                        )}

                        {wooHealth.map((c) => (
                            <ConnectionHealthCard key={c.id} connectionId={c.id} topUpUrl={topUpUrl} t={t} />
                        ))}

                        <WooConnectSection t={t} onHistoryImported={refreshOrders} />
                        <WooStatusMapSection t={t} />
                        <ProductMappingSection t={t} />
                    </div>
                )}

                {/* TAB 2: MY OWN WEBSITE (LARAVEL / CUSTOM CODE) */}
                {tab === 'custom' && (
                    <div className="sf-connect-body">
                        {customHealth.map((c) => (
                            <ConnectionHealthCard key={c.id} connectionId={c.id} topUpUrl={topUpUrl} t={t} />
                        ))}

                        {/* Connection Status & Credentials */}
                        <section className="sn-card sf-section-card">
                            <div className="sf-sec-head-between">
                                <div className="sf-sec-head">
                                    <span className={`sf-path-ic ${testState === 'connected' ? 'ok' : 'pri'}`} aria-hidden="true">
                                        <Code2 size={19} strokeWidth={2} />
                                    </span>
                                    <div>
                                        <div className="sf-cell-main">
                                            <h2 className="sf-card-title">{t('Laravel & Custom Website Connection')}</h2>
                                            {testState === 'connected' && <span className="sf-badge sf-badge-ok">{t('Connected')}</span>}
                                            {testState === 'waiting' && <span className="sf-badge sf-badge-warn">{t('Waiting for first order')}</span>}
                                            {testState === 'testing' && <span className="sf-badge sf-badge-info">{t('Testing website...')}</span>}
                                            {testState === 'error' && <span className="sf-badge sf-badge-danger">{t('Key mismatch')}</span>}
                                        </div>
                                        <p className="sf-muted sf-sm" style={{ margin: '2px 0 0' }}>
                                            {t('Download the starter plugin or copy the code snippet below and hand your secret key to your website maker.')}
                                        </p>
                                    </div>
                                </div>
                                <div className="sf-btn-row">
                                    <button type="button" className="sn-btn sn-btn-preview sn-btn-sm" onClick={() => copyText('handoff', handoffPack)}>
                                        {copied === 'handoff' ? <Check size={14} strokeWidth={2.2} aria-hidden="true" /> : <Share2 size={14} strokeWidth={2} aria-hidden="true" />}
                                        <span>{copied === 'handoff' ? t('Copied for developer') : t('Give to your website maker')}</span>
                                    </button>
                                    <button type="button" className="sn-btn sn-btn-secondary sn-btn-sm" onClick={downloadPluginFile}>
                                        <Download size={14} strokeWidth={2} aria-hidden="true" />
                                        <span>{copied === 'download' ? t('Plugin downloaded') : t('Download plugin')}</span>
                                    </button>
                                </div>
                            </div>

                            {freshKey && (
                                <div className="sf-fresh-key" role="status">
                                    <div className="sf-lbl">{t('Your new Secret Key (shown once — copy now)')}</div>
                                    <code dir="ltr">{freshKey}</code>
                                    <div className="sf-btn-row" style={{ marginTop: 8 }}>
                                        <button
                                            type="button"
                                            className="sn-btn sn-btn-primary sn-btn-sm"
                                            onClick={() => copyText('freshKey', freshKey)}
                                        >
                                            {copied === 'freshKey' ? <Check size={14} strokeWidth={2.2} aria-hidden="true" /> : <Copy size={14} strokeWidth={2} aria-hidden="true" />}
                                            <span>{copied === 'freshKey' ? t('Copied') : t('Copy secret key')}</span>
                                        </button>
                                    </div>
                                </div>
                            )}

                            {/* 3-box credentials grid: Endpoint, Secret Key, Business ID */}
                            <div className="sf-api-meta-grid sf-api-meta-3">
                                <div className="sf-api-meta-item">
                                    <span className="sf-lbl">{t('Address to send orders to (POST)')}</span>
                                    <div className="sf-copy-line">
                                        <code dir="ltr">{apiEndpoint}</code>
                                        <button type="button" className="sn-btn sn-btn-ghost sn-btn-xs" onClick={() => copyText('ep', apiEndpoint)}>
                                            {copied === 'ep' ? <Check size={12} strokeWidth={2.2} aria-hidden="true" /> : <Copy size={12} strokeWidth={2} aria-hidden="true" />}
                                            <span>{copied === 'ep' ? t('Copied') : t('Copy')}</span>
                                        </button>
                                    </div>
                                </div>

                                <div className="sf-api-meta-item">
                                    <span className="sf-lbl">{t('Secret key')}</span>
                                    <div className="sf-copy-line">
                                        <code dir="ltr">
                                            {displayKey
                                                ? (showKey && freshKey ? freshKey : displayKey)
                                                : t('No key generated yet')}
                                        </code>
                                        <div className="sf-btn-row" style={{ gap: 4 }}>
                                            {freshKey && (
                                                <button type="button" className="sn-btn sn-btn-ghost sn-btn-xs" onClick={() => setShowKey((v) => !v)} aria-label={t('Toggle visibility')}>
                                                    {showKey ? <EyeOff size={12} strokeWidth={2} aria-hidden="true" /> : <Eye size={12} strokeWidth={2} aria-hidden="true" />}
                                                </button>
                                            )}
                                            {displayKey && (
                                                <button type="button" className="sn-btn sn-btn-ghost sn-btn-xs" onClick={() => copyText('key', freshKey || displayKey)}>
                                                    {copied === 'key' ? <Check size={12} strokeWidth={2.2} aria-hidden="true" /> : <Copy size={12} strokeWidth={2} aria-hidden="true" />}
                                                    <span>{copied === 'key' ? t('Copied') : t('Copy')}</span>
                                                </button>
                                            )}
                                        </div>
                                    </div>
                                </div>

                                <div className="sf-api-meta-item">
                                    <span className="sf-lbl">{t('Business ID')}</span>
                                    <div className="sf-copy-line">
                                        <code dir="ltr">{bizId}</code>
                                        <button type="button" className="sn-btn sn-btn-ghost sn-btn-xs" onClick={() => copyText('biz', bizId)}>
                                            {copied === 'biz' ? <Check size={12} strokeWidth={2.2} aria-hidden="true" /> : <Copy size={12} strokeWidth={2} aria-hidden="true" />}
                                            <span>{copied === 'biz' ? t('Copied') : t('Copy')}</span>
                                        </button>
                                    </div>
                                </div>
                            </div>

                            {/* Ready-to-copy Code Snippets */}
                            <div className="sf-snippet-box">
                                <div className="sf-snippet-head">
                                    <div className="sf-seg" role="tablist" aria-label={t('Code snippet language')}>
                                        {[
                                            { id: 'laravel', label: 'Laravel' },
                                            { id: 'php', label: 'PHP' },
                                            { id: 'node', label: 'Node.js' },
                                        ].map((lang) => (
                                            <button
                                                key={lang.id}
                                                type="button"
                                                role="tab"
                                                aria-selected={langTab === lang.id}
                                                className={langTab === lang.id ? 'active' : ''}
                                                onClick={() => setLangTab(lang.id)}
                                            >
                                                {lang.label}
                                            </button>
                                        ))}
                                    </div>
                                    <button
                                        type="button"
                                        className="sn-btn sn-btn-ghost sn-btn-xs"
                                        onClick={() => copyText('snippet', snippets[langTab])}
                                    >
                                        {copied === 'snippet' ? <Check size={13} strokeWidth={2.2} aria-hidden="true" /> : <Copy size={13} strokeWidth={2} aria-hidden="true" />}
                                        <span>{copied === 'snippet' ? t('Snippet copied') : t('Copy snippet')}</span>
                                    </button>
                                </div>
                                <pre className="sf-code-block" dir="ltr"><code>{snippets[langTab]}</code></pre>
                            </div>

                            {/* Test My Website & Key Actions */}
                            <div className="sf-btn-row">
                                <button
                                    type="button"
                                    className="sn-btn sn-btn-publish"
                                    disabled={testState === 'testing'}
                                    onClick={() => runTestWebsite(false)}
                                >
                                    <Send size={15} strokeWidth={1.9} aria-hidden="true" />
                                    <span>{testState === 'testing' ? t('Testing website...') : t('Test my website')}</span>
                                </button>
                                <button
                                    type="button"
                                    className="sn-btn sn-btn-secondary"
                                    disabled={busy}
                                    onClick={() => (apiKey ? setRotateConfirm(true) : generateKey())}
                                >
                                    <KeyRound size={15} strokeWidth={1.9} aria-hidden="true" />
                                    <span>{apiKey ? t('Make a new key') : t('Generate secret key')}</span>
                                </button>
                            </div>

                            {/* Live Test Feedback Callouts */}
                            {testState === 'waiting' && (
                                <div className="sf-status-callout is-info">
                                    <Clock size={16} strokeWidth={2} aria-hidden="true" />
                                    <span>{t('Waiting for first order. Share the credentials above with your developer, then press "Test my website".')}</span>
                                </div>
                            )}

                            {testState === 'connected' && (
                                <div className="sf-status-callout is-ok" role="status">
                                    <CheckCircle2 size={16} strokeWidth={2} aria-hidden="true" />
                                    <span>
                                        {testSuccessMessage || t('Website connected — orders are flowing into your Scalenow Bd dashboard.')}
                                        {apiKey?.last_used_at ? ` · ${t('Last used')}: ${apiKey.last_used_at}` : ''}
                                    </span>
                                </div>
                            )}

                            {testState === 'error' && errGuide && (
                                <div className="sf-alert sf-alert-danger" role="alert">
                                    <AlertTriangle size={17} strokeWidth={2} aria-hidden="true" />
                                    <div>
                                        <strong>{t(errGuide.title)}</strong>
                                        <div className="sf-sm" style={{ marginTop: 2 }}>{testErrorMessage || t(errGuide.detail)}</div>
                                        <ul className="sf-error-steps">
                                            {errGuide.nextSteps.map((step, i) => (
                                                <li key={i}>{t(step)}</li>
                                            ))}
                                        </ul>
                                    </div>
                                </div>
                            )}
                        </section>

                        <ApiKeySection t={t} />
                        <WebhookSection t={t} />
                        <ProductMappingSection t={t} />
                    </div>
                )}

                {/* Latest orders received from connected website */}
                <section className="sn-card sf-section-card" style={{ marginTop: 16 }}>
                    <div className="sf-sec-head-between">
                        <h2 className="sf-card-title">{t('Latest orders from your website')}</h2>
                        <button type="button" className="sn-btn sn-btn-ghost sn-btn-xs" onClick={refreshOrders}>
                            <RefreshCw size={13} strokeWidth={2} aria-hidden="true" />
                            <span>{t('Refresh')}</span>
                        </button>
                    </div>
                    {orders.length === 0 ? (
                        <div className="sf-empty-inline-sm">
                            {t('No website orders imported yet. Connect your store or send a test order to see them arrive here.')}
                        </div>
                    ) : (
                        <div className="sf-table-wrap">
                            <table className="sf-table">
                                <thead>
                                    <tr>
                                        <th>{t('Invoice')}</th>
                                        <th>{t('Customer')}</th>
                                        <th className="num">{t('Total')}</th>
                                        <th>{t('Status')}</th>
                                        <th>{t('Received')}</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {orders.map((o, idx) => (
                                        <tr key={o.invoice || idx}>
                                            <td><code dir="ltr">{o.invoice}</code></td>
                                            <td>{o.customer}</td>
                                            <td className="num">{tk(o.total)}</td>
                                            <td><span className="sf-badge sf-badge-neutral">{t(o.status)}</span></td>
                                            <td className="sf-muted sf-sm">{o.at}</td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    )}
                </section>
            </div>

            {rotateConfirm && (
                <div className="sf-modal-backdrop" role="presentation" onClick={() => setRotateConfirm(false)}>
                    <div className="sf-dialog" role="dialog" aria-modal="true" aria-label={t('Make a new secret key')} onClick={(e) => e.stopPropagation()}>
                        <div className="sf-dialog-head">
                            <h2>{t('Make a new secret key?')}</h2>
                            <button type="button" className="sn-btn sn-btn-ghost sn-btn-sm" onClick={() => setRotateConfirm(false)} aria-label={t('Close')}>
                                <X size={16} strokeWidth={2} aria-hidden="true" />
                            </button>
                        </div>
                        <div className="sf-dialog-body">
                            <p className="sf-muted" style={{ margin: 0 }}>
                                {t('Your old key will stop working right away. Update your website with the new key immediately after generating it.')}
                            </p>
                        </div>
                        <div className="sf-dialog-foot">
                            <button type="button" className="sn-btn sn-btn-ghost" onClick={() => setRotateConfirm(false)}>{t('Cancel')}</button>
                            <button type="button" className="sn-btn sn-btn-primary" disabled={busy} onClick={generateKey}>{t('Generate new key')}</button>
                        </div>
                    </div>
                </div>
            )}
        </AppLayout>
    );
}
