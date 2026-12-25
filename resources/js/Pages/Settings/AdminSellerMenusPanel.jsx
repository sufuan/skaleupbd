import { useEffect, useMemo, useState } from 'react';
import { router } from '@inertiajs/react';
import {
    CheckCircle2,
    LayoutGrid,
    RotateCcw,
    Search,
    SlidersHorizontal,
    Store,
} from 'lucide-react';
import { t } from '@/lib/i18n';

const MODULE_GROUPS = [
    {
        id: 'operations',
        title: 'Core Operations',
        desc: 'Daily order fulfillment, POS counter, warehouse, and customer chat.',
        items: ['Orders', 'POS', 'Delivery', 'Inventory', 'Messages', 'Purchase', 'Call Center', 'Work Inbox', 'Task & Follow-up'],
    },
    {
        id: 'growth',
        title: 'Growth & Storefront',
        desc: 'Online store, ad tracking, marketing campaigns, and customer directory.',
        items: ['Storefront', 'Customers', 'Marketing', 'Ads'],
    },
    {
        id: 'admin',
        title: 'Finance, Team & Billing',
        desc: 'Accounting, HR payroll, analytics reports, and point wallet billing.',
        items: ['Finance', 'HRM', 'Reports', 'Points & Billing'],
    },
];

const ALL_MODULES = MODULE_GROUPS.flatMap((g) => g.items);

/**
 * Platform Admin per-seller Sidebar Menu Access control (shadcn/ui, #411550).
 * Renamed from "Features & Menu" to "Seller Menu Access" for crystal clarity.
 */
