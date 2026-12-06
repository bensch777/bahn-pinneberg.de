<?php
/**
 * Live-Karte: wo die Zuege der RB60, RB61 und RB71 gerade sind. Die Positionen
 * rechnet api/karte.php aus dem Stationsmonitor der Nordbahn (Laufweg mit
 * Prognose je Halt), es gibt keine GPS-Ortung. Die Seite rendert die Liste aus
 * dem letzten Stand im Cache (ohne selbst abzufragen), karte.js zeichnet die
 * Karte mit Leaflet (assets/vendor/leaflet, selbst gehostet) und OpenStreetMap-Kacheln,
 * holt alle 30 Sekunden einen frischen Stand von api/karte und bewegt die Zuege
 * dazwischen nach ihren Ist-Zeiten weiter. Die Karte zeigt beim Laden das
 * ganze Netz; zoomen und schieben geht wie gewohnt.
 *
 * Die Kacheln sind die einzige fremde Quelle der Seite; die Content-Security-
 * Policy bekommt dafuer tile.openstreetmap.org in img-src (inc/security.php),
 * die Datenschutzerklaerung nennt den Dienst.
 */

require __DIR__ . '/../inc/store.php';
require_once __DIR__ . '/../inc/render.php';
require __DIR__ . '/../inc/security.php';
define('NORDBAHN_KARTE_LIB', true);
require_once __DIR__ . '/../api/karte.php';
nb_send_security_headers(['img-src' => 'https://tile.openstreetmap.org']);

define('SITE_URL', nordbahn_site_url());
$root = '../';
$leafletVersion = '1.9.4';
$assetVersion = max((int) @filemtime(__DIR__ . '/../assets/css/dashboard.css'), (int) @filemtime(__DIR__ . '/../assets/js/karte.js'));
$jsonFlags = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT;

$strecke = ka_strecke();
$linien = is_array($strecke['linien'] ?? null) ? $strecke['linien'] : [];
// Nur lesen: die Seite fragt den Monitor nicht selbst, das macht api/karte auf Anfrage des Scripts
$stand = nordbahn_read_json(KA_CACHE);
$zuege = is_array($stand) && is_array($stand['zuege'] ?? null) ? $stand['zuege'] : [];
$standJson = json_encode($stand ?? ka_leer(), $jsonFlags) ?: 'null';
$streckeJson = json_encode($strecke, $jsonFlags) ?: '{}';

$title = 'Nordbahn live: Wo ist mein Zug? RB60, RB61 und RB71 jetzt auf der Karte';
$description = 'RB60, RB61 und RB71 live auf der Karte: wo jeder Zug der Nordbahn gerade ist, mit Verspätung und nächstem Halt zwischen Hamburg, Pinneberg, Elmshorn, Itzehoe und Wrist. Jede Minute aktuell.';
$jsonLd = [
    '@context' => 'https://schema.org',
    '@type' => 'WebPage',
    'name' => 'Nordbahn live: Wo ist mein Zug?',
    'description' => $description,
    'url' => SITE_URL . '/karte/',
    'inLanguage' => 'de',
    'isPartOf' => ['@id' => SITE_URL . '/#website'],
];

/** Klasse fuer die Linienfarbe: "RB 71" oder "RB71" -> "rb71". */
function nb_karte_linie_klasse($linie)
{
    return strtolower(preg_replace('/[^a-z0-9]/i', '', (string) $linie));
}

/** Planzeit fuer die Reihenfolge: Pinneberg (dort fahren alle Linien durch), sonst der erste Halt. */
function nb_karte_sortzeit(array $z)
{
    $erste = null;
    foreach ($z['halte'] ?? [] as $h) {
        $t = $h['an'] ?? null ?: ($h['ab'] ?? null);
        if (!$t) {
            continue;
        }
        if (($h['id'] ?? '') === 'AP') {
            return strtotime($t);
        }
        $erste = $erste ?? strtotime($t);
    }

    return $erste ?? 0;
}

/** Uhrzeit HH:MM in Berliner Zeit aus einem ISO-Zeitstempel, leer ohne Zeit. */
function nb_karte_uhr($iso)
{
    if (!$iso) {
        return '';
    }
    try {
        return (new DateTime($iso))->setTimezone(new DateTimeZone('Europe/Berlin'))->format('H:i');
    } catch (Exception $e) {
        return '';
    }
}

/** Zeit fuer die Zugkarte: verspaetet die Planzeit klein durchgestrichen, die erwartete rot. */
function nb_karte_zeit($plan, $ist, $spaet)
{
    $p = nb_karte_uhr($plan);
    $i = nb_karte_uhr($ist);
    if ($spaet && $i !== '' && $i !== $p) {
        return '<s class="zk__plan">' . nb_e($p) . '</s> <span class="zk__ist">' . nb_e($i) . '</span>';
    }

    return nb_e($p !== '' ? $p : ($i !== '' ? $i : '–'));
}

