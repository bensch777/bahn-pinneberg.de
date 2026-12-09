<?php
/**
 * Tests fuer inc/geofox.php (HVV-Schnittstelle): Signatur, Anfrage, Abfahrten,
 * Meldungen, Statusregel, Cache und Darstellung. Die Fixtures spiegeln das
 * Format, von dem die Entwicklung ausgeht; mit echten Antworten abgleichen.
 */

function test_geofox_signatur_bekannter_vektor()
{
    // HMAC-SHA1("The quick brown fox jumps over the lazy dog", "key") = de7c9b85b8b78aa6bc8a7a36f70a90701c9db4d9
    t_eq('3nybhbi3iqa8ino29wqQcBydtNk=', gf_signature('The quick brown fox jumps over the lazy dog', 'key'), 'Base64 des rohen HMAC-SHA1');
    $h = gf_headers('{}', t_gf_zugang());
    t_eq(true, in_array('geofox-auth-type: HmacSHA1', $h, true), 'auth-type');
    t_eq(true, in_array('geofox-auth-user: test', $h, true), 'auth-user');
    t_eq(true, (bool) preg_grep('/^geofox-auth-signature: [A-Za-z0-9+\/]+=*$/', $h), 'auth-signature');
}

function test_geofox_request_setzt_version_und_sprache()
{
    $calls = [];
    $fetch = t_gf_fetch(['init' => '{"returnCode":"OK","beginOfService":"2026-01-01"}'], $calls);
    $r = gf_request('init', [], $fetch, t_gf_zugang());
    t_eq('2026-01-01', $r['beginOfService'], 'Antwort durchgereicht');
    t_eq(59, $calls[0][1]['version'], 'Version aus dem Zugang');
    t_eq('de', $calls[0][1]['language'], 'Sprache');

    t_eq(null, gf_request('init', [], t_gf_fetch(['init' => '{"returnCode":"ERROR_TEXT","errorText":"kaputt"}']), t_gf_zugang()), 'Fehlercode wird null');
    t_eq(null, gf_request('init', [], t_gf_fetch(['init' => 'kein json']), t_gf_zugang()), 'kaputtes JSON wird null');
    t_eq(null, gf_request('init', [], t_gf_fetch([]), t_gf_zugang()), 'Netzfehler wird null');
}

function test_geofox_aus_ohne_zugang()
{
    t_eq(null, gf_zugang([]), 'ohne Konfiguration kein Zugang');
    t_eq(null, gf_zugang(['NORDBAHN_GEOFOX_USER' => 'x']), 'ohne Passwort kein Zugang');
    $z = gf_zugang(['NORDBAHN_GEOFOX_USER' => 'x', 'NORDBAHN_GEOFOX_PASSWORD' => 'y', 'NORDBAHN_GEOFOX_URL' => 'https://a.example/gti/public/', 'NORDBAHN_GEOFOX_VERSION' => '42']);
    t_eq('https://a.example/gti/public', $z['url'], 'URL ohne Schlussstrich');
    t_eq(42, $z['version'], 'Version aus der Konfiguration');
    t_eq('unknown', nb_status_s3(null)['level'], 'ohne Stand unbekannt');
    t_eq('S3-Lage unbekannt', nb_status_s3(['ok' => false, 's3' => null])['title'], 'kaputter Stand');
}

function test_s3_abfahrten_zeit_richtung_und_fenster()
{
    $now = t_now();
    $rows = [];
    for ($i = 0; $i < 8; $i++) {
        $rows[] = ['offset' => 5 + 10 * $i];
    }
    $rows[1]['delay'] = 300;
    $rows[2]['linie'] = 'S 5';
    $rows[3]['linie'] = 'RB61';
    $hbf = [['ziel' => 'Pinneberg', 'offset' => 3, 'platform' => 'Gleis 1 (S-Bahn)'], ['ziel' => 'Elbgaustraße', 'offset' => 6], ['ziel' => 'Pinneberg', 'offset' => 13, 'cancelled' => true, 'platform' => 'Gleis 14']];
    $calls = [];
    $fetch = t_gf_fetch(['departureList:Pinneberg' => t_gf_departures($rows), 'departureList:Hamburg Hbf' => t_gf_departures($hbf)], $calls);
    $r = gf_departures_s3($fetch, $now, t_gf_zugang());
    $ab = array_values(array_filter($r['liste'], function ($d) { return $d['ab'] === 'Pinneberg'; }));
    $hbfRows = array_values(array_filter($r['liste'], function ($d) { return $d['ab'] === 'Hamburg Hbf'; }));
    t_eq(6, count($ab), 'hoechstens sechs je Richtung, fremde Linien raus');
    t_eq('10:05', substr($ab[0]['zeit'], 11, 5), 'Planzeit aus timeOffset');
    t_eq(5, $ab[1]['delay_min'], 'delay in Sekunden wird Minuten');
    t_eq('10:20', substr($ab[1]['ist'], 11, 5), 'Istzeit mit Verspaetung');
    t_eq('1', $ab[0]['gleis'], 'Gleis ohne Wort');
    t_eq(['Pinneberg', 'Pinneberg'], array_column($hbfRows, 'ziel'), 'am Hbf nur Richtung Pinneberg');
    t_eq(true, $hbfRows[1]['ausfall'], 'Ausfall uebernommen');
    t_eq('14', $hbfRows[1]['gleis'], 'Gleis am Hbf');
    t_eq('1', $hbfRows[0]['gleis'], 'Zusatz "(S-Bahn)" entfernt');
    t_eq(['hin' => true, 'rueck' => true], $r['quellen'], 'beide Quellen');
    // Stationen wurden per checkName aufgeloest und gecacht
    t_eq(['checkName', 'departureList', 'checkName', 'departureList'], array_column($calls, 0), 'je Station erst checkName, dann departureList');
    t_eq(true, strpos($calls[1][1]['station']['id'] ?? '', 'Master:') === 0, 'departureList mit ID');
    $calls = [];
    gf_departures_s3(t_gf_fetch(['departureList:Pinneberg' => t_gf_departures($rows)], $calls), $now, t_gf_zugang());
    t_eq(['departureList', 'departureList', 'departureList'], array_column($calls, 0), 'Stationen aus dem Tagescache, kein checkName mehr; Hbf ohne Antwort wird ohne Linienfilter wiederholt');
    t_eq([['serviceID' => 'SBH:S3_SBH_SBAHNS']], $calls[0][1]['filter'], 'erste Anfrage nur die S3');
    t_eq(false, isset($calls[2][1]['filter']), 'Wiederholung ohne Linienfilter');
    t_eq(150, $calls[2][1]['maxList'], 'Wiederholung mit grosser Liste');
    // Filter angenommen, aber leer (z. B. abgelehnt mit OK ohne Zeilen): ungefiltert nachfragen
    $calls = [];
    $leerDannVoll = function ($method, $json) use (&$calls) {
        $body = json_decode($json, true);
        $calls[] = $body;
        if ($method !== 'departureList') {
            return null;
        }

        return isset($body['filter']) ? t_gf_departures([]) : t_gf_departures([['offset' => 3, 'ziel' => 'Pinneberg']]);
    };
    $r = gf_departures_s3($leerDannVoll, $now, t_gf_zugang());
    t_eq(4, count($calls), 'je Richtung gefiltert und ungefiltert');
    t_eq(2, count($r['liste']), 'Zeilen aus der ungefilterten Antwort');
    $calls = [];
    $r = gf_departures_s3(t_gf_fetch(['departureList:Pinneberg' => t_gf_departures($rows), 'departureList:Hamburg-Altona' => t_gf_departures([['ziel' => 'Pinneberg', 'offset' => 2]])], $calls), $now, t_gf_zugang(), 'altona');
    t_eq(['departureList', 'checkName', 'departureList'], array_column($calls, 0), 'neuer Stadtbahnhof: nur Altona wird aufgeloest');
    t_eq('Hamburg-Altona', $calls[2][1]['station']['name'], 'Rueckrichtung ab Altona');
    t_eq('Hamburg-Altona', end($r['liste'])['ab'], 'Abfahrtsort Altona');
    $calls = [];
    $r = gf_departures_s3(t_gf_fetch(['departureList:Pinneberg' => t_gf_departures($rows), 'departureList:Stadthausbrücke' => t_gf_departures([['ziel' => 'Pinneberg', 'offset' => 4]])], $calls), $now, t_gf_zugang(), 'stadthausbruecke');
    t_eq('Stadthausbrücke', end($r['liste'])['ab'], 'Abfahrtsort Stadthausbruecke');
    t_eq(['altona', 'stadthausbruecke', 'jungfernstieg', 'hbf'], array_keys(GF_STADT), 'Stadtbahnhoefe in Fahrtrichtung');

    t_eq(null, gf_departures_s3(t_gf_fetch([]), $now, t_gf_zugang()), 'beide Quellen tot');
}

