<?php
/** Sitemap: Startseite, FAQ, Meldungen mit den Filtern Nordbahn und Störungen, Live-Karte, Statistik und Changelog. Wird als sitemap.xml ausgeliefert. */
require __DIR__ . '/../inc/store.php';

define('SITEMAP_BASE', nordbahn_site_url() . '/');

header('Content-Type: application/xml; charset=utf-8');
header('Cache-Control: public, max-age=3600');

$lastmod = date('Y-m-d', max((int) @filemtime(__DIR__ . '/start.php'), (int) @filemtime(__DIR__ . '/../assets/js/dashboard.js')));
$urls = [
    ['loc' => SITEMAP_BASE, 'priority' => '1.0'],
    ['loc' => SITEMAP_BASE . 'faq/', 'priority' => '0.5'],
    ['loc' => SITEMAP_BASE . 'aktuell/', 'priority' => '0.7'],
    ['loc' => SITEMAP_BASE . 'aktuell/?zeige=nordbahn', 'priority' => '0.6'],
    ['loc' => SITEMAP_BASE . 'aktuell/?zeige=stoerungen', 'priority' => '0.6'],
    ['loc' => SITEMAP_BASE . 'karte/', 'priority' => '0.7'],
    ['loc' => SITEMAP_BASE . 'statistik/', 'priority' => '0.6'],
    ['loc' => SITEMAP_BASE . 'changelog/', 'priority' => '0.4'],
    ['loc' => SITEMAP_BASE . 'mcp-hilfe/', 'priority' => '0.5'],
];

// Ereignisseiten der letzten 60 Tage: Stoerungen aus dem Logbuch, Eilmeldungen aus der Historie
require_once __DIR__ . '/../inc/render.php';
$data = nordbahn_dataset();
$grenze = time() - 60 * 86400;
$n = 0;
foreach (nb_verlauf_items($data, true) as $it) {
    if ($it['ende'] >= $grenze && $n++ < 300) {
        $urls[] = ['loc' => nb_ereignis_url('stoerung', $it['key'], $it['titel']), 'priority' => '0.5', 'lastmod' => date('Y-m-d', $it['ende'])];
    }
}
$n = 0;
foreach (array_reverse(nb_items($data)) as $it) {
    $ts = $it['stand'] ?? $it['ts'];
    if ($ts >= $grenze && $n++ < 300) {
        $urls[] = ['loc' => nb_ereignis_url('eilmeldung', $it['id'], $it['title']), 'priority' => '0.4', 'lastmod' => date('Y-m-d', $ts)];
    }
}

echo '<?xml version="1.0" encoding="UTF-8"?>', "\n";
echo '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">', "\n";
foreach ($urls as $u) {
    echo "\t<url><loc>", htmlspecialchars($u['loc'], ENT_QUOTES, 'UTF-8'), "</loc><lastmod>", $u['lastmod'] ?? $lastmod, "</lastmod><priority>", $u['priority'], "</priority></url>\n";
}
echo "</urlset>\n";
