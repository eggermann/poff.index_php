# Routing und Build: Baseline

Stand: aktuelle Source-Vereinfachung auf dev. Historische Befunde bleiben als solche erkennbar; kein Nachweis vollständiger Produktions- oder kompilierter Request-Laufzeitgleichheit. Die Tabellen nennen die wichtigsten Eingaben und Ergebnisse; Details und Sonderfälle stehen in den Handlern.

## Einstiegspunkte

| Einstieg | Verhalten |
| --- | --- |
| `src/includes/viewer.php` | JSON-Routen der normalen PageOff-Laufzeit unter `?mcp=1`; Wurzel aus `mcpRuntimeContext()`. Ruft den gemeinsamen `src/mcp/dispatcher.php` mit 19 Routen auf; eigener `info`-Standard. |
| `src/mcp/server.php` | Separater JSON-Einstieg mit gemeinsamem Dispatcher; Wurzel aus `getcwd()`. Nur `info`/unbekannt baut einen begrenzten Baum; `mcpEnsureConfig(..., false)` schreibt keine TOON-Metadaten. |
| `build/build.php` | Bettet denselben Dispatcher einmal ein. Wurzel stammt aus vertrauenswürdigem `POFF_BASE_DIR` oder dem Verzeichnis des Einstiegspunkts; HTTP-`base` kann sie nicht ändern. Fügt Fatal-Handler und `Throwable`-Behandlung hinzu. |
| `src/mcp/http-server.php` | Streamable MCP über `127.0.0.1:8080/mcp`; registriert eine Teilmenge als Tools mit eigenen Namen und Schemas. |

## Begriffsregel: Node API und MCP

Für einen Domainwechsel sendet der Editor einen JSON-POST an `?mcp=1&route=reconnect-node` mit `nodeId` und `url`. Die URL bezeichnet den öffentlichen HTTPS-Einstieg des Ursprungs-Nodes, zum Beispiel `https://beispiel.de/studio/index.php`. Die Gegenstelle meldet ihre gespeicherte Node-ID über `?ajax=node-identity`. Die Prüfung benötigt PHP ab 8.2 und cURL. Nur bei Übereinstimmung speichert PageOff die Adresse. Diese Bestätigung beruht auf HTTPS und der vom Ziel gemeldeten ID. Es gibt dafür keine Signatur mit einem Node-Schlüssel.

Beim Öffnen eines Works nutzt der Viewer die bestätigte Adresse mit `?ajax=resolve&open=1&nodeId=…&workId=…`. Der Ziel-Node leitet bei einem eindeutigen sichtbaren Treffer zur aktuellen Work-Ansicht weiter. Die bestehende JSON-Auflösung bleibt ohne `open=1` verfügbar.

`?mcp=1&route=…` in `viewer.php` und den Einzeldateien ist die bestehende PageOff JSON Node API; der Parametername ist historisch. `src/mcp/server.php` ist ein separater JSON-Einstieg mit gemeinsamem Dispatcher und eigenem Info-Adapter. Das eigentliche Streamable-MCP-Tool-Protokoll ist `src/mcp/http-server.php`. Diese Flächen unterscheiden sich in Routen, Requestschemas, Initialisierung und Seiteneffekten.

Für die Zielarchitektur bleibt die bestehende JSON-Node-API als Kompatibilitätsadapter in `index.php`. Das Streamable-MCP-Protokoll ist optional und darf nur auf die transportfreien Core-Operationen zugreifen. Ein Build-Schalter darf nicht versehentlich die JSON-API entfernen, die vorhandene Viewer-/Editor-Clients verwenden.

Der gemeinsame Dispatcher enthält die 19 allowlist-basierten Handlerzweige. Viewer/Standalone übergeben ihr Runtime-`poffDir`; Builder übergibt `mcpPoffDirOverride()`. Standalone übergibt seinen `configPath` für Style, Viewer/Builder den Node-TOON-Pfad. Viewer-Info enthält `route`/`mcpUrl`, Builder zusätzlich `rootDir`, Standalone einen lesenden Config-Snapshot mit Statusflags. Unbekannte Routen behalten den jeweiligen Info-Fallback. Fatal-/Throwable-Grenzen bleiben bei Viewer/Builder, Standalone behält seine bisherigen Grenzen einschließlich strukturierter413.

