/*
 * Nordbahn Monitor: baut aus dem eingebetteten JSON (siehe index.php) das
 * Dashboard, holt jede Minute frische Daten von api/data und laedt die
 * Seite einmal pro Stunde komplett neu.
 *
 * Alle Texte aus den Daten (Titel, Meldungstexte, Bahnhofsnamen) stammen von
 * fremden Seiten und landen deshalb ausschliesslich per textContent im DOM.
 * Zeiten werden in Europe/Berlin gerechnet, egal wo der Browser steht.
 */
(function () {
	'use strict';

	var TZ = 'Europe/Berlin';
	var REFRESH_MS = 60 * 1000;           // Störungen und Eilmeldungen nachladen
	var RELOAD_MS = 60 * 60 * 1000;        // komplette Seite neu laden, damit lange offene Tabs neue Versionen bekommen
	var STALE_MS = 20 * 60 * 1000;
	var TIMEOUT_MS = 15 * 1000;            // laenger wartet kein Abruf auf eine Antwort
	var ALT_MS = 2 * 60 * 1000;            // ab dann zeigt ein laufendes Nachladen "Daten werden geladen"

	/**
	 * Ohne Netz liefert der Service Worker (sw.js) den letzten Stand aus seinem Cache und
	 * setzt dazu den Kopf X-NB-Offline. Dann steht "Offline · Stand 07:12 Uhr" auf der Seite.
	 */
	var offline = false;
	function ausCache(res) { return !!res && !!res.headers && res.headers.get('X-NB-Offline') === '1'; }

	/**
	 * fetch mit Timeout. iOS friert die Home-Screen-App im Hintergrund ein; ein Abruf, der
	 * dabei unterwegs war, meldet sich unter Umstaenden nie wieder. Ohne Abbruch bliebe
	 * dann alles haengen, was auf ihn wartet (Drehpfeil, Fahrplansuche).
	 */
	function holen(url, opts) {
		opts = opts || {};
		var ctrl = window.AbortController ? new AbortController() : null;
		if (ctrl) opts.signal = ctrl.signal;
		var timer;
		var abbruch = new Promise(function (resolve, reject) {
			timer = setTimeout(function () { if (ctrl) ctrl.abort(); reject(new Error('timeout')); }, TIMEOUT_MS);
		});
		return Promise.race([fetch(url, opts), abbruch]).then(function (res) { clearTimeout(timer); return res; }, function (e) { clearTimeout(timer); throw e; });
	}

	/** Adressen der Endpunkte einmal beim Start aus den Attributen der Seite lesen. */
	var urls = { root: './', data: 'api/data', abfahrten: 'api/abfahrten', s3: 'api/s3', fahrplan: 'api/fahrplan' };

	function resolveUrls() {
		var section = document.getElementById('abfahrten');
		var s3Section = document.getElementById('s3');
		var wurzel = (section && section.getAttribute('data-root')) || document.body.getAttribute('data-root') || './';
		var rel = {
			root: wurzel,
			data: (section && section.getAttribute('data-data-endpoint')) || 'api/data',
			abfahrten: (section && section.getAttribute('data-endpoint')) || 'api/abfahrten',
			s3: (s3Section && s3Section.getAttribute('data-endpoint')) || 'api/s3',
			sbahn: (s3Section && s3Section.getAttribute('data-sbahn-endpoint')) || 'api/sbahn',
			regio: (section && section.getAttribute('data-regio-endpoint')) || '',
			fahrplan: wurzel + 'api/fahrplan'
		};
		try {
			Object.keys(rel).forEach(function (k) { urls[k] = rel[k] ? new URL(rel[k], document.baseURI).href : ''; });
		} catch (e) { urls = rel; }
	}

	/** Wurzelverzeichnis der Seite, fuer Icons. */
	function root() {
		return urls.root;
	}

	/** Anker wie nb_anker(): alles ausser Buchstaben, Ziffern, _ . - wird Bindestrich */
	function anker(id) {
		return String(id || '').replace(/[^A-Za-z0-9_.-]+/g, '-');
	}

	/** Link auf eine Ereignisseite (wie nb_link) */
	// Lesbarer Zusatz wie nb_slug() auf dem Server: Kleinbuchstaben, Umlaute umschrieben,
	// alles andere Bindestrich, hoechstens 60 Zeichen an einer Wortgrenze
	function slug(text) {
		var s = String(text || '').trim().toLowerCase().replace(/[äöüß]/g, function (c) { return { 'ä': 'ae', 'ö': 'oe', 'ü': 'ue', 'ß': 'ss' }[c]; });
		s = s.replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '');
		if (s.length > 60) { s = s.slice(0, 60); s = s.indexOf('-') >= 0 ? s.slice(0, s.lastIndexOf('-')) : s; }
		return s;
	}

	function ereignisLink(art, id, titel) {
		var s = slug(titel);
		return root() + art + '/' + encodeURIComponent(anker(id)) + '/' + (s ? s + '/' : '');
	}

	/** Zaehlt ein Ereignis in Plausible, wenn das Script geladen ist. */
	function track(name, props) {
		try { if (window.plausible) window.plausible(name, props ? { props: props } : undefined); } catch (e) { /* egal */ }
	}

	var state = {
		data: null,
		items: [],       // aufbereitete Eilmeldungen
		hvv: null        // HVV-Meldungen aus api/s3, null bis zur ersten Antwort
	};

	// Was die Tab-Markierung (Favicon-Punkt und Titel) wissen muss
	var alertState = { stoerungen: 0, stoerungenSchwer: 0, ausfaelle: 0, verspaetet: 0 };

	/* ---------- Zeit-Helfer ---------- */

	function fmtDateTime(iso, withYear) {
		if (!iso) return '';
		var dt = new Date(iso);
		if (isNaN(dt)) return '';
		var opts = { timeZone: TZ, day: '2-digit', month: '2-digit', hour: '2-digit', minute: '2-digit' };
		if (withYear) opts.year = 'numeric';
		return dt.toLocaleString('de-DE', opts).replace(', ', ', ') + ' Uhr';
	}

	/** "YYYY-MM-DD" in deutscher Zeit */
	function tagKey(ms) {
		return new Date(ms).toLocaleDateString('en-CA', { timeZone: TZ });
	}

	/** "Heute", "Gestern" oder "13.10." (wie nb_fmt_tag) */
	function fmtTag(ms, klein) {
		var now = Date.now();
		var heute = tagKey(now);
		var t = tagKey(ms);
		if (t === heute) return klein ? 'heute' : 'Heute';
		var p = heute.split('-');
		var gestern = new Date(Date.UTC(+p[0], +p[1] - 1, +p[2] - 1)).toISOString().slice(0, 10);
		if (t === gestern) return klein ? 'gestern' : 'Gestern';
		return new Date(ms).toLocaleDateString('de-DE', { timeZone: TZ, day: '2-digit', month: '2-digit' });
	}

	function istHeute(ms) {
		return tagKey(ms) === tagKey(Date.now());
	}

	function fmtUhr(ms) {
		return new Date(ms).toLocaleTimeString('de-DE', { timeZone: TZ, hour: '2-digit', minute: '2-digit' }) + ' Uhr';
	}

	/** "Heute, 08:50 Uhr" bzw. "13.10., 18:14 Uhr" (wie nb_fmt_wann) */
	function fmtWann(ms, klein) {
		return fmtTag(ms, klein) + ', ' + fmtUhr(ms);
	}

	/** "heute", "gestern", "morgen", sonst "29.10." (wie nb_fmt_tag_rel) */
	function fmtTagRel(ms, klein) {
		var heute = tagKey(Date.now());
		var t = tagKey(ms);
		if (t === heute) return klein === false ? 'Heute' : 'heute';
		var p = heute.split('-');
		var gestern = new Date(Date.UTC(+p[0], +p[1] - 1, +p[2] - 1)).toISOString().slice(0, 10);
		var morgen = new Date(Date.UTC(+p[0], +p[1] - 1, +p[2] + 1)).toISOString().slice(0, 10);
		if (t === gestern) return klein === false ? 'Gestern' : 'gestern';
		if (t === morgen) return klein === false ? 'Morgen' : 'morgen';
		return new Date(ms).toLocaleDateString('de-DE', { timeZone: TZ, day: '2-digit', month: '2-digit' });
	}

	/** "14:50 Uhr" (heute), "gestern 15:49 Uhr", "morgen 14:00 Uhr", "29.10., 14:00 Uhr" (wie nb_fmt_zeit_rel) */
	function fmtZeitRel(ms, klein) {
		var tag = fmtTagRel(ms, klein);
		if (tag.toLowerCase() === 'heute') return fmtUhr(ms);
		return tag + (/^\d/.test(tag) ? ', ' : ' ') + fmtUhr(ms);
	}

	/** Zeitraum einer laufenden Stoerung in einem Satz (wie nb_zeitraum_satz); ende in ms oder null */
	function fmtZeitraum(start, ende, now, abgelaufen) {
		var satz = 'Seit ' + fmtZeitRel(start) + ' (' + fmtDauer(Math.max(60000, now - start)) + ')';
		if (ende !== null && ende > start && now > ende) satz += ' · länger als gemeldet, Ende war ' + fmtZeitRel(ende);
		else if (abgelaufen) satz += ' · länger als gemeldet';
		else if (ende !== null && ende > start) satz += ' · voraussichtlich bis ' + fmtZeitRel(ende);
		return satz;
	}

	/** Zeitbalken von Beginn bis gemeldetem Ende (wie nb_render_zeitbalken), null ohne Ende */
	function zeitbalken(start, ende, now, abgelaufen) {
		if (ende === null || ende <= start) return null;
		var ueber = abgelaufen || now > ende;
		var w = ueber ? 100 : Math.max(5, Math.min(100, 5 * Math.round(20 * (now - start) / (ende - start))));
		return el('div', { class: 'zeitbalken' + (ueber ? ' zeitbalken--ueber' : ''), 'aria-hidden': 'true' }, [el('div', { class: 'bar__fill', 'data-w': String(w) })]);
	}

	/** Ende einer Stoerung: am selben Tag nur die Uhrzeit (wie nb_fmt_bis) */
	function fmtBis(start, ende) {
		return 'bis ' + (tagKey(start) === tagKey(ende) ? fmtUhr(ende) : fmtWann(ende, true));
	}

	function relTime(ms) {
		var diff = Date.now() - ms;
		if (diff < 0) diff = 0;
		var min = Math.round(diff / 60000);
		if (min < 1) return 'gerade eben';
		if (min < 60) return 'vor ' + min + ' Min.';
		var h = Math.round(min / 60);
		if (h < 24) return 'vor ' + h + ' Std.';
		var d = Math.round(h / 24);
		return 'vor ' + d + (d === 1 ? ' Tag' : ' Tagen');
	}

	function plural(n, one, many) {
		return n + ' ' + (n === 1 ? one : many);
	}

	/* ---------- Aufbereitung ---------- */

	function prepare(data) {
		var liveById = {};
		(data.eilmeldungen_live || []).forEach(function (e) { if (e && e.id) liveById[e.id] = e; });

		var seen = {};
		var items = [];
		// Der Pendler-Titel der KI (aus der Historie) ersetzt den Nordbahn-Titel in der Anzeige
		function push(id, title, iso, live, kiTitel, kiText, wichtig) {
			var ms = Date.parse(iso || '');
			if (!id || isNaN(ms)) return;
			seen[id] = true;
			kiTitel = (kiTitel || '').trim();
			items.push({
				id: id, title: kiTitel || title || '', original: title || '', text: (kiText || '').trim(), ms: ms,
				stand: live && live.stand ? Date.parse(live.stand) : NaN,
				link: live && live.link ? live.link : '',
				live: !!live,
				wichtig: !!wichtig // Einstufung kommt vom Server (nb_wichtig_markieren)
			});
		}
		(data.eilmeldungen || []).forEach(function (e) { if (e) push(e.id, e.title, e.seen_at, liveById[e.id], e.ki_titel, e.ki_text, e.wichtig); });
		// Meldungen, die auf der Seite stehen, aber noch nicht in der Historie sind
		(data.eilmeldungen_live || []).forEach(function (e) { if (e && !seen[e.id]) push(e.id, e.title, e.stand, e, '', '', e.wichtig); });
		// Nach der angezeigten Zeit: Stand der Nordbahn, sonst Erfassung; aelteste zuerst
		items.sort(function (a, b) { return (isNaN(a.stand) ? a.ms : a.stand) - (isNaN(b.stand) ? b.ms : b.stand); });

		state.items = items;
	}

	/* ---------- DOM-Helfer ---------- */

	/** Linienname als farbiger Tag wie auf der Livekarte (RB61 blau, RB71 gruen, RB60 orange, S3 lila). */
	function linieTag(linie) {
		var name = String(linie || '');
		return el('span', { class: 'linie linie--' + name.toLowerCase().replace(/[^a-z0-9]/g, ''), text: name });
	}
	function el(tag, attrs, children) {
		var node = document.createElement(tag);
		if (attrs) {
			Object.keys(attrs).forEach(function (k) {
				if (k === 'class') node.className = attrs[k];
				else if (k === 'text') node.textContent = attrs[k];
				else node.setAttribute(k, attrs[k]);
			});
		}
		(children || []).forEach(function (c) {
			if (c === null || c === undefined) return;
			node.appendChild(typeof c === 'string' ? document.createTextNode(c) : c);
		});
		return node;
	}

	var SVG_NS = 'http://www.w3.org/2000/svg';
	function svgEl(tag, attrs) {
		var node = document.createElementNS(SVG_NS, tag);
		Object.keys(attrs || {}).forEach(function (k) {
			if (k === 'text') node.textContent = attrs[k];
			else node.setAttribute(k, attrs[k]);
		});
		return node;
	}

	function clear(node) {
		while (node.firstChild) node.removeChild(node.firstChild);
	}

	/* ---------- Kopf: Aktualitaet ---------- */

	function renderFreshness() {
		var box = document.getElementById('freshness');
		var busy = box.classList.contains('is-busy');
		clear(box);
		box.className = 'freshness' + (busy ? ' is-busy' : '');
		var received = state.data && state.data.received_at ? Date.parse(state.data.received_at) : NaN;
		if (isNaN(received)) {
			box.classList.add('is-empty');
			box.appendChild(el('span', { class: 'dot' }));
			box.appendChild(document.createTextNode('Noch keine Daten empfangen'));
			return;
		}
		// Eine Zeitangabe fuer die ganze Seite: der juengere Stand von Lagebild und Abfahrten
		var abf = departuresState.last;
		var abfMs = abf && (abf.ok || offline) && abf.fetched_at ? Date.parse(abf.fetched_at) : NaN;
		var latest = isNaN(abfMs) ? received : Math.max(received, abfMs);
		var stale = Date.now() - received > STALE_MS;
		if (stale) box.classList.add('is-stale');
		box.appendChild(el('span', { class: 'dot' }));
		var text = 'Aktualisiert ' + relTime(latest);
		if (stale) text += ', Störungsdaten veraltet (Stand ' + fmtDateTime(state.data.received_at) + ')';
		if (offline) {
			box.classList.add('is-stale');
			text = 'Offline · Stand ' + fmtStand(latest);
		}
		// Beim Nachladen eines alten Stands (etwa nach dem Zurueckholen der App) nicht mit
		// "veraltet" erschrecken, sondern sagen, was gerade passiert
		if (busy && Date.now() - latest > ALT_MS) {
			box.className = 'freshness is-busy is-empty';
			text = 'Daten werden geladen …';
		}
		box.title = 'Lagebild: ' + fmtDateTime(state.data.received_at) + (isNaN(abfMs) ? '' : ', Abfahrten: ' + fmtDateTime(abf.fetched_at)) + '. Antippen zum Aktualisieren';
		box.appendChild(document.createTextNode(text));
		box.appendChild(refreshIcon());
		box.appendChild(el('span', { class: 'visually-hidden', text: ', jetzt aktualisieren' }));
	}

	/** Uhrzeit eines Stands, aelter als heute mit Datum. */
	function fmtStand(ms) {
		var iso = new Date(ms).toISOString();
		return tagKey(ms) === tagKey(Date.now()) ? fmtClock(iso) + ' Uhr' : fmtDateTime(iso);
	}

	/** Kreispfeil hinter der Zeitangabe: zeigt, dass ein Tipp nachlaedt, und dreht sich dabei. */
	function refreshIcon() {
		var ns = 'http://www.w3.org/2000/svg';
		var svg = document.createElementNS(ns, 'svg');
		svg.setAttribute('class', 'freshness__icon');
		svg.setAttribute('viewBox', '0 0 24 24');
		svg.setAttribute('aria-hidden', 'true');
		var path = document.createElementNS(ns, 'path');
		path.setAttribute('d', 'M17.65 6.35A7.96 7.96 0 0 0 12 4a8 8 0 1 0 7.74 10h-2.08A6 6 0 1 1 12 6c1.66 0 3.14.69 4.22 1.78L13 11h7V4l-2.35 2.35Z');
		svg.appendChild(path);
		return svg;
	}

	/* ---------- Lagebild ---------- */

	/**
	 * Fuellt eine der drei Lagekarten: Stufe ok, warn, alert oder unknown, Titel, optionale
	 * Zweitzeile und optionaler Link zur Meldung (wie nb_render_status_card: die ganze Karte klickbar).
	 */
	function setStatus(id, level, title, detail, link) {
		var box = document.getElementById(id);
		if (!box) return;
		box.className = 'card status status--' + level + (link ? ' status--link' : '');
		clear(box);
		// Statuspunkt, Farbe aus der Stufe (wie vor jeder Abfahrt)
		box.appendChild(el('div', { class: 'status__icon', 'aria-hidden': 'true' }));
		var h = el('h2', { class: 'status__title' }, [link ? el('a', { class: 'status__link', href: link, text: title }) : title]);
		if (detail) h.appendChild(el('small', { text: detail }));
		box.appendChild(h);
		renderKompakt();
	}

	/* Lagekarten kompakt (wie nb_status_kompakt): alle gruen ergibt eine Karte "Alles planmaessig",
	   sonst nur die nicht gruenen Karten und darunter eine Zeile mit den gruenen. Unbekannt ist nicht gruen. */
	var STATUS_NAMEN = { 'status-infra': 'Infrastruktur', 'status-eil': 'Eilmeldungen', 'status-betrieb': 'Nordbahn', 'status-s3': 'S3' };

	/** "A", "A und B", "A, B und C" (wie nb_aufzaehlung). */
	function aufzaehlung(teile) {
		return teile.length > 1 ? teile.slice(0, -1).join(', ') + ' und ' + teile[teile.length - 1] : (teile[0] || '');
	}

	function renderKompakt() {
		var alles = document.getElementById('status-alles');
		var rest = document.getElementById('status-rest');
		if (!alles || !rest) return;
		// Die S3-Karte zaehlt nur, solange die S3 als Ausweg gebraucht wird (s3Bedarf)
		var s3Karte = document.getElementById('status-s3');
		if (s3Karte && !s3Bedarf.an) s3Karte.hidden = true;
		var karten = Object.keys(STATUS_NAMEN).map(function (id) { return document.getElementById(id); })
			.filter(function (k) { return k && (k.id !== 'status-s3' || s3Bedarf.an); });
		var gruen = karten.filter(function (k) { return k.classList.contains('status--ok'); });
		var allesGruen = gruen.length === karten.length;
		karten.forEach(function (k) { k.hidden = allesGruen || k.classList.contains('status--ok'); });
		alles.hidden = !allesGruen;
		var eil = document.querySelector('#status-eil small');
		var detail = 'Keine Störung oder Eilmeldung, Nordbahn' + (s3Karte && s3Bedarf.an ? ' und S3' : '') + ' planmäßig'
			+ (eil && eil.textContent ? ' · ' + eil.textContent.replace('Letzte ', 'letzte Eilmeldung ') : '');
		var small = alles.querySelector('small');
		if (small) small.textContent = detail;
		else alles.querySelector('.status__title').appendChild(el('small', { text: detail }));
		var text = !allesGruen && gruen.length ? aufzaehlung(gruen.map(function (k) { return STATUS_NAMEN[k.id]; })) + ' ok' : '';
		rest.textContent = text;
		rest.hidden = text === '';
	}

	var EIL_AKUT_MS = 4 * 3600 * 1000;   // so lange gilt eine Eilmeldung hoechstens als akut
	var EIL_HINWEIS_MS = 12 * 3600 * 1000; // bis dahin nennt die gruene Karte "Letzte vor …" (wie NB_EIL_HINWEIS_S)

	/**
	 * Akut (wie nb_eil_akut): juenger als vier Stunden und noch auf nordbahn.de. Was die
	 * Nordbahn entfernt hat, ist erledigt; war nordbahn.de nicht lesbar, zaehlt nur das Alter.
	 */
	function eilAkut(it, now) {
		var ms = isNaN(it.stand) ? it.ms : it.stand;
		if (ms < now - EIL_AKUT_MS) return false;
		var data = state.data;
		return it.live || !(data && data.quellen && data.quellen.nordbahn_ok);
	}

	/**
	 * Hinweis ohne spuerbare Folgen (wie nb_stoerung_hinweis): Urteil der KI (ki_folgen = keine),
	 * sonst nur ohne jede Wirkung auf den Nahverkehr und ohne schwere Einschraenkung.
	 */
	function istHinweis(st) {
		var folgen = st.ki_folgen || '';
		if (folgen) return folgen === 'keine';
		return Array.isArray(st.wirkungen) && st.wirkungen.length === 0 && String(st.einschraenkung || '').trim().toLowerCase() !== 'schwer';
	}

	function renderStatus() {
		var section = document.getElementById('status');
		if (!section) return;

		var data = state.data;
		var hasData = data && data.received_at;
		var alle = hasData ? data.stoerungen || [] : [];
		var list = alle.filter(function (st) { return !istHinweis(st); });
		var hinweise = alle.length - list.length;
		var ok = hasData && data.quellen && data.quellen.strecken_info_ok;

		// Karte 1: Infrastruktur laut strecken-info.de. Stuft strecken-info alle
		// Stoerungen als "leicht" ein, bleibt die Karte orange; ab "mittel" wird sie rot.
		// Hinweise ohne Folgen zaehlen nicht, die gruene Karte nennt sie klein.
		// Laeuft etwas, nennt die zweite Zeile die Stoerung beim Namen (wie nb_status_infra): die
		// Stoerungskarten mit dem ganzen Text stehen erst unter den Abfahrten.
		var schwer = list.filter(function (st) { return !/^leicht/i.test(st.einschraenkung || ''); }).length;
		var now = Date.now();
		var wer = '';
		if (list.length === 1) {
			var kurz = stoerungKurzzeit(list[0], now);
			wer = stoerungTitel(list[0]) + (kurz ? ' · ' + kurz : '');
		} else if (list.length) {
			// hoechstens zwei Titel (wie nb_status_infra), ab der dritten "2 weitere"
			wer = list.slice(0, 2).map(stoerungTitel).join(' · ') + (list.length > 2 ? ' · ' + plural(list.length - 2, 'weitere', 'weitere') : '');
		}
		// Ziel der Karte (wie nb_status_infra_link): eine Stoerung ihre Seite, mehrere die Liste "Aktiv"
		var infraLink = list.length === 1 && list[0].key ? ereignisLink('stoerung', list[0].key, stoerungTitel(list[0])) : root() + 'aktuell/';
		if (!hasData) setStatus('status-infra', 'unknown', 'Noch keine Daten');
		else if (list.length === 0 && (ok || hinweise)) setStatus('status-infra', 'ok', 'Keine Infrastrukturstörung', hinweise ? plural(hinweise, 'Hinweis ohne Folgen', 'Hinweise ohne Folgen') : '');
		else if (list.length === 0) setStatus('status-infra', 'unknown', 'Störungsdaten gerade nicht abrufbar', 'strecken-info.de antwortet nicht');
		else if (schwer === 0) setStatus('status-infra', 'warn', plural(list.length, 'leichte Infrastrukturstörung', 'leichte Infrastrukturstörungen'), wer, infraLink);
		else setStatus('status-infra', 'alert', plural(list.length, 'Infrastrukturstörung', 'Infrastrukturstörungen'), wer, infraLink);

		// Karte 2: Eilmeldungen der Nordbahn, akut siehe eilAkut
		var last = state.items.length ? state.items[state.items.length - 1] : null;
		var akut = state.items.filter(function (it) { return eilAkut(it, now); }).pop();
		if (!hasData) {
			setStatus('status-eil', 'unknown', 'Noch keine Daten');
		} else if (!last) {
			setStatus('status-eil', 'ok', 'Keine akuten Eilmeldungen');
		} else if (!akut) {
			var lastMs = isNaN(last.stand) ? last.ms : last.stand;
			setStatus('status-eil', 'ok', 'Keine akuten Eilmeldungen', now - lastMs <= EIL_HINWEIS_MS ? 'Letzte ' + relTime(lastMs) : '');
		} else {
			var akutMs = isNaN(akut.stand) ? akut.ms : akut.stand;
			setStatus('status-eil', now - akutMs < 3600 * 1000 ? 'alert' : 'warn', 'Eilmeldung ' + relTime(akutMs), akut.title,
				akut.id ? ereignisLink('eilmeldung', akut.id, akut.title || akut.id) : '');
		}

		alertState.stoerungen = list.length;
		alertState.stoerungenSchwer = schwer;
		updateBadge();
		notifyNew(list.map(function (st) {
			var t = st.ki_titel || st.titel || 'Störung';
			var b = st.ki_text || st.text || '';
			return { id: 'st:' + st.key, title: 'Infrastrukturstörung', body: t + (b ? ': ' + b : ''), ansage: 'Neue Infrastrukturstörung: ' + t };
		}), 'st');

		// Die Karten stehen im Bereich "Aktuelle Meldungen" unter den Abfahrten; ob Liste und
		// Bereich sichtbar sind, entscheidet wegAnwenden fuer Karten und Meldungen zusammen
		var ul = document.getElementById('incidents');
		if (ul) {
			clear(ul);
			list.forEach(function (s) { ul.appendChild(renderIncident(s)); });
			wegAnwenden();
		}
	}

	/** Titel einer Stoerung fuer die Anzeige (wie nb_stoerung_titel): Pendler-Titel der KI, sonst der Originaltitel. */
	function stoerungTitel(st) {
		return String(st.ki_titel || st.titel || '').trim() || 'Störung';
	}

	/**
	 * Kurzangabe zum Zeitraum einer laufenden Stoerung fuer die Lagekarte (wie nb_stoerung_kurzzeit):
	 * "voraussichtlich bis 15:28 Uhr", nach dem gemeldeten Ende "länger als gemeldet", ohne Ende
	 * "seit 13:28 Uhr".
	 */
	function stoerungKurzzeit(st, now) {
		var start = Date.parse(st.beginn || ''), ende = Date.parse(st.ende || '');
		if (!isNaN(ende) && !isNaN(start) && ende <= start) ende = NaN;
		if (st.abgelaufen || (!isNaN(ende) && now > ende)) return 'länger als gemeldet';
		if (!isNaN(ende)) return 'voraussichtlich bis ' + fmtZeitRel(ende);
		return isNaN(start) ? '' : 'seit ' + fmtZeitRel(start);
	}

	/**
	 * Karte 3: laeuft der Fahrplan? Zaehlt Ausfaelle, Umleitungen ueber Altona (bei RB61/RB71,
	 * die RB60 faehrt planmaessig ab Altona) und Verspaetungen ab zehn Minuten und setzt sie ins
	 * Verhaeltnis zu allen angezeigten Zuegen: bis zu einem Viertel betroffen ist eine Warnung,
	 * darueber eine Stoerung.
	 */
	var BETRIEB_ALERT_ANTEIL = 0.25;

	/**
	 * Aktiver Sonderfahrplan, nach dem RB61 und RB71 planmaessig ab/bis Altona fahren
	 * (wie nb_baufahrplan): dann sind Fahrten ueber Altona keine Umleitung.
	 */
	function baufahrplan(data) {
		var heute = new Date().toLocaleDateString('sv-SE', { timeZone: TZ });
		var treffer = null;
		((data && data.sonderfahrplaene) || []).some(function (s) {
			var titel = s.title || '';
			if (s.von <= heute && heute <= s.bis && /RB\s?(61|71)/i.test(titel) && /\b(ab|bis|nach|in)\s+(hamburg-)?altona\b/i.test(titel)) {
				treffer = s;
				return true;
			}
			return false;
		});
		return treffer;
	}

	/** "Bis 02.11.: Alle Züge …" (wie nb_baufahrplan_text). */
	function baufahrplanText(bau) {
		var text = (bau.title || '').replace(/^[^:]*\d{1,2}\.\d{1,2}\.(\d{2,4})?\s*:\s*/, '');
		var m = /^\d{4}-(\d{2})-(\d{2})$/.exec(bau.bis || '');
		return (m ? 'Bis ' + m[2] + '.' + m[1] + '.: ' : '') + text;
	}

	/* S3 nur als Ausweg (wie nb_s3_noetig): Lagekarte und Tafeln der S3 erscheinen erst, wenn
	   unter den naechsten Nordbahnzuegen einer ausfaellt, nur ab/bis einem Zwischenhalt faehrt
	   oder mindestens S3_VERSPAETUNG_MIN Minuten zu spaet ist. Damit die S3 nicht bei jedem
	   Abruf auf- und zuklappt, bleibt sie danach noch S3_NACHLAUF_MS stehen. */
	var S3_VERSPAETUNG_MIN = 15;
	var S3_NACHLAUF_MS = 10 * 60 * 1000;
	var s3Bedarf = (function () {
		var section = document.getElementById('s3');
		var an = !!(section && section.hasAttribute('data-noetig'));
		return { an: an, zuletzt: an ? Date.now() : 0 };
	})();

	function s3Noetig(result) {
		var noetig = false;
		['hin', 'rueck'].forEach(function (key) {
			(result.richtungen[key] || []).slice(0, 6).forEach(function (d) {
				if (d.ersatz_fuer) return;
				if ((d.teil && !d.teil.plan) || (d.ausfall && !d.ersatz) || (!d.ausfall && d.verspaetung >= S3_VERSPAETUNG_MIN)) noetig = true;
			});
		});
		return noetig;
	}

	function updateS3Bedarf(result) {
		var section = document.getElementById('s3');
		if (!section || !result || !result.richtungen) return; // ohne Abfahrten bleibt es, wie es ist
		var now = Date.now();
		var vorher = s3Bedarf.an;
		if (result.ok && s3Noetig(result)) { s3Bedarf.an = true; s3Bedarf.zuletzt = now; }
		else if (s3Bedarf.an && now - s3Bedarf.zuletzt > S3_NACHLAUF_MS) s3Bedarf.an = false;
		section.hidden = !s3Bedarf.an;
		if (s3Bedarf.an && !vorher) refreshSbahn();
		// die S3-Lagekarte blendet renderKompakt mit ein oder aus (setStatus in renderBetrieb)
	}

	function renderBetrieb(result) {
		var card = document.getElementById('status-betrieb');
		if (!result) {
			// Vom Server gerenderte Karte stehen lassen, bis die ersten Abfahrten da sind
			if (card && card.hasAttribute('data-ssr')) return;
			setStatus('status-betrieb', 'unknown', 'Lade Nordbahn …');
			return;
		}
		if (card) card.removeAttribute('data-ssr');
		updateS3Bedarf(result);
		if (!result.richtungen) { setStatus('status-betrieb', 'unknown', 'Nordbahn-Lage unbekannt'); return; }
		var bau = baufahrplan(state.data);
		var total = 0, ausfaelle = 0, umleitungen = 0, verspaetet = 0, maxDelay = 0, teil = 0, teilOrt = '';
		['hin', 'rueck'].forEach(function (key) {
			(result.richtungen[key] || []).slice(0, 6).forEach(function (d) {
				if (d.ersatz_fuer) return; // Ersatzzug ist schon ueber den Ausfall erfasst
				total++;
				var rb60 = /RB\s?60/i.test(d.linie || '');
				var altona = !rb60 && (/altona/i.test(d.ab || '') || /altona/i.test(d.ziel || '') || !!d.ersatz);
				if (d.teil && !d.teil.plan) { teil++; teilOrt = d.teil.name; }
				else if (d.ausfall && !d.ersatz) ausfaelle++;
				else if (altona && !bau) umleitungen++;
				else if (d.verspaetung >= 10) { verspaetet++; maxDelay = Math.max(maxDelay, d.verspaetung); }
			});
		});
		var betroffen = ausfaelle + umleitungen + verspaetet + teil;
		var bauText = bau ? baufahrplanText(bau) : '';
		if (!total || !betroffen) {
			if (bau && result.ok) setStatus('status-betrieb', 'warn', 'Nordbahn fährt nach Baufahrplan', bauText);
			else setStatus('status-betrieb', result.ok ? 'ok' : 'unknown', result.ok ? 'Nordbahn fährt planmäßig' : 'Nordbahn-Lage unbekannt');
			return;
		}
		var parts = [];
		if (ausfaelle) parts.push(plural(ausfaelle, 'Zugausfall', 'Zugausfälle'));
		if (teil) parts.push(plural(teil, 'Zug', 'Züge') + ' nur ab/bis ' + teilOrt + (/pinneberg/i.test(teilOrt) ? ', dazwischen S-Bahn' : ''));
		if (umleitungen) parts.push(umleitungen === 1 ? 'Umleitung über Altona' : umleitungen + ' Umleitungen über Altona');
		if (verspaetet) parts.push('Verspätungen bis ' + maxDelay + ' Min');
		var anteil = betroffen / total;
		var level = anteil > BETRIEB_ALERT_ANTEIL ? 'alert' : 'warn';
		var prozent = Math.round(anteil * 100);
		setStatus('status-betrieb', level,
			level === 'alert' ? 'Nordbahn gestört' : (bau ? 'Nordbahn fährt nach Baufahrplan' : 'Nordbahn beeinträchtigt'),
			(bau ? bauText + ' · ' : '') + betroffen + ' von ' + total + ' Zügen (' + prozent + ' %): ' + parts.join(', '));
	}

	// Wie nb_wirkung_lesbar: Betriebskuerzel aus strecken-info in Klartext
	function wirkungLesbar(w) {
		w = String(w || '').trim();
		var k = w.toLowerCase();
		if (/\bggl\b|gegengleis|\bzs ?[68]\b/.test(k)) return 'Fahrt auf dem Gegengleis';
		if (/\beingl(\.|eisig)?\b/.test(k)) return 'Nur ein Gleis befahrbar';
		if (/\blangsamfahr|\blfst?\b/.test(k)) return 'Langsamfahrstelle';
		if (/\bsev\b/.test(k)) return 'Ersatzverkehr mit Bussen';
		return w ? w.charAt(0).toUpperCase() + w.slice(1) : '';
	}

	function renderIncident(s) {
		var meta = el('dl', { class: 'incident__meta' });
		function row(label, value) {
			if (!value) return;
			meta.appendChild(el('div', {}, [el('dt', { text: label }), el('dd', { text: value })]));
		}
		// Liegt der Pendler-Text der KI vor, reichen Titel, Text und Zeitraum; die technischen
		// Details zeigt die Karte nur, solange der Text noch fehlt.
		var ki = !!(s.ki_titel || s.ki_text);
		var titel = ki && s.ki_titel ? s.ki_titel : (s.titel || 'Störung');
		var text = ki && s.ki_text ? s.ki_text : (s.text || '');
		if (!ki) {
			var abschnitte = (s.abschnitte || []).map(function (a) {
				return [a.von, a.bis].filter(Boolean).join(' – ') + (a.strecke ? ' (Strecke ' + a.strecke + ')' : '');
			}).filter(Boolean).join(', ');
			row('Abschnitt', abschnitte || (s.betriebsstellen || []).join(', '));
			row('Auswirkung', (s.wirkungen || []).map(wirkungLesbar).filter(function (w, i, a) { return w && a.indexOf(w) === i; }).join(', '));
			row('Einschränkung', s.einschraenkung ? s.einschraenkung.charAt(0).toUpperCase() + s.einschraenkung.slice(1) : '');
		}
		// Zeitraum als Satz plus Zeitbalken (wie nb_render_incident). "abgelaufen": das gemeldete
		// Ende ist vorbei, die Stoerung dauert aber an.
		var now = Date.now();
		var start = Date.parse(s.beginn || '');
		if (isNaN(start)) start = now;
		var ende = Date.parse(s.ende || '');
		ende = isNaN(ende) ? null : ende;

		return el('li', s.key ? { class: 'card incident', 'data-weg-id': 'st:' + s.key } : { class: 'card incident' }, [
			el('h3', { class: 'incident__title', text: titel }),
			text ? el('p', { class: 'incident__text' }, [text, ki && s.ki_text ? ' ' : null, ki && s.ki_text ? kiMarke() : null]) : null,
			el('p', { class: 'zeitraum', text: fmtZeitraum(start, ende, now, !!s.abgelaufen) }),
			zeitbalken(start, ende, now, !!s.abgelaufen),
			meta.childNodes.length ? meta : null,
			s.key ? el('p', { class: 'incident__link' }, [el('a', { href: ereignisLink('stoerung', s.key, s.ki_titel || s.titel), text: 'Details und Verlauf' })]) : null,
			s.key ? wegKnopf('incident__weg', 'Störung') : null
		]);
	}

	/* ---------- Aktuelle Meldungen ---------- */

	var STOERUNG_NACHLAUF_MS = 3600 * 1000; // aufgehobene Stoerung bleibt so lange stehen (wie NB_STOERUNG_NACHLAUF_S)

	/** Aufgehobene Stoerungen aus dem Logbuch, juengste zuerst (wie nb_verlauf_items). */
	function verlaufItems(data) {
		var aktiv = {};
		(data.stoerungen || []).forEach(function (s) { if (s.key) aktiv[s.key] = true; });
		var out = [];
		(data.stoerungen_verlauf || []).forEach(function (e) {
			if (!e || !e.key || aktiv[e.key] || istHinweis(e)) return;
			var start = Date.parse(e.first_seen), ende = Date.parse(e.last_seen);
			if (isNaN(start) || isNaN(ende)) return;
			out.push({ key: e.key, titel: (e.ki_titel || e.titel || 'Störung').trim(), text: (e.ki_text || '').trim(), start: start, ende: Math.max(start, ende) });
		});
		return out.sort(function (a, b) { return b.start - a.start; }); // juengster Beginn zuerst
	}

	function fmtDauer(ms) {
		var min = Math.round(ms / 60000);
		if (min < 60) return Math.max(1, min) + ' Min.';
		var h = Math.floor(min / 60), rest = min % 60;
		if (h >= 24) { var d = Math.floor(h / 24); h %= 24; return d + (d === 1 ? ' Tag' : ' Tage') + (h ? ' ' + h + ' Std.' : ''); }
		return h + ' Std.' + (rest ? ' ' + rest + ' Min.' : '');
	}

	/**
	 * Was gerade gilt, aus allen Quellen (wie nb_aktuelle_meldungen): akute Eilmeldungen (eilAkut),
	 * Stoerungen bis eine Stunde nach der Aufhebung, ungeplante HVV-Meldungen, die
	 * jetzt gelten. Geplante HVV-Meldungen bleiben draussen, inhaltsgleiche zaehlen einmal.
	 */
	function aktuelleMeldungen(now) {
		var liste = [];
		verlaufItems(state.data).forEach(function (it) {
			if (it.ende >= now - STOERUNG_NACHLAUF_MS) liste.push({ art: 'stoerung', ts: it.start, titel: it.titel, text: it.text, link: ereignisLink('stoerung', it.key, it.titel), meta: fmtBis(it.start, it.ende) + ' · ' + fmtDauer(it.ende - it.start), wegId: 'st:' + it.key });
		});
		state.items.forEach(function (it) {
			var ms = isNaN(it.stand) ? it.ms : it.stand;
			if (eilAkut(it, now)) liste.push({ art: 'eilmeldung', ts: ms, titel: it.title || it.id, text: it.text, link: ereignisLink('eilmeldung', it.id, it.title || it.id), meta: '', wegId: it.id ? 'eil:' + it.id : '' });
		});
		var gesehen = {};
		(state.hvv || []).forEach(function (m) {
			if (!m || !m.aktiv || m.geplant) return;
			var schluessel = (m.linien || []).join(',') + '|' + (m.von || '') + '|' + (m.bis || '');
			if (gesehen[schluessel]) return;
			gesehen[schluessel] = true;
			var von = Date.parse(m.von || '');
			liste.push({ art: 'hvv', ts: !isNaN(von) ? von : (Date.parse(m.stand || '') || now), meldung: m });
		});
		liste.sort(function (a, b) { return b.ts - a.ts; });
		return liste;
	}

	/** Dezente Kennzeichnung KI-formulierter Texte (Art. 50 Abs. 4 KI-VO), wie nb_ki_marke(). */
	function kiMarke() {
		return el('span', { class: 'ki-marke', title: 'Text von einer KI formuliert', text: 'KI-formuliert' });
	}

	/** Stoerung oder Eilmeldung als Listeneintrag (wie nb_render_wichtig_eintrag), mit Knopf zum Wegklicken. */
	function meldungEintrag(it) {
		var meta = el('p', { class: 'feed__meta' }, [it.meta]);
		if (it.text) { if (it.meta) meta.appendChild(el('br')); meta.appendChild(document.createTextNode(it.text)); meta.appendChild(document.createTextNode(' ')); meta.appendChild(kiMarke()); }
		var attrs = istHeute(it.ts) ? { class: 'is-heute' } : {};
		if (it.wegId) attrs['data-weg-id'] = it.wegId;
		var rubrik = it.art === 'stoerung' ? 'Störung' : 'Eilmeldung';
		return el('li', attrs, [
			el('div', { class: 'feed__time' }, [fmtWann(it.ts)]),
			el('div', {}, [
				el('p', { class: 'feed__kicker feed__kicker--' + it.art, text: rubrik }),
				el('p', { class: 'feed__title' }, [el('a', { href: it.link, text: it.titel })]),
				it.meta || it.text ? meta : null
			]),
			it.wegId ? wegKnopf('feed__weg', rubrik) : null
		]);
	}

	/* ---------- Meldungen wegklicken ---------- */

	/*
	 * Jede Meldung auf der Startseite (Stoerungskarten, "Aktuelle Meldungen", geplante
	 * Fahrplanaenderungen) traegt eine Kennung in data-weg-id: eil:<id>, st:<key>, hvv:<id>
	 * oder sf:<id>. Wer sie wegklickt, sieht sie
	 * in diesem Browser sieben Tage lang nicht mehr; die Kennungen liegen in localStorage.
	 * Die Lagekarten oben zeigen weiter die ganze Lage; unter /aktuell/ (Meldungen,
	 * Reiter "Aktiv") steht immer alles, auch das Weggeklickte.
	 */
	var WEG_KEY = 'nordbahn.meldungen.weg';   // { "<kennung>": <Zeitpunkt des Wegklickens in ms> }
	var WEG_MAX_MS = 7 * 24 * 3600 * 1000;     // so lange bleibt ein Eintrag gemerkt

	/** Knopf zum Wegklicken (wie nb_weg_knopf), hier gleich sichtbar. */
	function wegKnopf(klasse, art) {
		return el('button', { type: 'button', class: klasse, 'aria-label': art + ' ausblenden', title: 'Diese Meldung für mich ausblenden', text: '\u00d7' });
	}

	/** Weggeklickte Meldungen aus dem Browser; alte Eintraege fallen beim Lesen weg. */
	function wegLesen() {
		var weg = {};
		try { weg = JSON.parse(storage('get', WEG_KEY) || '{}') || {}; } catch (e) { weg = {}; }
		var grenze = Date.now() - WEG_MAX_MS, out = {};
		Object.keys(weg).forEach(function (id) { if (typeof weg[id] === 'number' && weg[id] >= grenze) out[id] = weg[id]; });
		return out;
	}

	function wegSchreiben(weg) {
		storage('set', WEG_KEY, JSON.stringify(weg));
	}

	/** Versteckt die weggeklickten unter den Eintraegen, liefert die Zahl der sichtbaren. */
	function wegZaehlen(lis, weg) {
		var sichtbar = 0;
		Array.prototype.forEach.call(lis, function (li) {
			var id = li.getAttribute('data-weg-id');
			li.hidden = !!(id && weg[id]);
			if (!li.hidden) sichtbar++;
		});
		return sichtbar;
	}

	/**
	 * Wendet die Auswahl auf Stoerungskarten und "Aktuelle Meldungen" an, egal ob sie vom
	 * Server oder vom Script kommen: weggeklickte Eintraege werden versteckt, die Knoepfe
	 * sichtbar. Beide stehen im selben Bereich unter den Abfahrten; bleibt in einer Liste
	 * nichts uebrig, verschwindet sie, ohne Karte und ohne Meldung der ganze Bereich wie
	 * bei ruhiger Lage.
	 */
	function wegAnwenden() {
		var weg = wegLesen();
		Array.prototype.forEach.call(document.querySelectorAll('.feed__weg, .incident__weg'), function (b) { b.hidden = false; });
		var ul = document.getElementById('incidents');
		var karten = ul ? wegZaehlen(ul.querySelectorAll(':scope > li'), weg) : 0;
		if (ul) ul.hidden = !karten;
		var section = document.getElementById('meldungen');
		var box = document.getElementById('meldungen-inhalt');
		var meldungen = box ? wegZaehlen(box.querySelectorAll('#meldungen-feed > li'), weg) : 0;
		if (box) box.hidden = !meldungen;
		// Pendlermeldungen (pendler.js) halten den Bereich ebenso offen
		var pd = document.getElementById('pendler-start');
		var pendler = pd && !pd.hidden ? 1 : 0;
		if (section) section.hidden = !(karten + meldungen + pendler);
		pdEinladen(karten);
		// Ausblick auf geplante Fahrplanaenderungen (nur vom Server gerendert, Kennung sf:<id>)
		var ausblick = document.getElementById('ausblick');
		if (ausblick) ausblick.hidden = !wegZaehlen(ausblick.querySelectorAll('#ausblick-feed > li'), weg);
	}

	/** Klick auf ×: blendet die Meldung des Eintrags aus. */
	function bindWeg() {
		document.addEventListener('click', function (ev) {
			var btn = ev.target && ev.target.closest ? ev.target.closest('.feed__weg, .incident__weg') : null;
			var li = btn ? btn.closest('[data-weg-id]') : null;
			if (!li) return;
			var weg = wegLesen();
			weg[li.getAttribute('data-weg-id')] = Date.now();
			wegSchreiben(weg);
			wegAnwenden();
		});
	}

	/** Liste im Bereich "Aktuelle Meldungen" (wie nb_render_aktuelle_meldungen), unter den Stoerungskarten. */
	function renderMeldungen() {
		var section = document.getElementById('meldungen');
		var box = document.getElementById('meldungen-inhalt');
		if (!section || !box || !state.data) return;
		// Mit HVV-Zugang den Stand vom Server stehen lassen, bis api/s3 geantwortet hat
		if (section.hasAttribute('data-hvv') && state.hvv === null) return;
		var now = Date.now();
		var liste = aktuelleMeldungen(now);
		clear(box);
		if (liste.length) {
			var ol = el('ol', { class: 'feed', id: 'meldungen-feed' });
			liste.forEach(function (it) { ol.appendChild(it.art === 'hvv' ? hvvEintrag(it.meldung, now) : meldungEintrag(it)); });
			box.appendChild(ol);
		}
		// Ohne Meldung und ohne Stoerungskarte bleibt der Bereich ganz weg
		wegAnwenden();
	}

	/* ---------- Abfahrten ---------- */

	var DEPARTURES_MS = 60 * 1000;

	/** "in 7 Min" auf Basis der Prognose, ab 60 Minuten nichts mehr. */
	function fmtCountdown(iso) {
		var diff = Math.round((Date.parse(iso) - Date.now()) / 60000);
		if (isNaN(diff) || diff > 59) return '';
		if (diff <= 0) return 'jetzt';
		return 'in ' + diff + ' Min';
	}

	/**
	 * Vormittags steht die Fahrt in die Stadt oben, nachmittags der Rueckweg; gilt fuer Nordbahn
	 * und S3. Auf dem Handy zeigt die Seite nur eine Richtung, die Tabs (.richtung) waehlen sie
	 * fuer beide Bereiche. Der Server setzt Klassen und Tabs schon nach der Tageszeit
	 * (nb_richtung_jetzt), das Script aendert nur noch etwas, wenn eine Wahl gemerkt ist.
	 */
	var richtungState = { wahl: null };
	var routeBereit = false;        // Routenleiste erst nach initRoute neu beschriften
	var RICHTUNG_KEY = 'nordbahn.richtung';      // { r: 'hin'|'rueck', t: Zeitpunkt der Wahl in ms }
	var RICHTUNG_MAX_MS = 4 * 3600 * 1000;        // so lange gilt eine Wahl gegen die Tageszeit

	/** Richtung nach der Tageszeit: vormittags in die Stadt, ab 12 Uhr zurueck (wie nb_richtung_jetzt). */
	function richtungNachUhrzeit() {
		var hour = parseInt(new Date().toLocaleTimeString('de-DE', { timeZone: TZ, hour: '2-digit', hour12: false }), 10);
		return hour >= 12 ? 'rueck' : 'hin';
	}

	function aktuelleRichtung() {
		return richtungState.wahl || richtungNachUhrzeit();
	}

	/**
	 * Eine Wahl gegen die Tageszeit (Spaetschicht: nachmittags in die Stadt) ueberlebt das
	 * stuendliche Neuladen und die Rueckkehr in die App: sie liegt vier Stunden lang in
	 * sessionStorage. Wer zurueck auf die Richtung der Tageszeit tippt, loescht sie wieder.
	 */
	function richtungMerken(r) {
		try {
			if (r === richtungNachUhrzeit()) window.sessionStorage.removeItem(RICHTUNG_KEY);
			else window.sessionStorage.setItem(RICHTUNG_KEY, JSON.stringify({ r: r, t: Date.now() }));
		} catch (e) { /* privater Modus: die Wahl gilt dann bis zum Neuladen */ }
	}

	function richtungLesen() {
		try {
			var w = JSON.parse(window.sessionStorage.getItem(RICHTUNG_KEY) || 'null');
			if (w && (w.r === 'hin' || w.r === 'rueck') && Date.now() - w.t < RICHTUNG_MAX_MS) return w.r;
		} catch (e) { /* egal */ }
		return null;
	}

	function orderBoards() {
		var r = aktuelleRichtung();
		Array.prototype.forEach.call(document.querySelectorAll('.boards'), function (boards) {
			boards.classList.toggle('boards--rueck-first', r === 'rueck');
			boards.classList.toggle('boards--nur-hin', r === 'hin');
			boards.classList.toggle('boards--nur-rueck', r === 'rueck');
		});
		Array.prototype.forEach.call(document.querySelectorAll('.richtung__tab'), function (b) {
			b.setAttribute('aria-pressed', b.getAttribute('data-richtung') === r ? 'true' : 'false');
		});
		if (routeBereit) applyRoute();
		if (sbahnBereit) applySbahn();
	}

	function initRichtung() {
		richtungState.wahl = richtungLesen();
		Array.prototype.forEach.call(document.querySelectorAll('.richtung__tab'), function (b) {
			b.addEventListener('click', function () {
				richtungState.wahl = b.getAttribute('data-richtung');
				richtungMerken(richtungState.wahl);
				orderBoards();
				track('Richtung', { richtung: richtungState.wahl });
			});
		});
	}

	function fmtClock(iso) {
		var dt = new Date(iso);
		if (isNaN(dt)) return '--:--';
		return dt.toLocaleTimeString('de-DE', { timeZone: TZ, hour: '2-digit', minute: '2-digit' });
	}

	/**
	 * Platzhalterzeilen, solange die Abfahrten laden (wie nb_render_board_skelett): die Tafel
	 * hat von Anfang an etwa ihre spaetere Hoehe, die Seite springt nicht. Stehen schon
	 * Platzhalter da (vom Server), bleiben sie stehen.
	 */
	function skelettZeilen(list) {
		if (list.querySelector('.dep--skelett')) return;
		clear(list);
		for (var i = 0; i < 6; i++) {
			list.appendChild(el('li', { class: 'dep dep--skelett', 'aria-hidden': 'true' }, [
				el('span', { class: 'dep__dot' }),
				el('div', { class: 'dep__time' }, [el('span', { class: 'skelett' })]),
				el('div', { class: 'dep__line' }, [el('span', { class: 'skelett' })]),
				el('div', { class: 'dep__dest' }, [el('span', { class: 'skelett' })]),
				el('div', { class: 'dep__platform' }, [el('span', { class: 'skelett' })])
			]));
		}
		list.appendChild(el('li', { class: 'visually-hidden board__lade', text: 'Lade Abfahrten …' }));
	}

	/**
	 * Ankunft einer Zeile dort, wo sie fuer den Pendler zaehlt (wie nb_ankunft): Richtung Hamburg
	 * am letzten Halt, den der Zug heute bedient, auf dem Rueckweg am Heimatbahnhof. Aus dem
	 * Laufweg der Zeile; null ohne Laufweg, bei einem Ausfall oder wenn der Halt fehlt.
	 */
	function ankunft(d, key) {
		var lauf = d.lauf;
		if (!lauf || lauf.length < 2 || d.ausfall) return null;
		var h = null, i;
		if (d.an_id) {
			// Ziel ist ein bestimmter Hamburger Bahnhof (hamburgFilter): die Ankunft dort
			for (i = 1; i < lauf.length; i++) { if (hhId(lauf[i].id, lauf[i].name) === d.an_id) { h = lauf[i]; break; } }
		} else if (key === 'rueck' || istStrecke()) {
			for (i = 1; i < lauf.length; i++) { if (lauf[i].heimat) { h = lauf[i]; break; } }
		} else {
			for (i = lauf.length - 1; i >= 1; i--) { if (!lauf[i].ausfall) { h = lauf[i]; break; } }
		}
		if (!h || !h.zeit) return null;
		return { id: h.id || '', name: h.name || '', zeit: h.zeit, ist: h.ist || null, verspaetung: h.verspaetung || 0, ausfall: !!h.ausfall };
	}

	/**
	 * Die Ankunft als kleine Zeile unter dem Ziel: "an 10:41" Richtung Hamburg (das Ziel steht im
	 * Chip daneben), "an Prisdorf 17:31" auf dem Rueckweg, verspaetet mit Prognose und "(+14)".
	 * Haelt der Zug heute nicht am Heimatbahnhof, steht das statt der Zeit da. Null, wenn es
	 * nichts zu sagen gibt oder die Zeile die Ankunft schon nennt (endet heute vorzeitig).
	 */
	/**
	 * Zeitspalte einer verspaeteten Abfahrt: gross und rot die erwartete Zeit, darunter die
	 * Planzeit durchgestrichen mit "+9". So steht die Zeit, auf die es ankommt, ganz oben.
	 */
	function zeitSpaet(plan, ist, min) {
		return el('div', { class: 'dep__time' }, [
			el('span', { class: 'dep__ist', text: ist }),
			el('small', { class: 'dep__plan' }, [el('s', { text: plan }), '\u00a0', el('b', { text: '+' + min })])
		]);
	}

	/** "an Prisdorf 22:49 ~~22:40~~": erwartete Ankunft rot, die Planzeit durchgestrichen dahinter. */
	function ankunftSpaet(zeile, ist, plan) {
		zeile.appendChild(el('span', { class: 'dep__an-spaet', text: ist }));
		zeile.appendChild(document.createTextNode('\u00a0'));
		zeile.appendChild(el('s', { class: 'dep__an-plan', text: plan }));
		return zeile;
	}

	function ankunftZeile(d, key) {
		var an = ankunft(d, key);
		if (!an) return null;
		if (key !== 'rueck' && d.teil && d.teil.art === 'endet' && !d.teil.plan) return null;
		if (an.ausfall) return el('small', { class: 'dep__an dep__an--ausfall', text: 'Halt ' + an.name + ' entfällt' });
		var spaet = an.verspaetung >= 3 && an.ist;
		// Der Ort steht nur dabei, wenn er nicht schon in der Zeile steht: auf dem Rueckweg der
		// Heimatbahnhof (ausser der Zug endet dort), Richtung Hamburg nur, wenn der Zug woanders
		// ankommt als sein Ziel sagt
		var nennen = key === 'rueck' || istStrecke() ? an.name !== d.ziel : hamburgKurz(an.name) !== hamburgKurz(d.ziel) && !(d.teil && d.teil.art === 'endet');
		var ort = nennen && an.name ? hamburgKurz(an.name) + ' ' : '';
		var zeile = el('small', { class: 'dep__an', text: 'an ' + ort + (spaet ? '' : an.zeit) });
		return spaet ? ankunftSpaet(zeile, an.ist, an.zeit) : zeile;
	}

	/* ---------- Bestimmter Hamburger Bahnhof als Ziel oder Start ---------- */

	// Wohin bzw. woher eine Linie in Hamburg regulaer faehrt. Weicht ein Zug davon ab (umgeleitet
	// nach Altona, Ersatz ab Altona), bleibt er auch bei "nur Hbf" in der Tafel, mit Hinweis.
	var LINIE_HH = { RB61: 'AH', RB71: 'AH', RE7: 'AH', RE70: 'AH', RB60: 'AA', RE6: 'AA' };
	var AB_HH = { Hbf: 'AH', Altona: 'AA', Dammtor: 'ADF' };

	/** Hamburger Bahnhof (AH, ADF, AA) zu einer ID oder einem Namen, sonst ''. */
	function hhId(id, name) {
		if (id === 'AH' || id === 'ADF' || id === 'AA') return id;
		var n = String(name || '');
		if (id && id !== '') return '';
		if (!/hamburg/i.test(n)) return '';
		return /altona/i.test(n) ? 'AA' : /dammtor/i.test(n) ? 'ADF' : /hbf|hauptbahnhof/i.test(n) ? 'AH' : '';
	}

	/** Regulaerer Hamburger Bahnhof der Linie; Dammtor liegt auf dem Weg der Hbf-Linien. */
	function linieBedient(linie, h) {
		var reg = LINIE_HH[String(linie || '').replace(/\s+/g, '').toUpperCase()] || '';
		return reg === h || (h === 'ADF' && reg === 'AH');
	}

	/** Haelt der Zug laut Laufweg am Hamburger Bahnhof h? null ohne Laufweg. */
	function laufErreicht(d, h) {
		if (!d.lauf || d.lauf.length < 2) return null;
		for (var i = 1; i < d.lauf.length; i++) {
			if (hhId(d.lauf[i].id, d.lauf[i].name) === h) return !d.lauf[i].ausfall;
		}
		return false;
	}

	function kopie(d, extra) {
		var o = {};
		Object.keys(d).forEach(function (k) { o[k] = d[k]; });
		Object.keys(extra).forEach(function (k) { o[k] = extra[k]; });
		return o;
	}

	/**
	 * Zeilen fuer einen bestimmten Hamburger Bahnhof (Strecke "nur Hbf" usw.). Richtung Hamburg
	 * bleiben Zuege, die dort halten; Zuege einer Linie, die sonst dorthin faehrt, heute aber
	 * woanders endet, bleiben mit Hinweis "nur bis Altona" (um). Aus Hamburg bleiben Zuege ab
	 * diesem Bahnhof; ab Dammtor zaehlt der Halt der Hbf-Zuege, dessen Zeit die Zeile bekommt.
	 * Zuege, die unterwegs beginnen oder enden, bleiben immer: das ist Stoerungsinfo.
	 */
	function hamburgFilter(deps, key) {
		var h = routeState.o;
		if (istStrecke() || h === 'HH') return deps;
		var kurz = { AH: 'Hbf', ADF: 'Dammtor', AA: 'Altona' };
		var out = [];
		deps.forEach(function (d) {
			if (key !== 'rueck') {
				var zielH = hhId('', d.ziel);
				var reicht = laufErreicht(d, h);
				if (reicht === null) reicht = zielH === h || (h === 'ADF' && zielH === 'AH');
				if (d.teil && d.teil.art === 'endet' && !d.ausfall) { if (linieBedient(d.linie, h) || zielH === h) out.push(d); return; }
				if (reicht) { out.push(h === 'ADF' ? kopie(d, { an_id: 'ADF' }) : d); return; }
				if (linieBedient(d.linie, h)) { out.push(kopie(d, { um: zielH && zielH !== h ? 'nur bis ' + kurz[zielH] : '' })); }
				return;
			}
			var ab = AB_HH[d.ab] || '';
			if (!ab) { out.push(d); return; } // beginnt unterwegs (Pinneberg, Elmshorn)
			if (ab === h) { out.push(d); return; }
			if (h === 'ADF' && ab === 'AH' && d.dammtor) {
				var dt = d.dammtor;
				out.push(kopie(d, {
					zeit: dt.zeit, ist: dt.ist, verspaetung: dt.verspaetung, gleis: dt.gleis, gleis_plan: dt.gleis_plan,
					ausfall: d.ausfall || dt.ausfall, ab: 'Dammtor', pk_ab: 'Hbf', dammtor: null,
					hinweis: dt.ausfall && !d.ausfall ? 'Hält heute nicht am Dammtor' + (d.hinweis ? '. ' + d.hinweis : '') : d.hinweis
				}));
				return;
			}
			// Startet heute an einem anderen Hamburger Bahnhof als sonst (Ersatz ab Altona)
			if (linieBedient(d.linie, h) && ab !== 'ADF') out.push(kopie(d, { um: 'nur ab ' + d.ab }));
		});
		return out;
	}

	/**
	 * Eine Fahrt als Karte: oben Linie, Ziel bzw. Startbahnhof und rechts der Status (Countdown,
	 * "+9 Min" oder "faellt aus"); darunter links die Abfahrt, rechts die Ankunft mit einer Linie
	 * dazwischen, Gleis und Wagen klein unter der Abfahrt; Hinweise in einer eigenen Box.
	 * dest ist das fertige Ziel-Element: seine Chips wandern in den Kopf, seine Zeilen
	 * (small) in die Hinweisbox. an ist ankunft(d, key) oder null.
	 */
	/** Warndreieck als SVG (per DOM, die CSP laesst kein Inline-Markup per innerHTML zu, das hier ohnehin keins braucht). */
	function warnSymbol() {
		var ns = 'http://www.w3.org/2000/svg';
		var svg = document.createElementNS(ns, 'svg');
		svg.setAttribute('class', 'zk-hinweis__symbol');
		svg.setAttribute('viewBox', '0 0 24 24');
		svg.setAttribute('aria-hidden', 'true');
		[['path', { d: 'M12 3.5 2.5 20h19L12 3.5Z', fill: 'none', stroke: 'currentColor', 'stroke-width': '1.8', 'stroke-linejoin': 'round' }],
			['path', { d: 'M12 10v4.5', stroke: 'currentColor', 'stroke-width': '1.8', 'stroke-linecap': 'round' }],
			['circle', { cx: '12', cy: '17.2', r: '1.1', fill: 'currentColor' }]].forEach(function (t) {
			var n = document.createElementNS(ns, t[0]);
			Object.keys(t[1]).forEach(function (k) { n.setAttribute(k, t[1][k]); });
			svg.appendChild(n);
		});
		return svg;
	}

	/**
	 * Hinweise wie auf der Live-Karte (hinweisBox in karte.js): Warnsymbol, Titel und je
	 * Hinweis ein Punkt. Der freie Text (Ursache, Zuglauf) wird an Satzenden geteilt, die
	 * Hinweise mit Klasse (Ersatz, Teilausfall, Dammtor) behalten ihre Hervorhebung.
	 */
	function hinweisBox(hinweise) {
		var ul = el('ul', { class: 'zk-hinweis__liste' });
		var n = 0;
		hinweise.forEach(function (h) {
			if (h.className) { ul.appendChild(el('li', { class: h.className }, Array.prototype.slice.call(h.childNodes))); n++; return; }
			String(h.textContent).split(/\.\s+/).forEach(function (t) {
				t = t.replace(/\.$/, '').trim();
				if (t) { ul.appendChild(el('li', { text: t })); n++; }
			});
		});
		return el('div', { class: 'zk-hinweis' }, [
			warnSymbol(),
			el('div', { class: 'zk-hinweis__text' }, [el('strong', { class: 'zk-hinweis__titel', text: n > 1 ? 'Hinweise' : 'Hinweis' }), ul])
		]);
	}

	function zugKarte(d, cls, late, dest, an, mein) {
		var kopf = el('div', { class: 'zk__kopf' }, [linieTag(d.linie)]);
		var route = el('div', { class: 'zk__route', title: d.ziel });
		var hinweise = [];
		var pd = null;
		var alternative = null;
		Array.prototype.slice.call(dest.childNodes).forEach(function (n) {
			if (n.nodeType === 1 && n.classList.contains('dep__pd')) pd = n;
			else if (n.nodeType === 1 && n.classList.contains('dep__alt')) alternative = n;
			else if (n.nodeType === 1 && n.tagName === 'SMALL') hinweise.push(n);
			else route.appendChild(n);
		});
		kopf.appendChild(route);
		// Pendlermeldung: nur das Symbol im Kopf, der Text steht in der aufgeklappten Fahrt
		if (pd) kopf.appendChild(el('span', { class: 'zk__pd' }, Array.prototype.slice.call(pd.childNodes)));
		if (mein) kopf.appendChild(el('span', { class: 'zk__mein', text: 'Mein Zug' }));
		var cd = d.ausfall ? '' : fmtCountdown(d.ist || d.zeit);
		// Eine Logik fuer den Status: puenktlich der Countdown (blau, wenn es bald losgeht),
		// verspaetet die Verspaetung, ausgefallen "Fällt aus"
		var bald = cd && Math.round((Date.parse(d.ist || d.zeit) - Date.now()) / 60000) <= 10;
		var pille = d.ausfall ? el('span', { class: 'zk__pille zk__pille--rot', text: 'Fällt aus' })
			: late ? el('span', { class: 'zk__pille zk__pille--rot', text: '+' + d.verspaetung + ' Min' })
				: cd ? el('span', { class: 'zk__pille' + (bald ? ' zk__pille--bald' : ''), text: cd }) : null;
		if (pille) kopf.appendChild(pille);

		// Abfahrt: verspaetet die erwartete Zeit gross und rot, die Planzeit durchgestrichen davor
		var abZeit = el('div', { class: 'zk__zeit' }, late
			? [el('s', { class: 'zk__plan', text: fmtClock(d.zeit) }), ' ', el('span', { class: 'zk__ist', text: fmtClock(d.ist) })]
			: [el('span', { class: d.ausfall ? 'zk__weg' : '', text: fmtClock(d.zeit) })]);
		var info = [];
		if (late && cd) info.push(el('span', { text: cd }));
		if (d.gleis) {
			info.push(el('span', { class: 'zk__gleis' + (d.gleis_plan ? ' zk__gleis--neu' : '') }, d.gleis_plan
				? ['Gl. ' + d.gleis + ' ', el('s', { text: d.gleis_plan })] : ['Gl. ' + d.gleis]));
		}
		if (d.quelle !== 'hvv' && d.wagen) info.push(el('span', { text: plural(d.wagen, 'Wagen', 'Wagen') }));
		else if (d.bus) info.push(el('span', { text: 'SEV' }));
		var infoZeile = el('div', { class: 'zk__info' });
		info.forEach(function (x, i) { if (i) infoZeile.appendChild(document.createTextNode(' · ')); infoZeile.appendChild(x); });

		// Raster: Zeiten und Linie in der ersten Zeile, Gleis/Wagen und "an Prisdorf" darunter,
		// damit die Linie nur so schmal wird, wie die Zeiten es verlangen
		var anZeit = el('div', { class: 'zk__zeit zk__an' }), anInfo = el('div', { class: 'zk__info zk__an' });
		if (an) {
			var anSpaet = an.verspaetung >= 3 && an.ist;
			(anSpaet ? [el('s', { class: 'zk__plan', text: an.zeit }), ' ', el('span', { class: 'zk__ist', text: an.ist })] : [an.zeit])
				.forEach(function (x) { anZeit.appendChild(typeof x === 'string' ? document.createTextNode(x) : x); });
			anInfo.textContent = 'an ' + hamburgLang(an.name);
		} else if (d.teil && d.teil.art === 'endet' && d.teil.zeit && !d.ausfall) {
			// Endet heute unterwegs: rechts steht die Ankunft dort, wo der Zug endet
			anZeit.textContent = d.teil.zeit;
			anInfo.textContent = 'an ' + d.teil.name;
			an = true;
		}
		infoZeile.className += ' zk__info--ab';
		var fahrt = el('div', { class: 'zk__fahrt' + (an ? '' : ' zk__fahrt--ohne-an') }, [
			abZeit,
			el('div', { class: 'zk__strecke', 'aria-hidden': 'true' }, [el('span', { class: 'zk__punkt' }), el('span', { class: 'zk__strich' }), el('span', { class: 'zk__punkt zk__punkt--ziel' })]),
			anZeit,
			infoZeile,
			anInfo
		]);
		var teile = [kopf, fahrt];
		if (hinweise.length) teile.push(hinweisBox(hinweise));
		if (alternative) teile.push(alternative);
		return el('li', { class: cls + ' dep--karte' }, teile);
	}

	function renderDepartures(result) {
		var section = document.getElementById('abfahrten');
		if (!section) return;
		var sub = document.getElementById('abfahrten-sub');
		var boards = section.querySelectorAll('.board');
		var ok = result && result.ok;

		// Den Stand zeigt die Kopfzeile fuer die ganze Seite; hier steht nur, wenn etwas fehlt
		if (sub) {
			if (!result || offline) sub.textContent = ''; // offline sagt es die Zeile ueber den Zuegen
			else if (!ok && result.fetched_at) sub.textContent = 'Keine aktuellen Daten, letzter Stand ' + fmtClock(result.fetched_at) + ' Uhr';
			else if (!ok) sub.textContent = 'Keine aktuellen Daten';
			else sub.textContent = '';
		}
		renderFreshness();
		renderBetrieb(result);
		if (!result || (!ok && !result.richtungen)) {
			Array.prototype.forEach.call(boards, function (b) {
				var list = b.querySelector('.board__list');
				if (!result) { skelettZeilen(list); return; }
				clear(list);
				list.appendChild(el('li', {}, [el('p', { class: 'board__empty', text: offline ? 'Offline, noch kein Stand gespeichert.' : 'Keine Daten.' })]));
			});
			return;
		}

		var ausfaelle = 0, verspaetet = 0;
		var regio = regioZeilen();
		// Gemerkte Zuege dieses Bahnhofs (Einstellungen, "Meine Zuege"), einmal je Aufbau gelesen
		var meine = istStrecke() ? [] : meineZuege().filter(function (z) { return z.heimat === tafelState.id; });
		Array.prototype.forEach.call(boards, function (b) {
			var key = b.getAttribute('data-richtung');
			var list = b.querySelector('.board__list');
			var deps = (result.richtungen && result.richtungen[key]) || [];
			// Ausfaelle und Verspaetungen zaehlen nur fuer die Nordbahn (Badge, Lagekarte)
			deps.slice(0, 6).forEach(function (d) {
				if (d.ausfall) ausfaelle++;
				else if (d.verspaetung >= 5) verspaetet++;
			});
			if (regio && regio[key] && regio[key].length) deps = mischeRegio(deps, regio[key]);
			deps = hamburgFilter(deps, key);
			// Alter Stand (offline, Monitor weg): schon abgefahrene Zuege nicht mehr zeigen
			if (!ok) deps = deps.filter(function (d) { var t = Date.parse(d.zeit || d.zeit_plan || ''); return isNaN(t) || t > Date.now() - 60000; });
			clear(list);
			if (result.direkt === false) {
				list.appendChild(el('li', {}, [el('p', { class: 'board__empty', text: 'Keine direkte Verbindung, Umstieg in Elmshorn.' })]));
				return;
			}
			if (!deps.length) {
				list.appendChild(el('li', {}, [el('p', { class: 'board__empty', text: ok ? 'Keine Abfahrt in den nächsten zwei Stunden.' : 'Kein aktueller Stand. Sobald das Netz wieder da ist, kommen die Züge.' })]));
				return;
			}
			var nextMarked = false;
			deps.slice(0, 6).forEach(function (d) {
				var late = !d.ausfall && d.verspaetung >= 3;
				var cls = 'dep' + (d.ausfall ? ' dep--cancelled' : late ? ' dep--late' : '');
				if (d.teil && !d.teil.plan && !d.ausfall) cls += ' dep--teil';
				if (d.ersatz_fuer) cls += ' dep--ersatz';
				if (!d.ausfall && !nextMarked) { cls += ' dep--next'; nextMarked = true; }

				// Gemerkter Zug: in der Tafel wiederzufinden, ohne die Zeiten abzusuchen
				var mein = !!d.zug && meine.some(function (z) { return z.richtung === key && nummernVon(z).indexOf(d.zug) >= 0; });
				if (mein) cls += ' dep--mein';

				var dest = el('div', { class: 'dep__dest', title: d.ziel }, []);
				// Schienenersatzverkehr: der Bus faellt als Chip auf, nicht nur im Hinweistext
				if (d.bus) { dest.appendChild(el('span', { class: 'dep__ab dep__ab--bus', text: 'Bus' })); dest.appendChild(document.createTextNode(' ')); }
				// Jeder Hamburger Bahnhof hat seine Farbe: Hbf blau, Dammtor blau umrandet (gleicher Zug), Altona orange
				function bahnhofClass(name) {
					return /altona/i.test(name) ? ' dep__ab--altona' : /dammtor/i.test(name) ? ' dep__ab--dammtor' : /hbf/i.test(name) ? ' dep__ab--hbf' : '';
				}
				if (d.teil && d.teil.art === 'beginnt' && !d.ausfall) {
					// Rueckrichtung, Zug startet erst unterwegs (z. B. Pinneberg): die Zeile ist die Abfahrt dort
					dest.appendChild(el('span', { class: 'dep__ab dep__ab--teil', text: 'erst ab ' + d.teil.name }));
					dest.appendChild(document.createTextNode(' '));
					dest.appendChild(el('span', { class: 'dep__ziel', text: d.ziel }));
					dest.appendChild(el('small', { class: 'dep__ersatz', text: 'Startet heute erst in ' + d.teil.name
						+ (d.zeit_plan ? ', planmäßig ' + fmtClock(d.zeit_plan) + ' ab ' + d.ab : '') }));
				} else if (d.ab) {
					// Rueckrichtung: der Startbahnhof ist die wichtige Information, Altona faellt auf;
					// startet der Zug heute an einem anderen Hamburger Bahnhof als gewaehlt, warnt der Chip
					// Das Zugziel (Itzehoe, Wrist) steht nur noch im Laufweg: wer nach Hause faehrt, braucht
					// den Startbahnhof und die Ankunft, und der Kopf bleibt mit vollem Bahnhofsnamen einzeilig
					dest.appendChild(el('span', { class: 'dep__ab' + (d.um ? ' dep__ab--teil' : bahnhofClass(d.ab)), text: d.um || hamburgLang(d.ab) }));
					// Pfeil und Zugziel bleiben zusammen und rutschen bei Platzmangel gemeinsam in die zweite Zeile
					dest.appendChild(el('span', { class: 'dep__richtung' }, [el('span', { class: 'dep__pfeil', 'aria-hidden': 'true', text: '→ ' }), el('span', { class: 'dep__ziel', text: d.ziel })]));
				} else if (d.teil && d.teil.art === 'endet' && !d.ausfall) {
					// Hinrichtung, Zug endet vorzeitig (Stellwerk kaputt) oder planmaessig (nachts
					// nur bis Pinneberg): nur bis dorthin, planmaessig ohne Warnfarbe
					dest.appendChild(el('span', { class: 'dep__ab ' + (d.teil.plan ? 'dep__ab--plan' : 'dep__ab--teil'), text: 'nur bis ' + d.teil.name }));
					// planmaessig genuegt der Chip, nur die Abweichung bekommt einen Hinweis
					if (!d.teil.plan) dest.appendChild(el('small', { class: 'dep__ersatz', text: 'Endet heute in ' + d.teil.name + (d.teil.zeit ? ' (an ' + d.teil.zeit + ')' : '')
						+ (/^AP$/.test(d.teil.id) ? ', weiter mit der S-Bahn' : '') }));
				} else {
					// Hinrichtung: das Hamburger Ziel als Chip, gleiche Farben wie die Startbahnhoefe
					var zielKurz = /altona/i.test(d.ziel) ? 'Altona' : /dammtor/i.test(d.ziel) ? 'Dammtor' : /hbf|hauptbahnhof/i.test(d.ziel) ? 'Hbf' : '';
					if (d.um) dest.appendChild(el('span', { class: 'dep__ab dep__ab--teil', text: d.um }));
					else if (zielKurz) dest.appendChild(el('span', { class: 'dep__ab' + bahnhofClass(zielKurz), text: 'nach ' + hamburgLang(zielKurz) }));
					else dest.appendChild(el('span', { class: 'dep__ziel', text: d.ziel }));
				}
				// Ankunft in Hamburg bzw. zu Hause: steht in der Karte rechts gross (zugKarte), nur
				// "Halt ... entfaellt" bleibt ein Hinweis
				var anZeile = ankunftZeile(d, key);
				var anDaten = anZeile ? ankunft(d, key) : null;
				if (anDaten && anDaten.ausfall) { dest.appendChild(anZeile); anDaten = null; }
				if (d.teil && d.teil.art === 'beginnt' && d.ausfall) {
					// Startzeit unterwegs unbekannt: die Zeile bleibt ein Ausfall mit Hinweis
					dest.appendChild(el('small', { class: 'dep__ersatz', text: 'Fährt erst ab ' + d.teil.name }));
				}
				if (d.ersatz_fuer) {
					dest.appendChild(el('small', { class: 'dep__ersatz', text: 'Ersatz für den ' + fmtClock(d.ersatz_fuer.zeit) + ' ab ' + d.ersatz_fuer.ab }));
				}
				if (d.dammtor && d.dammtor.ausfall && !d.ausfall && !(d.teil && d.teil.art === 'beginnt')) {
					// Zuege ab Hbf halten drei Minuten spaeter am Dammtor. Die Zeit dort steht im Laufweg
					// (und mit "Von Dammtor" in der Tafel), hier nur, wenn der Halt entfaellt.
					dest.appendChild(el('small', { class: 'dep__dammtor dep__dammtor--ausfall', text: 'Halt am Dammtor entfällt' }));
				}
				// Pendlermeldung zum Zug (pendler.js): nur ein Symbol, der Text steht in der aufgeklappten Fahrt
				var pdSymbol = d.quelle !== 'hvv' && window.nbPendler ? window.nbPendler.zeilenSymbol(d.zug) : null;
				if (pdSymbol) dest.appendChild(el('small', { class: 'dep__pd' }, [pdSymbol]));
				if (d.hinweis) dest.appendChild(el('small', { text: d.hinweis }));
				if (d.ersatz) {
					var e = d.ersatz;
					var eLate = e.verspaetung >= 3;
					// Was man stattdessen tun kann, als eigene Box unter dem Ausfall
					var altTeile = [el('b', { text: hamburgLang(e.ab) }), el('b', { text: fmtClock(e.zeit) + ' Uhr' })];
					if (eLate) altTeile.push(el('span', { class: 'zk__ist', text: '+' + e.verspaetung + ' Min' }));
					if (e.gleis) altTeile.push(el('span', {}, ['Gleis ' + e.gleis].concat(e.gleis_plan ? [' ', el('s', { text: e.gleis_plan })] : [])));
					var altZeile = el('span', { class: 'zk__alt-zeile' });
					altTeile.forEach(function (x, i) { if (i) altZeile.appendChild(document.createTextNode(' · ')); altZeile.appendChild(x); });
					dest.appendChild(el('div', { class: 'dep__alt zk__alt' }, [el('span', { class: 'zk__alt-titel', text: 'Alternative Abfahrt' }), altZeile]));
				}

				if (d.quelle === 'hvv') cls += ' dep--db';
				var row = zugKarte(d, cls, late, dest, anDaten, mein);
				var sr = (d.ausfall ? 'Fällt aus: ' : late ? 'Verspätet um ' + d.verspaetung + ' Minuten: ' : '') + (d.bus ? 'Bus statt Zug: ' : '');
				if (d.ersatz_fuer) sr = 'Ersatz für ' + fmtClock(d.ersatz_fuer.zeit) + ' ab ' + d.ersatz_fuer.ab + ': ';
				if (sr) row.setAttribute('aria-label', sr + fmtClock(d.zeit) + ' ' + d.linie + ' nach ' + d.ziel + (d.ab ? ' ab ' + d.ab : '') + (d.gleis_plan ? ', heute Gleis ' + d.gleis + ' statt ' + d.gleis_plan : ''));
				list.appendChild(row);
				laufAnhaengen(list, row, d, key);
			});
		});
		// Gerade abgefahrene Zuege mit "Bin drin" oben in jede Tafel (fahrt.js)
		if (window.nbFahrt && result.direkt !== false) {
			Array.prototype.forEach.call(boards, function (b) {
				var ctx = fahrtEnden(b.getAttribute('data-richtung'));
				var deps = (result.richtungen && result.richtungen[b.getAttribute('data-richtung')]) || [];
				ctx.zuege = deps.slice(0, 6).map(function (d) { return String(d.zug || ''); });
				window.nbFahrt.tafel(b.querySelector('.board__list'), ctx);
			});
		}
		standZeile(section, result);
		alertState.ausfaelle = ausfaelle;
		alertState.verspaetet = verspaetet;
		updateBadge();
		notifyNew(collectEvents(result), 'zug');
	}

	/**
	 * Zwischen Von/Nach-Leiste und erster Karte: wie aktuell die Abfahrten sind, mit Knopf zum
	 * Nachladen. Unter der Liste ging die Zeile unter (bei mehreren Karten erst nach dem Scrollen).
	 */
	function standZeile(section, result) {
		var p = section.querySelector('.abf-stand');
		if (!p) {
			p = el('p', { class: 'abf-stand' });
			var kopf = section.querySelector('.section__head');
			if (kopf) section.insertBefore(p, kopf.nextSibling);
			else section.appendChild(p);
		}
		clear(p);
		if (!result || !result.fetched_at) return;
		p.classList.toggle('abf-stand--offline', offline);
		p.appendChild(el('span', { text: (offline ? 'Offline · ' : '') + 'Stand ' + fmtStand(Date.parse(result.fetched_at)) }));
		var btn = el('button', { type: 'button', class: 'abf-stand__knopf' + (laedtGerade() ? ' is-busy' : '') }, [refreshIcon(), 'Aktualisieren']);
		btn.addEventListener('click', nachladen);
		p.appendChild(btn);
	}

	var departuresState = { last: null, abruf: 0 };

	/* ---------- Laufweg je Fahrt zum Aufklappen ---------- */

	// Aufgeklappte Fahrten, damit sie die Aktualisierung jede Minute ueberstehen
	var laufOffen = {};

	function laufKey(d, key) {
		return key + '|' + (d.zug || d.linie) + '|' + String(d.zeit_plan || d.zeit).slice(0, 16);
	}

	/**
	 * Halte, die der Pendler sieht: hin ab dem Heimatbahnhof bis zum Ende; rueck ab
	 * dem Startbahnhof bis zum Heimatbahnhof (das Ziel steht schon in der Zeile).
	 */
	function laufHalte(lauf, key) {
		if (key !== 'rueck') return { halte: lauf };
		for (var i = 0; i < lauf.length; i++) {
			if (lauf[i].heimat) return { halte: lauf.slice(0, i + 1) };
		}
		return { halte: lauf };
	}

	function laufPanel(d, key) {
		var teil = laufHalte(d.lauf, key);
		var ol = el('ol', { class: 'lauf__halte' });
		teil.halte.forEach(function (h, i) {
			var late = !h.ausfall && h.ist && h.verspaetung >= 3;
			var cls = 'lauf__halt' + (h.heimat ? ' lauf__halt--heimat' : '') + (h.ausfall ? ' lauf__halt--ausfall' : '') + (i === 0 ? ' lauf__halt--start' : '');
			// verspaetet: erwartete Zeit vorn (rot), die Planzeit durchgestrichen dahinter
			var zeit = late
				? el('span', { class: 'lauf__zeit' }, [el('span', { class: 'lauf__ist', text: h.ist }), el('small', {}, [el('s', { text: h.zeit })])])
				: el('span', { class: 'lauf__zeit' }, [h.zeit || '–']);
			if (h.ausfall) zeit.appendChild(el('small', { text: 'entfällt' }));
			else if (!late && h.ist && h.ist !== h.zeit) zeit.appendChild(el('small', { text: h.ist }));
			ol.appendChild(el('li', { class: cls }, [
				zeit,
				el('span', { class: 'lauf__punkt', 'aria-hidden': 'true' }),
				el('span', { class: 'lauf__name', text: h.name }),
				el('span', { class: 'lauf__gleis', text: h.gleis ? 'Gl. ' + h.gleis : '' })
			]));
		});
		// Hinweise stehen ganz in der Karte, hier nicht noch einmal
		return el('li', { class: 'dep-lauf', id: 'lauf-' + slug(laufKey(d, key)) }, [ol, pdBlock(d), pkBlock(d, key), fahrtKnopf(d, key)]);
	}

	/**
	 * "Ich bin in diesem Zug" (fahrt.js): nur fuer Nordbahn-Zuege mit Nummer, die fahren.
	 * Ziel ist der Halt, dessen Ankunft die Karte rechts zeigt (wie ankunft()).
	 */
	function fahrtKnopf(d, key) {
		if (!window.nbFahrt || d.quelle === 'hvv' || !d.zug || d.ausfall || d.bus || !d.lauf || d.lauf.length < 2) return null;
		var an = ankunft(d, key);
		var von = d.lauf[0];
		if (!an || an.ausfall || !an.id || !von.id) return null;
		return window.nbFahrt.knopf({
			zug: d.zug, linie: d.linie, start: von.name, ende: d.ziel,
			von: { id: von.id, name: von.name }, ziel: { id: an.id, name: an.name },
			ab: d.zeit_plan || d.zeit, an: uhrZuIso(an.zeit, d.zeit_plan || d.zeit)
		});
	}

	/** "15:19" am Tag der Abfahrt als ISO-Zeit (nach Mitternacht am Folgetag). */
	function uhrZuIso(hhmm, abIso) {
		var ab = Date.parse(abIso);
		if (isNaN(ab) || !/^\d{2}:\d{2}$/.test(hhmm || '')) return '';
		var t = ab + (((parseInt(hhmm.slice(0, 2), 10) * 60 + parseInt(hhmm.slice(3), 10)) - minutenBerlin(ab) + 1440) % 1440) * 60000;
		return new Date(t).toISOString();
	}

	function minutenBerlin(t) {
		var s = new Date(t).toLocaleTimeString('de-DE', { timeZone: TZ, hour: '2-digit', minute: '2-digit', hour12: false });
		return parseInt(s.slice(0, 2), 10) % 24 * 60 + parseInt(s.slice(3, 5), 10);
	}

	/** Start- und Zielbahnhoefe der Tafel einer Richtung, fuer "Bin drin" (fahrt.js). */
	function fahrtEnden(key) {
		var o = routeState.o === 'HH' ? ['AH', 'ADF', 'AA'] : [routeState.o];
		var l = [routeState.l];
		return key === 'rueck' ? { von: o, ziel: l } : { von: l, ziel: o };
	}

	/**
	 * Pendlermeldungen zur aufgeklappten Fahrt (pendler.js): was andere zu diesem Zug
	 * geschrieben haben. Gemeldet wird ueber den Melden-Knopf oben, dort laesst sich der
	 * Zug auswaehlen.
	 */
	function pdBlock(d) {
		if (!window.nbPendler || d.quelle === 'hvv' || !d.zug) return null;
		return window.nbPendler.zugBlock(d.zug);
	}

	/* ---------- Puenktlichkeit je Fahrt (api/zugfahrt, aus dem Zuglog) ---------- */

	// Je Fahrt einmal geholt: null = zu selten beobachtet, false = laedt; das Panel entsteht jede Minute neu
	var pkCache = {};
	var PK_STATION = { Hbf: 'AH', Altona: 'AA', Dammtor: 'ADF', Pinneberg: 'AP', Elmshorn: 'AEL' };
	var PK_WT = ['', 'Mo', 'Di', 'Mi', 'Do', 'Fr', 'Sa', 'So'];
	var PK_ERG = { puenktlich: 'pk--ok', spaet: 'pk--sp', ausfall: 'pk--af' };

	/** Bahnhof und Schluessel, unter denen die Fahrt im Zuglog steht (wie zl_station und zl_merge). */
	function pkSchluessel(d, key) {
		var zug = d.zug ? String(d.zug) : (d.quelle === 'hvv' && d.linie ? d.linie + ' ' + fmtClock(d.zeit_plan || d.zeit) : '');
		if (!zug) return null;
		// Strecke zwischen zwei Bahnhoefen: der Server sagt, wo das Zuglog die Fahrt kennt
		if (istStrecke()) return d.pk ? { station: d.pk.station, dir: d.pk.dir, zug: zug } : null;
		var station = key === 'rueck' ? (PK_STATION[d.pk_ab || d.ab] || 'AH') : tafelState.id;
		return { station: station, dir: key === 'rueck' ? 'rueck' : 'hin', zug: zug };
	}

	/** "12. Nov." oder mit Wochentag kurz "Do 12.11." (passt in die schmalen Kacheln). */
	function pkTag(tag, mitWt) {
		var dt = new Date(tag + 'T12:00:00');
		if (isNaN(dt)) return tag;
		if (mitWt) return PK_WT[dt.getDay() || 7] + ' ' + dt.getDate() + '.' + (dt.getMonth() + 1) + '.';
		return dt.toLocaleDateString('de-DE', { day: 'numeric', month: 'short' });
	}

	function pkMin(n) {
		return '+' + String(Math.round(n * 10) / 10).replace('.', ',') + ' Min';
	}

	/** Gestapelter Balken pünktlich/verspätet/ausgefallen, Breiten per CSSOM (CSP ohne Inline-Style). */
	function pkBalken(z) {
		var bar = el('div', { class: 'pk__balken', 'aria-hidden': 'true' });
		['puenktlich', 'spaet', 'ausfall'].forEach(function (art) {
			if (!z[art]) return;
			var seg = el('i', { class: PK_ERG[art] });
			seg.style.flexGrow = String(z[art]);
			bar.appendChild(seg);
		});
		return bar;
	}

	function pkKpi(titel, wert, unten, cls) {
		return el('div', { class: 'pk__kpi' }, [
			el('small', { text: titel }), el('strong', { class: cls || '', text: wert }), el('small', { text: unten })
		]);
	}

	/** Inhalt der Karte für eine ausgewertete Fahrt. */
	// Aufgeklappte Details je Fahrt, damit sie das minuetliche Neuzeichnen ueberstehen
	var pkMehrOffen = {};

	/** Inhalt der Karte: Quote und Balken immer, Kennzahlen, Wochentage und Fahrten zum Aufklappen. */
	function pkInhalt(z, d, key, k) {
		var s = pkSchluessel(d, key);
		var ort = 'in ' + (s && s.dir === 'hin' ? ortName(s.station) : !(d.pk_ab || d.ab) || (d.pk_ab || d.ab) === 'Hbf' ? 'Hamburg Hbf' : (d.pk_ab || d.ab));
		var kinder = [
			el('div', { class: 'pk__kopf' }, [el('h4', { class: 'pk__titel', text: 'Pünktlichkeit' }), el('span', { class: 'pk__meta', text: 'letzte ' + z.fahrten + ' Fahrten' })]),
			el('p', { class: 'pk__quote' }, [el('span', { class: 'pk__zahl', text: z.quote + '\u00a0%' }), el('span', { class: 'pk__wort', text: 'pünktlich' })]),
			el('p', { class: 'pk__erkl', text: 'unter 5 Min Verspätung bei Abfahrt ' + ort }),
			pkBalken(z),
			el('p', { class: 'pk__leg' }, [
				el('span', { class: 'pk--ok' }, ['Pünktlich ', el('b', { text: String(z.puenktlich) })]),
				el('span', { class: 'pk--sp' }, ['Verspätet ', el('b', { text: String(z.spaet) })]),
				el('span', { class: 'pk--af' }, ['Ausgefallen ', el('b', { text: String(z.ausfall) })])
			])
		];
		var mehr = [
			el('div', { class: 'pk__kpis' }, [
				pkKpi('Im Schnitt', pkMin(z.schnitt), 'Verspätung'),
				z.max ? pkKpi('Maximal', pkMin(z.max.versp), pkTag(z.max.tag, true), z.max.versp >= 5 ? 'pk__rot' : '') : pkKpi('Maximal', '–', 'nur Ausfälle'),
				pkKpi('Ausfälle', z.ausfall + '×', 'von ' + z.fahrten, z.ausfall ? 'pk__rot' : '')
			])
		];
		if (z.wochentage && z.wochentage.length > 1) {
			var hoch = Math.max.apply(null, z.wochentage.map(function (w) { return w.schnitt; }));
			var wt = el('div', { class: 'pk__wt', role: 'img', 'aria-label': 'Durchschnittliche Verspätung nach Wochentag: ' + z.wochentage.map(function (w) { return PK_WT[w.tag] + ' ' + pkMin(w.schnitt); }).join(', ') });
			z.wochentage.forEach(function (w) {
				var saeule = el('i');
				saeule.style.height = Math.max(4, hoch > 0 ? Math.round(44 * w.schnitt / hoch) : 4) + 'px';
				var spitze = hoch >= 1 && w.schnitt === hoch;
				wt.appendChild(el('div', { class: spitze ? 'pk__wt-max' : '', 'aria-hidden': 'true' }, [
					el('b', { text: String(Math.round(w.schnitt)) }), saeule, el('span', { text: PK_WT[w.tag] })
				]));
			});
			wt.style.gridTemplateColumns = 'repeat(' + z.wochentage.length + ', 1fr)';
			mehr.push(el('div', { class: 'pk__h' }, [el('span', { text: 'Nach Wochentag' }), el('small', { text: 'Ø Verspätung in Min' })]), wt);
		}
		var kacheln = el('div', { class: 'pk__fahrten' });
		z.liste.forEach(function (f) {
			var text = pkTag(f.tag, true) + ': ' + (f.erg === 'ausfall' ? 'ausgefallen' : f.versp >= 1 ? pkMin(f.versp) : 'pünktlich');
			kacheln.appendChild(el('i', { class: PK_ERG[f.erg], title: text }));
		});
		mehr.push(
			el('div', { class: 'pk__h' }, [el('span', { text: 'Letzte ' + z.liste.length + ' Fahrten' }), el('small', { text: 'älteste → neueste' })]),
			kacheln,
			el('div', { class: 'pk__fuss' }, [
				el('span', { text: pkTag(z.von) + ' bis ' + pkTag(z.bis) }),
				el('a', { href: urls.root + 'statistik/?bhf=' + encodeURIComponent(tafelState.id), text: 'Zur Statistik →' })
			])
		);
		// Pfeil oben rechts wie beim Laufweg: die ganze obere Flaeche ist der Knopf
		var mehrId = 'pk-' + slug(k);
		var box = el('div', { class: 'pk__mehr', id: mehrId }, mehr);
		box.hidden = !pkMehrOffen[k];
		var oben = el('div', { class: 'pk__oben' + (pkMehrOffen[k] ? ' pk__oben--offen' : '') }, kinder);
		var knopf = el('button', { type: 'button', class: 'pk__auf', 'aria-expanded': pkMehrOffen[k] ? 'true' : 'false', 'aria-controls': mehrId, 'aria-label': 'Mehr zur Pünktlichkeit: Durchschnitt, Wochentage, letzte Fahrten' });
		knopf.addEventListener('click', function () {
			var auf = box.hidden;
			box.hidden = !auf;
			knopf.setAttribute('aria-expanded', auf ? 'true' : 'false');
			oben.classList.toggle('pk__oben--offen', auf);
			if (auf) pkMehrOffen[k] = true; else delete pkMehrOffen[k];
		});
		oben.appendChild(knopf);
		return [oben, box];
	}

	/** Karte unter dem Laufweg; erscheint erst, wenn die Fahrt oft genug beobachtet wurde. */
	function pkBlock(d, key) {
		var s = pkSchluessel(d, key);
		if (!s || !window.fetch) return null;
		var k = s.station + '|' + s.dir + '|' + s.zug;
		var box = el('section', { class: 'pk', 'data-pk': k, 'aria-label': 'Pünktlichkeit dieser Fahrt' });
		box.hidden = true;
		function fuellen(z) {
			document.querySelectorAll('.pk[data-pk="' + k.replace(/"/g, '') + '"]').forEach(function (b) {
				if (!z) { b.hidden = true; return; }
				b.textContent = '';
				pkInhalt(z, d, key, k).forEach(function (c) { b.appendChild(c); });
				b.hidden = false;
			});
		}
		if (pkCache[k] !== undefined) {
			if (pkCache[k]) setTimeout(function () { fuellen(pkCache[k]); }, 0);
			return box;
		}
		pkCache[k] = false;
		holen(urls.root + 'api/zugfahrt?station=' + encodeURIComponent(s.station) + '&dir=' + s.dir + '&zug=' + encodeURIComponent(s.zug), { headers: { 'Accept': 'application/json' } })
			.then(function (res) { return res.json(); })
			.then(function (r) { pkCache[k] = r && r.ok && r.fahrt ? r.fahrt : null; fuellen(pkCache[k]); })
			.catch(function () { delete pkCache[k]; });
		return box;
	}

	/** Kasten "Von Pendlern" unter den aktuellen Meldungen der Startseite, hoechstens drei. */
	function renderPendlerStart() {
		var box = document.getElementById('pendler-start');
		if (!box || !window.nbPendler) return;
		window.nbPendler.liste(box, { max: 3, alleUrl: urls.root + 'aktuell/#pendler' });
		wegAnwenden();
	}

	/**
	 * Zum Schreiben einladen, wenn gerade etwas los ist: eine Stoerungskarte steht da oder
	 * unter den naechsten Zuegen ist ein Ausfall oder eine grosse Verspaetung (wie bei der S3).
	 */
	function pdEinladen(karten) {
		if (!window.nbPendler) return;
		var last = departuresState.last;
		window.nbPendler.einladen(karten > 0 || !!(last && last.ok && last.richtungen && s3Noetig(last)));
	}

	function laufAnhaengen(list, row, d, key) {
		if (!d.lauf || d.lauf.length < 2) return;
		var k = laufKey(d, key);
		var offen = !!laufOffen[k];
		var panelId = 'lauf-' + slug(k);
		row.classList.add('dep--lauf');
		var knopf = el('button', {
			type: 'button', class: 'dep__auf', 'aria-expanded': offen ? 'true' : 'false', 'aria-controls': panelId,
			'aria-label': 'Halte und Ankunftszeiten: ' + fmtClock(d.zeit) + ' ' + d.linie + ' nach ' + d.ziel
		});
		row.appendChild(knopf);
		var panel = null;
		function setzen(auf) {
			knopf.setAttribute('aria-expanded', auf ? 'true' : 'false');
			row.classList.toggle('dep--offen', auf);
			if (auf && !panel) {
				panel = laufPanel(d, key);
				row.parentNode.insertBefore(panel, row.nextSibling);
			} else if (!auf && panel) {
				panel.remove();
				panel = null;
			}
		}
		knopf.addEventListener('click', function () {
			var auf = knopf.getAttribute('aria-expanded') !== 'true';
			if (auf) laufOffen[k] = true; else delete laufOffen[k];
			setzen(auf);
			if (auf) track('Laufweg', { quelle: d.quelle === 'hvv' ? 'DB Regio' : 'Nordbahn' });
		});
		if (offen) setzen(true);
	}

	/* ---------- DB Regio ab Elmshorn (api/regio, HVV Geofox) ---------- */

	var regioState = { last: null, heimat: '' };

	/** Gibt es fuer den Heimatbahnhof DB-Regio-Zuege? */
	function regioMoeglich() {
		var section = document.getElementById('abfahrten');
		var ids = ((section && section.getAttribute('data-regio-bahnhoefe')) || '').split(' ');
		return !!urls.regio && !istStrecke() && ids.indexOf(tafelState.id) !== -1;
	}

	/** Zeilen je Richtung fuer die Tafel, oder null, wenn keine dazugehoeren. */
	function regioZeilen() {
		var r = regioState.last;
		if (!regioMoeglich() || !r || regioState.heimat !== tafelState.id || !r.richtungen) return null;
		return r.richtungen;
	}

	/** Nordbahn und DB Regio nach Abfahrt sortiert; Ausfaelle der Nordbahn bleiben an ihrer Planzeit. */
	function mischeRegio(nordbahn, db) {
		var jetzt = Date.now() - 60000;
		var kommend = db.filter(function (d) { return new Date(d.ist || d.zeit).getTime() >= jetzt; });
		return nordbahn.concat(kommend).sort(function (a, b) {
			return new Date(a.ist || a.zeit) - new Date(b.ist || b.zeit);
		});
	}

	function refreshRegio() {
		if (!regioMoeglich() || document.hidden || !window.fetch) return Promise.resolve();
		var heimat = tafelState.id;
		return holen(urls.regio + '?bhf=' + encodeURIComponent(heimat), { cache: 'no-cache', headers: { 'Accept': 'application/json' } })
			.then(function (res) { return res.json(); })
			.then(function (result) {
				if (heimat !== tafelState.id || !regioMoeglich()) return;
				// Ein alter Stand (ok=false) bleibt stehen, solange er Zeilen hat; die Zeiten filtert mischeRegio
				regioState.last = result && result.richtungen ? result : null;
				regioState.heimat = heimat;
				if (departuresState.last) renderDepartures(departuresState.last);
			})
			.catch(function () { /* Tafel bleibt Nordbahn */ });
	}

	/* ---------- Heimatbahnhof und Strecke (Von/Nach) ---------- */

	var HEIMAT_KEY = 'nordbahn.heimat';
	var ROUTE_KEY = 'nordbahn.route';       // spontane Strecke { l, o, tag }, gilt bis Tagesende
	var HAMBURG_KEY = 'nordbahn.hamburg';   // Hamburger Ende fuer den Heimatbahnhof: HH, AH, ADF oder AA
	// Mein Bahnhof: Push, Meine Zuege, Statistik. Die Tafel kann davon abweichen (tafelState).
	var heimatState = { id: 'APD', name: 'Prisdorf', ast: 'stamm' };
	// Bahnhof der Strecke, dessen Abfahrten die Tafel zeigt (l der Strecke)
	var tafelState = { id: 'APD', name: 'Prisdorf', ast: 'stamm' };
	// Strecke: l ist ein Bahnhof der Nordbahn, o das andere Ende (Hamburg oder ein zweiter
	// Bahnhof). Die Richtung (richtungState) sagt, ob es von l nach o (hin) oder zurueck geht.
	var routeState = { l: 'APD', o: 'HH' };
	var HAMBURG = {
		HH: { name: 'Hamburg', teile: 'Hbf · Dammtor · Altona', liste: 'Alle Hamburger Bahnhöfe' },
		AH: { name: 'Hamburg Hbf', kurz: 'Hbf', liste: 'nur Hamburg Hbf' },
		ADF: { name: 'Dammtor', kurz: 'Dammtor', liste: 'nur Dammtor' },
		AA: { name: 'Altona', kurz: 'Altona', liste: 'nur Altona' }
	};
	var bahnhofListe = [];

	function istHamburg(id) { return Object.prototype.hasOwnProperty.call(HAMBURG, id); }
	function istStrecke() { return !istHamburg(routeState.o); }
	function bahnhofInfo(id) {
		for (var i = 0; i < bahnhofListe.length; i++) if (bahnhofListe[i].id === id) return bahnhofListe[i];
		return null;
	}
	function ortName(id) { return istHamburg(id) ? HAMBURG[id].name : (bahnhofInfo(id) || { name: id }).name; }

	function speicher(key, wert) {
		try {
			if (wert === null) localStorage.removeItem(key);
			else localStorage.setItem(key, typeof wert === 'string' ? wert : JSON.stringify(wert));
		} catch (e) { /* privater Modus: gilt bis zum Neuladen */ }
	}
	function speicherLesen(key) {
		try { return localStorage.getItem(key); } catch (e) { return null; }
	}

	function hamburgVorgabe() {
		var h = speicherLesen(HAMBURG_KEY);
		return h && istHamburg(h) ? h : 'HH';
	}
	function routeVorgabe() { return { l: heimatState.id, o: hamburgVorgabe() }; }
	function routeIstVorgabe() { return routeState.l === heimatState.id && istHamburg(routeState.o); }

	/** Gemerkte spontane Strecke, nur am selben Tag; sonst Heimatbahnhof und Hamburg. */
	function routeLesen() {
		try {
			var r = JSON.parse(speicherLesen(ROUTE_KEY) || 'null');
			if (r && r.tag === tagKey(Date.now()) && bahnhofInfo(r.l) && (istHamburg(r.o) || (bahnhofInfo(r.o) && r.o !== r.l))) return { l: r.l, o: r.o };
		} catch (e) { /* egal */ }
		return routeVorgabe();
	}

	/**
	 * Merkt die Strecke: Heimatbahnhof mit einem Hamburger Bahnhof bleibt dauerhaft (die
	 * Wahl "nur Hbf" ist eine Vorliebe), alles andere ist spontan und gilt bis Tagesende.
	 */
	function routeSpeichern() {
		if (routeIstVorgabe()) {
			speicher(HAMBURG_KEY, routeState.o === 'HH' ? null : routeState.o);
			speicher(ROUTE_KEY, null);
		} else {
			speicher(ROUTE_KEY, { l: routeState.l, o: routeState.o, tag: tagKey(Date.now()) });
		}
	}

	function heimatSetzen(id) {
		var b = bahnhofInfo(id) || { id: id, name: id, ast: 'stamm' };
		heimatState = { id: b.id, name: b.name, ast: b.ast };
	}
	function tafelSetzen(id) {
		var b = bahnhofInfo(id) || { id: id, name: id, ast: 'stamm' };
		tafelState = { id: b.id, name: b.name, ast: b.ast };
	}

	/**
	 * Mein Bahnhof. Auf der Startseite aus localStorage (gesetzt ueber die Auswahl oder in
	 * den Einstellungen), in den Einstellungen ueber das Select dort.
	 */
	function initHeimat() {
		var select = document.getElementById('heimat');
		var section = document.getElementById('abfahrten');
		try { bahnhofListe = JSON.parse((section && section.getAttribute('data-bahnhoefe')) || '[]'); } catch (e) { bahnhofListe = []; }
		if (select && !bahnhofListe.length) {
			bahnhofListe = Array.prototype.map.call(select.options, function (o) { return { id: o.value, name: o.textContent, ast: o.getAttribute('data-ast') || 'stamm' }; });
		}
		var wanted = (section && section.getAttribute('data-heimat-default')) || (select && select.getAttribute('data-heimat-default')) || 'APD';
		wanted = speicherLesen(HEIMAT_KEY) || wanted;
		if (!bahnhofInfo(wanted)) wanted = 'APD';
		heimatSetzen(wanted);
		if (select) {
			select.value = wanted;
			select.addEventListener('change', function () {
				heimatSetzen(select.value);
				speicher(HEIMAT_KEY, heimatState.id);
				track('Bahnhof', { bahnhof: heimatState.name });
				meineHeimat();
				pushSync();
			});
		}
		meineHeimat();
		pushSync();
	}

	/** Titel einer Tafel: hin von l nach o, rueck zurueck. */
	function tafelTitel(key) {
		var l = tafelState.name, o = ortName(routeState.o);
		return key === 'rueck' ? o + ' → ' + l : l + ' → ' + o;
	}

	var HAUS_SVG = '<svg class="haus" viewBox="0 0 16 16" fill="currentColor" aria-hidden="true"><path d="M8 1.5 1.5 7h2v7h3.5v-4h2v4h3.5V7h2z"/></svg>';

	function hausIcon() {
		var t = document.createElement('template');
		t.innerHTML = HAUS_SVG;
		return t.content.firstChild;
	}

	/** Ein Feld der Routenleiste fuellen: Beschriftung, Name, Haus fuer Mein Bahnhof, Hamburger Bahnhoefe. */
	function routeFeld(btn, label, id) {
		if (!btn) return;
		clear(btn);
		btn.appendChild(el('small', { text: label }));
		var b = el('b', {}, [el('span', { class: 'route__name', text: ortName(id) })]);
		if (id === heimatState.id) b.appendChild(hausIcon());
		btn.appendChild(b);
		btn.setAttribute('aria-label', label + ': ' + ortName(id) + (id === heimatState.id ? ' (Mein Bahnhof)' : '') + ', ändern');
	}

	/** Routenleiste, Tafeltitel und Heim-Chip auf die Strecke und Richtung bringen. */
	function applyRoute() {
		var r = aktuelleRichtung();
		var von = r === 'rueck' ? routeState.o : routeState.l;
		var nach = r === 'rueck' ? routeState.l : routeState.o;
		routeFeld(document.getElementById('route-von'), 'Von', von);
		routeFeld(document.getElementById('route-nach'), 'Nach', nach);
		var hin = document.getElementById('board-title-hin');
		var rueck = document.getElementById('board-title-rueck');
		if (hin) hin.textContent = tafelTitel('hin');
		if (rueck) rueck.textContent = tafelTitel('rueck');
		var chip = document.getElementById('heim-chip');
		if (chip) {
			chip.hidden = routeIstVorgabe();
			var span = chip.querySelector('span');
			if (span) span.textContent = heimatState.name;
			chip.setAttribute('aria-label', 'Zurück zu ' + heimatState.name);
		}
	}

	/** Neue Strecke uebernehmen und die Tafel neu laden. */
	function routeSetzen(l, o, r) {
		var neuTafel = l !== routeState.l || o !== routeState.o;
		routeState = { l: l, o: o };
		tafelSetzen(l);
		routeSpeichern();
		if (r && r !== aktuelleRichtung()) {
			richtungState.wahl = r;
			richtungMerken(r);
		}
		orderBoards();
		if (!neuTafel) return;
		departuresState.last = null;
		regioState.last = null;
		// Der erste Stand der neuen Strecke ist keine Neuigkeit: Ausfaelle dort nicht ansagen oder melden
		notifyPrimed.zug = false;
		renderDepartures(null);
		refreshDepartures();
	}

	/** Auswahl im Sheet: feld ist "von" oder "nach", id der gewaehlte Ort. Gleiches Ende tauscht. */
	function routeWaehlen(feld, id) {
		var r = aktuelleRichtung();
		var von = r === 'rueck' ? routeState.o : routeState.l;
		var nach = r === 'rueck' ? routeState.l : routeState.o;
		if (feld === 'von') {
			if (id === nach || (istHamburg(id) && istHamburg(nach))) nach = von;
			von = id;
		} else {
			if (id === von || (istHamburg(id) && istHamburg(von))) von = nach;
			nach = id;
		}
		if (istHamburg(von)) routeSetzen(nach, von, 'rueck');
		else routeSetzen(von, nach, 'hin');
		track('Strecke', { von: ortName(von), nach: ortName(nach) });
	}

	function routeTauschen() {
		var r = aktuelleRichtung() === 'hin' ? 'rueck' : 'hin';
		richtungState.wahl = r;
		richtungMerken(r);
		orderBoards();
		var t = document.getElementById('route-tausch');
		if (t) t.classList.toggle('is-gedreht');
		track('Richtung', { richtung: r });
	}

	function routeZurueck() {
		var v = routeVorgabe();
		richtungState.wahl = null;
		richtungMerken(richtungNachUhrzeit());
		routeSetzen(v.l, v.o, null);
		orderBoards();
	}

	/* Auswahl als Sheet (Handy) bzw. Fenster (Desktop) */
	var sheetState = { el: null, feld: '', modus: '', zurueck: null };

	function sheetSchliessen() {
		var sh = sheetState.el;
		if (!sh || sh.hidden) return;
		sh.hidden = true;
		document.documentElement.classList.remove('rsheet-offen');
		Array.prototype.forEach.call(document.querySelectorAll('.route__feld'), function (b) { b.setAttribute('aria-expanded', 'false'); });
		if (sheetState.zurueck) { try { sheetState.zurueck.focus(); } catch (e) { /* egal */ } }
	}

	function sheetOption(text, id, gewaehlt, klasse, sub, haus) {
		var b = el('button', { type: 'button', class: 'rsheet__opt' + (klasse ? ' ' + klasse : ''), role: 'menuitemradio', 'aria-checked': gewaehlt ? 'true' : 'false', 'data-id': id });
		if (haus) b.appendChild(hausIcon());
		b.appendChild(document.createTextNode(text));
		if (sub) b.appendChild(el('small', { text: sub }));
		return el('li', {}, [b]);
	}

	/** Inhalt des Sheets: Mein Bahnhof (mit Aendern), Hamburg, weitere Bahnhoefe; im Modus "heimat" nur die Strecke. */
	function sheetFuellen() {
		var panel = sheetState.el.querySelector('.rsheet__panel');
		clear(panel);
		if (sheetState.modus === 'sbahn') { sbahnSheetFuellen(panel); return; }
		var heimatModus = sheetState.modus === 'heimat';
		var r = aktuelleRichtung();
		var aktuell = heimatModus ? heimatState.id : (sheetState.feld === 'von') === (r !== 'rueck') ? routeState.l : routeState.o;
		var titel = heimatModus ? 'Mein Bahnhof' : sheetState.feld === 'von' ? 'Von wo?' : 'Wohin?';
		panel.appendChild(el('div', { class: 'rsheet__griff', 'aria-hidden': 'true' }));
		panel.appendChild(el('div', { class: 'rsheet__kopf' }, [el('h3', { id: 'rsheet-h', text: titel }), el('button', { type: 'button', class: 'rsheet__zu', 'data-zu': '1', text: 'Fertig' })]));
		if (!heimatModus) {
			panel.appendChild(el('div', { class: 'rsheet__gruppe rsheet__gruppe--aktion' }, [
				el('span', { text: 'Mein Bahnhof' }),
				el('button', { type: 'button', class: 'rsheet__link', 'data-heimat': '1', 'aria-label': 'Mein Bahnhof ändern', text: 'Ändern' })
			]));
			panel.appendChild(el('ul', { class: 'rsheet__liste', role: 'none' }, [sheetOption(heimatState.name, heimatState.id, aktuell === heimatState.id, '', '', true)]));
			panel.appendChild(el('p', { class: 'rsheet__gruppe', text: 'Hamburg' }));
			panel.appendChild(el('ul', { class: 'rsheet__liste', role: 'none' }, ['HH', 'AH', 'ADF', 'AA'].map(function (id) {
				return sheetOption(HAMBURG[id].liste, id, aktuell === id, id === 'HH' ? '' : 'rsheet__opt--ein', id === 'HH' ? HAMBURG.HH.teile : '');
			})));
		}
		panel.appendChild(el('p', { class: 'rsheet__gruppe', text: heimatModus ? 'Bahnhof wählen' : 'Weitere Bahnhöfe' }));
		panel.appendChild(el('div', { class: 'rsheet__chips', role: 'none' }, bahnhofListe.filter(function (b) {
			return heimatModus || b.id !== heimatState.id;
		}).map(function (b) {
			return el('button', { type: 'button', class: 'rsheet__chip', role: 'menuitemradio', 'aria-checked': aktuell === b.id ? 'true' : 'false', 'data-id': b.id, text: b.name });
		})));
		if (heimatModus) {
			panel.appendChild(el('p', { class: 'rsheet__notiz', text: 'Gilt dauerhaft, auch für Meine Züge und Benachrichtigungen. Geht auch in den Einstellungen.' }));
		}
	}

	function sheetOeffnen(feld, modus) {
		if (!sheetState.el) {
			var sh = el('div', { class: 'rsheet' }, [
				el('div', { class: 'rsheet__bg', 'data-zu': '1' }),
				el('div', { class: 'rsheet__panel', role: 'dialog', 'aria-modal': 'true', 'aria-labelledby': 'rsheet-h' })
			]);
			sh.hidden = true;
			sh.addEventListener('click', function (e) {
				var t = e.target.closest ? e.target.closest('[data-zu],[data-id],[data-heimat]') : null;
				if (!t) return;
				if (t.hasAttribute('data-zu')) { sheetSchliessen(); return; }
				if (t.hasAttribute('data-heimat')) { sheetState.modus = 'heimat'; sheetFuellen(); return; }
				var id = t.getAttribute('data-id');
				if (sheetState.modus === 'sbahn') {
					sheetSchliessen();
					sbahnWaehlen(sheetState.feld, id);
					return;
				}
				if (sheetState.modus === 'heimat') {
					heimatSetzen(id);
					speicher(HEIMAT_KEY, id);
					speicher(ROUTE_KEY, null);
					track('Bahnhof', { bahnhof: heimatState.name });
					meineHeimat();
					pushSync();
					sheetSchliessen();
					routeZurueck();
					return;
				}
				sheetSchliessen();
				routeWaehlen(sheetState.feld, id);
			});
			sh.addEventListener('keydown', function (e) { if (e.key === 'Escape') sheetSchliessen(); });
			document.body.appendChild(sh);
			sheetState.el = sh;
		}
		sheetState.feld = feld;
		sheetState.modus = modus || '';
		sheetState.zurueck = document.getElementById((modus === 'sbahn' ? 's' : '') + (feld === 'von' ? 'route-von' : 'route-nach'));
		if (sheetState.zurueck) sheetState.zurueck.setAttribute('aria-expanded', 'true');
		sheetFuellen();
		sheetState.el.hidden = false;
		document.documentElement.classList.add('rsheet-offen');
		var fokus = sheetState.el.querySelector('[aria-checked="true"]') || sheetState.el.querySelector('.rsheet__zu');
		if (fokus) fokus.focus();
	}

	function initRoute() {
		routeState = routeLesen();
		tafelSetzen(routeState.l);
		// Spontane Strecke ohne Hamburg: die gewaehlte Richtung gilt (Pinneberg → Elmshorn bleibt so)
		routeBereit = true;
		applyRoute();
		Array.prototype.forEach.call(document.querySelectorAll('#route .route__feld'), function (b) {
			b.setAttribute('aria-expanded', 'false');
			b.addEventListener('click', function () { sheetOeffnen(b.getAttribute('data-feld')); });
		});
		var t = document.getElementById('route-tausch');
		if (t) t.addEventListener('click', routeTauschen);
		var chip = document.getElementById('heim-chip');
		if (chip) chip.addEventListener('click', function () { routeZurueck(); track('Strecke zurück', {}); });
	}

	function refreshDepartures() {
		var section = document.getElementById('abfahrten');
		if (!section || document.hidden || !window.fetch) return Promise.resolve();
		var bhf = routeState.l, nach = istStrecke() ? routeState.o : '';
		var url = urls.abfahrten + '?bhf=' + encodeURIComponent(bhf) + (nach ? '&nach=' + encodeURIComponent(nach) : '');
		refreshRegio();
		var nr = ++departuresState.abruf;
		var alt = false;
		return holen(url, { cache: 'no-cache', headers: { 'Accept': 'application/json' } })
			.then(function (res) { alt = ausCache(res); return res.json(); })
			.then(function (result) {
				// inzwischen umgestellt oder neuer Abruf unterwegs: Antwort ist veraltet
				if (bhf !== routeState.l || nach !== (istStrecke() ? routeState.o : '') || nr !== departuresState.abruf) return;
				offline = alt;
				if (alt && result) result.ok = false;
				departuresState.last = result;
				renderDepartures(result);
				wegAnwenden(); // laedt bei Ausfall oder grosser Verspaetung zum Melden ein
			})
			.catch(function () {
				if (nr !== departuresState.abruf) return;
				if (navigator.onLine === false) offline = true;
				if (departuresState.last) {
					departuresState.last.ok = false;
					renderDepartures(departuresState.last);
				} else {
					renderDepartures({ ok: false });
				}
			});
	}

	/* ---------- S-Bahn S3 und HVV-Meldungen (api/s3, HVV Geofox) ---------- */

	var s3State = { last: null, abruf: 0 };

	/* Eigene Von/Nach-Auswahl der S-Bahn: unabhaengig von der Nordbahn-Strecke, weil man bei
	   einer Stoerung auch woanders einsteigen kann und in der Stadt mehrere S-Bahnen fahren.
	   l ist das Ende Richtung Pinneberg, o das Ende Richtung Innenstadt (nach pos der Station);
	   hin faehrt von l nach o. Die Richtung teilt sich die S-Bahn mit der Nordbahn (Tageszeit,
	   Tauschen). Pinneberg mit einer Hamburger Station bleibt gemerkt (nordbahn.stadt, wie
	   frueher der Stadtbahnhof), jede andere Wahl gilt bis Tagesende (nordbahn.sbahn). */
	var STADT_KEY = 'nordbahn.stadt';
	var SBAHN_KEY = 'nordbahn.sbahn';
	var SBAHN_HEIM = 'pinneberg';
	var sbahnState = { l: SBAHN_HEIM, o: 'hbf', last: null, abruf: 0 };
	var sbahnStationen = {};
	var sbahnBereit = false;

	function sbahnName(id) { return id === 'hbf' ? 'Hamburg Hbf' : (sbahnStationen[id] || { kurz: id }).kurz; }
	function sbahnHamburg(id) { return !!sbahnStationen[id] && sbahnStationen[id].gruppe === 'hamburg'; }
	function sbahnVorgabe() {
		var o = speicherLesen(STADT_KEY);
		if (!sbahnHamburg(o)) o = (document.getElementById('s3') || { getAttribute: function () { return ''; } }).getAttribute('data-stadt-default') || 'hbf';
		return { l: SBAHN_HEIM, o: sbahnHamburg(o) ? o : 'hbf' };
	}
	function sbahnLesen() {
		try {
			var r = JSON.parse(speicherLesen(SBAHN_KEY) || 'null');
			if (r && r.tag === tagKey(Date.now()) && sbahnStationen[r.l] && sbahnStationen[r.o] && r.l !== r.o) return { l: r.l, o: r.o };
		} catch (e) { /* egal */ }
		return sbahnVorgabe();
	}

	/** Strecke aus Von und Nach: l liegt naeher an Pinneberg; bei gleicher Lage bleibt Von vorn. */
	function sbahnOrdnen(von, nach) {
		var pv = sbahnStationen[von].pos, pn = sbahnStationen[nach].pos;
		return pn < pv ? { l: nach, o: von, r: 'rueck' } : { l: von, o: nach, r: 'hin' };
	}

	function sbahnFeld(btn, label, id) {
		if (!btn) return;
		clear(btn);
		btn.appendChild(el('small', { text: label }));
		btn.appendChild(el('b', {}, [el('span', { class: 'route__name', text: sbahnName(id) })]));
		btn.setAttribute('aria-label', 'S-Bahn ' + label + ': ' + sbahnName(id) + ', ändern');
	}

	/** Leiste und Tafeltitel der S-Bahn auf Strecke und Richtung bringen. */
	function applySbahn() {
		var r = aktuelleRichtung();
		var l = sbahnState.l, o = sbahnState.o;
		sbahnFeld(document.getElementById('sroute-von'), 'Von', r === 'rueck' ? o : l);
		sbahnFeld(document.getElementById('sroute-nach'), 'Nach', r === 'rueck' ? l : o);
		var hin = document.getElementById('s3-title-hin'), rueck = document.getElementById('s3-title-rueck');
		if (hin) hin.textContent = sbahnName(l) + ' → ' + sbahnName(o);
		if (rueck) rueck.textContent = sbahnName(o) + ' → ' + sbahnName(l);
	}

	/** Auswahl im Sheet: gleiches Ende tauscht, sonst neue Strecke in passender Richtung. */
	function sbahnWaehlen(feld, id) {
		if (!sbahnStationen[id]) return;
		var r = aktuelleRichtung();
		var von = r === 'rueck' ? sbahnState.o : sbahnState.l;
		var nach = r === 'rueck' ? sbahnState.l : sbahnState.o;
		if (feld === 'von') { if (id === nach) nach = von; von = id; }
		else { if (id === von) von = nach; nach = id; }
		var s = sbahnOrdnen(von, nach);
		var neu = s.l !== sbahnState.l || s.o !== sbahnState.o;
		sbahnState.l = s.l;
		sbahnState.o = s.o;
		if (s.l === SBAHN_HEIM && sbahnHamburg(s.o)) {
			speicher(STADT_KEY, s.o);
			speicher(SBAHN_KEY, null);
		} else {
			speicher(SBAHN_KEY, { l: s.l, o: s.o, tag: tagKey(Date.now()) });
		}
		if (s.r !== r) {
			richtungState.wahl = s.r;
			richtungMerken(s.r);
		}
		orderBoards();
		track('S-Bahn-Strecke', { von: sbahnName(von), nach: sbahnName(nach) });
		if (!neu) return;
		sbahnState.last = null;
		renderSbahn(null);
		refreshSbahn();
	}

	function initSbahn() {
		var section = document.getElementById('s3');
		if (!section) return;
		try {
			JSON.parse(section.getAttribute('data-sbahn-stationen') || '[]').forEach(function (s) { sbahnStationen[s.id] = s; });
		} catch (e) { /* ohne Liste bleibt es beim Stand vom Server */ }
		if (!sbahnStationen[SBAHN_HEIM]) return;
		var s = sbahnLesen();
		var neu = s.l !== sbahnState.l || s.o !== sbahnState.o;
		sbahnState.l = s.l;
		sbahnState.o = s.o;
		sbahnBereit = true;
		applySbahn();
		// Der Server zeigt Pinneberg ⇄ Hbf; eine andere gemerkte Strecke laedt neu
		if (neu) renderSbahn(null);
		Array.prototype.forEach.call(section.querySelectorAll('.route__feld'), function (b) {
			b.setAttribute('aria-expanded', 'false');
			b.addEventListener('click', function () { sheetOeffnen(b.getAttribute('data-feld'), 'sbahn'); });
		});
		var t = document.getElementById('sroute-tausch');
		if (t) t.addEventListener('click', function () { t.classList.toggle('is-gedreht'); routeTauschen(); });
	}

	/** Inhalt des Sheets fuer die S-Bahn: Hamburger Stationen und die S3-Strecke bis Pinneberg. */
	function sbahnSheetFuellen(panel) {
		var r = aktuelleRichtung();
		var aktuell = (sheetState.feld === 'von') === (r !== 'rueck') ? sbahnState.l : sbahnState.o;
		panel.appendChild(el('div', { class: 'rsheet__griff', 'aria-hidden': 'true' }));
		panel.appendChild(el('div', { class: 'rsheet__kopf' }, [el('h3', { id: 'rsheet-h', text: sheetState.feld === 'von' ? 'S-Bahn: von wo?' : 'S-Bahn: wohin?' }), el('button', { type: 'button', class: 'rsheet__zu', 'data-zu': '1', text: 'Fertig' })]));
		[['hamburg', 'Hamburg'], ['strecke', 'Richtung Pinneberg (S3)']].forEach(function (g) {
			var ids = Object.keys(sbahnStationen).filter(function (id) { return sbahnStationen[id].gruppe === g[0]; });
			panel.appendChild(el('p', { class: 'rsheet__gruppe', text: g[1] }));
			panel.appendChild(el('ul', { class: 'rsheet__liste', role: 'none' }, ids.map(function (id) {
				return sheetOption(sbahnName(id), id, aktuell === id, '', '', false);
			})));
		});
	}

	/** Eine S-Bahn-Tafel fuellen: jede Fahrt eine Zugkarte wie bei der Nordbahn (zugKarte), ohne Laufweg. */
	function renderS3Board(list, deps) {
		clear(list);
		if (!deps.length) {
			list.appendChild(el('li', {}, [el('p', { class: 'board__empty', text: 'Keine direkte S-Bahn in den nächsten 60 Minuten.' })]));
			return;
		}
		var nextMarked = false;
		deps.forEach(function (d) {
			// Felder der S-Bahn (delay_min, an.zeit als ISO) auf die der Nordbahn-Karte bringen
			var z = { linie: d.linie || 'S3', ziel: d.ziel || '', zeit: d.zeit, ist: d.ist, verspaetung: d.delay_min || 0, ausfall: !!d.ausfall, gleis: d.gleis || '', quelle: 'hvv' };
			var late = !z.ausfall && z.verspaetung >= 3;
			var cls = 'dep' + (z.ausfall ? ' dep--cancelled' : late ? ' dep--late' : '');
			if (!z.ausfall && !nextMarked) { cls += ' dep--next'; nextMarked = true; }
			var dest = el('div', { class: 'dep__dest', title: z.ziel }, [el('span', { class: 'dep__ziel', text: z.ziel })]);
			// Ankunft dort, wo es fuer Pendler zaehlt: am Stadtbahnhof bzw. in Pinneberg (wie nb_render_s3_ankunft)
			var an = null;
			if (d.an && !z.ausfall && d.an.zeit) {
				if (d.an.ausfall) dest.appendChild(el('small', { class: 'dep__an dep__an--ausfall', text: 'Halt ' + d.an.name + ' entfällt' }));
				else an = { zeit: fmtClock(d.an.zeit), ist: d.an.ist ? fmtClock(d.an.ist) : null, verspaetung: d.an.verspaetung || 0, name: d.an.name };
			}
			var row = zugKarte(z, cls, late, dest, an, false);
			if (z.ausfall || late) row.setAttribute('aria-label', (z.ausfall ? 'Fällt aus: ' : 'Verspätet um ' + z.verspaetung + ' Minuten: ') + fmtClock(z.zeit) + ' ' + z.linie + ' nach ' + z.ziel);
			list.appendChild(row);
		});
	}

	/** Eine aktuelle HVV-Meldung als Listeneintrag (wie nb_render_hvv_eintrag). */
	function hvvEintrag(m, now) {
		var von = Date.parse(m.von || ''), bis = Date.parse(m.bis || '');
		var meta = [];
		if (m.linien && m.linien.length) meta.push(m.linien.join(', '));
		meta.push(isNaN(bis) ? 'bis auf Weiteres' : fmtBis(now, bis));
		var text = m.text || '';
		if (text.length > 300) text = text.slice(0, 300).replace(/\s+$/, '') + ' …';
		var kicker = el('p', { class: 'feed__kicker feed__kicker--hvv', text: 'HVV-Meldung' });
		kicker.appendChild(document.createTextNode(' '));
		kicker.appendChild(el('span', { class: 'dep__ab dep__ab--aktiv', text: 'aktuell' }));
		var titel = /^https?:\/\//i.test(m.link || '') ? el('a', { href: m.link, rel: 'noopener nofollow', text: m.titel || '' }) : (m.titel || '');
		var body = [kicker, el('p', { class: 'feed__title' }, [titel])];
		if (meta.length || text) {
			var p = el('p', { class: 'feed__meta', text: meta.join(' · ') });
			if (meta.length && text) p.appendChild(el('br'));
			if (text) p.appendChild(document.createTextNode(text));
			body.push(p);
		}
		var zeit = !isNaN(von) ? von : (Date.parse(m.stand || '') || now);
		return el('li', m.id ? { class: 'is-heute', 'data-weg-id': 'hvv:' + m.id } : { class: 'is-heute' }, [el('div', { class: 'feed__time' }, [fmtWann(zeit)]), el('div', {}, body), m.id ? wegKnopf('feed__weg', 'HVV-Meldung') : null]);
	}

	/** Lagekarte und HVV-Meldungen aus der Antwort von api/s3; die Statusregel rechnet der Server (gf_status). */
	function renderS3(result) {
		var section = document.getElementById('s3');
		var card = document.getElementById('status-s3');
		if (!section) return;
		if (!result) {
			if (card && card.hasAttribute('data-ssr')) return;
			setStatus('status-s3', 'unknown', 'Lade S3 …');
			return;
		}
		if (card) card.removeAttribute('data-ssr');
		if (!(result.ok && result.s3)) {
			setStatus('status-s3', 'unknown', 'S3-Lage unbekannt');
			// Meldungen bleiben auf dem letzten Stand; ohne jeden Stand eben ohne HVV
			if (state.hvv === null) { state.hvv = []; renderMeldungen(); }
			return;
		}
		var s3 = result.s3;
		setStatus('status-s3', s3.level || 'unknown', s3.title || 'S3', s3.detail || '');
		state.hvv = s3.meldungen || [];
		renderMeldungen();
	}

	function refreshS3() {
		if (!document.getElementById('s3') || document.hidden || !window.fetch) return Promise.resolve();
		var nr = ++s3State.abruf;
		return holen(urls.s3, { cache: 'no-cache', headers: { 'Accept': 'application/json' } })
			.then(function (res) { return res.json(); })
			.then(function (result) {
				if (nr !== s3State.abruf) return;
				s3State.last = result;
				renderS3(result);
			})
			.catch(function () {
				if (nr !== s3State.abruf) return;
				if (s3State.last) { s3State.last.ok = false; renderS3(s3State.last); }
				else renderS3({ ok: false });
			});
	}

	/** Tafeln der S-Bahn aus api/sbahn; null zeigt Platzhalter (neue Strecke). */
	function renderSbahn(result) {
		var hin = document.getElementById('s3-board-hin'), rueck = document.getElementById('s3-board-rueck');
		var sub = document.getElementById('s3-sub');
		if (!result) {
			if (hin) skelettZeilen(hin);
			if (rueck) skelettZeilen(rueck);
			return;
		}
		var ok = result.ok && result.richtungen;
		if (sub) {
			if (!ok && result.fetched_at) sub.textContent = 'Keine aktuellen Daten, letzter Stand ' + fmtClock(result.fetched_at) + ' Uhr';
			else if (!ok) sub.textContent = 'Keine aktuellen Daten';
			else sub.textContent = '';
		}
		if (!result.richtungen) {
			[hin, rueck].forEach(function (list) {
				if (!list || !list.querySelector('.dep--skelett')) return;
				clear(list);
				list.appendChild(el('li', {}, [el('p', { class: 'board__empty', text: 'Keine Daten.' })]));
			});
			return;
		}
		if (hin) renderS3Board(hin, result.richtungen.hin || []);
		if (rueck) renderS3Board(rueck, result.richtungen.rueck || []);
	}

	/** S-Bahn-Tafeln laden, nur solange der Bereich als Ausweg sichtbar ist (spart Geofox-Anfragen). */
	function refreshSbahn() {
		if (!sbahnBereit || !s3Bedarf.an || document.hidden || !window.fetch || !urls.sbahn) return Promise.resolve();
		var l = sbahnState.l, o = sbahnState.o;
		var nr = ++sbahnState.abruf;
		return holen(urls.sbahn + '?l=' + encodeURIComponent(l) + '&o=' + encodeURIComponent(o), { cache: 'no-cache', headers: { 'Accept': 'application/json' } })
			.then(function (res) { return res.json(); })
			.then(function (result) {
				if (l !== sbahnState.l || o !== sbahnState.o || nr !== sbahnState.abruf) return;
				sbahnState.last = result;
				renderSbahn(result);
			})
			.catch(function () {
				if (nr !== sbahnState.abruf) return;
				if (sbahnState.last) { sbahnState.last.ok = false; renderSbahn(sbahnState.last); }
				else renderSbahn({ ok: false });
			});
	}

	/* ---------- Tab-Markierung ---------- */

	var BASE_TITLE = document.title;
	var faviconCache = {};
	var faviconBild = null;

	/**
	 * Zeichnet das Favicon (Zug von vorn, icon-64.png) und je nach Lage einen Punkt
	 * oben rechts. Solange das Bild noch laedt, null; updateBadge laeuft danach erneut.
	 */
	function faviconUrl(level) {
		if (faviconCache[level]) return faviconCache[level];
		if (!faviconBild) {
			faviconBild = new Image();
			faviconBild.onload = updateBadge;
			faviconBild.src = root() + 'assets/icons/icon-64.png';
		}
		if (!faviconBild.complete || !faviconBild.naturalWidth) return null;
		var canvas = document.createElement('canvas');
		canvas.width = 64; canvas.height = 64;
		var ctx = canvas.getContext('2d');
		if (!ctx) return null;
		ctx.drawImage(faviconBild, 0, 0, 64, 64);
		if (level) {
			ctx.beginPath(); ctx.arc(49, 15, 16, 0, Math.PI * 2);
			ctx.fillStyle = '#fff'; ctx.fill();
			ctx.beginPath(); ctx.arc(49, 15, 13, 0, Math.PI * 2);
			ctx.fillStyle = level === 'alert' ? '#d03b3b' : '#f59e0b'; ctx.fill();
		}
		try {
			faviconCache[level] = canvas.toDataURL('image/png');
		} catch (e) {
			return null;
		}
		return faviconCache[level];
	}

	/** Rot bei Störung ab "mittel" oder Zugausfall, orange bei leichter Störung oder Verspätung, sonst nichts. */
	function updateBadge() {
		var level = alertState.stoerungenSchwer || alertState.ausfaelle ? 'alert'
			: alertState.stoerungen || alertState.verspaetet ? 'warn' : '';
		var parts = [];
		if (alertState.stoerungen) parts.push(plural(alertState.stoerungen, 'Störung', 'Störungen'));
		if (alertState.ausfaelle) parts.push(plural(alertState.ausfaelle, 'Ausfall', 'Ausfälle'));
		if (!parts.length && alertState.verspaetet) parts.push(plural(alertState.verspaetet, 'Verspätung', 'Verspätungen'));
		document.title = parts.length ? '(' + parts.join(', ') + ') ' + BASE_TITLE : BASE_TITLE;
		try {
			var count = alertState.stoerungen + alertState.ausfaelle;
			if (navigator.setAppBadge) { if (count) navigator.setAppBadge(count); else navigator.clearAppBadge(); }
		} catch (e) { /* kein App-Badge verfuegbar */ }
		var link = document.getElementById('favicon');
		if (!link) return;
		var url = faviconUrl(level);
		if (url && link.href !== url) {
			link.type = 'image/png';
			link.href = url;
		}
	}

	/* ---------- Systembenachrichtigungen ---------- */

	var NOTIFY_KEY = 'nordbahn.notify';       // "1" = eingeschaltet
	var NOTIFY_ZEIT_KEY = 'nordbahn.notify.zeit'; // "pendel" (Vorgabe) oder "immer"
	var SEEN_KEY = 'nordbahn.notified';       // bereits gemeldete Ereignisse
	var PUSH_KEY = 'nordbahn.push';           // "1" = Push-Abo beim Server angelegt
	var seen = null;

	function storage(action, key, value) {
		try {
			if (action === 'get') return window.localStorage.getItem(key);
			window.localStorage.setItem(key, value);
		} catch (e) { return null; }
		return null;
	}

	function notifyEnabled() {
		return 'Notification' in window && Notification.permission === 'granted' && storage('get', NOTIFY_KEY) === '1';
	}

	/* ---------- Web Push ---------- */

	function pushKey() {
		return document.body.getAttribute('data-push-key') || '';
	}

	/** Push geht nur mit Service Worker, PushManager, HTTPS und eingerichtetem Schluessel. */
	function pushSupported() {
		return !!pushKey() && 'serviceWorker' in navigator && 'PushManager' in window && window.isSecureContext;
	}

	function pushActive() {
		return pushSupported() && storage('get', PUSH_KEY) === '1' && notifyEnabled();
	}

	function isIosOhneApp() {
		var ua = navigator.userAgent || '';
		var ios = /iP(hone|ad|od)/.test(ua) || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);
		var standalone = window.navigator.standalone === true || window.matchMedia('(display-mode: standalone)').matches;
		return ios && !standalone;
	}

	function keyBytes(b64url) {
		var pad = '='.repeat((4 - b64url.length % 4) % 4);
		var raw = window.atob((b64url + pad).replace(/-/g, '+').replace(/_/g, '/'));
		var out = new Uint8Array(raw.length);
		for (var i = 0; i < raw.length; i++) out[i] = raw.charCodeAt(i);
		return out;
	}

	function pushPost(body) {
		return fetch(root() + 'api/subscribe', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body) })
			.then(function (res) { if (!res.ok) throw new Error('subscribe ' + res.status); return res.json(); });
	}

	/** Service Worker registrieren, beim Push-Dienst abonnieren, Abo dem Server melden. */
	function pushSubscribe() {
		if (!pushSupported()) return Promise.reject(new Error('kein Push'));
		return navigator.serviceWorker.register(root() + 'sw.js').then(function (reg) {
			return navigator.serviceWorker.ready.then(function () { return reg.pushManager.getSubscription(); }).then(function (sub) {
				return sub || reg.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: keyBytes(pushKey()) });
			});
		}).then(function (sub) {
			return pushPost({ action: 'subscribe', subscription: sub.toJSON(), heimat: heimatState.id, zeit: notifyZeit(), zuege: meineZuege(), nur: notifyNur() });
		}).then(function () {
			storage('set', PUSH_KEY, '1');
		});
	}

	function pushUnsubscribe() {
		storage('set', PUSH_KEY, '0');
		if (!('serviceWorker' in navigator)) return Promise.resolve();
		return navigator.serviceWorker.getRegistration(root() + 'sw.js').then(function (reg) {
			return reg ? reg.pushManager.getSubscription() : null;
		}).then(function (sub) {
			if (!sub) return;
			return pushPost({ action: 'unsubscribe', endpoint: sub.endpoint }).catch(function () { /* egal */ }).then(function () { return sub.unsubscribe(); });
		}).catch(function () { /* egal */ });
	}

	/** Heimat, Zeitregel oder meine Zuege geaendert: Abo beim Server nachziehen. */
	function pushSync() {
		if (!pushActive()) return;
		pushSubscribe().catch(function () { /* beim naechsten Mal */ });
	}

	/**
	 * Push fuer "Meine Fahrt" (fahrt.js): fragt bei Bedarf nach der Erlaubnis, abonniert und
	 * meldet die Fahrt (oder null zum Beenden) an api/subscribe. Rejected mit "verweigert",
	 * wenn der Browser Benachrichtigungen blockiert.
	 */
	function pushFahrt(f) {
		if (!pushSupported()) return Promise.reject(new Error('kein Push'));
		if (!f) {
			return navigator.serviceWorker.getRegistration(root() + 'sw.js').then(function (reg) {
				return reg ? reg.pushManager.getSubscription() : null;
			}).then(function (sub) {
				return sub ? pushPost({ action: 'fahrt', subscription: sub.toJSON(), fahrt: null }) : null;
			});
		}
		var erlaubnis = Notification.permission === 'granted' ? Promise.resolve('granted') : new Promise(function (resolve) {
			var p = Notification.requestPermission(resolve);
			if (p && p.then) p.then(resolve);
		});
		return erlaubnis.then(function (p) {
			if (p !== 'granted') throw new Error('verweigert');
			return navigator.serviceWorker.register(root() + 'sw.js');
		}).then(function (reg) {
			return navigator.serviceWorker.ready.then(function () { return reg.pushManager.getSubscription(); }).then(function (sub) {
				return sub || reg.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: keyBytes(pushKey()) });
			});
		}).then(function (sub) {
			return pushPost({ action: 'fahrt', subscription: sub.toJSON(), fahrt: f, heimat: heimatState.id });
		});
	}

	function pushFahrtMoeglich() {
		return pushSupported() && !isIosOhneApp() && 'Notification' in window && Notification.permission !== 'denied';
	}

	function notifyZeit() {
		return storage('get', NOTIFY_ZEIT_KEY) === 'immer' ? 'immer' : 'pendel';
	}

	/* ---------- Meine Zuege ---------- */

	/*
	 * Gemerkte Zuege liegen im Browser und reisen mit dem Push-Abo zum Server
	 * (api/subscribe). Der meldet sich ab einer Stunde vor der Abfahrt bei
	 * Verspaetung, Ausfall, Abfahrt von einem anderen Bahnhof, Teilausfall und
	 * Gleiswechsel, an den gewaehlten Wochentagen (siehe inc/notify.php).
	 * Hinzugefuegt wird ueber die Suche im Abschnitt "Meine Zuege": sie kennt
	 * alle Zuege, die die Seite in den letzten zwei Wochen am Bahnhof gesehen
	 * hat (api/fahrplan), dazu die aktuelle Tafel.
	 */
	var MEINE_KEY = 'nordbahn.meine';           // gemerkte Zuege als JSON-Liste
	var NOTIFY_NUR_KEY = 'nordbahn.notify.nur'; // "1" = nur Meldungen zu meinen Zuegen
	var MEINE_MAX = 8;                          // wie NB_PUSH_MAX_ZUEGE
	var TAGE = ['Mo', 'Di', 'Mi', 'Do', 'Fr', 'Sa', 'So'];
	var VORSCHLAEGE_MAX = 30;                   // Treffer im Sheet bei einer Suche
	var fahrplanState = { heimat: '', daten: null, laedt: null };

	function notifyNur() {
		return storage('get', NOTIFY_NUR_KEY) === '1';
	}

	function meineZuege() {
		try {
			var list = JSON.parse(storage('get', MEINE_KEY) || '[]');
			return Array.isArray(list) ? list.filter(function (z) { return z && z.zug && z.heimat && z.richtung; }) : [];
		} catch (e) { return []; }
	}

	function meineSpeichern(list) {
		storage('set', MEINE_KEY, JSON.stringify(list));
		renderMeineZuege();
		pushSync();
	}

	/** Alle Zugnummern eines gemerkten oder gefundenen Zugs (Varianten wie im Baufahrplan eingeschlossen). */
	function nummernVon(z) {
		return z.nummern && z.nummern.length ? z.nummern : [z.zug];
	}

	/** Vereinigung zweier Listen, Reihenfolge der ersten bleibt. */
	function vereinige(a, b) {
		var out = a.slice();
		b.forEach(function (x) { if (out.indexOf(x) < 0) out.push(x); });
		return out;
	}

	function istMeiner(d, richtung) {
		return !!d.zug && meineZuege().some(function (z) { return z.heimat === heimatState.id && z.richtung === richtung && nummernVon(z).indexOf(d.zug) >= 0; });
	}

	/** Wochentag heute in Deutschland, 1 = Montag. */
	function wochentagHeute() {
		try {
			var tag = new Intl.DateTimeFormat('en-US', { timeZone: TZ, weekday: 'short' }).format(new Date());
			return ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'].indexOf(tag) + 1;
		} catch (e) { return 0; }
	}

	function bahnhofName(id) {
		var opt = document.querySelector('#heimat option[value="' + id + '"]');
		return opt ? opt.textContent : id;
	}

	/** Voller Name fuer die Hamburger Bahnhoefe ("Hamburg-Altona"), andere bleiben, wie sie sind. */
	function hamburgLang(name) {
		var k = hamburgKurz(name);
		return k === 'Altona' ? 'Hamburg-Altona' : k === 'Dammtor' ? 'Hamburg Dammtor' : k === 'Hbf' ? 'Hamburg Hbf' : k;
	}

	function hamburgKurz(name) {
		return /altona/i.test(name) ? 'Altona' : /dammtor/i.test(name) ? 'Dammtor' : /hbf|hauptbahnhof/i.test(name) ? 'Hbf' : (name || 'Hamburg');
	}

	/** "Prisdorf → Hbf" bzw. "Hbf → Prisdorf" fuer einen gemerkten oder gefundenen Zug. */
	function streckeText(z, heimat) {
		return z.richtung === 'hin' ? bahnhofName(heimat) + ' → ' + hamburgKurz(z.ziel) : (z.ab || 'Hamburg') + ' → ' + bahnhofName(heimat);
	}

	/** Wochentage kurz: "Mo–Fr", "Sa, So", "täglich". */
	function tageText(tage) {
		var t = (tage || []).slice().sort().join(',');
		if (t === '1,2,3,4,5,6,7') return 'täglich';
		if (t === '1,2,3,4,5') return 'Mo–Fr';
		// zusammenhaengende Tage als Spanne: "Mo–Do", ab drei Tagen
		var sortiert = (tage || []).slice().sort();
		var luecke = sortiert.some(function (n, i) { return i > 0 && n !== sortiert[i - 1] + 1; });
		if (sortiert.length >= 3 && !luecke) return TAGE[sortiert[0] - 1] + '–' + TAGE[sortiert[sortiert.length - 1] - 1];
		return sortiert.map(function (n) { return TAGE[n - 1]; }).join(', ');
	}

	/* Fahrplan fuer die Suche: einmal je Bahnhof laden, die aktuelle Tafel ergaenzt ihn. */
	function fahrplanLaden() {
		if (fahrplanState.heimat === heimatState.id && (fahrplanState.daten || fahrplanState.laedt)) return fahrplanState.laedt || Promise.resolve();
		var heimat = heimatState.id;
		fahrplanState = { heimat: heimat, daten: null, laedt: null };
		fahrplanState.laedt = holen(urls.fahrplan + '?bhf=' + encodeURIComponent(heimat), { headers: { 'Accept': 'application/json' } })
			.then(function (res) { return res.json(); })
			.then(function (d) { if (fahrplanState.heimat === heimat) fahrplanState.daten = d && d.ok ? d : { hin: [], rueck: [] }; })
			.catch(function () { if (fahrplanState.heimat === heimat) fahrplanState.daten = { hin: [], rueck: [] }; })
			.then(function () { if (fahrplanState.heimat === heimat) { fahrplanState.laedt = null; meineAbgleichen(); } });
		return fahrplanState.laedt;
	}

	/**
	 * Gemerkte Zuege mit dem Fahrplan abgleichen: neue Varianten (Baufahrplan,
	 * Fahrplanwechsel) kommen zu den Nummern, Zeit und Ziel folgen der zuletzt
	 * gesehenen Variante, und zwei gemerkte Varianten desselben Pendelzugs werden
	 * ein Eintrag mit den Wochentagen beider.
	 */
	function meineAbgleichen() {
		if (!fahrplanState.daten) return;
		var list = meineZuege();
		var neu = [];
		var gruppen = {};
		var geaendert = false;
		list.forEach(function (z) {
			var g = null;
			var gi = -1;
			if (z.heimat === fahrplanState.heimat) {
				(fahrplanState.daten[z.richtung] || []).some(function (x, i) {
					if (nummernVon(x).some(function (n) { return nummernVon(z).indexOf(n) >= 0; })) { g = x; gi = i; return true; }
					return false;
				});
			}
			if (!g) { neu.push(z); return; }
			var key = z.richtung + gi;
			var nummern = vereinige(nummernVon(g), nummernVon(z)).slice(0, 5);
			if (gruppen[key]) {
				var m = gruppen[key];
				m.nummern = vereinige(m.nummern, nummern).slice(0, 5);
				m.tage = vereinige(m.tage || [], z.tage || []).sort();
				geaendert = true;
				return;
			}
			var vorher = JSON.stringify([z.zug, z.zeit, z.ziel, z.ab, nummernVon(z)]);
			z.zug = g.zug; z.zeit = g.zeit; z.ziel = g.ziel || z.ziel; z.ab = g.ab || ''; z.linie = g.linie || z.linie; z.nummern = nummern;
			if (JSON.stringify([z.zug, z.zeit, z.ziel, z.ab, z.nummern]) !== vorher) geaendert = true;
			gruppen[key] = z;
			neu.push(z);
		});
		if (geaendert) meineSpeichern(neu);
	}

	/** Zuege einer Richtung: Fahrplan plus die Tafel (Zuege, die das Log noch nicht kennt). */
	function fahrplanZuege(richtung) {
		var list = ((fahrplanState.daten && fahrplanState.daten[richtung]) || []).map(function (z) {
			return { zug: z.zug, nummern: nummernVon(z), varianten: z.varianten || [], linie: z.linie, zeit: z.zeit, ziel: z.ziel, ab: z.ab || '', tage: z.tage || [], richtung: richtung };
		});
		var bekannt = {};
		list.forEach(function (z) { z.nummern.forEach(function (n) { bekannt[n] = true; }); });
		var tafel = departuresState.last && !departuresState.last.nach && departuresState.last.heimat && departuresState.last.heimat.id === heimatState.id && departuresState.last.richtungen;
		((tafel && tafel[richtung]) || []).forEach(function (d) {
			if (!d.zug || bekannt[d.zug] || d.ersatz_fuer) return;
			bekannt[d.zug] = true;
			list.push({ zug: d.zug, nummern: [d.zug], varianten: [], linie: d.linie, zeit: fmtClock(d.zeit_plan || d.zeit), ziel: d.ziel || '', ab: richtung === 'rueck' ? d.ab || '' : '', tage: [], richtung: richtung });
		});
		return list.sort(function (a, b) { return a.zeit < b.zeit ? -1 : a.zeit > b.zeit ? 1 : 0; });
	}

	/**
	 * Treffer fuer die Eingabe. Ziffern suchen die Abfahrt ("8", "813", "8:13",
	 * "08:13"), lange Ziffernfolgen auch die Zugnummer, Buchstaben Linie und Ziel
	 * ("rb71", "altona"). Ohne Eingabe alle Zuege der Richtung.
	 */
	function sucheTreffer(q, richtung) {
		var list = fahrplanZuege(richtung);
		// "RB 60" ist eine Linie, keine Uhrzeit: Buchstaben und folgende Ziffern gehoeren zusammen
		var woerter = String(q || '').toLowerCase().replace(/([a-zäöü])\s+(\d)/g, '$1$2').trim().split(/\s+/).filter(Boolean);
		if (!woerter.length) return list;
		return list.filter(function (z) {
			var hhmm = z.zeit.replace(':', '');
			var kurz = hhmm.replace(/^0/, '');
			var text = (z.linie + ' ' + z.ziel + ' ' + z.ab).toLowerCase().replace(/\s+/g, '');
			return woerter.every(function (w) {
				if (/^[\d:.]+$/.test(w)) {
					var ziffern = w.replace(/[:.]/g, '');
					if (/[:.]/.test(w) && w.split(/[:.]/)[0].length === 1) ziffern = '0' + ziffern; // "8:13" heisst 08:13
					return hhmm.indexOf(ziffern) === 0 || kurz.indexOf(ziffern) === 0
						|| (ziffern.length >= 4 && z.nummern.some(function (n) { return n.indexOf(ziffern) === 0; }))
						|| z.varianten.some(function (v) { var vz = v.zeit.replace(':', ''); return vz.indexOf(ziffern) === 0 || vz.replace(/^0/, '').indexOf(ziffern) === 0; });
				}
				return text.indexOf(w.replace(/\s+/g, '')) >= 0;
			});
		}).slice(0, VORSCHLAEGE_MAX);
	}

	function istGemerkt(z) {
		return meineZuege().some(function (m) {
			return m.heimat === heimatState.id && m.richtung === z.richtung && nummernVon(m).some(function (n) { return nummernVon(z).indexOf(n) >= 0; });
		});
	}

	/** "sonst 08:17 → Hbf" fuer die Varianten eines Vorschlags. */
	function variantenText(z) {
		return (z.varianten || []).map(function (v) {
			return 'sonst ' + v.zeit + (z.richtung === 'hin' ? ' → ' + hamburgKurz(v.ziel) : ' ab ' + (v.ab || 'Hamburg'));
		}).join(', ');
	}

	/*
	 * Sheet fuer die Zuege (dialog#zug-sheet): "waehlen" listet alle Zuege einer Richtung
	 * (Suche filtert), "bearbeiten" zeigt Wochentage und Entfernen fuer einen gemerkten Zug.
	 * weiter: nach der Hinfahrt aus dem Einrichten gleich die Rueckfahrt anbieten.
	 */
	var zugSheet = { modus: '', richtung: 'hin', index: -1, weiter: false };

	function zugSheetOeffnen() {
		var d = document.getElementById('zug-sheet');
		if (!d) return;
		if (d.open) return;
		if (d.showModal) d.showModal(); else d.setAttribute('open', '');
	}

	function zugSheetSchliessen() {
		var d = document.getElementById('zug-sheet');
		if (!d) return;
		if (d.close) { if (d.open) d.close(); } else d.removeAttribute('open');
	}

	function richtungText(richtung) {
		return richtung === 'hin' ? heimatState.name + ' → Hamburg' : 'Hamburg → ' + heimatState.name;
	}

	function zugWaehlenZeigen(richtung, weiter) {
		zugSheet = { modus: 'waehlen', richtung: richtung, index: -1, weiter: !!weiter };
		document.getElementById('zug-sheet-titel').textContent = richtung === 'hin' ? 'Hinfahrt' : 'Rückfahrt';
		document.getElementById('zug-sheet-text').textContent = richtungText(richtung);
		document.getElementById('zug-sheet-waehlen').hidden = false;
		document.getElementById('zug-sheet-bearbeiten').hidden = true;
		document.getElementById('zug-sheet-zu').textContent = weiter ? 'Später' : 'Abbrechen';
		var input = document.getElementById('meine-suche');
		input.value = '';
		zugSheetOeffnen();
		zugListeZeigen(true);
		fahrplanLaden().then(function () { if (zugSheet.modus === 'waehlen') zugListeZeigen(true); });
	}

	/** Liste im Sheet; beim Oeffnen zur ueblichen Pendelzeit rollen (hin 7 Uhr, zurueck 16:30). */
	function zugListeZeigen(rollen) {
		var input = document.getElementById('meine-suche');
		var ul = document.getElementById('meine-vorschlaege');
		if (!input || !ul) return;
		var richtung = zugSheet.richtung;
		var treffer = sucheTreffer(input.value, richtung);
		clear(ul);
		if (!fahrplanState.daten) {
			ul.appendChild(el('li', { class: 'meine__leer', text: 'Lade Fahrplan …' }));
			return;
		}
		if (!treffer.length) {
			ul.appendChild(el('li', { class: 'meine__leer', text: input.value.trim()
				? 'Kein Zug gefunden. Probier eine Uhrzeit wie 7:43.'
				: 'Für diesen Bahnhof kennt die Seite noch keine Züge. Sie lernt sie, sobald jemand ihn öffnet.' }));
			return;
		}
		var voll = meineZuege().length >= MEINE_MAX;
		var ziel = null;
		var ab = richtung === 'hin' ? '07:00' : '16:30';
		treffer.forEach(function (z) {
			var gemerkt = istGemerkt(z);
			var varianten = variantenText(z);
			var b = el('button', { type: 'button', class: 'zug-wahl' }, [
				el('strong', { class: 'zug-wahl__zeit', text: z.zeit }),
				linieTag(z.linie),
				el('span', { class: 'zug-wahl__strecke', text: streckeText(z, heimatState.id) }),
				gemerkt ? el('small', { text: 'gemerkt' }) : null,
				varianten ? el('small', { class: 'zug-wahl__variante', text: varianten }) : null
			]);
			b.disabled = gemerkt || voll;
			b.addEventListener('click', function () { zugMerken(z); });
			var li = el('li', null, [b]);
			if (!ziel && z.zeit >= ab) ziel = li;
			ul.appendChild(li);
		});
		if (voll) ul.insertBefore(el('li', { class: 'meine__leer', text: 'Höchstens acht Züge, entferne erst einen.' }), ul.firstChild);
		if (rollen) ul.scrollTop = ziel ? ziel.offsetTop : 0;
	}

	/**
	 * Zug merken. Wochentage: an denen er beobachtet wurde, werktags also Mo-Fr;
	 * unbekannt (nur von der Tafel) Mo-Fr, am Wochenende zusaetzlich heute.
	 */
	function zugMerken(z) {
		if (!z || istGemerkt(z)) return;
		var list = meineZuege();
		if (list.length >= MEINE_MAX) return;
		var gesehen = z.tage || [];
		var tage = gesehen.some(function (t) { return t <= 5; }) ? [1, 2, 3, 4, 5] : gesehen.slice();
		if (!tage.length) {
			tage = [1, 2, 3, 4, 5];
			if (wochentagHeute() > 5) tage.push(wochentagHeute());
		}
		list.push({ heimat: heimatState.id, richtung: z.richtung, zug: z.zug, nummern: nummernVon(z), linie: z.linie, zeit: z.zeit, ab: z.ab || '', ziel: z.ziel || '', tage: tage });
		track('Zug gemerkt', { richtung: z.richtung });
		meineSpeichern(list);
		var rueckFehlt = !list.some(function (m) { return m.richtung === 'rueck'; });
		if (zugSheet.weiter && z.richtung === 'hin' && rueckFehlt) { zugWaehlenZeigen('rueck', true); return; }
		zugSheetSchliessen();
	}

	function zugBearbeitenZeigen(i) {
		var z = meineZuege()[i];
		if (!z) return;
		zugSheet = { modus: 'bearbeiten', richtung: z.richtung, index: i, weiter: false };
		document.getElementById('zug-sheet-titel').textContent = z.zeit + ' ' + z.linie;
		document.getElementById('zug-sheet-text').textContent = streckeText(z, z.heimat);
		document.getElementById('zug-sheet-waehlen').hidden = true;
		document.getElementById('zug-sheet-bearbeiten').hidden = false;
		document.getElementById('zug-sheet-zu').textContent = 'Fertig';
		zugTageZeigen();
		zugSheetOeffnen();
	}

	function zugTageZeigen() {
		var box = document.getElementById('zug-sheet-tage');
		var i = zugSheet.index;
		var z = meineZuege()[i];
		if (!box || !z) return;
		clear(box);
		TAGE.forEach(function (name, j) {
			var an = (z.tage || []).indexOf(j + 1) >= 0;
			var b = el('button', { type: 'button', class: 'meine__tag', 'aria-pressed': an ? 'true' : 'false', text: name });
			b.addEventListener('click', function () {
				var l = meineZuege();
				if (!l[i]) return;
				var neu = (l[i].tage || []).filter(function (t) { return t !== j + 1; });
				if (!an) neu.push(j + 1);
				if (!neu.length) return; // mindestens ein Tag, sonst lieber entfernen
				l[i].tage = neu.sort();
				meineSpeichern(l);
				zugTageZeigen();
			});
			box.appendChild(b);
		});
	}

	function initMeineZuege() {
		var sheet = document.getElementById('zug-sheet');
		var input = document.getElementById('meine-suche');
		if (!sheet || !input) return;
		input.addEventListener('input', function () { zugListeZeigen(false); });
		input.addEventListener('keydown', function (ev) {
			if (ev.key !== 'Enter') return;
			ev.preventDefault();
			var erster = document.querySelector('#meine-vorschlaege .zug-wahl:not([disabled])');
			if (erster) erster.click();
		});
		document.getElementById('zug-sheet-zu').addEventListener('click', zugSheetSchliessen);
		document.getElementById('zug-sheet-weg').addEventListener('click', function () {
			var i = zugSheet.index;
			meineSpeichern(meineZuege().filter(function (x, j) { return j !== i; }));
			zugSheetSchliessen();
		});
		// Tippen auf den Hintergrund schliesst wie bei app-hinweis.js
		sheet.addEventListener('click', function (ev) { if (ev.target === sheet) zugSheetSchliessen(); });
		sheet.addEventListener('close', function () { zugSheet.modus = ''; });
		Array.prototype.forEach.call(document.querySelectorAll('[data-zug-waehlen]'), function (b) {
			b.addEventListener('click', function () { zugWaehlenZeigen(b.getAttribute('data-zug-waehlen'), true); });
		});
		initAppAnleitung();
		renderMeineZuege();
	}

	/** "Als App auf den Home-Bildschirm": Anleitung als Sheet, in der installierten App unnoetig. */
	function initAppAnleitung() {
		var d = document.getElementById('app-anleitung');
		if (!d) return;
		var app = window.navigator.standalone === true || window.matchMedia('(display-mode: standalone)').matches;
		var zeile = document.getElementById('app-zeile');
		if (zeile && app) zeile.hidden = true;
		Array.prototype.forEach.call(document.querySelectorAll('[data-app-anleitung]'), function (b) {
			b.addEventListener('click', function () { if (d.showModal) d.showModal(); else d.setAttribute('open', ''); });
		});
		var zu = function () { if (d.close) d.close(); else d.removeAttribute('open'); };
		d.addEventListener('click', function (ev) { if (ev.target === d || ev.target.hasAttribute('data-sheet-zu')) zu(); });
	}

	/** Anderer Heimatbahnhof: Liste und offenes Sheet folgen. */
	function meineHeimat() {
		if (zugSheet.modus === 'waehlen') zugWaehlenZeigen(zugSheet.richtung, zugSheet.weiter);
		renderMeineZuege();
	}

	/**
	 * Karte "Mein Pendeln": ohne gemerkten Zug das Einrichten mit dem Pendeltag,
	 * sonst je Richtung die Zuege (Zeit, Linie, Tage; antippen zum Bearbeiten) und
	 * darunter der Schalter "Bescheid geben".
	 */
	function renderMeineZuege() {
		var karte = document.getElementById('pendeln');
		if (!karte) return;
		var name = document.getElementById('heimat-name');
		if (name) name.textContent = heimatState.name;
		var list = meineZuege();
		var leer = !list.length;
		karte.classList.toggle('is-leer', leer);
		document.getElementById('pendeln-h').textContent = leer ? 'Richte dein Pendeln ein' : 'Mein Pendeln';
		var voll = list.length >= MEINE_MAX;
		['hin', 'rueck'].forEach(function (richtung) {
			var ul = document.getElementById('meine-' + richtung);
			if (!ul) return;
			clear(ul);
			var zahl = 0;
			list.forEach(function (z, i) {
				if (z.richtung !== richtung) return;
				zahl++;
				var anders = z.heimat !== heimatState.id;
				var b = el('button', { type: 'button', class: 'pend__zug', 'aria-label': z.zeit + ' ' + z.linie + ', ' + streckeText(z, z.heimat) + ', ' + tageText(z.tage) + '. Bearbeiten' }, [
					el('strong', { class: 'pend__zeit', text: z.zeit }),
					linieTag(z.linie),
					el('span', { class: 'pend__tage', text: tageText(z.tage) + (anders ? ' · ' + streckeText(z, z.heimat) : '') }),
					el('span', { class: 'pend__pfeil', 'aria-hidden': 'true', text: '›' })
				]);
				b.addEventListener('click', function () { zugBearbeitenZeigen(i); });
				ul.appendChild(el('li', null, [b]));
			});
			if (!voll) {
				var neu = el('button', { type: 'button', class: 'pend__neu', text: zahl ? '+ Weiteren Zug' : '+ Zug wählen' });
				neu.addEventListener('click', function () { zugWaehlenZeigen(richtung, false); });
				ul.appendChild(el('li', null, [neu]));
			}
		});
		renderNotifyZeilen();
	}

	/** Pendelzeiten: Montag bis Freitag, 6 bis 9 und 16 bis 19 Uhr deutscher Zeit. */
	function inPendelzeit(now) {
		var hour = NaN, day = '';
		try {
			new Intl.DateTimeFormat('en-US', { timeZone: TZ, hour: 'numeric', hour12: false, weekday: 'short' })
				.formatToParts(now || new Date())
				.forEach(function (p) {
					if (p.type === 'hour') hour = parseInt(p.value, 10) % 24;
					if (p.type === 'weekday') day = p.value;
				});
		} catch (e) { return true; }
		if (day === 'Sat' || day === 'Sun') return false;
		return (hour >= 6 && hour < 9) || (hour >= 16 && hour < 19);
	}

	function notifyAllowedNow() {
		return notifyZeit() === 'immer' || inPendelzeit();
	}

	function loadSeen() {
		if (seen) return seen;
		seen = {};
		try {
			var raw = JSON.parse(storage('get', SEEN_KEY) || '{}');
			var cutoff = Date.now() - 12 * 3600 * 1000;
			Object.keys(raw).forEach(function (k) { if (raw[k] > cutoff) seen[k] = raw[k]; });
		} catch (e) { seen = {}; }
		return seen;
	}

	/** Ausfaelle der angezeigten Zuege als Ereignisse (eine ID je Zug und Tag). */
	function collectEvents(result) {
		var events = [];
		if (!result || !result.richtungen) return events;
		['hin', 'rueck'].forEach(function (key) {
			(result.richtungen[key] || []).slice(0, 6).forEach(function (d) {
				if (!d.ausfall) return;
				var richtung = tafelTitel(key);
				events.push({
					mein: istMeiner(d, key),
					id: 'zug:' + tafelState.id + (istStrecke() ? '>' + routeState.o : '') + ':' + (d.zug || d.linie + d.zeit),
					ansage: 'Zugausfall: ' + d.linie + ' um ' + fmtClock(d.zeit) + ' Uhr ' + (d.ab ? 'ab ' + d.ab + ' ' : '') + 'nach ' + d.ziel + ' fällt aus',
					title: 'Zugausfall ' + d.linie + ' um ' + fmtClock(d.zeit) + ' Uhr',
					body: richtung + (d.ab ? ' ab ' + d.ab : '') + (d.hinweis ? '. ' + d.hinweis : '')
						+ (d.ersatz ? '. Fährt stattdessen ab ' + d.ersatz.ab + ' um ' + fmtClock(d.ersatz.zeit) + ' Uhr' : '')
				});
			});
		});
		return events;
	}

	// Je Art (Stoerungen, Zugausfaelle) einmal: was beim ersten Stand schon da ist, wird nicht gemeldet
	var notifyPrimed = {};

	/**
	 * Meldet nur, was seit dem letzten Mal neu ist; beim ersten Laden wird nichts gemeldet.
	 * $art trennt die beiden Quellen (st: Stoerungen aus dem Lagebild, zug: Ausfaelle aus den
	 * Abfahrten), damit der erste Stand der einen nicht als Neuigkeit der anderen gilt.
	 * Neues geht immer als Ansage an Screenreader, als Systembenachrichtigung nur, wenn
	 * eingeschaltet und nicht ohnehin per Web Push unterwegs.
	 */
	function notifyNew(events, art) {
		var list = loadSeen();
		var fresh = events.filter(function (ev) { return !list[ev.id]; });
		fresh.forEach(function (ev) { list[ev.id] = Date.now(); });
		if (fresh.length) storage('set', SEEN_KEY, JSON.stringify(list));
		if (!notifyPrimed[art]) { notifyPrimed[art] = true; return; }
		ansagen(fresh);
		if (!notifyEnabled() || pushActive()) return;
		// Meine Zuege melden sich immer, alles andere nur ohne "nur meine Zuege" und zur gewaehlten Zeit
		var allesErlaubt = !notifyNur() && notifyAllowedNow();
		fresh.filter(function (ev) { return ev.mein || allesErlaubt; }).slice(0, 3).forEach(function (ev) {
			try {
				var n = new Notification(ev.title, { body: ev.body, icon: root() + 'assets/icons/icon-192.png', tag: ev.id, lang: 'de' });
				n.onclick = function () { window.focus(); n.close(); };
			} catch (e) { /* Benachrichtigung nicht moeglich */ }
		});
	}

	/**
	 * Ansage fuer Screenreader in der versteckten Statuszeile (#ansage, aria-live): nur was
	 * neu ist, hoechstens drei Ereignisse je Stand, und nur eine Minute lang. Die Tafeln selbst
	 * sind keine Live-Regionen mehr: sie werden jede halbe Minute neu aufgebaut und wuerden
	 * sonst komplett vorgelesen.
	 */
	var ansageTimer = null;

	function ansagen(events) {
		var box = document.getElementById('ansage');
		if (!box || !events.length) return;
		box.textContent = events.slice(0, 3).map(function (ev) { return ev.ansage || ev.title; }).join('. ') + '.';
		// Nach einer Minute leeren: wer spaeter durch die Seite geht, soll keine alte Ansage vorfinden
		clearTimeout(ansageTimer);
		ansageTimer = setTimeout(function () { box.textContent = ''; }, 60000);
	}

	/**
	 * Zahnrad im Kopf (Link zu den Einstellungen) nennt in Titel und Beschriftung, ob
	 * Benachrichtigungen an sind; auf der Einstellungsseite die Schalter (renderNotifyZeilen).
	 */
	function renderNotify() {
		var unterstuetzt = 'Notification' in window;
		var blockiert = unterstuetzt && Notification.permission === 'denied';
		var on = notifyEnabled();
		var nur = notifyNur();
		var text = !unterstuetzt ? 'Benachrichtigungen hier nicht möglich' : blockiert ? 'Benachrichtigungen im Browser blockiert'
			: on ? 'Benachrichtigungen an' + (nur ? ', nur meine Züge' : notifyZeit() === 'pendel' ? ', nur zu Pendelzeiten' : '') : 'Benachrichtigungen aus';
		var btn = document.getElementById('notify-toggle');
		if (btn) {
			btn.title = 'Einstellungen · ' + text;
			var label = document.getElementById('notify-label');
			if (label) label.textContent = 'Einstellungen, ' + text;
		}

		renderMeineZuege();
	}

	/**
	 * Schalter der Einstellungsseite: "Bescheid geben" (an/aus) und "Auch Stoerungen und
	 * Eilmeldungen" (an = nicht nur meine Zuege). Die Zeitregel (Pendelzeiten oder immer)
	 * hat keinen eigenen Schalter mehr; ihr Stand steht als Text unter dem Stoerungen-Schalter.
	 */
	function renderNotifyZeilen() {
		var box = document.getElementById('notify-on');
		if (!box) return;
		var unterstuetzt = 'Notification' in window;
		var blockiert = unterstuetzt && Notification.permission === 'denied';
		var on = notifyEnabled();
		var ios = !unterstuetzt && isIosOhneApp();
		box.disabled = !unterstuetzt || blockiert;
		box.checked = on;
		var hint = document.getElementById('notify-hint');
		if (hint) {
			var h = ios ? '' : !unterstuetzt ? 'Dieser Browser kann keine Benachrichtigungen anzeigen.'
				: blockiert ? 'Im Browser blockiert. Erlaube Benachrichtigungen für diese Seite in den Browser-Einstellungen.' : '';
			hint.textContent = h;
			hint.hidden = h === '';
		}
		var pushHint = document.getElementById('notify-push-hint');
		if (pushHint) {
			var ph = on && !pushActive() ? 'Dieser Browser meldet nur, solange die Seite offen ist.' : '';
			pushHint.textContent = ph;
			pushHint.hidden = ph === '';
		}
		var iosBox = document.getElementById('pendeln-ios');
		if (iosBox) iosBox.hidden = !ios;
		var alles = document.getElementById('notify-alles');
		if (alles) {
			alles.disabled = box.disabled;
			alles.checked = on && !notifyNur();
		}
		var allesText = document.getElementById('notify-alles-text');
		if (allesText) {
			allesText.textContent = ios ? 'Auf dem iPhone nur als App, siehe unten'
				: notifyZeit() === 'immer' ? 'Zugausfälle am Bahnhof und Infrastrukturstörungen, rund um die Uhr'
				: 'Zugausfälle am Bahnhof und Infrastrukturstörungen, werktags zu Pendelzeiten';
		}
	}

	/** Einschalten: Erlaubnis holen, Push abonnieren, kurze Bestaetigung zeigen. */
	function notifyEinschalten() {
		if (!('Notification' in window)) return;
		Notification.requestPermission().then(function (perm) {
			if (perm !== 'granted') { renderNotify(); return; }
			storage('set', NOTIFY_KEY, '1');
			track('Benachrichtigung an');
			var done = function () {
				try {
					var was = notifyNur() ? 'zu deinen gemerkten Zügen' : 'bei neuen Zugausfällen und Störungen';
					var body = pushActive()
						? 'Du bekommst jetzt eine Meldung ' + was + ', auch wenn die Seite zu ist.'
						: 'Du bekommst jetzt eine Meldung ' + was + ', solange die Seite offen ist.';
					new Notification('Bahn-Pinneberg.de', { body: body, icon: root() + 'assets/icons/icon-192.png', lang: 'de' });
				} catch (e) { /* egal */ }
				renderNotify();
			};
			if (pushSupported()) pushSubscribe().then(done, function () { storage('set', PUSH_KEY, '0'); done(); });
			else done();
		});
	}

	function initNotify() {
		renderNotify();
		var box = document.getElementById('notify-on');
		var aus = function () {
			storage('set', NOTIFY_KEY, '0');
			pushUnsubscribe().then(renderNotify);
			renderNotify();
		};
		// Bescheid geben: beim ersten Einschalten nur meine Zuege, Stoerungen sind ein eigener Schalter
		if (box) box.addEventListener('change', function () {
			if (!box.checked) { aus(); return; }
			if (storage('get', NOTIFY_NUR_KEY) === null) storage('set', NOTIFY_NUR_KEY, '1');
			notifyEinschalten();
		});
		var alles = document.getElementById('notify-alles');
		if (alles) alles.addEventListener('change', function () {
			storage('set', NOTIFY_NUR_KEY, alles.checked ? '0' : '1');
			if (alles.checked && !notifyEnabled()) { notifyEinschalten(); return; }
			// ohne gemerkten Zug bliebe "nur meine Zuege" stumm: dann ganz aus
			if (!alles.checked && !meineZuege().length) { aus(); return; }
			renderNotify();
			pushSync();
		});
	}

	/* ---------- Alles loeschen (Einstellungen) ---------- */

	function initDaten() {
		var btn = document.getElementById('daten-loeschen');
		if (!btn) return;
		btn.addEventListener('click', function () {
			if (!window.confirm('Alles löschen, was dieser Browser für Bahn-Pinneberg.de gespeichert hat? Gemerkte Züge und Benachrichtigungen sind dann weg.')) return;
			btn.disabled = true;
			pushUnsubscribe().then(function () {
				try {
					Object.keys(window.localStorage).forEach(function (k) { if (k.indexOf('nordbahn.') === 0) window.localStorage.removeItem(k); });
					// auch die gemerkte Richtung der Abfahrtstafel (sessionStorage)
					Object.keys(window.sessionStorage).forEach(function (k) { if (k.indexOf('nordbahn.') === 0) window.sessionStorage.removeItem(k); });
				} catch (e) { /* privater Modus */ }
				// und den letzten Stand fuer offline (Service Worker)
				var weg = window.caches ? caches.keys().then(function (n) { return Promise.all(n.filter(function (k) { return k.indexOf('nb-') === 0; }).map(function (k) { return caches.delete(k); })); }) : Promise.resolve();
				weg.catch(function () {}).then(function () { window.location.reload(); });
			});
		});
	}

	/* ---------- Steuerung ---------- */

	function renderAll() {
		renderFreshness();
		renderStatus();
		renderMeldungen();
	}

	function setData(data) {
		state.data = data || {};
		prepare(state.data);
		renderAll();
		// Ein neuer Sonderfahrplan aendert die Fahrplankarte auch ohne neue Abfahrten
		if (departuresState.last) renderBetrieb(departuresState.last);
	}

	function refresh() {
		if (document.hidden || !window.fetch) return Promise.resolve();
		var app = document.getElementById('app');
		var url = urls.data;
		return holen(url, { cache: 'no-cache', headers: { 'Accept': 'application/json' } })
			.then(function (res) { if (!res.ok) throw new Error(res.status); if (ausCache(res)) throw new Error('offline'); return res.json(); })
			.then(function (data) {
				if (!data || !data.received_at) return;
				if (state.data && state.data.received_at === data.received_at) {
					renderFreshness();
					return;
				}
				app.classList.add('is-loading');
				setData(data);
				app.classList.remove('is-loading');
			})
			.catch(function () { renderFreshness(); });
	}

	/** Einstellungsseite: kein Nachladen der Lage, nur Bahnhof, Meine Zuege, Benachrichtigungen, Daten. */
	function bootEinstellungen() {
		initHeimat();
		initNotify();
		initMeineZuege();
		initDaten();
		if (meineZuege().length) fahrplanLaden();
	}

	function boot() {
		// Start melden: ohne diese Marke nimmt das Inline-Skript im Head (nb_theme_head) die
		// Klasse js nach zehn Sekunden wieder weg, damit die Seite auch ohne dieses Script lesbar ist
		document.documentElement.setAttribute('data-app', '1');
		document.documentElement.classList.add('js');
		resolveUrls();
		if (document.body.getAttribute('data-seite') === 'einstellungen') { bootEinstellungen(); return; }
		var raw = document.getElementById('nordbahn-data');
		var data = {};
		try { data = JSON.parse(raw.textContent); } catch (e) { data = {}; }
		bindWeg();
		setData(data);
		// Mit HVV-Zugang steht bis zur Antwort von api/s3 noch die Liste vom Server
		wegAnwenden();
		setInterval(refresh, REFRESH_MS);
		setInterval(renderFreshness, 60000);
		setInterval(function () { if (!document.hidden && !offline && navigator.onLine !== false) window.location.reload(); }, RELOAD_MS);
		document.documentElement.classList.add('js');
		initRichtung();
		orderBoards();
		setInterval(orderBoards, 30000);
		if (document.getElementById('abfahrten')) {
			initHeimat();
			initRoute();
			renderDepartures(null);
			refreshDepartures();
			setInterval(refreshDepartures, DEPARTURES_MS);
			setInterval(function () { if (departuresState.last) renderDepartures(departuresState.last); }, 30000);
			if (window.nbPendler) {
				window.nbPendler.beiAenderung(function () {
					renderPendlerStart();
					if (departuresState.last) renderDepartures(departuresState.last);
				});
				window.nbPendler.start(urls.root, { heimat: function () { return heimatState; } });
			}
		}
		if (document.getElementById('s3')) {
			initSbahn();
			renderS3(null);
			refreshS3();
			refreshSbahn();
			setInterval(refreshS3, DEPARTURES_MS);
			setInterval(refreshSbahn, DEPARTURES_MS);
			setInterval(function () { if (sbahnState.last) renderSbahn(sbahnState.last); }, 30000);
		}
		if (window.nbFahrt && document.getElementById('fahrt')) {
			window.nbFahrt.beiAenderung(function () { if (departuresState.last) renderDepartures(departuresState.last); });
			window.nbFahrt.start({ root: urls.root, push: { moeglich: pushFahrtMoeglich, fahrt: pushFahrt } });
		}
		initNotify();
		// Gemerkte Zuege mit dem Fahrplan abgleichen (neue Varianten im Baufahrplan)
		if (meineZuege().length) fahrplanLaden();
		initRefreshButton();
		document.addEventListener('visibilitychange', aufwachen);
		window.addEventListener('pageshow', function (e) { if (e.persisted) aufwachen(); });
		window.addEventListener('focus', aufwachen);
		window.addEventListener('online', aufwachen);
	}

	/**
	 * Alles nachladen und dabei den Pfeil an der Zeitangabe drehen lassen: per Tipp auf die
	 * Zeitangabe (fuer die Webapp ohne Browserleiste) und automatisch, sobald die Seite
	 * wieder in den Vordergrund kommt.
	 */
	var letztesNachladen = 0;
	function nachladen() {
		var btn = document.getElementById('freshness');
		if (!btn || !window.fetch || !window.Promise || document.hidden) return;
		if (btn.classList.contains('is-busy')) return;
		btn.classList.add('is-busy');
		standKnopfBusy(true);
		var started = letztesNachladen = Date.now();
		renderFreshness();
		Promise.all([refresh(), refreshDepartures(), refreshS3()]).then(done, done);
		function done() {
			// mindestens eine halbe Umdrehung, sonst flackert es nur
			setTimeout(function () { btn.classList.remove('is-busy'); standKnopfBusy(false); renderFreshness(); }, Math.max(0, 600 - (Date.now() - started)));
		}
	}

	function laedtGerade() {
		var btn = document.getElementById('freshness');
		return !!btn && btn.classList.contains('is-busy');
	}

	/** Der Knopf ueber der Abfahrtsliste dreht beim Nachladen mit. */
	function standKnopfBusy(an) {
		Array.prototype.forEach.call(document.querySelectorAll('.abf-stand__knopf'), function (b) { b.classList.toggle('is-busy', an); });
	}

	function initRefreshButton() {
		var btn = document.getElementById('freshness');
		if (btn) btn.addEventListener('click', nachladen);
	}

	/**
	 * Zurueck im Vordergrund: Tab gewechselt, Home-Screen-App wieder geoeffnet (iOS meldet das
	 * je nach Version per visibilitychange, pageshow oder focus) oder Netz wieder da. Die
	 * Ereignisse kommen oft zu zweit, ein Nachladen reicht.
	 */
	function aufwachen() {
		if (Date.now() - letztesNachladen > 5000) nachladen();
	}

	if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', boot);
	else boot();
})();
