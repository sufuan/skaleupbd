import { router } from '@inertiajs/react';
import { useMemo, useState } from 'react';

/**
 * Simulation toolbar — simulation.scalenowbd.com ONLY.
 *
 * Loaded by dynamic import from app.jsx only when the server shares
 * a `simulation` prop (SIMULATION_MODE=true). Production never
 * downloads this chunk and no redesign page or CSS is touched: this
 * is a fixed overlay in its own React root, styled like the AI
 * Studio preview bar it replaces.
 *
 * Honest behaviour (real Laravel app, real database — see
 * docs/simulation-deployment.md for the full table):
 * - Admin/Seller, Seller stage, Case and State switch the signed-in
 *   SEEDED TEST ACCOUNT (real auth, real gates, real dummy data).
 *   State: Full = full demo shop, Zero = zero-points shop,
 *   Empty = store-ready shop with no orders/products.
 * - The page picker lists real parameter-less GET routes; pages
 *   that need an id are opened from their list pages.
 * - View-as uses the real admin view-as-seller endpoints.
 * - Phone / Sim Incoming are DISABLED: the preview faked them by
 *   swapping lib/phone for a mock at build time. This simulation
 *   runs the production build with PBX off, so there is no fake
 *   call popup pretending to be real.
 */

const bar = {
    position: 'fixed', zIndex: 9999, right: 86, bottom: 10,
    background: '#411550', color: '#fff', borderRadius: 10,
    boxShadow: '0 8px 24px rgba(28, 8, 35, 0.35)',
    font: '12px/1.3 "Plus Jakarta Sans", system-ui, sans-serif',
    maxWidth: 'calc(100vw - 98px)',
};
const btn = {
    background: 'rgba(255,255,255,0.14)', color: '#fff', border: 'none',
    borderRadius: 6, padding: '3px 7px', cursor: 'pointer', fontWeight: 600, fontSize: 11,
};
const sel = (color = '#fff') => ({
    background: '#2A0D35', color, border: '1px solid rgba(255,255,255,0.25)',
    borderRadius: 6, padding: '3px 6px', fontSize: 11, fontWeight: 600,
});

function post(url, data = {}) {
    // Full reload after the switch so this overlay re-reads the new
    // account from fresh server props.
    router.post(url, data, { onSuccess: () => window.location.reload() });
}

