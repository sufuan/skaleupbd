import { Head, Link, router } from '@inertiajs/react';
import {
    Check,
    Copy,
    CopyPlus,
    ExternalLink,
    Eye,
    FilePlus2,
    Globe,
    Home as HomeIcon,
    LayoutTemplate,
    Link2,
    Paintbrush,
    Pause,
    Pencil,
    Play,
    ShoppingBag,
    Sparkles,
    Trash2,
    X,
} from 'lucide-react';
import { useState } from 'react';
import { CustomerShopModal } from '@/Components/Storefront/StorefrontBuilderFrame';
import AppLayout from '@/Layouts/AppLayout';
import { t } from '@/lib/i18n';
import { toLocaleDigits } from '@/lib/money';
import { BUILDER_THEMES } from '@/lib/storefrontAdmin';

const PAGE_TYPES = [
    {
        id: 'landing',
        label: 'Landing / Offer Page',
        desc: 'Promo hero, campaign offer, featured products & fast COD checkout.',
        icon: Sparkles,
    },
    {
        id: 'standard',
        label: 'Standard Page',
        desc: 'Contact Us, About Us, Delivery Policy or brand story page.',
        icon: LayoutTemplate,
    },
    {
        id: 'products',
        label: 'Product Showcase',
        desc: 'Clean catalog page highlighting a collection of inventory products.',
        icon: ShoppingBag,
    },
];

function slugify(str) {
    return String(str || '')
        .toLowerCase()
        .replace(/[^a-z0-9]+/g, '-')
        .replace(/^-+|-+$/g, '')
        .slice(0, 60);
}

