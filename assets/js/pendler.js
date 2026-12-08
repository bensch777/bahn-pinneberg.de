/*
 * Pendlermeldungen (api/pendler.php): kurze Texte von Fahrgaesten zu Thema und Bahnhof,
 * optional an einer Fahrt. Dieses Script holt die laufenden Meldungen, zeichnet sie auf
 * der Startseite (Bereich "Von Pendlern"), in der aufgeklappten Fahrt der
 * Tafel und die Knoepfe an den Pendlermeldungen der Chronik unter /aktuell/, und bringt
 * den Dialog zum Schreiben mit.
 *
 * Seiten melden sich mit nbPendler.start(root, { heimat: fn }) an und hoeren mit
 * nbPendler.beiAenderung(fn) auf neue Daten. Bausteine: liste(container, optionen),
 * zugBlock(zug), zeilenSymbol(zug), schreiben(vorgabe), einladen(an).
 *
 * Im Dialog laesst sich optional ein Zug waehlen, der gerade unterwegs ist oder gleich
 * abfaehrt. Die Liste kommt beim Oeffnen aus api/karte (dieselben Zuege, die
 * api/pendler als bekannt annimmt).
 *
 * Im Browser bleibt (localStorage nordbahn.pendler, nach 24 Stunden verworfen), welche
 * Meldungen man selbst geschrieben hat (mit dem Zufallsgeheimnis zum Bearbeiten und
 * Loeschen, beides drei Stunden lang) und wie
 * man abgestimmt hat, damit die Knoepfe gedrueckt aussehen. Der Wert geht nirgendwohin
 * ausser beim Bearbeiten und Loeschen das Geheimnis der eigenen Meldung an api/pendler.
 */
