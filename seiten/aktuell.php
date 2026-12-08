<?php
/**
 * Meldungen (/aktuell/): alle Meldungen als Chronik, ein Abschnitt je Tag, juengste
 * zuerst (inc/chronik.php). Darueber die Filterreihe ?zeige=alle|aktiv|stoerungen|
 * nordbahn|pendler|hvv und der Block "Fahrplanänderungen". Die frueheren Seiten
 * /news/, /eilmeldungen/ und /stoerungen/ leiten auf die passenden Filter um.
 * Rein server-seitig; pendler.js setzt nur die Knoepfe an aktive Pendlermeldungen.
 */

require __DIR__ . '/../inc/store.php';
require_once __DIR__ . '/../inc/render.php';
require_once __DIR__ . '/../inc/geofox.php';
require __DIR__ . '/../inc/security.php';
nb_send_security_headers();

define('SITE_URL', nordbahn_site_url());
$root = '../';
nb_root($root);
$assetVersion = (int) @filemtime(__DIR__ . '/../assets/css/dashboard.css');

$data = nordbahn_dataset();
$now = time();
$gfAktiv = gf_aktiv();
$pendlerAn = nordbahn_pendler_an();
$hvvLog = null;
$hvvLive = null;
if ($gfAktiv) {
    $hvvLog = nordbahn_read_json(GF_HVV_LOG);
    $hvvLog = is_array($hvvLog) ? $hvvLog : [];
    $gf = nb_read_geofox();
    $hvvLive = $gf !== null ? ($gf['s3']['meldungen'] ?? []) : null;
}
$pendler = null;
if ($pendlerAn) {
    if (!function_exists('nb_pd_lesen')) {
        if (!defined('NORDBAHN_PENDLER_LIB')) {
            define('NORDBAHN_PENDLER_LIB', true);
        }
        require_once __DIR__ . '/../api/pendler.php';
    }
    $pendler = nb_pd_lesen();
}

$filter = array_values(array_filter(array_keys(NB_CHRONIK_FILTER), function ($f) use ($gfAktiv, $pendlerAn) {
    return ($f !== 'hvv' || $gfAktiv) && ($f !== 'pendler' || $pendlerAn);
}));
$zeige = nb_chronik_filter_wert($_GET['zeige'] ?? '', $filter);
$alle = nb_chronik_items($data, $hvvLog, $hvvLive, $pendler, $now);
$plan = nb_chronik_plan($data, $now);
$aktivZahl = count(nb_chronik_filtern($alle, 'aktiv')) + count(array_filter($plan, function ($p) { return $p['aktiv']; }));
$liste = nb_chronik_filtern($alle, $zeige);
$blatt = nb_seite($liste, NB_CHRONIK_PRO_SEITE, $_GET['seite'] ?? 1, function ($it) { return $it['ts']; });
if ($blatt['seite'] === 1 && in_array($zeige, ['alle', 'aktiv', 'nordbahn'], true)) {
    $plan = $zeige === 'aktiv' ? array_values(array_filter($plan, function ($p) { return $p['aktiv']; })) : $plan;
} else {
    $plan = [];
}
$leer = [
    'alle'       => 'Noch keine Meldung erfasst.',
    'aktiv'      => 'Gerade ist nichts aktiv: keine Störung, keine Eilmeldung' . ($gfAktiv ? ', keine HVV-Meldung' : '') . ($pendlerAn ? ', keine Pendlermeldung' : '') . '.',
    'stoerungen' => 'Noch keine Infrastrukturstörung erfasst.',
    'nordbahn'   => 'Noch keine Eilmeldung erfasst.',
    'pendler'    => 'In den letzten sieben Tagen keine Pendlermeldung.',
    'hvv'        => 'In den letzten sieben Tagen keine HVV-Meldung.',
][$zeige];

