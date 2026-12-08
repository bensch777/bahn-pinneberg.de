<?php
/**
 * Meldungen als Chronik (/aktuell/): alle Quellen in einer Liste, ein Abschnitt je
 * Tag, juengste zuerst, ein Eintragsaufbau fuer alle. Darueber eine Filterreihe
 * (Alle, Aktiv, Stoerungen, Nordbahn, Pendler, HVV) als normale Links ?zeige=…,
 * rein server-seitig.
 *
 * Jeder Eintrag: Quelle mit Ort, Status (Aktiv, Aufgehoben, Abgelaufen, Beendet,
 * Geplant), Titel, hoechstens ein Satz Text und eine Statuszeile, die sagt, woher
 * der Status kommt (DB InfraGO, nordbahn.de, HVV, Pendler). Bewerten ("Stimmt noch",
 * "Nicht mehr") laesst sich nur eine Pendlermeldung, weil es nur dort keinen
 * offiziellen Status gibt; die Knoepfe setzt pendler.js in [data-pd-knoepfe].
 *
 * Quellen:
 *   Stoerungen     Logbuch (nb_verlauf_items) plus laufende aus data.stoerungen, Hinweise
 *                  ohne spuerbare Folgen nur solange sie laufen
 *   Eilmeldungen   nb_items, Status ueber nb_eil_akut und das Eilmeldungs-Logbuch
 *   HVV            Logbuch cache/hvv-log.json (gf_hvv_log_update), ungeplante Meldungen,
 *                  7 Tage; aktiv, solange sie im frischen Geofox-Stand steht
 *   Pendler        cache/pendler/meldungen.json, freigegebene, laufende und beendete (7 Tage)
 *   Fahrplan       Baufahrplan (nb_baufahrplan) und Ausblick (nb_ausblick) in einem
 *                  eigenen Block "Fahrplanänderungen" ueber den Tagen
 */

const NB_CHRONIK_PRO_SEITE = 40;
const NB_CHRONIK_FILTER = [
    'alle'       => 'Alle',
    'aktiv'      => 'Aktiv',
    'stoerungen' => 'Störungen',
    'nordbahn'   => 'Nordbahn',
    'pendler'    => 'Pendler',
    'hvv'        => 'HVV',
];
const NB_CHRONIK_HVV_NACHLAUF_S = 15 * 60;   // ohne frischen Geofox-Stand gilt eine HVV-Meldung so lange nach dem letzten Sehen als aktiv

/** Uhrzeit "08:54". */
function nb_ch_uhr($ts)
{
    return (new DateTime('@' . (int) $ts))->setTimezone(new DateTimeZone('Europe/Berlin'))->format('H:i');
}

/** "08:54", an einem anderen Tag als $bezug "7.12., 08:54". */
function nb_ch_zeit($ts, $bezug)
{
    return nb_tag_key($ts) === nb_tag_key($bezug)
        ? nb_ch_uhr($ts)
        : (new DateTime('@' . (int) $ts))->setTimezone(new DateTimeZone('Europe/Berlin'))->format('j.n., H:i');
}

/** Ort einer Stoerung: erster Abschnitt "Tornesch–Elmshorn", sonst die erste Betriebsstelle. */
function nb_ch_stoerung_ort(array $s)
{
    foreach ($s['abschnitte'] ?? [] as $a) {
        $von = trim((string) ($a['von'] ?? ''));
        $bis = trim((string) ($a['bis'] ?? ''));
        if ($von !== '' || $bis !== '') {
            return $von !== '' && $bis !== '' && $von !== $bis ? $von . '–' . $bis : ($von !== '' ? $von : $bis);
        }
    }
    $bs = $s['betriebsstellen'] ?? [];

    return is_array($bs) && $bs ? trim((string) $bs[0]) : '';
}

/** Erster Satz eines Textes, hoechstens $max Zeichen. */
function nb_ch_kurz($text, $max = 220)
{
    $text = trim(preg_replace('/\s+/u', ' ', (string) $text));
    if (mb_strlen($text) <= $max) {
        return $text;
    }

    return rtrim(mb_substr($text, 0, $max)) . ' …';
}

