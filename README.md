# Bahn-Pinneberg.de

Statusseite für Pendler auf den Nordbahn-Linien RB 60, RB 61 und RB 71 zwischen Hamburg, Elmshorn, Itzehoe und Wrist: aktive Störungen (strecken-info.de), die nächsten Züge vom eigenen Bahnhof und zurück (Stationsmonitor der Nordbahn) und die Eilmeldungen der Nordbahn. Live unter https://bahn-pinneberg.de/.

Ein privates Projekt ohne Verbindung zur NBE Nordbahn Eisenbahngesellschaft.

## Aufbau

Das Wurzelverzeichnis des Repos ist das Web-Root. Reines PHP ohne Framework, kein Build-Schritt.

| Ordner | Inhalt | Von außen |
| --- | --- | --- |
| `seiten/` | Seiten und dynamische Textdateien (`start.php`, `faq.php`, `karte.php`, `stoerung.php`, `sitemap.php`, `robots.php` …) | nur über die Adressen der `.htaccess` (`/faq/`, `/stoerung/<key>/`, `/sitemap.xml` …) |
| `api/` | Endpunkte, je Datei einer (`/api/data` → `api/data.php`), dazu `/mcp` und `/pendler/verwalten/` | ja |
| `inc/` | Bibliotheken und Bausteine, die nur eingebunden werden (`store.php`, `render.php`, `geofox.php`, `footer.php` …), dazu `strecke.json` | nein |
| `assets/` | CSS, JavaScript, Schriften, Icons, Vorschaubilder, Leaflet | ja |
| `dev/`, `tests/` | Werkzeuge, Demo-Modus, `config.example.php`, Tests | nein, nicht im Deploy |
| `cache/`, `config.php` | Daten und Konfiguration, nur auf dem Server | nein |

Die `.htaccess` ordnet jede Adresse zu; was dort nicht steht, gibt es außer unter `assets/` und `api/` nicht (404, auch für Dateien direkt im Wurzelverzeichnis). `sw.js`, `manifest.webmanifest`, `favicon.ico` und die Icons behalten ihre Adresse im Wurzelverzeichnis und kommen aus `assets/`, ebenso `/og/*.png` für schon geteilte Links. Eine neue Seite braucht deshalb einen Eintrag in der Liste der Seiten in `.htaccess` und `dev/router.php`.

