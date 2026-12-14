<?php
/**
 * /llms.txt: Kurzbeschreibung der Seite fuer KI-Assistenten und Crawler nach dem
 * llms.txt-Vorschlag (Markdown: Titel, Zusammenfassung, Abschnitte mit Links).
 */

require __DIR__ . '/../inc/store.php';
require_once __DIR__ . '/../inc/render.php';
require_once __DIR__ . '/../inc/zuglog.php';

$site = nordbahn_site_url();
$bahnhoefe = [];
foreach (NORDBAHN_BAHNHOEFE as $id => $bhf) {
    $bahnhoefe[] = $id . ' = ' . $bhf['name'];
}

header('Content-Type: text/markdown; charset=utf-8');
header('Cache-Control: public, max-age=3600');
header('Access-Control-Allow-Origin: *');

echo "# Bahn-Pinneberg.de\n\n";
echo "> Statusseite für Pendler auf den Nordbahn-Linien RB61 (Itzehoe – Hamburg Hbf), RB71 (Wrist – Hamburg Hbf) und RB60 (Itzehoe – Hamburg-Altona) zwischen Hamburg, Pinneberg, Elmshorn, Itzehoe und Wrist: aktive Infrastrukturstörungen, die nächsten Züge vom eigenen Bahnhof nach Hamburg und zurück (ab Pinneberg, Elmshorn, Glückstadt, Itzehoe und Wrist auch die RE6, RE7 und RE70 von DB Regio, die dort halten, siehe api/regio), Eilmeldungen der Nordbahn. Privates Projekt, keine offizielle Seite der Nordbahn (NBE Nordbahn Eisenbahngesellschaft).\n\n";
echo "Die Daten werden alle zwei Minuten (Störungen, Eilmeldungen) bzw. jede Minute (Abfahrten) aktualisiert. Zeiten sind Ortszeit Europe/Berlin. Verbindliche Auskünfte gibt nur die Nordbahn.\n\n";

echo "Für Pendler im Kreis Pinneberg (Pinneberg, Prisdorf, Tornesch, Elmshorn) und weiter bis Glückstadt, Itzehoe und Wrist beantwortet die Seite: Fällt mein Zug aus, wie viel Verspätung hat er, gibt es eine Störung auf der Strecke? Die S-Bahn S3 erscheint nur als Ausweichweg, wenn die Nordbahn ausfällt oder stark verspätet ist.\n\n";
// Kennzahlen aus eigenen Daten (Zuglog, Logbuch der Stoerungen); fehlen, solange die Beobachtung nicht reicht
$fLlms = zl_filter(['bhf' => 'AP']);
$saetze = array_filter(zl_kennzahlen_saetze($fLlms, null, nb_statistik(nordbahn_dataset()['stoerungen_verlauf'] ?? [], null, $fLlms['tage'])));
if ($saetze) {
    echo "## Kennzahlen (Stand " . date('d.m.Y') . ")\n\n";
    foreach ($saetze as $satz) {
        echo "- " . $satz . "\n";
    }
    echo "- Details je Bahnhof, Richtung und Zug: " . $site . "/statistik/\n\n";
}
echo "## Aktuelle Lage als Text\n\n";
echo "- [Lage als Markdown](" . $site . "/lage.md): Status, aktive Störungen, nächste Züge, letzte Eilmeldungen, zuletzt aufgehobene Störungen. Mit `?bhf=KÜRZEL` für einen anderen Heimatbahnhof, z. B. `" . $site . "/lage.md?bhf=AEL`.\n";
echo "- Bahnhofskürzel: " . implode(', ', $bahnhoefe) . ". Hamburg: AH = Hamburg Hbf, ADF = Hamburg Dammtor, AA = Hamburg-Altona.\n\n";

