import { Head, router, usePage } from '@inertiajs/react';
import {
    AlertTriangle,
    ArrowLeft,
    ArrowRight,
    Check,
    CheckCircle2,
    ChevronDown,
    Clock,
    Copy,
    Download,
    ExternalLink,
    Headphones,
    KeyRound,
    Lock,
    PhoneCall,
    RefreshCw,
    Send,
    ShieldCheck,
    Sparkles,
    Terminal,
    WifiOff,
} from 'lucide-react';
import { useMemo, useState } from 'react';
import AppLayout from '@/Layouts/AppLayout';
import { t } from '@/lib/i18n';
import {
    STOREFRONT_CASES,
    buildCustomCodeSnippets,
    buildDeveloperHandoffPack,
    getStorefrontErrorGuidance,
    isFirstTimeSellerLocked,
    validateCustomDomain,
    validateWooStoreUrl,
} from '@/lib/storefrontOnboarding';

function xsrf() {
    const m = document.cookie.match(/(?:^|; )XSRF-TOKEN=([^;]+)/);
    return m ? decodeURIComponent(m[1]) : '';
}

function CaseIllustration({ caseId }) {
    if (caseId === 'builder') {
        return (
            <svg viewBox="0 0 280 118" className="sf-case-svg" aria-hidden="true">
                <rect x="0" y="0" width="280" height="118" rx="10" className="sf-svg-bg" />
                {/* Browser window */}
                <rect x="18" y="14" width="166" height="90" rx="8" className="sf-svg-card" />
                <rect x="18" y="14" width="166" height="18" rx="8" className="sf-svg-pri-soft" />
                <circle cx="29" cy="23" r="2.8" className="sf-svg-pri" />
                <circle cx="38" cy="23" r="2.8" className="sf-svg-muted" />
                <rect x="49" y="19.5" width="96" height="7" rx="3.5" className="sf-svg-card" />
                {/* Hero banner */}
                <rect x="27" y="39" width="148" height="24" rx="5" className="sf-svg-pri" />
                <rect x="35" y="46" width="66" height="4.5" rx="2" fill="#FFFFFF" opacity="0.92" />
                <rect x="35" y="53" width="42" height="3.5" rx="1.75" fill="#FFFFFF" opacity="0.6" />
                <rect x="134" y="46" width="33" height="10" rx="5" fill="#FFFFFF" />
                {/* Product cards */}
                <rect x="27" y="70" width="44" height="26" rx="4" className="sf-svg-surface" />
                <rect x="79" y="70" width="44" height="26" rx="4" className="sf-svg-surface" />
                <rect x="131" y="70" width="44" height="26" rx="4" className="sf-svg-surface" />
                <rect x="32" y="88" width="26" height="3.5" rx="1.75" className="sf-svg-pri" />
                <rect x="84" y="88" width="26" height="3.5" rx="1.75" className="sf-svg-pri" />
                <rect x="136" y="88" width="26" height="3.5" rx="1.75" className="sf-svg-pri" />
                {/* Mobile phone preview */}
                <rect x="198" y="20" width="64" height="84" rx="10" className="sf-svg-card" />
                <rect x="204" y="30" width="52" height="20" rx="4" className="sf-svg-ok-soft" />
                <rect x="210" y="37" width="34" height="4" rx="2" className="sf-svg-ok" />
                <rect x="204" y="56" width="24" height="22" rx="3.5" className="sf-svg-surface" />
                <rect x="232" y="56" width="24" height="22" rx="3.5" className="sf-svg-surface" />
                <rect x="204" y="84" width="52" height="11" rx="5.5" className="sf-svg-pri" />
            </svg>
        );
    }

    if (caseId === 'woo') {
        return (
            <svg viewBox="0 0 280 118" className="sf-case-svg" aria-hidden="true">
                <rect x="0" y="0" width="280" height="118" rx="10" className="sf-svg-bg" />
                {/* Left: WooCommerce Store */}
                <rect x="16" y="22" width="92" height="74" rx="8" className="sf-svg-card" />
                <rect x="26" y="32" width="34" height="12" rx="4" className="sf-svg-pri" />
                <text x="43" y="41" textAnchor="middle" fontSize="8" fontWeight="700" fill="#FFFFFF">WOO</text>
                <rect x="26" y="52" width="72" height="6" rx="3" className="sf-svg-surface" />
                <rect x="26" y="63" width="52" height="6" rx="3" className="sf-svg-surface" />
                <rect x="26" y="76" width="54" height="11" rx="5.5" className="sf-svg-ok-soft" />
                <rect x="33" y="80" width="40" height="3.5" rx="1.75" className="sf-svg-ok" />
                {/* Middle: 1-click sync arrows */}
                <path d="M116 50 H164" className="sf-svg-stroke-pri" strokeWidth="2.4" strokeLinecap="round" strokeDasharray="4 4" />
                <path d="M158 45 L165 50 L158 55" fill="none" className="sf-svg-stroke-pri" strokeWidth="2.2" strokeLinecap="round" strokeLinejoin="round" />
                <path d="M164 68 H116" className="sf-svg-stroke-ok" strokeWidth="2.4" strokeLinecap="round" />
                <path d="M122 63 L115 68 L122 73" fill="none" className="sf-svg-stroke-ok" strokeWidth="2.2" strokeLinecap="round" strokeLinejoin="round" />
                <circle cx="140" cy="59" r="10" className="sf-svg-card" />
                <path d="M135.5 59 L138.8 62.2 L145 55.8" fill="none" className="sf-svg-stroke-ok" strokeWidth="2.2" strokeLinecap="round" strokeLinejoin="round" />
                {/* Right: Scalenow Orders & Stock */}
                <rect x="172" y="22" width="92" height="74" rx="8" className="sf-svg-card" />
                <rect x="182" y="32" width="72" height="12" rx="4" className="sf-svg-pri-soft" />
                <rect x="188" y="36" width="44" height="4" rx="2" className="sf-svg-pri" />
                <rect x="182" y="51" width="72" height="11" rx="4" className="sf-svg-surface" />
                <rect x="182" y="66" width="72" height="11" rx="4" className="sf-svg-surface" />
                <circle cx="189" cy="56.5" r="2.8" className="sf-svg-ok" />
                <circle cx="189" cy="71.5" r="2.8" className="sf-svg-ok" />
                <rect x="196" y="54.5" width="46" height="4" rx="2" className="sf-svg-muted" />
                <rect x="196" y="69.5" width="38" height="4" rx="2" className="sf-svg-muted" />
            </svg>
        );
    }

    if (caseId === 'custom_api') {
        return (
            <svg viewBox="0 0 280 118" className="sf-case-svg" aria-hidden="true">
                <rect x="0" y="0" width="280" height="118" rx="10" className="sf-svg-bg" />
                {/* Code terminal block */}
                <rect x="16" y="18" width="136" height="82" rx="8" fill="#181224" />
                <circle cx="28" cy="29" r="2.6" fill="#F87171" />
                <circle cx="37" cy="29" r="2.6" fill="#FBBF24" />
                <circle cx="46" cy="29" r="2.6" fill="#34D399" />
                <rect x="26" y="42" width="52" height="4.5" rx="2" fill="#C4B5FD" />
                <rect x="83" y="42" width="46" height="4.5" rx="2" fill="#34D399" />
                <rect x="34" y="53" width="84" height="4" rx="2" fill="#94A3B8" />
                <rect x="34" y="63" width="66" height="4" rx="2" fill="#94A3B8" />
                <rect x="34" y="73" width="96" height="4" rx="2" fill="#64748B" />
                <rect x="26" y="84" width="48" height="7" rx="3.5" fill="#7C3AED" />
                {/* Arrow + Secret Key badge */}
                <path d="M158 59 H184" className="sf-svg-stroke-pri" strokeWidth="2.4" strokeLinecap="round" />
                <path d="M178 54 L185 59 L178 64" fill="none" className="sf-svg-stroke-pri" strokeWidth="2.2" strokeLinecap="round" strokeLinejoin="round" />
                {/* Right: Orders endpoint box */}
                <rect x="190" y="22" width="74" height="74" rx="8" className="sf-svg-card" />
                <rect x="200" y="32" width="54" height="12" rx="4" className="sf-svg-ok-soft" />
                <text x="227" y="41" textAnchor="middle" fontSize="7.5" fontWeight="700" className="sf-svg-ok-text">POST /orders</text>
                <rect x="200" y="52" width="54" height="8" rx="3" className="sf-svg-surface" />
                <rect x="200" y="65" width="54" height="8" rx="3" className="sf-svg-surface" />
                <rect x="200" y="78" width="38" height="8" rx="4" className="sf-svg-pri-soft" />
            </svg>
        );
    }

    // Case 4: Custom domain + DNS + SSL
    return (
        <svg viewBox="0 0 280 118" className="sf-case-svg" aria-hidden="true">
            <rect x="0" y="0" width="280" height="118" rx="10" className="sf-svg-bg" />
            {/* Top domain bar */}
            <rect x="22" y="16" width="236" height="24" rx="12" className="sf-svg-card" />
            <circle cx="38" cy="28" r="6" className="sf-svg-ok-soft" />
            <path d="M35.5 28 L37.3 29.8 L40.8 26.2" fill="none" className="sf-svg-stroke-ok" strokeWidth="1.8" strokeLinecap="round" strokeLinejoin="round" />
            <text x="52" y="31" fontSize="9.5" fontWeight="700" className="sf-svg-text">https://yourbrand.com.bd</text>
            <rect x="206" y="22" width="42" height="12" rx="6" className="sf-svg-ok-soft" />
            <text x="227" y="30.5" textAnchor="middle" fontSize="7.5" fontWeight="700" className="sf-svg-ok-text">SSL ON</text>
            {/* DNS Record cards */}
            <rect x="22" y="52" width="108" height="50" rx="8" className="sf-svg-card" />
            <rect x="32" y="61" width="32" height="11" rx="4" className="sf-svg-pri-soft" />
            <text x="48" y="69" textAnchor="middle" fontSize="7.5" fontWeight="700" className="sf-svg-pri-text">TXT</text>
            <rect x="32" y="78" width="84" height="5" rx="2.5" className="sf-svg-surface" />
            <rect x="32" y="88" width="62" height="5" rx="2.5" className="sf-svg-surface" />

            <rect x="150" y="52" width="108" height="50" rx="8" className="sf-svg-card" />
            <rect x="160" y="61" width="46" height="11" rx="4" className="sf-svg-info-soft" />
            <text x="183" y="69" textAnchor="middle" fontSize="7.5" fontWeight="700" className="sf-svg-info-text">CNAME</text>
            <rect x="160" y="78" width="84" height="5" rx="2.5" className="sf-svg-surface" />
            <rect x="160" y="88" width="68" height="5" rx="2.5" className="sf-svg-surface" />

            <path d="M134 77 H146" className="sf-svg-stroke-pri" strokeWidth="2.2" strokeLinecap="round" />
        </svg>
    );
}