/**
 * Stoerungen als Chronik-Eintraege: aus dem Logbuch (aufgehobene und laufende) und die
 * laufenden Hinweise ohne spuerbare Folgen. Laufende tragen Zeitraum und Zeitbalken wie
 * bisher die Karte.
 */
function nb_ch_stoerungen(array $data, $now)
{
    $aktiv = [];
    foreach ($data['stoerungen'] ?? [] as $s) {
        if (is_array($s) && !empty($s['key'])) {
            $aktiv[$s['key']] = $s;
        }
    }
    $log = [];
    foreach ($data['stoerungen_verlauf'] ?? [] as $e) {
        if (is_array($e) && !empty($e['key'])) {
            $log[$e['key']] = $e;
        }
    }
    $out = [];
    $gesehen = [];
    foreach (nb_verlauf_items($data, true) as $it) {
        $gesehen[$it['key']] = true;
        $s = $aktiv[$it['key']] ?? $log[$it['key']] ?? [];
        $ort = nb_ch_stoerung_ort($s);
        $e = [
            'art'    => 'stoerung',
            'anker'  => nb_anker($it['key']),
            'ts'     => $it['start'],
            'quelle' => 'Störung' . ($ort !== '' ? ' · ' . $ort : ''),
            'titel'  => $it['titel'],
            'link'   => nb_link('stoerung', $it['key'], $it['titel']),
            'text'   => $it['text'],
            'ki'     => $it['text'] !== '',
            'aktiv'  => $it['aktiv'],
        ];
        if ($it['aktiv']) {
            $start = nb_ts($s['beginn'] ?? '') ?? $it['start'];
            $ende = nb_ts($s['ende'] ?? '');
            $abgelaufen = !empty($s['abgelaufen']);
            $e['badge'] = 'Aktiv';
            $e['info'] = 'Laut DB InfraGO: ' . lcfirst(nb_zeitraum_satz($start, $ende, $now, null, $abgelaufen));
            $e['balken'] = nb_render_zeitbalken($start, $ende, $now, $abgelaufen);
        } else {
            $e['badge'] = 'Aufgehoben ' . nb_ch_zeit($it['ende'], $it['start']);
            $e['info'] = 'Laut DB InfraGO · dauerte ' . nb_dauer(max(60, $it['ende'] - $it['start']));
        }
        $out[] = $e;
    }
    // Hinweise ohne spuerbare Folgen (nb_stoerung_hinweis) fehlen im Logbuch-Rueckblick;
    // solange sie laufen, stehen sie hier, ruhiger beschriftet
    foreach ($aktiv as $key => $s) {
        if (isset($gesehen[$key]) || !nb_stoerung_hinweis($s)) {
            continue;
        }
        $titel = trim((string) (($s['ki_titel'] ?? '') !== '' ? $s['ki_titel'] : ($s['titel'] ?? 'Störung')));
        $text = trim((string) ($s['ki_text'] ?? ''));
        $ort = nb_ch_stoerung_ort($s);
        $out[] = [
            'art'    => 'stoerung',
            'anker'  => nb_anker($key),
            'ts'     => nb_ts($s['beginn'] ?? '') ?? $now,
            'quelle' => 'Hinweis' . ($ort !== '' ? ' · ' . $ort : ''),
            'titel'  => $titel,
            'link'   => nb_link('stoerung', $key, $titel),
            'text'   => $text,
            'ki'     => $text !== '',
            'aktiv'  => true,
            'badge'  => 'Aktiv',
            'info'   => 'Laut DB InfraGO, ohne spürbare Folgen für Pendler',
        ];
    }

    return $out;
}