function test_s3_status_stufen()
{
    $ok = [];
    for ($i = 0; $i < 12; $i++) {
        $ok[] = ['ausfall' => false, 'delay_min' => 0];
    }
    t_eq(['level' => 'ok', 'title' => 'S3 fährt planmäßig', 'detail' => ''], gf_status($ok), 'alles puenktlich');

    $einer = $ok;
    $einer[0]['ausfall'] = true;
    t_eq(['level' => 'ok', 'title' => 'S3 fährt weitgehend planmäßig', 'detail' => '1 von 12 Zügen (8 %): 1 Ausfall'], gf_status($einer), 'ein Ausfall faerbt nicht');

    $klein = $ok;
    $klein[3]['delay_min'] = 5;
    t_eq(['level' => 'ok', 'title' => 'S3 fährt weitgehend planmäßig', 'detail' => '1 von 12 Zügen (8 %): Verspätungen bis 5 Min'], gf_status($klein), 'eine kleine Verspaetung faerbt nicht');

    $viertel = $ok;
    $viertel[0]['delay_min'] = 6;
    $viertel[1]['delay_min'] = 7;
    $viertel[2]['delay_min'] = 8;
    t_eq('ok', gf_status($viertel)['level'], 'ein Viertel leicht verspaetet bleibt gruen');

    $gross = $ok;
    $gross[0]['delay_min'] = 15;
    t_eq(['level' => 'warn', 'title' => 'S3 beeinträchtigt', 'detail' => '1 von 12 Zügen (8 %): Verspätungen bis 15 Min'], gf_status($gross), 'eine grosse Verspaetung');

    $zwei = $ok;
    $zwei[0]['ausfall'] = true;
    $zwei[5]['ausfall'] = true;
    t_eq(['level' => 'warn', 'title' => 'S3 beeinträchtigt', 'detail' => '2 von 12 Zügen (17 %): 2 Ausfälle'], gf_status($zwei), 'zwei Ausfaelle');

    $drittel = $ok;
    for ($i = 0; $i < 5; $i++) {
        $drittel[$i]['delay_min'] = 6;
    }
    t_eq(['level' => 'warn', 'title' => 'S3 beeinträchtigt', 'detail' => '5 von 12 Zügen (42 %): Verspätungen bis 6 Min'], gf_status($drittel), 'mehr als ein Drittel betroffen');

    $viele = $ok;
    $viele[0]['ausfall'] = true;
    $viele[1]['ausfall'] = true;
    for ($i = 2; $i < 8; $i++) {
        $viele[$i]['delay_min'] = 7;
    }
    t_eq(['level' => 'alert', 'title' => 'S3 gestört', 'detail' => '8 von 12 Zügen (67 %): 2 Ausfälle, Verspätungen bis 7 Min'], gf_status($viele), 'zwei Drittel betroffen');

    t_eq(['level' => 'ok', 'title' => 'S3: keine Abfahrten gemeldet', 'detail' => ''], gf_status([]), 'nachts ohne Abfahrten');
}

function test_s3_meldung_normalisierung()
{
    $now = t_now();
    $fetch = t_gf_fetch(['getAnnouncements' => t_gf_announcements([
        ['id' => 'B', 'summary' => 'S3: <b>Bauarbeiten</b>', 'description' => '<p>Wegen <b>Bauarbeiten</b> zwischen Pinneberg &amp; Elmshorn<br>fahren Busse.</p><p>Bitte Zeit einplanen.</p>', 'planned' => true, 'begin' => '2026-10-17T22:00:00.000+02:00', 'end' => '2026-10-20T04:00:00.000+02:00', 'lines' => ['S 3']],
        ['id' => 'U', 'summary' => 'S3: Signalstörung', 'planned' => false, 'begin' => '2026-10-15T09:30:00.000+02:00', 'end' => '2026-10-15T12:00:00.000+02:00', 'lines' => ['S3', 'RB 61']],
        ['id' => 'F', 'summary' => 'S1: Nur S1', 'planned' => false, 'lines' => ['S1']],
        ['id' => 'P', 'summary' => 'Ersatzverkehr laeuft', 'planned' => true, 'begin' => '2026-10-15T05:00:00.000+02:00', 'end' => '2026-10-15T23:00:00.000+02:00', 'lines' => ['RB71']],
        ['id' => 'A', 'summary' => 'S3: Alt', 'planned' => false, 'begin' => '2026-10-14T05:00:00.000+02:00', 'end' => '2026-10-14T08:00:00.000+02:00'],
        ['id' => 'S', 'summary' => 'Derzeit Verspätungen und Ausfälle auf der S1.', 'planned' => false, 'begin' => '2026-10-15T09:40:00.000+02:00', 'end' => '2026-10-15T13:00:00.000+02:00', 'lines' => ['S1', 'S3']],
        ['id' => 'T', 'summary' => 'Signalstörung in Altona', 'planned' => false, 'begin' => '2026-10-15T09:45:00.000+02:00', 'end' => '2026-10-15T13:00:00.000+02:00'],
        ['id' => 'L', 'summary' => 'Pinneberg: Aufzug zu Gleis 1 defekt', 'planned' => false, 'begin' => '2026-10-15T05:00:00.000+02:00', 'end' => '2026-10-16T08:00:00.000+02:00', 'lines' => ['S3']],
        ['id' => 'O', 'summary' => 'Ohne Linie', 'planned' => false, 'lines' => []],
    ])]);
    $m = gf_announcements($fetch, $now, GF_LINIEN, t_gf_zugang());
    t_eq(['U', 'P', 'B', 'A'], array_column($m, 'id'), 'fremde Linie, Aufzug, ohne Linie und S3 ohne Nennung im Titel raus; aktive ungeplante, aktive geplante, dann nach Beginn absteigend');
    $bodies = [];
    gf_announcements(t_gf_fetch(['getAnnouncements' => t_gf_announcements([])], $bodies), $now, GF_LINIEN, t_gf_zugang());
    t_eq('2026-10-15T09:00:00.000+0200', $bodies[0][1]['timeRange']['begin'], 'Zeitraum im Format der GTI');
    $b = $m[2];
    t_eq('S3: Bauarbeiten', $b['titel'], 'HTML im Titel entfernt');
    t_eq("Wegen Bauarbeiten zwischen Pinneberg & Elmshorn\nfahren Busse.\nBitte Zeit einplanen.", $b['text'], 'Text ohne HTML, Umbrueche bleiben');
    t_eq(true, $b['geplant'], 'geplant');
    t_eq(false, $b['aktiv'], 'noch nicht gueltig');
    t_eq('2026-10-17T20:00:00Z', $b['von'], 'Beginn in UTC');
    t_eq('2026-10-20T02:00:00Z', $b['bis'], 'Ende in UTC');
    t_eq(['S3'], $b['linien'], 'Linienname ohne Leerzeichen');
    t_eq(['S3', 'RB61'], $m[0]['linien'], 'mehrere Linien');
    t_eq(true, $m[0]['aktiv'], 'jetzt gueltig');
    t_eq('2026-10-15T05:00:00Z', $m[0]['stand'], 'Stand als UTC');
    t_eq(null, gf_announcements(t_gf_fetch([]), $now, GF_LINIEN, t_gf_zugang()), 'Netzfehler wird null');

    // Lehnt die GTI den Zeitraum ab, kommt die naechste Anfrageform dran
    $bodies = [];
    $stur = function ($method, $json) use (&$bodies) {
        $body = json_decode($json, true);
        $bodies[] = $body;
        if (isset($body['timeRange'])) {
            return '{"returnCode":"ERROR_TEXT","errorText":"timeRange"}';
        }

        return t_gf_announcements([['id' => 'X', 'summary' => 'S3 geht', 'lines' => ['S3']]]);
    };
    $m = gf_announcements($stur, $now, GF_LINIEN, t_gf_zugang());
    t_eq(['X'], array_column($m, 'id'), 'zweite Anfrageform liefert');
    t_eq(2, count($bodies), 'nur bis zur ersten brauchbaren Antwort');
    t_eq(['S3', 'RB60', 'RB61', 'RB71'], $bodies[1]['names'], 'zweite Form nur mit Linien');
}

