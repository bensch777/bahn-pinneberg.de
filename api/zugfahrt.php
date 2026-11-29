<?php
/**
 * Puenktlichkeit einer Fahrt als JSON, fuer die aufgeklappte Fahrt der Startseite.
 *
 * URL: /api/zugfahrt?station=APD&dir=hin&zug=81817
 *
 * station ist der Bahnhof, an dem die Fahrt im Zuglog steht: hin der
 * Heimatbahnhof, rueck der Hamburger Startbahnhof (AH, AA, ADF; siehe
 * zl_station). DB-Regio-Zuege haben statt der Zugnummer "Linie Planzeit"
 * (z. B. "RE70 07:12"). Gezaehlt werden die juengsten ZL_FAHRT_N Fahrten
 * (inc/zuglog.php, zl_fahrt); unter NB_ZUGLOG_MIN_TAGE Fahrten kommt
 * fahrt=null.
 */

require_once __DIR__ . '/../inc/store.php';
require_once __DIR__ . '/../inc/zuglog.php';

header('Content-Type: application/json; charset=utf-8');
header('X-Robots-Tag: noindex');
header('Cache-Control: public, max-age=600');
$flags = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;

$station = strtoupper(trim((string) ($_GET['station'] ?? '')));
$dir = (string) ($_GET['dir'] ?? '');
$zug = trim((string) ($_GET['zug'] ?? ''));
$stationOk = isset(NORDBAHN_BAHNHOEFE[$station]) || in_array($station, ZL_FAHRT_STATIONEN, true);
if (!$stationOk || !in_array($dir, ['hin', 'rueck'], true) || !preg_match('/^[A-Za-z0-9]{1,8}( ?[0-9]{1,3})?( [0-9]{2}:[0-9]{2})?$/', $zug)) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'station, dir (hin/rueck) und zug angeben.'], $flags);
    exit;
}
echo json_encode(['ok' => true, 'station' => $station, 'dir' => $dir, 'zug' => $zug, 'fahrt' => zl_fahrt($station, $dir, $zug)], $flags);