echo "## MCP-Server\n\n";
echo "- " . $site . "/mcp: Remote-MCP-Server (Streamable HTTP, ohne Anmeldung, nur lesend) zum Eintragen als Connector in Claude, ChatGPT oder anderen MCP-Clients. Anleitung: " . $site . "/mcp-hilfe/. Werkzeuge: `lage` (wie lage.md, Parameter `bahnhof` als Name oder Kürzel), `abfahrten` (`bahnhof`, `richtung` hamburg|zurueck|beide, `anzahl`) und `stoerung` (`key` aus lage, Details einer Infrastrukturstörung).\n\n";

echo "## Daten als JSON\n\n";
echo "- [api/data](" . $site . "/api/data): Lagebild mit `stoerungen` (aktive Infrastrukturstörungen mit `titel`, `text`, `ki_titel`, `ki_text` in Alltagssprache, `beginn`, `ende`, `abgelaufen`), `eilmeldungen_live` (aktuell auf nordbahn.de), `eilmeldungen` (Historie), `sonderfahrplaene` (Sonderfahrpläne der Nordbahn mit `title`, `link` sowie `von` und `bis`: die Tage, an denen nordbahn.de den Eintrag zeigt, nicht unbedingt der Zeitraum der Änderung) und `stoerungen_verlauf` (Logbuch mit `first_seen`, `last_seen`).\n";
echo "- [api/abfahrten?bhf=APD](" . $site . "/api/abfahrten?bhf=APD): nächste Züge in `richtungen.hin` (Heimat → Hamburg) und `richtungen.rueck` (Hamburg → Heimat). Je Zug `zeit` (ISO 8601, mit Verspätung), `verspaetung` (Minuten), `linie`, `ziel`, `gleis`, `gleis_plan`, `ausfall`, `hinweis`, `ab` (Hbf, Dammtor oder Altona), `teil` (Teilausfall: `art` endet/beginnt mit `name`), `ersatz` (Ersatzabfahrt bei Ausfall), `lauf` (Halte ab dem Einstieg mit `name`, `zeit`, `ist` mit Prognose, `verspaetung`, `ausfall`, `heimat`). Die Ankunft ist Richtung Hamburg der letzte Halt in `lauf`, der nicht ausfällt, auf dem Rückweg der Halt mit `heimat`; lage.md nennt sie als „an …“. Mit `&nach=<ID>` (zweiter Bahnhof der Strecke) gilt `hin` von bhf nach nach und `rueck` zurück; das Ziel trägt dann `heimat`.\n";
echo "- [api/regio](" . $site . "/api/regio?bhf=AEL): DB-Regio-Züge RE6, RE7 und RE70 aus der HVV-Schnittstelle (Geofox), im Format von api/abfahrten (`richtungen.hin`, `richtungen.rueck`, je Zeile `quelle` = hvv). `bhf` ist AP, AEL, AGST, AIZ oder AWST; auf dem Rückweg nur RE, die dort halten.\n";
echo "- [api/s3](" . $site . "/api/s3): S-Bahn S3 zwischen Pinneberg und Hamburg Hbf aus der HVV-Schnittstelle (Geofox): `s3.level`, `s3.title`, `s3.detail` (ok, warn, alert; allein aus Ausfällen und Verspätungen der nächsten S3-Züge, HVV-Meldungen zählen dafür nicht), `s3.abfahrten` (zeit, ist, ziel, ab, delay_min, ausfall, gleis), `s3.meldungen` (HVV-Meldungen zu S3, RB60, RB61 und RB71 mit titel, text, geplant, aktiv, von, bis, linien; die S3 zählt nur, wenn der Titel der Meldung sie nennt). `ok` ist false, wenn die Schnittstelle nicht eingerichtet oder nicht erreichbar ist.\n";
echo "- [api/karte](" . $site . "/api/karte): Zugpositionen für die Live-Karte, berechnet aus dem Stationsmonitor (keine GPS-Ortung): `zuege[]` mit `zug`, `linie`, `von`, `nach`, `richtung` (nord, hamburg), `status` (wartet, halt, unterwegs, ziel), `verspaetung` (Minuten am nächsten Halt), `hinweis`, `lage` (`von`/`nach` oder `bei` mit Zeiten, `anteil` 0–1 zwischen den Halten, `lat`, `lon`, `text`) und `halte[]` (id, name, an, ab, an_ist, ab_ist, verspaetung, ausfall, gleis).\n";
echo "- Alle Endpunkte sind öffentlich, ohne Schlüssel, nur lesend. Bitte nicht häufiger als einmal pro Minute abrufen.\n\n";

