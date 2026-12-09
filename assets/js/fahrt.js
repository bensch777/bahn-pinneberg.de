/*
 * Meine Fahrt: "Ich bin in diesem Zug". Wer einen Zug markiert, sieht ihn oben auf der
 * Startseite mit Ankunft am Ziel, Fortschritt, naechstem Halt und den restlichen Halten,
 * auch nachdem der Zug aus der Abfahrtstafel verschwunden ist.
 *
 * Die Live-Daten kommen aus api/karte (dort stehen alle RB-Zuege mit ihren Halten, Plan-
 * und Ist-Zeiten; derselbe Stand wie die Live-Karte, also keine zusaetzlichen Abfragen bei
 * der Nordbahn). Die Markierung liegt nur im Browser (localStorage nordbahn.fahrt) und
 * endet nach der Ankunft am Ziel oder am Ende des Tages. Zum Server geht sie nur, wenn
 * jemand "Bescheid geben" einschaltet (Push, api/subscribe mit action "fahrt").
 *
 * Eingebunden auf der Startseite (Karte oben, Knopf in der aufgeklappten Fahrt, Zeile fuer
 * gerade abgefahrene Zuege) und auf der Live-Karte (Knopf im aufgeklappten Zug).
 * Alle Texte aus den Daten landen per textContent im DOM.
 */