export default function Pages({ sf = {}, pages = [], shopName = '', themeColor = '', products = [], setup = null }) {
    const [creating, setCreating] = useState(false);
    const [name, setName] = useState('');
    const [slug, setSlug] = useState('');
    const [slugTouched, setSlugTouched] = useState(false);
    const [pageType, setPageType] = useState('landing');
    const [template, setTemplate] = useState('noksha');
    const [busy, setBusy] = useState(false);

    const [editMetaTarget, setEditMetaTarget] = useState(null);
    const [editName, setEditName] = useState('');
    const [editSlug, setEditSlug] = useState('');
    const [metaSaving, setMetaSaving] = useState(false);

    const [copiedId, setCopiedId] = useState(null);
    const [deleteTarget, setDeleteTarget] = useState(null);
    const [previewPage, setPreviewPage] = useState(null);
    const [statusFilter, setStatusFilter] = useState('all');

    const list = Array.isArray(pages) ? pages : [];
    const filteredList = list.filter((p) => {
        if (statusFilter === 'all') return true;
        const st = String(p.status || 'draft').toLowerCase();
        if (statusFilter === 'live') return st === 'live' || st === 'published';
        return st === statusFilter;
    });
    const baseUrl = (sf.subdomainUrl || (sf.subdomain ? `https://${sf.subdomain}.scalenowbd.com` : 'https://yourshop.scalenowbd.com')).replace(/\/$/, '');

    const onNameChange = (val) => {
        setName(val);
        if (!slugTouched) {
            setSlug(slugify(val));
        }
    };

    const createPage = (e) => {
        e.preventDefault();
        if (!name.trim()) return;
        setBusy(true);
        router.post('/storefront/pages', {
            name: name.trim(),
            slug: slug.trim() || null,
            page_type: pageType,
            template,
        }, {
            onSuccess: (pg) => {
                if (!pg?.props?.flash?.error) {
                    setName('');
                    setSlug('');
                    setSlugTouched(false);
                    setCreating(false);
                }
            },
            onFinish: () => setBusy(false),
        });
    };

    const openEditMeta = (p) => {
        setEditMetaTarget(p);
        setEditName(p.name || '');
        setEditSlug(p.slug || '');
    };

    const saveEditMeta = (e) => {
        e.preventDefault();
        if (!editMetaTarget || !editName.trim()) return;
        setMetaSaving(true);
        router.patch(`/storefront/pages/${editMetaTarget.id}/meta`, {
            name: editName.trim(),
            ...(editMetaTarget.isRoot ? {} : { slug: editSlug.trim() }),
        }, {
            preserveScroll: true,
            onSuccess: (pg) => {
                if (!pg?.props?.flash?.error) setEditMetaTarget(null);
            },
            onFinish: () => setMetaSaving(false),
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

    const liveCount = list.filter((p) => ['live', 'published'].includes(String(p.status || '').toLowerCase())).length;
    const draftCount = list.filter((p) => String(p.status || 'draft').toLowerCase() === 'draft').length;
    const totalViews = list.reduce((sum, p) => sum + Number(p.views || 0), 0);
    const homePage = list.find((p) => p.isRoot);

    return (
        <AppLayout>
            <Head title={t('Pages & Store Editor')} />

            <div className="sf-page">
                {/* Header */}
                <div className="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
                    <div className="min-w-0 flex-1 max-w-2xl">
                        <h1 className="sf-title">{t('Pages & Store Editor')}</h1>
                        <p className="sf-sub !mt-1">
                            {t('Manage your Home Storefront, campaign landing pages, and custom pages with editable URLs and Gemini AI.')}
                        </p>
                    </div>
                    <div className="flex items-center gap-2 shrink-0 flex-wrap">
                        {homePage && (
                            <Link href={`/storefront/pages/${homePage.id}/edit`} className="sn-btn sn-btn-secondary">
                                <Paintbrush size={14} strokeWidth={1.9} aria-hidden="true" />
                                <span>{t('Edit Home Store')}</span>
                            </Link>
                        )}
                        <button
                            type="button"
                            className="sn-btn sn-btn-primary"
                            onClick={() => setCreating((v) => !v)}
                        >
                            <FilePlus2 size={15} strokeWidth={1.9} aria-hidden="true" />
                            <span>{t('Create New Page')}</span>
                        </button>
                    </div>
                </div>

                {/* KPI Summary Row */}
                <div className="grid grid-cols-2 lg:grid-cols-4 gap-3">
                    <div className="sn-card !p-4 flex items-center gap-3">
                        <div className="w-10 h-10 rounded-xl shrink-0 flex items-center justify-center bg-[#f4eef8] text-[#411550]">
                            <LayoutTemplate size={18} aria-hidden="true" />
                        </div>
                        <div className="min-w-0">
                            <div className="text-[12px] text-[var(--mut)] font-medium truncate">{t('Total Pages')}</div>
                            <div className="text-[21px] font-bold leading-tight sn-num">{toLocaleDigits(list.length)}</div>
                        </div>
                    </div>
                    <div className="sn-card !p-4 flex items-center gap-3">
                        <div className="w-10 h-10 rounded-xl shrink-0 flex items-center justify-center bg-emerald-50 text-emerald-700">
                            <Globe size={18} aria-hidden="true" />
                        </div>
                        <div className="min-w-0">
                            <div className="text-[12px] text-[var(--mut)] font-medium truncate">{t('Live Pages')}</div>
                            <div className="text-[21px] font-bold leading-tight sn-num">{toLocaleDigits(liveCount)}</div>
                        </div>
                    </div>
                    <div className="sn-card !p-4 flex items-center gap-3">
                        <div className="w-10 h-10 rounded-xl shrink-0 flex items-center justify-center bg-amber-50 text-amber-600">
                            <FilePlus2 size={18} aria-hidden="true" />
                        </div>
                        <div className="min-w-0">
                            <div className="text-[12px] text-[var(--mut)] font-medium truncate">{t('Drafts')}</div>
                            <div className="text-[21px] font-bold leading-tight sn-num">{toLocaleDigits(draftCount)}</div>
                        </div>
                    </div>
                    <div className="sn-card !p-4 flex items-center gap-3">
                        <div className="w-10 h-10 rounded-xl shrink-0 flex items-center justify-center bg-zinc-100 text-zinc-700">
                            <Eye size={18} aria-hidden="true" />
                        </div>
                        <div className="min-w-0">
                            <div className="text-[12px] text-[var(--mut)] font-medium truncate">{t('Total Page Views')}</div>
                            <div className="text-[21px] font-bold leading-tight sn-num">{toLocaleDigits(totalViews.toLocaleString('en-IN'))}</div>
                        </div>
                    </div>
                </div>

                {/* Create New Page Form */}
                {creating && (
                    <section className="sn-card sf-section-card sf-create-panel mb-4">
                        <div className="sf-create-head">
                            <div>
                                <h2 className="sf-card-title">{t('Create a New Storefront Page')}</h2>
                                <p className="text-[12.5px] text-[var(--mut)] m-0">
                                    {t('Every page gets its own public link and opens directly in the Visual & AI Editor.')}
                                </p>
                            </div>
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
                            <div className="grid grid-cols-1 md:grid-cols-2 gap-3.5">
                                <div className="sf-field">
                                    <label className="sf-lbl" htmlFor="new-page-name">{t('Page Name')}</label>
                                    <input
                                        id="new-page-name"
                                        className="sn-input"
                                        type="text"
                                        placeholder={t('e.g. Eid Panjabi Offer, Contact Us, Winter Sale')}
                                        value={name}
                                        onChange={(e) => onNameChange(e.target.value)}
                                        required
                                        autoFocus
                                    />
                                </div>
                                <div className="sf-field">
                                    <label className="sf-lbl" htmlFor="new-page-slug">{t('Custom Page URL (Editable)')}</label>
                                    <div className="flex items-center rounded-lg border border-[var(--line)] bg-[var(--card)] overflow-hidden focus-within:border-[#411550]">
                                        <span className="px-2.5 py-2 text-[12px] text-[var(--mut)] bg-[var(--track-bg)] border-r border-[var(--line)] whitespace-nowrap" dir="ltr">
                                            /
                                        </span>
                                        <input
                                            id="new-page-slug"
                                            className="flex-1 min-w-0 px-2.5 py-2 text-[13px] bg-transparent border-0 outline-none text-[var(--ink)]"
                                            type="text"
                                            dir="ltr"
                                            placeholder="eid-panjabi-offer"
                                            value={slug}
                                            onChange={(e) => {
                                                setSlugTouched(true);
                                                setSlug(e.target.value.toLowerCase().replace(/[^a-z0-9-]/g, ''));
                                            }}
                                        />
                                    </div>
                                    <div className="text-[11.5px] text-[var(--mut)] mt-1" dir="ltr">
                                        {baseUrl}/{slug || 'auto-url'}
                                    </div>
                                </div>
                            </div>

                            <div className="sf-field">
                                <span className="sf-lbl">{t('Page Type')}</span>
                                <div className="grid grid-cols-1 md:grid-cols-3 gap-2.5">
                                    {PAGE_TYPES.map((pt) => {
                                        const Icon = pt.icon;
                                        const active = pageType === pt.id;
                                        return (
                                            <button
                                                key={pt.id}
                                                type="button"
                                                onClick={() => setPageType(pt.id)}
                                                className={`text-left rounded-xl border p-3 transition-all cursor-pointer ${
                                                    active
                                                        ? 'border-[#411550] bg-[#f4eef8]/65 ring-1 ring-[#411550]/20'
                                                        : 'border-[var(--line)] bg-[var(--card)] hover:border-zinc-300'
                                                }`}
                                            >
                                                <div className="flex items-center gap-2 font-semibold text-[13px] text-[var(--ink)]">
                                                    <Icon size={15} className="text-[#411550]" aria-hidden="true" />
                                                    <span>{t(pt.label)}</span>
                                                </div>
                                                <div className="text-[11.5px] text-[var(--mut)] mt-1">{t(pt.desc)}</div>
                                            </button>
                                        );
                                    })}
                                </div>
                            </div>

                            <div className="sf-field">
                                <span className="sf-lbl">{t('Starting Theme')}</span>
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
                                    {busy ? t('Creating...') : t('Create & Open in Editor')}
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
                            {t('Create your home storefront or launch a custom landing page in minutes.')}
                        </p>
                        <div className="sf-btn-row" style={{ justifyContent: 'center' }}>
                            <button type="button" className="sn-btn sn-btn-primary" onClick={() => setCreating(true)}>
                                <FilePlus2 size={15} strokeWidth={1.9} aria-hidden="true" />
                                <span>{t('Create First Page')}</span>
                            </button>
                            <Link href="/storefront/wizard" className="sn-btn sn-btn-secondary">
                                {t('Open 7-Step Wizard')}
                            </Link>
                        </div>
                    </section>
                ) : (
                    <>
                        {/* Desktop Unified Pages Table */}
                        <div className="sn-card sf-table-card hidden md:block">
                            <div className="flex items-center justify-between gap-3 px-4 py-3 border-b border-[var(--line)]">
                                <div className="flex items-center gap-2">
                                    <h2 className="text-[14px] font-semibold text-[var(--ink)] m-0">{t('Storefront Pages')}</h2>
                                    <span className="inline-flex items-center justify-center rounded-full bg-[#f4eef8] text-[#411550] text-[11px] font-semibold px-2 py-0.5 sn-num">
                                        {toLocaleDigits(filteredList.length)}
                                    </span>
                                </div>
                                <div className="flex items-center gap-1.5">
                                    {[
                                        { id: 'all', label: t('All') },
                                        { id: 'live', label: t('Live') },
                                        { id: 'draft', label: t('Draft') },
                                        { id: 'paused', label: t('Paused') },
                                    ].map((tab) => (
                                        <button
                                            key={tab.id}
                                            type="button"
                                            onClick={() => setStatusFilter(tab.id)}
                                            className={`px-2.5 py-1 rounded-md text-[12px] font-medium transition-colors cursor-pointer ${
                                                statusFilter === tab.id
                                                    ? 'bg-[#411550] text-white'
                                                    : 'bg-transparent text-[var(--mut)] hover:bg-[var(--track-bg)] hover:text-[var(--ink)]'
                                            }`}
                                        >
                                            {tab.label}
                                        </button>
                                    ))}
                                </div>
                            </div>
                            <div className="overflow-x-auto">
                                <table className="w-full table-fixed border-collapse text-left">
                                    <colgroup>
                                        <col className="w-[30%]" />
                                        <col className="w-[8%]" />
                                        <col className="w-[9%]" />
                                        <col className="w-[9%]" />
                                        <col className="w-[13%]" />
                                        <col className="w-[31%]" />
                                    </colgroup>
                                    <thead>
                                        <tr className="border-b border-[var(--line)] bg-[var(--track-bg)]/50 text-[11px] font-semibold uppercase tracking-wide text-[var(--mut)]">
                                            <th className="px-4 py-2.5">{t('Page & Public URL')}</th>
                                            <th className="px-2.5 py-2.5">{t('Theme')}</th>
                                            <th className="px-2.5 py-2.5">{t('Status')}</th>
                                            <th className="px-2.5 py-2.5 text-right">{t('Stats')}</th>
                                            <th className="px-2.5 py-2.5">{t('Updated')}</th>
                                            <th className="px-4 py-2.5 text-right">{t('Actions')}</th>
                                        </tr>
                                    </thead>
                                    <tbody className="divide-y divide-[var(--line)] text-[13px]">
                                        {filteredList.length === 0 ? (
                                            <tr>
                                                <td colSpan={6} className="px-4 py-8 text-center text-[13px] text-[var(--mut)]">
                                                    {t('No pages match this filter.')}
                                                </td>
                                            </tr>
                                        ) : filteredList.map((p) => {
                                            const badge = statusBadge(p.status);
                                            const rawSt = String(p.status || '').toLowerCase();
                                            const isLive = rawSt === 'live' || rawSt === 'published';
                                            const isPaused = rawSt === 'paused';
                                            const canPauseToggle = isLive || isPaused;
                                            return (
                                                <tr key={p.id} className="hover:bg-[var(--track-bg)]/35 transition-colors align-middle">
                                                    <td className="px-4 py-3.5">
                                                        <div className="flex items-center gap-1.5 min-w-0">
                                                            {p.isRoot && <HomeIcon size={13} className="text-[#411550] shrink-0" aria-hidden="true" />}
                                                            <strong className="font-semibold text-[var(--ink)] truncate">{p.name}</strong>
                                                            {p.isRoot && <span className="sf-badge sf-badge-pri shrink-0">{t('Home')}</span>}
                                                            {p.hasUnpublishedChanges && (
                                                                <span className="sf-badge sf-badge-warn shrink-0">{t('Unsaved')}</span>
                                                            )}
                                                        </div>
                                                        <div
                                                            className="mt-1 flex items-center gap-1 text-[11.5px] text-[var(--mut)] min-w-0"
                                                            dir="ltr"
                                                            title={p.url || `/${p.slug || ''}`}
                                                        >
                                                            <Link2 size={11} className="shrink-0" aria-hidden="true" />
                                                            {isLive && p.url ? (
                                                                <a
                                                                    href={p.url}
                                                                    target="_blank"
                                                                    rel="noreferrer"
                                                                    className="truncate hover:text-[#411550] hover:underline"
                                                                >
                                                                    {p.url}
                                                                </a>
                                                            ) : (
                                                                <span className="truncate">{p.url || `/${p.slug || ''}`}</span>
                                                            )}
                                                        </div>
                                                    </td>
                                                    <td className="px-2.5 py-3.5 capitalize text-[12.5px] text-[var(--ink)] truncate">
                                                        {p.template || 'noksha'}
                                                    </td>
                                                    <td className="px-2.5 py-3.5">
                                                        <span className={`sf-badge ${badge.cls}`}>{badge.label}</span>
                                                    </td>
                                                    <td className="px-2.5 py-3.5 text-right text-[12px] text-[var(--mut)] leading-snug">
                                                        <div><strong className="text-[var(--ink)] sn-num">{toLocaleDigits(Number(p.views || 0).toLocaleString('en-IN'))}</strong> {t('views')}</div>
                                                        <div><strong className="text-[var(--ink)] sn-num">{toLocaleDigits(Number(p.orders || 0).toLocaleString('en-IN'))}</strong> {t('orders')}</div>
                                                    </td>
                                                    <td className="px-2.5 py-3.5 text-[12px] text-[var(--mut)] leading-snug">
                                                        {p.updated || p.publishedAt || '-'}
                                                    </td>
                                                    <td className="px-4 py-3.5">
                                                        <div className="flex items-center justify-end gap-1">
                                                            <Link
                                                                href={`/storefront/pages/${p.id}/edit`}
                                                                className="inline-flex items-center justify-center gap-1.5 h-8 px-3 rounded-lg bg-[#411550] text-white text-[12px] font-semibold hover:bg-[#531b66] transition-colors shrink-0"
                                                            >
                                                                <Paintbrush size={12} strokeWidth={2} aria-hidden="true" />
                                                                <span>{t('Edit')}</span>
                                                            </Link>
                                                            {isLive && p.url ? (
                                                                <a
                                                                    href={p.url}
                                                                    target="_blank"
                                                                    rel="noreferrer"
                                                                    className="inline-flex items-center justify-center w-8 h-8 rounded-lg border border-[var(--line)] bg-[var(--card)] text-[var(--ink)] hover:border-[#411550]/40 hover:text-[#411550] transition-colors shrink-0"
                                                                    title={t('Visit Live Page')}
                                                                    aria-label={t('Visit Live Page')}
                                                                >
                                                                    <ExternalLink size={13} strokeWidth={2} aria-hidden="true" />
                                                                </a>
                                                            ) : (
                                                                <button
                                                                    type="button"
                                                                    className="inline-flex items-center justify-center w-8 h-8 rounded-lg border border-[var(--line)] bg-[var(--card)] text-[var(--ink)] hover:border-[#411550]/40 hover:text-[#411550] transition-colors shrink-0 cursor-pointer"
                                                                    onClick={() => setPreviewPage(p)}
                                                                    title={t('Preview')}
                                                                    aria-label={t('Preview')}
                                                                >
                                                                    <Eye size={13} strokeWidth={2} aria-hidden="true" />
                                                                </button>
                                                            )}
                                                            <button
                                                                type="button"
                                                                className="inline-flex items-center justify-center w-8 h-8 rounded-lg border border-transparent text-[var(--mut)] hover:bg-[var(--track-bg)] hover:text-[var(--ink)] transition-colors shrink-0 cursor-pointer"
                                                                onClick={() => openEditMeta(p)}
                                                                title={t('Rename / Edit URL')}
                                                                aria-label={t('Rename / Edit URL')}
                                                            >
                                                                <Pencil size={13} strokeWidth={2} aria-hidden="true" />
                                                            </button>
                                                            <button
                                                                type="button"
                                                                className="inline-flex items-center justify-center w-8 h-8 rounded-lg border border-transparent text-[var(--mut)] hover:bg-[var(--track-bg)] hover:text-[var(--ink)] transition-colors shrink-0 cursor-pointer"
                                                                onClick={() => copyUrl(p)}
                                                                title={t('Copy link')}
                                                                aria-label={t('Copy link')}
                                                            >
                                                                {copiedId === p.id ? <Check size={13} strokeWidth={2.2} className="text-emerald-600" aria-hidden="true" /> : <Copy size={13} strokeWidth={2} aria-hidden="true" />}
                                                            </button>
                                                            <button
                                                                type="button"
                                                                className="inline-flex items-center justify-center w-8 h-8 rounded-lg border border-transparent text-[var(--mut)] hover:bg-[var(--track-bg)] hover:text-[var(--ink)] transition-colors shrink-0 cursor-pointer"
                                                                onClick={() => duplicatePage(p)}
                                                                title={t('Duplicate')}
                                                                aria-label={t('Duplicate')}
                                                            >
                                                                <CopyPlus size={13} strokeWidth={2} aria-hidden="true" />
                                                            </button>
                                                            {canPauseToggle ? (
                                                                <button
                                                                    type="button"
                                                                    className="inline-flex items-center justify-center w-8 h-8 rounded-lg border border-transparent text-[var(--mut)] hover:bg-[var(--track-bg)] hover:text-[var(--ink)] transition-colors shrink-0 cursor-pointer"
                                                                    onClick={() => togglePause(p)}
                                                                    title={isPaused ? t('Resume') : t('Pause')}
                                                                    aria-label={isPaused ? t('Resume') : t('Pause')}
                                                                >
                                                                    {isPaused ? <Play size={13} strokeWidth={2} className="text-emerald-600" aria-hidden="true" /> : <Pause size={13} strokeWidth={2} aria-hidden="true" />}
                                                                </button>
                                                            ) : (
                                                                <span className="inline-block w-8 h-8 shrink-0" aria-hidden="true" />
                                                            )}
                                                            {!p.isRoot ? (
                                                                <button
                                                                    type="button"
                                                                    className="inline-flex items-center justify-center w-8 h-8 rounded-lg border border-transparent text-red-600 hover:bg-red-50 transition-colors shrink-0 cursor-pointer"
                                                                    onClick={() => setDeleteTarget(p)}
                                                                    title={t('Delete')}
                                                                    aria-label={t('Delete')}
                                                                >
                                                                    <Trash2 size={13} strokeWidth={2} aria-hidden="true" />
                                                                </button>
                                                            ) : (
                                                                <span className="inline-block w-8 h-8 shrink-0" aria-hidden="true" />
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

                        {/* Mobile Card List */}
                        <div className="flex flex-col gap-3 md:hidden">
                            {filteredList.map((p) => {
                                const badge = statusBadge(p.status);
                                return (
                                    <div key={p.id} className="sn-card !p-4">
                                        <div className="flex items-start justify-between gap-2 mb-1">
                                            <div className="font-semibold text-[14.5px]">{p.name}</div>
                                            <span className={`sf-badge ${badge.cls}`}>{badge.label}</span>
                                        </div>
                                        <div className="text-[12px] text-[var(--mut)] mb-3 break-all" dir="ltr">
                                            {p.url || `/${p.slug || ''}`}
                                        </div>
                                        <div className="flex flex-wrap gap-2">
                                            <Link href={`/storefront/pages/${p.id}/edit`} className="sn-btn sn-btn-primary sn-btn-sm">
                                                <Paintbrush size={13} aria-hidden="true" />
                                                <span>{t('Edit Design')}</span>
                                            </Link>
                                            <button type="button" className="sn-btn sn-btn-secondary sn-btn-sm" onClick={() => openEditMeta(p)}>
                                                <Pencil size={13} aria-hidden="true" />
                                                <span>{t('URL')}</span>
                                            </button>
                                            <button type="button" className="sn-btn sn-btn-ghost sn-btn-sm" onClick={() => copyUrl(p)}>
                                                {copiedId === p.id ? <Check size={13} aria-hidden="true" /> : <Copy size={13} aria-hidden="true" />}
                                            </button>
                                        </div>
                                    </div>
                                );
                            })}
                        </div>
                    </>
                )}

                {/* Rename / Edit Custom URL Modal */}
                {editMetaTarget && (
                    <div className="sf-modal-backdrop" role="presentation" onClick={() => setEditMetaTarget(null)}>
                        <div className="sn-card !p-5 w-full max-w-[460px]" role="dialog" aria-modal="true" onClick={(e) => e.stopPropagation()}>
                            <div className="flex items-center justify-between gap-2 mb-3">
                                <h3 className="text-[16px] font-bold m-0">{t('Rename Page & Custom URL')}</h3>
                                <button type="button" className="sn-btn sn-btn-ghost sn-btn-xs" onClick={() => setEditMetaTarget(null)}>
                                    <X size={15} aria-hidden="true" />
                                </button>
                            </div>
                            <form onSubmit={saveEditMeta} className="sf-form-stack">
                                <div className="sf-field">
                                    <label className="sf-lbl">{t('Page Name')}</label>
                                    <input
                                        className="sn-input"
                                        value={editName}
                                        onChange={(e) => setEditName(e.target.value)}
                                        required
                                    />
                                </div>
                                {!editMetaTarget.isRoot && (
                                    <div className="sf-field">
                                        <label className="sf-lbl">{t('Custom URL Slug')}</label>
                                        <div className="flex items-center rounded-lg border border-[var(--line)] bg-[var(--card)] overflow-hidden">
                                            <span className="px-2.5 py-2 text-[12px] text-[var(--mut)] bg-[var(--track-bg)] border-r border-[var(--line)]" dir="ltr">/</span>
                                            <input
                                                className="flex-1 min-w-0 px-2.5 py-2 text-[13px] bg-transparent border-0 outline-none"
                                                dir="ltr"
                                                value={editSlug}
                                                onChange={(e) => setEditSlug(e.target.value.toLowerCase().replace(/[^a-z0-9-]/g, ''))}
                                                required
                                            />
                                        </div>
                                        <div className="text-[11.5px] text-[var(--mut)] mt-1" dir="ltr">
                                            {baseUrl}/{editSlug}
                                        </div>
                                    </div>
                                )}
                                <div className="flex justify-end gap-2 mt-2">
                                    <button type="button" className="sn-btn sn-btn-ghost" onClick={() => setEditMetaTarget(null)}>
                                        {t('Cancel')}
                                    </button>
                                    <button type="submit" className="sn-btn sn-btn-primary" disabled={metaSaving}>
                                        {metaSaving ? t('Saving...') : t('Save Changes')}
                                    </button>
                                </div>
                            </form>
                        </div>
                    </div>
                )}

                {/* Delete Confirm Modal */}
                {deleteTarget && (
                    <div className="sf-modal-backdrop" role="presentation" onClick={() => setDeleteTarget(null)}>
                        <div className="sn-card !p-5 w-full max-w-[420px]" role="dialog" aria-modal="true" onClick={(e) => e.stopPropagation()}>
                            <h3 className="text-[16px] font-bold mb-2">{t('Delete page')}?</h3>
                            <p className="text-[13px] text-[var(--mut)] mb-4">
                                <strong>{deleteTarget.name}</strong> {t('will be removed from your storefront. Existing orders stay safe.')}
                            </p>
                            <div className="flex justify-end gap-2">
                                <button type="button" className="sn-btn sn-btn-ghost" onClick={() => setDeleteTarget(null)}>
                                    {t('Cancel')}
                                </button>
                                <button type="button" className="sn-btn sn-btn-primary" style={{ background: '#dc2626' }} onClick={confirmDelete}>
                                    {t('Delete Page')}
                                </button>
                            </div>
                        </div>
                    </div>
                )}

                <CustomerShopModal
                    open={Boolean(previewPage)}
                    onClose={() => setPreviewPage(null)}
                    storeName={shopName || sf.subdomain || ''}
                    storeUrl={previewPage?.url || sf.subdomainUrl || ''}
                    slug={sf.subdomain || ''}
                    themeColor={themeColor || '#411550'}
                    products={products}
                    setup={setup}
                    design={previewPage?.design || null}
                    previewUrl={previewPage?.id ? `/storefront/pages/${previewPage.id}/preview` : null}
                />
            </div>
        </AppLayout>
    );
}
