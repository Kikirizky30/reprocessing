/* Notifikasi permintaan bahan untuk akun Warehouse. Tetap jalan walaupun website ditutup.
   Tidak menyimpan cache dan tidak mengubah cara halaman dimuat. */
self.addEventListener('install', () => self.skipWaiting());
self.addEventListener('activate', (event) => event.waitUntil(self.clients.claim()));

self.addEventListener('push', (event) => {
    let d = {};
    try { d = event.data.json(); } catch (e) { /* isi rusak: tetap beri tahu */ }
    event.waitUntil(self.registration.showNotification(d.title || 'Permintaan bahan baru', {
        body: d.body || 'Buka Permintaan Bahan untuk melihat.',
        icon: '/apple-touch-icon.png',
        badge: '/favicon-32.png',
        tag: d.ids && d.ids.length ? 'bahan-' + d.ids[0] : 'bahan-coba',
        renotify: true,
        requireInteraction: true,
        vibrate: [400, 150, 400, 150, 400],
        data: { url: d.url || '/permintaan-bahan', ids: d.ids || [] },
    }));
});

self.addEventListener('notificationclick', (event) => {
    event.notification.close();
    const url = new URL(event.notification.data.url, self.location.origin).href;
    event.waitUntil(self.clients.matchAll({ type: 'window', includeUncontrolled: true }).then((tabs) => {
        const tab = tabs.find((t) => t.url.startsWith(url)) || tabs[0];
        if (!tab) return self.clients.openWindow(url);
        return tab.focus().then((t) => (t.url.startsWith(url) ? t : t.navigate(url)));
    }));
});
