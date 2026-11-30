<?php
/**
 * S-Bahn zwischen zwei Stationen fuer die eigene S-Bahn-Auswahl der Startseite.
 *
 * URL: /api/sbahn?l=<Station>&o=<Station>
 *
 * l ist das Ende Richtung Pinneberg, o das Ende Richtung Innenstadt (siehe
 * GF_SBAHN_STATIONEN): richtungen.hin faehrt von l nach o, richtungen.rueck zurueck.
 * Jede S-Bahn-Linie, die am Ziel haelt, mit Ankunft dort. Quelle ist Geofox GTI;
 * ohne Zugang ok=false. Ein Stand bis GF_STALE_TTL Sekunden Alter kommt sofort und
 * wird danach im Hintergrund erneuert, wie bei api/s3.
 */

require_once __DIR__ . '/../inc/store.php';
require_once __DIR__ . '/../inc/geofox.php';

header('Content-Type: application/json; charset=utf-8');
header('X-Robots-Tag: noindex');
header('Cache-Control: public, max-age=30');
$flags = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;

if (!gf_aktiv()) {
    echo json_encode(gf_sbahn_leer(), $flags);
    exit;
}
$l = strtolower(trim((string) ($_GET['l'] ?? '')));
$o = strtolower(trim((string) ($_GET['o'] ?? '')));
if (!gf_sbahn_paar($l, $o)) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'Unbekannte Station.', 'stationen' => array_keys(GF_SBAHN_STATIONEN)], $flags);
    exit;
}
$cached = nordbahn_read_json(gf_sbahn_cache_file($l, $o));
if (nordbahn_sofort_liefern($cached, GF_TTL, GF_STALE_TTL)) {
    nordbahn_antworten(json_encode($cached, $flags));
    gf_sbahn_cached($l, $o);
    exit;
}
echo json_encode(gf_sbahn_cached($l, $o), $flags);
