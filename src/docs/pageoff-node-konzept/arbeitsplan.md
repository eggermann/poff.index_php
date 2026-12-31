# PageOff: klarer Architekturansatz

Stand vom 31. Dezember 2026 auf `release/pageoff-1.0` ab `d480ba4`. Die [Architektur](architektur.md) beschreibt die Zuständigkeiten. Der [Prüfbericht](compiled-runtime-verification.md) nennt die drei geprüften Builds und den Stand auf Mother-Test. Die parallele Storage-Arbeit ist ausgenommen.

| Bereich | Verantwortung | Anknüpfung im Quellstand |
| --- | --- | --- |
| Core | Works, Ordner, Metadaten, Identität und Zugriff | `src/includes/PoffConfig/`, `src/includes/Worktype/`, `src/includes/auth.php` |
| Frontend-Kit | Viewer, Editor, Layouts und Navigation | `src/includes/viewer/`, `src/assets/` |
| Host | Direkte Verbindungen, Einreichungen und Moderation je Ordner | Alle drei Builds in Chromium geprüft. Auf Mother-Test bleibt der Host ausgeschaltet. |
| API und Protokoll | Öffentliche Auflösung, Austausch und Automatisierung | `src/mcp/server.php`, `src/mcp/routes/` |
| Storage | Dateien, Ordnerkonfigurationen und Work-Metadaten | `poff.config.json`, `.works/`; ein ID-Index ist eine offene Option. |
| Build und Distribution | Quellen und Assets zur auslieferbaren Installation zusammenstellen | `build/`, `scripts/build/build-assets.js`, `scripts/build/watch-build.js` |
| Erweiterbare Fähigkeiten | Ressourcen erkennen, Works rendern, Layout-Pakete auflösen und Konverter ausführen | `src/includes/MediaType.php`, `src/includes/Worktype/`, `src/includes/Converter.php` |

Die Bereiche überlappen im heutigen Code teilweise. Die Zuordnung beschreibt Zuständigkeiten, keine Behauptung, dass sie bereits vollständig getrennt sind. Graph und Identität gehören fachlich zum Core; das Host-Modul verwaltet seine eigenen Verbindungen. Die Ressource bleibt beim Ursprung, ihr Verbindungseintrag beim Host. Das Frontend entscheidet über die Darstellung der vom Protokoll bereitgestellten Daten.

## Bisherige Core-Schritte

Die Namensvergabe bei Remote-Import-Kollisionen liegt jetzt als `PoffConfig::uniqueImportedName()` im Core. `mcpRemoteUniqueImportedName()` bleibt als Kompatibilitätsadapter in der MCP-Route. Der PHP-Builder flacht die Core-Methode mit den bestehenden `PoffConfig`-Traits in `index.php` ein. Geprüft sind normale und wiederholte Namenskollisionen sowie leere Namen. Das ist ein kleiner transportfreier Baustein; die übrige Remote-Import-Logik bleibt vorerst in der Route.

`PoffConfig::newWorkId()` hält die Work-ID-Vergabe im Core. Folder-Kopien vergeben neue IDs für kopierte Folder- und Datei-Metadaten über `PoffConfig::reassignWorkIdForCopy()`. `PoffNodeIdentity` hält die Node-ID separat in `poff.node.json`; Export ergänzt `source.nodeId` und `workId` pro lokaler Work, ohne `source.id` zu entfernen. Feed-Import speichert Quell-IDs getrennt von lokalen IDs und nutzt eine gültige Node-ID als stabilen Feed-Schlüssel. `PoffNodeIdentity::rotate()` plus `scripts/runtime/rotate-node-identity.php` bieten eine explizite Offline-Rotation für Klone; der Start eines Klons wird nicht automatisch blockiert. Pfade und Domains bleiben Adressen, keine Identitäten. Copy-/Move-Regeln sind umgesetzt; echte Work-ID-Kollisionen und die verpflichtende Klonprozedur bleiben offen.

Der read-only Work-ID-Resolver gibt nur eindeutige Treffer zurück und meldet mehrere Treffer als mehrdeutig. `edit=move` erhält IDs bei Folder- und File-Moves, bewegt die dateinamengebundenen File-Sidecars mit und aktualisiert Parent-Tree-Metadaten. Remote-Feed-Regeln liegen transportfrei in `PoffRemoteFeedImport`: Eintragsnormalisierung, Rekursion/Flattening der Copy-Dateien sowie sichere und kollisionsfreie Zielnamen. Die bisherigen `mcpRemote…`-Funktionen bleiben Kompatibilitätsadapter; die Route behält Netzwerkzugriff, Schreiben und Berechtigungsprüfung. Regressionen prüfen Legacy-Felder, ungültige Node-IDs, verschachtelte Assets und die bisherigen Dateinamensregeln.

