<?php
/**
 * Frueher eine eigene Meldungsseite, seit der Chronik ein Filter unter /aktuell/.
 * Dauerhafte Weiterleitung, damit Lesezeichen, geteilte Links und Suchmaschinen
 * ankommen; ein Anker (#em-123) bleibt im Browser erhalten.
 */

require __DIR__ . '/../inc/store.php';

header('Location: ' . nordbahn_site_url() . '/aktuell/?zeige=stoerungen', true, 301);
header('Cache-Control: public, max-age=86400');
