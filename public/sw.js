/* Browser Web Push for Scalenow Bd (seller app).
   Shows the pushes sent by PushService and brings the seller to the
   linked page on click. Incoming-call pushes stay on screen
   (requireInteraction), vibrate, and only FOCUS the open tab on
   click - navigating would reload the app and drop the ringing
   SIP session. Kept deliberately tiny. */
self.addEventListener('push', (event) => {
    let data = {};
    try { data = event.data ? event.data.json() : {}; } catch (e) { /* plain text push */ }
    const title = data.title || 'Scalenow Bd';
    const options = {
        body: data.body || '',
        icon: data.icon || '/favicon.ico',
        badge: '/favicon.ico',
        tag: data.tag || undefined,
        renotify: !!data.renotify,
        requireInteraction: !!data.requireInteraction,
        vibrate: data.vibrate || undefined,
        timestamp: Date.now(),
        data: { url: data.url || '/', focusOnly: !!data.focusOnly },
    };
    event.waitUntil((async () => {
        await self.registration.showNotification(title, options);
        // Wake any open tab NOW, not only on click: an incoming-call
        // push means the seat may have unregistered while minimized,
        // and the bridge retries the seat leg for ~25s - the tab
        // re-registering on this message is what lets a retry ring.
        if (data.focusOnly) {
            const list = await clients.matchAll({ type: 'window', includeUncontrolled: true });
            list.forEach((client) => { try { client.postMessage({ type: 'sc-wake-register' }); } catch (e) { /* tab gone */ } });
        }
    })());
});

self.addEventListener('notificationclick', (event) => {
    event.notification.close();
    const data = event.notification.data || {};
    const url = data.url || '/';
    event.waitUntil(
        clients.matchAll({ type: 'window', includeUncontrolled: true }).then((list) => {
            for (const client of list) {
                if ('focus' in client) {
                    // Tell the tab to re-register its SIP seat at once;
                    // the bridge is still retrying the seat leg.
                    try { client.postMessage({ type: 'sc-wake-register' }); } catch (e) { /* ignore */ }
                    // A ringing call lives in this tab's SIP session:
                    // focus it as-is, never navigate/reload it away.
                    if (!data.focusOnly && 'navigate' in client) {
                        try { client.navigate(url); } catch (e) { /* focus below still applies */ }
                    }
                    return client.focus();
                }
            }
            return clients.openWindow(data.focusOnly ? '/call-center' : url);
        })
    );
});
