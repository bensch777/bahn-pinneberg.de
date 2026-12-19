<?php
/**
 * Liefert die Daten des Nordbahn Monitors als JSON.
 *
 * URL: /api/data, /api/data?fuer=start (schlank, siehe nb_daten_start)
 *
 * Die Startseite bekommt den ersten Stand direkt im HTML und holt sich
 * hier alle paar Minuten einen frischen. Die Daten stammen aus dem letzten
 * Push von n8n (siehe push.php); ohne Push ist received_at null.
 * Eine Minute Browser-Cache reicht, n8n liefert ohnehin nur alle fuenf.
 */

require __DIR__ . '/../inc/store.php';
require_once __DIR__ . '/../inc/render.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: public, max-age=20');
header('X-Robots-Tag: noindex');

$data = nb_wichtig_markieren(nordbahn_dataset());
// ?fuer=start: nur, was die Startseite zum Nachladen braucht (nb_daten_start), sonst alles
if (($_GET['fuer'] ?? '') === 'start') {
    $data = nb_daten_start($data);
}
echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
