import { Head, Link, useForm } from '@inertiajs/react';
import { ArrowLeft, CheckCircle2 } from 'lucide-react';
import AppLayout from '@/Layouts/AppLayout';
import { Button, PageHeader } from '@/Components/UI/DesignSystem';
import { t } from '@/lib/i18n';
import ProductFields from './ProductFields';

export default function AddProduct({ categories = [], brands = [], suppliers = [], businessName = '', allProducts = [] }) {
    const { data, setData, post, processing, errors } = useForm({
        name: '', sku: '', barcode: '', price: '', cost: '', original_price: '', offer_price: '', offer_starts_at: '', offer_ends_at: '', aliases: '', max_discount_pct: '', stock_qty: '', alert_qty: 5,
        manage_stock: true, featured: false, is_active: true, type: 'single',
        category_id: '', brand_id: '', supplier_id: '', weight: '', weight_unit: 'kg',
        short_description: '', long_description: '', ai_specs: { fabric: '', width: '', yards: '', color_fastness: '', colors: '', designs: '' },
        sale_type: 'single', unit_label: 'পিস', units_per_pack: 1, min_order_qty: 1, qty_step: 1, stock_unit_mode: 'pack', allow_mix_variants: false, ai_pack_meta: null, confirm_ai_pack: false,
        shipping_note: '', admin_note: '',
        warranty_policy: '', warranty_coverage: '', gallery: [], gallery_files: [], image: null,
        mode: 'single', variants: [], components: [],
    });

    const offerDateInvalid = Boolean(data.offer_starts_at && data.offer_ends_at && data.offer_ends_at < data.offer_starts_at);
    const priceInvalid = data.price !== '' && (Number(data.price) < 0 || !Number.isFinite(Number(data.price)));
    const offerPriceInvalid = data.offer_price !== '' && data.price !== '' && Number(data.offer_price) > Number(data.price);
    const hasInlineErrors = offerDateInvalid || priceInvalid || offerPriceInvalid;

    const submit = (e) => {
        e.preventDefault();
        if (hasInlineErrors) return;
        post('/inventory/products', { forceFormData: true });
    };

    return (
        <AppLayout title={t('Add Product')}>
            <Head title={t('Add Product')} />
            <div className="dlv-page inv-page fin-ui">
                <PageHeader
                    title={t('Add Product')}
                    subtitle={t('Create a new product with smart opening stock costing, brand, and default supplier.')}
                    action={(
                        <>
                            <Link href="/inventory/products" className="sn-btn">
                                <ArrowLeft size={14} aria-hidden="true" />
                                <span>{t('Products')}</span>
                            </Link>
                            <Button
                                type="button"
                                variant="pri"
                                disabled={processing || !data.name.trim() || data.price === '' || hasInlineErrors}
                                onClick={submit}
                            >
                                <CheckCircle2 size={14} aria-hidden="true" />
                                <span>{t('Create Product')}</span>
                            </Button>
                        </>
                    )}
                />

                {Object.keys(errors).length > 0 && (
                    <div className="dlv-alert is-bad">
                        {Object.values(errors)[0]}
                    </div>
                )}

                <form className="space-y-5" onSubmit={submit}>
                    <ProductFields
                        data={data}
                        setData={setData}
                        categories={categories}
                        brands={brands}
                        suppliers={suppliers}
                        businessName={businessName}
                        mode={data.mode}
                        setMode={(v) => setData('mode', v)}
                        variants={data.variants}
                        setVariants={(v) => setData('variants', v)}
                        allProducts={allProducts}
                        components={data.components}
                        setComponents={(v) => setData('components', v)}
                        inlineErrors={{ offerDateInvalid, priceInvalid, offerPriceInvalid }}
                    />
                    <div className="flex items-center justify-end gap-2 pt-2">
                        <Link href="/inventory/products" className="sn-btn">{t('Cancel')}</Link>
                        <button
                            type="submit"
                            className="sn-btn sn-btn-pri"
                            disabled={processing || !data.name.trim() || data.price === '' || hasInlineErrors}
                        >
                            <CheckCircle2 size={14} aria-hidden="true" />
                            <span>{t('Create Product')}</span>
                        </button>
                    </div>
                </form>
            </div>
        </AppLayout>
    );
}
