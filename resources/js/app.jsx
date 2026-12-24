import '../css/app.css';
import './bootstrap';

import { createInertiaApp, router } from '@inertiajs/react';
import { resolvePageComponent } from 'laravel-vite-plugin/inertia-helpers';
import { createRoot } from 'react-dom/client';
import { withI18n } from './lib/withI18n';

const appName = import.meta.env.VITE_APP_NAME || 'Scalenow Bd';

// Wheel hardening (Round 3 fix batch): a mouse wheel over a FOCUSED
// number input silently steps its value in every browser, so a seller
// scrolling a form mid-edit could save a price they never typed (the
// corrupted-price probe in Round 3 traced the bug to exactly this).
// One delegated handler for the whole app: when the wheel lands on
// the focused number input, blur it - the typed value stays and the
// page scrolls instead.
if (typeof window !== 'undefined') {
    window.addEventListener('wheel', (event) => {
        const el = event.target;
        if (el instanceof HTMLInputElement && el.type === 'number' && document.activeElement === el) {
            el.blur();
        }
    }, { passive: true });
}

createInertiaApp({
    title: (title) => (title ? `${title} - ${appName}` : appName),
    resolve: (name) =>
        resolvePageComponent(
            `./Pages/${name}.jsx`,
            import.meta.glob('./Pages/**/*.jsx'),
        ).then((module) => withI18n(module.default)),
    setup({ el, App, props }) {
        const root = createRoot(el);

        root.render(<App {...props} />);

        // Simulation toolbar (simulation.scalenowbd.com only): the
        // server shares a `simulation` prop only when
        // SIMULATION_MODE=true, and only then is the toolbar chunk
        // even downloaded; the production design is unchanged. It renders in its own root as a
        // fixed overlay; no page or CSS is touched.
        // The first page is often the login page, where simulation is
        // null (signed-in only); Inertia then navigates to the
        // dashboard WITHOUT a full reload, so checking only the
        // initial page left the toolbar missing after login. Listen
        // to every navigation too, and unmount when the prop goes away
        // (logout). Production never shares the prop, so the chunk is
        // still never downloaded there.
        let simRoot = null;
        let simHost = null;
        let simComponent = null;
        let simLoading = false;
        let latestProps = props.initialPage?.props;
        const syncSimulation = (pageProps) => {
            latestProps = pageProps;
            const simulation = pageProps?.simulation;
            if (!simulation?.enabled) {
                if (simRoot) {
                    simRoot.unmount();
                    simRoot = null;
                }
                if (simHost) {
                    simHost.remove();
                    simHost = null;
                }
                return;
            }
            const render = () => {
                const cur = latestProps;
                if (!cur?.simulation?.enabled || !simComponent) return;
                if (!simRoot) {
                    const existing = document.getElementById('simulation-toolbar-host');
                    if (existing) existing.remove();
                    simHost = document.createElement('div');
                    simHost.id = 'simulation-toolbar-host';
                    document.body.appendChild(simHost);
                    simRoot = createRoot(simHost);
                }
                const SimulationToolbar = simComponent;
                simRoot.render(<SimulationToolbar simulation={cur.simulation} viewAs={cur.viewAs} />);
            };
            if (simComponent) {
                render();
            } else if (!simLoading) {
                simLoading = true;
                // Retry the chunk a few times: after a deploy an open
                // tab (or a browser holding a cached HTML shell) can
                // point at a stale chunk hash that 404s once and then
                // resolves. The old loader reloaded only once per
                // session and then gave up forever, which left the
                // bar missing on exactly the screen that had been
                // open across the deploy.
                const load = (attempt) => {
                    import('./simulation/SimulationToolbar')
                        .then(({ default: C }) => {
                            simComponent = C;
                            simLoading = false;
                            try { sessionStorage.removeItem('sim_toolbar_reloaded'); } catch {}
                            render();
                        })
                        .catch(() => {
                            if (attempt < 3) {
                                setTimeout(() => load(attempt + 1), 800 * attempt);
                                return;
                            }
                            simLoading = false;
                            // Last resort: never fail silently. Show a
                            // plain purple bar with a reload button so
                            // the simulation state is always visible.
                            if (!document.getElementById('simulation-toolbar-host')) {
                                const host = document.createElement('div');
                                host.id = 'simulation-toolbar-host';
                                host.setAttribute('data-simulation-bar', 'fallback');
                                host.style.cssText = 'position:fixed;z-index:9999;right:86px;bottom:10px;background:#411550;color:#fff;border-radius:10px;padding:8px 10px;font:12px/1.3 system-ui,sans-serif;box-shadow:0 8px 24px rgba(28,8,35,.35)';
                                host.innerHTML = '<strong style="color:#fde68a">SIMULATION</strong> toolbar failed to load <button type="button" style="background:rgba(255,255,255,.14);color:#fff;border:none;border-radius:6px;padding:3px 7px;cursor:pointer;font-weight:600">Reload</button>';
                                host.querySelector('button').addEventListener('click', () => window.location.reload());
                                document.body.appendChild(host);
                                simHost = host;
                            }
                            // One reload per minute at most, so a stale
                            // shell self-heals without a reload loop.
                            try {
                                const key = 'sim_toolbar_reloaded';
                                const last = Number(sessionStorage.getItem(key) || 0);
                                if (Date.now() - last > 60000) {
                                    sessionStorage.setItem(key, String(Date.now()));
                                    window.location.reload();
                                }
                            } catch {}
                        });
                };
                load(1);
            }
        };
        syncSimulation(props.initialPage?.props);
        router.on('navigate', (event) => syncSimulation(event.detail.page.props));
        router.on('success', (event) => syncSimulation(event.detail.page.props));
        // Belt and braces: if the host node was removed by another
        // script or a navigation event was missed (login routes
        // differ), re-sync when the tab regains focus.
        window.addEventListener('focus', () => syncSimulation(latestProps));
        document.addEventListener('visibilitychange', () => {
            if (!document.hidden) syncSimulation(latestProps);
        });
    },
    progress: {
        color: '#411550',
    },
});
