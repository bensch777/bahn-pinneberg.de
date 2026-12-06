<?php
/**
 * Einstellungen fuer Pendler: Karte "Mein Pendeln" (Bahnhof, Hin- und Rueckzuege,
 * ein Schalter fuer Push), daneben "Weiteres" (Stoerungen, Design, Als App).
 * Ohne gemerkten Zug zeigt die Karte das Einrichten mit dem Pendeltag. Zuege
 * waehlt und bearbeitet ein Sheet (dialog). Erreichbar ueber das Zahnrad im Kopf jeder Seite. Alles liegt im
 * Browser, gemerkte Zuege zusaetzlich am Push-Abo; dashboard.js steuert die
 * Seite (data-seite="einstellungen"), ohne JavaScript bleibt nur der Hinweis.
 */

require __DIR__ . '/../inc/store.php';
require_once __DIR__ . '/../inc/render.php';
require __DIR__ . '/../inc/notify.php';
require __DIR__ . '/../inc/security.php';
nb_send_security_headers();

define('SITE_URL', nordbahn_site_url());
$root = '../';
$assetVersion = max((int) @filemtime(__DIR__ . '/../assets/js/dashboard.js'), (int) @filemtime(__DIR__ . '/../assets/css/dashboard.css'));
$heimat = NORDBAHN_HEIMAT_DEFAULT;
$name = NORDBAHN_BAHNHOEFE[$heimat]['name'];

$title = 'Einstellungen – Bahn-Pinneberg.de';
$description = 'Meine Züge und Benachrichtigungen für Bahn-Pinneberg.de: Push-Nachricht, wenn dein Zug später kommt, ausfällt oder woanders abfährt.';
?>
<!DOCTYPE html>
<html lang="de">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= nb_e($title) ?></title>
<meta name="description" content="<?= nb_e($description) ?>">
<link rel="canonical" href="<?= SITE_URL ?>/einstellungen/">
<meta name="robots" content="noindex, follow">
<meta name="color-scheme" content="light dark">
<meta name="theme-color" content="#f3f5f8" media="(prefers-color-scheme: light)">
<meta name="theme-color" content="#0f1115" media="(prefers-color-scheme: dark)">
<?= nb_theme_head() ?>
<link rel="icon" type="image/png" sizes="64x64" href="<?= $root ?>assets/icons/icon-64.png">
<link rel="apple-touch-icon" href="<?= $root ?>assets/icons/icon-180.png?v=2">
<?= nb_app_head($root) ?>
<link rel="stylesheet" href="<?= $root ?>assets/css/dashboard.css?v=<?= $assetVersion ?>">
<?php require __DIR__ . '/../inc/analytics.php'; ?>
</head>
<body data-seite="einstellungen" data-root="<?= $root ?>" data-push-key="<?= nb_e(nb_push_public_key()) ?>">

<?= nb_render_kopf($root, 'einstellungen') ?>

<main class="wrap einstellungen">
	<div class="page-head">
		<h1>Einstellungen</h1>
	</div>

	<noscript><p class="notice">Die Einstellungen brauchen JavaScript.</p></noscript>

	<div class="pend-grid">
	<section id="pendeln" class="card pend is-leer" aria-labelledby="pendeln-h">
		<h2 id="pendeln-h" class="pend__titel">Richte dein Pendeln ein</h2>
		<div class="pend__route" aria-hidden="true">
			<span class="pend__pkt"><svg viewBox="0 0 24 24"><path d="M12 3 2 11.5l1.3 1.5L5 11.6V21h5v-6h4v6h5v-9.4l1.7 1.4 1.3-1.5L12 3Z"/></svg></span>
			<span class="pend__bahn"><i></i><i></i><i></i></span>
			<span class="pend__pkt"><svg viewBox="0 0 24 24"><path d="M4 21V5l7-2v4l9 2.5V21H4Zm2-2h3v-2H6v2Zm0-4h3v-2H6v2Zm0-4h3V9H6v2Zm5 8h3v-2h-3v2Zm0-4h3v-2h-3v2Zm0-4h3V9h-3v2Zm5 8h2v-2h-2v2Zm0-4h2v-2h-2v2Z"/></svg></span>
		</div>
		<div class="pend__orte">
			<div class="pend__ort">
				<label class="visually-hidden" for="heimat">Mein Bahnhof</label>
				<span class="pend__wahl"><b id="heimat-name" aria-hidden="true"><?= nb_e($name) ?></b>
				<select id="heimat" class="pend__bahnhof" data-heimat-default="<?= $heimat ?>">
