<?php
/**
 * Server-seitiges Rendern der Statusseite.
 *
 * dashboard.js baut dieselben Bausteine im Browser und aktualisiert sie
 * laufend. Hier entstehen sie einmal beim Seitenaufruf aus den gleichen Daten,
 * damit Suchmaschinen, Messenger-Vorschauen und Browser ohne JavaScript den
 * aktuellen Stand im HTML vorfinden. Die Logik (Schwellen, Texte) muss mit der
 * im Script uebereinstimmen.
 */

const NB_EIL_AKUT_S          = 4 * 3600;   // ohne verlaessliche Live-Liste gilt eine Eilmeldung so lange als akut
const NB_EIL_LISTE_GILT_S    = 2 * 3600;   // so alt darf die Live-Liste von nordbahn.de sein (wie NORDBAHN_EIL_HALTEN_S)
const NB_EIL_HINWEIS_S       = 12 * 3600;  // bis dahin nennt die gruene Karte "Letzte vor …"
const NB_STOERUNG_NACHLAUF_S  = 3600;      // aufgehobene Stoerung bleibt so lange unter "Aktuelle Meldungen" (/aktuell/)
const NB_BETRIEB_ALERT_ANTEIL = 0.25;      // darueber "Betrieb gestoert" statt "beeintraechtigt"
const NB_ABF_MAX_AGE_S        = 10 * 60;   // so alt darf der Abfahrten-Cache fuer die Karte sein
const NB_S3_VERSPAETUNG_MIN   = 15;        // ab so viel Verspaetung eines Nordbahnzugs erscheint die S3 als Ausweg

/**
 * Dezente Kennzeichnung KI-formulierter Texte (Art. 50 Abs. 4 KI-VO). Steht direkt
 * hinter dem Text im selben Absatz; Gegenstueck in dashboard.js: kiMarke().
 */
function nb_ki_marke()
{
    return ' <span class="ki-marke" title="Text von einer KI formuliert">KI-formuliert</span>';
}