function ErrorGuidanceBox({ code, customMessage, onRetry, retryLabel }) {
    const guide = getStorefrontErrorGuidance(code);
    return (
        <div className="sf-alert sf-alert-danger sf-error-box" role="alert">
            <AlertTriangle size={18} strokeWidth={2} aria-hidden="true" style={{ flexShrink: 0, marginTop: 2 }} />
            <div style={{ flex: 1 }}>
                <strong>{t(guide.title)}</strong>
                <div className="sf-sm" style={{ marginTop: 3 }}>
                    {customMessage || t(guide.detail)}
                </div>
                <ul className="sf-error-steps">
                    {guide.nextSteps.map((step, i) => (
                        <li key={i}>{t(step)}</li>
                    ))}
                </ul>
                {onRetry && (
                    <div style={{ marginTop: 8 }}>
                        <button type="button" className="sn-btn sn-btn-secondary sn-btn-xs" onClick={onRetry}>
                            <RefreshCw size={12} strokeWidth={2} aria-hidden="true" />
                            <span>{retryLabel || t('Try again')}</span>
                        </button>
                    </div>
                )}
            </div>
        </div>
    );
}

export default function Setup({
    shopName = '',
    callCenter = null,
    sf = {},
    apiEndpoint = '',
    businessPublicId = '',
    defaultDomainTarget = '',
    domains = [],
}) {
    const pageProps = usePage().props || {};
    const isLocked = isFirstTimeSellerLocked({
        shellContext: pageProps.shellContext || 'shop',
        storeSetup: pageProps.storeSetup,
        sfMenu: pageProps.sfMenu,
    });

    const [activeCase, setActiveCase] = useState(null); // null | 'builder' | 'woo' | 'custom_api' | 'domain'
    const [copiedKey, setCopiedKey] = useState('');
    const [ccBusy, setCcBusy] = useState(false);

    // Case 1: WooCommerce guided state
    const [wooUrl, setWooUrl] = useState('');
    const [wooStep, setWooStep] = useState('url'); // 'url' | 'checking' | 'approve' | 'history' | 'connected'
    const [wooError, setWooError] = useState(null); // { code, message }
    const [wooDays, setWooDays] = useState(7);
    const [wooManualOpen, setWooManualOpen] = useState(false);
    const [wooCk, setWooCk] = useState('');
    const [wooCs, setWooCs] = useState('');

    // Case 2: Laravel / Custom Website guided state
    const [snippetTab, setSnippetTab] = useState('laravel');
    const [secretKey, setSecretKey] = useState('');
    const [apiTestStatus, setApiTestStatus] = useState('waiting'); // 'waiting' | 'testing' | 'connected' | 'key_wrong'
    const [apiTestMessage, setApiTestMessage] = useState('');

    // Case 4: Custom Domain guided state
    const [domainInput, setDomainInput] = useState(sf.customDomain || '');
    const [domainInfo, setDomainInfo] = useState(null);
    const [domainError, setDomainError] = useState(null);
    const [dnsStage, setDnsStage] = useState('input'); // 'input' | 'records' | 'checking' | 'not_ready' | 'verified' | 'ssl' | 'live'
    const [dnsCheckAttempts, setDnsCheckAttempts] = useState(0);

    const origin = typeof window !== 'undefined' ? window.location.origin : 'https://app.scalenowbd.com';
    const resolvedEndpoint = apiEndpoint || `${origin}/api/external/v1/orders`;
    const resolvedShop = shopName || pageProps.business?.name || '';
    const domainRow = (Array.isArray(domains) ? domains : []).find(
        (d) => domainInfo && String(d.domain || '').replace(/^www\./, '') === String(domainInfo.domain || '').replace(/^www\./, ''),
    ) || null;
    const txtToken = domainRow?.txtValue || sf.domainTxtToken || '';

    const snippets = useMemo(
        () => buildCustomCodeSnippets({ endpoint: resolvedEndpoint, businessPublicId, secretKey }),
        [resolvedEndpoint, businessPublicId, secretKey]
    );

    const copyText = async (key, text) => {
        try {
            await navigator.clipboard.writeText(text);
        } catch {
            // ignore clipboard errors in restricted frames
        }
        setCopiedKey(key);
        setTimeout(() => setCopiedKey((prev) => (prev === key ? '' : prev)), 1800);
    };

    const completeAndUnlock = (caseId, fallbackRoute = '/storefront') => {
        if (typeof window !== 'undefined' && typeof window.__PREVIEW_COMPLETE_SETUP__ === 'function') {
            window.__PREVIEW_COMPLETE_SETUP__(caseId, fallbackRoute);
            return;
        }
        router.visit(fallbackRoute);
    };

    // Case 1: Start WooCommerce OAuth (real backend route preserved)
    const startWooConnect = async (e) => {
        e.preventDefault();
        setWooError(null);
        const check = validateWooStoreUrl(wooUrl);
        if (!check.ok) {
            setWooError({ code: check.code, message: check.message });
            return;
        }
        setWooStep('checking');
        try {
            const res = await fetch('/storefront/integrations/woo/auth-start', {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                    'X-XSRF-TOKEN': xsrf(),
                },
                body: JSON.stringify({ site_url: check.normalized }),
            });
            const json = await res.json().catch(() => ({}));
            if (!res.ok) {
                setWooStep('url');
                setWooError({
                    code: 'site_down',
                    message: json.message ? t(json.message) : t('Your website did not respond.'),
                });
                return;
            }
            if (json.redirect && !json.preview_mode && !String(json.redirect).includes('preview_woo_approve')) {
                window.location.href = json.redirect;
                return;
            }
            setWooUrl(check.normalized);
            setWooStep('approve');
        } catch {
            setWooStep('url');
            setWooError({ code: 'site_down', message: t('We could not reach that website. Check the address and try again.') });
        }
    };

    const submitManualWoo = async (e) => {
        e.preventDefault();
        setWooError(null);
        const check = validateWooStoreUrl(wooUrl);
        if (!check.ok) {
            setWooError({ code: check.code, message: check.message });
            return;
        }
        if (!wooCk.trim() || !wooCs.trim()) {
            setWooError({ code: 'key_wrong', message: t('Enter both Consumer Key and Consumer Secret.') });
            return;
        }
        setWooStep('checking');
        try {
            const res = await fetch('/storefront/integrations/woo', {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                    'X-XSRF-TOKEN': xsrf(),
                },
                body: JSON.stringify({
                    site_url: check.normalized,
                    consumer_key: wooCk.trim(),
                    consumer_secret: wooCs.trim(),
                }),
            });
            if (!res.ok) {
                setWooStep('url');
                setWooError({ code: 'key_wrong', message: t('WooCommerce rejected those keys. Check Read/Write permission.') });
                return;
            }
            setWooStep('history');
        } catch {
            setWooStep('url');
            setWooError({ code: 'site_down', message: t('Could not connect right now.') });
        }
    };

    const finishWooHistory = async () => {
        if (wooDays > 0) {
            fetch('/storefront/integrations/woo/import-history', {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                    'X-XSRF-TOKEN': xsrf(),
                },
                body: JSON.stringify({ days: wooDays }),
            }).catch(() => {});
        }
        setWooStep('connected');
    };

    // Case 2: Plugin download + Rotate key + Test website
    const downloadPluginFile = () => {
        const content = `<?php\n/**\n * Plugin Name: Scalenow Bd Order Bridge\n * Description: Sends orders from your custom PHP/Laravel site to Scalenow Bd.\n */\n\nfunction scalenow_send_order(array $order): array {\n    $ch = curl_init('${resolvedEndpoint}');\n    curl_setopt_array($ch, [\n        CURLOPT_POST => true,\n        CURLOPT_RETURNTRANSFER => true,\n        CURLOPT_HTTPHEADER => [\n            'Authorization: Bearer ${secretKey}',\n            'X-Business-Id: ${businessPublicId}',\n            'Content-Type: application/json',\n        ],\n        CURLOPT_POSTFIELDS => json_encode($order),\n    ]);\n    $body = curl_exec($ch);\n    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);\n    curl_close($ch);\n    return ['status' => $code, 'body' => $body];\n}\n`;
        const blob = new Blob([content], { type: 'text/plain;charset=utf-8' });
        const url = URL.createObjectURL(blob);
        const a = document.createElement('a');
        a.href = url;
        a.download = 'scalenow-order-bridge.php';
        document.body.appendChild(a);
        a.click();
        a.remove();
        URL.revokeObjectURL(url);
    };

    const rotateCustomKey = () => {
        router.post('/storefront/connect/key', {}, {
            preserveScroll: true,
            onSuccess: (page) => {
                if (page?.props?.freshKey) setSecretKey(String(page.props.freshKey));
            },
        });
        setApiTestStatus('waiting');
        setApiTestMessage('');
    };

    const runApiConnectionTest = (simulateError = false) => {
        setApiTestStatus('testing');
        setApiTestMessage('');
        router.post('/storefront/connect/test-order', { simulate_error: simulateError ? 'key_wrong' : null }, {
            preserveScroll: true,
            preserveState: true,
            onSuccess: (pg) => {
                const err = pg?.props?.flash?.error;
                if (err) {
                    setApiTestStatus('key_wrong');
                    setApiTestMessage(err);
                } else {
                    setApiTestStatus('connected');
                    setApiTestMessage(pg?.props?.flash?.success || t('Test order received. Your connection key works.'));
                }
            },
            onError: () => {
                setApiTestStatus('key_wrong');
                setApiTestMessage(t('The test did not go through. Please try again.'));
            },
        });
    };

    // Case 4: Custom Domain validation & DNS steps
    const startDomainGuide = (e) => {
        e.preventDefault();
        setDomainError(null);
        const check = validateCustomDomain(domainInput);
        if (!check.ok) {
            setDomainError({ code: check.code, message: check.message });
            return;
        }
        router.post('/storefront/domains', { domain: check.domain }, {
            preserveScroll: true,
            preserveState: true,
            onSuccess: (pg) => {
                const err = pg?.props?.flash?.error;
                if (err) {
                    setDomainError({ code: 'dns_not_ready', message: err });
                    return;
                }
                setDomainInfo(check);
                setDnsStage('records');
                setDnsCheckAttempts(0);
            },
            onError: (errors) => setDomainError({ code: 'dns_not_ready', message: Object.values(errors || {})[0] || t('That domain could not be saved.') }),
        });
    };

    const checkDnsRecords = (forceError = false) => {
        if (forceError) {
            // Explicitly labelled preview button only.
            setDnsStage('not_ready');
            return;
        }
        if (!domainRow) {
            setDnsStage('not_ready');
            return;
        }
        if (domainRow.status === 'active') {
            setDnsStage('live');
            return;
        }
        setDnsStage('checking');
        setDnsCheckAttempts(dnsCheckAttempts + 1);
        router.post(`/storefront/domains/${domainRow.id}/verify`, {}, {
            preserveScroll: true,
            preserveState: true,
            onSuccess: (pg) => {
                const err = pg?.props?.flash?.error;
                const row = (pg?.props?.domains || []).find((d) => d.id === domainRow.id);
                if (err) setDnsStage('not_ready');
                else setDnsStage(row?.status === 'active' ? 'live' : 'verified');
            },
            onError: () => setDnsStage('not_ready'),
        });
    };

    const selectedCaseObj = STOREFRONT_CASES.find((c) => c.id === activeCase) || null;

    return (
        <AppLayout>
            <Head title={t('Create Storefront')} />

            <div className="sf-page sf-setup-wrap">
                {isLocked && (
                    <div className="sf-locked-welcome" role="status">
                        <div className="sf-locked-welcome-ic" aria-hidden="true">
                            <Lock size={18} strokeWidth={2} />
                        </div>
                        <div className="sf-locked-welcome-copy">
                            <strong>{t('Step 1: Set up your online store to unlock your full dashboard')}</strong>
                            <p>
                                {t('Once your storefront is created or your existing website is connected, Orders, POS, Inventory, Courier, and Reports will unlock automatically.')}
                            </p>
                        </div>
                    </div>
                )}

                <div className="sf-head">
                    <div>
                        <h1 className="sf-title">
                            {activeCase ? t(selectedCaseObj?.title || 'Create Storefront') : t('How do you want to sell online?')}
                        </h1>
                        <p className="sf-sub">
                            {activeCase
                                ? t('Follow the simple steps below. You can go back and pick another option anytime.')
                                : shopName
                                    ? t('Pick the option that fits :shop today. Same inventory, zero extra setup, and you can add another channel later.', { shop: shopName })
                                    : t('Pick the option that matches your business right now. Simple, fast, and no coding required.')}
                        </p>
                    </div>
                    {activeCase && (
                        <div className="sf-head-actions">
                            <button
                                type="button"
                                className="sn-btn sn-btn-secondary"
                                onClick={() => {
                                    setActiveCase(null);
                                    setWooError(null);
                                    setDomainError(null);
                                }}
                            >
                                <ArrowLeft size={15} strokeWidth={2} aria-hidden="true" />
                                <span>{t('Change option')}</span>
                            </button>
                        </div>
                    )}
                </div>

                {/* 4 Picture-like Case Cards */}
                {!activeCase && (
                    <div className="sf-case-grid">
                        {STOREFRONT_CASES.map((item) => (
                            <article
                                key={item.id}
                                className={`sn-card sf-case-card ${item.recommended ? 'is-featured' : ''}`}
                            >
                                <div className="sf-case-visual">
                                    <CaseIllustration caseId={item.id} />
                                </div>
                                <div className="sf-case-body">
                                    <div className="sf-case-meta">
                                        <span className={`sf-badge ${item.recommended ? 'sf-badge-pri' : item.id === 'woo' ? 'sf-badge-ok' : item.id === 'domain' ? 'sf-badge-info' : 'sf-badge-neutral'}`}>
                                            {t(item.badge)}
                                        </span>
                                        <span className="sf-case-time">
                                            <Clock size={12} strokeWidth={2} aria-hidden="true" />
                                            <span>{t(item.duration)}</span>
                                        </span>
                                    </div>
                                    <h2 className="sf-case-title">{t(item.title)}</h2>
                                    <p className="sf-case-who">{t(item.whoFor)}</p>
                                    <p className="sf-case-desc">{t(item.summary)}</p>
                                    <button
                                        type="button"
                                        className={`sn-btn ${item.recommended ? 'sn-btn-primary' : 'sn-btn-secondary'} sf-path-cta`}
                                        onClick={() => setActiveCase(item.id)}
                                    >
                                        <span>
                                            {item.id === 'builder' && t('Build my free store')}
                                            {item.id === 'woo' && t('Connect WooCommerce')}
                                            {item.id === 'custom_api' && t('Connect custom website')}
                                            {item.id === 'domain' && t('Use my domain')}
                                        </span>
                                        <ArrowRight size={15} strokeWidth={2} aria-hidden="true" />
                                    </button>
                                </div>
                            </article>
                        ))}
                    </div>
                )}

                {/* CASE 3: No Website — Storefront Builder (Main Focus) */}
                {activeCase === 'builder' && (
                    <section className="sn-card sf-wizard-panel">
                        <div className="sf-wizard-split">
                            <div>
                                <span className="sf-badge sf-badge-pri">{t('No website needed · Free subdomain')}</span>
                                <h2 className="sf-card-title" style={{ marginTop: 10 }}>
                                    {t('Launch your online store with our visual Builder')}
                                </h2>
                                <p className="sf-muted" style={{ marginTop: 6 }}>
                                    {t('Design your shop step by step with live mobile & desktop preview, built-in AI helper at every step, and automatic Cash on Delivery checkout — zero coding, zero OTP.')}
                                </p>
                                <ol className="sf-step-checklist">
                                    <li>
                                        <strong>{t('1. Pick your look & colors')}</strong>
                                        <span>{t('Choose a Bangladeshi storefront theme, brand color, Bangla font, and homepage sections.')}</span>
                                    </li>
                                    <li>
                                        <strong>{t('2. Save draft anytime')}</strong>
                                        <span>{t('Need a break? Save your draft in one click and come back later without losing progress.')}</span>
                                    </li>
                                    <li>
                                        <strong>{t('3. Publish & share on WhatsApp')}</strong>
                                        <span>{t('Your shop goes live instantly at yourshop.scalenowbd.com, ready for Facebook & Instagram buyers.')}</span>
                                    </li>
                                </ol>
                                <div className="sf-btn-row" style={{ marginTop: 18 }}>
                                    <button
                                        type="button"
                                        className="sn-btn sn-btn-primary"
                                        onClick={() => router.visit('/storefront/wizard')}
                                    >
                                        <Sparkles size={15} strokeWidth={2} aria-hidden="true" />
                                        <span>{t('Open Storefront Builder')}</span>
                                        <ArrowRight size={15} strokeWidth={2} aria-hidden="true" />
                                    </button>
                                    <button
                                        type="button"
                                        className="sn-btn sn-btn-ghost"
                                        onClick={() => setActiveCase(null)}
                                    >
                                        {t('Back')}
                                    </button>
                                </div>
                            </div>
                            <div className="sf-wizard-preview-box">
                                <CaseIllustration caseId="builder" />
                                <div className="sf-preview-url-pill" dir="ltr">
                                    https://{(sf.subdomain || 'yourshop')}.scalenowbd.com
                                </div>
                                <p className="sf-muted sf-sm" style={{ margin: 0, textAlign: 'center' }}>
                                    {t('Same inventory as POS and Manual Orders — never double stock.')}
                                </p>
                            </div>
                        </div>
                    </section>
                )}

                {/* CASE 1: WordPress / WooCommerce Guided Flow */}
                {activeCase === 'woo' && (
                    <section className="sn-card sf-wizard-panel">
                        <div className="sf-mini-steps" aria-label={t('Connection steps')}>
                            {[
                                { id: 'url', label: t('Store link') },
                                { id: 'approve', label: t('Approve on site') },
                                { id: 'history', label: t('Old orders') },
                                { id: 'connected', label: t('Connected') },
                            ].map((st, idx) => {
                                const order = { url: 0, checking: 0, approve: 1, history: 2, connected: 3 };
                                const currentIdx = order[wooStep] ?? 0;
                                const stateCls = idx < currentIdx ? 'done' : idx === currentIdx ? 'active' : '';
                                return (
                                    <div key={st.id} className={`sf-mini-step ${stateCls}`}>
                                        <span className="sf-mini-step-num">{idx < currentIdx ? <Check size={12} strokeWidth={2.5} /> : idx + 1}</span>
                                        <span>{st.label}</span>
                                    </div>
                                );
                            })}
                        </div>

                        {(wooStep === 'url' || wooStep === 'checking') && (
                            <form onSubmit={startWooConnect} className="sf-form-stack" style={{ marginTop: 18 }}>
                                <div className="sf-field">
                                    <label className="sf-lbl" htmlFor="setup-woo-url">
                                        {t('Your WordPress / WooCommerce store address')}
                                    </label>
                                    <div className="sf-input-cta-row">
                                        <input
                                            id="setup-woo-url"
                                            className="sn-input"
                                            type="text"
                                            placeholder="https://yourstore.com"
                                            value={wooUrl}
                                            onChange={(e) => {
                                                setWooUrl(e.target.value);
                                                if (wooError) setWooError(null);
                                            }}
                                            disabled={wooStep === 'checking'}
                                            autoFocus
                                            dir="ltr"
                                        />
                                        <button
                                            type="submit"
                                            className="sn-btn sn-btn-primary"
                                            disabled={wooStep === 'checking'}
                                        >
                                            {wooStep === 'checking' ? t('Checking website...') : t('Continue to Approve')}
                                        </button>
                                    </div>
                                    <p className="sf-hint">
                                        {t('We will open your WordPress admin so you can press Approve once. Your own website never stops taking orders — even if your Scalenow Bd points reach zero.')}
                                    </p>
                                </div>

                                {wooError && (
                                    <ErrorGuidanceBox
                                        code={wooError.code}
                                        customMessage={wooError.message}
                                        onRetry={() => setWooError(null)}
                                        retryLabel={t('Fix address')}
                                    />
                                )}

                                <div className="sf-disclosure">
                                    <button
                                        type="button"
                                        className="sf-disclosure-trigger"
                                        onClick={() => setWooManualOpen((v) => !v)}
                                        aria-expanded={wooManualOpen}
                                    >
                                        <span>{t('Automatic approval blocked? Enter WooCommerce keys manually')}</span>
                                        <ChevronDown size={15} className={`sf-chev ${wooManualOpen ? 'open' : ''}`} aria-hidden="true" />
                                    </button>
                                    {wooManualOpen && (
                                        <div className="sf-disclosure-body">
                                            <p className="sf-muted sf-sm" style={{ margin: '0 0 10px' }}>
                                                {t('In WordPress Admin, open WooCommerce → Settings → Advanced → REST API → Add key (Read/Write).')}
                                            </p>
                                            <div className="sf-form-grid-2">
                                                <div className="sf-field">
                                                    <label className="sf-lbl" htmlFor="setup-woo-ck">{t('Consumer Key')}</label>
                                                    <input
                                                        id="setup-woo-ck"
                                                        className="sn-input"
                                                        type="text"
                                                        placeholder="ck_..."
                                                        value={wooCk}
                                                        onChange={(e) => setWooCk(e.target.value)}
                                                        dir="ltr"
                                                    />
                                                </div>
                                                <div className="sf-field">
                                                    <label className="sf-lbl" htmlFor="setup-woo-cs">{t('Consumer Secret')}</label>
                                                    <input
                                                        id="setup-woo-cs"
                                                        className="sn-input"
                                                        type="password"
                                                        placeholder="cs_..."
                                                        value={wooCs}
                                                        onChange={(e) => setWooCs(e.target.value)}
                                                        dir="ltr"
                                                    />
                                                </div>
                                            </div>
                                            <div className="sf-btn-row" style={{ marginTop: 10 }}>
                                                <button type="button" className="sn-btn sn-btn-primary sn-btn-sm" onClick={submitManualWoo}>
                                                    {t('Save keys & connect')}
                                                </button>
                                            </div>
                                        </div>
                                    )}
                                </div>

                                <div className="sf-woo-alt">
                                    <span>{t('Using Laravel or a custom-coded website instead?')}</span>
                                    <button type="button" className="sf-link-btn" onClick={() => setActiveCase('custom_api')}>
                                        {t('Switch to Laravel / Custom Website')}
                                    </button>
                                </div>
                            </form>
                        )}

                        {wooStep === 'approve' && (
                            <div className="sf-wizard-step-body">
                                <div className="sf-status-callout is-info">
                                    <ExternalLink size={18} strokeWidth={2} aria-hidden="true" />
                                    <div>
                                        <strong>{t('Approve access on your WordPress site')}</strong>
                                        <p style={{ margin: '4px 0 0' }}>
                                            {t('We reached :url. Log in to your WordPress admin and press the purple Approve button to link orders and stock.', { url: wooUrl })}
                                        </p>
                                    </div>
                                </div>
                                <div className="sf-btn-row" style={{ marginTop: 16 }}>
                                    <button
                                        type="button"
                                        className="sn-btn sn-btn-primary"
                                        onClick={() => setWooStep('history')}
                                    >
                                        <CheckCircle2 size={15} strokeWidth={2} aria-hidden="true" />
                                        <span>{t('I pressed Approve — continue')}</span>
                                    </button>
                                    <button
                                        type="button"
                                        className="sn-btn sn-btn-ghost"
                                        onClick={() => {
                                            setWooStep('url');
                                            setWooError({ code: 'site_down', message: t('WordPress did not complete the approval callback.') });
                                        }}
                                    >
                                        <WifiOff size={14} strokeWidth={2} aria-hidden="true" />
                                        <span>{t('Site did not respond?')}</span>
                                    </button>
                                </div>
                            </div>
                        )}

                        {wooStep === 'history' && (
                            <div className="sf-wizard-step-body">
                                <h3 className="sf-sub-title">{t('Do you want to bring in recent WooCommerce orders?')}</h3>
                                <p className="sf-muted sf-sm" style={{ marginTop: 4 }}>
                                    {t('New orders will flow in automatically from right now. Pick how many past days to import once.')}
                                </p>
                                <div className="sf-history-choices" style={{ marginTop: 14 }}>
                                    {[
                                        { days: 7, label: t('Last 7 days'), note: t('Recommended'), rec: true },
                                        { days: 1, label: t('Last 24 hours'), note: t('Today only') },
                                        { days: 30, label: t('Last 30 days'), note: t('Full month') },
                                        { days: 0, label: t('Only new orders from now'), note: t('Skip past orders') },
                                    ].map((opt) => (
                                        <button
                                            key={opt.days}
                                            type="button"
                                            className={`sf-choice-row ${wooDays === opt.days ? 'is-recommended' : ''}`}
                                            onClick={() => setWooDays(opt.days)}
                                        >
                                            <span>{opt.label}</span>
                                            <span className={`sf-badge ${opt.rec ? 'sf-badge-pri' : 'sf-badge-neutral'}`}>{opt.note}</span>
                                        </button>
                                    ))}
                                </div>
                                <div className="sf-btn-row" style={{ marginTop: 16 }}>
                                    <button type="button" className="sn-btn sn-btn-primary" onClick={finishWooHistory}>
                                        {t('Confirm & finish connection')}
                                    </button>
                                </div>
                            </div>
                        )}

                        {wooStep === 'connected' && (
                            <div className="sf-wizard-step-body">
                                <div className="sf-status-callout is-ok">
                                    <CheckCircle2 size={20} strokeWidth={2.2} aria-hidden="true" />
                                    <div>
                                        <strong>{t('Your WooCommerce store is connected!')}</strong>
                                        <p style={{ margin: '4px 0 0' }}>
                                            {t('Orders from :url now sync into Scalenow Bd automatically. You can map statuses or disconnect anytime.', { url: wooUrl })}
                                        </p>
                                    </div>
                                </div>
                                <div className="sf-btn-row" style={{ marginTop: 16 }}>
                                    <button
                                        type="button"
                                        className="sn-btn sn-btn-primary"
                                        onClick={() => completeAndUnlock('woo', '/storefront/connect?tab=woo')}
                                    >
                                        <span>{isLocked ? t('Unlock my full dashboard') : t('Open WooCommerce panel')}</span>
                                        <ArrowRight size={15} strokeWidth={2} aria-hidden="true" />
                                    </button>
                                </div>
                            </div>
                        )}
                    </section>
                )}

                {/* CASE 2: Laravel / Custom Website Guided Flow */}
                {activeCase === 'custom_api' && (
                    <section className="sn-card sf-wizard-panel">
                        <div className="sf-mini-steps" aria-label={t('Custom website steps')}>
                            {[
                                { label: t('Plugin or code'), done: true },
                                { label: t('Copy secret key'), done: true },
                                { label: t('Test website'), done: apiTestStatus === 'connected', active: apiTestStatus !== 'connected' },
                                { label: t('Connected'), done: apiTestStatus === 'connected', active: apiTestStatus === 'connected' },
                            ].map((st, idx) => (
                                <div key={st.label} className={`sf-mini-step ${st.done ? 'done' : st.active ? 'active' : ''}`}>
                                    <span className="sf-mini-step-num">{st.done ? <Check size={12} strokeWidth={2.5} /> : idx + 1}</span>
                                    <span>{st.label}</span>
                                </div>
                            ))}
                        </div>

                        <div className="sf-api-meta-3" style={{ marginTop: 16 }}>
                            <div className="sf-conn-metric">
                                <span className="sf-muted sf-xs">{t('Orders POST endpoint')}</span>
                                <div className="sf-copy-inline">
                                    <code className="sf-code-inline" dir="ltr">{resolvedEndpoint}</code>
                                    <button
                                        type="button"
                                        className="sn-btn sn-btn-ghost sn-btn-xs"
                                        onClick={() => copyText('ep', resolvedEndpoint)}
                                    >
                                        {copiedKey === 'ep' ? <Check size={13} /> : <Copy size={13} />}
                                    </button>
                                </div>
                            </div>
                            <div className="sf-conn-metric">
                                <span className="sf-muted sf-xs">{t('Secret key')}</span>
                                <div className="sf-copy-inline">
                                    <code className="sf-code-inline" dir="ltr">{secretKey.slice(0, 14)}••••{secretKey.slice(-4)}</code>
                                    <button
                                        type="button"
                                        className="sn-btn sn-btn-ghost sn-btn-xs"
                                        onClick={() => copyText('key', secretKey)}
                                    >
                                        {copiedKey === 'key' ? <Check size={13} /> : <Copy size={13} />}
                                    </button>
                                    <button
                                        type="button"
                                        className="sn-btn sn-btn-ghost sn-btn-xs"
                                        onClick={rotateCustomKey}
                                        title={t('Make new key')}
                                    >
                                        <KeyRound size={13} />
                                    </button>
                                </div>
                            </div>
                            <div className="sf-conn-metric">
                                <span className="sf-muted sf-xs">{t('Business ID')}</span>
                                <div className="sf-copy-inline">
                                    <code className="sf-code-inline" dir="ltr">{businessPublicId}</code>
                                    <button
                                        type="button"
                                        className="sn-btn sn-btn-ghost sn-btn-xs"
                                        onClick={() => copyText('biz', businessPublicId)}
                                    >
                                        {copiedKey === 'biz' ? <Check size={13} /> : <Copy size={13} />}
                                    </button>
                                </div>
                            </div>
                        </div>

                        {/* Quick actions: Download plugin OR Give to website maker */}
                        <div className="sf-btn-row" style={{ marginTop: 14 }}>
                            <button type="button" className="sn-btn sn-btn-secondary sn-btn-sm" onClick={downloadPluginFile}>
                                <Download size={14} strokeWidth={2} aria-hidden="true" />
                                <span>{t('Download PHP / Laravel bridge file')}</span>
                            </button>
                            <button
                                type="button"
                                className="sn-btn sn-btn-secondary sn-btn-sm"
                                onClick={() => copyText('handoff', buildDeveloperHandoffPack({
                                    shopName: resolvedShop,
                                    endpoint: resolvedEndpoint,
                                    businessPublicId,
                                    secretKey,
                                }))}
                            >
                                {copiedKey === 'handoff' ? <Check size={14} strokeWidth={2.2} /> : <Send size={14} strokeWidth={2} />}
                                <span>{copiedKey === 'handoff' ? t('Handoff message copied!') : t('Give to your website maker')}</span>
                            </button>
                        </div>

                        {/* Code snippets */}
                        <div className="sf-snippet-box" style={{ marginTop: 16 }}>
                            <div className="sf-snippet-head">
                                <div className="sf-tab-bar sf-tab-bar-sm" role="tablist">
                                    {[
                                        { id: 'laravel', label: 'Laravel' },
                                        { id: 'php', label: 'PHP' },
                                        { id: 'node', label: 'Node.js' },
                                    ].map((tab) => (
                                        <button
                                            key={tab.id}
                                            type="button"
                                            role="tab"
                                            aria-selected={snippetTab === tab.id}
                                            className={`sf-tab ${snippetTab === tab.id ? 'active' : ''}`}
                                            onClick={() => setSnippetTab(tab.id)}
                                        >
                                            <Terminal size={13} aria-hidden="true" />
                                            <span>{tab.label}</span>
                                        </button>
                                    ))}
                                </div>
                                <button
                                    type="button"
                                    className="sn-btn sn-btn-ghost sn-btn-xs"
                                    onClick={() => copyText('snippet', snippets[snippetTab])}
                                >
                                    {copiedKey === 'snippet' ? <Check size={13} /> : <Copy size={13} />}
                                    <span>{copiedKey === 'snippet' ? t('Copied') : t('Copy snippet')}</span>
                                </button>
                            </div>
                            <pre className="sf-code-block" dir="ltr"><code>{snippets[snippetTab]}</code></pre>
                        </div>

                        {/* Test connection bar */}
                        <div className="sf-subblock" style={{ marginTop: 16 }}>
                            <div className="sf-sec-head-between">
                                <div>
                                    <h3 className="sf-sub-title">{t('Verify your website connection')}</h3>
                                    <p className="sf-muted sf-sm" style={{ margin: '2px 0 0' }}>
                                        {apiTestStatus === 'waiting' && t('Waiting for first test order. Once your developer pastes the snippet, press Test my website.')}
                                        {apiTestStatus === 'testing' && t('Sending test ping to verify your key and endpoint...')}
                                        {apiTestStatus === 'connected' && apiTestMessage}
                                        {apiTestStatus === 'key_wrong' && apiTestMessage}
                                    </p>
                                </div>
                                <div className="sf-btn-row">
                                    <button
                                        type="button"
                                        className="sn-btn sn-btn-primary sn-btn-sm"
                                        disabled={apiTestStatus === 'testing'}
                                        onClick={() => runApiConnectionTest(false)}
                                    >
                                        <RefreshCw size={14} strokeWidth={2} className={apiTestStatus === 'testing' ? 'sf-spin' : ''} aria-hidden="true" />
                                        <span>{apiTestStatus === 'testing' ? t('Testing...') : t('Test my website')}</span>
                                    </button>
                                    {apiTestStatus !== 'key_wrong' && (
                                        <button
                                            type="button"
                                            className="sn-btn sn-btn-ghost sn-btn-xs"
                                            onClick={() => runApiConnectionTest(true)}
                                        >
                                            {t('Simulate wrong key')}
                                        </button>
                                    )}
                                </div>
                            </div>

                            {apiTestStatus === 'key_wrong' && (
                                <div style={{ marginTop: 12 }}>
                                    <ErrorGuidanceBox
                                        code="key_wrong"
                                        customMessage={apiTestMessage}
                                        onRetry={() => runApiConnectionTest(false)}
                                        retryLabel={t('Test my website again')}
                                    />
                                </div>
                            )}

                            {apiTestStatus === 'connected' && (
                                <div className="sf-status-callout is-ok" style={{ marginTop: 12 }}>
                                    <CheckCircle2 size={18} strokeWidth={2.2} aria-hidden="true" />
                                    <div style={{ flex: 1 }}>
                                        <strong>{t('Connected and ready for live orders')}</strong>
                                        <p style={{ margin: '3px 0 0' }}>
                                            {t('Every order sent from your website will appear in your Scalenow Bd Orders list immediately.')}
                                        </p>
                                    </div>
                                    <button
                                        type="button"
                                        className="sn-btn sn-btn-primary sn-btn-sm"
                                        onClick={() => completeAndUnlock('custom_api', '/storefront/connect?tab=custom')}
                                    >
                                        <span>{isLocked ? t('Unlock my full dashboard') : t('Open Website API panel')}</span>
                                        <ArrowRight size={14} strokeWidth={2} />
                                    </button>
                                </div>
                            )}
                        </div>
                    </section>
                )}

                {/* CASE 4: Custom Domain & Hosting Bought, No Website Yet */}
                {activeCase === 'domain' && (
                    <section className="sn-card sf-wizard-panel">
                        <div className="sf-mini-steps" aria-label={t('Custom domain steps')}>
                            {[
                                { id: 'input', label: t('Your domain') },
                                { id: 'records', label: t('Add 2 DNS records') },
                                { id: 'verified', label: t('Verified + SSL') },
                                { id: 'live', label: t('Build & Go Live') },
                            ].map((st, idx) => {
                                const order = { input: 0, records: 1, checking: 1, not_ready: 1, verified: 2, ssl: 2, live: 3 };
                                const currentIdx = order[dnsStage] ?? 0;
                                const cls = idx < currentIdx ? 'done' : idx === currentIdx ? 'active' : '';
                                return (
                                    <div key={st.id} className={`sf-mini-step ${cls}`}>
                                        <span className="sf-mini-step-num">{idx < currentIdx ? <Check size={12} strokeWidth={2.5} /> : idx + 1}</span>
                                        <span>{st.label}</span>
                                    </div>
                                );
                            })}
                        </div>

                        {dnsStage === 'input' && (
                            <form onSubmit={startDomainGuide} className="sf-form-stack" style={{ marginTop: 18 }}>
                                <div className="sf-field">
                                    <label className="sf-lbl" htmlFor="setup-custom-domain">
                                        {t('Enter the domain name you bought')}
                                    </label>
                                    <div className="sf-input-cta-row">
                                        <input
                                            id="setup-custom-domain"
                                            className="sn-input"
                                            type="text"
                                            placeholder="shop.yourbrand.com or yourbrand.com.bd"
                                            value={domainInput}
                                            onChange={(e) => {
                                                setDomainInput(e.target.value);
                                                if (domainError) setDomainError(null);
                                            }}
                                            autoFocus
                                            dir="ltr"
                                        />
                                        <button type="submit" className="sn-btn sn-btn-primary">
                                            {t('Show my DNS records')}
                                        </button>
                                    </div>
                                    <p className="sf-hint">
                                        {t('Works with Namecheap, Cloudflare, GoDaddy, Dianahost, ExonHost, and all Bangladeshi domain providers.')}
                                    </p>
                                </div>

                                {domainError && (
                                    <ErrorGuidanceBox
                                        code={domainError.code}
                                        customMessage={domainError.message}
                                        onRetry={() => setDomainError(null)}
                                        retryLabel={t('Try another domain')}
                                    />
                                )}

                                <div className="sf-woo-alt">
                                    <span>{t('Do not have your domain login handy right now?')}</span>
                                    <button
                                        type="button"
                                        className="sf-link-btn"
                                        onClick={() => router.visit('/storefront/wizard?case=domain')}
                                    >
                                        {t('Start on free subdomain now, attach domain later')}
                                    </button>
                                </div>
                            </form>
                        )}

                        {dnsStage !== 'input' && domainInfo && (
                            <div className="sf-wizard-step-body">
                                {/* Visual DNS Diagram */}
                                <div className="sf-dns-visual">
                                    <div className="sf-dns-flow-bar">
                                        <div className="sf-dns-node">
                                            <span className="sf-badge sf-badge-neutral">{t('1. Domain Provider')}</span>
                                            <strong dir="ltr">{domainInfo.domain}</strong>
                                        </div>
                                        <ArrowRight size={16} className="sf-dns-arrow" aria-hidden="true" />
                                        <div className={`sf-dns-node ${['verified', 'ssl', 'live'].includes(dnsStage) ? 'is-ok' : ''}`}>
                                            <span className="sf-badge sf-badge-pri">{t('2. 2 DNS Records')}</span>
                                            <strong>{t('TXT + CNAME / A')}</strong>
                                        </div>
                                        <ArrowRight size={16} className="sf-dns-arrow" aria-hidden="true" />
                                        <div className={`sf-dns-node ${['ssl', 'live'].includes(dnsStage) ? 'is-ok' : ''}`}>
                                            <span className="sf-badge sf-badge-ok">{t('3. Auto SSL')}</span>
                                            <strong>{dnsStage === 'live' ? t('HTTPS Active') : t('Auto HTTPS')}</strong>
                                        </div>
                                    </div>

                                    <div className="sf-dns-record-grid">
                                        <div className="sf-dns-rec-card">
                                            <div className="sf-dns-rec-head">
                                                <span className="sf-badge sf-badge-pri">TXT</span>
                                                <span className="sf-muted sf-xs">{t('Proves you own this domain')}</span>
                                            </div>
                                            <div className="sf-dns-kv">
                                                <span className="sf-muted sf-xs">{t('Host / Name')}</span>
                                                <div className="sf-copy-inline">
                                                    <code className="sf-code-inline" dir="ltr">_scalenow.{domainInfo.hostLabel === '@' ? '' : domainInfo.hostLabel}</code>
                                                    <button
                                                        type="button"
                                                        className="sn-btn sn-btn-ghost sn-btn-xs"
                                                        onClick={() => copyText('txt-h', `_scalenow${domainInfo.hostLabel === '@' ? '' : `.${domainInfo.hostLabel}`}`)}
                                                    >
                                                        {copiedKey === 'txt-h' ? <Check size={13} /> : <Copy size={13} />}
                                                    </button>
                                                </div>
                                            </div>
                                            <div className="sf-dns-kv">
                                                <span className="sf-muted sf-xs">{t('Value')}</span>
                                                <div className="sf-copy-inline">
                                                    <code className="sf-code-inline" dir="ltr">{txtToken}</code>
                                                    <button
                                                        type="button"
                                                        className="sn-btn sn-btn-ghost sn-btn-xs"
                                                        onClick={() => copyText('txt-v', txtToken)}
                                                    >
                                                        {copiedKey === 'txt-v' ? <Check size={13} /> : <Copy size={13} />}
                                                    </button>
                                                </div>
                                            </div>
                                        </div>

                                        <div className="sf-dns-rec-card">
                                            <div className="sf-dns-rec-head">
                                                <span className="sf-badge sf-badge-info">{domainInfo.isApex ? 'A / ALIAS' : 'CNAME'}</span>
                                                <span className="sf-muted sf-xs">{t('Points buyers to your shop')}</span>
                                            </div>
                                            <div className="sf-dns-kv">
                                                <span className="sf-muted sf-xs">{t('Host / Name')}</span>
                                                <div className="sf-copy-inline">
                                                    <code className="sf-code-inline" dir="ltr">{domainInfo.hostLabel}</code>
                                                    <button
                                                        type="button"
                                                        className="sn-btn sn-btn-ghost sn-btn-xs"
                                                        onClick={() => copyText('cn-h', domainInfo.hostLabel)}
                                                    >
                                                        {copiedKey === 'cn-h' ? <Check size={13} /> : <Copy size={13} />}
                                                    </button>
                                                </div>
                                            </div>
                                            <div className="sf-dns-kv">
                                                <span className="sf-muted sf-xs">{t('Target / Value')}</span>
                                                <div className="sf-copy-inline">
                                                    <code className="sf-code-inline" dir="ltr">{domainInfo.isApex ? (sf.serverIp || '') : defaultDomainTarget}</code>
                                                    <button
                                                        type="button"
                                                        className="sn-btn sn-btn-ghost sn-btn-xs"
                                                        onClick={() => copyText('cn-v', domainInfo.isApex ? (sf.serverIp || '') : defaultDomainTarget)}
                                                    >
                                                        {copiedKey === 'cn-v' ? <Check size={13} /> : <Copy size={13} />}
                                                    </button>
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                </div>

                                {dnsStage === 'not_ready' && (
                                    <div style={{ marginTop: 14 }}>
                                        <ErrorGuidanceBox
                                            code="dns_not_ready"
                                            onRetry={() => checkDnsRecords(false)}
                                            retryLabel={t('Check DNS again')}
                                        />
                                    </div>
                                )}

                                {['checking', 'verified', 'ssl', 'live'].includes(dnsStage) && (
                                    <div className={`sf-status-callout ${dnsStage === 'live' ? 'is-ok' : 'is-info'}`} style={{ marginTop: 14 }}>
                                        {dnsStage === 'live'
                                            ? <ShieldCheck size={20} strokeWidth={2.2} aria-hidden="true" />
                                            : <RefreshCw size={18} strokeWidth={2} className="sf-spin" aria-hidden="true" />}
                                        <div>
                                            <strong>
                                                {dnsStage === 'checking' && t('Checking DNS records at your domain provider...')}
                                                {dnsStage === 'verified' && t('DNS verified. Our team will now connect your domain — it will show active in Store Settings.')}
                                                {dnsStage === 'ssl' && t('DNS verified. Our team will now connect your domain.')}
                                                {dnsStage === 'live' && t('Domain verified & SSL active — ready for your store!')}
                                            </strong>
                                            <p style={{ margin: '3px 0 0' }}>
                                                {dnsStage === 'live'
                                                    ? t('https://:domain is ready. Open the Storefront Builder to design and publish your shop.', { domain: domainInfo.domain })
                                                    : t('This takes just a moment.')}
                                            </p>
                                        </div>
                                    </div>
                                )}

                                <div className="sf-btn-row" style={{ marginTop: 16 }}>
                                    {dnsStage === 'live' ? (
                                        <>
                                            <button
                                                type="button"
                                                className="sn-btn sn-btn-primary"
                                                onClick={() => completeAndUnlock('domain', '/storefront/wizard?case=domain')}
                                            >
                                                <Sparkles size={15} strokeWidth={2} aria-hidden="true" />
                                                <span>{t('Build my store on this domain')}</span>
                                                <ArrowRight size={15} strokeWidth={2} aria-hidden="true" />
                                            </button>
                                            <button
                                                type="button"
                                                className="sn-btn sn-btn-secondary"
                                                onClick={() => completeAndUnlock('domain', '/storefront')}
                                            >
                                                {isLocked ? t('Unlock dashboard') : t('Go to Storefront Overview')}
                                            </button>
                                        </>
                                    ) : (
                                        <>
                                            <button
                                                type="button"
                                                className="sn-btn sn-btn-primary"
                                                disabled={dnsStage === 'checking'}
                                                onClick={() => checkDnsRecords(false)}
                                            >
                                                <RefreshCw size={14} strokeWidth={2} className={dnsStage === 'checking' ? 'sf-spin' : ''} aria-hidden="true" />
                                                <span>{dnsStage === 'checking' ? t('Checking DNS...') : t('Verify DNS now')}</span>
                                            </button>
                                            <button
                                                type="button"
                                                className="sn-btn sn-btn-secondary"
                                                onClick={() => router.visit('/storefront/wizard?case=domain')}
                                            >
                                                {t('Start on free subdomain now, attach domain later')}
                                            </button>
                                            {dnsStage !== 'not_ready' && (
                                                <button
                                                    type="button"
                                                    className="sn-btn sn-btn-ghost sn-btn-xs"
                                                    onClick={() => checkDnsRecords(true)}
                                                >
                                                    {t('Preview DNS not ready state')}
                                                </button>
                                            )}
                                        </>
                                    )}
                                </div>
                            </div>
                        )}
                    </section>
                )}

                {/* Optional Call Center card when choosing case and not locked */}
                {!activeCase && !isLocked && callCenter && (
                    <section className="sn-card sf-cc-card">
                        <div className="sf-cc-left">
                            <span className="sf-path-ic" aria-hidden="true">
                                {callCenter.connected ? <PhoneCall size={20} strokeWidth={1.9} /> : <Headphones size={20} strokeWidth={1.9} />}
                            </span>
                            <div>
                                <div className="sf-cc-title-row">
                                    <h2 className="sf-path-title" style={{ margin: 0 }}>{t('Call Center')}</h2>
                                    {callCenter.connected && (
                                        <span className="sf-badge sf-badge-ok">
                                            <CheckCircle2 size={12} strokeWidth={2.2} aria-hidden="true" />
                                            <span>{t('Connected')}</span>
                                        </span>
                                    )}
                                </div>
                                <p className="sf-path-desc" style={{ margin: '4px 0 0' }}>
                                    {callCenter.connected
                                        ? `${t('Call Center is connected.')}${callCenter.number ? ` ${t('Your number')}: ${callCenter.number}` : ''}`
                                        : callCenter.included
                                            ? t('Connect your shop Call Center so your team can confirm orders by phone and take customer calls from your dashboard.')
                                            : t('Confirm orders by phone and take customer calls from your dashboard. Included in higher plans.')}
                                </p>
                            </div>
                        </div>
                        <div className="sf-cc-actions">
                            {!callCenter.connected && callCenter.included && (
                                <button
                                    type="button"
                                    className="sn-btn sn-btn-primary"
                                    disabled={ccBusy}
                                    onClick={() => {
                                        setCcBusy(true);
                                        router.post('/call-center/connect', {}, { onFinish: () => setCcBusy(false) });
                                    }}
                                >
                                    {ccBusy ? t('Connecting...') : t('Connect Call Center')}
                                </button>
                            )}
                            {!callCenter.connected && !callCenter.included && (
                                <button
                                    type="button"
                                    className="sn-btn sn-btn-secondary"
                                    onClick={() => router.visit('/billing')}
                                >
                                    {t('See plans')}
                                </button>
                            )}
                        </div>
                    </section>
                )}
            </div>
        </AppLayout>
    );
}
