import { Head, Link, router, usePage } from '@inertiajs/react';
import {
    AlertTriangle,
    ArrowUpRight,
    CheckCircle2,
    Code2,
    Copy,
    Eye,
    FileText,
    Globe,
    KeyRound,
    Layers,
    Link2,
    Paintbrush,
    RefreshCw,
    Settings,
    ShieldCheck,
    ShoppingBag,
    Store,
} from 'lucide-react';
import { useState } from 'react';
import { CustomerShopModal } from '@/Components/Storefront/StorefrontBuilderFrame';
import AppLayout from '@/Layouts/AppLayout';
import { t } from '@/lib/i18n';
import { toLocaleDigits } from '@/lib/money';
import { getStorefrontErrorGuidance, normalizeStorefrontCase } from '@/lib/storefrontOnboarding';
import DomainLocked from './DomainLocked';

export default function Overview({
    sf = {},
    orderCount = 0,
    openReports = 0,
    hasAddress = false,
    state = {},
    pageCount = 0,
    livePageCount = 0,
    viewsTotal = 0,
    shopUrl = '',
    products = [],
    wooSummary = null,
    apiSummary = null,
    rootEditUrl = null,
    previewUrl = null,
    shopName = '',
    themeColor = '',
    design = null,
    setup = null,
}) {
    const pageProps = usePage().props || {};
    const [busy, setBusy] = useState(false);
    const [copied, setCopied] = useState(false);
    const [shopPreviewOpen, setShopPreviewOpen] = useState(false);

    const activeCase = normalizeStorefrontCase(state?.mode || pageProps.sfMenu?.mode || 'builder');
    const isWooCase = activeCase === 'woo';
    const isCustomApiCase = activeCase === 'custom_api';
    const isDomainCase = activeCase === 'domain';

    const status = String(sf.status || 'draft').toLowerCase();
    const isLive = status === 'published' || status === 'live';
    const isTakenDown = status === 'taken_down';
    const pointsZero = Number(pageProps.pointsBalance ?? 1) <= 0
        || Boolean(pageProps.tokenGate?.blocked)
        || sf.unpublishedReason === 'plan_lapsed';
    const primaryUrl = shopUrl || sf.customDomainUrl || sf.subdomainUrl || '';
    const viewsNum = typeof viewsTotal === 'object' && viewsTotal !== null
        ? Number(viewsTotal.total ?? viewsTotal.views ?? 0)
        : Number(viewsTotal || 0);
    const hasStore = state?.hasStore !== false
        && (isWooCase || isCustomApiCase || Boolean(sf.subdomain) || pageCount > 0 || isLive);

    const wooSite = wooSummary?.siteUrl || '';
    const wooLastSync = wooSummary?.lastSync || '';
    const apiEndpoint = apiSummary?.endpoint || 'https://app.scalenowbd.com/api/external/v1/orders';
    const apiKeyTail = apiSummary?.keyTail || '';

    const togglePublish = () => {
        setBusy(true);
        const target = isLive ? '/storefront/unpublish' : '/storefront/publish';
        router.post(target, {}, { onFinish: () => setBusy(false) });
    };

    const copyShopUrl = async () => {
        const targetUrl = isWooCase ? wooSite : isCustomApiCase ? apiEndpoint : primaryUrl;
        if (!targetUrl) return;
        try {
            await navigator.clipboard.writeText(targetUrl);
        } catch {
            // ignore clipboard errors
        }
        setCopied(true);
        setTimeout(() => setCopied(false), 1800);
    };

    const zeroGuide = getStorefrontErrorGuidance('zero_points');

    const checklist = [
        {
            key: 'address',
            done: Boolean(hasAddress || sf.subdomain),
            label: t('Free shop address or custom domain set'),
            href: '/storefront/settings',
            action: t('Set address'),
        },
        {
            key: 'pages',
            done: pageCount > 0,
            label: t('Home page customized in Storefront Builder'),
            href: rootEditUrl || '/storefront/pages',
            action: t('Customize Store'),
        },
        {
            key: 'publish',
            done: isLive,
            label: t('Storefront published for customers'),
            href: null,
            action: null,
        },
    ];

    return (
        <AppLayout>
            <Head title={t('Storefront Overview')} />

            <div className="sf-page">
                <div className="sf-head">
                    <div>
                        <div className="sf-title-row">
                            <h1 className="sf-title">
                                {isWooCase && t('WooCommerce Storefront')}
                                {isCustomApiCase && t('Website API Integration')}
                                {!isWooCase && !isCustomApiCase && t('Storefront')}
                            </h1>
                            {isWooCase ? (
                                <span className="sf-badge sf-badge-ok">{t('WooCommerce connected')}</span>
                            ) : isCustomApiCase ? (
                                <span className="sf-badge sf-badge-info">{t('Custom API active')}</span>
                            ) : (
                                <span className={`sf-badge ${isTakenDown ? 'sf-badge-danger' : isLive ? 'sf-badge-ok' : 'sf-badge-neutral'}`}>
                                    {isTakenDown ? t('Taken down') : isLive ? t('Live') : t('Draft')}
                                </span>
                            )}
                            {isDomainCase && (
                                <span className="sf-badge sf-badge-info">
                                    {sf.customDomain || ''}
                                </span>
                            )}
                        </div>
                        <p className="sf-sub">
                            {isWooCase
                                ? t('Your WordPress / WooCommerce store syncs orders and stock automatically into Scalenow Bd.')
                                : isCustomApiCase
                                    ? t('Your custom website sends orders to Scalenow Bd via REST API and receives courier status webhooks.')
                                    : t('Your online shop shares the same live inventory and orders as POS and manual orders.')}
                        </p>
                    </div>

                    {hasStore && (
                        <div className="sf-head-actions">
                            {isWooCase && (
                                <>
                                    <Link href="/storefront/connect?tab=woo" className="sn-btn sn-btn-primary">
                                        <Link2 size={15} strokeWidth={1.9} aria-hidden="true" />
                                        <span>{t('Manage WooCommerce')}</span>
                                    </Link>
                                    <Link href="/storefront/setup" className="sn-btn sn-btn-secondary">
                                        <span>{t('Add another channel')}</span>
                                    </Link>
                                </>
                            )}

                            {isCustomApiCase && (
                                <>
                                    <Link href="/storefront/connect?tab=custom" className="sn-btn sn-btn-primary">
                                        <Code2 size={15} strokeWidth={1.9} aria-hidden="true" />
                                        <span>{t('Manage API & Keys')}</span>
                                    </Link>
                                    <Link href="/storefront/setup" className="sn-btn sn-btn-secondary">
                                        <span>{t('Add another channel')}</span>
                                    </Link>
                                </>
                            )}

                            {!isWooCase && !isCustomApiCase && (
                                <>
                                    <button
                                        type="button"
                                        className="sn-btn sn-btn-preview"
                                        onClick={() => setShopPreviewOpen(true)}
                                    >
                                        <Eye size={15} strokeWidth={1.9} aria-hidden="true" />
                                        <span>{t('Customer preview')}</span>
                                    </button>
                                    <Link href={rootEditUrl || '/storefront/pages'} className="sn-btn sn-btn-primary">
                                        <Paintbrush size={15} strokeWidth={1.9} aria-hidden="true" />
                                        <span>{t('Customize Store')}</span>
                                    </Link>
                                    {!isTakenDown && (
                                        <button
                                            type="button"
                                            className={`sn-btn ${isLive ? 'sn-btn-amber' : 'sn-btn-publish'}`}
                                            disabled={busy || pointsZero}
                                            onClick={togglePublish}
                                        >
                                            {isLive ? t('Unpublish') : t('Publish storefront')}
                                        </button>
                                    )}
                                </>
                            )}
                        </div>
                    )}
                </div>

                {sf.domainLocked && <DomainLocked />}

                {isTakenDown && (
                    <div className="sf-alert sf-alert-danger" role="alert">
                        <AlertTriangle size={17} strokeWidth={2} aria-hidden="true" />
                        <div>
                            <strong>{t('Your storefront has been taken down by platform review.')}</strong>
                            <div>{t('Please review your shop content and contact support to restore access.')}</div>
                        </div>
                    </div>
                )}

                {pointsZero && !isTakenDown && (
                    <div className="sf-alert sf-alert-warn" role="status">
                        <AlertTriangle size={17} strokeWidth={2} aria-hidden="true" style={{ flexShrink: 0, marginTop: 2 }} />
                        <div style={{ flex: 1 }}>
                            <strong>{t(zeroGuide.title)}</strong>
                            <div>{t(zeroGuide.detail)}</div>
                            <div className="sf-sm" style={{ marginTop: 4 }}>
                                {isWooCase
                                    ? t('Your own WooCommerce website continues taking customer orders normally — we never block your site.')
                                    : t('Top up points in Points & Billing to resume publishing and syncing new orders.')}
                            </div>
                        </div>
                        <Link href="/billing" className="sn-btn sn-btn-primary sn-btn-sm">
                            {t('Top up points')}
                        </Link>
                    </div>
                )}

                {!hasStore ? (
                    <section className="sn-card sf-empty-hero">
                        <div className="sf-empty-ic" aria-hidden="true">
                            <Store size={28} strokeWidth={1.7} />
                        </div>
                        <h2>{t('No storefront set up yet')}</h2>
                        <p className="sf-muted">
                            {t('Build a free Bangladeshi online store in minutes, connect WordPress / WooCommerce, or link your Laravel website.')}
                        </p>
                        <div className="sf-btn-row" style={{ justifyContent: 'center' }}>
                            <Link href="/storefront/setup" className="sn-btn sn-btn-primary">
                                <Store size={15} strokeWidth={1.9} aria-hidden="true" />
                                <span>{t('Choose how to sell online')}</span>
                            </Link>
                        </div>
                    </section>
                ) : isWooCase ? (
                    /* ADAPTIVE VIEW: CASE 1 — WOOCOMMERCE SELLER */
                    <>
                        <div className="sf-kpi-grid">
                            <div className="sn-card sf-kpi">
                                <div className="sf-kpi-top">
                                    <span className="sf-kpi-lbl">{t('Connected WordPress site')}</span>
                                    <Globe size={16} strokeWidth={1.8} className="sf-kpi-ic" aria-hidden="true" />
                                </div>
                                <div className="sf-kpi-url" dir="ltr" title={wooSite}>{wooSite}</div>
                                <div className="sf-kpi-foot">
                                    <button type="button" className="sf-link-btn" onClick={copyShopUrl}>
                                        <Copy size={12} strokeWidth={2} aria-hidden="true" />
                                        <span>{copied ? t('Copied') : t('Copy URL')}</span>
                                    </button>
                                    <span className="sf-badge sf-badge-ok">{t('Auto-sync ON')}</span>
                                </div>
                            </div>

                            <div className="sn-card sf-kpi">
                                <div className="sf-kpi-top">
                                    <span className="sf-kpi-lbl">{t('Last sync')}</span>
                                    <RefreshCw size={16} strokeWidth={1.8} className="sf-kpi-ic" aria-hidden="true" />
                                </div>
                                <div className="sf-kpi-val" style={{ fontSize: 18 }}>{t(wooLastSync)}</div>
                                <div className="sf-kpi-foot">
                                    <span className="sf-muted sf-sm">{t('Two-way order & stock updates')}</span>
                                </div>
                            </div>

                            <div className="sn-card sf-kpi">
                                <div className="sf-kpi-top">
                                    <span className="sf-kpi-lbl">{t('Synced orders')}</span>
                                    <ShoppingBag size={16} strokeWidth={1.8} className="sf-kpi-ic" aria-hidden="true" />
                                </div>
                                <div className="sf-kpi-val">{toLocaleDigits(Number(orderCount ?? 0).toLocaleString('en-IN'))}</div>
                                <div className="sf-kpi-foot">
                                    <span className="sf-muted sf-sm">{t('1 point per order · Never blocks your site')}</span>
                                </div>
                            </div>

                            <div className="sn-card sf-kpi">
                                <div className="sf-kpi-top">
                                    <span className="sf-kpi-lbl">{t('Protection status')}</span>
                                    <ShieldCheck size={16} strokeWidth={1.8} className="sf-kpi-ic" aria-hidden="true" />
                                </div>
                                <div className="sf-kpi-val" style={{ fontSize: 18 }}>{t('Always live')}</div>
                                <div className="sf-kpi-foot">
                                    <span className="sf-muted sf-sm">{t('Your WooCommerce store runs independently')}</span>
                                </div>
                            </div>
                        </div>

                        <div className="sf-two-col">
                            <section className="sn-card sf-section-card">
                                <h2 className="sf-card-title">{t('WooCommerce controls')}</h2>
                                <p className="sf-muted sf-sm" style={{ marginTop: 4 }}>
                                    {t('Manage status mapping, product SKU matching, recent webhook events, or import past orders.')}
                                </p>
                                <div className="sf-quick-links">
                                    <Link href="/storefront/connect?tab=woo" className="sf-quick-item">
                                        <Link2 size={17} strokeWidth={1.85} aria-hidden="true" />
                                        <div>
                                            <strong>{t('Connection health & status mapping')}</strong>
                                            <span>{t('See last order, map Woo statuses, or disconnect')}</span>
                                        </div>
                                    </Link>
                                    <Link href="/storefront/connect?tab=woo" className="sf-quick-item">
                                        <Layers size={17} strokeWidth={1.85} aria-hidden="true" />
                                        <div>
                                            <strong>{t('Product & SKU matching')}</strong>
                                            <span>{t('Keep WordPress and Scalenow Bd inventory in sync')}</span>
                                        </div>
                                    </Link>
                                </div>
                            </section>

                            <section className="sn-card sf-section-card">
                                <h2 className="sf-card-title">{t('Want a fast campaign landing page too?')}</h2>
                                <p className="sf-muted sf-sm" style={{ marginTop: 4 }}>
                                    {t('You can also launch a single-product promo page with our Storefront Builder alongside your WooCommerce shop.')}
                                </p>
                                <div className="sf-quick-links">
                                    <Link href="/storefront/wizard" className="sf-quick-item">
                                        <Paintbrush size={17} strokeWidth={1.85} aria-hidden="true" />
                                        <div>
                                            <strong>{t('Build a promo storefront page')}</strong>
                                            <span>{t('Free scalenowbd.com link for Facebook ads')}</span>
                                        </div>
                                    </Link>
                                    <Link href="/storefront/connect?tab=custom" className="sf-quick-item">
                                        <Code2 size={17} strokeWidth={1.85} aria-hidden="true" />
                                        <div>
                                            <strong>{t('Connect another custom website')}</strong>
                                            <span>{t('Add a Laravel, PHP, or Node.js store')}</span>
                                        </div>
                                    </Link>
                                </div>
                            </section>
                        </div>
                    </>
                ) : isCustomApiCase ? (
                    /* ADAPTIVE VIEW: CASE 2 — LARAVEL / CUSTOM API SELLER */
                    <>
                        <div className="sf-kpi-grid">
                            <div className="sn-card sf-kpi">
                                <div className="sf-kpi-top">
                                    <span className="sf-kpi-lbl">{t('Orders POST endpoint')}</span>
                                    <Code2 size={16} strokeWidth={1.8} className="sf-kpi-ic" aria-hidden="true" />
                                </div>
                                <div className="sf-kpi-url" dir="ltr" title={apiEndpoint}>{apiEndpoint}</div>
                                <div className="sf-kpi-foot">
                                    <button type="button" className="sf-link-btn" onClick={copyShopUrl}>
                                        <Copy size={12} strokeWidth={2} aria-hidden="true" />
                                        <span>{copied ? t('Copied') : t('Copy endpoint')}</span>
                                    </button>
                                </div>
                            </div>

                            <div className="sn-card sf-kpi">
                                <div className="sf-kpi-top">
                                    <span className="sf-kpi-lbl">{t('Active secret key')}</span>
                                    <KeyRound size={16} strokeWidth={1.8} className="sf-kpi-ic" aria-hidden="true" />
                                </div>
                                <div className="sf-kpi-val" style={{ fontSize: 18 }} dir="ltr">sn_live_••••{apiKeyTail}</div>
                                <div className="sf-kpi-foot">
                                    <Link href="/storefront/connect?tab=custom" className="sf-link-btn">
                                        <span>{t('Rotate or copy key')}</span>
                                        <ArrowUpRight size={13} strokeWidth={2} aria-hidden="true" />
                                    </Link>
                                </div>
                            </div>

                            <div className="sn-card sf-kpi">
                                <div className="sf-kpi-top">
                                    <span className="sf-kpi-lbl">{t('API orders received')}</span>
                                    <ShoppingBag size={16} strokeWidth={1.8} className="sf-kpi-ic" aria-hidden="true" />
                                </div>
                                <div className="sf-kpi-val">{toLocaleDigits(Number(orderCount ?? 0).toLocaleString('en-IN'))}</div>
                                <div className="sf-kpi-foot">
                                    <span className="sf-muted sf-sm">{t('Same inventory as POS & Orders')}</span>
                                </div>
                            </div>

                            <div className="sn-card sf-kpi">
                                <div className="sf-kpi-top">
                                    <span className="sf-kpi-lbl">{t('Webhook status')}</span>
                                    <ShieldCheck size={16} strokeWidth={1.8} className="sf-kpi-ic" aria-hidden="true" />
                                </div>
                                <div className="sf-kpi-val" style={{ fontSize: 18 }}>{t('Healthy')}</div>
                                <div className="sf-kpi-foot">
                                    <span className="sf-muted sf-sm">{t('HMAC-SHA256 signed')}</span>
                                </div>
                            </div>
                        </div>

                        <div className="sf-two-col">
                            <section className="sn-card sf-section-card">
                                <h2 className="sf-card-title">{t('Custom website tools')}</h2>
                                <p className="sf-muted sf-sm" style={{ marginTop: 4 }}>
                                    {t('Copy Laravel/PHP/Node snippets, hand off setup details to your developer, or run a live connection test.')}
                                </p>
                                <div className="sf-quick-links">
                                    <Link href="/storefront/connect?tab=custom" className="sf-quick-item">
                                        <Code2 size={17} strokeWidth={1.85} aria-hidden="true" />
                                        <div>
                                            <strong>{t('Snippets, secret keys & Test my website')}</strong>
                                            <span>{t('Download bridge file, copy developer pack, inspect events')}</span>
                                        </div>
                                    </Link>
                                    <Link href="/storefront/connect?tab=woo" className="sf-quick-item">
                                        <Link2 size={17} strokeWidth={1.85} aria-hidden="true" />
                                        <div>
                                            <strong>{t('Also connect a WooCommerce store')}</strong>
                                            <span>{t('One-click WordPress approval')}</span>
                                        </div>
                                    </Link>
                                </div>
                            </section>

                            <section className="sn-card sf-section-card">
                                <h2 className="sf-card-title">{t('Launch a quick landing page')}</h2>
                                <p className="sf-muted sf-sm" style={{ marginTop: 4 }}>
                                    {t('Need a fast Eid or Flash Sale page without asking your developer? Use our Storefront Builder anytime.')}
                                </p>
                                <div className="sf-quick-links">
                                    <Link href="/storefront/wizard" className="sf-quick-item">
                                        <Paintbrush size={17} strokeWidth={1.85} aria-hidden="true" />
                                        <div>
                                            <strong>{t('Open Storefront Builder')}</strong>
                                            <span>{t('Ready in 5 minutes with free subdomain')}</span>
                                        </div>
                                    </Link>
                                </div>
                            </section>
                        </div>
                    </>
                ) : (
                    /* ADAPTIVE VIEW: CASE 3 (BUILDER) & CASE 4 (CUSTOM DOMAIN) */
                    <>
                        <div className="sf-kpi-grid">
                            <div className="sn-card sf-kpi">
                                <div className="sf-kpi-top">
                                    <span className="sf-kpi-lbl">{t('Shop address')}</span>
                                    <Globe size={16} strokeWidth={1.8} className="sf-kpi-ic" aria-hidden="true" />
                                </div>
                                <div className="sf-kpi-url" dir="ltr" title={primaryUrl}>
                                    {primaryUrl || t('Not set yet')}
                                </div>
                                <div className="sf-kpi-foot">
                                    {primaryUrl && (
                                        <button type="button" className="sf-link-btn" onClick={copyShopUrl}>
                                            <Copy size={12} strokeWidth={2} aria-hidden="true" />
                                            <span>{copied ? t('Copied') : t('Copy link')}</span>
                                        </button>
                                    )}
                                    {sf.customDomain && (
                                        <span className="sf-badge sf-badge-info">
                                            {sf.customDomain} · {t(sf.domainStatus || 'pending')}
                                        </span>
                                    )}
                                </div>
                            </div>

                            <div className="sn-card sf-kpi">
                                <div className="sf-kpi-top">
                                    <span className="sf-kpi-lbl">{t('Pages')}</span>
                                    <Layers size={16} strokeWidth={1.8} className="sf-kpi-ic" aria-hidden="true" />
                                </div>
                                <div className="sf-kpi-val">{toLocaleDigits(pageCount)}</div>
                                <div className="sf-kpi-foot">
                                    <span className="sf-muted sf-sm">
                                        {toLocaleDigits(livePageCount)} {t('live')}
                                    </span>
                                    <Link href="/storefront/pages" className="sf-link-btn">
                                        <span>{t('Manage pages')}</span>
                                        <ArrowUpRight size={13} strokeWidth={2} aria-hidden="true" />
                                    </Link>
                                </div>
                            </div>

                            <div className="sn-card sf-kpi">
                                <div className="sf-kpi-top">
                                    <span className="sf-kpi-lbl">{t('Total views')}</span>
                                    <Eye size={16} strokeWidth={1.8} className="sf-kpi-ic" aria-hidden="true" />
                                </div>
                                <div className="sf-kpi-val">{toLocaleDigits(viewsNum.toLocaleString('en-IN'))}</div>
                                <div className="sf-kpi-foot">
                                    <span className="sf-muted sf-sm">
                                        {sf.publishedAt ? `${t('Published')} ${sf.publishedAt}` : t('Not published yet')}
                                    </span>
                                </div>
                            </div>

                            <div className="sn-card sf-kpi">
                                <div className="sf-kpi-top">
                                    <span className="sf-kpi-lbl">{t('Storefront orders')}</span>
                                    <ShoppingBag size={16} strokeWidth={1.8} className="sf-kpi-ic" aria-hidden="true" />
                                </div>
                                <div className="sf-kpi-val">{toLocaleDigits(Number(orderCount || 0).toLocaleString('en-IN'))}</div>
                                <div className="sf-kpi-foot">
                                    {openReports > 0 ? (
                                        <Link href="/storefront/settings" className="sf-badge sf-badge-warn">
                                            {toLocaleDigits(openReports)} {t('open reports')}
                                        </Link>
                                    ) : (
                                        <span className="sf-muted sf-sm">{t('Same inventory as POS & Orders')}</span>
                                    )}
                                </div>
                            </div>
                        </div>

                        <div className="sf-two-col">
                            {/* Launch checklist */}
                            <section className="sn-card sf-section-card">
                                <h2 className="sf-card-title">{t('Before you publish')}</h2>
                                <p className="sf-muted sf-sm" style={{ marginTop: 4 }}>
                                    {t('Complete these quick checks so customers can browse and place COD orders smoothly.')}
                                </p>
                                <div className="sf-checklist">
                                    {checklist.map((item) => (
                                        <div key={item.key} className="sf-checklist-row">
                                            <span className={`sf-check-dot ${item.done ? 'done' : ''}`} aria-hidden="true">
                                                <CheckCircle2 size={16} strokeWidth={2.1} />
                                            </span>
                                            <span className={item.done ? 'sf-check-done' : ''}>{item.label}</span>
                                            {!item.done && item.href && (
                                                <Link href={item.href} className="sf-link-btn" style={{ marginLeft: 'auto' }}>
                                                    {item.action}
                                                </Link>
                                            )}
                                        </div>
                                    ))}
                                </div>
                            </section>

                            {/* Clean, non-confusing Storefront tools */}
                            <section className="sn-card sf-section-card">
                                <h2 className="sf-card-title">{t('Storefront tools')}</h2>
                                <p className="sf-muted sf-sm" style={{ marginTop: 4 }}>
                                    {t('Each tool has one clear job — add landing pages, connect your domain, or link an external website.')}
                                </p>
                                <div className="sf-quick-links">
                                    <Link href="/storefront/pages" className="sf-quick-item">
                                        <FileText size={17} strokeWidth={1.85} aria-hidden="true" />
                                        <div>
                                            <strong>{t('My Pages & Landing Pages')}</strong>
                                            <span>{t('Edit your home page or add a new campaign landing page')}</span>
                                        </div>
                                    </Link>
                                    <Link href="/storefront/settings" className="sf-quick-item">
                                        <Settings size={17} strokeWidth={1.85} aria-hidden="true" />
                                        <div>
                                            <strong>{t('Store Settings & Custom Domain')}</strong>
                                            <span>{t('Logo, delivery charges, custom domain DNS, Pixel & GA4')}</span>
                                        </div>
                                    </Link>
                                    <Link href="/storefront/connect" className="sf-quick-item">
                                        <Link2 size={17} strokeWidth={1.85} aria-hidden="true" />
                                        <div>
                                            <strong>{t('Connect External Website')}</strong>
                                            <span>{t('Link WooCommerce or a Laravel / custom-coded website')}</span>
                                        </div>
                                    </Link>
                                    <Link href="/storefront/setup" className="sf-quick-item">
                                        <Store size={17} strokeWidth={1.85} aria-hidden="true" />
                                        <div>
                                            <strong>{t('Switch Setup Option')}</strong>
                                            <span>{t('View all 4 ways to sell online or start fresh')}</span>
                                        </div>
                                    </Link>
                                </div>
                            </section>
                        </div>
                    </>
                )}
            </div>

            <CustomerShopModal
                open={shopPreviewOpen}
                onClose={() => setShopPreviewOpen(false)}
                storeName={shopName || sf.subdomain || ''}
                storeUrl={primaryUrl}
                slug={sf.subdomain || ''}
                themeColor={themeColor}
                design={design}
                setup={setup}
                products={products}
                previewUrl={previewUrl}
            />
        </AppLayout>
    );
}
