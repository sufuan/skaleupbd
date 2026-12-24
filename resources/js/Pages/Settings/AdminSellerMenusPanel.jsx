import { useEffect, useMemo, useState } from 'react';
import { router } from '@inertiajs/react';
import { Search, Store } from 'lucide-react';
import { t } from '@/lib/i18n';

const SHOP_MODULES = [
    'Orders',
    'POS',
    'Delivery',
    'Inventory',
    'Messages',
    'Purchase',
    'Task & Follow-up',
    'Call Center',
    'Work Inbox',
    'Ads',
    'Marketing',
    'Customers',
    'Storefront',
    'HRM',
    'Finance',
    'Reports',
    'Points & Billing',
];

/**
 * Platform Admin per-seller Features & Menu visibility manager (Step 4, Note 19).
 * Admin selects any seller shop and chooses which sidebar modules are enabled or hidden.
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
        <div className="card setx-card">
            <div style={{ display: 'flex', alignItems: 'flex-start', justifyContent: 'space-between', gap: 12, flexWrap: 'wrap', marginBottom: 14 }}>
                <div>
                    <h3 style={{ margin: 0 }}>{t('Seller Features & Sidebar Menu')}</h3>
                    <div className="card-sub" style={{ marginBottom: 0 }}>
                        {t('Select an individual seller shop to turn specific sidebar modules on or off for that shop only.')}
                    </div>
                </div>
                {activeSeller && (
                    <span className="setx-status-dot is-ok">
                        <Store size={12} aria-hidden="true" />
                        <span>{activeSeller.name}</span>
                    </span>
                )}
            </div>

            <div className="setx-form2" style={{ marginBottom: 14 }}>
                <div className="frow">
                    <label className="fl">{t('Filter sellers')}</label>
                    <div style={{ position: 'relative' }}>
                        <Search size={14} style={{ position: 'absolute', left: 10, top: '50%', transform: 'translateY(-50%)', color: 'var(--mut)' }} aria-hidden="true" />
                        <input
                            className="inp"
                            style={{ paddingLeft: 30, width: '100%' }}
                            placeholder={t('Search seller by shop name or ID...')}
                            value={query}
                            onChange={(e) => setQuery(e.target.value)}
                        />
                    </div>
                </div>
                <div className="frow">
                    <label className="fl">{t('Selected Seller Shop')}</label>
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

            {!activeSeller ? (
                <div className="sm mut">{t('No seller shops found.')}</div>
            ) : (
                <>
                    <div>
                        {SHOP_MODULES.map((m) => {
                            const isHidden = hidden.includes(m);
                            return (
                                <div className="conn-row" key={m}>
                                    <div style={{ flex: 1 }}>
                                        <div className="b">{t(m)}</div>
                                        <div className="sm mut">
                                            {isHidden ? t('Hidden from this seller sidebar') : t('Visible in this seller sidebar')}
                                        </div>
                                    </div>
                                    <button
                                        type="button"
                                        className={`switch ${isHidden ? '' : 'on'}`}
                                        aria-label={`toggle ${m}`}
                                        onClick={() => toggleModule(m)}
                                    />
                                </div>
                            );
                        })}
                    </div>

                    <div className="setx-save">
                        <span className="sm mut">
                            {hidden.length === 0
                                ? t('All modules visible for this seller')
                                : `${hidden.length} ${t('module(s) hidden for this seller')}`}
                        </span>
                        <span className="spacer" />
                        <button type="button" className="btn pri" disabled={saving} onClick={save}>
                            {saving ? t('Saving...') : t('Save Seller Menu')}
                        </button>
                    </div>
                </>
            )}
        </div>
    );
}