(function () {
	'use strict';

	var TZ = 'Europe/Berlin';
	var KEY = 'nordbahn.fahrt';
	var NACHLAUF_MS = 5 * 60 * 1000;      // so lange bleibt die Karte nach der Ankunft am Ziel
	var OHNE_DATEN_MS = 45 * 60 * 1000;   // ohne Live-Daten endet die Fahrt so lange nach der geplanten Ankunft
	var ABGEFAHREN_MS = 10 * 60 * 1000;   // so lange steht ein abgefahrener Zug noch oben in der Tafel
	var LADEN_MS = 60 * 1000;

	var state = { root: './', karte: null, laedt: null, geholt: 0, offen: false, push: null, tafeln: [], aenderung: [] };

	/* ---------- Helfer ---------- */

	function el(tag, attrs, children) {
		var node = document.createElement(tag);
		Object.keys(attrs || {}).forEach(function (k) {
			if (k === 'class') node.className = attrs[k];
			else if (k === 'text') node.textContent = attrs[k];
			else node.setAttribute(k, attrs[k]);
		});
		(children || []).forEach(function (c) {
			if (c === null || c === undefined) return;
			node.appendChild(typeof c === 'string' ? document.createTextNode(c) : c);
		});
		return node;
	}

	function clear(node) { while (node.firstChild) node.removeChild(node.firstChild); }

	function ms(iso) { var t = Date.parse(iso || ''); return isNaN(t) ? NaN : t; }

	function uhr(iso) {
		var t = ms(iso);
		if (isNaN(t)) return '';
		return new Date(t).toLocaleTimeString('de-DE', { timeZone: TZ, hour: '2-digit', minute: '2-digit' });
	}

	function tagKey(t) {
		return new Date(t).toLocaleDateString('sv-SE', { timeZone: TZ });
	}

	function linieTag(linie) {
		var name = String(linie || '');
		return el('span', { class: 'linie linie--' + name.toLowerCase().replace(/[^a-z0-9]/g, ''), text: name });
	}

	/** "Hamburg Hbf" bleibt, "Hamburg-Altona" auch: auf der Karte zaehlt der volle Name. Kurz nur fuer die Fortschrittslinie. */
	function kurz(name) {
		return String(name || '').replace(/^Hamburg[- ](Hbf|Dammtor|Altona)$/, '$1');
	}

	/* ---------- Speicher ---------- */

	function lesen() {
		try {
			var f = JSON.parse(localStorage.getItem(KEY) || 'null');
			if (f && /^\d{1,6}$/.test(String(f.zug)) && f.tag === tagKey(Date.now()) && f.ziel && f.ziel.id) return f;
			if (f) localStorage.removeItem(KEY);
		} catch (e) { /* privater Modus */ }
		return null;
	}

	function schreiben(f) {
		try {
			if (f) localStorage.setItem(KEY, JSON.stringify(f));
			else localStorage.removeItem(KEY);
		} catch (e) { /* gilt dann bis zum Neuladen nicht */ }
	}

	/**
	 * Fahrt setzen. info: zug, linie, von {id, name}, ziel {id, name}, start und ende (Namen
	 * fuer den Kopf), ab und an (Planzeiten ISO, fuer die Anzeige ohne Live-Daten).
	 */
	function setzen(info) {
		var alt = lesen();
		var f = {
			zug: String(info.zug), tag: tagKey(Date.now()), linie: info.linie || '',
			von: info.von || null, ziel: info.ziel, start: info.start || '', ende: info.ende || '',
			ab: info.ab || '', an: info.an || '', push: false
		};
		schreiben(f);
		// Bescheid geben war fuer den alten Zug an: der Server soll den neuen beobachten
		if (alt && alt.push) pushMelden(f, true);
		state.offen = false;
		geaendert();
		holen(true);
	}

	function beenden() {
		var f = lesen();
		schreiben(null);
		if (f && f.push) pushMelden(null, false);
		geaendert();
	}

	function geaendert() {
		render();
		state.tafeln.forEach(function (t) { tafelRender(t); });
		state.aenderung.forEach(function (fn) { try { fn(); } catch (e) { /* egal */ } });
	}

	/* ---------- Live-Daten ---------- */

	function holen(sofort) {
		if (!window.fetch || document.hidden) return Promise.resolve();
		if (state.laedt) return state.laedt;
		if (!sofort && Date.now() - state.geholt < LADEN_MS - 2000) return Promise.resolve();
		var ctrl = window.AbortController ? new AbortController() : null;
		var timer = setTimeout(function () { if (ctrl) ctrl.abort(); }, 15000);
		state.laedt = fetch(state.root + 'api/karte', { cache: 'no-cache', headers: { Accept: 'application/json' }, signal: ctrl ? ctrl.signal : undefined })
			.then(function (res) { if (!res.ok) throw new Error(res.status); return res.json(); })
			.then(function (data) { if (data && Array.isArray(data.zuege)) { state.karte = data; state.geholt = Date.now(); } })
			.catch(function () { /* alter Stand bleibt */ })
			.then(function () {
				clearTimeout(timer);
				state.laedt = null;
				render();
				state.tafeln.forEach(function (t) { tafelRender(t); });
			});
		return state.laedt;
	}

	function zugLive(nr) {
		var z = state.karte && state.karte.zuege;
		if (!z) return null;
		for (var i = 0; i < z.length; i++) if (String(z[i].zug) === String(nr)) return z[i];
		return null;
	}

	function abMs(h) { var t = ms(h.ab_ist || h.ab || h.an_ist || h.an); return t; }
	function anMs(h) { var t = ms(h.an_ist || h.an || h.ab_ist || h.ab); return t; }
	function bedient(h) { return h.bedient !== false && !h.ausfall; }

	/** Index eines Halts nach ID, ab Index from. */
	function halteIndex(halte, id, from) {
		for (var i = from || 0; i < halte.length; i++) if (halte[i].id === id) return i;
		return -1;
	}

	/**
	 * Was die Karte zeigt, aus Fahrt und Live-Zug: Einstieg, Ziel (faellt der Halt aus, der
	 * letzte bediente Halt), Ankunft geplant und erwartet, Verspaetung, Fortschritt, Lage.
	 */
	function rechnen(f, z, now) {
		var h = z.halte || [];
		var iv = f.von ? halteIndex(h, f.von.id, 0) : -1;
		if (iv < 0) iv = 0;
		var iz = halteIndex(h, f.ziel.id, iv + 1);
		var zielWeg = iz >= 0 && !bedient(h[iz]);
		var zielFehlt = iz < 0;
		if (iz < 0 || zielWeg) {
			// Ziel heute nicht erreichbar: bis zum letzten bedienten Halt
			for (var j = h.length - 1; j > iv; j--) { if (bedient(h[j])) { iz = j; break; } }
		}
		if (iz < 0) return null;
		var ziel = h[iz];
		var plan = ms(ziel.an || ziel.ab), ist = ms(ziel.an_ist || ziel.ab_ist || ziel.an || ziel.ab);
		var start = abMs(h[iv]);
		var anteil = isNaN(start) || isNaN(ist) || ist <= start ? 0 : Math.max(0, Math.min(1, (now - start) / (ist - start)));
		var verspaetung = isNaN(plan) || isNaN(ist) ? 0 : Math.round((ist - plan) / 60000);
		return {
			h: h, iv: iv, iz: iz, ziel: ziel, plan: plan, ist: ist, start: start, anteil: anteil,
			verspaetung: verspaetung, zielWeg: zielWeg || zielFehlt, angekommen: !isNaN(ist) && now >= ist
		};
	}

	/**
	 * Lage in einem Satz, wie in der Liste der Live-Karte. Gerechnet jetzt im Browser aus den
	 * Ist-Zeiten der Halte, nicht aus der Lage des Servers: die stammt vom Zeitpunkt des
	 * Abrufs und zeigt sonst z. B. um 08:19 noch "Naechster Halt Tornesch 08:18".
	 */
	function lageText(z, r, now) {
		if (r.angekommen) return 'Angekommen in ' + r.ziel.name;
		var h = r.h, vorher = null;
		for (var i = 0; i < h.length; i++) {
			if (!bedient(h[i])) continue;
			var an = anMs(h[i]), ab = abMs(h[i]);
			if (isNaN(an) && isNaN(ab)) continue;
			if (now < (isNaN(an) ? ab : an)) {
				if (!vorher) return 'Steht in ' + h[i].name + ', Abfahrt ' + uhr(h[i].ab_ist || h[i].ab) + (h[i].gleis ? ', Gleis ' + h[i].gleis : '');
				return 'Nächster Halt ' + h[i].name + ' ' + uhr(h[i].an_ist || h[i].an || h[i].ab_ist || h[i].ab);
			}
			if (!isNaN(ab) && now < ab) return 'Hält in ' + h[i].name + ', weiter ' + uhr(h[i].ab_ist || h[i].ab);
			vorher = h[i];
		}
		return '';
	}

	/* ---------- Karte "Meine Fahrt" ---------- */

	function minutenText(t, now) {
		var m = Math.round((t - now) / 60000);
		if (m <= 0) return 'jetzt';
		if (m < 60) return 'in ' + m + ' Min';
		var hh = Math.floor(m / 60);
		return 'in ' + hh + ' Std ' + (m % 60) + ' Min';
	}

	function zeitTeile(plan, ist, spaet) {
		if (spaet) return [el('s', { class: 'zk__plan', text: uhr(new Date(plan).toISOString()) }), ' ', el('span', { class: 'zk__ist', text: uhr(new Date(ist).toISOString()) })];
		return [uhr(new Date(isNaN(ist) ? plan : ist).toISOString())];
	}

	function hinweisBox(text) {
		var ul = el('ul', { class: 'zk-hinweis__liste' });
		String(text).split(/\.\s+/).forEach(function (t) {
			t = t.replace(/\.$/, '').trim();
			if (t) ul.appendChild(el('li', { text: t }));
		});
		var n = ul.childNodes.length;
		return el('div', { class: 'zk-hinweis' }, [el('div', { class: 'zk-hinweis__text' }, [el('strong', { class: 'zk-hinweis__titel', text: n > 1 ? 'Hinweise' : 'Hinweis' }), ul])]);
	}

	/**
	 * Halte vom Einstieg bis zum Ausstieg; wer weiterfahren will, blendet die Halte danach
	 * ein (state.weiter) und tippt einen davon an, der wird zum neuen Ziel.
	 */
	function halteListe(f, z, r, now) {
		var ol = el('ol', { class: 'lauf__halte fahrt__halte' });
		var jetzt = z.lage && (z.lage.nach || z.lage.bei);
		r.h.forEach(function (h, i) {
			if (i < r.iv || (i > r.iz && !state.weiter)) return;
			var weg = !bedient(h);
			var t = i === r.iv ? abMs(h) : anMs(h);
			var vorbei = !weg && !isNaN(t) && t < now && !(jetzt && jetzt.id === h.id);
			var plan = i === r.iv ? (h.ab || h.an) : (h.an || h.ab);
			var ist = i === r.iv ? (h.ab_ist || h.an_ist) : (h.an_ist || h.ab_ist);
			var spaet = !weg && ist && plan && uhr(ist) !== uhr(plan) && Math.round((ms(ist) - ms(plan)) / 60000) >= 3;
			var cls = 'lauf__halt' + (i === r.iv ? ' lauf__halt--start' : '') + (weg ? ' lauf__halt--ausfall' : '')
				+ (i === r.iz ? ' lauf__halt--heimat fahrt__halt--ziel' : '') + (vorbei ? ' lauf__halt--vorbei' : '')
				+ (jetzt && jetzt.id === h.id && !r.angekommen ? ' lauf__halt--jetzt' : '');
			var zeit = spaet
				? el('span', { class: 'lauf__zeit' }, [el('span', { class: 'lauf__ist', text: uhr(ist) }), el('small', {}, [el('s', { text: uhr(plan) })])])
				: el('span', { class: 'lauf__zeit', text: uhr(plan) || '–' });
			if (weg) zeit.appendChild(el('small', { text: 'entfällt' }));
			var name;
			if (i > r.iv && !weg && !vorbei && i !== r.iz) {
				name = el('button', { type: 'button', class: 'lauf__name fahrt__halt-knopf', 'data-ziel': h.id, 'aria-label': 'In ' + h.name + ' aussteigen', text: h.name });
			} else {
				name = el('span', { class: 'lauf__name' }, [h.name, i === r.iz ? el('span', { class: 'fahrt__ausstieg', text: 'Ausstieg' }) : null]);
			}
			ol.appendChild(el('li', { class: cls }, [
				zeit,
				el('span', { class: 'lauf__punkt', 'aria-hidden': 'true' }),
				name,
				el('span', { class: 'lauf__gleis', text: h.gleis && !weg ? 'Gl. ' + h.gleis : '' })
			]));
		});
		return ol;
	}

	function render() {
		var box = document.getElementById('fahrt');
		if (!box) return;
		var f = lesen();
		var now = Date.now();
		if (!f) { box.hidden = true; clear(box); document.documentElement.classList.remove('hat-fahrt'); return; }
		var z = zugLive(f.zug);
		var r = z ? rechnen(f, z, now) : null;
		// Fahrt vorbei: kurz nach der Ankunft am Ziel, ohne Live-Daten spaeter nach der geplanten Ankunft
		var ende = r && !isNaN(r.ist) ? r.ist + NACHLAUF_MS : ms(f.an) + OHNE_DATEN_MS;
		if (!isNaN(ende) && now > ende && (r || state.karte)) { schreiben(null); if (f.push) pushMelden(null, false); box.hidden = true; clear(box); return; }

		document.documentElement.classList.add('hat-fahrt');
		box.hidden = false;
		clear(box);
		var raus = el('button', { type: 'button', class: 'fahrt__raus', text: 'Ausgestiegen' });
		raus.addEventListener('click', beenden);
		box.appendChild(el('div', { class: 'fahrt__kopf' }, [el('h2', { class: 'fahrt__titel', id: 'fahrt-h', text: 'Meine Fahrt' }), raus]));

		// Aufbau wie eine Zugkarte der Tafel: Kopf, Abfahrt links, Ankunft rechts, Lage darunter
		var karte = el('div', { class: 'fahrt__karte' });
		var kopf = el('div', { class: 'zk__kopf' }, [linieTag(f.linie), el('span', { class: 'zk__route fahrt__route' }, [
			el('span', { text: (z && z.von) || f.start }), el('span', { class: 'dep__pfeil', 'aria-hidden': 'true', text: '→' }), el('span', { class: 'dep__ziel', text: (z && z.nach) || f.ende })
		])]);
		if (r && r.verspaetung >= 3 && !r.angekommen) kopf.appendChild(el('span', { class: 'zk__pille zk__pille--rot', text: '+' + r.verspaetung + ' Min' }));
		else if (r && r.angekommen) kopf.appendChild(el('span', { class: 'zk__pille', text: 'angekommen' }));
		else if (r) kopf.appendChild(el('span', { class: 'zk__pille zk__pille--bald', text: r.ist - now < 60000 ? 'gleich da' : 'noch ' + minutenText(r.ist, now).replace(/^in /, '') }));
		karte.appendChild(kopf);

		var plan = r ? r.plan : ms(f.an);
		var ist = r ? r.ist : NaN;
		var spaet = r && r.verspaetung >= 3;
		var zielName = r ? r.ziel.name : f.ziel.name;
		var einstieg = r ? r.h[r.iv] : null;
		var abPlan = einstieg ? ms(einstieg.ab || einstieg.an) : ms(f.ab);
		var abIst = einstieg ? ms(einstieg.ab_ist || einstieg.an_ist) : NaN;
		var abSpaet = !isNaN(abIst) && !isNaN(abPlan) && Math.round((abIst - abPlan) / 60000) >= 3;
		var strecke = el('div', { class: 'zk__strecke zk__strecke--live', 'aria-hidden': 'true' }, [
			el('span', { class: 'zk__punkt' }), el('span', { class: 'zk__strich' }), el('span', { class: 'zk__punkt zk__punkt--ziel' }),
			r && r.anteil > 0 && !r.angekommen ? el('span', { class: 'zk__zug' }, [el('img', { class: 'zk__zug-bild', src: state.root + 'assets/img/zug.png', alt: '', width: '20', height: '20' })]) : null
		]);
		// CSP: kein style-Attribut, die Variable ueber CSSOM
		strecke.style.setProperty('--anteil', String(r ? (r.angekommen ? 1 : r.anteil) : 0));
		var gleis = r && r.ziel.gleis ? ' · Gl. ' + r.ziel.gleis : '';
		karte.appendChild(el('div', { class: 'zk__fahrt' }, [
			el('div', { class: 'zk__zeit' }, isNaN(abPlan) ? ['–'] : zeitTeile(abPlan, abIst, abSpaet)),
			strecke,
			el('div', { class: 'zk__zeit zk__an' }, isNaN(plan) ? ['–'] : zeitTeile(plan, ist, spaet)),
			el('div', { class: 'zk__info zk__info--ab', text: 'ab ' + kurz(einstieg ? einstieg.name : (f.von ? f.von.name : '')) }),
			el('div', { class: 'zk__info zk__an', text: 'an ' + kurz(zielName) + gleis })
		]));

		if (r) {
			var lage = lageText(z, r, now);
			if (lage) karte.appendChild(el('p', { class: 'zk__lage zk__lage--live', text: lage }));
			var hinweis = String(z.hinweis || '');
			if (r.zielWeg) hinweis = 'Hält heute nicht in ' + f.ziel.name + (hinweis ? '. ' + hinweis : '');
			if (hinweis) karte.appendChild(hinweisBox(hinweis));
			if (state.offen) {
				karte.appendChild(halteListe(f, z, r, now));
				var danach = false;
				for (var k = r.iz + 1; k < r.h.length; k++) { if (bedient(r.h[k])) { danach = true; break; } }
				if (state.weiter) {
					karte.appendChild(el('p', { class: 'fahrt__notiz', text: 'Halt antippen, um dort auszusteigen.' }));
				} else if (danach) {
					var weiter = el('button', { type: 'button', class: 'fahrt__weiter', text: 'Woanders aussteigen?' });
					weiter.addEventListener('click', function () { state.weiter = true; render(); });
					karte.appendChild(weiter);
				}
			}
		} else {
			karte.appendChild(el('p', { class: 'zk__lage', text: state.karte ? 'Gerade keine Live-Daten zu diesem Zug.' : 'Live-Daten werden geladen …' }));
		}

		// Aktionen als schmale Textknoepfe, damit die Karte nicht hoeher wird als eine Zugkarte
		var aktionen = el('div', { class: 'fahrt__aktionen' });
		if (r) {
			var auf = el('button', { type: 'button', class: 'fahrt__knopf fahrt__knopf--halte', 'aria-expanded': state.offen ? 'true' : 'false', text: state.offen ? 'Halte ausblenden' : 'Halte' });
			auf.addEventListener('click', function () { state.offen = !state.offen; state.weiter = false; render(); });
			aktionen.appendChild(auf);
		}
		if (state.push && state.push.moeglich()) {
			var glocke = el('button', { type: 'button', class: 'fahrt__knopf fahrt__knopf--push', 'aria-pressed': f.push ? 'true' : 'false', text: f.push ? 'Bescheid an' : 'Bescheid geben' });
			glocke.addEventListener('click', function () { pushUmschalten(glocke); });
			aktionen.appendChild(glocke);
		}
		if (aktionen.firstChild) karte.appendChild(aktionen);
		var fehler = el('p', { class: 'fahrt__fehler', id: 'fahrt-fehler', hidden: 'hidden' });
		karte.appendChild(fehler);
		box.appendChild(karte);
	}

	function zielWechseln(id, name) {
		var f = lesen();
		if (!f) return;
		f.ziel = { id: id, name: name };
		schreiben(f);
		if (f.push) pushMelden(f, true);
		state.weiter = false;
		render();
	}

	/* ---------- Bescheid geben (Push) ---------- */

	function pushDaten(f) {
		return f ? { zug: f.zug, tag: f.tag, ziel: f.ziel.id, von: f.von ? f.von.id : '' } : null;
	}

	function pushMelden(f, an) {
		if (!state.push) return Promise.resolve();
		return state.push.fahrt(an ? pushDaten(f) : null).catch(function () { /* beim naechsten Umschalten */ });
	}

	function pushUmschalten(knopf) {
		var f = lesen();
		if (!f || !state.push) return;
		var an = !f.push;
		knopf.disabled = true;
		state.push.fahrt(an ? pushDaten(f) : null).then(function () {
			var g = lesen();
			if (g) { g.push = an; schreiben(g); }
			render();
		}, function (e) {
			knopf.disabled = false;
			var p = document.getElementById('fahrt-fehler');
			if (p) {
				p.hidden = false;
				p.textContent = e && e.message === 'verweigert'
					? 'Benachrichtigungen sind im Browser blockiert. Du kannst sie in den Einstellungen des Browsers erlauben.'
					: 'Hat gerade nicht geklappt. Versuch es gleich noch einmal.';
			}
		});
	}

	/* ---------- Knopf "Ich bin in diesem Zug" ---------- */

	function knopf(info) {
		var f = lesen();
		var drin = !!f && String(f.zug) === String(info.zug);
		var b = el('button', { type: 'button', class: 'fahrt-drin' + (drin ? ' fahrt-drin--an' : ''), 'aria-pressed': drin ? 'true' : 'false', text: drin ? 'Das ist meine Fahrt' : 'Ich bin in diesem Zug' });
		b.addEventListener('click', function (e) {
			e.stopPropagation();
			if (drin) { beenden(); return; }
			setzen(info);
			if (info.weiter) { window.location.href = info.weiter; return; }
			var box = document.getElementById('fahrt');
			if (box && box.scrollIntoView) box.scrollIntoView({ behavior: 'smooth', block: 'start' });
		});
		return b;
	}

	/* ---------- Gerade abgefahren: "Bin drin" oben in der Tafel ---------- */

	/**
	 * Zuege, die in den letzten Minuten am Startbahnhof abgefahren sind und das Ziel noch
	 * vor sich haben. ctx: von und ziel als Listen von Bahnhofs-IDs (Hamburg: alle drei).
	 */
	function abgefahrene(ctx, now) {
		var z = state.karte && state.karte.zuege;
		if (!z) return [];
		var f = lesen();
		var out = [];
		z.forEach(function (zug) {
			if (f && String(f.zug) === String(zug.zug)) return;
			// Steht der Zug noch in der Tafel (Stand von vor der Abfahrt), geht es dort ueber den Knopf
			if (ctx.zuege && ctx.zuege.indexOf(String(zug.zug)) >= 0) return;
			var h = zug.halte || [];
			var iv = -1;
			for (var i = 0; i < h.length; i++) { if (ctx.von.indexOf(h[i].id) >= 0 && bedient(h[i])) { iv = i; break; } }
			if (iv < 0) return;
			var ab = abMs(h[iv]);
			if (isNaN(ab) || ab > now || now - ab > ABGEFAHREN_MS) return;
			var iz = -1;
			for (var j = h.length - 1; j > iv; j--) { if (ctx.ziel.indexOf(h[j].id) >= 0 && bedient(h[j])) { iz = j; break; } }
			if (iz < 0 || anMs(h[iz]) < now) return;
			out.push({ z: zug, iv: iv, iz: iz, ab: ab });
		});
		out.sort(function (a, b) { return b.ab - a.ab; });
		return out.slice(0, 2);
	}

	function infoAusLive(zug, iv, iz) {
		var h = zug.halte;
		return {
			zug: zug.zug, linie: zug.linie, start: zug.von, ende: zug.nach,
			von: { id: h[iv].id, name: h[iv].name }, ziel: { id: h[iz].id, name: h[iz].name },
			ab: h[iv].ab || h[iv].ab_ist, an: h[iz].an || h[iz].an_ist
		};
	}

	function tafelRender(t) {
		var alt = t.list.querySelectorAll('.fahrt-ab');
		Array.prototype.forEach.call(alt, function (n) { n.parentNode.removeChild(n); });
		if (!t.list.isConnected) return;
		var now = Date.now();
		var erstes = t.list.firstChild;
		abgefahrene(t.ctx, now).forEach(function (a) {
			var h = a.z.halte, an = h[a.iz];
			var vor = Math.max(1, Math.round((now - a.ab) / 60000));
			var bin = el('button', { type: 'button', class: 'fahrt-ab__knopf', text: 'Bin drin' });
			bin.setAttribute('aria-label', 'Ich bin im ' + a.z.linie + ' ' + uhr(h[a.iv].ab || h[a.iv].ab_ist) + ' nach ' + a.z.nach);
			bin.addEventListener('click', function () {
				setzen(infoAusLive(a.z, a.iv, a.iz));
				var box = document.getElementById('fahrt');
				if (box && box.scrollIntoView) box.scrollIntoView({ behavior: 'smooth', block: 'start' });
			});
			t.list.insertBefore(el('li', { class: 'fahrt-ab' }, [
				linieTag(a.z.linie),
				el('span', { class: 'fahrt-ab__text' }, [
					el('b', { text: uhr(h[a.iv].ab || h[a.iv].ab_ist) + ' → ' + a.z.nach }),
					el('small', { text: 'vor ' + vor + ' Min ab ' + kurz(h[a.iv].name) + ' · an ' + kurz(an.name) + ' ' + uhr(an.an_ist || an.an) })
				]),
				bin
			]), erstes);
		});
	}

	/** Die Tafel ist neu gebaut: oben die gerade abgefahrenen Zuege einsetzen. */
	function tafel(list, ctx) {
		state.tafeln = state.tafeln.filter(function (t) { return t.list !== list && t.list.isConnected; });
		var t = { list: list, ctx: ctx };
		state.tafeln.push(t);
		tafelRender(t);
		// Die Tafel hat frische Zeiten: Meine Fahrt gleich mitziehen, damit beide denselben Stand zeigen
		if (lesen() && Date.now() - state.geholt > 15000) holen(true);
	}

	/* ---------- Start ---------- */

	function start(opts) {
		opts = opts || {};
		state.root = opts.root || state.root;
		state.push = opts.push || null;
		var box = document.getElementById('fahrt');
		if (box) {
			box.addEventListener('click', function (e) {
				var b = e.target.closest && e.target.closest('.fahrt__halt-knopf');
				if (b) zielWechseln(b.getAttribute('data-ziel'), b.textContent);
			});
		}
		render();
		holen(true);
		setInterval(function () { holen(false); }, LADEN_MS);
		// Zeiten und Fortschritt zwischen den Abrufen weiterruecken
		setInterval(function () { if (!document.hidden) { render(); state.tafeln.forEach(tafelRender); } }, 20000);
		document.addEventListener('visibilitychange', function () { if (!document.hidden) holen(true); });
		window.addEventListener('storage', function (e) { if (e.key === KEY) geaendert(); });
	}

	window.nbFahrt = {
		start: start,
		lesen: lesen,
		setzen: setzen,
		beenden: beenden,
		knopf: knopf,
		tafel: tafel,
		beiAenderung: function (fn) { state.aenderung.push(fn); },
		root: function (r) { state.root = r; }
	};
})();