function test_s3_cache_und_stale()
{
    $now = t_now();
    $antworten = ['departureList:Pinneberg' => t_gf_departures([['offset' => 4]]), 'departureList:Hamburg Hbf' => t_gf_departures([['ziel' => 'Pinneberg', 'offset' => 9]]), 'getAnnouncements' => t_gf_announcements([])];
    $r = gf_cached(t_gf_fetch($antworten), $now, t_gf_zugang());
    t_eq(true, $r['ok'], 'Stand gebaut');
    t_eq('ok', $r['s3']['level'], 'Status im Stand');
    t_eq(2, count($r['s3']['abfahrten']), 'beide Richtungen');
    t_eq(['hin' => true, 'rueck' => true, 'meldungen' => true], $r['quellen'], 'Quellen');
    t_eq(true, is_array(nordbahn_read_json(GF_CACHE)), 'Cache geschrieben');

    $ts = $now->getTimestamp();
    t_eq(false, nordbahn_sofort_liefern($r, GF_TTL, GF_STALE_TTL, $ts + 30), 'frisch: normal liefern');
    t_eq(true, nordbahn_sofort_liefern($r, GF_TTL, GF_STALE_TTL, $ts + 90), 'alt: sofort liefern und erneuern');
    t_eq(false, nordbahn_sofort_liefern($r, GF_TTL, GF_STALE_TTL, $ts + 181), 'zu alt: neu holen');

    $spaeter = (clone $now)->modify('+10 minutes');
    $r2 = gf_cached(t_gf_fetch([]), $spaeter, t_gf_zugang());
    t_eq(false, $r2['ok'], 'Netzfehler: alter Stand mit ok=false');
    t_eq(2, count($r2['s3']['abfahrten']), 'alter Inhalt bleibt');

    $r3 = gf_cached(t_gf_fetch(['departureList:Pinneberg' => t_gf_departures([]), 'getAnnouncements' => t_gf_announcements([])]), $spaeter, t_gf_zugang());
    t_eq(true, $r3['ok'], 'eine Richtung reicht');
    t_eq(['hin' => true, 'rueck' => false, 'meldungen' => true], $r3['quellen'], 'Hbf als fehlend markiert');
    t_eq('S3: keine Abfahrten gemeldet', $r3['s3']['title'], 'keine Abfahrten');
    t_eq(['id' => 'hbf', 'name' => 'Hamburg Hbf', 'kurz' => 'Hbf'], $r3['stadt'], 'Stadtbahnhof im Stand');

    // Anderer Stadtbahnhof: eigener Cache, Meldungen aus dem geteilten Cache ohne neuen Aufruf
    $calls = [];
    $r4 = gf_cached(t_gf_fetch(['departureList:Pinneberg' => t_gf_departures([['offset' => 4]]), 'departureList:Hamburg-Altona' => t_gf_departures([['ziel' => 'Pinneberg', 'offset' => 7]])], $calls), $spaeter, t_gf_zugang(), 'altona');
    t_eq('altona', $r4['stadt']['id'], 'Stand fuer Altona');
    t_eq(false, in_array('getAnnouncements', array_column($calls, 0), true), 'Meldungen kommen aus dem geteilten Cache');
    t_eq(true, is_array(nordbahn_read_json(gf_cache_file('altona'))), 'eigene Cache-Datei');
    t_eq('hbf', nordbahn_read_json(GF_CACHE)['stadt']['id'], 'Standard-Cache unveraendert');
}

function test_geofox_diagnose_ohne_zugangsdaten()
{
    $calls = [];
    $fetchRoh = function ($method, $json) use (&$calls) {
        $calls[] = $method;
        if ($method === 'init') {
            return ['status' => 200, 'body' => '{"returnCode":"OK","version":59}'];
        }
        if ($method === 'checkName') {
            return ['status' => 403, 'body' => 'Forbidden'];
        }
        if ($method === 'departureList') {
            $j = json_decode(t_gf_departures([['offset' => 4]]), true);
            $j['departures'][0]['serviceId'] = 86296;
            $j['departures'][0]['line']['id'] = 'SBH:S3_SBH_SBAHNS';

            return ['status' => 200, 'body' => json_encode($j)];
        }
        if ($method === 'departureCourse') {
            return ['status' => 200, 'body' => '{"returnCode":"OK","courseElements":[]}'];
        }

        return ['status' => 0, 'body' => ''];
    };
    $d = gf_diagnose(t_gf_zugang(), t_now(), $fetchRoh);
    t_eq('https://gti.example/gti/public', $d['url'], 'Adresse');
    t_eq(['init', 'checkName', 'checkName', 'checkName', 'checkName', 'checkName', 'departureList', 'departureList', 'departureList', 'departureList', 'getAnnouncements', 'getAnnouncements', 'getAnnouncements', 'departureCourse'], $calls, 'alle Methoden, Meldungen in drei Formen, Zuglauf der ersten S3, RE ab Elmshorn gefiltert und ungefiltert');
    $kurs = $d['aufrufe']['departureCourse erste S3 ab Pinneberg'];
    t_eq(86296, $kurs['anfrage']['serviceId'], 'Zuglauf zur ersten S3');
    t_eq('SBH:S3_SBH_SBAHNS', $kurs['anfrage']['lineKey'], 'Linienschluessel');
    t_eq('2026-10-15T10:04:00.000+0200', $kurs['anfrage']['time'], 'Abfahrtszeit');
    t_eq(['returnCode' => 'OK', 'version' => 59], $d['aufrufe']['init']['antwort'], 'dekodierte Antwort');
    t_eq(403, $d['aufrufe']['checkName Pinneberg']['status'], 'HTTP-Status');
    t_eq('Forbidden', $d['aufrufe']['checkName Pinneberg']['antwort'], 'Rohtext bei Nicht-JSON');
    t_eq(59, $d['aufrufe']['departureList Pinneberg gefiltert']['anfrage']['version'], 'Anfrage mit Version');
    t_eq(false, strpos(json_encode($d), 'geheim') !== false, 'Passwort erscheint nicht');
}

