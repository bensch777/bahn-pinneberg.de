/*
 * Hinweis "Als App nutzen" auf der Startseite: eine dezente Zeile unter den Lagekarten.
 *
 * - Nie in der installierten App (Vollbild vom Home-Bildschirm).
 * - Erst ab dem zweiten Tag, an dem jemand die Seite oeffnet; wer nur einmal schaut,
 *   wird nicht angesprochen.
 * - Weggeklickt: 60 Tage Ruhe.
 * - iPhone/iPad: "Wie?" oeffnet ein Sheet mit den Schritten (Push geht dort nur in der App).
 * - Chrome, Edge, Samsung Internet: "Installieren" oeffnet den Dialog des Browsers
 *   (beforeinstallprompt). Andere Browser ohne diesen Weg bekommen keinen Hinweis.
 *
 * Alles in localStorage unter nordbahn.*, "Alles loeschen" in den Einstellungen nimmt es mit.
 */
(function () {
	'use strict';

	var BESUCHE_KEY = 'nordbahn.besuche';     // {"tage": Anzahl Tage mit Besuch, "zuletzt": "YYYY-MM-DD"}
	var WEG_KEY = 'nordbahn.apphinweis.weg';  // Zeitpunkt (ms), zu dem der Hinweis weggeklickt wurde
	var RUHE_MS = 60 * 24 * 60 * 60 * 1000;
	var AB_TAG = 2;

	var status = document.getElementById('status');
	if (!status || !window.localStorage) return;

	function lesen(k) { try { return localStorage.getItem(k); } catch (e) { return null; } }
	function schreiben(k, v) { try { localStorage.setItem(k, v); } catch (e) { /* privater Modus */ } }
	function track(aktion) {
		try { if (window.plausible) window.plausible('App-Hinweis', { props: { aktion: aktion } }); } catch (e) { /* egal */ }
	}

	var standalone = window.navigator.standalone === true
		|| (window.matchMedia && window.matchMedia('(display-mode: standalone)').matches);
	if (standalone) return;

	// Besuchstage zaehlen (ein Tag zaehlt einmal, egal wie oft neu geladen wird)
	var heute = new Date().toISOString().slice(0, 10);
	var besuche = { tage: 0, zuletzt: '' };
	try { besuche = JSON.parse(lesen(BESUCHE_KEY) || 'null') || besuche; } catch (e) { /* neu anfangen */ }
	if (besuche.zuletzt !== heute) {
		besuche = { tage: (besuche.tage || 0) + 1, zuletzt: heute };
		schreiben(BESUCHE_KEY, JSON.stringify(besuche));
	}
	var weg = parseInt(lesen(WEG_KEY) || '0', 10);
	var zeigen = besuche.tage >= AB_TAG && !(weg && Date.now() - weg < RUHE_MS);

	var ua = navigator.userAgent || '';
	var ios = /iPad|iPhone|iPod/.test(ua) || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);

	var ICON_HANDY = '<svg class="app-hinweis__icon" viewBox="0 0 24 24" aria-hidden="true"><path d="M7 2h10a2 2 0 0 1 2 2v16a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2Zm0 3v14h10V5H7Zm5 15.2a1 1 0 1 0 0-2 1 1 0 0 0 0 2Z"/></svg>';
	var ICON_TEILEN = '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 2.5 16.5 7l-1.4 1.4L13 6.3V15h-2V6.3L8.9 8.4 7.5 7 12 2.5ZM5 10h3v2H6v8h12v-8h-2v-2h3a1 1 0 0 1 1 1v10a1 1 0 0 1-1 1H5a1 1 0 0 1-1-1V11a1 1 0 0 1 1-1Z"/></svg>';
	var ICON_PLUS = '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M5 3h14a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2Zm0 2v14h14V5H5Zm6 3h2v3h3v2h-3v3h-2v-3H8v-2h3V8Z"/></svg>';

	var zeile = null;

	function entfernen() {
		if (zeile && zeile.parentNode) zeile.parentNode.removeChild(zeile);
		zeile = null;
	}

	function wegklicken() {
		schreiben(WEG_KEY, String(Date.now()));
		entfernen();
		track('weg');
	}

	/** Die Zeile: Icon, Text, Aktion, Kreuz. text und knopf sind feste Texte von hier. */
	function zeigeZeile(text, knopf, primaer, aktion) {
		zeile = document.createElement('p');
		zeile.className = 'app-hinweis';
		zeile.innerHTML = ICON_HANDY + '<span class="app-hinweis__text">' + text + '</span>';
		var los = document.createElement('button');
		los.type = 'button';
		los.className = 'app-hinweis__los' + (primaer ? ' app-hinweis__los--primaer' : '');
		los.textContent = knopf;
		los.addEventListener('click', aktion);
		var x = document.createElement('button');
		x.type = 'button';
		x.className = 'app-hinweis__weg';
		x.setAttribute('aria-label', 'Hinweis ausblenden');
		x.textContent = '×';
		x.addEventListener('click', wegklicken);
		zeile.appendChild(los);
		zeile.appendChild(x);
		status.appendChild(zeile);
		track('gezeigt');
	}

	/* ---------- iPhone und iPad: Anleitung im Sheet ---------- */

	var sheet = null;
	function anleitung() {
		track('wie');
		if (!sheet) {
			sheet = document.createElement('dialog');
			sheet.className = 'app-sheet';
			sheet.setAttribute('aria-labelledby', 'app-sheet-titel');
			sheet.innerHTML = '<div class="app-sheet__griff" aria-hidden="true"></div>'
				+ '<h2 class="app-sheet__titel" id="app-sheet-titel">Als App auf den Home-Bildschirm</h2>'
				+ '<p class="app-sheet__text">Dann startet Bahn-Pinneberg.de im Vollbild, zeigt offline den letzten Stand und meldet Ausfälle und Störungen per Push. Auf dem iPhone geht Push nur so.</p>'
				+ '<ol class="app-sheet__schritte">'
				+ '<li><span>Unten auf <span class="app-sheet__sym">•••</span> oder <span class="app-sheet__sym">' + ICON_TEILEN + '</span> <b>Teilen</b> tippen</span></li>'
				+ '<li><span><span class="app-sheet__sym">' + ICON_PLUS + '</span> <b>Zum Home-Bildschirm</b> wählen</span></li>'
				+ '<li><span><b>Als Web-App öffnen</b> anlassen, dann <b>Hinzufügen</b></span></li>'
				+ '<li><span>Ab jetzt über <b>Bahn Pinneberg</b> öffnen</span></li>'
				+ '</ol>'
				+ '<button type="button" class="app-sheet__ok">Verstanden</button>';
			sheet.querySelector('.app-sheet__ok').addEventListener('click', function () { sheet.close(); });
			// Tipp auf den abgedunkelten Rand schliesst
			sheet.addEventListener('click', function (ev) { if (ev.target === sheet) sheet.close(); });
			document.body.appendChild(sheet);
		}
		if (sheet.showModal) sheet.showModal();
		else sheet.setAttribute('open', '');
	}

	if (ios) {
		if (zeigen) zeigeZeile('<b>Als App nutzen</b>, dann auch mit Push bei Ausfällen', 'Wie?', false, anleitung);
		return;
	}

	/* ---------- Chrome, Edge, Samsung: Dialog des Browsers ---------- */

	var angebot = null;
	window.addEventListener('beforeinstallprompt', function (ev) {
		ev.preventDefault();
		angebot = ev;
		if (zeigen && !zeile) {
			var handy = window.matchMedia && window.matchMedia('(pointer: coarse)').matches;
			zeigeZeile(handy ? '<b>Als App</b> startet die Seite schneller und im Vollbild' : '<b>Als App:</b> eigenes Fenster, offline mit letztem Stand',
				'Installieren', handy, function () {
					if (!angebot) return;
					track('installieren');
					angebot.prompt();
					angebot.userChoice.then(function (wahl) {
						if (wahl && wahl.outcome === 'accepted') entfernen();
						angebot = null;
					}, function () {});
				});
		}
	});
	window.addEventListener('appinstalled', function () { entfernen(); track('installiert'); });
})();