/** Eilmeldungen der Nordbahn: aktiv wie die Lagekarte (nb_eil_akut), sonst aufgehoben oder nicht mehr akut. */
function nb_ch_eilmeldungen(array $data, $now)
{
    $out = [];
    foreach (nb_items($data) as $it) {
        $titel = $it['title'] !== '' ? $it['title'] : $it['id'];
        $ts = $it['stand'] ?? $it['ts'];
        $e = [
            'art'    => 'eilmeldung',
            'anker'  => nb_anker($it['id']),
            'ts'     => $ts,
            'quelle' => 'Nordbahn · Eilmeldung',
            'titel'  => $titel,
            'link'   => nb_link('eilmeldung', $it['id'], $titel),
            'text'   => $it['text'],
            'ki'     => $it['text'] !== '',
        ];
        if (nb_eil_akut($data, $it, $now)) {
            $e += ['aktiv' => true, 'badge' => 'Aktiv', 'info' => 'Steht noch auf nordbahn.de'];
        } else {
            $weg = !empty($it['live']) ? null : nb_ts($data['eilmeldungen_log'][$it['id']]['weg'] ?? '');
            $e += $weg !== null
                ? ['aktiv' => false, 'badge' => 'Aufgehoben ' . nb_ch_zeit(max($weg, $ts), $ts), 'info' => 'Von nordbahn.de genommen']
                : ['aktiv' => false, 'badge' => 'Nicht mehr akut', 'info' => !empty($it['live']) ? 'Steht noch auf nordbahn.de' : 'Laut Nordbahn'];
        }
        $out[] = $e;
    }

    return $out;
}

/**
 * HVV-Meldungen aus dem Logbuch. $live: frische Meldungen aus dem Geofox-Stand (null,
 * wenn keiner da ist); aktiv ist, was dort aktiv und ungeplant steht. Inhaltsgleiche
 * Meldungen (gleiche Linien, gleicher Zeitraum) zaehlen einmal.
 */
function nb_ch_hvv(array $log, ?array $live, $now)
{
    $jetzt = [];
    foreach ($live ?? [] as $m) {
        if (is_array($m) && !empty($m['id']) && !empty($m['aktiv']) && empty($m['geplant'])) {
            $jetzt[$m['id']] = $m;
        }
    }
    // Was gerade aktiv ist, aber (noch) nicht im Logbuch steht, kommt dazu
    foreach ($jetzt as $id => $m) {
        if (!isset($log[$id])) {
            $log[$id] = gf_hvv_log_eintrag($m, $now, null);
        }
    }
    $out = [];
    $doppelt = [];
    uasort($log, function ($a, $b) {
        return ($b['last_seen'] ?? 0) <=> ($a['last_seen'] ?? 0);
    });
    foreach ($log as $id => $m) {
        if (!is_array($m) || trim((string) ($m['titel'] ?? '')) === '') {
            continue;
        }
        $schluessel = implode(',', $m['linien'] ?? []) . '|' . ($m['von'] ?? '') . '|' . ($m['bis'] ?? '');
        if (isset($doppelt[$schluessel])) {
            continue;
        }
        $doppelt[$schluessel] = true;
        $aktiv = isset($jetzt[$id]) || ($live === null && $now - (int) ($m['last_seen'] ?? 0) <= NB_CHRONIK_HVV_NACHLAUF_S);
        $ts = nb_ts($m['von'] ?? '') ?? (int) ($m['first_seen'] ?? $now);
        $bis = nb_ts($m['bis'] ?? '');
        $linien = implode(', ', $m['linien'] ?? []);
        $out[] = [
            'art'    => 'hvv',
            'anker'  => 'hvv-' . nb_anker($id),
            'ts'     => $ts,
            'quelle' => 'HVV' . ($linien !== '' ? ' · ' . $linien : ''),
            'titel'  => (string) $m['titel'],
            'link'   => (string) ($m['link'] ?? ''),
            'extern' => true,
            'text'   => nb_ch_kurz($m['text'] ?? ''),
            'ki'     => false,
            'aktiv'  => $aktiv,
            'badge'  => $aktiv ? 'Aktiv' . ($bis !== null && $bis > $now ? ' bis ' . nb_ch_zeit($bis, $now) : '') : 'Beendet ' . nb_ch_zeit((int) ($m['last_seen'] ?? $ts), $ts),
            'info'   => 'Laut HVV',
        ];
    }

    return $out;
}

