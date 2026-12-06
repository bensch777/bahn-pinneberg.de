/*
 * Service Worker von Bahn-Pinneberg.de, unter /sw.js fuer die ganze Seite.
 *
 * 1. Push: nimmt Nachrichten entgegen und zeigt sie als Benachrichtigung, auch wenn
 *    die Seite geschlossen ist.
 * 2. Offline: Die Seite lebt von aktuellen Daten, deshalb geht immer zuerst das Netz.
 *    Klappt das nicht (Funkloch, Flugmodus, Tunnel), kommt der zuletzt geladene Stand
 *    aus dem Cache statt einer Fehlerseite des Browsers. Antworten der API aus dem Cache
 *    tragen den Kopf X-NB-Offline: 1, daran erkennt die Seite den alten Stand und sagt
 *    es dazu ("Offline · Stand 07:12 Uhr").
 *
 * Gespeichert werden nur oeffentliche Seiten, Dateien unter /assets/ und die lesenden
 * Endpunkte unten, nichts mit Token oder Signatur in der Adresse.
 */
var CACHE_SEITEN = 'nb-seiten-1';
var CACHE_DATEN = 'nb-daten-1';
var CACHE_DATEIEN = 'nb-dateien-1';
var CACHES = [CACHE_SEITEN, CACHE_DATEN, CACHE_DATEIEN];
var MAX_SEITEN = 30;
var MAX_DATEN = 40;
var SEITE_WARTEN_MS = 6000;   // so lange darf das Netz fuer eine Seite brauchen, dann kommt der Cache
var DATEN_WARTEN_MS = 8000;   // dasselbe fuer die Endpunkte (die Seite selbst bricht nach 15 s ab)
var API_MERKEN = /^\/api\/(data|abfahrten|regio|s3|sbahn|karte|fahrplan|zugfahrt|pendler)$/;
var NIE_MERKEN = /[?&](token|sig|roh)=/;

self.addEventListener('install', function () { self.skipWaiting(); });

self.addEventListener('activate', function (event) {
	event.waitUntil(caches.keys().then(function (namen) {
		// Caches einer frueheren Fassung dieses Workers wegraeumen
		return Promise.all(namen.filter(function (n) { return n.indexOf('nb-') === 0 && CACHES.indexOf(n) < 0; }).map(function (n) { return caches.delete(n); }));
	}).then(function () { return self.clients.claim(); }));
});

/* ---------- Offline ---------- */

function pfad(url) { return url.pathname; }

/** Seiten ohne Query merken (?demo, utm…), damit eine Seite einen Eintrag hat. */
function seitenSchluessel(url) { return url.origin + url.pathname; }

function speicherbar(res) {
	return !!res && res.ok && res.status === 200 && res.type === 'basic' && !res.redirected;
}

/** Alte Eintraege loswerden: die zuerst gespeicherten fliegen zuerst raus. */
function kuerzen(name, max) {
	return caches.open(name).then(function (c) {
		return c.keys().then(function (keys) {
			return Promise.all(keys.slice(0, Math.max(0, keys.length - max)).map(function (k) { return c.delete(k); }));
		});
	});
}

/**
 * Netz mit Frist: frist lehnt nach ms Millisekunden ohne Antwort ab, netz laeuft weiter.
 * Jede gute Antwort, auch eine spaete, landet ueber danach im Cache.
 */
function netzMitFrist(event, request, ms, danach) {
	var netz = fetch(request);
	// gleich hier verlaengern: spaeter (nach der Antwort aus dem Cache) ginge waitUntil nicht mehr
	event.waitUntil(netz.then(danach).catch(function () {}));
	var frist = new Promise(function (resolve, reject) {
		var t = setTimeout(function () { reject(new Error('frist')); }, ms);
		netz.then(function (r) { clearTimeout(t); resolve(r); }, function (e) { clearTimeout(t); reject(e); });
	});
	return { netz: netz, frist: frist };
}

