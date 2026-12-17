globalThis.SicratPwaStatic = (() => {
    const name = 'sicrat-static-' + SICRAT_STATIC_VERSION;
    const core = ['/offline.html', '/manifest.webmanifest', '/assets/pwa/icon-192.png', '/assets/pwa/icon-512.png',
        '/assets/images/favicon/apple-180x180-touch-icon.png', '/assets/images/logos/logo_fold.png',
        '/assets/css/pwa.css', '/assets/css/theme.css', '/assets/js/theme.js', '/assets/js/session.js', '/assets/js/pwa/register.js',
        '/assets/js/pwa/offline.js'];
    async function matches(path, response) {
        if (!response.ok || response.redirected || response.type !== 'basic') return false;
        const digest = await crypto.subtle.digest('SHA-256', await response.clone().arrayBuffer());
        const hex = Array.from(new Uint8Array(digest), byte => byte.toString(16).padStart(2, '0')).join('');
        return hex === SICRAT_STATIC_ASSETS[path];
    }
    async function install() {
        const cache = await caches.open(name);
        try {
            const assets = await Promise.all(core.map(async path => {
                const response = await fetch(path, {cache:'reload'});
                if (!await matches(path, response)) throw new Error('El activo no corresponde a la compilación: '+path);
                return [path, response];
            }));
            await Promise.all(assets.map(([path,response]) => cache.put(path,response)));
        } catch (error) {
            await caches.delete(name);
            throw error;
        }
    }
    async function activate() {
        for (const key of await caches.keys()) {
            if (key.startsWith('sicrat-static-') && key !== name) await caches.delete(key);
        }
    }
    function accepts(url) {
        return url.origin === self.location.origin && Object.hasOwn(SICRAT_STATIC_ASSETS, url.pathname);
    }
    async function read(request) {
        const url = new URL(request.url);
        const cache = await caches.open(name);
        const cached = await cache.match(url.pathname);
        if (cached) return cached;
        const response = await fetch(request, {cache:'no-cache'});
        if (!response.ok) return response;
        if (!await matches(url.pathname, response)) return new Response(null, {status:503});
        await cache.put(url.pathname, response.clone());
        return response;
    }
    async function shell() { return (await caches.open(name)).match('/offline.html'); }
    return { install, activate, accepts, read, shell, name };
})();
