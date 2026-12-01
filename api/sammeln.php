<?php
/**
 * Sammellauf fuer die Statistik: baut die Abfahrten aller zwoelf
 * Heimatbahnhoefe, damit das Zuglog jeden Bahnhof lueckenlos kennt und nicht
 * nur die Zeiten, in denen jemand ihn offen hat.
 *
 * URL: /api/sammeln (POST), Header X-Nordbahn-Token wie bei api/push.
 *
 * Der n8n-Workflow "Nordbahn Dashboard Push" ruft den Endpunkt nach dem Push
 * alle zwei Minuten auf. Jeder Bahnhof laeuft durch abf_cached: was ein Besucher
 * in der letzten Minute schon geholt hat, wird nicht neu gefragt. Die Tafeln von
 * Hbf, Altona und Dammtor (dazu Pinneberg, Elmshorn) holt ein Lauf nur einmal
 * (abf_tafel_memo), also hoechstens 15 statt 48 Tafeln. Zugauskuenfte sind je
 * Zug fuenf Minuten gecacht und fuer alle Bahnhoefe dieselben. Die Tafeln holt
 * der Lauf vorab alle gleichzeitig, mit laengerem Timeout (abf_timeout).
 *
 * In ZL_SAMMELN_PAUSE (nachts) ruht der Lauf, und es laeuft immer nur einer.
 * Die Antwort nennt Dauer, abgefragte Tafeln und den Stand je Bahnhof.
 */

require __DIR__ . '/../inc/store.php';
require_once __DIR__ . '/../inc/zuglog.php';
if (!defined('NORDBAHN_ABF_LIB')) {
    define('NORDBAHN_ABF_LIB', true);
}
require_once __DIR__ . '/abfahrten.php';

/** Antwortet als JSON und beendet das Skript. */
function sammeln_antwort($status, array $body)
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Robots-Tag: noindex');
    echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    header('Allow: POST');
    sammeln_antwort(405, ['ok' => false, 'error' => 'Nur POST.']);
}

$expected = (string) (nordbahn_config()['NORDBAHN_PUSH_TOKEN'] ?? '');
if ($expected === '') {
    sammeln_antwort(503, ['ok' => false, 'error' => 'NORDBAHN_PUSH_TOKEN ist in config.php nicht gesetzt.']);
}
$given = (string) ($_SERVER['HTTP_X_NORDBAHN_TOKEN'] ?? '');
if ($given === '' || !hash_equals($expected, $given)) {
    sammeln_antwort(403, ['ok' => false, 'error' => 'Token fehlt oder passt nicht.']);
}

if (zl_sammeln_pause()) {
    sammeln_antwort(200, ['ok' => true, 'pause' => true]);
}

if (!is_dir(NORDBAHN_CACHE_DIR)) {
    @mkdir(NORDBAHN_CACHE_DIR, 0775, true);
}
$lock = @fopen(NORDBAHN_CACHE_DIR . '/sammeln.lock', 'c');
if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
    sammeln_antwort(200, ['ok' => true, 'laeuft_schon' => true]);
}

ignore_user_abort(true);
set_time_limit(240);
$start = microtime(true);
abf_tafel_memo(true);
abf_timeout(true); // niemand wartet auf die Antwort: ein langsamer Monitor darf laenger brauchen
// Alle noetigen Tafeln auf einmal holen statt Bahnhof fuer Bahnhof: antwortet der Monitor
// langsam, dauert der Lauf so einmal die Wartezeit statt zwoelfmal
$vorladen = [];
foreach (array_keys(NORDBAHN_BAHNHOEFE) as $bhf) {
    $c = nordbahn_read_json(abf_cache_datei($bhf));
    if (is_array($c) && isset($c['fetched_at']) && time() - strtotime($c['fetched_at']) < ABF_TTL) {
        continue; // abf_cached fragt hier gar nicht
    }
    $vorladen = array_merge($vorladen, [$bhf], array_keys(ABF_STADT), [ABF_DAMMTOR], array_keys(abf_startbahnhoefe($bhf)));
}
if ($vorladen) {
    abf_tafeln_holen(array_map('abf_url', array_unique($vorladen)));
}
$bahnhoefe = [];
foreach (array_keys(NORDBAHN_BAHNHOEFE) as $bhf) {
    $r = abf_cached($bhf);
    $bahnhoefe[$bhf] = ['ok' => !empty($r['ok']), 'stand' => $r['fetched_at'] ?? null];
}
$abfragen = abf_tafel_abfragen();
abf_tafel_memo(false);
flock($lock, LOCK_UN);
fclose($lock);

sammeln_antwort(200, [
    'ok'        => count(array_filter($bahnhoefe, function ($b) { return $b['ok']; })) === count($bahnhoefe),
    'dauer_s'   => round(microtime(true) - $start, 1),
    'tafeln'    => $abfragen,
    'bahnhoefe' => $bahnhoefe,
]);