Shared Method Admission läuft vor Body-Decoding; damit ist die früher fehlende Builder-Methodenprüfung korrigiert. Handler-Autorisierung bleibt unabhängig davon verpflichtend. Kein optionaler MCP-Transport und keine Composer-MCP-Abhängigkeit wird dadurch für die JSON-API erforderlich.

## JSON-Routen

Alle 19 Handler-Routen liegen einmal in `src/mcp/dispatcher.php`; die drei Adapter übergeben ihre Initialisierung und Style-Konfiguration. `rootDir` wird intern übergeben. „Editor“ bedeutet Prüfung über `mcpEditorAccessState`, gegebenenfalls ergänzt durch weitere Pfad- und Modusprüfungen. Ohne eigene Statusangabe sendet `mcpJsonResponse` HTTP 200, auch bei manchen Fehlerobjekten; einzelne Handler verwenden explizite Fehlerstatus.

`workprompt` und `create` melden Fehler mit explizitem Status über `McpRouteFailure`. Die JSON-Adapter behalten Status und Felder der bisherigen Fehlerantwort bei. Der optionale Streamable-Dispatcher meldet dieselbe Operation als Toolfehler und kann weitere Aufrufe verarbeiten.

Bei Änderungen an einem File oder Folder ermitteln Viewer und Node API den physischen Pfad, das Gerät und den Inode über denselben Core-Helfer. Die Aufrufer prüfen weiterhin den Pfad und die Berechtigung. Die Node API prüft zusätzlich die gespeicherte Work-ID, sofern sie beim Erfassen bereits vorhanden war, und lehnt verlinkte Metadaten ab.

| Route → Handler | Haupteingabe | Zugriff, Ergebnis und mögliche Seiteneffekte |
| --- | --- | --- |
| `workprompt` → `handleWorkPrompt` | `file`, `style` | Editor; Prompt-/Layout-Ergebnis; kann Dateien schreiben. |
| `create` → `handleCreate` | `dest`, optional `path`, `url` | Editor; `created`, `copied`, `downloaded`, Fehler; erstellt, kopiert oder lädt Inhalt. |
| `edit-config` → `handleEditConfig` | `path`, POST-Daten | Editor und Edit-Modus; Konfiguration oder Fehler; POST kann Konfiguration schreiben. |
| `prompt-template` → `handlePromptTemplate` | `path`, Requestdaten | Editor; generiertes Template oder Fehler; Provider-Anfrage möglich. |
| `export-content` → `handleExportContent` | `path`, stabile Node/Work-Identität und explizite öffentliche Base-URL vom JSON-Adapter | Öffentlicher Pfad wird geprüft; JSON-Export mit `source` und Inhalten; liest Konfiguration und Viewer-Daten. Host/Proxy-Vertrauen bleibt deploymentabhängig; Base-URL-Erzeugung autorisiert keine Fetches. |
| `reconnect-node` → `handleReconnectNode` | `nodeId`, `url` | Authentifizierter Editor, POST; bestätigt entfernte Node-ID über HTTPS und speichert den Adresshinweis. Selbstgemeldete ID ersetzt keine Peer-Authentifizierung. |
| `import-remote` → `handleImportRemote` | `path`, `url`, `sourceId`, `replace`, `mode`, `destinationName`, `createPlayer` | Editor; Ergebnis oder Fehler; Netzwerkzugriff, Konfiguration und optional lokale Dateikopie. |
| `remote-work-presentation` → `handleRemoteWorkPresentation` | Requestdaten und expliziter `requestOrigin`-Kontext (Host/Scheme vom JSON-Adapter) | Editor; Ergebnis oder Fehler; Netzwerkzugriff und mögliche Layout-Änderung. Same-origin private-preview-Ausnahme nutzt diesen Kontext; Reverse-proxy-Vertrauen bleibt deploymentabhängig. |
| `converters` → `handleConverters` | Filter wie `path`, `mimeType`, `kind` | Editor; Converter-Liste; liest lokale Angebote. |
| `convert` → `handleConvert` | Payload mit `source`, `converter` | Editor; Konvertierungsergebnis; führt Converter aus. |
| `converter-offers` → `handleConverterOffers` | Requestdaten und explizite Node-URL vom JSON-Adapter | Öffentliches Angebot; `ok`, `route`, Anbieter und Converter; liest lokale Angebote. Host/Proxy-Vertrauen bleibt deploymentabhängig. |
| `remote-converters` → `handleRemoteConverters` | Requestdaten, insbesondere Node-URL und Pfad | Editor; Angebote oder Fehler; fragt entfernten Node ab. |
| `register-node` → `handleRegisterPoffNode` | Requestdaten, Pfad und Ziel | Editor; Registrierungsantwort; liest Work-Konfiguration und sendet Netzwerk-Anfrage. |
| `convert-offered` → `handleConvertOffered` | Payload | Signierter vertrauenswürdiger Peer, POST; explizit veröffentlichte ausführbare Capability, HMAC/Zeit/Nonce/Slots; führt nur Owner-Implementierung aus. |
| `create-converter` → `handleCreateConverter` | `path`, Payload | Editor; Ergebnis oder Fehler; erstellt Converter-Dateien. |
| `save-converted-work` → `handleSaveConvertedWork` | `sourcePath`, `conversion` | Editor; Ergebnis oder Fehler; speichert generiertes Work. |
| `bulk-convert` → `handleBulkConvert` | Ordner und Converter-Payload | Editor; Liste von Ergebnissen und Fehlern; konvertiert und aktualisiert Sichtbarkeit. |
| `converter-prompt` → `handleConverterPrompt` | `path` | Editor; Prompt und Grain-Metadaten; liest Dateien. |
| `style` → `handleStyleRoute` | `prompt` | Ergebnis mit Style-Informationen; liest den konfigurierten Kontext. |
| unbekannt / `info` | keine | Drei bewusst unterschiedliche lesende Info-Antworten; keine neue TOON-Synchronisierung. |