| Pfad | Zweck |
| --- | --- |
| `seiten/start.php` | Startseite, rendert Lagekarten, Störungen und Eilmeldungen server-seitig. Reihenfolge: Lagekarten, Abfahrten, dann „Von Pendlern“ (nur mit Pendlermeldung oder Einladung zum Melden), zuletzt die S3. Störungskarten und Meldungsliste stehen nicht mehr auf der Startseite: die Lagekarten „Infrastruktur“ und „Eilmeldung“ führen zur Meldung, bei mehreren zu `/aktuell/`. Die Züge stehen vor den Einzelheiten, damit sie auch an einem Störungstag ohne Scrollen sichtbar sind; die Karte „Infrastruktur“ nennt die Störung deshalb selbst (`nb_status_infra`: Titel und `nb_stoerung_kurzzeit`) |
| `assets/js/dashboard.js`, `assets/css/dashboard.css` | Aktualisiert die Seite im Browser, Abfahrtstafeln, Benachrichtigungen. Damit die Seite beim Laden nicht springt, rendert der Server Platzhalterzeilen in die Nordbahn-Tafeln (`nb_render_board_skelett`, im Script `skelettZeilen`) und setzt die Richtung nach der Tageszeit (`nb_richtung_jetzt`, `nb_boards_klasse`); die Klasse `js` an `<html>` kommt aus dem Inline-Skript im Head (`nb_theme_head`) und fällt nach zehn Sekunden wieder weg, wenn `dashboard.js` seinen Start nicht mit `data-app` meldet (Script nicht geladen). Eine Wahl gegen die Tageszeit liegt vier Stunden in `sessionStorage` (`nordbahn.richtung`). Gemerkte Züge sind in der Tafel markiert (`dep--mein`). Für Screenreader sagt `ansagen()` in der versteckten Statuszeile `#ansage` nur Neues an (neue Störung, neuer Zugausfall, aus `notifyNew`), die Tafeln selbst sind keine Live-Regionen |
| `inc/geofox.php`, `api/s3.php`, `api/regio.php`, `dev/geofox.php` | HVV-Schnittstelle Geofox GTI: S3-Abfahrten ab Pinneberg und Hamburg Hbf; DB-Regio-Züge RE6/RE7/RE70 für die Heimatbahnhöfe Pinneberg, Elmshorn, Glückstadt, Itzehoe und Wrist unter `/api/regio?bhf=<ID>` (Cache `cache/geofox-regio-<id>.json`, Hamburger Tafeln geteilt in `cache/geofox-regio-stadt.json`, Rückweg nur RE mit Halt am Heimatbahnhof, Zeilen im Format von api/abfahrten, die Startseite mischt sie in die Tafel); HVV-Meldungen zu S3/RB60/RB61/RB71 (die S3 zählt an einer Meldung nur, wenn der Titel sie nennt, `GF_S3_IM_TITEL`: der HVV hängt Meldungen oft an alle Linien des Abschnitts), Statusregel `gf_status` allein aus den gemessenen Abfahrten, Meldungen färben die S3-Karte nicht; Cache `cache/geofox.json`; Endpunkt `/api/s3?stadt=altona|stadthausbruecke|jungfernstieg|hbf` (Cache je Stadtbahnhof, Meldungen geteilt); Diagnose der Rohantworten ohne SSH über `/api/s3?roh=<NORDBAHN_PUSH_TOKEN>`; CLI zum Prüfen des Zugangs. Aus, solange `NORDBAHN_GEOFOX_USER`/`NORDBAHN_GEOFOX_PASSWORD` in `config.php` leer sind |
| `seiten/aktuell.php`, `inc/chronik.php` | Meldungen `/aktuell/` als Chronik: alle Quellen in einer Liste, ein Abschnitt je Tag, jüngste zuerst, oben der Block „Fahrplanänderungen“ (Baufahrplan, Ausblick). Jeder Eintrag: Quelle mit Ort, Status (Aktiv, Aufgehoben, Abgelaufen, Beendet, Geplant), Titel, ein Satz Text, Statuszeile mit Herkunft (DB InfraGO, nordbahn.de, HVV, Pendler). Filter `?zeige=aktiv\|stoerungen\|nordbahn\|pendler\|hvv`, 40 Einträge je Seite. Bewertungsknöpfe nur bei aktiven Pendlermeldungen (`[data-pd-knoepfe]`, gefüllt von pendler.js). HVV aus dem Logbuch `cache/hvv-log.json` (`gf_hvv_log_update`, ungeplante, 7 Tage), Pendler aus `cache/pendler/meldungen.json` (freigegebene, auch abgelaufene). `/news/`, `/eilmeldungen/` und `/stoerungen/` leiten per 301 auf die Filter um; die Lagekarten führen bei mehreren Meldungen auf `?zeige=aktiv` |
| `nb_stoerung_hinweis()` in `inc/render.php` | Hinweis ohne spürbare Folgen: `ki_folgen` = `keine` aus dem Alert-Workflow (KI-Urteil, Werte `keine`, `verspaetungen`, `ausfaelle`, `sperrung`), ohne Urteil nur bei leerer SPNV-Wirkung und Einschränkung nicht „schwer“. Hinweise zählen nicht in Lagekarte, Startseite, „Wichtig“, Statistik und Web Push (`nb_push_events_data`: Wechsel der Folgen gilt als neu bzw. als Entwarnung) |
| `nb_ausblick()` in `inc/render.php` | Ausblick „Geplante Fahrplanänderungen“ auf der Startseite, im Block „Fahrplanänderungen“ unter `/aktuell/` und in lage.md: Sonderfahrpläne der Nordbahn (`sonderfahrplaene` im Push), die RB60, RB61 oder RB71 nennen und deren Fenster heute offen ist oder in den nächsten `NB_AUSBLICK_TAGE` (14) Tagen beginnt, höchstens `NB_AUSBLICK_MAX` (6). `von` und `bis` (`data-day-start`/`-end` auf nordbahn.de) sind das Anzeigefenster der Nordbahn und nicht immer der Zeitraum der Änderung, sie dienen deshalb nur der Auswahl: Die Liste zeigt den Titel im Wortlaut und behauptet weder „gilt gerade“ noch ein eigenes „ab“ oder „bis“. Steht vorn im Titel ein Zeitraum mit Doppelpunkt, wandert genau dieser Text in die Zeitspalte. Der Baufahrplan ab/bis Altona, den die Lagekarte der Nordbahn schon nennt (`nb_baufahrplan`), fehlt dort. Nur server-seitig gerendert; auf der Startseite mit Kreuz zum Wegklicken (Kennung `sf:<id>`) |
| `nb_wichtig_stoerung()`, `nb_wichtig_eilmeldung()` in `inc/render.php` | Einstufung „wichtig“ (Feld `wichtig` in api/data, für Push und Skripte); eine eigene Seite dafür gibt es nicht mehr |
| `seiten/stoerung.php`, `seiten/eilmeldung.php`, `inc/ereignis.php` | Ereignisseiten `/stoerung/<key>/` und `/eilmeldung/<id>/`: gleicher Aufbau für beide (Text, Status, Verlauf, „Zur selben Zeit“); Verlauf aus dem Logbuch der Störungen (`verlauf` je Eintrag) und dem Logbuch der Eilmeldungen (`cache/eilmeldungen-log.json`: Stände der Nordbahn-Seite und wann die Meldung dort verschwand) |
| `seiten/llms.php`, `seiten/lage.php` | `/llms.txt` (Beschreibung für KI-Assistenten) und `/lage.md` (aktuelle Lage als Markdown, `?bhf=` für den Bahnhof, mit absolutem Abrufzeitpunkt) |
| `seiten/mcp-hilfe.php`, `seiten/nutzungsbedingungen.php`, `seiten/openai-challenge.php` | Anleitung für den MCP-Server (`/mcp-hilfe/`), Nutzungsbedingungen (`/nutzungsbedingungen/`) und Domain-Nachweis für das ChatGPT-App-Verzeichnis unter `/.well-known/openai-apps-challenge` (Token aus `NORDBAHN_OPENAI_CHALLENGE` in `config.php`, ohne Token 404). Datenschutz zum MCP-Server unter `/impressum/#mcp` |
| `api/mcp.php` | MCP-Server `/mcp` für Claude, ChatGPT und andere MCP-Clients: Streamable HTTP ohne SSE und ohne Sitzung, JSON-RPC per POST, keine Anmeldung. Werkzeuge `lage` (wie lage.md), `abfahrten` (`bahnhof` als Name oder Kürzel, `richtung` hamburg/zurueck/beide, `anzahl`) und `stoerung` (`key` oder Adresse der Ereignisseite), alle nur lesend aus denselben Caches wie die Seite. Limit 120 Werkzeugaufrufe je Besucher und Stunde (`cache/mcp-limit/`, Kennung wie beim Feedback), Aufrufe je Tag und Werkzeug in `cache/mcp-zaehler.json` (90 Tage). Prüfen mit `npx @modelcontextprotocol/inspector` |
| `seiten/karte.php`, `assets/js/karte.js`, `api/karte.php`, `inc/strecke.json`, `assets/vendor/leaflet/` | Live-Karte `/karte/`: wo die Züge der RB60, RB61 und RB71 gerade sind. Keine GPS-Ortung: `api/karte` liest die Tafeln aller 15 Bahnhöfe (Hamburg Hbf, Dammtor, Altona und die zwölf Nordbahn-Halte), holt für jeden Zug, der in den nächsten 20 Minuten irgendwo abfährt, den Laufweg mit Prognose je Halt und rechnet aus den Ist-Zeiten, zwischen welchen Halten er ist und wie weit (`ka_lage`). Züge, die ihren letzten Zwischenhalt verlassen haben, bleiben aus dem vorigen Stand bekannt. Cache `cache/karte.json` 60 s, bis 3 Minuten alter Stand sofort mit Erneuerung im Hintergrund. `inc/strecke.json` hält Koordinaten (DS100-Kürzel, aus den DB-Stammdaten) und den Streckenverlauf; `node dev/strecke.js` holt die Gleise von Overpass (OpenStreetMap) und schreibt die Stützpunkte jeder Kante entlang der echten Schienen neu (ohne Netzzugang: `node dev/strecke.js osm.json` mit gespeicherter Overpass-Antwort); `karte.js` zeichnet mit Leaflet (selbst gehostet unter `assets/vendor/leaflet/`) auf OpenStreetMap-Kacheln und bewegt die Züge zwischen zwei Abrufen nach ihren Ist-Zeiten weiter. CLI zum Prüfen gegen gespeicherte XML-Dateien: `php api/karte.php <verzeichnis>` mit `<ID>.xml` je Tafel und `zug-<nummer>.xml` je Laufweg |
| `api/fahrplan.php` | Fahrplan je Bahnhof für die Suche unter „Meine Züge“: `/api/fahrplan?bhf=APD` liefert `hin` und `rueck` mit Zugnummer, Linie, Planzeit, Ziel, Startbahnhof und beobachteten Wochentagen aus dem Zuglog der letzten 14 Tage (`fp_aus_logs`), Cache `cache/fahrplan-<bhf>.json` 30 Min. Varianten desselben Pendelzugs (Baufahrplan, Fahrplanwechsel: andere Nummer, bis 10 Minuten daneben, nie am selben Tag, beide werktags oder beide am Wochenende, `fp_variante`) werden ein Eintrag mit `nummern` und `varianten`. Die Rückrichtung kennt die Seite für alle Bahnhöfe, die Hinrichtung nur für abgefragte Bahnhöfe |
| `inc/zuglog.php` | Zuverlässigkeit je Zug: Tageslogs in `cache/zuglog/` (Nordbahn und, getrennt mit `quelle: hvv`, DB Regio aus `api/regio`), Auswertung je Filter in `cache/zugstat-*.json` (30 Min. gecacht) für die Statistikseite; Pünktlichkeit je Fahrt (jüngste 30 Fahrten, ab 5 Fahrten) unter `/api/zugfahrt?station=<ID>&dir=hin|rueck&zug=<Nr>` für die aufgeklappte Fahrt der Startseite (`api/zugfahrt.php`, Cache je Bahnhof und Richtung `cache/zugstat-fahrt-<ID>-<dir>.json`) |
| `api/abfahrten.php` | Nächste Züge aus dem Stationsmonitor, mit Teilausfall-Erkennung. Tafeln und Zugauskünfte parallel per curl_multi, Cache 60 s; ein bis zu 3 Minuten alter Stand wird sofort geliefert und im Hintergrund erneuert. Jede Zeile trägt den Laufweg ab dem Einstieg (`lauf`); daraus zeigt die Tafel die Ankunft je Zug, Richtung Hamburg am letzten bedienten Halt, auf dem Rückweg am Heimatbahnhof (`ankunftZeile` in `dashboard.js`, `nb_ankunft` in `inc/render.php` für lage.md und den MCP-Server), ohne zusätzliche Abfrage. Mit `?bhf=AP&nach=AEL` die Strecke zwischen zwei Bahnhöfen (`abf_strecke_build`, Cache `abfahrten-<von>-nach-<nach>.json`): `hin` von bhf nach nach, `rueck` zurück, das Ziel trägt im Laufweg `heimat`, `direkt` ist false zwischen den Ästen. Die Startseite wählt Von/Nach über die Routenleiste (`initRoute`); einen bestimmten Hamburger Bahnhof filtert der Browser (`hamburgFilter`), umgeleitete Züge bleiben mit Hinweis |
| `api/push.php` | Nimmt alle 2 Minuten das Datenpaket aus n8n an (Token-geschützt) |
| `api/sammeln.php` | Sammellauf für die Statistik: n8n ruft ihn nach dem Push alle 2 Minuten auf (POST, Token wie bei `api/push`), er baut die Abfahrten aller 12 Heimatbahnhöfe und schreibt sie ins Zuglog. Hbf, Altona und Dammtor werden je Lauf nur einmal geholt (höchstens 15 Tafeln), nachts zwischen 01:30 und 03:45 ruht er |
| `api/data.php` | Liefert das letzte Paket an den Browser |
| `api/revision.php` | Holt die aktuelle Revision von strecken-info.de für n8n |
| `api/subscribe.php`, `inc/notify.php`, `inc/webpush.php` | Web Push: Abos annehmen, Ereignisse erkennen, verschlüsselt versenden (VAPID, aes128gcm, ohne Fremdpakete). „Meine Züge“: gemerkte Züge je Abo (`nb_push_clean_zuege`), Erkennung je Zug in `nb_push_events_meine` |
| `assets/js/app-hinweis.js` | Startseite: Zeile „Als App nutzen“ unter den Lagekarten, nie im Vollbild, ab dem zweiten Besuchstag (`nordbahn.besuche`), weggeklickt 60 Tage Ruhe (`nordbahn.apphinweis.weg`). iOS: „Wie?“ öffnet ein Sheet (`<dialog class="app-sheet">`) mit den Schritten; sonst nur, wenn der Browser `beforeinstallprompt` schickt, „Installieren“ ruft dessen Dialog. Plausible-Ereignis `App-Hinweis` mit `aktion` |
| `assets/js/sw.js` | Service Worker unter `/sw.js`, registriert von `nav.js` auf jeder Seite: zeigt Push-Nachrichten an und hält den letzten Stand für offline. Seiten und die lesenden Endpunkte (`API_MERKEN`) zuerst aus dem Netz (Frist 6 bzw. 8 s), sonst aus dem Cache; API-Antworten aus dem Cache tragen `X-NB-Offline: 1`, dann zeigt die Seite „Offline · Stand …“ (`offline` in `dashboard.js`, `state.offline` in `karte.js`). Dateien unter `/assets/` mit `?v=` Cache zuerst. Manifest und iOS-Angaben kommen aus `nb_app_head()` in jedes `<head>` |
| `api/feedback.php`, `assets/js/feedback.js`, `nb_render_feedback()` in `inc/render.php` | Feedback-Knopf unten links auf jeder Seite (Footer): Dialog mit Art, Nachricht und optionalem Kontakt, `feedback.js` schickt ihn an `/api/feedback`, der Endpunkt reicht ihn an einen Discord-Webhook weiter. Nur POST vom eigenen Origin, Bot-Filter, Honeypot, fünf Nachrichten je Besucher und Stunde (`cache/feedback/`), `allowed_mentions` leer. Aus, solange `NORDBAHN_FEEDBACK_WEBHOOK` in `config.php` leer ist |
| `api/pendler.php`, `assets/js/pendler.js` | Pendlermeldungen `/api/pendler`: kurzer Text (10 bis 200 Zeichen) mit Thema (`lage` 1 Std., `sev` 4 Std., `bahnhof` 12 Std., `tipp` 1 Std.), Bahnhof (der Dialog schickt derzeit immer `STRECKE` = ohne Bahnhof; die API nimmt weiter die 12 Heimatbahnhöfe plus Hbf, Dammtor, Altona) und optional Zugnummer (nur für Züge der Live-Karte oder frischer Tafeln mit Abfahrt laut Plan in höchstens 20 Minuten, `nb_pd_bekannte_zuege`; der Server speichert dazu Linie und Ziel als `zug_text`). GET liefert die laufenden freigegebenen Meldungen; POST `aktion` = `schreiben`, `stimmt` (verlängert um die Laufzeit des Themas, höchstens 24 Std. nach dem Schreiben), `stimmt_nicht` und `unangemessen` (je zwei verschiedene IPs: beendet bzw. ausgeblendet bis zur Entscheidung), `loeschen` (mit dem Zufallsgeheimnis des Browsers). Prüfung vor dem Veröffentlichen: feste Regeln (`nb_pd_regeln`: Links, Telefonnummern, E-Mail-Adressen, Kontrollen, grobe Beleidigungen, doppelter Text), dann KI über den n8n-Webhook `NORDBAHN_PENDLER_PRUEFUNG` (Antwort `{"ok":true}` oder `{"ok":false,"grund":"person"}`, höchstens 60 Prüfungen je Stunde); ohne Webhook gelten nur die Regeln und die Meldung ist sofort sichtbar, mit Webhook, aber ohne Antwort wartet sie auf Freigabe. Jede Meldung geht an Discord (`NORDBAHN_PENDLER_WEBHOOK`, sonst Feedback-Kanal) mit Link auf `/pendler/verwalten/?id=…&sig=…` (HMAC mit `NORDBAHN_PUSH_TOKEN`) zum Freigeben oder Entfernen. Drei abgelehnte oder entfernte Meldungen sperren die Tageskennung bis Mitternacht. Eine Datei `cache/pendler/meldungen.json`, Einträge nach 7 Tagen gelöscht; Limits 3 Meldungen je Besucher, 10 je IP und Stunde. `pendler.js` zeigt sie auf der Startseite (Bereich „Von Pendlern“, höchstens drei, Heimatbahnhof zuerst, Einladung zum Schreiben nur bei Störung oder großer Verspätung), in der aufgeklappten Fahrt (nur lesen) und unter `/aktuell/#pendler`; „Melden“ in der Kopfleiste öffnet den Dialog mit optionaler Zugauswahl aus `/api/karte` (auf anderen Seiten über `/aktuell/?melden=1`). Aus mit `NORDBAHN_PENDLER => false` |
| `inc/store.php`, `inc/render.php` | Gemeinsame Funktionen, Konfiguration, Bahnhofsliste |
| `seiten/faq.php`, `seiten/changelog.php` | Eigene Seiten, verlinkt aus dem Footer und dem Handy-Menü |
| `seiten/einstellungen.php` | Einstellungen `/einstellungen/` (noindex): Meine Züge mit Bahnhof, Richtung und Suche, Benachrichtigungen (an/aus, Was, Wann, Anleitung für den Home-Bildschirm), gespeicherte Daten mit „Alles löschen“. Erreichbar über die Glocke im Kopf jeder Seite und das Handy-Menü; `dashboard.js` startet dort mit `bootEinstellungen()` ohne Nachladen der Lage |
| `assets/js/nav.js`, `nb_render_kopf()` in `inc/render.php` | Kopfzeile aller Seiten: Bereiche Start, Meldungen, Live-Karte, Statistik, rechts der Hell/Dunkel-Schalter (`#theme-toggle`, Wahl in localStorage `nordbahn.theme`, vor dem Zeichnen gesetzt von `nb_theme_head()` als Inline-Skript mit CSP-Nonce in jedem `<head>`) und die Glocke als Link zu den Einstellungen (`tool--an`, wenn Benachrichtigungen an sind); unter 720 px hinter einem Menü-Knopf (`<details>`, klappt auch ohne JavaScript), `nav.js` schließt es bei Klick daneben und mit Escape |
| `cache/` | Daten auf dem Server (nicht im Repo, nicht im Deploy) |
| `tests/` | Tests, siehe unten |