/**
 * Pendlermeldungen (Rohdaten aus api/pendler.php): freigegebene, laufende und beendete.
 * Beendet heisst: von Pendlern als erledigt gemeldet (NB_PD_SCHWELLE mal "Nicht mehr"),
 * sonst abgelaufen. Wartende, gemeldete, entfernte und geloeschte bleiben draussen.
 */
function nb_ch_pendler(array $daten, $now)
{
    $orte = function_exists('nb_pd_orte') ? nb_pd_orte() : [];
    $themen = defined('NB_PD_THEMEN') ? NB_PD_THEMEN : [];
    $schwelle = defined('NB_PD_SCHWELLE') ? NB_PD_SCHWELLE : 2;
    $out = [];
    foreach ($daten['meldungen'] ?? [] as $m) {
        if (!is_array($m) || ($m['status'] ?? '') !== 'frei' || empty($m['id']) || empty($m['ts'])) {
            continue;
        }
        $ts = (int) $m['ts'];
        $bis = (int) ($m['bis'] ?? $ts);
        $aktiv = $bis > $now;
        $teile = ['Pendler', $themen[$m['thema'] ?? '']['text'] ?? ''];
        if (($m['bhf'] ?? '') !== '' && $m['bhf'] !== 'STRECKE') {
            $teile[] = $orte[$m['bhf']] ?? $m['bhf'];
        }
        if (!empty($m['zug'])) {
            $teile[] = (string) (($m['zug_text'] ?? '') !== '' ? $m['zug_text'] : 'Zug ' . $m['zug']);
        }
        $stimmt = count($m['stimmt'] ?? []);
        $beendet = !$aktiv && count($m['nein'] ?? []) >= $schwelle;
        $info = 'Ungeprüft';
        if ($aktiv) {
            $info .= ' · aktiv bis ' . nb_ch_zeit($bis, $now);
        } elseif ($stimmt) {
            $info .= ' · ' . $stimmt . '× bestätigt';
        }
        $out[] = [
            'art'    => 'pendler',
            'anker'  => 'pd-' . nb_anker($m['id']),
            'ts'     => $ts,
            'quelle' => implode(' · ', array_filter($teile, 'strlen')),
            'titel'  => (string) ($m['text'] ?? ''),
            'link'   => '',
            'text'   => '',
            'ki'     => false,
            'aktiv'  => $aktiv,
            'badge'  => $aktiv ? 'Aktiv' : ($beendet ? 'Beendet ' : 'Abgelaufen ') . nb_ch_zeit($bis, $ts),
            'info'   => $info,
            'pd'     => (string) $m['id'],
            'bearbeitet' => !empty($m['bearbeitet']),
        ];
    }

    return $out;
}

/**
 * Alle Eintraege der Chronik, juengste zuerst. $hvvLog/$pendler null = Quelle aus.
 * $hvvLive: Meldungen aus dem frischen Geofox-Stand, null ohne Stand.
 */
function nb_chronik_items(array $data, ?array $hvvLog, ?array $hvvLive, ?array $pendler, $now = null)
{
    $now = $now ?? time();
    $items = array_merge(nb_ch_stoerungen($data, $now), nb_ch_eilmeldungen($data, $now));
    if ($hvvLog !== null) {
        $items = array_merge($items, nb_ch_hvv($hvvLog, $hvvLive, $now));
    }
    if ($pendler !== null) {
        $items = array_merge($items, nb_ch_pendler($pendler, $now));
    }
    $rang = ['stoerung' => 0, 'eilmeldung' => 1, 'hvv' => 2, 'pendler' => 3];
    usort($items, function ($a, $b) use ($rang) {
        return $b['ts'] <=> $a['ts'] ?: $rang[$a['art']] <=> $rang[$b['art']];
    });

    return $items;
}

/**
 * Block "Fahrplanänderungen": der Baufahrplan, nach dem die Nordbahn gerade faehrt
 * (aktiv), und die Sonderfahrplaene aus dem Ausblick (geplant; gerechnet wird mit ihren
 * Daten nicht, siehe nb_ausblick).
 */