function test_lage_markdown_s3()
{
    $now = t_now()->getTimestamp();
    $gf = ['ok' => true, 'fetched_at' => '2026-10-15T09:59:00+02:00', 'stadt' => ['id' => 'hbf', 'name' => 'Hamburg Hbf', 'kurz' => 'Hbf'], 's3' => ['level' => 'warn', 'title' => 'S3 beeinträchtigt', 'detail' => '1 von 2 Zügen (50 %): 1 Ausfall',
        'abfahrten' => [['zeit' => '2026-10-15T10:07:00+02:00', 'ist' => '2026-10-15T10:07:00+02:00', 'linie' => 'S3', 'ziel' => 'Stade', 'ab' => 'Pinneberg', 'delay_min' => 0, 'ausfall' => false, 'gleis' => '1'], ['zeit' => '2026-10-15T10:11:00+02:00', 'ist' => '2026-10-15T10:11:00+02:00', 'linie' => 'S3', 'ziel' => 'Pinneberg', 'ab' => 'Hamburg Hbf', 'delay_min' => 0, 'ausfall' => true, 'gleis' => '14']],
        'meldungen' => [['id' => 'B', 'titel' => 'S3: Bauarbeiten', 'text' => 'Busse fahren.', 'geplant' => true, 'aktiv' => true, 'von' => '2026-10-15T03:00:00Z', 'bis' => '2026-10-17T02:00:00Z', 'linien' => ['S3'], 'stand' => '']]]];
    $data = ['received_at' => '2026-10-15T07:58:00Z', 'stoerungen' => [], 'eilmeldungen_live' => [], 'eilmeldungen' => [], 'stoerungen_verlauf' => []];
    $md = nb_lage_md($data, null, 'APD', $now, $gf);
    t_contains('- S3 Pinneberg – Hamburg: S3 beeinträchtigt (1 von 2 Zügen (50 %): 1 Ausfall)', $md, 'Zeile in der Uebersicht');
    t_contains("## S3 zwischen Pinneberg und Hamburg (HVV)\n\n### S3 ab Pinneberg → Hamburg\n\n- 10:07 Uhr: S3 nach Stade. Gleis 1.\n", $md, 'Abfahrt ab Pinneberg');
    t_contains('- 10:11 Uhr: S3 nach Pinneberg, fällt aus. Gleis 14.', $md, 'Ausfall am Hbf');
    t_contains('- geplant, bis 17.10., 04:00 Uhr (S3): S3: Bauarbeiten. Busse fahren.', $md, 'Meldung');
    t_contains('hvv.de über die Geofox-Schnittstelle', $md, 'Quelle');
    $ohne = nb_lage_md($data, null, 'APD', $now);
    t_eq(false, strpos($ohne, 'S3 zwischen') !== false, 'ohne Geofox kein Abschnitt');
    t_eq(false, strpos($ohne, 'hvv.de') !== false, 'ohne Geofox keine Quelle');
}

function test_render_s3_html()
{
    $now = t_now()->getTimestamp();
    $liste = [['zeit' => '2026-10-15T10:07:00+02:00', 'ist' => '2026-10-15T10:12:00+02:00', 'linie' => 'S3', 'ziel' => 'Stade', 'ab' => 'Pinneberg', 'delay_min' => 5, 'ausfall' => false, 'gleis' => '1'],
        ['zeit' => '2026-10-15T10:17:00+02:00', 'ist' => '2026-10-15T10:17:00+02:00', 'linie' => 'S3', 'ziel' => 'Stade', 'ab' => 'Pinneberg', 'delay_min' => 0, 'ausfall' => true, 'gleis' => ''],
        ['zeit' => '2026-10-15T10:11:00+02:00', 'ist' => '2026-10-15T10:11:00+02:00', 'linie' => 'S3', 'ziel' => 'Pinneberg', 'ab' => 'Hamburg Hbf', 'delay_min' => 0, 'ausfall' => false, 'gleis' => '14']];
    $html = nb_render_s3_abfahrten($liste);
    t_contains('<li class="dep dep--late dep--next"><span class="dep__dot"></span><div class="dep__time"><span class="dep__ist">10:12 Uhr</span><small class="dep__plan"><s>10:07 Uhr</s>&nbsp;<b>+5</b></small></div><div class="dep__line"><span class="linie linie--s3">S3</span></div><div class="dep__dest"><span class="dep__ziel">Stade</span></div><div class="dep__platform">Gl. 1</div></li>', $html, 'verspaetete Abfahrt mit Gleisspalte');
    t_contains('<li class="dep dep--cancelled"><span class="dep__dot"></span><div class="dep__time">10:17 Uhr<small>fällt aus</small></div>', $html, 'Ausfall');
    t_eq(false, strpos($html, 'Pinneberg</span>') !== false, 'Hbf-Zeilen nicht auf der Startseite');
    t_contains('Keine S3-Abfahrt in den nächsten 60 Minuten gemeldet.', nb_render_s3_abfahrten([]), 'leer');

    $m = [['id' => 'U', 'titel' => 'S3: Signalstörung', 'text' => 'Es kommt zu Ausfällen.', 'geplant' => false, 'aktiv' => true, 'von' => '2026-10-15T07:30:00Z', 'bis' => '2026-10-15T10:00:00Z', 'linien' => ['S3', 'RB61'], 'stand' => ''],
        ['id' => 'B', 'titel' => 'Bauarbeiten', 'text' => '', 'geplant' => true, 'aktiv' => false, 'von' => '2026-10-17T20:00:00Z', 'bis' => '2026-10-20T02:00:00Z', 'linien' => ['S3'], 'stand' => '']];
    $hvv = nb_ch_hvv([], $m, $now);
    t_eq(['hvv-U'], array_column($hvv, 'anker'), 'aktuelle ungeplante Meldung, geplante nicht');
    t_eq(['HVV · S3, RB61', 'Aktiv bis 12:00', 'Es kommt zu Ausfällen.'], [$hvv[0]['quelle'], $hvv[0]['badge'], $hvv[0]['text']], 'Quelle, Status, Text');
    $hbf = nb_render_s3_abfahrten($liste, 'Hamburg Hbf');
    t_contains('<span class="dep__ziel">Pinneberg</span></div><div class="dep__platform">Gl. 14</div>', $hbf, 'Rueckrichtung ab Hbf');
}