`Converter::offerableFor()` wählt passende Konverter nach der bestehenden Angebotsregel aus. `converter-offers` liest den Request, erzeugt die Anbieter-URL und gibt nur die öffentlichen Felder im Format `poff-converter/1` aus. Die Auswahl lässt sich im Core ohne HTTP-Request verwenden.

Der aktuelle Umsetzungsstand für Converter Works, Identität, Ausführung und Sicherheitsgrenzen steht in [Converter Architecture](converter-architecture.md). Der Ablauf vom Work Editor bis zum gespeicherten Generated Work und die offenen Punkte sind dort anhand des `dev`-Quellstands beschrieben.

Die automatische Feed-Quell-ID wird in `PoffRemoteFeedImport::sourceId()` bestimmt: gültige Node-ID zuerst, sonst Host der Feed-URL, sonst `remote`. Die frühere Ableitung aus `source.id` oder `origin.host` entfällt; eine explizit beim Import übergebene `sourceId` bleibt möglich. Beim erneuten Import mit `replace` werden Einträge ohne gespeicherte Node-ID anhand der exakt gleichen Feed-URL ersetzt. Ohne `replace` erfolgt keine automatische Migration. `PoffConfig::ensure()` erhält die gespeicherte `remoteSources`-Liste auch beim Neuaufbau der Ordnerkonfiguration.

Bei bekannter Node-ID und gespeichertem Feed-Pfad kann `replace` denselben Feed auch nach einem Adresswechsel zuordnen. Verschiedene Ordnerfeeds desselben Nodes bleiben getrennt. Fehlen für einen alten Feed sowohl passende URL als auch Node-ID und Pfad, wird er nicht geraten oder automatisch entfernt.

Die tatsächlichen Route-, Editor- und Speicherverträge sowie die offenen Sicherheitsgrenzen sind jetzt in [remote-converter-protocol.md](remote-converter-protocol.md) festgehalten. Die Routen existieren im Quellrouter, Standalone-JSON-Router und Builder; es ist keine Neuanlage der Routen erforderlich.

## Reihenfolge für die Ausarbeitung

1. **Transport/Core trennen:** weitere reine Konfiguration und Import-Operationen aus MCP-Routen in den Core verschieben; vorhandene Routennamen als Adapter erhalten.
2. **Node API spezifizieren:** stabile ID-Auflösung, Export, Remote-Referenzen, Fehlerstatus, Auth und Dateisystemeffekte als unabhängige Verträge festhalten.
3. **Graph-Verbindungen:** Speicher-Ist-Stand und Zielregeln für Parentfolder, direkte Node-/Work-Paare, Relay und Offline-Zustand sind dokumentiert. Importierte externe Tree-Refs lassen sich lokal und unter Config-Lock im zugehörigen physischen Parentfolder unmounten; Sidebar und Request benennen dies als Unmount und verhindern lokale Datei-Löschung bei Pfadkollision. Der Editor bietet getrennte Wege: **Feed-Follow** importiert direkte Einträge, **Mount this Work** legt eine einzelne identitätsgebundene File-/Folder-Referenz idempotent an, **Mount this Node** speichert eine Node-ID mit URL-Hinweis, **Copy** erzeugt lokale Ressourcen. Mounts gewähren keine Berechtigung und importieren keine indirekten Einträge. Regression prüft Work-/Folder-Mounts, Node-Mount-Idempotenz und Unmount, verschachtelte Config, andere Parentfolder-Kanten, Quellinhalte, Adressmap und direkte Traversal-Grenzen. Manuelle Verfügbarkeitschecks und File-Work-Abrufstatus sind implementiert; URL-/Cache-Frische, persistenter Offline-Status, Hintergrundprüfungen und Bereinigung gemeinsam genutzter Feed-Abos bleiben offen.
4. **MCP optional machen:** Streamable-Transport und Composer-Abhängigkeit sind separat installierbar; die Handler bleiben wegen der JSON-Node-API eingebettet. Die weitere Entkopplung ihrer Geschäftslogik bleibt offen.
5. **Externe Works prüfen** – In der Sidebar zeigt **Check** den gegenwärtigen Status. Bei einem Fehler bleibt der Verweis erhalten. **Reconnect** bestätigt eine neue HTTPS-Adresse für die Node. Die [Statusregeln](node-trust-model.md) beschreiben, wann das Ergebnis unbekannt bleibt.
6. **Host im Laufzeitsystem prüfen** – Der Vier-Node-Test prüft Moderation und Rücknahme per Beleg. Der Browsertest deckt getrennte Kuratoren für verschachtelte Hosts ab. Die Prüfungen müssen mit den neuen Entwicklungs-, Produktions- und Starter-Dateien wiederholt werden.
7. **Build und Einführung absichern:** jede Änderung in temporärer Einzeldatei prüfen; generierte Inhaltsausgaben und bestehende lokale Build-Dateien unangetastet lassen.
8. **Erweiterbarkeit erhalten:** Worktype-, Layout- und Converter-Verträge beibehalten; nur capability-spezifische Core-Grenzen extrahieren. [Audit-Baseline](erweiterbarkeit-baseline.md)
9. **Remote Converter abschließen:** Explizite Angebotsfreigabe, HMAC-Node-Authentifizierung, Replay-Schutz, Pfad-Minimierung, begrenzte Payloads, sichere Save-Modes und DNS-/Verbindungs-Pinning sind umgesetzt und durch Regressionen abgesichert. Ein kontrollierter lokaler PHP-HTTP-Provider deckt signierte Text- und Bildkonvertierung, Ergebnis und lokales Speichern samt Herkunft ab. Standalone PHP grains verlangen ebenfalls signierte Peer-Requests; das Image grain lädt keine caller-gesteuerten URLs mehr. Neue Converter Works exportieren stabile Work-Identität additiv; die alte Converter-ID bleibt kompatibel. `trusted-php`-Works laufen nur mit externer Operator-Installation außerhalb des öffentlichen Node-Verzeichnisses und hash-geprüfter Freigabe pro `(nodeId, workId)`; dieselbe Implementierung läuft lokal oder auf dem signierten Provider-Node. Die spätere isolierte Browser-Auswahl samt Preview/Save und lokal verifiziertem Provider-TLS ist in compiled-runtime-verification.md geprüft; Produktions-TLS bleibt offen. Schlüsselwechsel ist als Betreiberverfahren dokumentiert; automatischer Handshake und Quotas bleiben offen. Remote-Konvertierung ist für explizit freigegebene und konfigurierte Peers nutzbar; sie ersetzt keine Betreiberentscheidung über vertrauenswürdige Provider.