function nb_e($text)
{
    return htmlspecialchars((string) $text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** "13.10., 18:14 Uhr" in deutscher Zeit, wie fmtDateTime im Script. */
function nb_fmt_datetime($iso)
{
    if (!$iso) {
        return '';
    }
    try {
        $dt = new DateTime($iso);
    } catch (Exception $e) {
        return '';
    }
    $dt->setTimezone(new DateTimeZone('Europe/Berlin'));

    return $dt->format('d.m., H:i') . ' Uhr';
}

/** "vor 12 Min.", "vor 3 Std.", "gestern", wie relTime im Script. */
function nb_rel_time($ts)
{
    $diff = max(0, time() - $ts);
    $min = (int) round($diff / 60);
    if ($min < 1) {
        return 'gerade eben';
    }
    if ($min < 60) {
        return 'vor ' . $min . ' Min.';
    }
    $h = (int) round($min / 60);
    if ($h < 24) {
        return 'vor ' . $h . ' Std.';
    }
    $d = (int) round($h / 24);

    return $d === 1 ? 'gestern' : 'vor ' . $d . ' Tagen';
}

function nb_ts($iso)
{
    $ts = $iso ? strtotime($iso) : false;

    return $ts === false ? null : $ts;
}

/** "Heute", "Gestern" oder "13.10." in deutscher Zeit, bezogen auf $now. */
function nb_fmt_tag($ts, $now = null, $klein = false)
{
    $tz = new DateTimeZone('Europe/Berlin');
    $tag = (new DateTime('@' . (int) $ts))->setTimezone($tz)->format('Y-m-d');
    $heute = (new DateTime('@' . (int) ($now ?? time())))->setTimezone($tz);
    if ($tag === $heute->format('Y-m-d')) {
        return $klein ? 'heute' : 'Heute';
    }
    if ($tag === $heute->modify('-1 day')->format('Y-m-d')) {
        return $klein ? 'gestern' : 'Gestern';
    }

    return (new DateTime('@' . (int) $ts))->setTimezone($tz)->format('d.m.');
}

function nb_ist_heute($ts, $now = null)
{
    return nb_fmt_tag($ts, $now) === 'Heute';
}

/** "Heute, 08:50 Uhr" bzw. "13.10., 18:14 Uhr" (wie fmtWann im Script). */
function nb_fmt_wann($ts, $now = null, $klein = false)
{
    $uhr = (new DateTime('@' . (int) $ts))->setTimezone(new DateTimeZone('Europe/Berlin'))->format('H:i');

    return nb_fmt_tag($ts, $now, $klein) . ', ' . $uhr . ' Uhr';
}

/** "heute", "gestern", "morgen", sonst "29.10." (gross am Satzanfang mit $klein = false). */
function nb_fmt_tag_rel($ts, $now = null, $klein = true)
{
    $tz = new DateTimeZone('Europe/Berlin');
    $tag = (new DateTime('@' . (int) $ts))->setTimezone($tz)->format('Y-m-d');
    $heute = (new DateTime('@' . (int) ($now ?? time())))->setTimezone($tz);
    if ($tag === $heute->format('Y-m-d')) {
        return $klein ? 'heute' : 'Heute';
    }
    if ($tag === (clone $heute)->modify('-1 day')->format('Y-m-d')) {
        return $klein ? 'gestern' : 'Gestern';
    }
    if ($tag === (clone $heute)->modify('+1 day')->format('Y-m-d')) {
        return $klein ? 'morgen' : 'Morgen';
    }

    return (new DateTime('@' . (int) $ts))->setTimezone($tz)->format('d.m.');
}

/**
 * Uhrzeit mit relativem Tag, so wie man es sagt: heute nur "14:50 Uhr", sonst
 * "gestern 15:49 Uhr", "morgen 14:00 Uhr" oder "29.10., 14:00 Uhr" (wie fmtZeitRel im Script).
 */
function nb_fmt_zeit_rel($ts, $now = null, $klein = true)
{
    $tag = nb_fmt_tag_rel($ts, $now, $klein);
    $uhr = (new DateTime('@' . (int) $ts))->setTimezone(new DateTimeZone('Europe/Berlin'))->format('H:i') . ' Uhr';
    if (mb_strtolower($tag) === 'heute') {
        return $uhr;
    }

    return $tag . (preg_match('/^\d/', $tag) ? ', ' : ' ') . $uhr;
}

/**
 * Zeitraum einer Stoerung in einem Satz (wie fmtZeitraum im Script):
 *   laufend          "Seit 14:50 Uhr (4 Std.) · voraussichtlich bis morgen 14:00 Uhr"
 *   Ende ueberschritten "Seit gestern 15:49 Uhr (1 Tag 3 Std.) · länger als gemeldet, Ende war 14:00 Uhr"
 *   ohne Ende        "Seit 14:50 Uhr (4 Std.)"
 *   aufgehoben       "Gestern 14:50 Uhr bis 18:00 Uhr (3 Std. 10 Min.)"
 * $ende ist das gemeldete Ende (null ohne), $aufgehoben der Zeitpunkt der Aufhebung (null solange
 * aktiv), $abgelaufen das Flag von strecken-info (Ende vorbei, Stoerung dauert an), falls das
 * gemeldete Ende selbst noch vorn liegt.
 */
function nb_zeitraum_satz($start, $ende, $now, $aufgehoben = null, $abgelaufen = false)
{
    if ($aufgehoben !== null) {
        $bis = nb_fmt_tag_rel($start, $now) === nb_fmt_tag_rel($aufgehoben, $now)
            ? (new DateTime('@' . (int) $aufgehoben))->setTimezone(new DateTimeZone('Europe/Berlin'))->format('H:i') . ' Uhr'
            : nb_fmt_zeit_rel($aufgehoben, $now);

        return nb_fmt_zeit_rel($start, $now, false) . ' bis ' . $bis . ' (' . nb_dauer(max(60, $aufgehoben - $start)) . ')';
    }
    $satz = 'Seit ' . nb_fmt_zeit_rel($start, $now) . ' (' . nb_dauer(max(60, $now - $start)) . ')';
    if ($ende !== null && $ende > $start && $now > $ende) {
        $satz .= ' · länger als gemeldet, Ende war ' . nb_fmt_zeit_rel($ende, $now);
    } elseif ($abgelaufen) {
        $satz .= ' · länger als gemeldet';
    } elseif ($ende !== null && $ende > $start) {
        $satz .= ' · voraussichtlich bis ' . nb_fmt_zeit_rel($ende, $now);
    }

    return $satz;
}

/**
 * Zeitbalken von Beginn bis gemeldetem Ende, gefuellt bis jetzt (5-Prozent-Stufen ueber
 * data-w, CSP-konform ohne Inline-Style). Ist das Ende ueberschritten, ist der Balken
 * voll und gelb. Leer ohne gemeldetes Ende oder nach der Aufhebung.
 */
function nb_render_zeitbalken($start, $ende, $now, $abgelaufen = false)
{
    if ($ende === null || $ende <= $start) {
        return '';
    }
    $ueber = $abgelaufen || $now > $ende;
    $w = $ueber ? 100 : nb_bar_stufe($now - $start, $ende - $start);

    return '<div class="zeitbalken' . ($ueber ? ' zeitbalken--ueber' : '') . '" aria-hidden="true"><div class="bar__fill" data-w="' . $w . '"></div></div>';
}

/** Ende einer Stoerung: am selben Tag nur die Uhrzeit, sonst mit Tag. */
function nb_fmt_bis($start, $ende, $now = null)
{
    $tz = new DateTimeZone('Europe/Berlin');
    $a = (new DateTime('@' . (int) $start))->setTimezone($tz);
    $b = (new DateTime('@' . (int) $ende))->setTimezone($tz);
    if ($a->format('Y-m-d') === $b->format('Y-m-d')) {
        return 'bis ' . $b->format('H:i') . ' Uhr';
    }

    return 'bis ' . nb_fmt_wann($ende, $now, true);
}

/** Eilmeldungen aus Historie und Live-Liste zusammengefuehrt, aelteste zuerst (wie prepare im Script). */
function nb_items(array $data)
{
    $live = [];
    foreach ($data['eilmeldungen_live'] ?? [] as $e) {
        if (!empty($e['id'])) {
            $live[$e['id']] = $e;
        }
    }
    $items = [];
    $seen = [];
    // Der Pendler-Titel der KI (aus der Historie) ersetzt den Nordbahn-Titel in der
    // Anzeige; der Originaltitel bleibt als 'original' fuer den Tooltip erhalten.
    $push = function ($id, $title, $iso, $l, $kiTitel = '', $kiText = '', $wichtig = null) use (&$items, &$seen) {
        $ts = nb_ts($iso);
        if (!$id || $ts === null) {
            return;
        }
        $seen[$id] = true;
        $kiTitel = trim((string) $kiTitel);
        $items[] = [
            'id'       => $id,
            'title'    => $kiTitel !== '' ? $kiTitel : (string) $title,
            'original' => (string) $title,
            'text'     => trim((string) $kiText),
            'ts'       => $ts,
            'stand'    => $l && !empty($l['stand']) ? nb_ts($l['stand']) : null,
            'link'     => $l && !empty($l['link']) ? $l['link'] : '',
            'live'     => $l !== null,
            'wichtig'  => $wichtig !== null ? (bool) $wichtig : nb_wichtig_eilmeldung($kiTitel, $kiText, $title),
        ];
    };
    foreach ($data['eilmeldungen'] ?? [] as $e) {
        if ($e) {
            $push($e['id'] ?? '', $e['title'] ?? '', $e['seen_at'] ?? '', $live[$e['id'] ?? ''] ?? null, $e['ki_titel'] ?? '', $e['ki_text'] ?? '', $e['wichtig'] ?? null);
        }
    }
    foreach ($data['eilmeldungen_live'] ?? [] as $e) {
        if ($e && empty($seen[$e['id'] ?? ''])) {
            $push($e['id'] ?? '', $e['title'] ?? '', $e['stand'] ?? '', $e, '', '', $e['wichtig'] ?? null);
        }
    }
    // Nach der angezeigten Zeit: Stand der Nordbahn, sonst Erfassung; aelteste zuerst
    usort($items, function ($a, $b) {
        return ($a['stand'] ?? $a['ts']) <=> ($b['stand'] ?? $b['ts']);
    });

    return $items;
}

function nb_plural($n, $one, $many)
{
    return $n . ' ' . ($n === 1 ? $one : $many);
}

/** Karte 1: Infrastruktur laut strecken-info.de. */
/* ---------- Hinweise ohne spuerbare Folgen ----------
 * strecken-info fuehrt manche Meldung tagelang als aktiv, obwohl fuer Pendler
 * nichts mehr passiert ("Betrieb wieder planmaessig, Ersatzteil wird eingebaut").
 * Solche Meldungen sind Hinweise, keine Stoerungen: Lagekarte bleibt gruen, keine
 * Karte auf der Startseite, nicht "wichtig", kein Push, nicht in der Statistik.
 * Sichtbar bleiben sie unter /aktuell/ und auf ihrer Ereignisseite. */

/**
 * Wirkung aus strecken-info fuer Pendler lesbar machen. Meist steht dort schon Klartext
 * ("Verspätungen", "Ausfall"), manchmal aber Betriebskuerzel wie "ggl mit zs 6" (Fahrt
 * auf dem Gegengleis mit Ersatzsignal Zs 6). Bekannte Kuerzel werden uebersetzt,
 * sonst nur der erste Buchstabe gross.
 */
function nb_wirkung_lesbar($w)
{
    $w = trim((string) $w);
    $k = mb_strtolower($w);
    $karte = [
        '/\bggl\b|gegengleis|\bzs ?[68]\b/u' => 'Fahrt auf dem Gegengleis',
        '/\beingl(\.|eisig)?\b/u'            => 'Nur ein Gleis befahrbar',
        '/\blangsamfahr|\blfst?\b/u'          => 'Langsamfahrstelle',
        '/\bsev\b/u'                          => 'Ersatzverkehr mit Bussen',
    ];
    foreach ($karte as $muster => $text) {
        if (preg_match($muster, $k)) {
            return $text;
        }
    }

    return $w === '' ? '' : mb_strtoupper(mb_substr($w, 0, 1)) . mb_substr($w, 1);
}

/**
 * Hinweis ohne spuerbare Folgen? Massgeblich ist das Urteil der KI aus n8n
 * (ki_folgen = keine; jeder andere Wert heisst Stoerung). Fehlt das Urteil, gilt
 * eine Meldung nur dann als Hinweis, wenn strecken-info fuer den Nahverkehr gar
 * keine Wirkung nennt (wirkungen vorhanden, aber leer) und die Einschraenkung
 * nicht "schwer" ist. Im Zweifel Stoerung: ohne Angaben bleibt es eine.
 */
function nb_stoerung_hinweis(array $s)
{
    $folgen = (string) ($s['ki_folgen'] ?? '');
    if ($folgen !== '') {
        return $folgen === 'keine';
    }

    return isset($s['wirkungen']) && is_array($s['wirkungen']) && !$s['wirkungen']
        && mb_strtolower(trim((string) ($s['einschraenkung'] ?? ''))) !== 'schwer';
}

/** Aktive Stoerungen in echte Stoerungen und Hinweise aufteilen, Reihenfolge bleibt. */
function nb_stoerungen_teilen(array $liste)
{
    $out = ['stoerungen' => [], 'hinweise' => []];
    foreach ($liste as $s) {
        if (is_array($s)) {
            $out[nb_stoerung_hinweis($s) ? 'hinweise' : 'stoerungen'][] = $s;
        }
    }

    return $out;
}

/**
 * Kurzangabe zum Zeitraum einer laufenden Stoerung fuer die Lagekarte (wie
 * stoerungKurzzeit im Script): mit gemeldetem Ende "voraussichtlich bis 15:28 Uhr",
 * ist es ueberschritten "länger als gemeldet", ohne Ende "seit 13:28 Uhr". Leer
 * ohne Beginn und Ende.
 */
function nb_stoerung_kurzzeit(array $s, $now = null)
{
    $now = $now ?? time();
    $start = nb_ts($s['beginn'] ?? '');
    $ende = nb_ts($s['ende'] ?? '');
    if ($ende !== null && $start !== null && $ende <= $start) {
        $ende = null; // Ende vor dem Beginn ist keine Angabe (wie nb_zeitraum_satz)
    }
    if (!empty($s['abgelaufen']) || ($ende !== null && $now > $ende)) {
        return 'länger als gemeldet';
    }
    if ($ende !== null) {
        return 'voraussichtlich bis ' . nb_fmt_zeit_rel($ende, $now);
    }

    return $start !== null ? 'seit ' . nb_fmt_zeit_rel($start, $now) : '';
}

/** Titel einer Stoerung fuer die Anzeige: Pendler-Titel der KI, sonst der Originaltitel. */
function nb_stoerung_titel(array $s)
{
    $titel = trim((string) (($s['ki_titel'] ?? '') !== '' ? $s['ki_titel'] : ($s['titel'] ?? '')));

    return $titel !== '' ? $titel : 'Störung';
}

/**
 * Karte 1: Infrastruktur laut strecken-info.de; Hinweise ohne Folgen zaehlen nicht, die
 * gruene Karte nennt sie klein. Laeuft etwas, nennt die zweite Zeile die Stoerung beim
 * Namen: eine einzelne mit Zeitangabe (nb_stoerung_kurzzeit), mehrere nur mit Titel,
 * ab der dritten als "2 weitere".
 * Die Stoerungskarten mit dem ganzen Text stehen auf der Startseite erst unter den
 * Abfahrten, die Lagekarte muss also allein sagen, worum es geht.
 */
function nb_status_infra(array $data, $now = null)
{
    $hasData = !empty($data['received_at']);
    $teile = nb_stoerungen_teilen($hasData ? ($data['stoerungen'] ?? []) : []);
    $list = $teile['stoerungen'];
    $ok = $hasData && !empty($data['quellen']['strecken_info_ok']);
    $schwer = 0;
    foreach ($list as $st) {
        if (!preg_match('/^leicht/i', $st['einschraenkung'] ?? '')) {
            $schwer++;
        }
    }
    if (!$hasData) {
        return ['level' => 'unknown', 'title' => 'Noch keine Daten', 'detail' => ''];
    }
    if (!$list) {
        $hinweise = count($teile['hinweise']);

        return $ok || $hinweise
            ? ['level' => 'ok', 'title' => 'Keine Infrastrukturstörung', 'detail' => $hinweise ? nb_plural($hinweise, 'Hinweis ohne Folgen', 'Hinweise ohne Folgen') : '']
            : ['level' => 'unknown', 'title' => 'Störungsdaten gerade nicht abrufbar', 'detail' => 'strecken-info.de antwortet nicht'];
    }
    if (count($list) === 1) {
        $zeit = nb_stoerung_kurzzeit($list[0], $now);
        $detail = nb_stoerung_titel($list[0]) . ($zeit !== '' ? ' · ' . $zeit : '');
    } else {
        // hoechstens zwei Titel, sonst treibt die Karte an einem schlechten Tag die Zuege wieder nach unten
        $detail = implode(' · ', array_map('nb_stoerung_titel', array_slice($list, 0, 2)))
            . (count($list) > 2 ? ' · ' . nb_plural(count($list) - 2, 'weitere', 'weitere') : '');
    }
    if ($schwer === 0) {
        return ['level' => 'warn', 'title' => nb_plural(count($list), 'leichte Infrastrukturstörung', 'leichte Infrastrukturstörungen'), 'detail' => $detail];
    }

    return ['level' => 'alert', 'title' => nb_plural(count($list), 'Infrastrukturstörung', 'Infrastrukturstörungen'), 'detail' => $detail];
}

/**
 * Zeitpunkt des letzten erfolgreichen Abrufs von nordbahn.de: bei lesbarer Seite der
 * Push selbst, bei einem Aussetzer der gehaltene Stand (nordbahn_eil_halten). null, wenn
 * keiner bekannt ist.
 */
function nb_eil_liste_stand(array $data)
{
    $iso = !empty($data['quellen']['nordbahn_ok']) ? ($data['received_at'] ?? '') : ($data['eilmeldungen_stand'] ?? '');

    return nb_ts((string) $iso);
}

/**
 * Akut ist eine Eilmeldung, solange sie auf nordbahn.de steht, egal wie alt sie ist: Die
 * Nordbahn nimmt sie von der Seite, wenn sie erledigt ist. Das gilt, solange die Live-Liste
 * hoechstens NB_EIL_LISTE_GILT_S alt ist (bei Aussetzern haelt push.php den letzten Stand
 * so lange). Ist sie aelter oder unbekannt, zaehlt ersatzweise das Alter der Meldung
 * (NB_EIL_AKUT_S), damit nichts ewig stehen bleibt und nichts faelschlich aufgehoben wird.
 */
function nb_eil_akut(array $data, array $it, $now = null)
{
    $now = $now ?? time();
    $stand = nb_eil_liste_stand($data);
    if ($stand !== null && $now - $stand <= NB_EIL_LISTE_GILT_S) {
        return !empty($it['live']);
    }

    return ($it['stand'] ?? $it['ts']) >= $now - NB_EIL_AKUT_S;
}

/** Karte 2: Eilmeldungen der Nordbahn, akut siehe nb_eil_akut(). */
function nb_status_eil(array $data, array $items, $now = null)
{
    $now = $now ?? time();
    if (empty($data['received_at'])) {
        return ['level' => 'unknown', 'title' => 'Noch keine Daten', 'detail' => ''];
    }
    if (!$items) {
        return ['level' => 'ok', 'title' => 'Keine akuten Eilmeldungen', 'detail' => ''];
    }
    $akut = null;
    foreach ($items as $it) {
        if (nb_eil_akut($data, $it, $now)) {
            $akut = $it;
        }
    }
    if ($akut === null) {
        // Die Nordbahn liefert keine Gueltigkeit; der Hinweis zeigt, ob eine juengere Meldung noch nachwirken kann
        $last = $items[count($items) - 1];
        $ts = $last['stand'] ?? $last['ts'];

        return ['level' => 'ok', 'title' => 'Keine akuten Eilmeldungen', 'detail' => $now - $ts <= NB_EIL_HINWEIS_S ? 'Letzte ' . nb_rel_time($ts) : ''];
    }
    $ts = $akut['stand'] ?? $akut['ts'];

    return ['level' => $now - $ts < 3600 ? 'alert' : 'warn', 'title' => 'Eilmeldung ' . nb_rel_time($ts), 'detail' => $akut['title']];
}

/**
 * Ziel der Lagekarte "Eilmeldung": bei genau einer akuten Eilmeldung deren Seite
 * (dieselbe, die nb_status_eil nennt), bei mehreren die Liste unter /aktuell/ (wie die
 * Infrastruktur-Karte). Ohne akute Meldung kein Link.
 */
function nb_status_eil_link(array $data, array $items, $now = null)
{
    $now = $now ?? time();
    $akut = null;
    $zahl = 0;
    foreach ($items as $it) {
        if (nb_eil_akut($data, $it, $now)) {
            $akut = $it;
            $zahl++;
        }
    }
    if ($zahl > 1) {
        return nb_root() . 'aktuell/';
    }
    if ($akut === null || ($akut['id'] ?? '') === '') {
        return '';
    }

    return nb_link('eilmeldung', $akut['id'], $akut['title'] !== '' ? $akut['title'] : $akut['id']);
}

/**
 * Ziel der Lagekarte "Infrastruktur": bei genau einer Stoerung deren Seite, bei
 * mehreren die Liste unter Meldungen, Reiter "Aktiv". Hinweise ohne Folgen zaehlen
 * nicht (wie nb_status_infra).
 */
function nb_status_infra_link(array $data)
{
    if (empty($data['received_at'])) {
        return '';
    }
    $list = nb_stoerungen_teilen($data['stoerungen'] ?? [])['stoerungen'];
    if (!$list) {
        return '';
    }
    if (count($list) === 1 && ($list[0]['key'] ?? '') !== '') {
        return nb_link('stoerung', $list[0]['key'], nb_stoerung_titel($list[0]));
    }

    return nb_root() . 'aktuell/';
}

/** Letzter Stand der Abfahrten fuer den Bahnhof, wenn er juenger als zehn Minuten ist. */
function nb_read_abfahrten($heimat)
{
    $abf = nordbahn_read_json(NORDBAHN_CACHE_DIR . '/abfahrten-' . $heimat . '.json');
    if (!is_array($abf) || empty($abf['ok']) || empty($abf['fetched_at'])) {
        return null;
    }
    $ts = nb_ts($abf['fetched_at']);
    if ($ts === null || time() - $ts > NB_ABF_MAX_AGE_S) {
        return null;
    }

    return $abf;
}

/**
 * Aktiver Sonderfahrplan der Nordbahn, nach dem RB61 und RB71 planmaessig ab/bis Altona fahren,
 * z. B. bei Bauarbeiten "26.10. - 02.11.: Alle Züge der Linien RB 61 und RB 71 fahren ab/bis
 * Hamburg-Altona; …". Gilt von 'von' bis einschliesslich 'bis' (deutsche Zeit). Wie
 * baufahrplan() im Script.
 *
 * @return array|null der Sonderfahrplan oder null
 */
function nb_baufahrplan(array $data, $now = null)
{
    $heute = (new DateTime('@' . ($now ?? time())))->setTimezone(new DateTimeZone('Europe/Berlin'))->format('Y-m-d');
    foreach ($data['sonderfahrplaene'] ?? [] as $s) {
        $titel = (string) ($s['title'] ?? '');
        if (($s['von'] ?? '') <= $heute && $heute <= ($s['bis'] ?? '')
            && preg_match('/RB\s?(61|71)/i', $titel) && preg_match('/\b(ab|bis|nach|in)\s+(hamburg-)?altona\b/iu', $titel)) {
            return $s;
        }
    }

    return null;
}

/** "Bis 02.11.: Alle Züge …" aus dem Sonderfahrplan, ohne den Zeitraum vorn im Titel. */
function nb_baufahrplan_text(array $bau)
{
    $text = preg_replace('/^[^:]*\d{1,2}\.\d{1,2}\.(\d{2,4})?\s*:\s*/u', '', (string) $bau['title']);
    $bis = DateTime::createFromFormat('!Y-m-d', (string) $bau['bis']);

    return ($bis ? 'Bis ' . $bis->format('d.m.') . ': ' : '') . $text;
}

/* ---------- Ausblick: geplante Fahrplanaenderungen ----------
 * Die Sonderfahrplaene der Nordbahn (Bauarbeiten, Ersatzverkehr) stehen auf der
 * Startseite und unter /aktuell/ als kurze Liste, damit Pendler es vorher wissen
 * und nicht erst am Bahnsteig.
 *
 * Wichtig: von und bis (data-day-start und data-day-end auf nordbahn.de) sagen, an
 * welchen Tagen die Nordbahn den Eintrag zeigt, und das ist nicht immer der Zeitraum
 * der Aenderung selbst. Ein echter Eintrag nannte im Titel "vom 08.06. bis 30.11.",
 * trug aber 28.05. bis 31.12. Die Felder dienen hier deshalb nur der Auswahl. Wann
 * etwas gilt, sagt allein der Titel der Nordbahn, und der bleibt unveraendert: Die
 * Liste behauptet weder "gilt gerade" noch ein eigenes "ab" oder "bis". */

const NB_AUSBLICK_TAGE = 14;   // so weit voraus darf das Fenster eines Sonderfahrplans beginnen
const NB_AUSBLICK_MAX  = 6;    // hoechstens so viele Eintraege

/**
 * Sonderfahrplaene zu RB60, RB61 und RB71, deren Fenster heute offen ist oder in den
 * naechsten NB_AUSBLICK_TAGE Tagen beginnt, nach Beginn des Fensters. Der
 * Sonderfahrplan, nach dem die Zuege gerade ab/bis Altona fahren (nb_baufahrplan),
 * fehlt hier: den nennt schon die Lagekarte der Nordbahn. Eintraege ohne
 * Liniennennung bleiben draussen, etwa Hinweise zu Aufzuegen oder zu anderen Linien
 * der Nordbahn.
 *
 * Steht vorn im Titel ein Datum oder Zeitraum mit Doppelpunkt ("26.10. - 02.11.: …"),
 * wandert genau dieser Text nach zeitraum und der Rest nach text; sonst ist zeitraum
 * leer und text der ganze Titel. Gerechnet wird mit dem Datum nicht.
 *
 * @return array Liste aus id, zeitraum, text, von, bis (Y-m-d, Fenster der Nordbahn), link
 */
function nb_ausblick(array $data, $now = null)
{
    $now = $now ?? time();
    $tz = new DateTimeZone('Europe/Berlin');
    $heute = (new DateTime('@' . $now))->setTimezone($tz)->format('Y-m-d');
    $grenze = (new DateTime('@' . $now))->setTimezone($tz)->modify('+' . NB_AUSBLICK_TAGE . ' days')->format('Y-m-d');
    $bau = nb_baufahrplan($data, $now);
    $out = [];
    foreach ($data['sonderfahrplaene'] ?? [] as $s) {
        $von = (string) ($s['von'] ?? '');
        $bis = (string) ($s['bis'] ?? '');
        $titel = trim((string) ($s['title'] ?? ''));
        if ($titel === '' || $von === '' || $bis === '' || $bis < $von || $bis < $heute || $von > $grenze) {
            continue;
        }
        if (!preg_match('/\bRB\s?(60|61|71)\b/i', $titel) || ($bau !== null && ($bau['id'] ?? '') === ($s['id'] ?? null))) {
            continue;
        }
        $zeitraum = '';
        $text = $titel;
        $datum = '\d{1,2}\.\d{1,2}\.(?:\d{2,4})?';
        if (preg_match('/^(' . $datum . '(?:\s*(?:-|–|bis)\s*' . $datum . ')?)\s*:\s*(\S.*)$/su', $titel, $m)) {
            $zeitraum = preg_replace('/\s*(?:-|–)\s*/u', ' – ', $m[1]);
            $text = $m[2];
        }
        $out[] = ['id' => (string) ($s['id'] ?? ''), 'zeitraum' => $zeitraum, 'text' => $text, 'von' => $von, 'bis' => $bis, 'link' => (string) ($s['link'] ?? '')];
    }
    usort($out, function ($a, $b) {
        return [$a['von'], $a['id']] <=> [$b['von'], $b['id']];
    });

    return array_slice($out, 0, NB_AUSBLICK_MAX);
}

/**
 * Der Ausblick als Liste im Stil der Meldungen: links der Zeitraum, wie ihn die
 * Nordbahn im Titel nennt (leer, wenn der Titel keinen voranstellt), rechts der Text
 * mit Link zum Sonderfahrplan. $ausblendbar: mit Knopf zum Wegklicken (Startseite,
 * Kennung sf:<id>), siehe nb_weg_knopf(). Leer ohne Eintrag. Die Liste rendert nur
 * der Server, sie enthaelt nichts, was sich mit der Uhrzeit aendert.
 */
function nb_render_ausblick(array $items, $ausblendbar = false)
{
    if (!$items) {
        return '';
    }
    $html = '<ol class="feed" id="ausblick-feed">';
    foreach ($items as $it) {
        $weg = $ausblendbar && $it['id'] !== '';
        $titel = $it['link'] !== '' ? '<a href="' . nb_e($it['link']) . '" rel="noopener nofollow">' . nb_e($it['text']) . '</a>' : nb_e($it['text']);
        $html .= '<li class="is-heute"' . ($weg ? ' data-weg-id="' . nb_e('sf:' . $it['id']) . '"' : '') . '>'
            . '<div class="feed__time">' . nb_e($it['zeitraum']) . '</div><div>'
            . '<p class="feed__kicker feed__kicker--plan">Sonderfahrplan</p>'
            . '<p class="feed__title">' . $titel . '</p></div>'
            . ($weg ? nb_weg_knopf('feed__weg', 'Sonderfahrplan') : '') . '</li>';
    }

    return $html . '</ol>';
}

/**
 * Karte 3: Fahrplanlage nach dem Anteil betroffener Zuege (wie renderBetrieb im Script).
 * Mit $bau (nb_baufahrplan) sind Fahrten ueber Altona planmaessig: die Karte ist dann
 * mindestens gelb und nennt den Sonderfahrplan, gezaehlt werden nur Ausfaelle und
 * Verspaetungen.
 */
function nb_status_betrieb($abf, $bau = null)
{
    if (!$abf || empty($abf['richtungen'])) {
        return ['level' => 'unknown', 'title' => 'Lade Nordbahn …', 'detail' => ''];
    }
    $total = 0;
    $ausfaelle = 0;
    $umleitungen = 0;
    $verspaetet = 0;
    $maxDelay = 0;
    $teil = 0;
    $teilOrt = '';
    foreach (['hin', 'rueck'] as $key) {
        foreach (array_slice($abf['richtungen'][$key] ?? [], 0, 6) as $d) {
            if (!empty($d['ersatz_fuer'])) {
                continue;
            }
            $total++;
            $rb60 = preg_match('/RB\s?60/i', $d['linie'] ?? '');
            $altona = !$rb60 && (stripos($d['ab'] ?? '', 'altona') !== false || stripos($d['ziel'] ?? '', 'altona') !== false || !empty($d['ersatz']));
            if (!empty($d['teil']) && empty($d['teil']['plan'])) {
                $teil++;
                $teilOrt = $d['teil']['name'] ?? '';
            } elseif (!empty($d['ausfall']) && empty($d['ersatz'])) {
                $ausfaelle++;
            } elseif ($altona && !$bau) {
                $umleitungen++;
            } elseif (($d['verspaetung'] ?? 0) >= 10) {
                $verspaetet++;
                $maxDelay = max($maxDelay, (int) $d['verspaetung']);
            }
        }
    }
    $betroffen = $ausfaelle + $umleitungen + $verspaetet + $teil;
    $bauText = $bau ? nb_baufahrplan_text($bau) : '';
    if (!$total || !$betroffen) {
        return $bau
            ? ['level' => 'warn', 'title' => 'Nordbahn fährt nach Baufahrplan', 'detail' => $bauText]
            : ['level' => 'ok', 'title' => 'Nordbahn fährt planmäßig', 'detail' => ''];
    }
    $parts = [];
    if ($ausfaelle) {
        $parts[] = nb_plural($ausfaelle, 'Zugausfall', 'Zugausfälle');
    }
    if ($teil) {
        $parts[] = nb_plural($teil, 'Zug', 'Züge') . ' nur ab/bis ' . $teilOrt . (stripos($teilOrt, 'pinneberg') !== false ? ', dazwischen S-Bahn' : '');
    }
    if ($umleitungen) {
        $parts[] = $umleitungen === 1 ? 'Umleitung über Altona' : $umleitungen . ' Umleitungen über Altona';
    }
    if ($verspaetet) {
        $parts[] = 'Verspätungen bis ' . $maxDelay . ' Min';
    }
    $anteil = $betroffen / $total;
    $level = $anteil > NB_BETRIEB_ALERT_ANTEIL ? 'alert' : 'warn';

    return [
        'level'  => $level,
        'title'  => $level === 'alert' ? 'Nordbahn gestört' : ($bau ? 'Nordbahn fährt nach Baufahrplan' : 'Nordbahn beeinträchtigt'),
        'detail' => ($bau ? $bauText . ' · ' : '') . $betroffen . ' von ' . $total . ' Zügen (' . round($anteil * 100) . ' %): ' . implode(', ', $parts),
    ];
}

/**
 * Braucht der Pendler gerade die S3 als Ausweg? Nur dann zeigt die Startseite Lagekarte
 * und Tafeln der S3 (wie s3Noetig im Script). Im Normalbetrieb kennt jeder Pendler seine
 * S-Bahn, dort waere sie nur ein Fremdkoerper. Gezaehlt werden dieselben Zuege wie bei
 * nb_status_betrieb: ein Ausfall, ein Zug nur ab/bis einem Zwischenhalt oder eine
 * Verspaetung ab NB_S3_VERSPAETUNG_MIN Minuten. Fahrten ueber Altona (Umleitung,
 * Baufahrplan) zaehlen nicht, ab Pinneberg faehrt dann ja trotzdem ein Zug.
 */
function nb_s3_noetig($abf)
{
    if (!$abf || empty($abf['richtungen'])) {
        return false;
    }
    foreach (['hin', 'rueck'] as $key) {
        foreach (array_slice($abf['richtungen'][$key] ?? [], 0, 6) as $d) {
            if (!empty($d['ersatz_fuer'])) {
                continue;
            }
            if (!empty($d['teil']) && empty($d['teil']['plan'])) {
                return true;
            }
            if (!empty($d['ausfall']) && empty($d['ersatz'])) {
                return true;
            }
            if (empty($d['ausfall']) && ($d['verspaetung'] ?? 0) >= NB_S3_VERSPAETUNG_MIN) {
                return true;
            }
        }
    }

    return false;
}

/** Gesamtlage fuer das Vorschaubild: alert > warn > ok, sonst info. */
function nb_overall_level(array $cards)
{
    $levels = array_column($cards, 'level');
    if (in_array('alert', $levels, true)) {
        return 'alert';
    }
    if (in_array('warn', $levels, true)) {
        return 'warn';
    }
    if ($cards['infra']['level'] === 'ok') {
        return 'ok';
    }

    return 'info';
}

/**
 * Eine Lagekarte. Mit $st['link'] fuehrt die ganze Karte zur Meldung (Eilmeldung oder
 * Stoerung): der Link sitzt im Titel und deckt per ::after die Karte ab. Ohne Link
 * reine Anzeige.
 */
function nb_render_status_card($id, array $st, $versteckt = false)
{
    $link = (string) ($st['link'] ?? '');
    $html = '<div class="card status status--' . nb_e($st['level']) . ($link !== '' ? ' status--link' : '') . '" id="' . nb_e($id) . '" data-ssr' . ($versteckt ? ' hidden' : '') . '>';
    // Statuspunkt, Farbe aus der Stufe (wie vor jeder Abfahrt)
    $html .= '<div class="status__icon" aria-hidden="true"></div>';
    // h2: die Lagekarten stehen direkt unter der h1, die Abschnitte darunter sind ebenfalls h2
    $html .= '<h2 class="status__title">' . ($link !== '' ? '<a class="status__link" href="' . nb_e($link) . '">' . nb_e($st['title']) . '</a>' : nb_e($st['title']));
    if ($st['detail'] !== '') {
        $html .= '<small>' . nb_e($st['detail']) . '</small>';
    }
    $html .= '</h2></div>';

    return $html;
}

/* ---------- Lagekarten kompakt ----------
 * Sind alle Karten gruen, steht nur eine Karte "Alles planmaessig". Sonst
 * erscheinen nur die nicht gruenen Karten, die gruenen fasst eine Zeile darunter
 * zusammen. Unbekannte Karten ("Lade …") zaehlen nicht als gruen. */

const NB_STATUS_NAMEN = ['infra' => 'Infrastruktur', 'eil' => 'Eilmeldungen', 'betrieb' => 'Nordbahn', 's3' => 'S3'];

/** "A", "A und B", "A, B und C" (wie aufzaehlung im Script). */
function nb_aufzaehlung(array $teile)
{
    $letzter = array_pop($teile);

    return $teile ? implode(', ', $teile) . ' und ' . $letzter : (string) $letzter;
}

/** Zusammenfassung der Lagekarten (wie renderKompakt im Script): alles (bool), detail, rest (Text der Sammelzeile), versteckt je Karte. */
function nb_status_kompakt(array $cards)
{
    $gruen = [];
    foreach ($cards as $key => $st) {
        if ($st['level'] === 'ok') {
            $gruen[] = NB_STATUS_NAMEN[$key] ?? $key;
        }
    }
    $alles = count($gruen) === count($cards);
    $detail = 'Keine Störung oder Eilmeldung, Nordbahn' . (isset($cards['s3']) ? ' und S3' : '') . ' planmäßig';
    if (($cards['eil']['detail'] ?? '') !== '') {
        $detail .= ' · ' . str_replace('Letzte ', 'letzte Eilmeldung ', $cards['eil']['detail']);
    }
    $versteckt = [];
    foreach ($cards as $key => $st) {
        $versteckt[$key] = $alles || $st['level'] === 'ok';
    }

    return ['alles' => $alles, 'detail' => $detail, 'rest' => !$alles && $gruen ? nb_aufzaehlung($gruen) . ' ok' : '', 'versteckt' => $versteckt];
}

/**
 * Karte einer laufenden Infrastrukturstoerung. $ausblendbar: mit Knopf zum
 * Wegklicken (Startseite), bis zum Start des Scripts versteckt, siehe nb_weg_knopf().
 */
function nb_render_incident(array $s, $ausblendbar = false)
{
    $rows = [];
    $abschnitte = [];
    foreach ($s['abschnitte'] ?? [] as $a) {
        $teil = implode(' – ', array_filter([$a['von'] ?? '', $a['bis'] ?? '']));
        if (!empty($a['strecke'])) {
            $teil .= ' (Strecke ' . $a['strecke'] . ')';
        }
        if ($teil !== '') {
            $abschnitte[] = $teil;
        }
    }
    $rows['Abschnitt'] = $abschnitte ? implode(', ', $abschnitte) : implode(', ', $s['betriebsstellen'] ?? []);
    $rows['Auswirkung'] = implode(', ', array_unique(array_filter(array_map('nb_wirkung_lesbar', $s['wirkungen'] ?? []))));
    $rows['Einschränkung'] = !empty($s['einschraenkung']) ? mb_strtoupper(mb_substr($s['einschraenkung'], 0, 1)) . mb_substr($s['einschraenkung'], 1) : '';

    // Zeitraum als Satz plus Zeitbalken (wie renderIncident im Script). "abgelaufen" heisst:
    // das gemeldete Ende ist vorbei, die Stoerung dauert aber an.
    $now = time();
    $start = nb_ts($s['beginn'] ?? '') ?? $now;
    $ende = nb_ts($s['ende'] ?? '');
    $abgelaufen = !empty($s['abgelaufen']);
    $zeitraum = '<p class="zeitraum">' . nb_e(nb_zeitraum_satz($start, $ende, $now, null, $abgelaufen)) . '</p>' . nb_render_zeitbalken($start, $ende, $now, $abgelaufen);

    // Liegt der Pendler-Text der KI vor, reichen Titel, Text und Zeitraum; die technischen
    // Details (Originalmeldung, Abschnitt, Wirkung, Einschraenkung) zeigt die Karte nur, solange
    // der Text noch fehlt.
    $ki = !empty($s['ki_titel']) || !empty($s['ki_text']);
    $titel = $ki && !empty($s['ki_titel']) ? $s['ki_titel'] : ($s['titel'] ?? 'Störung');
    $text = $ki && !empty($s['ki_text']) ? $s['ki_text'] : ($s['text'] ?? '');
    if ($ki) {
        $rows = [];
    }

    $weg = $ausblendbar && !empty($s['key']);
    $html = '<li class="card incident"' . ($weg ? ' data-weg-id="' . nb_e('st:' . $s['key']) . '"' : '') . '><h3 class="incident__title">' . nb_e($titel) . '</h3>';
    $link = !empty($s['key']) && function_exists('nb_link') ? nb_link('stoerung', $s['key'], $titel) : '';
    if ($text !== '') {
        $html .= '<p class="incident__text">' . nb_e($text) . ($ki && !empty($s['ki_text']) ? nb_ki_marke() : '') . '</p>';
    }
    $html .= $zeitraum;
    $rows = array_filter($rows, function ($v) { return $v !== ''; });
    if ($rows) {
        $html .= '<dl class="incident__meta">';
        foreach ($rows as $label => $value) {
            $html .= '<div><dt>' . nb_e($label) . '</dt><dd>' . nb_e($value) . '</dd></div>';
        }
        $html .= '</dl>';
    }
    if ($link !== '') {
        $html .= '<p class="incident__link"><a href="' . nb_e($link) . '">Details und Verlauf</a></p>';
    }
    if ($weg) {
        $html .= nb_weg_knopf('incident__weg', 'Störung');
    }
    $html .= '</li>';

    return $html;
}

/**
 * Knopf zum Wegklicken einer Meldung auf der Startseite. Der Eintrag traegt die
 * Kennung in data-weg-id (eil:<id>, st:<key>, hvv:<id>), das Script merkt sich
 * weggeklickte Kennungen im Browser (localStorage) und versteckt die Eintraege
 * beim naechsten Besuch wieder. Bis zum Start des Scripts bleibt der Knopf
 * versteckt, ohne JavaScript taete er nichts.
 */
function nb_weg_knopf($klasse, $art)
{
    return '<button type="button" class="' . $klasse . '" aria-label="' . nb_e($art . ' ausblenden') . '" title="Diese Meldung f&uuml;r mich ausblenden" hidden>&times;</button>';
}

/** Die letzten Eilmeldungen als Listeneintraege, neueste zuerst (wie renderFeed im Script). */
/**
 * Kennzahlen aus dem Stoerungs-Logbuch fuer die Statistik-Seite, ueber die
 * letzten $tage Tage. Gezaehlt wird nach Beginn (first_seen); die Dauer reicht bis zum letzten Zeitpunkt, zu dem
 * die Stoerung noch aktiv gemeldet war (last_seen), bei laufenden also bis jetzt.
 */
function nb_statistik(array $verlauf, $now = null, $tage = 30)
{
    $now = $now ?? time();
    $eintraege = [];
    $seit = null;
    $hinweise = 0;
    foreach ($verlauf as $e) {
        if (!is_array($e) || empty($e['key'])) {
            continue;
        }
        if (nb_stoerung_hinweis($e)) {
            $hinweise++;
            continue;
        }
        $start = nb_ts($e['first_seen'] ?? '');
        $ende = nb_ts($e['last_seen'] ?? '');
        if ($start === null || $ende === null) {
            continue;
        }
        $ende = max($start, $ende);
        $titel = trim((string) ($e['titel'] ?? 'Störung'));
        $ursache = trim(explode(' – ', $titel)[0]) ?: 'Störung';
        $eintraege[] = [
            'key'      => $e['key'],
            'titel'    => trim((string) (($e['ki_titel'] ?? '') !== '' ? $e['ki_titel'] : $titel)),
            'ursache'  => $ursache,
            'start'    => $start,
            'ende'     => $ende,
            'dauer'    => $ende - $start,
        ];
        $seit = $seit === null ? $start : min($seit, $start);
    }

    $imZeitraum = array_values(array_filter($eintraege, function ($e) use ($now, $tage) {
        return $e['start'] >= $now - $tage * 86400;
    }));
    $dauerZeitraum = array_sum(array_column($imZeitraum, 'dauer'));
    $laengste = null;
    foreach ($imZeitraum as $e) {
        if ($laengste === null || $e['dauer'] > $laengste['dauer']) {
            $laengste = $e;
        }
    }

    // Kalenderwochen (ISO), die den Zeitraum abdecken, aelteste zuerst, die laufende Woche zuletzt
    $wochen = [];
    $montag = strtotime('monday this week 00:00', $now);
    for ($i = (int) ceil($tage / 7); $i >= 0; $i--) {
        $von = strtotime('-' . $i . ' weeks', $montag);
        $bis = $von + 7 * 86400;
        $n = 0;
        $dauer = 0;
        foreach ($eintraege as $e) {
            if ($e['start'] >= $von && $e['start'] < $bis) {
                $n++;
                $dauer += $e['dauer'];
            }
        }
        $wochen[] = ['kw' => (int) date('W', $von), 'von' => $von, 'bis' => $bis - 1, 'n' => $n, 'dauer' => $dauer];
    }

    // Haeufigste Ursachen im Zeitraum
    $ursachen = [];
    foreach ($eintraege as $e) {
        if ($e['start'] < $now - $tage * 86400) {
            continue;
        }
        $u = $e['ursache'];
        if (!isset($ursachen[$u])) {
            $ursachen[$u] = ['name' => $u, 'n' => 0, 'dauer' => 0];
        }
        $ursachen[$u]['n']++;
        $ursachen[$u]['dauer'] += $e['dauer'];
    }
    usort($ursachen, function ($a, $b) {
        return [$b['n'], $b['dauer']] <=> [$a['n'], $a['dauer']];
    });

    return [
        'gesamt'   => count($eintraege),
        'seit'     => $seit,
        'zeitraum' => ['n' => count($imZeitraum), 'dauer' => $dauerZeitraum, 'schnitt' => $imZeitraum ? (int) round($dauerZeitraum / count($imZeitraum)) : 0, 'laengste' => $laengste],
        'wochen'   => $wochen,
        'ursachen' => array_slice(array_values($ursachen), 0, 6),
    ];
}

/* ---------- Statistik-Dashboard (statistik/) ---------- */

/** Adresse der Statistikseite mit Filter; Vorgaben fallen weg, damit die Adressen kurz bleiben. */
function nb_statistik_url(array $f, array $extra = [])
{
    $q = array_merge([
        'ansicht'  => $f['ansicht'] ?? 'zuege',
        'bhf'      => $f['bhf'],
        'betreiber' => $f['betreiber'] ?? 'nordbahn',
        'richtung' => $f['richtung'],
        'tage'     => $f['tage'],
    ], $extra);
    $vorgabe = ['ansicht' => 'zuege', 'bhf' => NORDBAHN_HEIMAT_DEFAULT, 'betreiber' => 'nordbahn', 'richtung' => 'beide', 'tage' => 30];
    foreach ($vorgabe as $k => $v) {
        if ((string) $q[$k] === (string) $v) {
            unset($q[$k]);
        }
    }

    return './' . ($q ? '?' . http_build_query($q) : '');
}

/** "87 %" bzw. "–" ohne Werte. */
function nb_prozent($anteil)
{
    return $anteil === null ? '–' : (int) round($anteil * 100) . ' %';
}

/** Kurzer Tag fuer Achse und Tooltip: "Mo 20.10." */
function nb_tag_kurz($tag)
{
    $ts = strtotime($tag . ' 12:00:00');

    return ['So', 'Mo', 'Di', 'Mi', 'Do', 'Fr', 'Sa'][(int) date('w', $ts)] . ' ' . date('d.m.', $ts);
}

/**
 * Verlauf je Werktag: Anteil der Fahrten, die verspaetet (oben) oder
 * ausgefallen (unten) waren. Die Hoehe ist der Anteil auf einer Skala bis
 * mindestens 20 %, in 10-Prozent-Schritten nach dem schlechtesten Tag, damit
 * Tage mit wenigen Fahrten nicht kleiner aussehen. Ein Tag ohne Problem zeigt
 * nur einen Strich. HTML statt SVG, Hoehen in 5-Prozent-Stufen (CSP ohne
 * Inline-Style).
 */
function nb_render_zug_verlauf(array $verlauf, $fenster = '')
{
    $maxAnteil = 0;
    foreach ($verlauf as $v) {
        $n = $v['puenktlich'] + $v['spaet'] + $v['ausfall'];
        if ($n) {
            $maxAnteil = max($maxAnteil, ($v['spaet'] + $v['ausfall']) / $n);
        }
    }
    $skala = max(20, (int) ceil(round($maxAnteil * 100, 1) / 10) * 10);
    $html = '<div class="verlauf__kopf"><span>' . nb_e($fenster) . '</span><span class="verlauf__skala" aria-hidden="true">' . $skala . ' %</span></div>';
    $html .= '<div class="verlauf" role="img" aria-label="Anteil verspäteter und ausgefallener Fahrten je Werktag, Skala bis ' . $skala . ' Prozent.">';
    foreach ($verlauf as $v) {
        $n = $v['puenktlich'] + $v['spaet'] + $v['ausfall'];
        $schlecht = $v['spaet'] + $v['ausfall'];
        // Werte fuer den Tooltip (seiten/statistik.php), title bleibt fuer ohne Script
        $daten = ' data-tag="' . nb_e(nb_tag_kurz($v['tag'])) . '"';
        if (!$n) {
            $html .= '<div class="verlauf__tag verlauf__tag--leer"' . $daten . ' data-leer="' . nb_e($v['beobachtet'] ? 'Keine passende Fahrt' : 'Nicht beobachtet') . '" title="' . nb_e(nb_tag_kurz($v['tag']) . ': ' . ($v['beobachtet'] ? 'keine passende Fahrt' : 'nicht beobachtet')) . '"></div>';
            continue;
        }
        $daten .= ' data-n="' . (int) $n . '" data-spaet="' . (int) $v['spaet'] . '" data-ausfall="' . (int) $v['ausfall'] . '"';
        $titel = nb_tag_kurz($v['tag']) . ': ' . (int) round(100 * $schlecht / $n) . ' % unpünktlich, ' . $v['spaet'] . ' verspätet, ' . $v['ausfall'] . ' ausgefallen von ' . $n;
        if (!$schlecht) {
            $html .= '<div class="verlauf__tag verlauf__tag--gut"' . $daten . ' title="' . nb_e($titel) . '"></div>';
            continue;
        }
        $html .= '<div class="verlauf__tag"' . $daten . ' data-h="' . nb_bar_stufe($schlecht / $n, $skala / 100) . '" title="' . nb_e($titel) . '">';
        foreach (['ausfall', 'spaet'] as $art) {
            if ($v[$art]) {
                $html .= '<span class="verlauf__seg verlauf__seg--' . $art . '" data-h="' . nb_bar_stufe($v[$art], $schlecht) . '"></span>';
            }
        }
        $html .= '</div>';
    }
    $html .= '</div>';
    // Achse: bei wenigen Tagen jeder Wochentag, sonst jeder Montag als Wochenanfang
    if ($verlauf) {
        $wenig = count($verlauf) <= 10;
        $html .= '<div class="verlauf__achse" aria-hidden="true">';
        foreach ($verlauf as $v) {
            $ts = strtotime($v['tag'] . ' 12:00:00');
            $text = $wenig ? nb_tag_kurz($v['tag']) : (date('N', $ts) === '1' ? date('j.n.', $ts) : '');
            $html .= '<span class="verlauf__marke">' . ($text !== '' ? '<span>' . nb_e($wenig ? substr($text, 0, 2) : $text) . '</span>' : '') . '</span>';
        }
        $html .= '</div>';
    }

    return $html;
}

/** Hamburger Abfahrtsbahnhof der Rueckrichtung in Langform. */
function nb_hamburg_ab($ab)
{
    return ['Hbf' => 'Hamburg Hbf', 'Altona' => 'Altona', 'Dammtor' => 'Dammtor'][$ab] ?? ($ab !== '' ? $ab : 'Hamburg');
}

/** Rangliste der Zuege (aus zl_ranglisten): Abfahrt, Linie, Richtung, Anteil puenktlich. */
function nb_render_zug_top(array $zuege)
{
    if (!$zuege) {
        return '<p class="feed__empty">Noch zu wenige Fahrten.</p>';
    }
    $h = '<ol class="top">';
    foreach ($zuege as $z) {
        $weg = $z['dir'] === 'hin' ? 'nach ' . $z['ziel'] : 'ab ' . nb_hamburg_ab($z['ab']);
        $teile = [];
        if ($z['spaet']) {
            $teile[] = $z['spaet'] . '× zu spät';
        }
        if ($z['ausfall']) {
            $teile[] = $z['ausfall'] . '× Ausfall';
        }
        if (!$teile) {
            $teile[] = $z['schnitt'] >= 0.05 ? 'Ø +' . number_format($z['schnitt'], 1, ',', '') . ' Min.' : 'immer pünktlich';
        }
        $h .= '<li class="top__zug" title="' . (int) $z['fahrten'] . ' Fahrten beobachtet"><span class="top__zeit">' . nb_e($z['plan']) . '</span>' . nb_render_linie($z['linie'])
            . '<span class="top__text"><span class="top__weg">' . nb_e($weg) . '</span><span class="top__info">' . nb_e(implode(' · ', $teile)) . '</span></span>'
            . '<span class="top__quote top__quote--' . ($z['quote'] >= 0.9 ? 'gut' : ($z['quote'] >= 0.75 ? 'mittel' : 'schlecht')) . '">' . nb_e(nb_prozent($z['quote'])) . '<small>pünktlich</small></span></li>';
    }

    return $h . '</ol>';
}

/**
 * Aufgehobene Stoerungen aus dem Logbuch, juengste zuerst. Aktive (noch in
 * stoerungen gemeldete) bleiben draussen, die stehen oben in den Karten.
 * Titel und Text nehmen den Pendler-Text der KI, wenn es ihn gibt.
 */
function nb_verlauf_items(array $data, $mitAktiven = false)
{
    $aktiv = [];
    foreach ($data['stoerungen'] ?? [] as $s) {
        if (!empty($s['key'])) {
            $aktiv[$s['key']] = true;
        }
    }
    $out = [];
    foreach ($data['stoerungen_verlauf'] ?? [] as $e) {
        if (!is_array($e) || empty($e['key']) || (!$mitAktiven && isset($aktiv[$e['key']])) || nb_stoerung_hinweis($e)) {
            continue;
        }
        $start = nb_ts($e['first_seen'] ?? '');
        $ende = nb_ts($e['last_seen'] ?? '');
        if ($start === null || $ende === null) {
            continue;
        }
        $laeuft = isset($aktiv[$e['key']]);
        $out[] = [
            'key'     => $e['key'],
            'titel'   => trim((string) (($e['ki_titel'] ?? '') !== '' ? $e['ki_titel'] : ($e['titel'] ?? 'Störung'))),
            'text'    => trim((string) ($e['ki_text'] ?? '')),
            'start'   => $start,
            'ende'    => max($start, $ende),
            'aktiv'   => $laeuft,
            'wichtig' => nb_wichtig_stoerung($e, $start, $laeuft ? time() : max($start, $ende)),
        ];
    }
    // Juengster Beginn zuerst, wie im Archiv
    usort($out, function ($a, $b) {
        return $b['start'] <=> $a['start'];
    });

    return $out;
}

/* ---------- Wichtige Meldungen ----------
 * Die Rubrik "Wichtig" filtert aus Stoerungen und Eilmeldungen das heraus, was
 * viele Pendler betrifft. Ein explizites Feld 'wichtig' (z. B. aus n8n) gewinnt,
 * sonst gelten die Regeln unten. Die FAQ beschreibt sie in Alltagssprache. */

/** Stoerung: schwere Einschraenkung, Ausfall/Umleitung/Ersatzverkehr/Sperrung als Wirkung oder ab zwei Stunden Dauer. */
function nb_wichtig_stoerung(array $s, $start, $ende)
{
    if (nb_stoerung_hinweis($s)) {
        return false;
    }
    if (isset($s['wichtig'])) {
        return (bool) $s['wichtig'];
    }
    if (mb_strtolower(trim((string) ($s['einschraenkung'] ?? ''))) === 'schwer') {
        return true;
    }
    foreach ((array) ($s['wirkungen'] ?? []) as $w) {
        if (preg_match('/ausfall|umleitung|ersatzverkehr|sperr|zurückgehalten/iu', (string) $w)) {
            return true;
        }
    }

    return $ende - $start >= 2 * 3600;
}

/** Eilmeldung: Ersatzverkehr, Sperrung, Streik, Bauarbeiten, Unwetter, Infrastruktur oder mehrere Zuege bzw. ein Zeitraum; einzelne kurzfristige Zugausfaelle nicht. */
function nb_wichtig_eilmeldung($titel, $text, $original = '')
{
    $t = mb_strtolower(trim($titel . ' ' . $original . ' ' . $text), 'UTF-8');

    return (bool) preg_match('/ersatzverkehr|schienenersatz|\bsev\b|sperr|streik|sonderfahrplan|bauarbeiten|baustell|unwetter|sturm|hochwasser|stellwerk|signalst|oberleitung|weichenst|polizei|feuerwehr|notarzt|personen im gleis|unfall|brand|evakuier|mehrere z|alle z|keine z|sämtliche|ganztägig|den ganzen tag|bis \d{1,2}([:.]\d{2})? uhr|bis (ca\. )?\d{1,2} uhr/u', $t);
}

/** Setzt 'wichtig' an allen Meldungen im Datensatz, damit das Script dieselbe Einstufung bekommt. */
function nb_wichtig_markieren(array $data, $now = null)
{
    $now = $now ?? time();
    foreach (['stoerungen', 'stoerungen_verlauf'] as $liste) {
        foreach ($data[$liste] ?? [] as $i => $s) {
            if (!is_array($s)) {
                continue;
            }
            $start = nb_ts($s['first_seen'] ?? ($s['beginn'] ?? '')) ?? $now;
            $ende = $liste === 'stoerungen' ? $now : (nb_ts($s['last_seen'] ?? '') ?? $start);
            $data[$liste][$i]['wichtig'] = nb_wichtig_stoerung($s, $start, max($start, $ende));
        }
    }
    foreach (['eilmeldungen', 'eilmeldungen_live'] as $liste) {
        foreach ($data[$liste] ?? [] as $i => $e) {
            if (is_array($e) && !isset($e['wichtig'])) {
                $data[$liste][$i]['wichtig'] = nb_wichtig_eilmeldung($e['ki_titel'] ?? '', $e['ki_text'] ?? '', $e['title'] ?? '');
            }
        }
    }

    return $data;
}

/**
 * Wichtige Stoerungen (auch laufende) und Eilmeldungen in einer Liste, juengste
 * zuerst. Felder: art (stoerung|eilmeldung), ts, titel, text, link, dazu key/start/
 * ende/aktiv bei Stoerungen und id bei Eilmeldungen.
 */
function nb_wichtig_items(array $data, $now = null)
{
    $now = $now ?? time();
    $out = [];
    foreach (nb_verlauf_items($data, true) as $it) {
        if ($it['wichtig']) {
            $out[] = ['art' => 'stoerung', 'ts' => $it['start'], 'titel' => $it['titel'], 'text' => $it['text'], 'link' => nb_link('stoerung', $it['key'], $it['titel']),
                'key' => $it['key'], 'start' => $it['start'], 'ende' => $it['aktiv'] ? $now : $it['ende'], 'aktiv' => $it['aktiv']];
        }
    }
    foreach (nb_items($data) as $it) {
        if ($it['wichtig']) {
            $titel = $it['title'] !== '' ? $it['title'] : $it['id'];
            $out[] = ['art' => 'eilmeldung', 'ts' => $it['stand'] ?? $it['ts'], 'titel' => $titel, 'text' => $it['text'], 'link' => nb_link('eilmeldung', $it['id'], $titel), 'id' => $it['id']];
        }
    }
    usort($out, function ($a, $b) {
        return $b['ts'] <=> $a['ts'];
    });

    return $out;
}

/**
 * Ein Eintrag der Wichtig-Listen (Rubrik, Titel, Text, bei Stoerungen Ende und Dauer).
 * $ausblendbar: mit Knopf zum Wegklicken, siehe nb_weg_knopf().
 */
function nb_render_wichtig_eintrag(array $it, $now, $mitTag = true, $ausblendbar = false)
{
    $zeit = $mitTag ? nb_fmt_wann($it['ts'], $now) : nb_fmt_uhr($it['ts']);
    $rubrik = $it['art'] === 'stoerung' ? 'St&ouml;rung' : 'Eilmeldung';
    $meta = [];
    if ($it['art'] === 'stoerung') {
        $meta[] = $it['aktiv'] ? 'dauert an, bisher ' . nb_dauer($it['ende'] - $it['start']) : nb_fmt_bis($it['start'], $it['ende'], $now) . ' · ' . nb_dauer($it['ende'] - $it['start']);
    }

    $wegId = $it['art'] === 'stoerung' ? (($it['key'] ?? '') !== '' ? 'st:' . $it['key'] : '') : (($it['id'] ?? '') !== '' ? 'eil:' . $it['id'] : '');
    $weg = $ausblendbar && $wegId !== '';

    return '<li' . (nb_ist_heute($it['ts'], $now) ? ' class="is-heute"' : '') . ($weg ? ' data-weg-id="' . nb_e($wegId) . '"' : '') . '><div class="feed__time">' . nb_e($zeit) . '</div><div>'
        . '<p class="feed__kicker feed__kicker--' . $it['art'] . '">' . $rubrik . ($it['art'] === 'stoerung' && $it['aktiv'] ? ' <span class="dep__ab dep__ab--aktiv">aktiv</span>' : '') . '</p>'
        . '<p class="feed__title"><a href="' . nb_e($it['link']) . '">' . nb_e($it['titel']) . '</a></p>'
        . ($meta || $it['text'] !== '' ? '<p class="feed__meta">' . nb_e(implode('', $meta)) . ($meta && $it['text'] !== '' ? '<br>' : '') . nb_e($it['text']) . ($it['text'] !== '' ? nb_ki_marke() : '') . '</p>' : '')
        . '</div>'
        . ($weg ? nb_weg_knopf('feed__weg', $it['art'] === 'stoerung' ? 'Störung' : 'Eilmeldung') : '')
        . '</li>';
}

/** Seite /news/: ein Abschnitt je Tag. */
function nb_render_news(array $items, $now = null)
{
    $now = $now ?? time();
    if (!$items) {
        return '<section class="section"><ol class="feed card"><li><p class="feed__empty">Noch keine wichtige Meldung erfasst.</p></li></ol></section>';
    }
    $html = '';
    foreach (nb_nach_tag($items, function ($it) { return $it['ts']; }) as $tag) {
        $html .= '<section class="section"><h2 class="section__title">' . nb_e(nb_fmt_tag_lang($tag['ts'], $now)) . '</h2><ol class="feed card">';
        foreach ($tag['items'] as $it) {
            $html .= nb_render_wichtig_eintrag($it, $now, false);
        }
        $html .= '</ol></section>';
    }

    return $html;
}

/* ---------- S-Bahn S3 und HVV-Meldungen (inc/geofox.php) ---------- */

/** Letzter Geofox-Stand aus dem Cache, null wenn fehlend, unbrauchbar oder aelter als NB_ABF_MAX_AGE_S. */
function nb_read_geofox($stadt = GF_STADT_DEFAULT)
{
    $gf = nordbahn_read_json(gf_cache_file($stadt));
    if (!is_array($gf) || empty($gf['ok']) || empty($gf['fetched_at']) || !is_array($gf['s3'] ?? null)) {
        return null;
    }
    $ts = nb_ts($gf['fetched_at']);
    if ($ts === null || time() - $ts > NB_ABF_MAX_AGE_S) {
        return null;
    }

    return $gf;
}

/** Karte 4: S3 zwischen Pinneberg und Hamburg; die Regel rechnet gf_status, hier nur die Anzeige. */
function nb_status_s3($gf)
{
    if ($gf === null) {
        return ['level' => 'unknown', 'title' => 'Lade S3 …', 'detail' => ''];
    }
    if (empty($gf['ok']) || !is_array($gf['s3'] ?? null)) {
        return ['level' => 'unknown', 'title' => 'S3-Lage unbekannt', 'detail' => ''];
    }

    return ['level' => $gf['s3']['level'] ?? 'unknown', 'title' => (string) ($gf['s3']['title'] ?? 'S3'), 'detail' => (string) ($gf['s3']['detail'] ?? '')];
}

/**
 * Linienname als farbiger Tag wie auf der Livekarte (Klasse linie--rb61 usw. in dashboard.css).
 */
function nb_render_linie($linie)
{
    $linie = (string) $linie;
    return '<span class="linie linie--' . nb_e(preg_replace('/[^a-z0-9]/', '', strtolower($linie))) . '">' . nb_e($linie) . '</span>';
}

/**
 * Platzhalterzeilen fuer eine Abfahrtstafel, solange die Abfahrten noch laden (wie
 * skelettZeilen im Script). Die Nordbahn-Tafel haengt am Bahnhof, den nur der Browser
 * kennt, der Server kann sie also nicht fuellen; mit Platzhaltern in der Hoehe echter
 * Zeilen steht die Seite trotzdem von Anfang an ruhig. Ohne JavaScript bleiben sie
 * unsichtbar (dashboard.css), Screenreader hoeren nur "Lade Abfahrten".
 */
function nb_render_board_skelett($zeilen = 6)
{
    $zeile = '<li class="dep dep--skelett" aria-hidden="true"><span class="dep__dot"></span>'
        . '<div class="dep__time"><span class="skelett"></span></div><div class="dep__line"><span class="skelett"></span></div>'
        . '<div class="dep__dest"><span class="skelett"></span></div><div class="dep__platform"><span class="skelett"></span></div></li>';

    // Der Text fuer Screenreader steht hinten, damit die erste Platzhalterzeile wie jede erste Zeile ohne Linie beginnt
    return str_repeat($zeile, max(1, (int) $zeilen)) . '<li class="visually-hidden board__lade">Lade Abfahrten …</li>';
}

/**
 * Welche Richtung steht vorn? Vormittags die Fahrt in die Stadt, ab 12 Uhr deutscher
 * Zeit der Rueckweg (wie aktuelleRichtung im Script). Der Server setzt Klassen und
 * Tabs schon so, damit beim Start des Scripts nichts umsortiert wird.
 */
function nb_richtung_jetzt($now = null)
{
    return (int) (new DateTime('@' . ($now ?? time())))->setTimezone(new DateTimeZone('Europe/Berlin'))->format('G') >= 12 ? 'rueck' : 'hin';
}

/** Haus-Symbol fuer "Mein Bahnhof" (Routenleiste, Chip, Auswahl). */
function nb_route_haus()
{
    return '<svg class="haus" viewBox="0 0 16 16" fill="currentColor" aria-hidden="true"><path d="M8 1.5 1.5 7h2v7h3.5v-4h2v4h3.5V7h2z"/></svg>';
}

/** Bahnhoefe der Strecke fuer die Auswahl im Browser (id, name, ast), als JSON. */
function nb_route_bahnhoefe()
{
    $out = [];
    foreach (NORDBAHN_BAHNHOEFE as $id => $bhf) {
        $out[] = ['id' => $id, 'name' => $bhf['name'], 'ast' => $bhf['ast']];
    }

    return json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}

/**
 * Routenleiste "Von ⇄ Nach" ueber den Tafeln. Der Server zeigt den Vorgabe-Bahnhof
 * und Hamburg in der Richtung der Tageszeit; das Script setzt die gemerkte Strecke
 * ein und oeffnet bei einem Tipp die Auswahl. Ohne JavaScript bleibt sie verborgen.
 */
function nb_render_route($heimat, $richtung)
{
    $heim = '<small>Von</small><b><span class="route__name">' . nb_e(NORDBAHN_BAHNHOEFE[$heimat]['name']) . '</span>' . nb_route_haus() . '</b>';
    $hh = '<b><span class="route__name">Hamburg</span></b>';
    $von = $richtung === 'rueck' ? '<small>Von</small>' . $hh : $heim;
    $nach = $richtung === 'rueck' ? str_replace('<small>Von</small>', '<small>Nach</small>', $heim) : '<small>Nach</small>' . $hh;
    $tausch = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M7 4 3 8l4 4"/><path d="M3 8h14"/><path d="m17 20 4-4-4-4"/><path d="M21 16H7"/></svg>';

    return '<div class="route" id="route" role="group" aria-label="Strecke">'
        . '<button type="button" class="route__feld" id="route-von" data-feld="von" aria-haspopup="dialog">' . $von . '</button>'
        . '<button type="button" class="route__tausch" id="route-tausch" aria-label="Start und Ziel tauschen">' . $tausch . '</button>'
        . '<button type="button" class="route__feld" id="route-nach" data-feld="nach" aria-haspopup="dialog">' . $nach . '</button>'
        . '</div>';
}

/** Stationen der S-Bahn-Auswahl fuer das Script (JSON), siehe GF_SBAHN_STATIONEN. */
function nb_sbahn_stationen()
{
    $out = [];
    foreach (GF_SBAHN_STATIONEN as $id => $st) {
        $out[] = ['id' => $id, 'name' => $st['name'], 'kurz' => $st['kurz'], 'gruppe' => $st['gruppe'], 'pos' => $st['pos']];
    }

    return json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}

/**
 * Eigene Routenleiste der S-Bahn. Der Server zeigt Pinneberg und Hamburg Hbf in der
 * Richtung der Tageszeit; das Script setzt die gemerkte Strecke ein.
 */
function nb_render_sbahn_route($richtung)
{
    $pin = '<b><span class="route__name">Pinneberg</span></b>';
    $hbf = '<b><span class="route__name">Hamburg Hbf</span></b>';
    $tausch = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M7 4 3 8l4 4"/><path d="M3 8h14"/><path d="m17 20 4-4-4-4"/><path d="M21 16H7"/></svg>';

    return '<div class="route" id="sroute" role="group" aria-label="S-Bahn-Strecke">'
        . '<button type="button" class="route__feld" id="sroute-von" data-feld="von" aria-haspopup="dialog"><small>Von</small>' . ($richtung === 'rueck' ? $hbf : $pin) . '</button>'
        . '<button type="button" class="route__tausch" id="sroute-tausch" aria-label="Start und Ziel der S-Bahn tauschen">' . $tausch . '</button>'
        . '<button type="button" class="route__feld" id="sroute-nach" data-feld="nach" aria-haspopup="dialog"><small>Nach</small>' . ($richtung === 'rueck' ? $pin : $hbf) . '</button>'
        . '</div>';
}

/** Klassen einer Tafelgruppe fuer die Richtung (wie orderBoards im Script). */
function nb_boards_klasse($richtung)
{
    return 'boards' . ($richtung === 'rueck' ? ' boards--rueck-first boards--nur-rueck' : ' boards--nur-hin');
}

/** Ankunft am Ziel des Pendlers ("an Altona 10:27", verspaetet mit Istzeit), leer ohne Laufweg. */
function nb_render_s3_ankunft(array $d)
{
    $an = $d['an'] ?? null;
    if (!is_array($an) || !empty($d['ausfall']) || ($zeit = nb_ts($an['zeit'] ?? '')) === null) {
        return '';
    }
    if (!empty($an['ausfall'])) {
        return '<small class="dep__an dep__an--ausfall">Halt ' . nb_e($an['name'] ?? '') . ' entfällt</small>';
    }
    $late = (int) ($an['verspaetung'] ?? 0) >= 3 && ($ist = nb_ts($an['ist'] ?? '')) !== null;

    $ort = ($an['name'] ?? '') === ($d['ziel'] ?? '') ? '' : ($an['name'] ?? '') . ' ';

    $hm = function ($ts) {
        return nb_e((new DateTime('@' . (int) $ts))->setTimezone(new DateTimeZone('Europe/Berlin'))->format('H:i'));
    };

    // verspaetet: erwartete Ankunft rot, die Planzeit durchgestrichen dahinter (wie ankunftSpaet im Script)
    return '<small class="dep__an">an ' . nb_e($ort)
        . ($late ? '<span class="dep__an-spaet">' . $hm($ist) . '</span>&nbsp;<s class="dep__an-plan">' . $hm($zeit) . '</s>' : $hm($zeit)) . '</small>';
}

/** S3-Abfahrten ab Pinneberg als Zeilen der Abfahrtstafel (wie renderS3 im Script). */
function nb_render_s3_abfahrten(array $liste, $ab = 'Pinneberg')
{
    $html = '';
    $next = false;
    foreach ($liste as $d) {
        if (($d['ab'] ?? '') !== $ab) {
            continue;
        }
        $late = empty($d['ausfall']) && ($d['delay_min'] ?? 0) >= 3;
        $cls = 'dep' . (!empty($d['ausfall']) ? ' dep--cancelled' : ($late ? ' dep--late' : ''));
        if (empty($d['ausfall']) && !$next) {
            $cls .= ' dep--next';
            $next = true;
        }
        $zeit = nb_ts($d['zeit'] ?? '');
        $planText = nb_e($zeit ? nb_fmt_uhr($zeit) : '--:--');
        // verspaetet: erwartete Zeit gross und rot, die Planzeit durchgestrichen mit "+5" darunter (wie zeitSpaet im Script)
        $zeitHtml = $late
            ? '<span class="dep__ist">' . nb_e(nb_fmt_uhr(nb_ts($d['ist']) ?? $zeit)) . '</span><small class="dep__plan"><s>' . $planText . '</s>&nbsp;<b>+' . (int) $d['delay_min'] . '</b></small>'
            : $planText . (!empty($d['ausfall']) ? '<small>fällt aus</small>' : '');
        $html .= '<li class="' . $cls . '"><span class="dep__dot"></span><div class="dep__time">' . $zeitHtml . '</div>'
            . '<div class="dep__line">' . nb_render_linie($d['linie'] ?? 'S3') . '</div>'
            . '<div class="dep__dest"><span class="dep__ziel">' . nb_e($d['ziel'] ?? '') . '</span>' . nb_render_s3_ankunft($d) . '</div>'
            . '<div class="dep__platform">' . (($d['gleis'] ?? '') !== '' ? 'Gl. ' . nb_e($d['gleis']) : '') . '</div></li>';
    }
    if ($html === '') {
        return '<li><p class="board__empty">Keine S3-Abfahrt in den nächsten 60 Minuten gemeldet.</p></li>';
    }

    return $html;
}

/** Gueltigkeit einer HVV-Meldung als Text: "bis Fr., 17.10., 04:00 Uhr" bzw. "ab …". */
function nb_meldung_zeitraum(array $m, $now)
{
    $von = nb_ts($m['von'] ?? '');
    $bis = nb_ts($m['bis'] ?? '');
    if (!empty($m['aktiv'])) {
        return $bis !== null ? nb_fmt_bis($now, $bis, $now) : 'bis auf Weiteres';
    }
    if ($von !== null && $von > $now) {
        return 'ab ' . nb_fmt_wann($von, $now, true) . ($bis !== null ? ' ' . nb_fmt_bis($von, $bis, $now) : '');
    }

    return $bis !== null ? 'war ' . nb_fmt_bis($von ?? $bis, $bis, $now) : '';
}

/** Eine aktuelle HVV-Meldung als Listeneintrag (wie hvvEintrag im Script): Rubrik, Linien, Zeitraum, Text. */
/** Eine aktuelle HVV-Meldung als Listeneintrag; $ausblendbar wie bei nb_render_wichtig_eintrag(). */
function nb_render_hvv_eintrag(array $m, $now, $ausblendbar = false)
{
    $weg = $ausblendbar && ($m['id'] ?? '') !== '';
    $meta = [];
    if (!empty($m['linien'])) {
        $meta[] = implode(', ', $m['linien']);
    }
    $zeitraum = nb_meldung_zeitraum($m, $now);
    if ($zeitraum !== '') {
        $meta[] = $zeitraum;
    }
    $text = (string) ($m['text'] ?? '');
    if (mb_strlen($text) > 300) {
        $text = rtrim(mb_substr($text, 0, 300)) . ' …';
    }
    $von = nb_ts($m['von'] ?? '') ?? nb_ts($m['stand'] ?? '') ?? $now;

    return '<li class="is-heute"' . ($weg ? ' data-weg-id="' . nb_e('hvv:' . $m['id']) . '"' : '') . '><div class="feed__time">' . nb_e(nb_fmt_wann($von, $now)) . '</div><div>'
        . '<p class="feed__kicker feed__kicker--hvv">HVV-Meldung <span class="dep__ab dep__ab--aktiv">aktuell</span></p>'
        . '<p class="feed__title">' . (($m['link'] ?? '') !== '' ? '<a href="' . nb_e($m['link']) . '" rel="noopener nofollow">' . nb_e($m['titel'] ?? '') . '</a>' : nb_e($m['titel'] ?? '')) . '</p>'
        . ($meta || $text !== '' ? '<p class="feed__meta">' . nb_e(implode(' · ', $meta)) . ($meta && $text !== '' ? '<br>' : '') . nb_e($text) . '</p>' : '')
        . '</div>' . ($weg ? nb_weg_knopf('feed__weg', 'HVV-Meldung') : '') . '</li>';
}

/* ---------- Aktuelle Meldungen (/aktuell/) ----------
 * Ein Bereich statt getrennter Listen: nur was gerade gilt. Laufende Stoerungen
 * stehen auf /aktuell/ als eigene Karten darueber und fehlen hier; der Rueckblick liegt
 * auf /news/, /eilmeldungen/ und /stoerungen/. */

/**
 * Aktuelle Meldungen aus allen Quellen, juengste zuerst: akute Eilmeldungen (wie die
 * Lagekarte, nb_eil_akut), Stoerungen bis NB_STOERUNG_NACHLAUF_S nach der
 * Aufhebung und ungeplante HVV-Meldungen, die jetzt gelten. Geplante HVV-Meldungen
 * (Bauarbeiten, Vorankuendigungen) bleiben draussen: ihr Zeitraum ist oft der der
 * Ankuendigung, nicht der Einschraenkung. Inhaltsgleiche HVV-Meldungen (gleiche
 * Linien und gleicher Zeitraum) zaehlen einmal.
 */
function nb_aktuelle_meldungen(array $data, ?array $hvv, $now = null)
{
    $now = $now ?? time();
    $liste = [];
    foreach (nb_verlauf_items($data) as $it) {
        if ($it['ende'] >= $now - NB_STOERUNG_NACHLAUF_S) {
            $liste[] = ['art' => 'stoerung', 'ts' => $it['start'], 'titel' => $it['titel'], 'text' => $it['text'], 'link' => nb_link('stoerung', $it['key'], $it['titel']),
                'key' => $it['key'], 'start' => $it['start'], 'ende' => $it['ende'], 'aktiv' => false];
        }
    }
    foreach (nb_items($data) as $it) {
        $ts = $it['stand'] ?? $it['ts'];
        if (nb_eil_akut($data, $it, $now)) {
            $titel = $it['title'] !== '' ? $it['title'] : $it['id'];
            $liste[] = ['art' => 'eilmeldung', 'ts' => $ts, 'titel' => $titel, 'text' => $it['text'], 'link' => nb_link('eilmeldung', $it['id'], $titel), 'id' => $it['id']];
        }
    }
    $gesehen = [];
    foreach ($hvv ?? [] as $m) {
        if (!is_array($m) || empty($m['aktiv']) || !empty($m['geplant'])) {
            continue;
        }
        $schluessel = implode(',', $m['linien'] ?? []) . '|' . ($m['von'] ?? '') . '|' . ($m['bis'] ?? '');
        if (isset($gesehen[$schluessel])) {
            continue;
        }
        $gesehen[$schluessel] = true;
        $liste[] = ['art' => 'hvv', 'ts' => nb_ts($m['von'] ?? '') ?? nb_ts($m['stand'] ?? '') ?? $now, 'meldung' => $m];
    }
    usort($liste, function ($a, $b) {
        return $b['ts'] <=> $a['ts'];
    });

    return $liste;
}

/**
 * Inhalt des Bereichs "Aktuelle Meldungen" auf /aktuell/; leer heisst: nichts los.
 * /aktuell/ zeigt immer alle (ohne $ausblendbar); mit $ausblendbar traegt jede
 * Meldung einen Knopf zum Wegklicken, siehe nb_weg_knopf().
 */
function nb_render_aktuelle_meldungen(array $liste, $now = null, $ausblendbar = true)
{
    $now = $now ?? time();
    if (!$liste) {
        return '';
    }
    $html = '<ol class="feed" id="meldungen-feed">';
    foreach ($liste as $it) {
        $html .= $it['art'] === 'hvv' ? nb_render_hvv_eintrag($it['meldung'], $now, $ausblendbar) : nb_render_wichtig_eintrag($it, $now, true, $ausblendbar);
    }

    return $html . '</ol>';
}

/** Balkenbreite in 5-Prozent-Stufen (0..100) fuer data-w, CSP-konform ohne Inline-Style. */
function nb_bar_stufe($wert, $max)
{
    if ($max <= 0 || $wert <= 0) {
        return 0;
    }

    return (int) max(5, min(100, 5 * round(20 * $wert / $max)));
}

/** "35 Min." oder "2 Std. 10 Min." */
function nb_dauer($sekunden)
{
    $min = (int) round($sekunden / 60);
    if ($min < 60) {
        return max(1, $min) . ' Min.';
    }
    $h = intdiv($min, 60);
    $rest = $min % 60;
    if ($h >= 24) {
        $tage = intdiv($h, 24);
        $h %= 24;

        return $tage . ($tage === 1 ? ' Tag' : ' Tage') . ($h ? ' ' . $h . ' Std.' : '');
    }

    return $h . ' Std.' . ($rest ? ' ' . $rest . ' Min.' : '');
}

/** "in den letzten 24 Stunden" bzw. "in den letzten 3 Tagen" (wie zeitraumText im Script). */
function nb_zeitraum_text($maxAgeDays)
{
    return (int) $maxAgeDays === 1 ? 'in den letzten 24 Stunden' : 'in den letzten ' . (int) $maxAgeDays . ' Tagen';
}

/** Leer-Text der Stoerungsliste; nennt laufende Stoerungen, damit "keine" nicht nach "alles gut" klingt (wie verlaufLeerText im Script). */
function nb_verlauf_leer_text($maxAgeDays, $aktiv = 0)
{
    if ($aktiv > 0) {
        return ($maxAgeDays ? 'Keine Störung ' . nb_zeitraum_text($maxAgeDays) . ' aufgehoben, ' : 'Noch keine Störung aufgehoben, ')
            . ($aktiv === 1 ? 'eine läuft noch' : $aktiv . ' laufen noch') . ' (siehe oben).';
    }

    return $maxAgeDays ? 'Keine aufgehobene Infrastrukturstörung ' . nb_zeitraum_text($maxAgeDays) . '.' : 'Noch keine Infrastrukturstörung erfasst.';
}

/** Liste der aufgehobenen Stoerungen fuer die Startseite (wie renderVerlauf im Script). */
function nb_render_verlauf(array $items, $limit, $maxAgeDays, $now = null, $aktiv = 0)
{
    $now = $now ?? time();
    $cutoff = $maxAgeDays ? $now - $maxAgeDays * 86400 : 0;
    $list = array_slice(array_values(array_filter($items, function ($it) use ($cutoff) {
        return $it['ende'] >= $cutoff;
    })), 0, $limit);
    if (!$list) {
        return '<li><p class="feed__empty">' . nb_e(nb_verlauf_leer_text($maxAgeDays, $aktiv)) . '</p></li>';
    }
    $html = '';
    foreach ($list as $it) {
        $html .= '<li' . (nb_ist_heute($it['ende'], $now) ? ' class="is-heute"' : '') . '>'
            . '<div class="feed__time">' . nb_e(nb_fmt_wann($it['start'], $now)) . '</div><div>'
            . '<p class="feed__title"><a href="' . nb_e(nb_link('stoerung', $it['key'], $it['titel'])) . '">' . nb_e($it['titel']) . '</a></p>'
            . '<p class="feed__meta">' . nb_e(nb_fmt_bis($it['start'], $it['ende'], $now)) . ' · ' . nb_e(nb_dauer($it['ende'] - $it['start']))
            . ($it['text'] !== '' ? '<br>' . nb_e($it['text']) . nb_ki_marke() : '') . '</p></div></li>';
    }

    return $html;
}

function nb_render_feed(array $items, $limit, $maxAgeDays, $now = null)
{
    $now = $now ?? time();
    $cutoff = $maxAgeDays ? $now - $maxAgeDays * 86400 : 0;
    $list = array_values(array_filter($items, function ($it) use ($cutoff) {
        return ($it['stand'] ?? $it['ts']) >= $cutoff;
    }));
    $list = array_reverse(array_slice($list, -$limit));
    if (!$list) {
        return '<li><p class="feed__empty">' . ($maxAgeDays ? 'Keine Eilmeldung ' . nb_zeitraum_text($maxAgeDays) . '.' : 'Noch keine Eilmeldungen erfasst.') . '</p></li>';
    }
    $html = '';
    foreach ($list as $it) {
        $ts = $it['stand'] ?? $it['ts'];
        $title = $it['title'] !== '' ? $it['title'] : $it['id'];
        $tooltip = !empty($it['original']) && $it['original'] !== $it['title'] ? ' title="Nordbahn: ' . nb_e($it['original']) . '"' : '';
        $html .= '<li' . (nb_ist_heute($ts, $now) ? ' class="is-heute"' : '') . '>'
            . '<div class="feed__time">' . nb_e(nb_fmt_wann($ts, $now)) . '</div><div><p class="feed__title"' . $tooltip . '>';
        $html .= '<a href="' . nb_e(nb_link('eilmeldung', $it['id'], $title)) . '">' . nb_e($title) . '</a>';
        $html .= '</p>';
        if (($it['text'] ?? '') !== '') {
            $html .= '<p class="feed__meta">' . nb_e($it['text']) . nb_ki_marke() . '</p>';
        }
        $html .= '</div></li>';
    }

    return $html;
}

/* ---------- Archiv (eilmeldungen/, stoerungen/) ---------- */

/** Berliner Kalendertag als "Y-m-d", zum Gruppieren. */
function nb_tag_key($ts)
{
    return (new DateTime('@' . (int) $ts))->setTimezone(new DateTimeZone('Europe/Berlin'))->format('Y-m-d');
}

/** Tagesueberschrift: "Heute, 16.10.2026", "Gestern, 15.10.2026", sonst "Dienstag, 14.10.2026". */
function nb_fmt_tag_lang($ts, $now = null)
{
    $d = (new DateTime('@' . (int) $ts))->setTimezone(new DateTimeZone('Europe/Berlin'));
    $tag = nb_fmt_tag($ts, $now);
    if ($tag !== 'Heute' && $tag !== 'Gestern') {
        $wochentage = ['Montag', 'Dienstag', 'Mittwoch', 'Donnerstag', 'Freitag', 'Samstag', 'Sonntag'];
        $tag = $wochentage[(int) $d->format('N') - 1];
    }

    return $tag . ', ' . $d->format('d.m.Y');
}

function nb_fmt_uhr($ts)
{
    return (new DateTime('@' . (int) $ts))->setTimezone(new DateTimeZone('Europe/Berlin'))->format('H:i') . ' Uhr';
}

/** HTML-id fuer einen Archiveintrag, damit Push-Nachrichten direkt darauf verlinken koennen. */
function nb_anker($id)
{
    return preg_replace('/[^A-Za-z0-9_.-]+/', '-', (string) $id);
}

/** Gruppiert Eintraege nach Berliner Kalendertag, Reihenfolge wie uebergeben. */
function nb_nach_tag(array $items, callable $zeit)
{
    $gruppen = [];
    foreach ($items as $it) {
        $ts = $zeit($it);
        $k = nb_tag_key($ts);
        if (!isset($gruppen[$k])) {
            $gruppen[$k] = ['ts' => $ts, 'items' => []];
        }
        $gruppen[$k]['items'][] = $it;
    }

    return $gruppen;
}

/** Eilmeldungen (juengste zuerst, siehe nb_archiv_eil), ein Abschnitt je Tag. */
function nb_render_archiv_eil(array $items, $now = null)
{
    $now = $now ?? time();
    if (!$items) {
        return '<section class="section"><ol class="feed card"><li><p class="feed__empty">Noch keine Eilmeldung erfasst.</p></li></ol></section>';
    }
    $zeit = function ($it) { return $it['stand'] ?? $it['ts']; };
    $html = '';
    foreach (nb_nach_tag($items, $zeit) as $tag) {
        $heute = nb_ist_heute($tag['ts'], $now);
        $html .= '<section class="section"><h2 class="section__title">' . nb_e(nb_fmt_tag_lang($tag['ts'], $now)) . '</h2><ol class="feed card">';
        foreach ($tag['items'] as $it) {
            $title = $it['title'] !== '' ? $it['title'] : $it['id'];
            $tooltip = !empty($it['original']) && $it['original'] !== $it['title'] ? ' title="Nordbahn: ' . nb_e($it['original']) . '"' : '';
            $html .= '<li id="' . nb_e(nb_anker($it['id'])) . '"' . ($heute ? ' class="is-heute"' : '') . '><div class="feed__time">' . nb_e(nb_fmt_uhr($zeit($it))) . '</div><div><p class="feed__title"' . $tooltip . '>'
                . '<a href="' . nb_e(nb_link('eilmeldung', $it['id'], $title)) . '">' . nb_e($title) . '</a></p>'
                . (($it['text'] ?? '') !== '' ? '<p class="feed__meta">' . nb_e($it['text']) . nb_ki_marke() . '</p>' : '') . '</div></li>';
        }
        $html .= '</ol></section>';
    }

    return $html;
}

/** Infrastrukturstoerungen (nach Beginn absteigend, siehe nb_archiv_stoerungen), ein Abschnitt je Tag. */
function nb_render_archiv_stoerungen(array $items, $now = null)
{
    $now = $now ?? time();
    if (!$items) {
        return '<section class="section"><ol class="feed card"><li><p class="feed__empty">Noch keine Infrastrukturstörung erfasst.</p></li></ol></section>';
    }
    $html = '';
    foreach (nb_nach_tag($items, function ($it) { return $it['start']; }) as $tag) {
        $heute = nb_ist_heute($tag['ts'], $now);
        $html .= '<section class="section"><h2 class="section__title">' . nb_e(nb_fmt_tag_lang($tag['ts'], $now)) . '</h2><ol class="feed card">';
        foreach ($tag['items'] as $it) {
            $meta = !empty($it['aktiv'])
                ? 'dauert an · bisher ' . nb_dauer(max($now, $it['ende']) - $it['start'])
                : nb_fmt_bis($it['start'], $it['ende'], $now) . ' · ' . nb_dauer($it['ende'] - $it['start']);
            $html .= '<li id="' . nb_e(nb_anker($it['key'])) . '"' . ($heute || !empty($it['aktiv']) ? ' class="is-heute"' : '') . '><div class="feed__time">' . nb_e(nb_fmt_uhr($it['start'])) . '</div><div>'
                . '<p class="feed__title"><a href="' . nb_e(nb_link('stoerung', $it['key'], $it['titel'])) . '">' . nb_e($it['titel']) . '</a>' . (!empty($it['aktiv']) ? ' <span class="dep__ab dep__ab--aktiv">aktiv</span>' : '') . '</p>'
                . '<p class="feed__meta">' . nb_e($meta) . ($it['text'] !== '' ? '<br>' . nb_e($it['text']) . nb_ki_marke() : '') . '</p></div></li>';
        }
        $html .= '</ol></section>';
    }

    return $html;
}

/** Alle Eilmeldungen fuer das Archiv, juengste zuerst (nach Stand der Nordbahn, sonst Erfassung). */
function nb_archiv_eil(array $data)
{
    $items = nb_items($data);
    usort($items, function ($a, $b) {
        return ($b['stand'] ?? $b['ts']) <=> ($a['stand'] ?? $a['ts']);
    });

    return $items;
}

/** Alle Infrastrukturstoerungen fuer das Archiv, aktive eingeschlossen, nach Beginn absteigend. */
function nb_archiv_stoerungen(array $data)
{
    $items = nb_verlauf_items($data, true);
    usort($items, function ($a, $b) {
        return $b['start'] <=> $a['start'];
    });

    return $items;
}

/**
 * Eine Seite einer langen Liste. Mit $zeit (Zeitstempel je Eintrag) endet eine Seite
 * nie mitten in einem Tag: sie fuellt sich mit ganzen Tagen, bis mindestens
 * $proSeite Eintraege beisammen sind. Ohne $zeit feste Bloecke zu $proSeite.
 */
function nb_seite(array $items, $proSeite, $seite, ?callable $zeit = null)
{
    $proSeite = max(1, (int) $proSeite);
    $bloecke = [];
    if ($zeit === null) {
        $bloecke = $items ? array_chunk($items, $proSeite) : [];
    } else {
        $block = [];
        $tag = null;
        foreach ($items as $it) {
            $k = nb_tag_key($zeit($it));
            if ($tag !== null && $k !== $tag && count($block) >= $proSeite) {
                $bloecke[] = $block;
                $block = [];
            }
            $block[] = $it;
            $tag = $k;
        }
        if ($block) {
            $bloecke[] = $block;
        }
    }
    $seiten = max(1, count($bloecke));
    $seite = min($seiten, max(1, (int) $seite));

    return [
        'items'  => $bloecke[$seite - 1] ?? [],
        'seite'  => $seite,
        'seiten' => $seiten,
        'gesamt' => count($items),
    ];
}

/** URL einer Seite: Seite 1 ohne Parameter. */
function nb_seite_url($basis, $seite)
{
    return $seite > 1 ? $basis . '?seite=' . (int) $seite : $basis;
}

/** Blaettern unter der Liste: neuere links, aeltere rechts, dazwischen die Seitenzahl. */
function nb_render_seitennav(array $s, $basis)
{
    if ($s['seiten'] <= 1) {
        return '';
    }
    $neuere = $s['seite'] > 1 ? '<a class="pager__link" href="' . nb_e(nb_seite_url($basis, $s['seite'] - 1)) . '" rel="prev">&larr; Neuere Meldungen</a>' : '<span></span>';
    $aeltere = $s['seite'] < $s['seiten'] ? '<a class="pager__link" href="' . nb_e(nb_seite_url($basis, $s['seite'] + 1)) . '" rel="next">&Auml;ltere Meldungen &rarr;</a>' : '<span></span>';

    return '<nav class="pager" aria-label="Seiten">' . $neuere . '<span class="pager__info">Seite ' . (int) $s['seite'] . ' von ' . (int) $s['seiten'] . '</span>' . $aeltere . '</nav>';
}

/** Filterleiste der vier Meldungsseiten; jede bleibt eine eigene Adresse. $aktiv: aktuell, news, eilmeldungen oder stoerungen. */
function nb_render_meldungen_tabs($root, $aktiv)
{
    $tabs = ['aktuell' => 'Aktiv', 'news' => 'Wichtig', 'eilmeldungen' => 'Eilmeldungen', 'stoerungen' => 'St&ouml;rungen'];
    $html = '<nav class="tabs" aria-label="Meldungen filtern">';
    foreach ($tabs as $pfad => $label) {
        $html .= '<a class="tabs__tab" href="' . nb_e($root . $pfad . '/') . '"' . ($pfad === $aktiv ? ' aria-current="page"' : '') . '>' . $label . '</a>';
    }

    return $html . '</nav>';
}

/**
 * Feedback: Eintrag in der Liste "Seite" im Footer (inc/footer.php auf jeder Seite,
 * nur wenn nordbahn_feedback_webhook() gesetzt ist). Der Eintrag bleibt versteckt, bis
 * feedback.js ihn einblendet, ohne Script liesse sich der Dialog nicht oeffnen.
 */
function nb_render_feedback_link()
{
    return '<li class="site-foot__feedback" hidden><button type="button" class="site-foot__knopf" id="feedback-open" aria-haspopup="dialog" aria-controls="feedback-dialog">Feedback geben</button></li>';
}

/**
 * Dialog und Script zum Feedback-Eintrag im Footer. feedback.js schickt das
 * Formular an api/feedback.
 */
function nb_render_feedback($root)
{
    $version = (int) @filemtime(__DIR__ . '/../assets/js/feedback.js');

    return '<dialog class="feedback-dialog" id="feedback-dialog" aria-labelledby="feedback-titel">'
        . '<form class="feedback-form" id="feedback-form" method="post" action="' . nb_e($root) . 'api/feedback" novalidate>'
        . '<div class="feedback-dialog__head"><h2 class="feedback-dialog__title" id="feedback-titel">Feedback</h2>'
        . '<button type="button" class="feedback-dialog__close" aria-label="Schlie&szlig;en">&times;</button></div>'
        . '<p class="feedback-dialog__intro">Fehler gefunden, etwas stimmt nicht oder eine Idee? Schreib es hier rein, es landet direkt beim Betreiber.</p>'
        . '<div class="feedback-form__hp" aria-hidden="true"><label for="feedback-website">Website</label><input type="text" id="feedback-website" name="website" tabindex="-1" autocomplete="off"></div>'
        . '<label for="feedback-art">Art</label>'
        . '<select id="feedback-art" name="art"><option value="fehler">Fehler</option><option value="idee">Idee</option><option value="sonst" selected>Sonstiges</option></select>'
        . '<label for="feedback-nachricht">Deine Nachricht</label>'
        . '<textarea id="feedback-nachricht" name="nachricht" rows="5" maxlength="2000" required placeholder="Was ist dir aufgefallen? Bei Fehlern helfen Bahnhof, Uhrzeit und Zug."></textarea>'
        . '<label for="feedback-kontakt">Kontakt (optional)</label>'
        . '<input type="text" id="feedback-kontakt" name="kontakt" maxlength="120" autocomplete="off" placeholder="E-Mail oder Telegram-Name, nur wenn du eine Antwort m&ouml;chtest">'
        . '<button type="submit" class="feedback-form__submit">Absenden</button>'
        . '<p class="feedback-form__status" role="status" aria-live="polite"></p>'
        . '<p class="feedback-form__hinweis">Deine Nachricht geht mit Seite und Browser-Kennung in einen privaten Discord-Kanal des Betreibers. Bitte keine sensiblen Daten. <a href="' . nb_e($root) . 'impressum/#datenschutz">Datenschutz</a></p>'
        . '</form></dialog>'
        . '<script src="' . nb_e($root) . 'assets/js/feedback.js?v=' . $version . '" defer></script>';
}

/**
 * Kopfzeile aller Seiten: Name, Hauptnavigation und rechts optionale Werkzeuge
 * ($tools). Rechts stehen immer Melden (gefuellt) und das Zahnrad zu den Einstellungen;
 * Hell/Dunkel steht dort, nicht in der Kopfzeile. Auf breiten Bildschirmen stehen die
 * Bereiche nebeneinander, auf dem Handy hinter dem Menue-Knopf, zusammen mit FAQ
 * und Changelog. Das Menue ist ein <details>, klappt also auch ohne JavaScript;
 * nav.js schliesst es bei Klick daneben und mit Escape.
 * $aktiv: lage, aktuell, news, eilmeldungen, stoerungen, ereignis, karte, statistik, faq, changelog oder impressum.
 */
/**
 * Inline-Skript fuer den <head> aller Seiten: setzt eine ueber den Schalter gewaehlte
 * Farbe (localStorage nordbahn.theme = light|dark) als data-theme an <html>, bevor
 * die Seite gezeichnet wird, damit nichts im falschen Schema aufblitzt. Ohne Wahl
 * bleibt es beim Systemschema. Nonce wegen der CSP.
 *
 * Dasselbe Skript setzt die Klasse "js" an <html>: Was nur mit JavaScript Sinn hat
 * (Richtungs-Tabs und Platzhalterzeilen der Abfahrtstafel), steht damit schon beim
 * ersten Zeichnen an seinem Platz und springt nicht erst beim Start von dashboard.js.
 * dashboard.js meldet seinen Start mit data-app an <html>. Bleibt das zehn Sekunden
 * aus, weil das Script nicht geladen wurde, faellt die Klasse wieder weg: beide
 * Richtungen stehen dann untereinander, ohne Tabs und ohne Platzhalter.
 */
function nb_theme_head()
{
    $js = "(function(){var d=document.documentElement;d.className+=' js';"
        // Startet dashboard.js nicht (Funkloch, Blocker), gilt nach zehn Sekunden wieder die Ansicht ohne Script
        . "setTimeout(function(){if(!d.hasAttribute('data-app'))d.className=d.className.replace(/(^| )js(?= |$)/,'')},10000);"
        . "var t;try{t=localStorage.getItem('nordbahn.theme')}catch(e){}"
        . "if(t!=='light'&&t!=='dark')return;d.setAttribute('data-theme',t);"
        . "var m=document.querySelectorAll('meta[name=\"theme-color\"]');"
        . "for(var i=0;i<m.length;i++)m[i].setAttribute('content',t==='dark'?'#0f1115':'#f3f5f8')})();";

    return '<script nonce="' . nb_e(nb_csp_nonce()) . '">' . $js . '</script>';
}

/**
 * Home-Bildschirm und App-Installation, in jedem <head>: Manifest und die Angaben fuer iOS.
 * Ohne sie auf einer Unterseite legt Safari dort nur ein Lesezeichen an (ohne Vollbild und
 * ohne Web Push), Chrome bietet die Installation nicht an.
 */
function nb_app_head($root)
{
    return '<link rel="manifest" href="' . nb_e($root) . 'manifest.webmanifest">' . "\n"
        . '<meta name="mobile-web-app-capable" content="yes">' . "\n"
        . '<meta name="apple-mobile-web-app-capable" content="yes">' . "\n"
        . '<meta name="apple-mobile-web-app-title" content="Bahn Pinneberg">' . "\n"
        . '<meta name="apple-mobile-web-app-status-bar-style" content="default">' . "\n";
}

function nb_render_kopf($root, $aktiv, $tools = '')
{
    $bereiche = [
        'lage' => ['', 'Start', ['lage']],
        'news' => ['news/', 'Meldungen', ['aktuell', 'news', 'eilmeldungen', 'stoerungen', 'ereignis']],
        'karte' => ['karte/', 'Live-Karte', ['karte']],
        'statistik' => ['statistik/', 'Statistik', ['statistik']],
    ];
    $extra = [
        'faq' => ['faq/', 'H&auml;ufige Fragen'],
        'changelog' => ['changelog/', 'Was ist neu'],
    ];
    $link = function ($class, $pfad, $label, $an) use ($root) {
        return '<a class="' . $class . '" href="' . nb_e($root . $pfad) . '"' . ($an ? ' aria-current="page"' : '') . '>' . $label . '</a>';
    };
    $leiste = '';
    $menue = '';
    foreach ($bereiche as $b) {
        $an = in_array($aktiv, $b[2], true);
        $leiste .= $link('site-nav__link', $b[0], $b[1], $an);
        $menue .= '<li>' . $link('nav-menu__link', $b[0], $b[1], $an) . '</li>';
    }
    $menue .= '<li class="nav-menu__trenner" role="separator"></li>';
    foreach ($extra as $key => $b) {
        $menue .= '<li>' . $link('nav-menu__link nav-menu__link--klein', $b[0], $b[1], $aktiv === $key) . '</li>';
    }
    $version = (int) @filemtime(__DIR__ . '/../assets/js/nav.js');
    // Zahnrad: fuehrt zu den Einstellungen (Meine Zuege, Benachrichtigungen, Design). Die
    // Beschriftung mit dem Stand der Benachrichtigungen setzt dashboard.js.
    $zahnrad = '<a class="tool tool--toggle" id="notify-toggle" href="' . nb_e($root) . 'einstellungen/"'
        . ($aktiv === 'einstellungen' ? ' aria-current="page"' : '') . ' title="Einstellungen">'
        . '<svg class="tool__icon" viewBox="0 -960 960 960" aria-hidden="true"><path d="m370-80-16-128q-13-5-24.5-12T307-235l-119 50L78-375l103-78q-1-7-1-13.5v-27q0-6.5 1-13.5L78-585l110-190 119 50q11-8 23-15t24-12l16-128h220l16 128q13 5 24.5 12t22.5 15l119-50 110 190-103 78q1 7 1 13.5v27q0 6.5-2 13.5l103 78-110 190-118-50q-11 8-23 15t-24 12L590-80H370Zm70-80h79l14-106q31-8 57.5-23.5T639-327l99 41 39-68-86-65q5-14 7-29.5t2-31.5q0-16-2-31.5t-7-29.5l86-65-39-68-99 42q-22-23-48.5-38.5T533-694l-13-106h-79l-14 106q-31 8-57.5 23.5T321-633l-99-41-39 68 86 64q-5 15-7 30t-2 32q0 16 2 31t7 30l-86 65 39 68 99-42q22 23 48.5 38.5T427-266l13 106Zm42-180q58 0 99-41t41-99q0-58-41-99t-99-41q-59 0-99.5 41T342-480q0 58 40.5 99t99.5 41Z"/></svg>'
        . '<span class="visually-hidden" id="notify-label">Einstellungen</span></a>';

    // Melden: Pendlermeldung schreiben. pendler.js oeffnet auf Start und /aktuell/ direkt
    // den Dialog, sonst fuehrt der Link nach /aktuell/ und oeffnet ihn dort.
    $melden = '';
    if (function_exists('nordbahn_pendler_an') && nordbahn_pendler_an()) {
        $melden = '<a class="tool pd-kopf-melden" href="' . nb_e($root) . 'aktuell/?melden=1#pendler" title="Pendlermeldung schreiben">'
            . '<svg class="tool__icon" viewBox="0 0 24 24" aria-hidden="true"><path d="M4 3h16a2 2 0 0 1 2 2v11a2 2 0 0 1-2 2H9l-5 4v-4a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2Zm0 2v11h2v1.8L8.3 16H20V5H4Zm7 2h2v3h3v2h-3v3h-2v-3H8v-2h3V7Z"/></svg>'
            . '<span>Melden</span></a>';
    }

    return '<header class="site-head">'
        . '<div class="wrap site-head__row">'
        . '<a class="site-head__brand" href="' . nb_e($root) . '"><img class="site-head__logo" src="' . nb_e($root) . 'assets/icons/icon-64.png" alt="" width="28" height="28">Bahn-Pinneberg.de</a>'
        . '<nav class="site-nav" aria-label="Bereiche">' . $leiste . '</nav>'
        . '<div class="site-head__tools">' . $tools . $melden . $zahnrad
        . '<details class="nav-menu" id="nav-menu">'
        . '<summary class="tool nav-menu__knopf" title="Men&uuml;">'
        . '<svg class="tool__icon nav-menu__auf" viewBox="0 0 24 24" aria-hidden="true"><path d="M3 6h18v2H3V6Zm0 5h18v2H3v-2Zm0 5h18v2H3v-2Z"/></svg>'
        . '<svg class="tool__icon nav-menu__zu" viewBox="0 0 24 24" aria-hidden="true"><path d="m6.4 5 5.6 5.6L17.6 5 19 6.4 13.4 12l5.6 5.6-1.4 1.4-5.6-5.6L6.4 19 5 17.6l5.6-5.6L5 6.4 6.4 5Z"/></svg>'
        . '<span class="visually-hidden">Men&uuml;</span></summary>'
        . '<nav class="nav-menu__panel" aria-label="Men&uuml;"><ul class="nav-menu__list">' . $menue . '</ul></nav>'
        . '</details>'
        . '</div>'
        . '</div>'
        . '<script src="' . nb_e($root) . 'assets/js/nav.js?v=' . $version . '" defer></script>'
        . '</header>';
}

/* ---------- Lage als Markdown (lage.md, fuer KI-Assistenten und Skripte) ---------- */

/** "08:12 Uhr" in deutscher Zeit aus einem ISO-Zeitstempel. */
function nb_md_uhr($iso)
{
    $ts = nb_ts($iso);

    return $ts === null ? '' : nb_fmt_uhr($ts);
}

/**
 * Ankunft einer Abfahrtszeile dort, wo sie fuer den Pendler zaehlt (wie ankunft im
 * Script): Richtung Hamburg am letzten Halt, den der Zug heute bedient, auf dem
 * Rueckweg am Heimatbahnhof. Kommt aus dem Laufweg der Zeile (lauf, siehe abf_lauf
 * und gf_regio_lauf_tafel), kostet also keine Abfrage. Die Richtung ergibt sich aus
 * der Zeile: nur der Rueckweg nennt einen Startbahnhof (ab).
 *
 * @return array|null name, zeit (Plan, HH:MM), ist (mit Prognose, sonst null),
 *                    verspaetung (Minuten), ausfall (der Zug haelt heute nicht am
 *                    Heimatbahnhof); null ohne Laufweg, bei einem Ausfall oder ohne Halt
 */
function nb_ankunft(array $d)
{
    $lauf = $d['lauf'] ?? null;
    if (!is_array($lauf) || count($lauf) < 2 || !empty($d['ausfall'])) {
        return null;
    }
    $halt = null;
    if (!empty($d['ab'])) {
        foreach (array_slice($lauf, 1) as $h) {
            if (!empty($h['heimat'])) {
                $halt = $h;
                break;
            }
        }
    } else {
        foreach (array_reverse(array_slice($lauf, 1)) as $h) {
            if (empty($h['ausfall'])) {
                $halt = $h;
                break;
            }
        }
    }
    if ($halt === null || (string) ($halt['zeit'] ?? '') === '') {
        return null;
    }

    return [
        'name'        => (string) ($halt['name'] ?? ''),
        'zeit'        => (string) $halt['zeit'],
        'ist'         => !empty($halt['ist']) ? (string) $halt['ist'] : null,
        'verspaetung' => (int) ($halt['verspaetung'] ?? 0),
        'ausfall'     => !empty($halt['ausfall']),
    ];
}

/** Eine Abfahrtszeile als Markdown-Listenpunkt. */
function nb_md_zug(array $d)
{
    $linie = trim((string) ($d['linie'] ?? ''));
    $ziel = trim((string) ($d['ziel'] ?? ''));
    $kopf = (!empty($d['bus']) ? 'Bus (Schienenersatzverkehr) ' : '') . ($linie !== '' ? $linie . ' ' : '') . ($ziel !== '' ? 'nach ' . $ziel : '');
    $ab = !empty($d['ab']) ? ' ab ' . $d['ab'] : '';
    $teile = [];
    if (!empty($d['ausfall'])) {
        $teile[] = nb_md_uhr($d['zeit'] ?? '') . $ab . ': ' . $kopf . ' fällt aus';
        if (!empty($d['ersatz'])) {
            $teile[] = 'Ersatz ab ' . $d['ersatz']['ab'] . ' um ' . nb_md_uhr($d['ersatz']['zeit'] ?? '');
        }
    } else {
        $zeit = nb_md_uhr($d['zeit'] ?? '');
        $v = (int) ($d['verspaetung'] ?? 0);
        $teile[] = $zeit . ($v > 0 ? ' (+' . $v . ' min)' : '') . $ab . ': ' . $kopf;
        if (!empty($d['gleis'])) {
            $teile[] = 'Gleis ' . $d['gleis'] . (!empty($d['gleis_plan']) && $d['gleis_plan'] !== $d['gleis'] ? ' statt ' . $d['gleis_plan'] : '');
        }
        if (!empty($d['teil']['art']) && !empty($d['teil']['name'])) {
            $teile[] = ($d['teil']['art'] === 'beginnt' ? 'erst ab ' : 'nur bis ') . $d['teil']['name'] . (!empty($d['teil']['plan']) ? ' (planmäßig)' : '');
        }
        // Ankunft in Hamburg bzw. am Heimatbahnhof, aus dem Laufweg
        $an = nb_ankunft($d);
        if ($an !== null && $an['ausfall']) {
            $teile[] = 'hält heute nicht in ' . $an['name'];
        } elseif ($an !== null) {
            $spaet = $an['verspaetung'] >= 3 && $an['ist'] !== null;
            $teile[] = 'an ' . $an['name'] . ' ' . ($spaet ? $an['ist'] : $an['zeit']) . ' Uhr' . ($spaet ? ' (+' . $an['verspaetung'] . ' min)' : '');
        }
    }
    if (!empty($d['hinweis'])) {
        $teile[] = trim((string) $d['hinweis']);
    }

    return '- ' . implode('. ', array_map('trim', $teile)) . '.';
}

/**
 * Die ganze Lage als Markdown: Status, aktive Stoerungen, naechste Zuege in beide
 * Richtungen, letzte Eilmeldungen und aufgehobene Stoerungen. $abf ist die Antwort
 * von abf_cached() oder null.
 */
function nb_lage_md(array $data, $abf, $heimat, $now = null, $gf = null)
{
    $now = $now ?? time();
    $site = nordbahn_site_url();
    $name = NORDBAHN_BAHNHOEFE[$heimat]['name'] ?? $heimat;
    $items = nb_items($data);
    $stand = !empty($data['received_at']) ? nb_fmt_wann(nb_ts($data['received_at']), $now) : 'unbekannt';

    $md = "# Bahn-Pinneberg.de: aktuelle Lage\n\n";
    $md .= "Störungen, Abfahrten und Eilmeldungen der Nordbahn-Linien RB61 (Itzehoe – Hamburg Hbf), RB71 (Wrist – Hamburg Hbf) und RB60 (Itzehoe – Hamburg-Altona). Privates Projekt, keine offizielle Seite der Nordbahn. Stand der Störungs- und Eilmeldungsdaten: " . $stand . ".\n\n";
    // Absolut, weil "Heute" in einer gespeicherten oder zitierten Fassung nicht mehr stimmt
    $md .= 'Abgerufen am ' . (new DateTime('@' . (int) $now))->setTimezone(new DateTimeZone('Europe/Berlin'))->format('d.m.Y \u\m H:i') . " Uhr (Ortszeit Hamburg). Alle Zeiten Ortszeit; „heute“ und „gestern“ beziehen sich auf diesen Abruf.\n\n";

    $md .= "## Lage auf einen Blick\n\n";
    $infra = nb_status_infra($data, $now);
    $eil = nb_status_eil($data, $items);
    $betrieb = nb_status_betrieb($abf, nb_baufahrplan($data, $now));
    if ($betrieb['level'] === 'unknown') {
        // "Lade Nordbahn …" passt nur auf der Seite, die gleich nachlaedt; als Text klingt es nach Normalbetrieb
        $betrieb['title'] = 'keine aktuellen Abfahrtsdaten, Stationsmonitor der Nordbahn gerade nicht erreichbar';
    }
    $zeile = function ($label, $st) {
        return '- ' . $label . ': ' . $st['title'] . ($st['detail'] !== '' ? ' (' . $st['detail'] . ')' : '') . "\n";
    };
    $md .= $zeile('Infrastruktur', $infra) . $zeile('Eilmeldungen', $eil) . $zeile('Nordbahn ab ' . $name, $betrieb);
    if ($gf !== null) {
        $md .= $zeile('S3 Pinneberg – Hamburg', nb_status_s3($gf));
    }
    $md .= "\n";

    $md .= "## Aktive Infrastrukturstörungen\n\n";
    $teile = nb_stoerungen_teilen($data['stoerungen'] ?? []);
    $aktive = $teile['stoerungen'];
    if (!$aktive) {
        $md .= !empty($data['quellen']['strecken_info_ok']) || $teile['hinweise']
            ? "Keine aktive Störung laut strecken-info.de.\n\n"
            : "strecken-info.de war beim letzten Abruf nicht lesbar, aktive Störungen sind unbekannt.\n\n";
    }
    foreach ($aktive as $s) {
        $titel = $s['ki_titel'] !== '' ? $s['ki_titel'] : $s['titel'];
        $text = $s['ki_text'] !== '' ? $s['ki_text'] : $s['text'];
        $md .= '### ' . $titel . "\n\n";
        if ($text !== '') {
            $md .= $text . "\n\n";
        }
        $md .= '- Seite: ' . nb_ereignis_url('stoerung', $s['key'], $titel) . "\n";
        $zeit = [];
        if (!empty($s['beginn'])) {
            $zeit[] = 'seit ' . nb_fmt_wann(nb_ts($s['beginn']), $now, true);
        }
        if (!empty($s['ende'])) {
            $zeit[] = !empty($s['abgelaufen'])
                ? 'gemeldetes Ende ' . nb_fmt_wann(nb_ts($s['ende']), $now, true) . ' überschritten, dauert an'
                : 'voraussichtlich bis ' . nb_fmt_wann(nb_ts($s['ende']), $now, true);
        }
        if ($zeit) {
            $md .= '- Zeitraum: ' . implode(', ', $zeit) . "\n";
        }
        if (!empty($s['wirkungen'])) {
            $md .= '- Auswirkung: ' . implode(', ', array_unique(array_map('nb_wirkung_lesbar', $s['wirkungen']))) . "\n";
        }
        $md .= "\n";
    }

    $md .= '## Nächste Züge ab ' . $name . "\n\n";
    if (!$abf || empty($abf['ok']) || empty($abf['richtungen'])) {
        $md .= "Keine aktuellen Abfahrtsdaten.\n\n";
    } else {
        $md .= 'Stand ' . nb_fmt_wann(nb_ts($abf['fetched_at']), $now) . ". Andere Bahnhöfe über `?bhf=KÜRZEL` (siehe llms.txt).\n\n";
        $md .= '### ' . $name . " → Hamburg\n\n";
        $hin = array_slice($abf['richtungen']['hin'] ?? [], 0, 6);
        $md .= ($hin ? implode("\n", array_map('nb_md_zug', $hin)) : '- Keine Abfahrten in der nächsten Zeit.') . "\n\n";
        $md .= '### Hamburg → ' . $name . "\n\n";
        $rueck = array_slice($abf['richtungen']['rueck'] ?? [], 0, 6);
        $md .= ($rueck ? implode("\n", array_map('nb_md_zug', $rueck)) : '- Keine Abfahrten in der nächsten Zeit.') . "\n\n";
    }

    if ($gf !== null) {
        $md .= nb_lage_md_s3($gf, $now);
    }
    $md .= nb_lage_md_pendler($now);

    foreach ($teile['hinweise'] as $s) {
        if (!isset($hinweisKopf)) {
            $hinweisKopf = true;
            $md .= "### Hinweise ohne spürbare Folgen\n\nLaut strecken-info.de aktiv, für Pendler laut Meldung ohne Auswirkung; zählen nicht als Störung.\n\n";
        }
        $titel = $s['ki_titel'] !== '' ? $s['ki_titel'] : $s['titel'];
        $md .= '- ' . $titel . ' (' . nb_ereignis_url('stoerung', $s['key'], $titel) . ")\n";
    }
    if (isset($hinweisKopf)) {
        $md .= "\n";
    }
    $ausblick = nb_ausblick($data, $now);
    if ($ausblick) {
        $md .= "## Geplante Fahrplanänderungen\n\nSonderfahrpläne der Nordbahn zu RB60, RB61 und RB71, wie sie auf nordbahn.de stehen. Wann sie gelten, nennt der jeweilige Text.\n\n";
        foreach ($ausblick as $it) {
            $md .= '- ' . ($it['zeitraum'] !== '' ? $it['zeitraum'] . ': ' : '') . $it['text'] . ($it['link'] !== '' ? ' (' . $it['link'] . ')' : '') . "\n";
        }
        $md .= "\n";
    }
    $md .= "## Letzte Eilmeldungen der Nordbahn\n\n";
    $cutoff = $now - 86400;
    $eilmeldungen = array_reverse(array_values(array_filter($items, function ($it) use ($cutoff) {
        return ($it['stand'] ?? $it['ts']) >= $cutoff;
    })));
    $eilmeldungen = array_slice($eilmeldungen, 0, 5);
    if (!$eilmeldungen) {
        $md .= "Keine Eilmeldung in den letzten 24 Stunden.\n\n";
    }
    foreach ($eilmeldungen as $it) {
        $md .= '- ' . nb_fmt_wann($it['stand'] ?? $it['ts'], $now) . ': ' . ($it['title'] !== '' ? $it['title'] : $it['id'])
            . (($it['text'] ?? '') !== '' ? '. ' . $it['text'] : '')
            . ' (' . nb_ereignis_url('eilmeldung', $it['id'], $it['title']) . ')' . "\n";
    }
    if ($eilmeldungen) {
        $md .= "\n";
    }

    $md .= "## Zuletzt aufgehobene Infrastrukturstörungen\n\n";
    $cutoff = $now - 86400;
    $verlauf = array_slice(array_values(array_filter(nb_verlauf_items($data), function ($it) use ($cutoff) {
        return $it['ende'] >= $cutoff;
    })), 0, 5);
    if (!$verlauf) {
        $md .= "Keine aufgehobene Störung in den letzten 24 Stunden.\n\n";
    }
    foreach ($verlauf as $it) {
        $md .= '- ' . nb_fmt_wann($it['start'], $now) . ' ' . nb_fmt_bis($it['start'], $it['ende'], $now) . ' (' . nb_dauer($it['ende'] - $it['start']) . '): ' . $it['titel']
            . ($it['text'] !== '' ? '. ' . $it['text'] : '') . ' (' . nb_ereignis_url('stoerung', $it['key'], $it['titel']) . ')' . "\n";
    }
    if ($verlauf) {
        $md .= "\n";
    }

    $md .= "## Quellen und Links\n\n";
    $md .= "- Website: " . $site . "/\n";
    $md .= "- Beschreibung für Assistenten: " . $site . "/llms.txt\n";
    $md .= "- Archiv: " . $site . "/eilmeldungen/ und " . $site . "/stoerungen/, Statistik: " . $site . "/statistik/\n";
    $md .= "- Quellen: Stationsmonitor der Nordbahn (Abfahrten), nordbahn.de (Eilmeldungen), strecken-info.de der DB InfraGO (Infrastrukturstörungen)" . ($gf !== null ? ', hvv.de über die Geofox-Schnittstelle (S3, HVV-Meldungen)' : '') . ". Verbindliche Auskünfte gibt nur die Nordbahn.\n";

    return $md;
}

/** Abschnitt S3 und HVV-Meldungen fuer lage.md. */
/**
 * Laufende Pendlermeldungen fuer lage.md und den MCP-Server, leer wenn keine da sind
 * oder die Funktion aus ist. Klar als ungepruefte Angaben von Fahrgaesten gekennzeichnet.
 */
function nb_lage_md_pendler($now)
{
    if (!nordbahn_pendler_an()) {
        return '';
    }
    if (!function_exists('nb_pd_oeffentlich')) {
        if (!defined('NORDBAHN_PENDLER_LIB')) {
            define('NORDBAHN_PENDLER_LIB', true);
        }
        require_once __DIR__ . '/../api/pendler.php';
    }
    $liste = array_slice(nb_pd_oeffentlich(nb_pd_lesen(), $now), 0, 10);
    if (!$liste) {
        return '';
    }
    $md = "## Von Pendlern (ungeprüft)\n\nKurze Hinweise anderer Fahrgäste, vor dem Veröffentlichen automatisch auf Regeln geprüft, aber nicht auf Richtigkeit. Keine Auskunft der Nordbahn.\n\n";
    foreach ($liste as $m) {
        $md .= '- ' . nb_fmt_wann(nb_ts($m['zeit']), $now) . ', ' . NB_PD_THEMEN[$m['thema']]['text'] . ($m['bhf'] === 'STRECKE' ? '' : ', ' . $m['bhf_name']) . ': ' . $m['text']
            . ($m['stimmt'] ? ' (' . $m['stimmt'] . '× bestätigt)' : '') . "\n";
    }

    return $md . "\n";
}

function nb_lage_md_s3($gf, $now)
{
    $md = "## S3 zwischen Pinneberg und Hamburg (HVV)\n\n";
    if (empty($gf['ok']) || !is_array($gf['s3'] ?? null)) {
        return $md . "Keine aktuellen S3-Daten.\n\n";
    }
    $s3 = $gf['s3'];
    $stadt = $gf['stadt']['name'] ?? 'Hamburg Hbf';
    foreach ([GF_PINNEBERG => '### S3 ab Pinneberg → Hamburg', $stadt => '### S3 ab ' . $stadt . ' → Pinneberg'] as $ab => $kopf) {
        $md .= $kopf . "\n\n";
        $n = 0;
        foreach ($s3['abfahrten'] ?? [] as $d) {
            if (($d['ab'] ?? '') !== $ab) {
                continue;
            }
            $n++;
            $zeit = nb_ts($d['zeit'] ?? '');
            $md .= '- ' . ($zeit ? nb_fmt_uhr($zeit) : '--:--') . ': S3 nach ' . $d['ziel']
                . (!empty($d['ausfall']) ? ', fällt aus' : (($d['delay_min'] ?? 0) >= 3 ? ' (+' . (int) $d['delay_min'] . ' min)' : ''))
                . (($d['gleis'] ?? '') !== '' ? '. Gleis ' . $d['gleis'] : '') . ".\n";
        }
        $md .= ($n ? '' : "Keine S3-Abfahrt in den nächsten 60 Minuten gemeldet.\n") . "\n";
    }
    $md .= "### HVV-Meldungen zu S3, RB60, RB61 und RB71\n\n";
    if (empty($s3['meldungen'])) {
        $md .= "Keine HVV-Meldung.\n\n";
    }
    foreach ($s3['meldungen'] ?? [] as $m) {
        $zeitraum = nb_meldung_zeitraum($m, $now);
        $md .= '- ' . (!empty($m['geplant']) ? 'geplant' : 'aktuell') . ($zeitraum !== '' ? ', ' . $zeitraum : '') . (!empty($m['linien']) ? ' (' . implode(', ', $m['linien']) . ')' : '') . ': ' . $m['titel']
            . (($m['text'] ?? '') !== '' ? '. ' . preg_replace('/\s+/', ' ', mb_substr($m['text'], 0, 300)) : '') . "\n";
    }
    if (!empty($s3['meldungen'])) {
        $md .= "\n";
    }

    return $md;
}

require_once __DIR__ . '/zuglog.php';
require_once __DIR__ . '/ereignis.php';
require_once __DIR__ . '/geofox.php';