function test_s3_meldungen_echte_antwort_korridor()
{
    // Echte Antwort von getAnnouncements (names S3, RB61, RB71) vom 20.10.2026
    $roh = file_get_contents(__DIR__ . '/../fixtures-geofox-meldungen.json');
    $now = new DateTime('2026-10-20 15:19:00', new DateTimeZone('Europe/Berlin'));
    $m = gf_announcements(t_gf_fetch(['getAnnouncements' => $roh]), $now, GF_LINIEN, t_gf_zugang());
    t_eq(['12.10-25.10. Fahrplanänderungen und Ersatzverkehr', '26.10.-02.11. alle Züge fahren ab/bis Altona, EV'], array_column($m, 'titel'), 'nur Nordbahn-Meldungen; S3 bei Stade/Neugraben, Aufzuege und Erreichbarkeit raus');
    t_eq(true, $m[0]['aktiv'], 'laufende Bauarbeiten aktiv');
    t_eq(true, $m[0]['geplant'], 'geplant');
    t_eq(['RB60', 'RB61', 'RB71'], array_values(array_intersect($m[0]['linien'], GF_LINIEN)), 'Linien aus locations');
    t_eq('2026-10-11T22:00:00Z', $m[0]['von'], 'Beginn aus validities mit +0200');
    t_eq(true, strpos($m[0]['link'], 'https://www.nordbahn.de/') === 0, 'Link zur Meldung');
    t_eq(false, $m[1]['aktiv'], 'Altona-Sperrung noch nicht gueltig');
}

function test_s3_station_norm_und_korridor()
{
    t_eq('hauptbahnhof', gf_station_norm('Hamburg Hbf'), 'Hbf');
    t_eq('altona', gf_station_norm('Hamburg-Altona'), 'Altona');
    t_eq('elbgaustrasse', gf_station_norm('Elbgaustraße'), 'Umlaut und ß');
    t_eq('jungfernstieg', gf_station_norm('Jungfernstieg'), 'Jungfernstieg');
    t_eq('stadthausbruecke', gf_station_norm('Stadthausbrücke'), 'Stadthausbruecke');
    $raw = ['summary' => 'S3/S5: Bauarbeiten', 'locations' => [
        ['line' => ['name' => 'S3'], 'begin' => ['name' => 'Stade'], 'end' => ['name' => 'Pinneberg']],
        ['line' => ['name' => 'S5'], 'begin' => ['name' => 'Elbgaustraße'], 'end' => ['name' => 'Elbgaustraße']],
    ]];
    t_eq(['S3', 'S5'], gf_meldung_linien($raw), 'S3 ueber die ganze Linie zaehlt');
    $raw['locations'][0]['end']['name'] = 'Neugraben';
    t_eq(['S5'], gf_meldung_linien($raw), 'S3 nur suedlich der Elbe zaehlt nicht');
}

function test_s3_meldung_zaehlt_nur_mit_s3_im_titel()
{
    // Der HVV haengt Meldungen an alle Linien des Abschnitts: eine S1-Meldung traegt dann auch die S3
    $tunnel = function ($linie) {
        return ['line' => ['name' => $linie], 'begin' => ['name' => 'Hamburg-Altona'], 'end' => ['name' => 'Hamburg Hbf']];
    };
    $orte = [$tunnel('S1'), $tunnel('S3')];
    t_eq(['S1'], gf_meldung_linien(['summary' => 'Derzeit Verspätungen und Ausfälle auf der S1.', 'locations' => $orte]), 'S1-Meldung an der S3: die S3 zaehlt nicht');
    t_eq(['S1', 'S3'], gf_meldung_linien(['summary' => 'Derzeit Verspätungen und Ausfälle auf der S1 und S3.', 'locations' => $orte]), 'Titel nennt beide Linien');
    foreach (['S3: Signalstörung', 'S 3: Signalstörung', 'S2/S3/S5: Weichenstörung', 'Verspätungen auf der S3.', '<b>S3</b>: Verspätungen', 'Linien S1,S3 betroffen', 'S&nbsp;3 verspätet'] as $titel) {
        t_eq(['S3'], gf_meldung_linien(['summary' => $titel, 'locations' => [$tunnel('S3')]]), 'S3 im Titel: ' . $titel);
    }
    foreach (['S31: Ausfälle', 'S1: Ausfälle', 'Signalstörung in Altona', 'RS3 fährt nicht', 'Gleis 3 gesperrt', ''] as $titel) {
        t_eq([], gf_meldung_linien(['summary' => $titel, 'locations' => [$tunnel('S3')]]), 'keine S3 im Titel: ' . $titel);
    }
    t_eq([], gf_meldung_linien(['locations' => [$tunnel('S3')]]), 'ohne Titel zaehlt die S3 nicht');
    t_eq([], gf_meldung_linien(['summary' => ['S3'], 'locations' => [$tunnel('S3')]]), 'Titel ist kein Text');
    // Ohne locations aus lines[]: gleiche Regel, Schreibweise "S 3" eingeschlossen
    t_eq(['S1', 'RB61'], gf_meldung_linien(['summary' => 'S1 gestört', 'lines' => [['name' => 'S1'], ['name' => 'S 3'], 'RB 61']]), 'lines[]: S3 ohne Nennung raus, andere Linien bleiben');
    t_eq(['S1', 'S3', 'RB61'], gf_meldung_linien(['summary' => 'S1 und S3 gestört', 'lines' => [['name' => 'S1'], ['name' => 'S 3'], 'RB 61']]), 'lines[]: S3 mit Nennung bleibt');
    // RB60, RB61 und RB71: der Titel nennt die Linie fast nie, dort gilt die Zuordnung des HVV
    $rb = ['line' => ['name' => 'RB61'], 'begin' => ['name' => 'Itzehoe'], 'end' => ['name' => 'Hamburg Hbf']];
    t_eq(['RB61'], gf_meldung_linien(['summary' => '12.10-25.10. Fahrplanänderungen und Ersatzverkehr', 'locations' => [$rb, $tunnel('S3')]]), 'Nordbahn-Meldung ohne Linie im Titel bleibt, die S3 daran nicht');

    // In der Liste: die S1-Meldung faellt ganz weg, eine Meldung mit S3 im Titel bleibt
    $fetch = t_gf_fetch(['getAnnouncements' => t_gf_announcements([
        ['id' => 'S1', 'summary' => 'Derzeit Verspätungen und Ausfälle auf der S1.', 'planned' => false, 'lines' => ['S1', 'S3']],
        ['id' => 'S3', 'summary' => 'Derzeit Verspätungen und Ausfälle auf der S3.', 'planned' => false, 'lines' => ['S1', 'S3']],
    ])]);
    $m = gf_announcements($fetch, t_now(), GF_LINIEN, t_gf_zugang());
    t_eq(['S3'], array_column($m, 'id'), 'nur die Meldung, deren Titel die S3 nennt');
    t_eq(['S1', 'S3'], $m[0]['linien'], 'Linien der verbliebenen Meldung');
}