Die Daten kommen aus zwei n8n-Workflows: „Nordbahn Dashboard Push“ sammelt Störungen und Eilmeldungen ein und schickt sie an `api/push`; „Strecken-Info Störungen Alert“ formuliert Pendler-Texte und meldet per Telegram, Discord und X.

## Konfiguration

`dev/config.example.php` als `config.php` ins Web-Root kopieren:

- `NORDBAHN_PUSH_TOKEN`: muss mit dem Token in den n8n-Workflows übereinstimmen
- `NORDBAHN_SITE_URL`: öffentliche Adresse, Grundlage für Canonical, Open Graph, Sitemap und robots.txt
- `NORDBAHN_PLAUSIBLE_JS`: Script-URL der Plausible-Site, leer für kein Analytics. Jeder Seitenaufruf trägt die Eigenschaft `heimat` (gewählter Heimatbahnhof oder „Prisdorf (Vorgabe)“), dazu die Ereignisse `Bahnhof` (Wechsel), `Zug gemerkt` (aus der Suche unter „Meine Züge“, mit `richtung`) und `Feedback` (abgeschickt, mit `art`). In Plausible unter Properties bzw. Goals auswerten.
- `NORDBAHN_FEEDBACK_WEBHOOK`: Discord-Webhook für das Feedback-Formular, leer für keinen Feedback-Knopf
- `NORDBAHN_PENDLER`, `NORDBAHN_PENDLER_PRUEFUNG`, `NORDBAHN_PENDLER_WEBHOOK`: Pendlermeldungen an/aus (Vorgabe an), Adresse des n8n-Webhooks für die KI-Prüfung (leer: Freigabe von Hand) und Discord-Kanal für neue Meldungen (leer: Feedback-Kanal)
- `NORDBAHN_VAPID_PUBLIC`, `NORDBAHN_VAPID_PRIVATE`, `NORDBAHN_VAPID_SUBJECT`: Schlüsselpaar für Web Push, erzeugen mit `php dev/vapid.php`; ohne Schlüssel gibt es nur Benachrichtigungen bei geöffnetem Tab
- `NORDBAHN_GOOGLE_VERIFICATION`, `NORDBAHN_BING_VERIFICATION`: Verifizierungs-Codes für Search Console und Bing Webmaster Tools
- `NORDBAHN_IMPRESSUM`: optional, überschreibt die Impressumsangaben Feld für Feld (`name`, `zusatz`, `strasse`, `ort`, `land`, `email`, `hoster`)