echo "## Seiten\n\n";
echo "- [Startseite](" . $site . "/): Lagebild, Abfahrtstafel, letzte Meldungen (JavaScript für Live-Aktualisierung).\n";
echo "- [Häufige Fragen](" . $site . "/faq/): Datenquellen, Bedeutung der Statusstufen, Bahnhöfe, Benachrichtigungen.\n";
echo "- [Meldungen](" . $site . "/aktuell/): alle Meldungen als Chronik, ein Abschnitt je Tag, jüngste zuerst: Infrastrukturstörungen, Eilmeldungen der Nordbahn, HVV-Meldungen (7 Tage) und Pendlermeldungen (7 Tage), jede mit Status (aktiv, aufgehoben, abgelaufen, beendet), oben die Fahrplanänderungen (Baufahrplan und Sonderfahrpläne der Nordbahn zu RB60, RB61 und RB71 im Wortlaut der Nordbahn; wann sie gelten, sagt der jeweilige Text). Filter `?zeige=aktiv|stoerungen|nordbahn|pendler|hvv`, 40 Einträge je Seite (`&seite=N`). Die früheren Adressen /news/, /eilmeldungen/ und /stoerungen/ leiten dorthin um.\n";
echo "- Ereignisseiten: `" . $site . "/stoerung/<key>/` (z. B. BZI_33570) und `" . $site . "/eilmeldung/<id>/` (z. B. em-123456), beide mit Pendler-Text, Status (aktiv oder aufgehoben), Verlauf und den Meldungen zur selben Zeit. lage.md und die Meldungen verlinken darauf.\n";
echo "- [Live-Karte](" . $site . "/karte/): wo die Züge gerade sind; der Kartenausschnitt folgt dem Heimatbahnhof; Positionen gerechnet aus Laufweg und Prognose, nicht geortet.\n";
echo "- [Statistik](" . $site . "/statistik/): Pünktlichkeit im Berufsverkehr (Mo–Fr, nach Hamburg 5–10 Uhr, zurück 15–20 Uhr) mit den unzuverlässigsten und zuverlässigsten Zügen (Filter bhf, richtung=hin|rueck, tage=7|14|30|60) und Infrastrukturstörungen mit Ursachen (ansicht=strecke).\n";
echo "- [Was ist neu](" . $site . "/changelog/): Änderungen der Seite.\n\n";

echo "## Begriffe\n\n";
echo "- Infrastrukturstörung: Meldung der DB InfraGO von strecken-info.de für den Abschnitt Hamburg – Elmshorn – Itzehoe/Wrist (Signale, Weichen, Oberleitung, Personen im Gleis). `abgelaufen` heißt: das gemeldete Ende ist vorbei, die Störung dauert aber an.\n";
echo "- Eilmeldung: Kurzmeldung der Nordbahn auf nordbahn.de, meist Zugausfälle wegen Personal oder Fahrzeugen. `ki_titel`/`ki_text` sind von einem Sprachmodell formulierte Pendler-Fassungen, der Originaltitel steht in `title`.\n";
echo "- „nur bis Pinneberg“ / „erst ab Pinneberg“: Teilausfall, der Zug fährt nur einen Teil des Weges; ab Pinneberg fährt die S-Bahn nach Hamburg.\n";
echo "- Quellen: Stationsmonitor der Nordbahn (Abfahrten), nordbahn.de (Eilmeldungen), strecken-info.de (Störungen), HVV-Schnittstelle Geofox (S-Bahn S3, DB-Regio-Züge ab Elmshorn, HVV-Meldungen; nur wenn eingerichtet). Betreiber und Kontakt: " . $site . "/impressum/\n";