$basis = SITE_URL . '/aktuell/';
$pageUrl = nb_chronik_url($basis, $zeige, $blatt['seite']);
$titel = [
    'alle'       => 'Meldungen zur Nordbahn RB60/RB61/RB71 – Störungen, Eilmeldungen, Pendler',
    'aktiv'      => 'Aktive Meldungen zur Nordbahn RB60/RB61/RB71 – was gerade gilt',
    'stoerungen' => 'Infrastrukturstörungen RB60/RB61/RB71 – Archiv Hamburg, Pinneberg, Elmshorn, Itzehoe, Wrist',
    'nordbahn'   => 'Eilmeldungen der Nordbahn – Archiv RB60/RB61/RB71 Hamburg, Pinneberg, Elmshorn, Itzehoe, Wrist',
    'pendler'    => 'Pendlermeldungen zur Nordbahn RB60/RB61/RB71',
    'hvv'        => 'HVV-Meldungen zur S3 und zu den Hamburger Bahnhöfen',
][$zeige];
$title = $titel . ($blatt['seite'] > 1 ? ' – Seite ' . $blatt['seite'] : '');
$description = 'Alle Meldungen zu den Nordbahn-Linien zwischen Hamburg, Pinneberg, Elmshorn, Itzehoe und Wrist nach Tagen: Infrastrukturstörungen, Eilmeldungen der Nordbahn'
    . ($gfAktiv ? ', HVV-Meldungen' : '') . ($pendlerAn ? ', Hinweise von Pendlern' : '') . '. Mit Status, ob eine Meldung noch gilt, und Filter nach Quelle.';
$jsonLd = [
    '@context' => 'https://schema.org',
    '@type' => 'CollectionPage',
    'name' => $title,
    'description' => $description,
    'url' => $pageUrl,
    'inLanguage' => 'de',
    'isPartOf' => ['@type' => 'WebSite', 'name' => 'Bahn-Pinneberg.de', 'url' => SITE_URL . '/'],
];
$hier = nb_chronik_url('./', $zeige);
?>
<!DOCTYPE html>
<html lang="de">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= nb_e($title) ?></title>
<meta name="description" content="<?= nb_e($description) ?>">
<link rel="canonical" href="<?= nb_e($pageUrl) ?>">
<?php if ($blatt['seite'] > 1): ?>
<link rel="prev" href="<?= nb_e(nb_chronik_url($basis, $zeige, $blatt['seite'] - 1)) ?>">
<?php endif; ?>
<?php if ($blatt['seite'] < $blatt['seiten']): ?>
<link rel="next" href="<?= nb_e(nb_chronik_url($basis, $zeige, $blatt['seite'] + 1)) ?>">
<?php endif; ?>
<meta name="robots" content="<?= in_array($zeige, ['alle', 'stoerungen', 'nordbahn'], true) ? 'index' : 'noindex' ?>, follow">
<meta name="color-scheme" content="light dark">
<meta name="theme-color" content="#f3f5f8" media="(prefers-color-scheme: light)">
<meta name="theme-color" content="#0f1115" media="(prefers-color-scheme: dark)">
<?= nb_theme_head() ?>
<meta property="og:type" content="website">
<meta property="og:site_name" content="Bahn-Pinneberg.de">
<meta property="og:locale" content="de_DE">
<meta property="og:url" content="<?= nb_e($pageUrl) ?>">
<meta property="og:title" content="<?= nb_e($title) ?>">
<meta property="og:description" content="<?= nb_e($description) ?>">
<meta property="og:image" content="<?= SITE_URL ?>/assets/og/info.png">
<meta property="og:image:width" content="1200">
<meta property="og:image:height" content="630">
<link rel="icon" type="image/png" sizes="64x64" href="<?= $root ?>assets/icons/icon-64.png">
<link rel="apple-touch-icon" href="<?= $root ?>assets/icons/icon-180.png?v=2">
<?= nb_app_head($root) ?>
<link rel="stylesheet" href="<?= $root ?>assets/css/dashboard.css?v=<?= $assetVersion ?>">
<script type="application/ld+json"><?= json_encode($jsonLd, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP) ?></script>
<?php require __DIR__ . '/../inc/analytics.php'; ?>
</head>
<body>

<?= nb_render_kopf($root, 'aktuell') ?>

<main class="wrap" id="chronik" data-chronik data-root="<?= $root ?>">
	<div class="page-head">
		<div>
			<h1>Meldungen</h1>
		</div>
	</div>

<?= nb_render_chronik_filter($filter, $zeige, $aktivZahl) ?>

<?= nb_render_chronik_plan($plan) ?>
<?= ($plan && !$blatt['items']) ? '' : nb_render_chronik($blatt['items'], $now, $leer) ?>
<?= nb_render_seitennav($blatt, $hier) ?>

</main>

<?php $current = 'aktuell'; require __DIR__ . '/../inc/footer.php'; ?>
<?php if ($pendlerAn): ?>
<script src="<?= $root ?>assets/js/pendler.js?v=<?= (int) @filemtime(__DIR__ . '/../assets/js/pendler.js') ?>" defer></script>
<?php endif; ?>
</body>
</html>