function test_s3_karte_richtet_sich_nur_nach_abfahrten()
{
    // Aktive ungeplante HVV-Meldung zur S3, aber alle Zuege puenktlich: Karte bleibt gruen
    $meldung = [['id' => 'U', 'summary' => 'S3: Signalstörung Eidelstedt', 'planned' => false, 'begin' => '2026-10-15T09:30:00.000+02:00', 'end' => '2026-10-15T12:00:00.000+02:00']];
    $puenktlich = ['departureList:Pinneberg' => t_gf_departures([['offset' => 4], ['offset' => 14]]), 'departureList:Hamburg Hbf' => t_gf_departures([['ziel' => 'Pinneberg', 'offset' => 9]]), 'getAnnouncements' => t_gf_announcements($meldung)];
    $r = gf_build(t_gf_fetch($puenktlich), t_now(), t_gf_zugang());
    t_eq(['level' => 'ok', 'title' => 'S3 fährt planmäßig', 'detail' => ''], array_intersect_key($r['s3'], ['level' => 1, 'title' => 1, 'detail' => 1]), 'Meldung faerbt die Karte nicht');
    t_eq(['U'], array_column($r['s3']['meldungen'], 'id'), 'die Meldung steht weiter in der Liste');
    t_eq(true, $r['s3']['meldungen'][0]['aktiv'] && !$r['s3']['meldungen'][0]['geplant'], 'aktiv und ungeplant');
    $liste = nb_chronik_items(['stoerungen' => [], 'eilmeldungen_live' => [], 'eilmeldungen' => [], 'stoerungen_verlauf' => []], [], $r['s3']['meldungen'], null, t_now()->getTimestamp());
    t_eq(['hvv'], array_column($liste, 'art'), 'und in der Chronik');
    t_eq(['U'], array_keys(nordbahn_read_json(GF_HVV_LOG) ?? []), 'Logbuch der HVV-Meldungen fortgeschrieben');
}

function test_s3_abfahrten_echte_antwort()
{
    $roh = json_decode(file_get_contents(__DIR__ . '/../fixtures-geofox-abfahrten.json'), true);
    $now = new DateTime('2026-10-20 15:19:00', new DateTimeZone('Europe/Berlin'));
    $fetch = t_gf_fetch([
        'departureList:Pinneberg'   => json_encode($roh['departureList Pinneberg gefiltert']),
        'departureList:Hamburg Hbf' => json_encode($roh['departureList Hamburg Hbf gefiltert']),
    ]);
    $r = gf_departures_s3($fetch, $now, t_gf_zugang());
    $hin = array_values(array_filter($r['liste'], function ($d) { return $d['ab'] === 'Pinneberg'; }));
    $rueck = array_values(array_filter($r['liste'], function ($d) { return $d['ab'] === 'Hamburg Hbf'; }));
    t_eq(6, count($hin), 'sechs ab Pinneberg');
    t_eq(['15:19', '15:29', '15:39'], array_map(function ($d) { return substr($d['zeit'], 11, 5); }, array_slice($hin, 0, 3)), 'Zehn-Minuten-Takt');
    t_eq(['Pinneberg'], array_values(array_unique(array_column($rueck, 'ziel'))), 'am Hbf nur Richtung Pinneberg');
    t_eq(1, $rueck[0]['delay_min'], '60 Sekunden Verspaetung');
    t_eq('1', $rueck[0]['gleis'], 'Gleis ohne Zusatz');
}

function test_geofox_pause_nach_fehlern()
{
    t_reset();
    t_eq(0, gf_pause_dauer(200), 'OK: keine Pause');
    t_eq(0, gf_pause_dauer(400), 'Fehler in der Anfrage: keine Pause');
    t_eq(GF_PAUSE_NETZ, gf_pause_dauer(0), 'Timeout');
    t_eq(GF_PAUSE_NETZ, gf_pause_dauer(503), '5xx');
    t_eq(GF_PAUSE_LIMIT, gf_pause_dauer(429), '429 ohne Retry-After');
    t_eq(120, gf_pause_dauer(429, 120), '429 mit Retry-After');
    t_eq(GF_PAUSE_MAX, gf_pause_dauer(429, 999999), 'Retry-After gedeckelt');
    t_eq(GF_PAUSE_ZUGANG, gf_pause_dauer(401), 'Zugang abgelehnt');

    t_eq(0, gf_pause_rest(), 'ohne Datei keine Pause');
    nordbahn_write_json(GF_PAUSE_FILE, ['bis' => time() + 100, 'status' => 429]);
    t_eq(true, gf_pause_rest() > 90, 'Pause laeuft');
    $start = microtime(true);
    // Unerreichbarer Host: ohne Pause wuerde das bis GF_TIMEOUT dauern
    t_eq(null, gf_fetch('init', '{}', ['user' => 'u', 'password' => 'p', 'url' => 'https://10.255.255.1/gti', 'version' => 59]), 'waehrend der Pause null');
    t_eq(true, microtime(true) - $start < 1, 'ohne Netzanfrage');
    nordbahn_write_json(GF_PAUSE_FILE, ['bis' => time() - 1, 'status' => 429]);
    t_eq(0, gf_pause_rest(), 'abgelaufene Pause');
    t_reset();
}

function test_s3_ankunft_aus_dem_laufweg()
{
    // Je Richtung eine S3 mit IDs; Ankunft Richtung Hamburg am gewaehlten Stadtbahnhof
    // (hier Altona), zurueck in Pinneberg, beides mit Echtzeit aus departureCourse
    $dep = function ($ziel, $origin, $offset, $sid, $delay = 0) {
        return ['line' => ['name' => 'S3', 'direction' => $ziel, 'origin' => $origin, 'id' => 'SBH:S3'], 'timeOffset' => $offset, 'delay' => $delay, 'serviceId' => $sid, 'platform' => 'Gleis 1'];
    };
    $liste = function ($deps) { return json_encode(['returnCode' => 'OK', 'time' => ['date' => '15.10.2026', 'time' => '10:00'], 'departures' => $deps]); };
    $t = function ($hm) { return ['date' => '15.10.2026', 'time' => $hm]; };
    $kurse = [
        1 => json_encode(['returnCode' => 'OK', 'courseElements' => [
            ['fromStation' => ['name' => 'Pinneberg'], 'depTime' => $t('10:05'), 'depDelay' => 120, 'toStation' => ['name' => 'Elbgaustraße'], 'arrTime' => $t('10:15'), 'arrDelay' => 120],
            ['fromStation' => ['name' => 'Elbgaustraße'], 'depTime' => $t('10:15'), 'depDelay' => 120, 'toStation' => ['name' => 'Altona'], 'arrTime' => $t('10:27'), 'arrDelay' => 240],
            ['fromStation' => ['name' => 'Altona'], 'depTime' => $t('10:28'), 'depDelay' => 240, 'toStation' => ['name' => 'Hauptbahnhof'], 'arrTime' => $t('10:38'), 'arrDelay' => 240],
        ]]),
        2 => json_encode(['returnCode' => 'OK', 'courseElements' => [
            ['fromStation' => ['name' => 'Altona'], 'depTime' => $t('10:10'), 'toStation' => ['name' => 'Elbgaustraße'], 'arrTime' => $t('10:22')],
            ['fromStation' => ['name' => 'Elbgaustraße'], 'depTime' => $t('10:22'), 'toStation' => ['name' => 'Pinneberg'], 'arrTime' => $t('10:33')],
        ]]),
    ];
    $calls = [];
    $fetch = function ($method, $json) use ($liste, $dep, $kurse, &$calls) {
        $body = json_decode($json, true);
        $calls[] = $method;
        if ($method === 'departureList') {
            return $body['station']['name'] === 'Pinneberg' ? $liste([$dep('Hauptbahnhof', 'Pinneberg', 5, 1, 120)]) : $liste([$dep('Pinneberg', 'Hauptbahnhof', 10, 2)]);
        }
        if ($method === 'departureCourse') {
            return $kurse[$body['serviceId']] ?? null;
        }
        return json_encode(['returnCode' => 'OK', 'results' => []]);
    };
    $r = gf_departures_s3($fetch, t_now(), t_gf_zugang(), 'altona');
    [$hin, $rueck] = $r['liste'];
    t_eq(['Altona', '10:27', '10:31', 4, false], [$hin['an']['name'], t_uhr($hin['an']['zeit']), t_uhr($hin['an']['ist']), $hin['an']['verspaetung'], $hin['an']['ausfall']], 'Richtung Hamburg: Ankunft Altona');
    t_eq(['Pinneberg', '10:33'], [$rueck['an']['name'], t_uhr($rueck['an']['zeit'])], 'zurueck: Ankunft Pinneberg');
    t_eq(false, array_key_exists('_kurs', $hin), 'interner Schluessel nicht in der Ausgabe');

    // Hbf als Stadtbahnhof: dieselbe Fahrt aus dem Cache, Ankunft am Hauptbahnhof
    $calls = [];
    $r = gf_departures_s3($fetch, t_now(), t_gf_zugang(), 'hbf');
    t_eq(['Hbf', '10:38'], [$r['liste'][0]['an']['name'], t_uhr($r['liste'][0]['an']['zeit'])], 'Ankunft Hbf');
    t_eq(0, count(array_keys($calls, 'departureCourse', true)), 'Laufweg der S3 ab Pinneberg aus dem Cache');
    t_eq(['Pinneberg', '10:33'], [$r['liste'][1]['an']['name'], t_uhr($r['liste'][1]['an']['zeit'])], 'zurueck ab Hbf: Ankunft Pinneberg');
}