`cache/` muss für PHP beschreibbar sein; der Ordner wird beim ersten Push angelegt.

## Web Push

Wer Benachrichtigungen einschaltet, bekommt sie auch bei geschlossener Seite: der Browser registriert `sw.js`, abonniert beim Push-Dienst seines Herstellers und meldet das Abo an `api/subscribe` (Endpunkt, Schlüssel, Heimatbahnhof, Zeitregel). Der Versand hängt am n8n-Push: `api/push.php` antwortet n8n und ruft danach `nb_push_run()` auf, das neue Störungen (sobald der Pendler-Text da ist, spätestens nach sechs Minuten), aufgehobene Störungen, neue Eilmeldungen (ohne stumme) und Zugausfälle am Heimatbahnhof der Abonnenten erkennt und verschlüsselt verschickt. Abos mit 404/410 werden gelöscht.

**Meine Züge:** Unter Einstellungen (`/einstellungen/#meine`) sucht man seinen Zug nach Bahnhof, Richtung und Abfahrtszeit („8:13“, „813“, „RB 71“, „Altona“). Die Vorschläge kommen aus `/api/fahrplan` und der aktuellen Tafel; Varianten stehen mit „sonst 08:17 → Hbf“ dabei. Gemerkt wird im Browser (`localStorage` `nordbahn.meine`: Bahnhof, Richtung, Zugnummer, `nummern` aller Varianten, Linie, Planzeit, Startbahnhof, Ziel, Wochentage), die Liste geht mit dem Abo an `api/subscribe` (höchstens acht Züge, je Zug bis zu fünf Nummern). Nach jedem Laden des Fahrplans gleicht `meineAbgleichen()` die gemerkten Züge ab: neue Varianten kommen zu den Nummern, Zeit und Ziel folgen der zuletzt gesehenen, zwei gemerkte Varianten desselben Zugs werden einer. `nb_push_run()` liest die Tafel jedes Bahnhofs, an dem jemand einen Zug gemerkt hat, findet den Zug über eine seiner Nummern (sonst Linie und Planzeit) und meldet ab einer Stunde vor der Abfahrt Ausfall, Ersatz ab einem anderen Hamburger Bahnhof, Teilausfall, Bus, Verspätung ab 5 Minuten (erneut bei 10, 15, 20, 30, 45, 60) und Gleiswechsel. Gemerkt wird in `push-state.json` je Zug und Tag, was schon gemeldet ist; alle Meldungen zu einem Zug und Tag tragen denselben `tag` und ersetzen sich auf dem Gerät. Diese Meldungen gelten unabhängig von der Zeitregel, nur an den gewählten Wochentagen. Mit „Nur meine Züge“ (`nur` im Abo) entfallen Störungen, Eilmeldungen und Ausfälle am Heimatbahnhof.

