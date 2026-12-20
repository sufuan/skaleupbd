import { Head, Link, router } from '@inertiajs/react';
import {
    Check,
    Copy,
    CopyPlus,
    Eye,
    FilePlus2,
    Paintbrush,
    Pause,
    Play,
    Trash2,
    X,
} from 'lucide-react';
import { useState } from 'react';
import { CustomerShopModal } from '@/Components/Storefront/StorefrontBuilderFrame';
import AppLayout from '@/Layouts/AppLayout';
import { t } from '@/lib/i18n';
import { toLocaleDigits } from '@/lib/money';
import { BUILDER_THEMES } from '@/lib/storefrontAdmin';

export default function Pages({ sf = {}, pages = [], shopName = '', themeColor = '', products = [], setup = null }) {
    const [creating, setCreating] = useState(false);
    const [name, setName] = useState('');
    const [template, setTemplate] = useState('noksha');
    const [busy, setBusy] = useState(false);
    const [copiedId, setCopiedId] = useState(null);
    const [deleteTarget, setDeleteTarget] = useState(null);
    const [previewPage, setPreviewPage] = useState(null);

    const list = Array.isArray(pages) ? pages : [];

    const createPage = (e) => {
        e.preventDefault();
        if (!name.trim()) return;
        setBusy(true);
        router.post('/storefront/pages', { name: name.trim(), template }, {
            onSuccess: (pg) => {
                if (!pg?.props?.flash?.error) {
                    setName('');
                    setCreating(false);
                }
            },
            onFinish: () => setBusy(false),
        });
    };

    const copyUrl = async (p) => {
        if (!p.url) return;
        try {
            await navigator.clipboard.writeText(p.url);
        } catch {
            // ignore
        }
        setCopiedId(p.id);
        setTimeout(() => setCopiedId(null), 1600);
    };

    const duplicatePage = (p) => {
        router.post(`/storefront/pages/${p.id}/duplicate`, {}, { preserveScroll: true });
    };

    const togglePause = (p) => {
        const isPaused = String(p.status || '').toLowerCase() === 'paused';
        router.post(`/storefront/pages/${p.id}/${isPaused ? 'resume' : 'pause'}`, {}, { preserveScroll: true });
    };

    const confirmDelete = () => {
        if (!deleteTarget) return;
        const target = deleteTarget;
        setDeleteTarget(null);
        router.delete(`/storefront/pages/${target.id}`, {
            preserveScroll: true,
            onSuccess: () => router.reload({ only: ['pages'], preserveScroll: true }),
        });
    };

    const statusBadge = (rawStatus) => {
        const st = String(rawStatus || 'draft').toLowerCase();
        if (st === 'live' || st === 'published') return { cls: 'sf-badge-ok', label: t('Live') };
        if (st === 'paused') return { cls: 'sf-badge-warn', label: t('Paused') };
        return { cls: 'sf-badge-neutral', label: t('Draft') };
    };

    return (
        <AppLayout>
            <Head title={t('My Pages')} />

            <div className="sf-page">
                <div className="sf-head">
                    <div>
                        <h1 className="sf-title">{t('My Pages')}</h1>
                        <p className="sf-sub">
                            {t('Manage your shop home page and promo landing pages. Click Edit on any page to customize it.')}
                        </p>
                    </div>
                    <div className="sf-head-actions">
                        <button
                            type="button"
                            className="sn-btn sn-btn-primary"
                            onClick={() => setCreating((v) => !v)}
                        >
                            <FilePlus2 size={15} strokeWidth={1.9} aria-hidden="true" />
                            <span>{t('Add Landing Page')}</span>
                        </button>
                    </div>
                </div>

                {creating && (
                    <section className="sn-card sf-section-card sf-create-panel">
                        <div className="sf-create-head">
                            <h2 className="sf-card-title">{t('Create a new storefront page')}</h2>
                            <button
                                type="button"
                                className="sn-btn sn-btn-ghost sn-btn-sm"
                                onClick={() => setCreating(false)}
                                aria-label={t('Close')}
                            >
                                <X size={15} strokeWidth={2} aria-hidden="true" />
                            </button>
                        </div>
                        <form onSubmit={createPage} className="sf-form-stack">
                            <div className="sf-field">
                                <label className="sf-lbl" htmlFor="new-page-name">{t('Page name')}</label>
                                <input
                                    id="new-page-name"
                                    className="sn-input"
                                    type="text"
                                    placeholder={t('e.g. Eid Collection, Flash Offer, Winter Combo')}
                                    value={name}
                                    onChange={(e) => setName(e.target.value)}
                                    required
                                    autoFocus
                                />
                            </div>
                            <div className="sf-field">
                                <span className="sf-lbl">{t('Starting theme')}</span>
                                <div className="sf-template-grid">
                                    {BUILDER_THEMES.map((tpl) => (
                                        <button
                                            key={tpl.id}
                                            type="button"
                                            className={`sf-template-opt ${template === tpl.id ? 'selected' : ''}`}
                                            onClick={() => setTemplate(tpl.id)}
                                        >
                                            <strong>{tpl.label}</strong>
                                            <span>{t(tpl.desc)}</span>
                                        </button>
                                    ))}
                                </div>
                            </div>
                            <div className="sf-btn-row">
                                <button type="submit" className="sn-btn sn-btn-primary" disabled={busy || !name.trim()}>
                                    {busy ? t('Creating...') : t('Create & edit page')}
                                </button>
                                <button type="button" className="sn-btn sn-btn-ghost" onClick={() => setCreating(false)}>
                                    {t('Cancel')}
                                </button>
                            </div>
                        </form>
                    </section>
                )}

                {list.length === 0 ? (
                    <section className="sn-card sf-empty-hero">
                        <div className="sf-empty-ic" aria-hidden="true">
                            <FilePlus2 size={26} strokeWidth={1.8} />
                        </div>
                        <h2>{t('No storefront pages yet')}</h2>
                        <p className="sf-muted">
                            {t('Create your home page or launch a product landing page in minutes.')}
                        </p>
                        <div className="sf-btn-row" style={{ justifyContent: 'center' }}>
                            <button type="button" className="sn-btn sn-btn-primary" onClick={() => setCreating(true)}>
                                <FilePlus2 size={15} strokeWidth={1.9} aria-hidden="true" />
                                <span>{t('Create first page')}</span>
                            </button>
                            <Link href="/storefront/wizard" className="sn-btn sn-btn-secondary">
                                {t('Open Builder Wizard')}
                            </Link>
                        </div>
                    </section>
                ) : (
                    <>
                        {/* Desktop Table */}
                        <div className="sn-card sf-table-card sf-desktop-only">
                            <div className="sf-table-wrap">
                                <table className="sf-table">
                                    <thead>
                                        <tr>
                                            <th>{t('Page')}</th>
                                            <th>{t('Theme')}</th>
                                            <th>{t('Status')}</th>
                                            <th className="num">{t('Views')}</th>
                                            <th className="num">{t('Orders')}</th>
                                            <th>{t('Updated')}</th>
                                            <th className="act">{t('Actions')}</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        {list.map((p) => {
                                            const badge = statusBadge(p.status);
                                            const isPaused = String(p.status || '').toLowerCase() === 'paused';
                                            return (
                                                <tr key={p.id}>
                                                    <td>
                                                        <div className="sf-cell-main">
                                                            <strong>{p.name}</strong>
                                                            {p.isRoot && <span className="sf-badge sf-badge-pri">{t('Home')}</span>}
                                                            {p.hasUnpublishedChanges && (
                                                                <span className="sf-badge sf-badge-warn">{t('Unpublished changes')}</span>
                                                            )}
                                                        </div>
                                                        <div className="sf-cell-sub" dir="ltr">
                                                            {p.url || `/${p.slug || ''}`}
                                                        </div>
                                                    </td>
                                                    <td style={{ textTransform: 'capitalize' }}>{p.template || 'noksha'}</td>
                                                    <td>
                                                        <span className={`sf-badge ${badge.cls}`}>{badge.label}</span>
                                                    </td>
                                                    <td className="num">{toLocaleDigits(Number(p.views || 0).toLocaleString('en-IN'))}</td>
                                                    <td className="num">{toLocaleDigits(Number(p.orders || 0).toLocaleString('en-IN'))}</td>
                                                    <td className="sf-muted sf-sm">{p.updated || p.publishedAt || '—'}</td>
                                                    <td className="act">
                                                        <div className="sf-row-actions">
                                                            <Link href={`/storefront/pages/${p.id}/edit`} className="sn-btn sn-btn-primary sn-btn-xs">
                                                                <Paintbrush size={13} strokeWidth={2} aria-hidden="true" />
                                                                <span>{t('Edit')}</span>
                                                            </Link>
                                                            <button
                                                                type="button"
                                                                className="sn-btn sn-btn-preview sn-btn-xs"
                                                                onClick={() => setPreviewPage(p)}
                                                                title={t('Preview')}
                                                            >
                                                                <Eye size={13} strokeWidth={2} aria-hidden="true" />
                                                                <span>{t('Preview')}</span>
                                                            </button>
                                                            <button
                                                                type="button"
                                                                className="sn-btn sn-btn-ghost sn-btn-xs"
                                                                onClick={() => copyUrl(p)}
                                                                title={t('Copy link')}
                                                            >
                                                                {copiedId === p.id ? <Check size={13} strokeWidth={2.2} aria-hidden="true" /> : <Copy size={13} strokeWidth={2} aria-hidden="true" />}
                                                            </button>
                                                            <button
                                                                type="button"
                                                                className="sn-btn sn-btn-ghost sn-btn-xs"
                                                                onClick={() => duplicatePage(p)}
                                                                title={t('Duplicate')}
                                                            >
                                                                <CopyPlus size={13} strokeWidth={2} aria-hidden="true" />
                                                            </button>
                                                            <button
                                                                type="button"
                                                                className="sn-btn sn-btn-ghost sn-btn-xs"
                                                                onClick={() => togglePause(p)}
                                                                title={isPaused ? t('Resume') : t('Pause')}
                                                            >
                                                                {isPaused ? <Play size={13} strokeWidth={2} aria-hidden="true" /> : <Pause size={13} strokeWidth={2} aria-hidden="true" />}
                                                            </button>
                                                            {!p.isRoot && (
                                                                <button
                                                                    type="button"
                                                                    className="sn-btn sn-btn-ghost sn-btn-xs sf-danger-icon"
                                                                    onClick={() => setDeleteTarget(p)}
                                                                    title={t('Delete')}
                                                                >
                                                                    <Trash2 size={13} strokeWidth={2} aria-hidden="true" />
                                                                </button>
                                                            )}
                                                        </div>
                                                    </td>
                                                </tr>
                                            );
                                        })}
                                    </tbody>
                                </table>
                            </div>
                        </div>

                        {/* Mobile Cards */}
                        <div className="sf-mobile-only sf-card-stack">
                            {list.map((p) => {
                                const badge = statusBadge(p.status);
                                const isPaused = String(p.status || '').toLowerCase() === 'paused';
                                return (
                                    <article key={p.id} className="sn-card sf-mobile-card">
                                        <div className="sf-mobile-card-top">
                                            <div>
                                                <div className="sf-cell-main">
                                                    <strong>{p.name}</strong>
                                                    {p.isRoot && <span className="sf-badge sf-badge-pri">{t('Home')}</span>}
                                                </div>
                                                <div className="sf-cell-sub" dir="ltr">{p.url || `/${p.slug || ''}`}</div>
                                            </div>
                                            <span className={`sf-badge ${badge.cls}`}>{badge.label}</span>
                                        </div>
                                        <div className="sf-mobile-meta">
                                            <span>{t('Views')}: <strong>{toLocaleDigits(p.views || 0)}</strong></span>
                                            <span>{t('Orders')}: <strong>{toLocaleDigits(p.orders || 0)}</strong></span>
                                            <span>{p.updated || '—'}</span>
                                        </div>
                                        <div className="sf-row-actions" style={{ marginTop: 10 }}>
                                            <Link href={`/storefront/pages/${p.id}/edit`} className="sn-btn sn-btn-primary sn-btn-xs">
                                                {t('Edit')}
                                            </Link>
                                            <button type="button" className="sn-btn sn-btn-preview sn-btn-xs" onClick={() => setPreviewPage(p)}>
                                                {t('Preview')}
                                            </button>
                                            <button type="button" className="sn-btn sn-btn-ghost sn-btn-xs" onClick={() => copyUrl(p)}>
                                                {copiedId === p.id ? t('Copied') : t('Copy')}
                                            </button>
                                            <button type="button" className="sn-btn sn-btn-ghost sn-btn-xs" onClick={() => duplicatePage(p)}>
                                                {t('Duplicate')}
                                            </button>
                                            <button type="button" className="sn-btn sn-btn-ghost sn-btn-xs" onClick={() => togglePause(p)}>
                                                {isPaused ? t('Resume') : t('Pause')}
                                            </button>
                                            {!p.isRoot && (
                                                <button type="button" className="sn-btn sn-btn-ghost sn-btn-xs sf-danger-icon" onClick={() => setDeleteTarget(p)}>
                                                    {t('Delete')}
                                                </button>
                                            )}
                                        </div>
                                    </article>
                                );
                            })}
                        </div>
                    </>
                )}
            </div>

            {deleteTarget && (
                <div className="sf-modal-backdrop" role="presentation" onClick={() => setDeleteTarget(null)}>
                    <div className="sf-dialog" role="dialog" aria-modal="true" aria-label={t('Delete page')} onClick={(e) => e.stopPropagation()}>
                        <div className="sf-dialog-head">
                            <h2>{t('Delete this page?')}</h2>
                            <button type="button" className="sn-btn sn-btn-ghost sn-btn-sm" onClick={() => setDeleteTarget(null)} aria-label={t('Close')}>
                                <X size={16} strokeWidth={2} aria-hidden="true" />
                            </button>
                        </div>
                        <div className="sf-dialog-body">
                            <p className="sf-muted" style={{ margin: 0 }}>
                                {t('Are you sure you want to delete ":name"? Links to this page will stop working.', { name: deleteTarget.name })}
                            </p>
                        </div>
                        <div className="sf-dialog-foot">
                            <button type="button" className="sn-btn sn-btn-ghost" onClick={() => setDeleteTarget(null)}>
                                {t('Cancel')}
                            </button>
                            <button type="button" className="sn-btn sn-btn-danger" onClick={confirmDelete}>
                                {t('Delete page')}
                            </button>
                        </div>
                    </div>
                </div>
            )}

            <CustomerShopModal
                open={Boolean(previewPage)}
                onClose={() => setPreviewPage(null)}
                storeName={shopName || sf.subdomain || ''}
                storeUrl={previewPage?.url || sf.subdomainUrl}
                slug={sf.subdomain || ''}
                themeColor={themeColor}
                products={products}
                design={previewPage?.design || null}
                setup={setup}
            />
        </AppLayout>
    );
}