function seite(event, url) {
	var key = seitenSchluessel(url);
	function merken(res) {
		if (!speicherbar(res)) return;
		var kopie = res.clone();
		return caches.open(CACHE_SEITEN).then(function (c) { return c.delete(key).then(function () { return c.put(key, kopie); }); }).then(function () { return kuerzen(CACHE_SEITEN, MAX_SEITEN); });
	}
	var n = netzMitFrist(event, event.request, SEITE_WARTEN_MS, merken);
	function ausCache(res) {
		return caches.match(key, { cacheName: CACHE_SEITEN, ignoreVary: true }).then(function (alt) {
			if (alt) return alt;
			if (res) return res; // Fehlerseite des Servers ist besser als gar nichts
			// Nichts gespeichert: auf das langsame Netz warten, erst wenn es ganz scheitert die Offline-Seite
			return n.netz.catch(function () {
				return caches.match(url.origin + '/', { cacheName: CACHE_SEITEN, ignoreVary: true }).then(function (start) { return offlineSeite(!!start); });
			});
		});
	}
	return n.frist.then(function (res) {
		// Server kaputt (5xx): lieber den letzten guten Stand
		return res.status >= 500 ? ausCache(res) : res;
	}, function () { return ausCache(null); });
}

function daten(event, url) {
	var key = url.href;
	function merken(res) {
		if (!speicherbar(res)) return;
		var kopie = res.clone();
		return caches.open(CACHE_DATEN).then(function (c) { return c.delete(key).then(function () { return c.put(key, kopie); }); }).then(function () { return kuerzen(CACHE_DATEN, MAX_DATEN); });
	}
	var n = netzMitFrist(event, event.request, DATEN_WARTEN_MS, merken);
	return n.frist.catch(function () {
		return caches.match(key, { cacheName: CACHE_DATEN, ignoreVary: true }).then(function (alt) {
			if (!alt) return n.netz; // nichts gespeichert: weiter aufs Netz warten
			// Kopf dazu, damit die Seite den alten Stand als solchen zeigt
			return alt.blob().then(function (body) {
				var h = new Headers(alt.headers);
				h.set('X-NB-Offline', '1');
				return new Response(body, { status: 200, statusText: 'OK', headers: h });
			});
		});
	});
}

/**
 * Dateien unter /assets/: mit Versionsstempel (?v=) aendern sie sich nie, also Cache zuerst;
 * ohne (Schriften, Icons, Leaflet) aus dem Cache und im Hintergrund erneuern. Neue Fassung
 * ersetzt die alte derselben Datei. Fehlt die genaue Fassung offline, tut es auch eine
 * andere (eine alte gespeicherte Seite verweist auf ein aelteres Stylesheet).
 */
function datei(event, url) {
	return caches.open(CACHE_DATEIEN).then(function (c) {
		return c.match(event.request, { ignoreVary: true }).then(function (treffer) {
			if (treffer && /[?&]v=/.test(url.search)) return treffer;
			var netz = fetch(event.request);
			event.waitUntil(netz.then(function (res) {
				if (!speicherbar(res)) return;
				var kopie = res.clone();
				return c.keys().then(function (keys) {
					return Promise.all(keys.filter(function (k) { var u = new URL(k.url); return u.pathname === url.pathname && u.href !== url.href; }).map(function (k) { return c.delete(k); }));
				}).then(function () { return c.put(event.request, kopie); });
			}).catch(function () {}));
			if (treffer) return treffer;
			return netz.catch(function (fehler) {
				return c.match(event.request, { ignoreSearch: true, ignoreVary: true }).then(function (aehnlich) {
					if (aehnlich) return aehnlich;
					throw fehler;
				});
			});
		});
	});
}

function offlineSeite(mitStart) {
	var html = '<!DOCTYPE html><html lang="de"><head><meta charset="utf-8">'
		+ '<meta name="viewport" content="width=device-width, initial-scale=1">'
		+ '<meta name="color-scheme" content="light dark"><title>Offline · Bahn-Pinneberg.de</title>'
		+ '<style>body{margin:0;min-height:100vh;display:grid;place-items:center;font:16px/1.5 system-ui,-apple-system,sans-serif;background:#f3f5f8;color:#1b1f24}'
		+ 'main{max-width:340px;padding:24px;text-align:center}h1{font-size:20px;margin:0 0 8px}p{margin:0 0 16px;color:#5b6470}'
		+ 'a{display:inline-block;padding:10px 16px;border-radius:10px;background:#2a78d6;color:#fff;text-decoration:none;font-weight:600}'
		+ '@media (prefers-color-scheme:dark){body{background:#0f1115;color:#e8eaed}p{color:#9aa3ad}}</style></head>'
		+ '<body><main><h1>Gerade offline</h1><p>Diese Seite war noch nicht gespeichert. '
		+ (mitStart ? 'Die Startseite zeigt den letzten Stand.</p><a href="/">Zur Startseite</a>' : 'Sobald das Netz wieder da ist, einfach neu laden.</p><a href="">Neu laden</a>')
		+ '</main></body></html>';
	return new Response(html, { status: 503, headers: { 'Content-Type': 'text/html; charset=utf-8', 'Cache-Control': 'no-store' } });
}