export default function SimulationToolbar({ simulation, viewAs }) {
    const [open, setOpen] = useState(true);
    const [filter, setFilter] = useState('');
    const current = simulation.current;
    const panel = current === 'admin' && !viewAs ? 'admin' : 'seller';
    const pages = simulation.pages[panel] || [];
    const path = window.location.pathname;
    const filtered = useMemo(() => {
        const q = filter.trim().toLowerCase();
        return q ? pages.filter((p) => p.toLowerCase().includes(q)) : pages;
    }, [pages, filter]);
    const idx = pages.indexOf(path);
    const step = (d) => {
        const list = filtered.length ? filtered : pages;
        if (!list.length) return;
        const i = list.indexOf(path);
        window.location.href = list[i < 0 ? 0 : (i + d + list.length) % list.length];
    };
    const switchTo = (account) => { if (account !== current) post('/simulation/switch', { account }); };
    const state = current === 'zero' ? 'zero' : current === 'builder' ? 'empty' : 'full';

    return (
        <div data-simulation-bar="1" style={{ ...bar, padding: open ? '8px 10px' : '6px 10px' }}>
            <div style={{ display: 'flex', alignItems: 'center', gap: 6, flexWrap: 'wrap' }}>
                <button type="button" style={btn} onClick={() => setOpen((v) => !v)} title="Toggle simulation toolbar">
                    {open ? 'Hide' : `Simulation · ${panel === 'admin' ? 'Admin' : 'Seller'} (${idx >= 0 ? idx + 1 : '–'}/${pages.length})`}
                </button>
                {open && (
                    <>
                        <span style={{ fontWeight: 800, fontSize: 10.5, color: '#fde68a', whiteSpace: 'nowrap' }}>SIMULATION</span>
                        <div role="group" aria-label="Panel switcher" style={{ display: 'inline-flex', background: '#2A0D35', borderRadius: 6, padding: 2, gap: 2, border: '1px solid rgba(255,255,255,0.18)' }}>
                            <button type="button" onClick={() => switchTo('admin')} style={{ ...btn, background: panel === 'admin' ? '#f59e0b' : 'transparent', color: panel === 'admin' ? '#111827' : 'rgba(255,255,255,0.85)', fontWeight: 700, fontSize: 10.5, whiteSpace: 'nowrap' }}>
                                Admin ({simulation.pages.admin.length})
                            </button>
                            <button type="button" onClick={() => switchTo(current === 'admin' || !current ? 'ready' : current)} style={{ ...btn, background: panel === 'seller' ? '#10b981' : 'transparent', color: panel === 'seller' ? '#111827' : 'rgba(255,255,255,0.85)', fontWeight: 700, fontSize: 10.5, whiteSpace: 'nowrap' }}>
                                Seller ({simulation.pages.seller.length})
                            </button>
                        </div>
                        <button type="button" style={btn} onClick={() => step(-1)} title="Previous real page">&lsaquo;</button>
                        <select aria-label="Simulation page" value={path} onChange={(e) => { window.location.href = e.target.value; }} style={{ ...sel(), maxWidth: 220, fontSize: 12 }}>
                            {!filtered.includes(path) && <option value={path} hidden>{path}</option>}
                            {filtered.map((p) => <option key={p} value={p}>{p}</option>)}
                        </select>
                        <button type="button" style={btn} onClick={() => step(1)} title="Next real page">&rsaquo;</button>
                        <input type="search" value={filter} onChange={(e) => setFilter(e.target.value)} placeholder={`Filter ${pages.length} ${panel} pages...`} style={{ width: 130, background: '#2A0D35', color: '#fff', border: '1px solid rgba(255,255,255,0.2)', borderRadius: 6, padding: '3px 6px', fontSize: 11 }} />
                        <span style={{ opacity: 0.85, fontSize: 11, whiteSpace: 'nowrap' }}>
                            {filter.trim() ? `${filtered.length} matches` : `${idx >= 0 ? idx + 1 : '–'}/${pages.length}`}
                        </span>
                        {panel === 'seller' && (
                            <>
                                <select aria-label="Simulation state" value={state} onChange={(e) => switchTo({ full: 'ready', zero: 'zero', empty: 'builder' }[e.target.value])} style={sel('#fde68a')} title="Real seeded shops: Full demo / Zero points / Empty shop">
                                    <option value="full">State: Full</option>
                                    <option value="zero">State: Zero (points)</option>
                                    <option value="empty">State: Empty</option>
                                </select>
                                <select aria-label="Seller onboarding stage" value={current === 'first_time' ? 'first_time' : 'ready'} onChange={(e) => switchTo(e.target.value)} style={sel(current === 'first_time' ? '#fca5a5' : '#86efac')} title="Switch between First-time locked seller and Ready seller">
                                    <option value="ready">Seller: Ready</option>
                                    <option value="first_time">Seller: First-time (Locked)</option>
                                </select>
                                <select aria-label="Storefront case" value={['builder', 'woo', 'custom_api', 'domain'].includes(current) ? current : 'builder'} onChange={(e) => switchTo(e.target.value)} style={sel('#e9d5ff')} title="Seeded case shops (dummy connections, nothing real)">
                                    <option value="builder">Case: Builder</option>
                                    <option value="woo">Case: WooCommerce</option>
                                    <option value="custom_api">Case: Custom API</option>
                                    <option value="domain">Case: Custom Domain</option>
                                </select>
                                <select aria-label="Phone state" disabled style={{ ...sel('#93c5fd'), opacity: 0.45, cursor: 'not-allowed' }} title="PBX is off in simulation; the preview phone was a build-time mock and is not faked here">
                                    <option>Phone: Off (sim)</option>
                                </select>
                                <button type="button" disabled style={{ ...btn, background: '#16a34a', opacity: 0.45, cursor: 'not-allowed', whiteSpace: 'nowrap' }} title="No fake incoming call: PBX is off in simulation">
                                    Sim Incoming
                                </button>
                            </>
                        )}
                        {(current === 'admin' || viewAs) && simulation.demo_business_id && (
                            <button
                                type="button"
                                onClick={() => (viewAs ? post('/admin/view-as/exit') : post(`/admin/sellers/${simulation.demo_business_id}/view`))}
                                style={{ ...btn, background: viewAs ? '#f59e0b' : 'rgba(255,255,255,0.14)', color: viewAs ? '#111827' : '#fff', fontWeight: 700, whiteSpace: 'nowrap' }}
                                title="Real admin View-as-Seller (demo shop)"
                            >
                                {viewAs ? 'View-as: ON' : 'View-as: OFF'}
                            </button>
                        )}
                    </>
                )}
            </div>
        </div>
    );
}
