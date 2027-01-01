// Service Worker: App-Gerüst sofort aus dem Cache (auch offline), Daten immer vom Server.
const CACHE = "familiendashboard-v128";
const REFRESH_AFTER_MS = 5000;
const SHELL = ["/", "/index.html", "/styles.css", "/app.js", "/ui.js", "/lists.js", "/budget.js", "/kitchen.js", "/timer.js", "/wishes.js", "/events.js", "/calendar.js", "/termin-import.js", "/passkey.js", "/receipt.js", "/meals.js", "/kita.js", "/kita-plan.js", "/homeoffice.js", "/voice.js", "/spiele.js", "/spiele-aufgaben.js", "/raetsel-aufgaben.js", "/uhr-aufgaben.js", "/buchstaben.js", "/planung.js", "/copilot.js", "/device-settings.js", "/copilot-kind.js", "/charts.js", "/steuer.js", "/taxfix.js", "/gesundheit.js", "/gesundheit-regeln.js", "/verdienst.js", "/payslip.js", "/scan.js", "/statement.js", "/kontoauszug.js", "/widget.js", "/briefing.js", "/manifest.webmanifest", "/icons/icon.svg", "/icons/icon-192.png"];

self.addEventListener("install", (e) => {
  e.waitUntil(caches.open(CACHE).then((c) => c.addAll(SHELL.map((p) => new Request(p, { cache: "no-cache" })))));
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
  // Sofort aus dem Cache, damit die App ohne Warten startet. Erst danach beim Server nachfragen und den Cache auffrischen:
  // gleichzeitig würden die rund 30 Dateien die eigentlichen Daten ausbremsen.
  // Eine neue Version (CACHE oben hochzählen) lädt app.js beim Start gleich selbst nach.
  const fromServer = async () => {
    const res = await fetch(e.request, { cache: "no-cache" });
    if (res.ok && await caches.has(CACHE)) await (await caches.open(CACHE)).put(e.request, res.clone());
    return res;
  };
  const cached = caches.open(CACHE).then((c) => c.match(e.request, { ignoreSearch: e.request.mode === "navigate" }));
  e.waitUntil(cached.then((hit) => hit && new Promise((r) => setTimeout(r, REFRESH_AFTER_MS)).then(fromServer)).catch(() => {}));
  e.respondWith(cached.then((hit) => hit || fromServer()).catch(() => caches.match("/index.html")));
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