function test_render_s3_ankunft()
{
    $d = ['ziel' => 'Stade', 'ausfall' => false, 'an' => ['name' => 'Altona', 'zeit' => '2026-10-15T10:27:00+02:00', 'ist' => '2026-10-15T10:31:00+02:00', 'verspaetung' => 4, 'ausfall' => false]];
    t_contains('an Altona <span class="dep__an-spaet">10:31</span>', nb_render_s3_ankunft($d), 'Istzeit bei Verspaetung rot vorn');
    t_contains('<s class="dep__an-plan">10:27</s>', nb_render_s3_ankunft($d), 'Planzeit durchgestrichen dahinter');
    $d = ['ziel' => 'Pinneberg', 'ausfall' => false, 'an' => ['name' => 'Pinneberg', 'zeit' => '2026-10-15T10:33:00+02:00', 'ist' => '2026-10-15T10:33:00+02:00', 'verspaetung' => 0, 'ausfall' => false]];
    t_contains('>an 10:33<', nb_render_s3_ankunft($d), 'Ziel nicht doppelt');
    t_eq('', nb_render_s3_ankunft(['ziel' => 'Stade', 'ausfall' => false, 'an' => null]), 'ohne Laufweg nichts');
}

function test_laufweg_zeiten_als_iso_string()
{
    $lauf = gf_regio_lauf_lesen([
        ['fromStation' => ['name' => 'Jungfernstieg'], 'depTime' => '2026-11-12T16:56:00.000+0100', 'depDelay' => 60, 'toStation' => ['name' => 'Altona'], 'arrTime' => '2026-11-12T17:04:00.000+0100', 'arrDelay' => 180],
    ]);
    t_eq(['16:56', '16:57'], [t_uhr($lauf[0]['zeit']), t_uhr($lauf[0]['ist'])], 'Abfahrt aus ISO-String in deutscher Zeit');
    t_eq(['17:04', '17:07', 3], [t_uhr($lauf[1]['zeit']), t_uhr($lauf[1]['ist']), $lauf[1]['verspaetung']], 'Ankunft mit Verspaetung');
}

function test_sbahn_strecke_alle_linien_mit_halt_am_ziel()
{
    // Jungfernstieg -> Altona: S1 und S3 halten dort, die S1 Richtung Poppenbuettel nicht
    // (andere Richtung). Der Laufweg der ersten Fahrt einer Linie entscheidet fuer alle
    // Fahrten dieser Linie und Richtung; ohne Budget kommt die Fahrzeit der ersten.
    @unlink(GF_SBAHN_KURS_CACHE);
    @unlink(GF_SBAHN_GRUPPEN_CACHE);
    $dep = function ($linie, $ziel, $offset, $sid, $delay = 0) {
        return ['line' => ['name' => $linie, 'direction' => $ziel, 'origin' => 'X', 'id' => 'SBH:' . $linie . $ziel], 'timeOffset' => $offset, 'delay' => $delay, 'serviceId' => $sid, 'platform' => 'Gleis 2', 'station' => ['id' => 'Master:1', 'name' => 'Jungfernstieg']];
    };
    $liste = function ($deps) { return json_encode(['returnCode' => 'OK', 'time' => ['date' => '15.10.2026', 'time' => '10:00'], 'departures' => $deps]); };
    $t = function ($hm) { return ['date' => '15.10.2026', 'time' => $hm]; };
    $kurs = function (array $halte) use ($t) {
        $el = [];
        for ($i = 0; $i + 1 < count($halte); $i++) {
            $el[] = ['fromStation' => ['name' => $halte[$i][0]], 'depTime' => $t($halte[$i][1]), 'toStation' => ['name' => $halte[$i + 1][0]], 'arrTime' => $t($halte[$i + 1][1]), 'arrDelay' => $halte[$i + 1][2] ?? 0];
        }
        return json_encode(['returnCode' => 'OK', 'courseElements' => $el]);
    };
    $kurse = [
        1 => $kurs([['Jungfernstieg', '10:02'], ['Stadthausbrücke', '10:04'], ['Altona', '10:10', 120], ['Blankenese', '10:25']]),
        2 => $kurs([['Jungfernstieg', '10:04'], ['Hauptbahnhof', '10:06'], ['Poppenbüttel', '10:30']]),
        3 => $kurs([['Jungfernstieg', '10:06'], ['Altona', '10:14'], ['Pinneberg', '10:36']]),
    ];
    $calls = [];
    $fetch = function ($method, $json) use ($liste, $dep, $kurse, &$calls) {
        $body = json_decode($json, true);
        $calls[] = [$method, $body];
        if ($method === 'departureList') {
            if ($body['station']['name'] !== 'Jungfernstieg') {
                return $liste([]);
            }
            return $liste([
                $dep('S1', 'Blankenese', 2, 1, 60), $dep('S1', 'Poppenbüttel', 4, 2), $dep('S3', 'Pinneberg', 6, 3),
                $dep('S1', 'Poppenbüttel', 14, 5), $dep('U3', 'Barmbek', 7, 9), $dep('S1', 'Blankenese', 12, 4, 180),
            ]);
        }
        if ($method === 'departureCourse') {
            return $kurse[$body['serviceId']] ?? null;
        }
        return json_encode(['returnCode' => 'OK', 'results' => []]);
    };
    $budget = 3;
    $cache = [];
    $r = gf_sbahn_richtung($fetch, t_now(), t_gf_zugang(), 'jungfernstieg', 'altona', $cache, $budget);
    t_eq(['S1', 'S3', 'S1'], array_column($r, 'linie'), 'S1 und S3 mit Halt in Altona, U-Bahn und S1 in Gegenrichtung raus');
    t_eq(['Altona', '10:10', '10:12', 2], [$r[0]['an']['name'], t_uhr($r[0]['an']['zeit']), t_uhr($r[0]['an']['ist']), $r[0]['an']['verspaetung']], 'Ankunft aus dem Laufweg');
    t_eq(['10:20', '10:23'], [t_uhr($r[2]['an']['zeit']), t_uhr($r[2]['an']['ist'])], 'ohne Budget: Fahrzeit der ersten Fahrt, Verspaetung der Abfahrt');
    t_eq(3, count(array_filter($calls, function ($c) { return $c[0] === 'departureCourse'; })), 'zweite S1 Richtung Poppenbuettel ohne eigenen Laufweg');
    t_eq(['SBAHN'], $calls[1][1]['serviceTypes'] ?? null, 'nur S-Bahnen angefragt');
    t_eq(false, array_key_exists('_kurs', $r[0]) || array_key_exists('_gruppe', $r[0]), 'interne Schluessel nicht in der Ausgabe');

    // Gemerkte Gruppen: ohne Budget und ohne Laufwege trotzdem alle Zeilen mit Fahrzeit
    $gruppen = [];
    $budget = 5;
    $cache = [];
    gf_sbahn_richtung($fetch, t_now(), t_gf_zugang(), 'jungfernstieg', 'altona', $cache, $budget, $gruppen);
    $budget = 0;
    $cache = [];
    $r = gf_sbahn_richtung($fetch, t_now(), t_gf_zugang(), 'jungfernstieg', 'altona', $cache, $budget, $gruppen);
    t_eq(['S1', 'S3', 'S1'], array_column($r, 'linie'), 'Gruppen gemerkt: dieselben Linien ohne neue Laufwege');
    t_eq(['10:10', '10:11'], [t_uhr($r[0]['an']['zeit']), t_uhr($r[0]['an']['ist'])], 'Ankunft aus der gemerkten Fahrzeit, Verspaetung der Abfahrt');

    $b = gf_sbahn_build('altona', 'jungfernstieg', $fetch, t_now(), t_gf_zugang());
    t_eq([true, 0, 3], [$b['ok'], count($b['richtungen']['hin']), count($b['richtungen']['rueck'])], 'hin ab Altona (hier leer), rueck ab Jungfernstieg');
    t_eq(null, gf_sbahn_build('altona', 'altona', $fetch, t_now(), t_gf_zugang()), 'gleiche Station ist keine Strecke');
    t_eq(false, gf_sbahn_paar('altona', 'elmshorn'), 'nur Stationen der Liste');
    @unlink(GF_SBAHN_KURS_CACHE);
    @unlink(GF_SBAHN_GRUPPEN_CACHE);
}

