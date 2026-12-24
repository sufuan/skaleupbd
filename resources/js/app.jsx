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
                import('./simulation/SimulationToolbar')
                    .then(({ default: C }) => {
                        simComponent = C;
                        simLoading = false;
                        render();
                    })
                    .catch(() => {
                        simLoading = false;
                        // After a fresh deploy, an already-open tab may hold a
                        // stale chunk hash for SimulationToolbar; reload once so
                        // the purple simulation bar always loads cleanly.
                        try {
                            const key = 'sim_toolbar_reloaded';
                            if (!sessionStorage.getItem(key)) {
                                sessionStorage.setItem(key, '1');
                                window.location.reload();
                            }
                        } catch {}
                    });
            }
        };
        syncSimulation(props.initialPage?.props);
        router.on('navigate', (event) => syncSimulation(event.detail.page.props));
        router.on('success', (event) => syncSimulation(event.detail.page.props));
    },
    progress: {
        color: '#411550',
    },
});