<?php foreach (NORDBAHN_BAHNHOEFE as $id => $bhf): ?>
					<option value="<?= $id ?>" data-ast="<?= $bhf['ast'] ?>"<?= $id === $heimat ? ' selected' : '' ?>><?= nb_e($bhf['name']) ?></option>
<?php endforeach; ?>
				</select></span>
				<small>Mein Bahnhof</small>
			</div>
			<div class="pend__ort pend__ort--ziel"><b>Hamburg</b><small>Hbf, Dammtor, Altona</small></div>
		</div>

		<div class="pend__leer" id="pendeln-leer">
			<p class="pend__lead">Einmal deine Z&uuml;ge w&auml;hlen. Danach meldet sich die Seite nur, wenn bei ihnen etwas nicht stimmt.</p>
			<div class="pend__tag">
				<h3>Dein Pendeltag</h3>
				<ol>
					<li><span class="pend__ic" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M12 22a2.5 2.5 0 0 0 2.5-2.5h-5A2.5 2.5 0 0 0 12 22Zm7-6V11a7 7 0 0 0-5.5-6.8V3h-3v1.2A7 7 0 0 0 5 11v5l-2 2v1h18v-1l-2-2Z"/></svg></span><div><b>Ab einer Stunde vorher</b><span>Push, wenn dein Zug sp&auml;ter kommt, ausf&auml;llt oder das Gleis wechselt.</span></div></li>
					<li><span class="pend__ic" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M12 2c-4 0-8 .5-8 4v9.5A3.5 3.5 0 0 0 7.5 19L6 20.5v.5h2l2-2h4l2 2h2v-.5L16.5 19a3.5 3.5 0 0 0 3.5-3.5V6c0-3.5-4-4-8-4ZM7.5 17a1.5 1.5 0 1 1 0-3 1.5 1.5 0 0 1 0 3Zm9 0a1.5 1.5 0 1 1 0-3 1.5 1.5 0 0 1 0 3ZM18 10H6V6h12v4Z"/></svg></span><div><b>Auf der Startseite</b><span>Deine Z&uuml;ge stehen markiert in der Tafel.</span></div></li>
					<li><span class="pend__ic" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M12 2a7 7 0 0 0-7 7c0 5 7 13 7 13s7-8 7-13a7 7 0 0 0-7-7Zm0 9.5A2.5 2.5 0 1 1 12 6.5a2.5 2.5 0 0 1 0 5Z"/></svg></span><div><b>Unterwegs</b><span>&bdquo;Meine Fahrt&ldquo; zeigt die Ankunft live bis zum Ziel.</span></div></li>
				</ol>
			</div>
			<button type="button" class="pend__start" data-zug-waehlen="hin">Hinfahrt w&auml;hlen</button>
		</div>

		<div class="pend__zuege" id="pendeln-zuege">
			<div class="pend__richtung"><span class="pend__richtung-name">Hin</span><ul class="pend__liste" id="meine-hin"></ul></div>
			<div class="pend__richtung"><span class="pend__richtung-name">Zur&uuml;ck</span><ul class="pend__liste" id="meine-rueck"></ul></div>
			<label class="einst__zeile einst__zeile--schalter pend__push" for="notify-on">
				<span class="einst__text"><b>Bescheid geben</b><small class="einst__hinweis">Push bei Versp&auml;tung, Ausfall oder Gleiswechsel, ab einer Stunde vorher</small><small class="einst__hinweis" id="notify-hint" hidden></small><small class="einst__hinweis" id="notify-push-hint" hidden></small></span>
				<span class="schalter"><input type="checkbox" id="notify-on" role="switch"><span class="schalter__knopf" aria-hidden="true"></span></span>
			</label>
			<p class="pend__ios" id="pendeln-ios" hidden>Auf dem iPhone kommen Push-Nachrichten nur, wenn die Seite als App auf dem Home-Bildschirm liegt. <button type="button" class="pend__link" data-app-anleitung>So geht&rsquo;s</button></p>
		</div>
	</section>

	<div class="pend__seite">
		<section class="card einst" aria-labelledby="weiteres-h">
			<h2 id="weiteres-h" class="pend__titel">Weiteres</h2>
			<label class="einst__zeile einst__zeile--schalter" for="notify-alles">
				<span class="einst__text">Auch St&ouml;rungen und Eilmeldungen<small class="einst__hinweis" id="notify-alles-text">Werktags zu Pendelzeiten, nicht nachts</small></span>
				<span class="schalter"><input type="checkbox" id="notify-alles" role="switch"><span class="schalter__knopf" aria-hidden="true"></span></span>
			</label>
			<div class="einst__zeile">
				<span class="einst__text" id="theme-wahl-label">Design</span>
				<div class="segment segment--klein" role="radiogroup" aria-labelledby="theme-wahl-label">
					<label class="segment__opt"><input type="radio" name="theme-wahl" value="system"><span>Wie Ger&auml;t</span></label>
					<label class="segment__opt"><input type="radio" name="theme-wahl" value="light"><span>Hell</span></label>
					<label class="segment__opt"><input type="radio" name="theme-wahl" value="dark"><span>Dunkel</span></label>
				</div>
			</div>
			<button type="button" class="einst__zeile einst__zeile--knopf" id="app-zeile" data-app-anleitung>
				<span class="einst__text">Als App auf den Home-Bildschirm</span><span class="pend__pfeil" aria-hidden="true">&rsaquo;</span>
			</button>
		</section>
		<p class="einst__fuss">Alles bleibt in diesem Browser, ohne Konto. <button type="button" class="einst__loeschen" id="daten-loeschen">Alles l&ouml;schen</button></p>
	</div>
	</div>

	<dialog class="app-sheet zug-sheet" id="zug-sheet" aria-labelledby="zug-sheet-titel">
		<div class="app-sheet__griff" aria-hidden="true"></div>
		<h2 class="app-sheet__titel" id="zug-sheet-titel" tabindex="-1" autofocus></h2>
		<p class="app-sheet__text" id="zug-sheet-text"></p>
		<div id="zug-sheet-waehlen">
			<label class="visually-hidden" for="meine-suche">Zug suchen</label>
			<input id="meine-suche" class="meine__eingabe" type="search" placeholder="Uhrzeit oder Linie, z. B. 7:43" autocomplete="off" enterkeyhint="search">
			<ul class="zug-sheet__liste" id="meine-vorschlaege" aria-label="Z&uuml;ge"></ul>
		</div>
		<div id="zug-sheet-bearbeiten" hidden>
			<p class="zug-sheet__label">An diesen Tagen</p>
			<div class="meine__tage" id="zug-sheet-tage" role="group" aria-label="Wochentage"></div>
			<button type="button" class="zug-sheet__weg" id="zug-sheet-weg">Zug entfernen</button>
		</div>
		<button type="button" class="app-sheet__ok" id="zug-sheet-zu">Fertig</button>
	</dialog>

	<dialog class="app-sheet" id="app-anleitung" aria-labelledby="app-anleitung-titel">
		<div class="app-sheet__griff" aria-hidden="true"></div>
		<h2 class="app-sheet__titel" id="app-anleitung-titel" tabindex="-1" autofocus>Als App auf den Home-Bildschirm</h2>
		<p class="app-sheet__text">Startet im Vollbild, zeigt offline den letzten Stand und meldet sich per Push. Auf dem iPhone geht Push nur so.</p>
		<h3 class="zug-sheet__label">iPhone und iPad (Safari)</h3>
		<ol class="app-sheet__schritte">
			<li><span>Unten auf <span class="app-sheet__sym">&bull;&bull;&bull;</span> oder <span class="app-sheet__sym"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 2.5 16.5 7l-1.4 1.4L13 6.3V15h-2V6.3L8.9 8.4 7.5 7 12 2.5ZM5 10h3v2H6v8h12v-8h-2v-2h3a1 1 0 0 1 1 1v10a1 1 0 0 1-1 1H5a1 1 0 0 1-1-1V11a1 1 0 0 1 1-1Z"/></svg></span> <b>Teilen</b> tippen</span></li>
			<li><span><b>Zum Home-Bildschirm</b> w&auml;hlen</span></li>
			<li><span><b>Als Web-App &ouml;ffnen</b> anlassen, <b>Hinzuf&uuml;gen</b></span></li>
			<li><span>Ab jetzt &uuml;ber <b>Bahn Pinneberg</b> &ouml;ffnen</span></li>
		</ol>
		<h3 class="zug-sheet__label">Android (Chrome)</h3>
		<ol class="app-sheet__schritte">
			<li><span>Oben rechts auf <span class="app-sheet__sym">&#8942;</span> tippen</span></li>
			<li><span><b>App installieren</b> w&auml;hlen</span></li>
		</ol>
		<button type="button" class="app-sheet__ok" data-sheet-zu>Verstanden</button>
	</dialog>
</main>

<?php $current = 'einstellungen'; require __DIR__ . '/../inc/footer.php'; ?>
<script src="<?= $root ?>assets/js/dashboard.js?v=<?= $assetVersion ?>" defer></script>
</body>
</html>
