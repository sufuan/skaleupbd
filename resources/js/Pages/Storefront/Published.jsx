import { Head, Link } from '@inertiajs/react';
import { CheckCircle2, Copy, Eye, FileText, Paintbrush, Share2 } from 'lucide-react';
import { useState } from 'react';
import { CustomerShopModal } from '@/Components/Storefront/StorefrontBuilderFrame';
import AppLayout from '@/Layouts/AppLayout';
import { t } from '@/lib/i18n';

export default function Published({ sf = {}, url = '', rootEditUrl = null, previewUrl = null, shopName = '', themeColor = '', products = [], design = null, setup = null }) {
    const [copied, setCopied] = useState(false);
    const [shopPreviewOpen, setShopPreviewOpen] = useState(false);

    const liveUrl = url || sf.customDomainUrl || sf.subdomainUrl || '';

    const copyLink = async () => {
        try {
            await navigator.clipboard.writeText(liveUrl);
        } catch {
            // ignore
        }
        setCopied(true);
        setTimeout(() => setCopied(false), 1800);
    };

    const whatsappHref = `https://wa.me/?text=${encodeURIComponent(`${t('Visit our online shop')}: ${liveUrl}`)}`;

    return (
        <AppLayout>
            <Head title={t('Your shop is live')} />

            <div className="sf-page sf-published-wrap">
                <section className="sn-card sf-published-card">
                    <div className="sf-published-mark" aria-hidden="true">
                        <CheckCircle2 size={30} strokeWidth={2.1} />
                    </div>
                    <h1 className="sf-title" style={{ textAlign: 'center' }}>{t('Your shop is live')}</h1>
                    <p className="sf-sub" style={{ textAlign: 'center', maxWidth: 480, marginInline: 'auto' }}>
                        {t('Share your link on Facebook, WhatsApp, and Instagram. Orders arrive straight into your Scalenow Bd dashboard using the same live inventory.')}
                    </p>

                    <div className="sf-live-url-box">
                        <code dir="ltr">{liveUrl}</code>
                        <button type="button" className="sn-btn sn-btn-primary sn-btn-sm" onClick={copyLink}>
                            <Copy size={14} strokeWidth={2} aria-hidden="true" />
                            <span>{copied ? t('Copied') : t('Copy link')}</span>
                        </button>
                    </div>

                    <div className="sf-published-actions">
                        <button type="button" className="sn-btn sn-btn-preview" onClick={() => setShopPreviewOpen(true)}>
                            <Eye size={15} strokeWidth={1.9} aria-hidden="true" />
                            <span>{t('Customer preview')}</span>
                        </button>
                        <a href={whatsappHref} target="_blank" rel="noreferrer" className="sn-btn sn-btn-publish">
                            <Share2 size={15} strokeWidth={1.9} aria-hidden="true" />
                            <span>{t('Share on WhatsApp')}</span>
                        </a>
                        <Link href={rootEditUrl || '/storefront/pages'} className="sn-btn sn-btn-primary">
                            <Paintbrush size={15} strokeWidth={1.9} aria-hidden="true" />
                            <span>{t('Edit design')}</span>
                        </Link>
                    </div>

                    <div className="sf-published-links">
                        <Link href="/storefront/pages" className="sf-link-btn">
                            <FileText size={14} strokeWidth={1.9} aria-hidden="true" />
                            <span>{t('My Pages')}</span>
                        </Link>
                        <Link href="/storefront" className="sf-link-btn">
                            <span>{t('Go to Storefront Overview')}</span>
                        </Link>
                        <Link href="/storefront/settings" className="sf-link-btn">
                            <span>{t('Add custom domain & Pixel')}</span>
                        </Link>
                    </div>
                </section>
            </div>

            <CustomerShopModal
                open={shopPreviewOpen}
                onClose={() => setShopPreviewOpen(false)}
                storeName={shopName || sf.subdomain || ''}
                storeUrl={liveUrl}
                slug={sf.subdomain || ''}
                themeColor={themeColor}
                products={products}
                design={design}
                setup={setup}
                previewUrl={previewUrl}
            />
        </AppLayout>
    );
}