(function () {
	'use strict';

	var THEMEN = [
		{ id: 'lage', text: 'Lage unterwegs', symbol: 'lage', beispiel: 'Durchsage: Personen im Gleis bei Tornesch, Weiterfahrt in ca. 20 Min.' },
		{ id: 'sev', text: 'Ersatzverkehr', symbol: 'bus', beispiel: 'SEV-Bus hält am ZOB Steig 4, nicht vor dem Bahnhof.' },
		{ id: 'bahnhof', text: 'Am Bahnhof', symbol: 'bahnhof', beispiel: 'Aufzug zu Gleis 2 außer Betrieb.' },
		{ id: 'tipp', text: 'Tipp', symbol: 'tipp', beispiel: 'RE7 ab Elmshorn 7:42 hat noch Platz und ist schneller.' }
	];
	var THEMA = {};
	THEMEN.forEach(function (t) { THEMA[t.id] = t; });
	var MAX_TEXT = 500; // wie NB_PD_MAX in api/pendler.php
	var REFRESH_MS = 60 * 1000;
	var SPEICHER_KEY = 'nordbahn.pendler';
	var SPEICHER_MS = 24 * 60 * 60 * 1000;
	var LOESCHEN_MS = 3 * 60 * 60 * 1000;
	var GRUENDE = {
		zu_kurz: 'Bitte schreib ein paar Worte mehr (mindestens 10 Zeichen).',
		zu_lang: 'Bitte kürzer, höchstens ' + MAX_TEXT + ' Zeichen.',
		link: 'Links veröffentlichen wir nicht.',
		kontakt: 'Telefonnummern und E-Mail-Adressen veröffentlichen wir nicht.',
		kontrolle: 'Hinweise auf Fahrkartenkontrollen veröffentlichen wir nicht.',
		beleidigung: 'Bitte ohne Beleidigungen.',
		person: 'Bitte keine Personen beschreiben oder nennen, auch kein Personal.',
		werbung: 'Werbung veröffentlichen wir nicht.',
		thema: 'Das scheint nichts mit der Bahn zu tun zu haben.',
		sonst: 'Diese Meldung können wir so nicht veröffentlichen.'
	};
	var STATUS = {
		limit: 'Du hast gerade schon einiges gemeldet. Bitte versuch es später noch mal.',
		gesperrt: 'Von hier geht heute keine Meldung mehr.',
		doppelt: 'Genau das hat schon jemand gemeldet. Bestätige es gern mit „Stimmt noch“.',
		ungueltig: 'Bitte wähle ein Thema und einen Bahnhof.',
		verboten: 'Diese Meldung kannst du hier nicht bearbeiten.',
		vorbei: 'Diese Meldung ist abgelaufen oder entfernt und lässt sich nicht mehr bearbeiten.',
		zu_spaet: 'Bearbeiten geht nur in den ersten drei Stunden.',
		zu_oft: 'Diese Meldung wurde schon oft genug geändert.',
		unbekannt: 'Diese Meldung gibt es nicht mehr.',
		fehler: 'Das hat nicht geklappt. Bitte versuch es gleich noch mal.'
	};

	var state = { nachEigener: null, url: '', an: false, geladen: false, laeuft: false, zuletzt: 0, meldungen: [], heimat: null, einladen: false, status: {} };
	var hoerer = [];

	function el(tag, attrs, children) {
		var node = document.createElement(tag);
		Object.keys(attrs || {}).forEach(function (k) {
			if (k === 'class') node.className = attrs[k];
			else if (k === 'text') node.textContent = attrs[k];
			else if (attrs[k] !== null && attrs[k] !== undefined && attrs[k] !== false) node.setAttribute(k, attrs[k] === true ? '' : attrs[k]);
		});
		(children || []).forEach(function (c) {
			if (c !== null && c !== undefined) node.appendChild(typeof c === 'string' ? document.createTextNode(c) : c);
		});
		return node;
	}

	/* Icons in der Art der Kopfzeile: gefuellt, 24er Raster, Farbe aus dem Text */
	var ICONS = {
		lage: 'M18 11v2h4v-2h-4Zm-2 6.61c.96.71 2.21 1.65 3.2 2.39.4-.53.8-1.07 1.2-1.6-.99-.74-2.24-1.68-3.2-2.4-.4.54-.8 1.08-1.2 1.61ZM20.4 5.6 19.2 4c-.99.74-2.24 1.68-3.2 2.4l1.2 1.6c.96-.72 2.21-1.65 3.2-2.4ZM4 9a2 2 0 0 0-2 2v2a2 2 0 0 0 2 2h1v4h2v-4h1l5 3V6L8 9H4Zm11.5 3c0-1.33-.58-2.53-1.5-3.35v6.69c.92-.81 1.5-2.01 1.5-3.34Z',
		bus: 'M4 16c0 .88.39 1.67 1 2.22V20a1 1 0 0 0 1 1h1a1 1 0 0 0 1-1v-1h8v1a1 1 0 0 0 1 1h1a1 1 0 0 0 1-1v-1.78c.61-.55 1-1.34 1-2.22V6c0-3.5-3.58-4-8-4s-8 .5-8 4v10Zm3.5 1a1.5 1.5 0 1 1 0-3 1.5 1.5 0 0 1 0 3Zm9 0a1.5 1.5 0 1 1 0-3 1.5 1.5 0 0 1 0 3ZM18 11H6V6h12v5Z',
		bahnhof: 'M12 2c-4 0-8 .5-8 4v9.5C4 17.43 5.57 19 7.5 19L6 20.5v.5h2.23l2-2H14l2 2h2v-.5L16.5 19c1.93 0 3.5-1.57 3.5-3.5V6c0-3.5-3.58-4-8-4ZM7.5 17a1.5 1.5 0 1 1 0-3 1.5 1.5 0 0 1 0 3Zm3.5-7H6V6h5v4Zm2 0V6h5v4h-5Zm3.5 7a1.5 1.5 0 1 1 0-3 1.5 1.5 0 0 1 0 3Z',
		tipp: 'M9 21a1 1 0 0 0 1 1h4a1 1 0 0 0 1-1v-1H9v1Zm3-19a7 7 0 0 0-4 12.74V17a1 1 0 0 0 1 1h6a1 1 0 0 0 1-1v-2.26A7 7 0 0 0 12 2Z',
		sprechblase: 'M20 2H4a2 2 0 0 0-2 2v18l4-4h14a2 2 0 0 0 2-2V4a2 2 0 0 0-2-2Z',
		fahne: 'M14.4 6 14 4H5v17h2v-7h5.6l.4 2h7V6h-5.6Z',
		plus: 'M19 13h-6v6h-2v-6H5v-2h6V5h2v6h6v2Z'
	};
	function icon(name, cls) {
		var ns = 'http://www.w3.org/2000/svg';
		var svg = document.createElementNS(ns, 'svg');
		svg.setAttribute('class', cls || 'pd-icon');
		svg.setAttribute('viewBox', '0 0 24 24');
		svg.setAttribute('aria-hidden', 'true');
		var path = document.createElementNS(ns, 'path');
		path.setAttribute('d', ICONS[name] || '');
		svg.appendChild(path);
		return svg;
	}

	function uhr(iso) {
		var d = new Date(iso);
		if (isNaN(d)) return '';
		try { return d.toLocaleTimeString('de-DE', { timeZone: 'Europe/Berlin', hour: '2-digit', minute: '2-digit' }); } catch (e) { return ''; }
	}

	/** "gerade eben", "vor 4 Min.", "vor 2 Std." */
	function wann(iso) {
		var min = Math.round((Date.now() - Date.parse(iso)) / 60000);
		if (isNaN(min)) return '';
		if (min < 1) return 'gerade eben';
		if (min < 60) return 'vor ' + min + ' Min.';
		return 'vor ' + Math.floor(min / 60) + ' Std.';
	}

	function track(name, props) {
		try { if (window.plausible) window.plausible(name, { props: props || {} }); } catch (e) { /* egal */ }
	}

	/* ---------- Eigenes im Browser ---------- */

	function speicherLesen() {
		try {
			var roh = JSON.parse(localStorage.getItem(SPEICHER_KEY) || '{}') || {};
			var jetzt = Date.now(), out = { eigene: {}, stimmen: {} };
			['eigene', 'stimmen'].forEach(function (teil) {
				Object.keys(roh[teil] || {}).forEach(function (id) {
					var v = roh[teil][id];
					if (v && jetzt - v.t < SPEICHER_MS) out[teil][id] = v;
				});
			});
			return out;
		} catch (e) { return { eigene: {}, stimmen: {} }; }
	}
	function speicherSchreiben(s) {
		try {
			if (Object.keys(s.eigene).length || Object.keys(s.stimmen).length) localStorage.setItem(SPEICHER_KEY, JSON.stringify(s));
			else localStorage.removeItem(SPEICHER_KEY);
		} catch (e) { /* privater Modus: dann eben ohne Merken */ }
	}
	function eigene(id) {
		var e = speicherLesen().eigene[id];
		return e && Date.now() - e.t < LOESCHEN_MS ? e : null;
	}
	function stimme(id) {
		var s = speicherLesen().stimmen[id];
		return s ? s.a : '';
	}

	/** Unsichtbare Zeichen aus kopierten Texten (weiches Trennzeichen, Breite null); der Server wirft sie auch raus. */
	function unsichtbarRaus(t) { return String(t || '').replace(/[\u00AD\u200B-\u200D\u2060\uFEFF]/g, ''); }

	function geheimnis() {
		var bytes = new Uint8Array(16);
		try { window.crypto.getRandomValues(bytes); } catch (e) { for (var i = 0; i < 16; i++) bytes[i] = Math.floor(Math.random() * 256); }
		return Array.prototype.map.call(bytes, function (b) { return ('0' + b.toString(16)).slice(-2); }).join('');
	}

	/* ---------- Daten ---------- */

	function melden() {
		hoerer.forEach(function (fn) { try { fn(); } catch (e) { /* naechster */ } });
	}

	function uebernehmen(daten) {
		if (!daten || typeof daten !== 'object') return;
		if (typeof daten.an === 'boolean') state.an = daten.an;
		if (Array.isArray(daten.meldungen)) state.meldungen = daten.meldungen;
		state.geladen = true;
		melden();
	}

	function laden() {
		if (!state.url || state.laeuft || !window.fetch) return;
		state.laeuft = true;
		state.zuletzt = Date.now();
		fetch(state.url, { cache: 'no-store', headers: { 'Accept': 'application/json' } })
			.then(function (r) { return r.ok ? r.json() : null; })
			.then(uebernehmen)
			.catch(function () { /* naechster Versuch im Intervall */ })
			.then(function () { state.laeuft = false; });
	}

	function post(felder) {
		var form = new URLSearchParams();
		Object.keys(felder).forEach(function (k) { if (felder[k] !== null && felder[k] !== undefined) form.set(k, felder[k]); });
		return fetch(state.url, { method: 'POST', body: form, credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
			.then(function (r) { return r.json().catch(function () { return { ok: false, status: 'fehler' }; }); });
	}

	/** Stimmt noch, stimmt nicht mehr, unangemessen oder loeschen. */
	function aktion(id, was) {
		var felder = { aktion: was, id: id };
		if (was === 'loeschen') {
			var e = eigene(id);
			if (!e) return;
			felder.geheim = e.g;
		}
		state.status[id] = { text: 'Wird gesendet …', fehler: false };
		melden();
		post(felder).then(function (antwort) {
			var ok = antwort && antwort.ok;
			var s = speicherLesen();
			if (ok && was === 'loeschen') delete s.eigene[id];
			else if (ok) s.stimmen[id] = { a: was, t: Date.now() };
			speicherSchreiben(s);
			if (ok && was === 'stimmt') track('Pendlermeldung bestätigt');
			var texte = { bestaetigt: 'Danke, bestätigt.', notiert: was === 'unangemessen' ? 'Danke, wir schauen es uns an.' : 'Danke für den Hinweis.', beendet: 'Danke, ausgeblendet.', gemeldet: 'Danke, ausgeblendet, bis wir es geprüft haben.', geloescht: 'Gelöscht.' };
			state.status[id] = ok ? { text: texte[antwort.status] || 'Danke.', fehler: false }
				: { text: antwort && antwort.status === 'vorbei' ? 'Diese Meldung ist schon abgelaufen.' : antwort && antwort.status === 'limit' ? STATUS.limit : STATUS.fehler, fehler: true };
			if (antwort && Array.isArray(antwort.meldungen)) uebernehmen(antwort); else melden();
			statusWeg(id);
			if (ok && (was === 'loeschen' || antwort.status === 'beendet') && state.nachEigener) setTimeout(state.nachEigener, 1200);
		}).catch(function () {
			state.status[id] = { text: STATUS.fehler, fehler: true };
			melden();
			statusWeg(id);
		});
	}

	function statusWeg(id) {
		var m = state.status[id];
		setTimeout(function () { if (state.status[id] === m) { delete state.status[id]; melden(); } }, 6000);
	}

	/* ---------- Bausteine ---------- */

	function themaText(m) { return (THEMA[m.thema] || {}).text || m.thema; }
	function themaSymbol(m) { return (THEMA[m.thema] || {}).symbol || ''; }

	/** Knoepfe unter einer Meldung: eigene loeschen, sonst stimmt noch / stimmt nicht mehr / melden. */
	function knoepfe(m, meta) {
		var box = el('div', { class: 'pd__aktionen' });
		if (meta) box.appendChild(el('span', { class: 'pd__meta', text: meta }));
		function knopf(text, cls, was, gedrueckt, label) {
			var b = el('button', { type: 'button', class: 'pd__knopf ' + cls, 'aria-pressed': gedrueckt === null ? null : (gedrueckt ? 'true' : 'false'), 'aria-label': label || null }, [text]);
			b.addEventListener('click', function (ev) { ev.preventDefault(); ev.stopPropagation(); aktion(m.id, was); });
			return b;
		}
		if (eigene(m.id)) {
			box.appendChild(el('span', { class: 'pd__eigene', text: 'Deine Meldung' }));
			var aendern = el('button', { type: 'button', class: 'pd__knopf pd__knopf--leise', 'aria-label': 'Eigene Meldung bearbeiten' }, ['Bearbeiten']);
			aendern.addEventListener('click', function (ev) { ev.preventDefault(); ev.stopPropagation(); bearbeiten(m); });
			box.appendChild(aendern);
			box.appendChild(knopf('Löschen', 'pd__knopf--leise', 'loeschen', null, 'Eigene Meldung löschen'));
		} else {
			var meine = stimme(m.id);
			box.appendChild(knopf('Stimmt noch' + (m.stimmt ? ' · ' + m.stimmt : ''), 'pd__knopf--ja', 'stimmt', meine === 'stimmt', 'Stimmt noch, ' + (m.stimmt === 1 ? 'einmal' : m.stimmt + '-mal') + ' bestätigt'));
			box.appendChild(knopf('Nicht mehr', '', 'stimmt_nicht', meine === 'stimmt_nicht', 'Stimmt nicht mehr'));
			// Fahne statt Wort: "Melden" hiesse auf dieser Seite auch "etwas schreiben"
			var fahne = knopf(icon('fahne'), 'pd__knopf--leise pd__knopf--fahne', 'unangemessen', meine === 'unangemessen', 'Als unpassend melden');
			fahne.title = 'Als unpassend melden';
			box.appendChild(fahne);
		}
		var s = state.status[m.id];
		box.appendChild(el('span', { class: 'pd__status' + (s && s.fehler ? ' pd__status--fehler' : ''), role: 'status', text: s ? s.text : '' }));
		return box;
	}

	/** " · Bahnhof" fuer Ueberschriften, leer bei Meldungen ohne Bahnhof. */
	function ortZusatz(m) { return m.bhf === 'STRECKE' ? '' : ' · ' + m.bhf_name; }
	/** " · RB61 → Hamburg Hbf" fuer Meldungen mit Zug (in der Liste, nicht in der Fahrt selbst). */
	function zugZusatz(m) { return m.zug ? ' · ' + (m.zug_text || 'Zug ' + m.zug) : ''; }

	/** " (bearbeitet)" hinter dem Text, wenn der Verfasser oder der Betreiber ihn geaendert hat. */
	function bearbeitetHinweis(m) {
		return m.bearbeitet ? el('span', { class: 'pd__bearbeitet', title: 'Bearbeitet um ' + uhr(m.bearbeitet) + ' Uhr', text: ' (bearbeitet)' }) : null;
	}

	/** Eine Meldung als Eintrag der Liste (gleiches Raster wie die anderen Meldungen). */
	function eintrag(m) {
		return el('li', { class: 'pd', 'data-pd-id': m.id }, [
			el('div', { class: 'feed__time' }, [wann(m.zeit), el('span', { text: 'bis ' + uhr(m.bis) })]),
			el('div', {}, [
				el('p', { class: 'feed__kicker feed__kicker--pendler', text: 'Pendlermeldung · ungeprüft' }),
				el('p', { class: 'feed__title' }, [
					themaSymbol(m) ? icon(themaSymbol(m), 'pd__symbol') : null,
					themaText(m) + ortZusatz(m) + zugZusatz(m)
				]),
				el('p', { class: 'pd__text' }, [m.text, bearbeitetHinweis(m)]),
				// Auf dem Handy faellt die Zeitspalte weg, die Zeit steht dann vor den Knoepfen
				knoepfe(m, wann(m.zeit))
			])
		]);
	}

	/** Reihenfolge fuer die Startseite: eigener Bahnhof, dann "Lage unterwegs", sonst juengste zuerst. */
	function sortiert(liste) {
		var heimat = state.heimat ? (state.heimat() || {}).id : '';
		function rang(m) { return m.bhf === heimat ? 0 : m.thema === 'lage' ? 1 : 2; }
		return liste.slice().sort(function (a, b) { return rang(a) - rang(b) || (a.zeit < b.zeit ? 1 : -1); });
	}

	/**
	 * Zeichnet die Meldungen in container (ein Element mit leerem Inhalt). Optionen:
	 * max (Startseite 3), bhf (nur dieser Bahnhof), alleUrl (Link "Alle ..."), immer (auch
	 * ohne Meldung zeigen, mit Knopf). Gibt die Zahl der gezeigten Meldungen zurueck und
	 * versteckt den container, wenn es nichts zu zeigen gibt.
	 */
	function liste(container, opt) {
		opt = opt || {};
		while (container.firstChild) container.removeChild(container.firstChild);
		if (!state.an || !state.geladen) { container.hidden = true; return 0; }
		var alle = state.meldungen.filter(function (m) { return !opt.bhf || m.bhf === opt.bhf || m.bhf === 'STRECKE'; });
		var zeigen = opt.max ? sortiert(alle).slice(0, opt.max) : alle;
		if (!zeigen.length && !opt.immer && !state.einladen) { container.hidden = true; return 0; }
		if (zeigen.length) {
			var ol = el('ol', { class: 'feed pd-liste' });
			zeigen.forEach(function (m) { ol.appendChild(eintrag(m)); });
			container.appendChild(ol);
		} else if (opt.immer) {
			container.appendChild(el('p', { class: 'feed__empty', text: opt.bhf ? 'Gerade keine Pendlermeldung zu diesem Bahnhof.' : 'Gerade keine Pendlermeldung.' }));
		}
		var fuss = el('div', { class: 'pd-fuss' });
		var frage = !zeigen.length && state.einladen ? 'Was siehst du vor Ort? Erzähl es den anderen.' : '';
		if (frage) fuss.appendChild(el('span', { class: 'pd-fuss__frage', text: frage }));
		var neu = el('button', { type: 'button', class: 'pd-fuss__neu' }, [icon('plus'), 'Etwas melden']);
		neu.addEventListener('click', function () { schreiben({ bhf: opt.bhf || '' }); });
		fuss.appendChild(neu);
		if (opt.alleUrl && alle.length > zeigen.length) {
			fuss.appendChild(el('a', { class: 'pd-fuss__alle', href: opt.alleUrl, text: 'Alle ' + alle.length + ' Pendlermeldungen' }));
		}
		container.appendChild(fuss);
		container.hidden = false;
		return zeigen.length;
	}

	function fuerZug(zug) {
		return zug ? state.meldungen.filter(function (m) { return String(m.zug) === String(zug); }) : [];
	}

	/** Kleines Symbol fuer die Tafelzeile, null ohne Meldung zum Zug. */
	function zeilenSymbol(zug) {
		var n = state.an ? fuerZug(zug).length : 0;
		if (!n) return null;
		return el('span', { class: 'pd-symbol', title: n === 1 ? 'Eine Pendlermeldung zu diesem Zug' : n + ' Pendlermeldungen zu diesem Zug' }, [
			icon('sprechblase'),
			el('span', { class: 'pd-symbol__text', text: n === 1 ? '1 Pendlermeldung' : n + ' Pendlermeldungen' })
		]);
	}

	/** Block fuer die aufgeklappte Fahrt: was andere zu diesem Zug gemeldet haben, null ohne Meldung. */
	function zugBlock(zug) {
		if (!state.an || !zug) return null;
		var liste = fuerZug(zug);
		if (!liste.length) return null;
		var box = el('div', { class: 'pd-zug' });
		liste.forEach(function (m) {
			box.appendChild(el('div', { class: 'pd-zug__meldung' }, [
				el('p', { class: 'pd-zug__kopf' }, [
					el('span', { 'aria-hidden': 'true', text: themaSymbol(m) + ' ' }),
					el('strong', { text: themaText(m) }),
					ortZusatz(m) + ' · ' + wann(m.zeit)
				]),
				el('p', { class: 'pd__text' }, [m.text, bearbeitetHinweis(m)]),
				knoepfe(m)
			]));
			box.lastChild.insertBefore(el('p', { class: 'feed__kicker feed__kicker--pendler', text: 'Pendlermeldung · ungeprüft' }), box.lastChild.firstChild);
		});
		return box;
	}

	/* ---------- Dialog ---------- */

	var dlg = null;

	function dialogBauen() {
		var formId = 'pd-form';
		var themen = el('div', { class: 'pd-themen', role: 'radiogroup', 'aria-labelledby': 'pd-thema-label' });
		THEMEN.forEach(function (t) {
			var input = el('input', { type: 'radio', name: 'thema', value: t.id, id: 'pd-thema-' + t.id, class: 'pd-themen__input' });
			themen.appendChild(input);
			themen.appendChild(el('label', { for: 'pd-thema-' + t.id, class: 'pd-themen__chip' }, [icon(t.symbol), t.text]));
		});
		var zugWahl = el('select', { id: 'pd-zug', name: 'zug', class: 'pd-form__zugwahl' });
		var text = el('textarea', { id: 'pd-text', name: 'text', maxlength: String(MAX_TEXT), rows: '3', required: true });
		var zaehler = el('span', { class: 'pd-form__zaehler', 'aria-live': 'polite', text: '0/' + MAX_TEXT });
		var senden = el('button', { type: 'submit', class: 'feedback-form__submit', text: 'Veröffentlichen' });
		var status = el('p', { class: 'feedback-form__status', role: 'status' });
		var form = el('form', { class: 'feedback-form pd-form', id: formId, novalidate: true }, [
			el('div', { class: 'feedback-dialog__head' }, [
				el('h2', { class: 'feedback-dialog__title', id: 'pd-titel', text: 'Pendlermeldung' }),
				el('button', { type: 'button', class: 'feedback-dialog__close', 'aria-label': 'Schließen', text: '×' })
			]),
			el('p', { class: 'feedback-dialog__intro', text: 'Was wissen andere Pendler noch nicht? Kurz und sachlich, ohne Namen.' }),
			el('div', { class: 'feedback-form__hp', 'aria-hidden': 'true' }, [el('label', { for: 'pd-website', text: 'Website' }), el('input', { type: 'text', id: 'pd-website', name: 'website', tabindex: '-1', autocomplete: 'off' })]),
			el('div', { class: 'pd-form__nur-neu' }, [
				el('p', { class: 'pd-form__label', id: 'pd-thema-label', text: 'Thema' }),
				themen,
				el('div', { class: 'pd-form__textkopf' }, [el('label', { for: 'pd-zug', class: 'pd-form__label', text: 'Zug' }), el('span', { class: 'pd-form__optional', text: 'optional' })]),
				zugWahl
			]),
			el('div', { class: 'pd-form__textkopf' }, [el('label', { for: 'pd-text', text: 'Was ist los?' }), zaehler]),
			text,
			senden,
			status,
			el('p', { class: 'feedback-form__hinweis' }, [
				'Öffentlich sichtbar, ungeprüft und ohne deinen Namen. Keine Personen, keine Kontrollen, keine Links. ',
				el('a', { href: (state.root || './') + 'nutzungsbedingungen/#pendler', text: 'Regeln' })
			])
		]);
		var dialog = el('dialog', { class: 'feedback-dialog pd-dialog', 'aria-labelledby': 'pd-titel' }, [form]);
		document.body.appendChild(dialog);

		function zu() {
			if (typeof dialog.close === 'function' && dialog.open) dialog.close();
			else dialog.removeAttribute('open');
		}
		form.querySelector('.feedback-dialog__close').addEventListener('click', zu);
		dialog.addEventListener('click', function (ev) { if (ev.target === dialog) zu(); });
		function platzhalter() {
			var t = form.querySelector('input[name="thema"]:checked');
			text.setAttribute('placeholder', t ? 'z. B. ' + THEMA[t.value].beispiel : 'Erst ein Thema wählen');
		}
		themen.addEventListener('change', platzhalter);
		function zaehlen() {
			var n = text.value.length;
			zaehler.textContent = n + '/' + MAX_TEXT;
			zaehler.classList.toggle('is-knapp', n > MAX_TEXT - 50 && n < MAX_TEXT);
			zaehler.classList.toggle('is-voll', n >= MAX_TEXT);
		}
		text.addEventListener('input', function () {
			var sauber = unsichtbarRaus(text.value);
			if (sauber !== text.value) {
				var pos = text.selectionStart - (text.value.length - sauber.length);
				text.value = sauber;
				try { text.setSelectionRange(pos, pos); } catch (e) { /* egal */ }
			}
			zaehlen();
		});
		function setStatus(t, ok) {
			status.textContent = t;
			status.className = 'feedback-form__status ' + (ok ? 'is-ok' : 'is-fehler');
		}
		// Einfuegen selbst uebernehmen: sonst schneidet maxlength laengere Texte still ab
		// (iOS sagt nichts dazu). Unsichtbare Zeichen fliegen vorher raus, damit sie nicht mitzaehlen.
		text.addEventListener('paste', function (ev) {
			var cb = ev.clipboardData || window.clipboardData;
			var roh = cb && cb.getData ? cb.getData('text') : '';
			if (!roh || typeof text.setRangeText !== 'function') return;
			var rein = unsichtbarRaus(roh).replace(/\s+/g, ' ');
			var von = text.selectionStart, bis = text.selectionEnd;
			var platz = Math.max(0, MAX_TEXT - (text.value.length - (bis - von)));
			var gekuerzt = rein.length > platz;
			if (gekuerzt) rein = rein.slice(0, platz);
			ev.preventDefault();
			text.setRangeText(rein, von, bis, 'end');
			zaehlen();
			if (gekuerzt) setStatus('Der eingefügte Text war zu lang und ist nach ' + MAX_TEXT + ' Zeichen abgeschnitten. Bitte prüf das Ende.', false);
			else if (status.classList.contains('is-fehler')) setStatus('', true);
		});
		form.addEventListener('submit', function (ev) {
			ev.preventDefault();
			if (dlg && dlg.bearbeite) { speichern(dlg.bearbeite); return; }
			var thema = form.querySelector('input[name="thema"]:checked');
			if (!thema) { setStatus('Bitte wähle ein Thema.', false); themen.querySelector('input').focus(); return; }
			if (text.value.trim().length < 10) { setStatus(GRUENDE.zu_kurz, false); text.focus(); return; }
			var g = geheimnis();
			var felder = {
				aktion: 'schreiben', thema: thema.value, bhf: 'STRECKE', text: text.value.trim(), geheim: g,
				website: form.querySelector('[name="website"]').value,
				zug: zugWahl.value || null
			};
			senden.disabled = true;
			senden.textContent = 'Wird geprüft …';
			post(felder).then(function (antwort) {
				antwort = antwort || {};
				if (antwort.ok) {
					var s = speicherLesen();
					if (antwort.id) s.eigene[antwort.id] = { g: g, t: Date.now() };
					speicherSchreiben(s);
					track('Pendlermeldung', { thema: THEMA[thema.value].text, status: antwort.status });
					setStatus(antwort.status === 'wartet' ? 'Danke! Wird noch geprüft und erscheint dann.' : 'Danke, ist online.', true);
					text.value = '';
					zaehlen();
					if (Array.isArray(antwort.meldungen)) uebernehmen(antwort);
					setTimeout(zu, 1600);
					if (state.nachEigener) setTimeout(state.nachEigener, 1700);
				} else if (antwort.status === 'abgelehnt') {
					setStatus(GRUENDE[antwort.grund] || GRUENDE.sonst, false);
				} else {
					setStatus(STATUS[antwort.status] || STATUS.fehler, false);
				}
			}).catch(function () { setStatus(STATUS.fehler, false); })
				.then(function () { senden.disabled = false; senden.textContent = 'Veröffentlichen'; });
		});
		/** Bearbeiten: neuen Text der eigenen Meldung schicken. */
		function speichern(m) {
			var e = eigene(m.id);
			if (!e) { setStatus(STATUS.zu_spaet, false); return; }
			if (text.value.trim().length < 10) { setStatus(GRUENDE.zu_kurz, false); text.focus(); return; }
			senden.disabled = true;
			senden.textContent = 'Wird geprüft …';
			post({ aktion: 'bearbeiten', id: m.id, geheim: e.g, text: text.value.trim() }).then(function (antwort) {
				antwort = antwort || {};
				if (antwort.ok) {
					track('Pendlermeldung bearbeitet');
					setStatus(antwort.status === 'wartet' ? 'Gespeichert. Wird noch geprüft und erscheint dann.' : antwort.status === 'unveraendert' ? 'Nichts geändert.' : 'Gespeichert.', true);
					if (Array.isArray(antwort.meldungen)) uebernehmen(antwort);
					setTimeout(zu, 1400);
					if (state.nachEigener && antwort.status !== 'unveraendert') setTimeout(state.nachEigener, 1500);
				} else if (antwort.status === 'abgelehnt') {
					setStatus(GRUENDE[antwort.grund] || GRUENDE.sonst, false);
				} else {
					setStatus(STATUS[antwort.status] || STATUS.fehler, false);
				}
			}).catch(function () { setStatus(STATUS.fehler, false); })
				.then(function () { senden.disabled = false; senden.textContent = 'Speichern'; });
		}
		return { dialog: dialog, form: form, text: text, zugWahl: zugWahl, status: status, platzhalter: platzhalter, zaehlen: zaehlen, senden: senden, titel: form.querySelector('#pd-titel'), bearbeite: null };
	}

	/* ---------- Zugauswahl im Dialog ---------- */

	var RICHTUNG = { hamburg: 'Richtung Hamburg', nord: 'Richtung Norden' };

	/** "RB61 → Hamburg Hbf · in Elmshorn (+4)" fuer die Auswahlliste. */
	function zugBeschriftung(z) {
		var l = z.lage || {};
		var wo = '';
		if (z.status === 'wartet' && l.bei) wo = 'ab ' + l.bei.name + (l.bei.ab ? ' ' + uhr(l.bei.ab) : '');
		else if (z.status === 'halt' && l.bei) wo = 'in ' + l.bei.name;
		else if (l.von && l.nach) wo = 'zw. ' + l.von.name + ' und ' + l.nach.name;
		return (z.linie || 'Zug') + ' → ' + (z.nach || '?') + (wo ? ' · ' + wo : '') + (z.verspaetung >= 3 ? ' (+' + z.verspaetung + ')' : '');
	}

	/** Fuellt die Auswahl mit den Zuegen von api/karte; gewaehlt bleibt, was vorher gewaehlt war. */
	function zugWahlFuellen(sel, zuege, gewaehlt) {
		while (sel.firstChild) sel.removeChild(sel.firstChild);
		sel.appendChild(el('option', { value: '', text: 'Kein bestimmter Zug' }));
		var gruppen = {};
		zuege.filter(function (z) { return z && z.zug && z.status !== 'ziel'; })
			.sort(function (a, b) { return String(a.ende || '').localeCompare(String(b.ende || '')); })
			.forEach(function (z) {
				var r = RICHTUNG[z.richtung] ? z.richtung : 'nord';
				if (!gruppen[r]) gruppen[r] = el('optgroup', { label: RICHTUNG[r] });
				gruppen[r].appendChild(el('option', { value: String(z.zug), text: zugBeschriftung(z) }));
			});
		['hamburg', 'nord'].forEach(function (r) { if (gruppen[r]) sel.appendChild(gruppen[r]); });
		if (gewaehlt && !sel.querySelector('option[value="' + String(gewaehlt).replace(/\D/g, '') + '"]')) {
			sel.appendChild(el('option', { value: String(gewaehlt), text: 'Zug ' + gewaehlt }));
		}
		sel.value = gewaehlt ? String(gewaehlt) : '';
		sel.disabled = false;
	}

	function zugeLaden(sel, gewaehlt) {
		while (sel.firstChild) sel.removeChild(sel.firstChild);
		sel.appendChild(el('option', { value: '', text: 'Züge werden geladen …' }));
		if (!window.fetch) { zugWahlFuellen(sel, [], gewaehlt); return; }
		var url = (state.root || './') + 'api/karte';
		var ctrl = window.AbortController ? new AbortController() : null;
		var timer = setTimeout(function () { if (ctrl) ctrl.abort(); }, 15000);
		fetch(url, { cache: 'no-store', headers: { 'Accept': 'application/json' }, signal: ctrl ? ctrl.signal : undefined })
			.then(function (r) { return r.ok ? r.json() : null; })
			.catch(function () { return null; })
			.then(function (d) {
				clearTimeout(timer);
				// Hat jemand in der Zwischenzeit schon gewaehlt, nichts umwerfen
				var jetzt = sel.value || gewaehlt;
				zugWahlFuellen(sel, d && Array.isArray(d.zuege) ? d.zuege : [], jetzt);
			});
	}

	/** Oeffnet den Dialog. vorgabe: { thema, bhf, zug } */
	function schreiben(vorgabe) {
		if (!state.url) return;
		vorgabe = vorgabe || {};
		if (!dlg) dlg = dialogBauen();
		modus(null);
		zugeLaden(dlg.zugWahl, vorgabe.zug || '');
		Array.prototype.forEach.call(dlg.form.querySelectorAll('input[name="thema"]'), function (r) { r.checked = r.value === vorgabe.thema; });
		dlg.platzhalter();
		dlg.status.textContent = '';
		dlg.status.className = 'feedback-form__status';
		if (typeof dlg.dialog.showModal === 'function') dlg.dialog.showModal();
		else dlg.dialog.setAttribute('open', '');
		(vorgabe.thema ? dlg.text : dlg.form.querySelector('input[name="thema"]')).focus();
	}

	/** Dialog zwischen Neu (m = null) und Bearbeiten einer eigenen Meldung umschalten. */
	function modus(m) {
		var war = dlg.bearbeite;
		dlg.bearbeite = m;
		dlg.form.classList.toggle('is-bearbeiten', !!m);
		dlg.titel.textContent = m ? 'Pendlermeldung bearbeiten' : 'Pendlermeldung';
		dlg.senden.textContent = m ? 'Speichern' : 'Veröffentlichen';
		if (m) dlg.text.value = m.text;
		else if (war) dlg.text.value = ''; // angefangener neuer Text bleibt, ein bearbeiteter nicht
		dlg.zaehlen();
	}

	/** Oeffnet den Dialog mit dem Text einer eigenen Meldung. */
	function bearbeiten(m) {
		if (!state.url || !eigene(m.id)) return;
		if (!dlg) dlg = dialogBauen();
		modus(m);
		dlg.status.textContent = '';
		dlg.status.className = 'feedback-form__status';
		if (typeof dlg.dialog.showModal === 'function') dlg.dialog.showModal();
		else dlg.dialog.setAttribute('open', '');
		dlg.text.focus();
		try { dlg.text.setSelectionRange(dlg.text.value.length, dlg.text.value.length); } catch (e) { /* egal */ }
	}

	function start(root, opt) {
		if (state.url) return;
		opt = opt || {};
		state.root = root || './';
		try { state.url = new URL(state.root + 'api/pendler', document.baseURI).href; } catch (e) { state.url = state.root + 'api/pendler'; }
		state.heimat = opt.heimat || null;
		state.an = true;
		laden();
		setInterval(function () { if (!document.hidden) laden(); }, REFRESH_MS);
		// Relative Zeiten ("vor 4 Min.") und abgelaufene Meldungen auch ohne neuen Abruf nachziehen
		setInterval(function () {
			var jetzt = Date.now();
			state.meldungen = state.meldungen.filter(function (m) { return Date.parse(m.bis) > jetzt; });
			if (!document.hidden) melden();
		}, 30000);
		function aufwachen() { if (!document.hidden && Date.now() - state.zuletzt > 5000) laden(); }
		document.addEventListener('visibilitychange', aufwachen);
		window.addEventListener('pageshow', aufwachen);
		window.addEventListener('online', aufwachen);
	}

	window.nbPendler = {
		start: start,
		laden: laden,
		liste: liste,
		zugBlock: zugBlock,
		zeilenSymbol: zeilenSymbol,
		schreiben: schreiben,
		einladen: function (an) { an = !!an; if (state.einladen !== an) { state.einladen = an; melden(); } },
		aktiv: function () { return state.an && state.geladen; },
		beiAenderung: function (fn) { hoerer.push(fn); }
	};

	// "Melden" in der Kopfleiste: Dialog direkt oeffnen, wo pendler.js laeuft
	document.addEventListener('click', function (ev) {
		var a = ev.target && ev.target.closest ? ev.target.closest('.pd-kopf-melden') : null;
		if (!a || !state.url || ev.metaKey || ev.ctrlKey || ev.shiftKey) return;
		ev.preventDefault();
		schreiben({});
	});

	/**
	 * Chronik unter /aktuell/ (inc/chronik.php): Der Server zeichnet die Meldungen, hier
	 * kommen nur die Knoepfe an die aktiven Pendlermeldungen ([data-pd-knoepfe]). Ist eine
	 * Meldung nicht mehr in der Liste (abgelaufen, beendet), bleibt ihr Platz leer. Nach
	 * einer eigenen neuen, geaenderten oder geloeschten Meldung laedt die Seite neu.
	 */
	function chronikKnoepfe() {
		var plaetze = document.querySelectorAll('[data-pd-knoepfe]');
		Array.prototype.forEach.call(plaetze, function (platz) {
			var id = platz.getAttribute('data-pd-knoepfe');
			var m = null;
			state.meldungen.forEach(function (x) { if (x.id === id) m = x; });
			var neu = m ? knoepfe(m) : el('div', { class: 'pd__aktionen' });
			neu.setAttribute('data-pd-knoepfe', id);
			platz.parentNode.replaceChild(neu, platz);
		});
	}

	document.addEventListener('DOMContentLoaded', function () {
		var box = document.querySelector('[data-chronik]');
		if (!box) return;
		var heimat = '';
		try { heimat = localStorage.getItem('nordbahn.heimat') || ''; } catch (e) { /* egal */ }
		state.nachEigener = function () { location.reload(); };
		start(box.getAttribute('data-root') || './', { heimat: function () { return { id: heimat }; } });
		window.nbPendler.beiAenderung(chronikKnoepfe);
		// Von "Melden" in der Kopfleiste einer anderen Seite: Dialog gleich oeffnen
		if (/[?&]melden=1/.test(location.search)) {
			try { history.replaceState(null, '', location.pathname + location.hash); } catch (e) { /* egal */ }
			schreiben({});
		}
	});
})();