function nb_chronik_plan(array $data, $now = null)
{
    $now = $now ?? time();
    $out = [];
    $bau = nb_baufahrplan($data, $now);
    if ($bau !== null) {
        $out[] = [
            'art' => 'plan', 'anker' => 'sf-' . nb_anker($bau['id'] ?? 'bau'), 'zeit' => '', 'quelle' => 'Nordbahn · Baufahrplan',
            'titel' => nb_baufahrplan_text($bau), 'link' => (string) ($bau['link'] ?? ''), 'extern' => true, 'text' => '', 'ki' => false,
            'aktiv' => true, 'badge' => 'Aktiv', 'info' => 'Laut nordbahn.de',
        ];
    }
    foreach (nb_ausblick($data, $now) as $it) {
        $out[] = [
            'art' => 'plan', 'anker' => 'sf-' . nb_anker($it['id']), 'zeit' => $it['zeitraum'], 'quelle' => 'Nordbahn · Sonderfahrplan',
            'titel' => $it['text'], 'link' => $it['link'], 'extern' => true, 'text' => '', 'ki' => false,
            'aktiv' => false, 'badge' => 'Geplant', 'info' => 'Laut nordbahn.de',
        ];
    }

    return $out;
}

/** Filter aus ?zeige=, unbekannte Werte gelten als "alle". */
function nb_chronik_filter_wert($wert, array $erlaubt)
{
    $wert = is_string($wert) ? strtolower(trim($wert)) : '';

    return in_array($wert, $erlaubt, true) ? $wert : 'alle';
}

/** Eintraege, die zum Filter passen. */
function nb_chronik_filtern(array $items, $zeige)
{
    $arten = ['stoerungen' => 'stoerung', 'nordbahn' => 'eilmeldung', 'pendler' => 'pendler', 'hvv' => 'hvv'];

    return array_values(array_filter($items, function ($it) use ($zeige, $arten) {
        if ($zeige === 'aktiv') {
            return !empty($it['aktiv']);
        }

        return $zeige === 'alle' || ($it['art'] ?? '') === ($arten[$zeige] ?? '');
    }));
}

/** URL der Chronik mit Filter und Seite ("./" relativ zu /aktuell/). */
function nb_chronik_url($basis, $zeige, $seite = 1)
{
    $q = [];
    if ($zeige !== 'alle') {
        $q['zeige'] = $zeige;
    }
    if ($seite > 1) {
        $q['seite'] = (int) $seite;
    }

    return $basis . ($q ? '?' . http_build_query($q) : '');
}

/** Filterreihe; $filter: erlaubte Werte, $aktivZahl fuer den Chip "Aktiv". */
function nb_render_chronik_filter(array $filter, $zeige, $aktivZahl)
{
    $html = '<nav class="ch-filter" aria-label="Meldungen filtern">';
    foreach ($filter as $wert) {
        $zahl = $wert === 'aktiv' && $aktivZahl > 0 ? ' <b>' . (int) $aktivZahl . '</b>' : '';
        $html .= '<a class="ch-chip' . ($wert === 'aktiv' ? ' ch-chip--aktiv' : '') . '" href="' . nb_e(nb_chronik_url('./', $wert)) . '"'
            . ($wert === $zeige ? ' aria-current="page"' : '') . '>' . nb_e(NB_CHRONIK_FILTER[$wert]) . $zahl . '</a>';
    }

    return $html . '</nav>';
}