export default function AdminSellerMenusPanel({ sellers = [] }) {
    const safeSellers = Array.isArray(sellers) ? sellers : [];
    const [query, setQuery] = useState('');
    const filteredSellers = useMemo(() => {
        const q = query.trim().toLowerCase();
        if (!q) return safeSellers;
        return safeSellers.filter((s) => (
            String(s.name || '').toLowerCase().includes(q)
            || String(s.public_id || '').toLowerCase().includes(q)
        ));
    }, [safeSellers, query]);

    const [selectedId, setSelectedId] = useState(() => safeSellers[0]?.id || 0);
    const activeSeller = safeSellers.find((s) => s.id === selectedId) || filteredSellers[0] || null;
    const [hidden, setHidden] = useState(() => (Array.isArray(activeSeller?.hidden) ? activeSeller.hidden : []));
    const [saving, setSaving] = useState(false);

    useEffect(() => {
        if (activeSeller && activeSeller.id !== selectedId) {
            setSelectedId(activeSeller.id);
        }
        setHidden(Array.isArray(activeSeller?.hidden) ? activeSeller.hidden : []);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [activeSeller?.id, JSON.stringify(activeSeller?.hidden || [])]);

    const toggleModule = (mod) => {
        setHidden((cur) => (cur.includes(mod) ? cur.filter((x) => x !== mod) : [...cur, mod]));
    };

    const visibleCount = ALL_MODULES.length - hidden.filter((m) => ALL_MODULES.includes(m)).length;

    const save = () => {
        if (!activeSeller) return;
        setSaving(true);
        router.post(
            '/admin/settings/seller-features-menu',
            { business_id: activeSeller.id, hidden },
            {
                preserveScroll: true,
                onFinish: () => setSaving(false),
            },
        );
    };

    return (
        <div className="sx-stack">
            <div className="card setx-card">
                <div className="sx-card-head">
                    <div className="sx-card-head-left">
                        <span className="sx-icon-box">
                            <SlidersHorizontal size={18} aria-hidden="true" />
                        </span>
                        <div>
                            <h3>{t('Seller Menu Access')}</h3>
                            <div className="card-sub">
                                {t('Choose a seller shop and turn individual sidebar modules on or off for that shop.')}
                            </div>
                        </div>
                    </div>
                    {activeSeller && (
                        <div style={{ display: 'flex', alignItems: 'center', gap: 8, flexWrap: 'wrap' }}>
                            <span className="sx-pill is-brand">
                                <Store size={12} aria-hidden="true" />
                                <span>{activeSeller.name}</span>
                            </span>
                            <span className="sx-pill is-ok">
                                <CheckCircle2 size={12} aria-hidden="true" />
                                <span>{visibleCount} / {ALL_MODULES.length} {t('Visible')}</span>
                            </span>
                        </div>
                    )}
                </div>

                {/* Shop Picker & Quick Actions */}
                <div className="sx-inline-panel" style={{ marginBottom: 18 }}>
                    <div className="sx-grid-2">
                        <div className="frow" style={{ marginBottom: 0 }}>
                            <label className="fl">{t('Search Seller Shop')}</label>
                            <div style={{ position: 'relative' }}>
                                <Search
                                    size={14}
                                    style={{ position: 'absolute', left: 11, top: '50%', transform: 'translateY(-50%)', color: 'var(--sx-fg-muted)' }}
                                    aria-hidden="true"
                                />
                                <input
                                    className="inp"
                                    style={{ paddingLeft: 32, width: '100%' }}
                                    placeholder={t('Filter by shop name or ID...')}
                                    value={query}
                                    onChange={(e) => setQuery(e.target.value)}
                                />
                            </div>
                        </div>
                        <div className="frow" style={{ marginBottom: 0 }}>
                            <label className="fl">{t('Active Seller Shop')}</label>
                            <select
                                className="inp"
                                value={activeSeller?.id || ''}
                                onChange={(e) => setSelectedId(Number(e.target.value))}
                            >
                                {filteredSellers.map((s) => (
                                    <option key={s.id} value={s.id}>
                                        {s.name} ({s.public_id || `#${s.id}`})
                                    </option>
                                ))}
                            </select>
                        </div>
                    </div>
                    {activeSeller && (
                        <div style={{ display: 'flex', alignItems: 'center', gap: 8, marginTop: 12, flexWrap: 'wrap' }}>
                            <button
                                type="button"
                                className="btn"
                                onClick={() => setHidden([])}
                                disabled={hidden.length === 0}
                            >
                                <LayoutGrid size={13} aria-hidden="true" />
                                <span>{t('Enable All Modules')}</span>
                            </button>
                            <button
                                type="button"
                                className="btn"
                                onClick={() => setHidden(Array.isArray(activeSeller?.hidden) ? activeSeller.hidden : [])}
                            >
                                <RotateCcw size={13} aria-hidden="true" />
                                <span>{t('Reset Unsaved')}</span>
                            </button>
                        </div>
                    )}
                </div>

                {!activeSeller ? (
                    <div className="sx-empty-box">
                        <Store size={22} aria-hidden="true" />
                        <div style={{ fontWeight: 600 }}>{t('No seller shops found')}</div>
                    </div>
                ) : (
                    <>
                        <div className="sx-stack" style={{ gap: 16 }}>
                            {MODULE_GROUPS.map((grp) => (
                                <div key={grp.id} className="sx-subcard">
                                    <div style={{ marginBottom: 12 }}>
                                        <div className="sx-subcard-title">{t(grp.title)}</div>
                                        <div className="sx-subcard-meta">{t(grp.desc)}</div>
                                    </div>
                                    <div className="sx-module-grid">
                                        {grp.items.map((m) => {
                                            const isVisible = !hidden.includes(m);
                                            return (
                                                <div
                                                    key={m}
                                                    className={`sx-module-tile ${isVisible ? 'is-on' : 'is-off'}`}
                                                    onClick={() => toggleModule(m)}
                                                >
                                                    <div style={{ minWidth: 0 }}>
                                                        <div className="sx-module-name">{t(m)}</div>
                                                        <div className="sx-module-state">
                                                            {isVisible ? t('Visible in sidebar') : t('Hidden')}
                                                        </div>
                                                    </div>
                                                    <button
                                                        type="button"
                                                        role="switch"
                                                        aria-checked={isVisible}
                                                        aria-label={`toggle ${m}`}
                                                        className={`switch ${isVisible ? 'on' : ''}`}
                                                        onClick={(e) => { e.stopPropagation(); toggleModule(m); }}
                                                    />
                                                </div>
                                            );
                                        })}
                                    </div>
                                </div>
                            ))}
                        </div>

                        <div className="setx-save">
                            <span className="sm mut">
                                {hidden.length === 0
                                    ? t('All modules are enabled for this seller.')
                                    : `${hidden.length} ${t('module(s) hidden for')} ${activeSeller.name}.`}
                            </span>
                            <span className="spacer" />
                            <button type="button" className="btn pri" disabled={saving} onClick={save}>
                                {saving ? t('Saving...') : t('Save Seller Menu')}
                            </button>
                        </div>
                    </>
                )}
            </div>
        </div>
    );
}