/** Hinweisbox wie hinweisBox in karte.js: Warnsymbol, Titel, je Satz ein Punkt. */
function nb_karte_hinweis($text)
{
    $saetze = array_values(array_filter(array_map(function ($t) {
        return trim(rtrim($t, '.'));
    }, preg_split('/\.\s+/u', $text))));
    if (!$saetze) {
        return '';
    }
    $li = '';
    foreach ($saetze as $t) {
        $li .= '<li>' . nb_e($t) . '</li>';
    }

    return '<div class="zk-hinweis"><svg class="zk-hinweis__symbol" viewBox="0 0 24 24" aria-hidden="true"><path d="M12 3.5 2.5 20h19L12 3.5Z" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linejoin="round"/><path d="M12 10v4.5" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/><circle cx="12" cy="17.2" r="1.1" fill="currentColor"/></svg>'
        . '<div class="zk-hinweis__text"><strong class="zk-hinweis__titel">' . (count($saetze) > 1 ? 'Hinweise' : 'Hinweis') . '</strong><ul class="zk-hinweis__liste">' . $li . '</ul></div></div>';
}

/**
 * Ein Zug als Karte wie in karte.js (zeileBauen), fuer den ersten Aufbau aus dem Cache:
 * Linie und Strecke oben, Abfahrt am Start und Ankunft am Ziel, Stand und Hinweis.
 * Fortschritt, Countdown und Aufklappen kommen erst mit dem Script.
 */
function nb_karte_zugkarte(array $z)
{
    $halte = array_values(array_filter($z['halte'] ?? [], function ($x) {
        return !empty($x['bedient']);
    }));
    $start = $halte[0] ?? [];
    $ziel = $halte ? $halte[count($halte) - 1] : [];
    $d = (int) ($z['verspaetung'] ?? 0);
    $pille = $d >= 3 ? '<span class="zk__pille ' . ($d >= 10 ? 'zk__pille--rot' : 'zk__pille--gelb') . '">+' . $d . ' Min</span>' : '';
    $lage = $z['lage'] ?? [];
    $status = $z['status'] ?? '';
    if ($status === 'unterwegs' && !empty($lage['nach']['name'])) {
        $text = 'Nächster Halt ' . $lage['nach']['name'] . ' ' . nb_karte_uhr($lage['nach']['an'] ?? null);
    } else {
        $text = (string) ($lage['text'] ?? '');
    }

    return '<li class="zk-zug"><div class="zugliste__kopf">'
        . '<div class="zk__kopf"><span class="linie linie--' . nb_e(nb_karte_linie_klasse($z['linie'] ?? '')) . '">' . nb_e($z['linie'] ?? '') . '</span>'
        . '<span class="zk__route"><span class="dep__richtung">' . nb_e($z['von'] ?? '') . '</span><span class="zk__nach"><span class="dep__pfeil">&rarr;</span><span class="dep__ziel">' . nb_e($z['nach'] ?? '') . '</span></span></span>'
        . $pille . '</div>'
        . '<div class="zk__fahrt"><div class="zk__zeit">' . nb_karte_zeit($start['ab'] ?? $start['an'] ?? null, $start['ab_ist'] ?? $start['an_ist'] ?? null, (int) ($start['verspaetung'] ?? 0) >= 3) . '</div>'
        . '<div class="zk__strecke" aria-hidden="true"><span class="zk__punkt"></span><span class="zk__strich"></span><span class="zk__punkt zk__punkt--ziel"></span></div>'
        . '<div class="zk__zeit zk__an">' . nb_karte_zeit($ziel['an'] ?? $ziel['ab'] ?? null, $ziel['an_ist'] ?? $ziel['ab_ist'] ?? null, (int) ($ziel['verspaetung'] ?? 0) >= 3) . '</div></div>'
        . ($text !== '' ? '<p class="zk__lage">' . nb_e($text) . '</p>' : '')
        . nb_karte_hinweis((string) ($z['hinweis'] ?? ''))
        . '</div></li>';
}

/**
 * Liste der Zuege wie sie karte.js auch baut: nach Fahrtrichtung, je Richtung nach Zeit,
 * vormittags "Nach Hamburg" vorn. Stand aus dem Cache; aufklappen geht erst mit dem Script.
 */