## Lokal entwickeln

```
php -S 127.0.0.1:8080 dev/router.php
```

Der Router bildet die Rewrites der `.htaccess` nach. Ohne `config.php` läuft die Seite mit leeren Daten; die Abfahrten kommen live vom Stationsmonitor.

Ganz ohne Netz und mit erfundenen, aber realistischen Daten läuft der Demo-Modus:

```
NORDBAHN_DEMO=stoerung php -S 127.0.0.1:8080 dev/router.php
```

`dev/demo.php` füllt dann vor jedem Aufruf einen eigenen Cache im Temp-Verzeichnis (der echte `cache/` und `config.php` bleiben unberührt), alle Zeiten relativ zu jetzt: Störungen, Eilmeldungen und Sonderfahrpläne wie aus n8n, die Tafeln aller zwölf Bahnhöfe, S3 und HVV-Meldungen, DB Regio in Elmshorn, Live-Karte und ein Zuglog der letzten 14 Tage für Statistik und „Meine Züge“. Szenarien: `ruhig`, `leicht` (einzelne Verspätungen, eine gerade aufgehobene Störung), `stoerung` (Signalstörung mit Ausfall, Gleiswechsel, Zug nur bis Pinneberg, Ersatz ab Altona, Eilmeldung und HVV-Meldung) und `bau` (Baufahrplan ab/bis Altona). Im Browser wechselt `/?demo=ruhig` usw. das Szenario. So lässt sich eine Störungslage ansehen, ohne auf die nächste echte zu warten. Die Tafeln entstehen mit den Bausteinen der Tests und laufen durch dieselbe Aufbereitung wie echte Antworten.