self.addEventListener('fetch', function (event) {
	var req = event.request;
	if (req.method !== 'GET') return;
	var url = new URL(req.url);
	if (url.origin !== self.location.origin) return;
	if (NIE_MERKEN.test(url.search)) return;
	if (req.mode === 'navigate') {
		if (/^\/(api|mcp|pendler)(\/|$)/.test(url.pathname)) return;
		event.respondWith(seite(event, url));
		return;
	}
	if (API_MERKEN.test(pfad(url))) {
		event.respondWith(daten(event, url));
		return;
	}
	if (url.pathname.indexOf('/assets/') === 0 || /^\/(icon-[a-z0-9-]+\.png|favicon\.ico|manifest\.webmanifest)$/.test(url.pathname)) {
		event.respondWith(datei(event, url));
	}
});

/**
 * Beim ersten Besuch laed die Seite, bevor der Worker sie steuert. Sie schickt deshalb ihre
 * Adresse und ihre Dateien, damit auch der erste Stand offline da ist.
 */
self.addEventListener('message', function (event) {
	var d = event.data || {};
	if (d.typ !== 'merken' || !Array.isArray(d.urls)) return;
	event.waitUntil(Promise.all(d.urls.slice(0, 60).map(function (u) {
		var url;
		try { url = new URL(u, self.location.href); } catch (e) { return null; }
		if (url.origin !== self.location.origin || NIE_MERKEN.test(url.search)) return null;
		var api = API_MERKEN.test(url.pathname);
		if (!api && url.pathname.indexOf('/api/') === 0) return null;
		var seiteUrl = !api && url.pathname.indexOf('/assets/') !== 0 && !/\.[a-z0-9]+$/.test(url.pathname);
		var name = api ? CACHE_DATEN : seiteUrl ? CACHE_SEITEN : CACHE_DATEIEN;
		var key = seiteUrl ? seitenSchluessel(url) : url.href;
		return caches.open(name).then(function (c) {
			return c.match(key).then(function (da) {
				if (da && !seiteUrl && !api) return null;
				return fetch(url.href, { credentials: 'same-origin' }).then(function (res) {
					if (speicherbar(res)) return c.put(key, res);
				});
			});
		}).catch(function () {});
	})));
});

/* ---------- Push ---------- */

self.addEventListener('push', function (event) {
	var data = {};
	try { data = event.data ? event.data.json() : {}; } catch (e) { data = { body: event.data ? event.data.text() : '' }; }
	var options = {
		body: data.body || '',
		icon: 'assets/icons/icon-192.png',
		badge: 'assets/icons/icon-192.png',
		lang: 'de',
		tag: data.tag || undefined,
		data: { url: data.url || './' }
	};
	if (data.ts) options.timestamp = data.ts * 1000;
	event.waitUntil(self.registration.showNotification(data.title || 'Bahn-Pinneberg.de', options));
});

self.addEventListener('notificationclick', function (event) {
	event.notification.close();
	var url = new URL((event.notification.data && event.notification.data.url) || './', self.location.href).href;
	event.waitUntil(self.clients.matchAll({ type: 'window', includeUncontrolled: true }).then(function (list) {
		for (var i = 0; i < list.length; i++) {
			if (list[i].url.indexOf(self.registration.scope) === 0 && 'focus' in list[i]) return list[i].focus();
		}
		return self.clients.openWindow(url);
	}));
});

/* Der Browser hat das Abo erneuert: neu abonnieren und dem Server den alten Endpunkt nennen. */
self.addEventListener('pushsubscriptionchange', function (event) {
	var alt = event.oldSubscription ? event.oldSubscription.endpoint : '';
	event.waitUntil(fetch('api/push-key', { cache: 'no-cache' }).then(function (r) { return r.json(); }).then(function (k) {
		if (!k.key) return;
		var raw = atob((k.key + '==='.slice((k.key.length + 3) % 4)).replace(/-/g, '+').replace(/_/g, '/'));
		var key = new Uint8Array(raw.length);
		for (var i = 0; i < raw.length; i++) key[i] = raw.charCodeAt(i);
		return self.registration.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: key }).then(function (sub) {
			return fetch('api/subscribe', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ action: 'subscribe', subscription: sub.toJSON(), alt: alt }) });
		});
	}));
});