Für jeden Schritt gelten die Akzeptanzkriterien im gemeinsamen MLMS-Zielbaum. Bei Änderungen an Zuständigkeiten, Vertrauensmodell oder Veröffentlichung ist die jeweilige Freigabe zu beachten.

## Priorisierter Rest-Backlog

1. **PageOff 1.0 abschliessen** – Die [Release-Vorbereitung](release-1.0.md) trennt Mother auf `pageoff.de` vom geschützten Mother-Test. Die PHP-8.2- und UI-Korrekturen brauchen neue, geprüfte Builds. Elternlink, öffentliche Node-ID, Download und SHA-256 vor der Freigabe abgleichen.
2. **Betrieb absichern** – Vor öffentlicher Nutzung private Metadaten, PHP-Zuordnung, TLS, Speichergrenzen, Prozessrechte und Wiederherstellung auf dem Zielsystem nachweisen. Bei einem Konflikt während eines [Move](security-architecture.md#move-ownership-and-recovery) bleibt das Journal zur Klärung erhalten.
3. **Kompatibilität wahren** – Vor dem Abschalten alter Anmeldewege externe Clients erfassen. Bei einem unabhängigen Klon die Node-ID vor der Vernetzung rotieren. Das vorhandene Werkzeug erhält die Work-IDs. Eine zusätzliche Neunummerierung bei einem Fork bleibt eine eigene Entscheidung.
4. **Adapter weiter trennen** – Gemeinsame Fachlogik bei belegter Doppelung in den Core verschieben. Routennamen und das Einzeldateiformat bleiben erhalten. Automatische Adressmeldungen sind zurückgestellt. Es gilt der manuelle HTTPS-Reconnect.

## Architecture Simplification & Legacy Retirement — source pass

Implemented: identity-safe canonical catalogs/selection/template/preview/provenance, shared operation budgets and read/hash reuse, normal owner installation of historical templates, shared image/text transformations with guarded compatibility endpoints, ten Converter modules and one source-owned JSON dispatcher. Characterization/regressions preserve public/wire IDs, existing formats/save semantics, operator authority and source/build contracts. Current inventory/migration/rollback and source-versus-release status are in architecture-simplification.md. Physical direct endpoint removal is blocked on installed-client inventory; runtime/deployment/OS-isolation and separate security-roadmap gates remain. Source verification is complete (354 MCP /87 focused /41 editor). A subsequent explicitly authorized disposable build/runtime check is recorded below; deploy/commit/push/merge remain unauthorized.


## Compiled Runtime & Release Verification — 30. November 2026

Abgeschlossener isolierter Nachweis: Produktions- und Development-Build jeweils72/72 reale HTTP-Prüfungen; bestehender Work Editor im echten Chromium mit Passwort-Login, expliziter Provider-Auswahl, stabiler Identität, PNG-Preview ohne Ablage und lokalem Generated Work. Reload/Provider-Move, ID-/Layout-/Template-Erhalt beim Ersatz, HMAC/Replay und Apache-Dateisperren belegt. Keine Anwendungskorrektur erforderlich; originale generierte Dateien und MAMP-/Produktions-Nodes blieben unverändert. [Umfang, Hashes und Release-Grenzen](compiled-runtime-verification.md).

Nächste getrennte Vorhaben: Authentication & Credential Lifecycle (einschließlich URL-Token-Migration), MCP-Ressourcenlimits und danach betreiberabhängige Prozessisolation. Kein automatischer Beginn oder Deployment; Produktions-/Nginx-/Decoder-/OS-Nachweise bleiben offen. Historischer Architektur-Rest-Backlog oben ist keine neue Freigabe zur großen Umstrukturierung.


## Authentication & Credential Lifecycle — Quellziel abgeschlossen, 30. November 2026

Implementiert: private versionierte Tokenverwaltung mit Ablauf/Widerruf/Rotation, Editor-Sessions und Cookies mit serverseitigen Grenzen, aktueller Browser-Tokenersatz beim Passwortwechsel, getrennte MCP-Audience/Scopes/Pfade und Request-/Callback-Prüfung. Legacy-API/URL/MCP-Profile bleiben zur Migration standardmäßig kompatibel und getrennt abschaltbar; keine stille globale Sperre. Echte MCP-HTTP-Regression prüft zusätzlich frühe Ablehnung ohne Keep-Alive-Desynchronisierung. Sicherheitsvertrag und Betreiber-CLI stehen in security-architecture.md. Abnahme: 354/354 MCP-Tests und 68/68 fokussierte Tests in 14 Suites bestanden. PHP-Lint für alle 12 geänderten PHP-Dateien, JavaScript-Syntax und `git diff --check` bestanden. Die isolierten Kandidaten bestanden 73/73 HTTP-Prüfungen in Production und 72/72 in Development. Dazu kommen 17 HTTP-Prüfungen für den Credential-Lebenszyklus und den Umgang mit URL-Tokens und echter Browser mit Passwortwechsel, Remote-Preview/Save und Logout samt Widerruf eines kopierten Tokens. Details und Hashes in compiled-runtime-verification.md; keine echten Nodes oder originalen Build-Ausgaben geändert. Kein Deployment/Commit/Push/Merge.

Nächster ausführbarer Schritt im getrennten Backlog: begrenzte MCP-Batch-/Queue-/SSE-Ressourcenannahme mit Regressionen. Betreiberseitige Inventur, Reprovisionierung und explizite Legacy-Abschaltung sowie persistenter privater Auth-Speicher/TLS/Proxy/Nginx bleiben Rollout-Voraussetzungen; diese Migration wurde auf echten Nodes nicht ausgeführt.


## Decentralized Node Architecture Completion — aktiver Ressourcenschritt

Der Streamable-MCP-Adapter lässt pro Listener zwei parallele Anfragen zu. Eine weitere Anfrage erhält HTTP 503 und einen Hinweis auf eine Sekunde Wartezeit. Der Server schließt diese Verbindung. Im lokalen Test wurde nach dem Abbruch einer der beiden laufenden Anfragen wieder ein Platz frei. Ein JSON-Batch enthält höchstens zwei Anfragen, ein SSE-Batch eine. Höchstens acht SSE-Streams laufen gleichzeitig, jeweils bis zu 15 Minuten und 32 MiB. Die Gesamtlast über mehrere Prozesse und Proxys muss der Betreiber prüfen.

Die Bildkonvertierung prüft die Abmessungen vor dem Dekodieren. Für den Upload von Originaldateien gilt diese Pixelgrenze bisher nicht. [Lokale Imagick-Tests](security-audit.md#native-imagick-rehearsal-on-29-december-2026) belegen ausgewählte Grenzen. Für fremden PHP-Code und nicht geprüfte Decoder fehlt ein isoliertes Betriebsprofil. Der MLMS-Zielbaum enthält Status und Abhängigkeiten.

Goal 4.3/4.4 Fortschritt: Editor kann zusätzlich zu Work-/Folder-Mounts einen Node direkt als lokalen Graph-Link mounten. Die Verbindung speichert Node-ID und eine URL-Adresse; sie erzeugt weder Trust noch Berechtigung und importiert keine Works. Der Mount ist je Parentfolder anhand Node-ID idempotent. Node-, Folder- und Work-Referenzen lassen sich lokal unmounten, ohne Ursprungsressourcen oder andere Parentfolder zu verändern. Manuelle Verfügbarkeitschecks und File-Work-Abrufstatus sind implementiert; persistenter Offline-Status, Hintergrundprüfungen und ein gemeinsamer Graph-Vertrag bleiben offen.