Die Abfahrtslogik lässt sich auch gegen gespeicherte XML-Dateien prüfen:

```
php api/abfahrten.php --bhf=APD heimat.xml hbf.xml altona.xml dammtor.xml [zuege/]
```

Favicon, Logo im Kopf und Webapp-Icons (`assets/icons/`) entstehen aus `dev/icon/zug-front.webp`:

```
python3 dev/icon/build.py   # braucht Pillow
```

Die Vorschaubilder für Messenger und soziale Netze (`assets/og/*.png`) entstehen aus `dev/og/template.html`:

```
node dev/og/build.js     # braucht Playwright mit Chromium
```

## Tests

```
php tests/run.php          # alle
php tests/run.php teil     # nur Tests mit "teil" im Namen
```

Ohne Fremdpakete. Die Tests bauen die XML-Antworten des Stationsmonitors und der Zugauskunft selbst und rechnen mit einer festen Uhrzeit. Auf GitHub laufen sie bei jedem Pull Request und vor jedem Deploy.

## Deploy

Ein Push auf `main` lässt erst die Tests laufen und spiegelt dann das Repo per SFTP ins Web-Root (`.github/workflows/deploy.yml`). Nötige Secrets im Repo: `DEPLOY_HOST` (nur der Hostname), `DEPLOY_USER`, `DEPLOY_PASSWORD`, `DEPLOY_PATH` (Pfad zum Web-Root der Domain, z. B. `/www/htdocs/xyz/bahn-pinneberg.de`). `config.php` und `cache/` bleiben vom Deploy unberührt.

Achtung: der Mirror läuft mit `--delete`, alles im Zielverzeichnis, was nicht im Repo ist, wird gelöscht. Der Workflow prüft deshalb vorher, ob `DEPLOY_PATH` auf ein Home-Verzeichnis zeigt, und bricht dann ab.