function nb_karte_liste(array $zuege)
{
    if (!$zuege) {
        return '<p class="zugliste__leer">Gerade kein Zug auf der Karte.</p>';
    }
    $gruppen = ['hamburg' => [], 'nord' => []];
    foreach ($zuege as $z) {
        $gruppen[($z['richtung'] ?? '') === 'hamburg' ? 'hamburg' : 'nord'][] = $z;
    }
    $titel = ['hamburg' => 'Nach Hamburg', 'nord' => 'Aus Hamburg'];
    $reihe = (int) (new DateTime('now', new DateTimeZone('Europe/Berlin')))->format('G') >= 12 ? ['nord', 'hamburg'] : ['hamburg', 'nord'];
    $h = '';
    foreach ($reihe as $r) {
        if (!$gruppen[$r]) {
            continue;
        }
        usort($gruppen[$r], function ($a, $b) {
            return nb_karte_sortzeit($a) <=> nb_karte_sortzeit($b);
        });
        $h .= '<h3 class="zugliste__richtung">' . $titel[$r] . '</h3><ul class="zugliste">';
        foreach ($gruppen[$r] as $z) {
            $h .= nb_karte_zugkarte($z);
        }
        $h .= '</ul>';
    }

    return $h;
}
?>
<!DOCTYPE html>
<html lang="de">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= nb_e($title) ?></title>
<meta name="description" content="<?= nb_e($description) ?>">
<link rel="canonical" href="<?= SITE_URL ?>/karte/">
<meta name="robots" content="index, follow">
<meta name="color-scheme" content="light dark">
<meta name="theme-color" content="#f3f5f8" media="(prefers-color-scheme: light)">
<meta name="theme-color" content="#0f1115" media="(prefers-color-scheme: dark)">
<?= nb_theme_head() ?>
<meta property="og:type" content="website">
<meta property="og:site_name" content="Bahn-Pinneberg.de">
<meta property="og:locale" content="de_DE">
<meta property="og:url" content="<?= SITE_URL ?>/karte/">
<meta property="og:title" content="<?= nb_e($title) ?>">
<meta property="og:description" content="<?= nb_e($description) ?>">
<meta property="og:image" content="<?= SITE_URL ?>/assets/og/karte.png">
<meta property="og:image:width" content="1200">
<meta property="og:image:height" content="630">
<meta property="og:image:alt" content="Nordbahn live: Wo ist mein Zug? RB60, RB61 und RB71 auf der Karte">
<meta name="twitter:card" content="summary_large_image">
<meta name="twitter:title" content="<?= nb_e($title) ?>">
<meta name="twitter:description" content="<?= nb_e($description) ?>">
<meta name="twitter:image" content="<?= SITE_URL ?>/assets/og/karte.png">
<link rel="icon" type="image/png" sizes="64x64" href="<?= $root ?>assets/icons/icon-64.png">
<link rel="apple-touch-icon" href="<?= $root ?>assets/icons/icon-180.png?v=2">
<?= nb_app_head($root) ?>
<link rel="stylesheet" href="<?= $root ?>assets/vendor/leaflet/leaflet.css?v=<?= $leafletVersion ?>">
<link rel="stylesheet" href="<?= $root ?>assets/css/dashboard.css?v=<?= $assetVersion ?>">
<script type="application/ld+json"><?= json_encode($jsonLd, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP) ?></script>
<?php require __DIR__ . '/../inc/analytics.php'; ?>
</head>
<body data-root="<?= $root ?>">

<?= nb_render_kopf($root, 'karte') ?>

<main class="wrap" id="karte-app" data-endpoint="<?= $root ?>api/karte" data-zug-bild="<?= $root ?>assets/img/zug.png?v=<?= (int) @filemtime(__DIR__ . '/../assets/img/zug.png') ?>">
	<div class="page-head">
		<div>
			<h1>Nordbahn live</h1>
			<p class="page-head__lead">Wo die Z&uuml;ge der RB60, RB61 und RB71 gerade sind.</p>
		</div>
		<button type="button" class="freshness is-stale" id="karte-freshness" aria-live="polite" hidden><span class="dot"></span><span id="karte-freshness-text"></span><svg class="freshness__icon" viewBox="0 0 24 24" aria-hidden="true"><path d="M17.65 6.35A7.96 7.96 0 0 0 12 4a8 8 0 1 0 7.74 10h-2.08A6 6 0 1 1 12 6c1.66 0 3.14.69 4.22 1.78L13 11h7V4l-2.35 2.35Z"/></svg></button>
	</div>

	<div class="karte" id="karte" role="region" aria-label="Karte mit den Zugpositionen">
		<noscript><p class="karte__leer">Die Karte braucht JavaScript. Die Liste darunter zeigt den letzten Stand.</p></noscript>
		<p class="karte__leer" id="karte-leer" hidden></p>
	</div>

	<section class="section" aria-labelledby="zuege-h">
		<div class="section__head">
			<h2 class="section__title" id="zuege-h">Z&uuml;ge unterwegs</h2>
			<ul class="legende" aria-label="Legende">
				<li><span class="legende__punkt legende__punkt--spaet"></span>ab 3 Min. versp&auml;tet</li>
				<li><span class="legende__punkt legende__punkt--ausfall"></span>ab 10 Min.</li>
			</ul>
		</div>
		<div class="card" id="karte-liste"><?= nb_karte_liste($zuege) ?></div>
	</section>

</main>

<?php $current = 'karte'; require __DIR__ . '/../inc/footer.php'; ?>

<script id="karte-strecke" type="application/json"><?= $streckeJson ?></script>
<script id="karte-stand" type="application/json"><?= $standJson ?></script>
<script src="<?= $root ?>assets/vendor/leaflet/leaflet.js?v=<?= $leafletVersion ?>" defer></script>
<script src="<?= $root ?>assets/js/fahrt.js?v=<?= $assetVersion ?>" defer></script>
<script src="<?= $root ?>assets/js/karte.js?v=<?= $assetVersion ?>" defer></script>
</body>
</html>