function test_sbahn_halt_am_ziel_aus_laufweg()
{
    $lauf = gf_regio_lauf_lesen([
        ['fromStation' => ['name' => 'Pinneberg'], 'depTime' => '2026-10-15T10:00:00.000+0200', 'toStation' => ['name' => 'Altona'], 'arrTime' => '2026-10-15T10:22:00.000+0200'],
        ['fromStation' => ['name' => 'Altona'], 'depTime' => '2026-10-15T10:23:00.000+0200', 'toStation' => ['name' => 'Hauptbahnhof'], 'arrTime' => '2026-10-15T10:34:00.000+0200', 'arrCancelled' => true],
    ]);
    t_eq('10:22', t_uhr(gf_sbahn_an($lauf, ['Pinneberg'], 'Hamburg-Altona')['zeit']), 'Altona trotz "Hamburg-" im Namen');
    t_eq(true, gf_sbahn_an($lauf, ['Pinneberg'], 'Hamburg Hbf')['ausfall'], 'entfallener Halt bleibt als Ausfall');
    t_eq(false, gf_sbahn_an($lauf, ['Altona'], 'Pinneberg'), 'Ziel liegt vor dem Einstieg: andere Richtung');
    t_eq(null, gf_sbahn_an($lauf, ['Eidelstedt'], 'Altona'), 'Einstieg nicht im Laufweg');
}

function test_render_sbahn_route()
{
    $hin = nb_render_sbahn_route('hin');
    t_contains('id="sroute-von" data-feld="von" aria-haspopup="dialog"><small>Von</small><b><span class="route__name">Pinneberg</span>', $hin, 'morgens ab Pinneberg');
    t_contains('<small>Nach</small><b><span class="route__name">Pinneberg</span>', nb_render_sbahn_route('rueck'), 'nachmittags nach Pinneberg');
    $st = json_decode(nb_sbahn_stationen(), true);
    t_eq(count(GF_SBAHN_STATIONEN), count($st), 'alle Stationen fuer das Script');
    t_eq(true, count(array_diff(array_keys(GF_STADT), array_column($st, 'id'))) === 0, 'gemerkte Stadtbahnhoefe bleiben waehlbar');
}

function test_sbahn_linie_ohne_laufweg_blockiert_nicht()
{
    // Die S7 kommt zuerst und oft, ihr Laufweg fehlt aber. Sie darf das Budget nicht
    // aufbrauchen: je Aufbau ein Versuch, danach wartet sie, und die S3 wird geklaert.
    $dep = function ($linie, $ziel, $offset, $sid) {
        return ['line' => ['name' => $linie, 'direction' => $ziel, 'origin' => 'X', 'id' => 'SBH:' . $linie], 'timeOffset' => $offset, 'serviceId' => $sid, 'platform' => 'Gleis 1'];
    };
    $fetch = function ($method, $json) use ($dep) {
        $body = json_decode($json, true);
        if ($method === 'departureList') {
            return json_encode(['returnCode' => 'OK', 'time' => ['date' => '15.10.2026', 'time' => '10:00'], 'departures' => [
                $dep('S7', 'Ohlsdorf', 1, 71), $dep('S7', 'Ohlsdorf', 3, 72), $dep('S7', 'Ohlsdorf', 5, 73), $dep('S3', 'Stade', 6, 31), $dep('S3', 'Stade', 16, 32),
            ]]);
        }
        if ($method === 'departureCourse' && $body['serviceId'] >= 31 && $body['serviceId'] <= 32) {
            return json_encode(['returnCode' => 'OK', 'courseElements' => [
                ['fromStation' => ['name' => 'Altona'], 'depTime' => '2026-10-15T10:' . ($body['serviceId'] === 31 ? '06' : '16') . ':00.000+0200', 'toStation' => ['name' => 'Jungfernstieg'], 'arrTime' => '2026-10-15T10:' . ($body['serviceId'] === 31 ? '14' : '24') . ':00.000+0200'],
            ]]);
        }
        if ($method === 'departureCourse') {
            return null;
        }
        return json_encode(['returnCode' => 'OK', 'results' => []]);
    };
    $budget = 2;
    $kurse = [];
    $gruppen = [];
    $r = gf_sbahn_richtung($fetch, t_now(), t_gf_zugang(), 'altona', 'jungfernstieg', $kurse, $budget, $gruppen);
    t_eq(['S3', 'S3'], array_column($r, 'linie'), 'S3 trotz fehlender S7-Laufwege');
    t_eq(['10:14', '10:24'], [t_uhr($r[0]['an']['zeit']), t_uhr($r[1]['an']['zeit'])], 'Ankunft Jungfernstieg');
    t_eq(null, gf_sbahn_linien($gruppen, 'altona', 'jungfernstieg')['SBH:S7|Ohlsdorf'], 'S7 noch unbekannt');
    t_eq(true, gf_sbahn_linien($gruppen, 'altona', 'jungfernstieg')['SBH:S3|Stade'], 'S3 haelt');
}