`http-server.php` bietet `workprompt`, `create`, `export_content`, `import_remote`, `converters`, `convert`, `save_converted_work`, `create_converter` und `converter_prompt`. Das ist keine vollständige Abbildung aller JSON-Routen. Dazu kommt der eigenständige `src/mcp/server.php`-Einstieg; seine Adapterrolle muss von der normalen `viewer.php`-Laufzeit getrennt bewertet werden.

### Converter-Routen: discrepancy check

Die frühere Vermutung, `converter-offers`, `remote-converters` oder `convert-offered` fehlten im aktuellen GitHub-Quellstand, trifft auf den hier geprüften Arbeitsstand nicht zu. Alle drei Routen sind in `src/includes/viewer.php`, `src/mcp/server.php` und `build/build.php` registriert; der Handler liegt in `src/mcp/routes/converter-network.php`. Vertragstests prüfen die gemeinsame Source-Einbettung und 63 vor der Extraktion erfasste Verdrahtungsfälle aller drei Adapter. Die Streamable-MCP-Tool-Liste ist ein separater, absichtlich kleinerer Transport und enthält diese Provider-Routen nicht.

Das belegt Routing im Source und Build-Rezept, keine Live-Laufzeitparität. Die Routen bleiben Teil der bestehenden JSON Node API und dürfen nicht an das optionale Streamable-MCP-Transportpaket gekoppelt werden. Request-/Response-Felder, Autorisierung und offene SSRF-/Payload-Grenzen sind in [remote-converter-protocol.md](remote-converter-protocol.md) festgehalten.

### Optionalitätsgrenze

`src/mcp/http-server.php` ist eine separate Laufzeitdatei und wird nicht in `index.php` eingebettet. `build/build.php` fügt jedoch weiterhin die `mcp/routes/*.php`-Handler in den Einzeldatei-Build ein, weil dieselben Handler auch die bestehende JSON-Node-API bedienen. Diese Handler bei einem MCP-Schalter zu entfernen, würde daher bestehende `?mcp=1&route=…`-Clients brechen.

