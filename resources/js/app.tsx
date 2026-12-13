import '../css/app.css';

import { createInertiaApp, type ResolvedComponent } from '@inertiajs/react';
import { resolvePageComponent } from 'laravel-vite-plugin/inertia-helpers';
import { createRoot } from 'react-dom/client';
import { route as routeFn } from 'ziggy-js';
import CookieNotice from './components/cookie-notice';
import { initializeTheme } from './hooks/use-appearance';

declare global {
    const route: typeof routeFn;
}

const appName = import.meta.env.VITE_APP_NAME || 'Laravel';

createInertiaApp({
    title: (title) => `${title} - ${appName}`,
    resolve: async (name) =>
        (await resolvePageComponent(`./pages/${name}.tsx`, import.meta.glob<{ default: ResolvedComponent }>('./pages/**/*.tsx'))).default,
    setup({ el, App, props }) {
        const root = createRoot(el);

        // Le bandeau cookies vit à côté de la page : il apparaît sur tous les écrans, connectés ou non.
        root.render(
            <App {...props}>
                {({ Component, props: pageProps, key }) => (
                    <>
                        <Component key={key} {...pageProps} />
                        <CookieNotice />
                    </>
                )}
            </App>,
        );
    },
    progress: {
        // Barre de chargement en bleu terrain : le vert balle est réservé à l'action principale (T10).
        color: '#1D5C7A',
        // Le style de la barre est dans app.css : une balise <style> injectée serait bloquée par la CSP.
        includeCSS: false,
    },
});

initializeTheme();
