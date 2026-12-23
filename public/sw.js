// Service Worker: App-Gerüst offline verfügbar, Daten immer frisch vom Server.
const CACHE = "familiendashboard-v67";
const SHELL = ["/", "/index.html", "/styles.css", "/app.js", "/ui.js", "/lists.js", "/budget.js", "/kitchen.js", "/wishes.js", "/events.js", "/passkey.js", "/receipt.js", "/meals.js", "/kita.js", "/kita-plan.js", "/homeoffice.js", "/voice.js", "/spiele.js", "/spiele-aufgaben.js", "/raetsel-aufgaben.js", "/uhr-aufgaben.js", "/buchstaben.js", "/planung.js", "/charts.js", "/verdienst.js", "/payslip.js", "/scan.js", "/statement.js", "/kontoauszug.js", "/widget.js", "/manifest.webmanifest", "/icons/icon.svg", "/icons/icon-192.png"];

self.addEventListener("install", (e) => {
  e.waitUntil(caches.open(CACHE).then((c) => c.addAll(SHELL)));
  self.skipWaiting();
});

self.addEventListener("activate", (e) => {
  e.waitUntil(caches.keys().then((keys) => Promise.all(keys.filter((k) => k !== CACHE && k !== "familiendashboard-vendor").map((k) => caches.delete(k)))));
  self.clients.claim();
});

self.addEventListener("fetch", (e) => {
  const url = new URL(e.request.url);
  if (e.request.method !== "GET" || url.pathname.startsWith("/api/")) return; // API nie cachen
  // Texterkennung (ca. 6 MB, ändert sich nur mit neuer Version): erst aus dem Cache
  if (url.pathname.startsWith("/vendor/")) {
    e.respondWith(caches.open("familiendashboard-vendor").then((c) => c.match(e.request).then((hit) => hit
      || fetch(e.request).then((res) => { if (res.ok) c.put(e.request, res.clone()); return res; }))));
    return;
  }
  e.respondWith(
    fetch(e.request, { cache: "no-cache" })   // nie die alte Fassung aus dem Browser-Cache nach einem Update
      .then((res) => {
        const copy = res.clone();
        caches.open(CACHE).then((c) => c.put(e.request, copy));
        return res;
      })
      .catch(() => caches.match(e.request).then((hit) => hit || caches.match("/index.html")))
  );
});

// Push-Mitteilungen (neuer Wunsch der Kinder, neuer Termin vom anderen Elternteil)
self.addEventListener("push", (e) => {
  let data = {};
  try { data = e.data ? e.data.json() : {}; } catch { data = { title: "Familiendashboard", body: e.data?.text() }; }
  e.waitUntil(self.registration.showNotification(data.title || "Familiendashboard", {
    body: data.body || "", tag: data.tag, requireInteraction: !!data.require_interaction, renotify: !!data.tag, icon: "/api/app-icon/192", badge: "/icons/icon.svg", data: { url: data.url || "/" },
  }));
});

self.addEventListener("notificationclick", (e) => {
  e.notification.close();
  const url = new URL(e.notification.data?.url || "/", self.location.origin).href;
  e.waitUntil(self.clients.matchAll({ type: "window", includeUncontrolled: true }).then((list) => {
    const open = list.find((c) => c.url.startsWith(self.location.origin));
    if (open) return open.navigate(url).then((c) => (c || open).focus());
    return self.clients.openWindow(url);
  }));
});