Die Streamable-MCP-Laufzeit wird separat installiert: `composer install` im Projektroot installiert LightnCandy; `composer install --working-dir=src/mcp` installiert zusätzlich den MCP-Transport in `src/mcp/vendor`. `php src/mcp/http-server.php` lädt beide Autoloader und meldet fehlende MCP-Abhängigkeiten mit dem Installationshinweis. Bestehende Installationen, die MCP noch im Root-Vendor haben, bleiben startfähig. Die JSON-Node-API bleibt im Einzeldatei-Build. Die MCP-Tools rufen derzeit noch gemeinsame Route-Handler auf; die vollständige Trennung aller Geschäftslogik in den Core bleibt ein weiteres Architekturziel.

## Build-Abhängigkeiten und nächste Prüfung

Der Builder fügt Viewer- und Editor-Quellen in Reihenfolge ein, führt `cmsHandleEditAction()` aus und hängt danach MCP-Helfer und Routen an. Er entfernt dafür ausgewählte `require_once`-Zeilen. `PoffConfigBuilder` transformiert Traits; Worktype-Definitionen, Templates und Assets werden zusätzlich eingebettet. Daher reicht das Verschieben einer Datei allein nicht: Source-Imports und Build-Reihenfolge müssen gemeinsam angepasst werden.

Die Reihenfolge beginnt mit eingebetteten LightnCandy-Quellen, gefolgt von Funktionen, `MediaType`, gemeinsamen Converter-Operationen/Wachen, den zehn Converter-Traits und der Fassade, Worktype-Traits und `Worktype`. Worktype-Definitionen und Templates werden beim Build geladen und als Daten eingesetzt. Danach folgen Konfigurations- und Auth-Helfer, Viewer- und Editor-Dateien sowie die MCP-Liste. Der Builder setzt anschließend Routing und HTML zusammen; `<!-- NAV_PLACEHOLDER -->` wird mit der Navigation ersetzt. Diese Skizze ersetzt nicht die detaillierte Reihenfolge in `build/build.php`.

`BuildConfig.php` verankert `POFF_OUTPUT_DIR` am Repository und entfernt führende Schrägstriche. Ein vermeintlich absoluter temporärer Pfad wird daher nicht direkt als absoluter Pfad verwendet. `POFF_SKIP_DISTRIBUTION_COPIES=1` überspringt Kopien und deren Bereinigung, aber die Ausgabe wird weiterhin direkt mit `file_put_contents` geschrieben. Ein isolierter Kandidat benötigt deshalb einen vorher geprüften, eigenen relativen Zielpfad; `npm run build` erzeugt zusätzlich Assets und darf die vorhandenen Änderungen nicht überschreiben. Keine Kandidatenerzeugung wurde hier ausgeführt.

`tests/mcp.routing-contract.test.js` prüft gemeinsame Dispatch-Eigentümerschaft, vollständiges dokumentiertes Routeninventar und 63 repräsentative Vorher-/Nachher-Verdrahtungsfälle einschließlich unbekannter Routen und bewusster Adapterunterschiede. `json-dispatch-admission.test.js` prüft reale Shared-/Standalone-Methodenfehler vor übergroßen Body-Leseversuchen sowie lesendes Info ohne Metadaten-Schreibzugriff. Das ist keine vollständige HTTP-/Browser-/kompilierte Laufzeitgleichheit. Der optionale Streamable-MCP-Einstieg bekommt keine neuen Tools.

PHP-Quellkomposition entfernt nur äußere PHP-Tags, damit Literale wie `<?php` im privaten Integritätsvertrag erhalten bleiben. Deklarationskomposition und Importreihenfolge sind geprüft; vorhandene isolierte Bundle-/Mirror-Tests bleiben erhalten. Auslieferung benötigt weiterhin alle dokumentierten Sidecars. Kein normaler Build oder Deployment ist damit autorisiert.

Erster Core-Schritt: `mcpRemoteUniqueImportedName()` delegiert jetzt an `PoffConfig::uniqueImportedName()`. Der Route-Adaptername bleibt erhalten. Trait-Flattening wird durch `tests/build.poffconfig.test.js` plus `tests/php_build_poff_config.php` geprüft; direkte Collision-Fälle deckt `tests/php_poffconfig_unique_imported_name.php` ab.