/** Ein Eintrag; $zeit steht links (Uhrzeit, bei Fahrplanaenderungen der Zeitraum). */
function nb_render_chronik_eintrag(array $it, $zeit)
{
    $titel = nb_e($it['titel']);
    if (($it['link'] ?? '') !== '') {
        $titel = '<a href="' . nb_e($it['link']) . '"' . (!empty($it['extern']) ? ' rel="noopener nofollow"' : '') . '>' . $titel . '</a>';
    }
    if (!empty($it['bearbeitet'])) {
        $titel .= ' <span class="pd__bearbeitet">(bearbeitet)</span>';
    }
    $statusArt = !empty($it['aktiv']) ? 'aktiv' : ($it['badge'] === 'Geplant' ? 'geplant' : 'vorbei');
    $html = '<li id="' . nb_e($it['anker']) . '" class="ch ch--' . $statusArt . '"><div class="feed__time">' . nb_e($zeit) . '</div><div>'
        . '<p class="ch__kopf"><span class="ch__quelle ch__quelle--' . nb_e($it['art']) . '">' . nb_e($it['quelle']) . '</span>'
        . '<span class="ch__status ch__status--' . $statusArt . '">' . nb_e($it['badge']) . '</span></p>'
        . '<p class="feed__title' . ($it['art'] === 'pendler' ? ' ch__text' : '') . '">' . $titel . '</p>';
    if (($it['text'] ?? '') !== '') {
        $html .= '<p class="feed__meta">' . nb_e($it['text']) . (!empty($it['ki']) ? nb_ki_marke() : '') . '</p>';
    }
    $html .= $it['balken'] ?? '';
    $html .= '<p class="ch__info">' . nb_e($it['info']) . '</p>';
    if (($it['pd'] ?? '') !== '' && !empty($it['aktiv'])) {
        $html .= '<div class="pd__aktionen" data-pd-knoepfe="' . nb_e($it['pd']) . '"></div>';
    }

    return $html . '</div></li>';
}

/** "<strong>Heute</strong> · Dienstag, 8. Dezember", aeltere "Freitag, 4. Dezember" (anderes Jahr mit Jahr). */
function nb_chronik_tag_titel($ts, $now)
{
    $d = (new DateTime('@' . (int) $ts))->setTimezone(new DateTimeZone('Europe/Berlin'));
    $wochentage = ['Montag', 'Dienstag', 'Mittwoch', 'Donnerstag', 'Freitag', 'Samstag', 'Sonntag'];
    $monate = ['Januar', 'Februar', 'März', 'April', 'Mai', 'Juni', 'Juli', 'August', 'September', 'Oktober', 'November', 'Dezember'];
    $datum = $wochentage[(int) $d->format('N') - 1] . ', ' . $d->format('j') . '. ' . $monate[(int) $d->format('n') - 1]
        . ($d->format('Y') !== (new DateTime('@' . (int) $now))->setTimezone(new DateTimeZone('Europe/Berlin'))->format('Y') ? ' ' . $d->format('Y') : '');
    $rel = nb_fmt_tag($ts, $now);

    return in_array($rel, ['Heute', 'Gestern'], true) ? '<strong>' . $rel . '</strong> · ' . nb_e($datum) : nb_e($datum);
}

/** Die Tage einer Seite; $leer: Satz, wenn nichts da ist. */
function nb_render_chronik(array $items, $now, $leer)
{
    if (!$items) {
        return '<section class="section"><div class="card"><p class="feed__empty">' . nb_e($leer) . '</p></div></section>';
    }
    $html = '';
    foreach (nb_nach_tag($items, function ($it) { return $it['ts']; }) as $tag) {
        $html .= '<section class="section ch-tag"><h2 class="ch-tag__titel">' . nb_chronik_tag_titel($tag['ts'], $now) . '</h2><div class="card"><ol class="feed ch-liste">';
        foreach ($tag['items'] as $it) {
            $html .= nb_render_chronik_eintrag($it, nb_ch_uhr($it['ts']));
        }
        $html .= '</ol></div></section>';
    }

    return $html;
}

/** Block "Fahrplanänderungen" ueber den Tagen, leer ohne Eintrag. */
function nb_render_chronik_plan(array $plan)
{
    if (!$plan) {
        return '';
    }
    $html = '<section class="section ch-tag"><h2 class="ch-tag__titel"><strong>Fahrplanänderungen</strong></h2><div class="card"><ol class="feed ch-liste">';
    foreach ($plan as $it) {
        $html .= nb_render_chronik_eintrag($it, $it['zeit']);
    }

    return $html . '</ol></div></section>';
}
