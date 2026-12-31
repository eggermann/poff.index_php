# PageOff – Oberste Architektur

**Konzeptstand: 20. November 2026**

## Grundidee

PageOff ist ein dezentrales, dateibasiertes Content-Management-System. Jede Installation ist ein eigenständiger Node, der seine Dateien, Works, Metadaten und Layouts selbst verwaltet. Nodes können sich verbinden und bilden einen gerichteten Graphen, keinen zentral verwalteten Verzeichnisbaum.

> Ein Node besitzt seine Ressourcen. Ein Host verwaltet seine Verbindungen. Ein Frontend-Kit bestimmt deren Darstellung.

Es gibt keine verpflichtende zentrale Instanz. `off.page` ist ein Host nach denselben Regeln wie andere Hosts.

## Vier logische Schichten

### Dateisystem und Metadaten

- Normale Dateien und Ordner bleiben die Inhalte.
- `poff.config.json` speichert Ordnerkonfigurationen, Work-Einträge und Einstellungen.
- `.works/` enthält Metadaten einzelner Works.
- Layouts können lokal definiert oder aus übergeordneten Ordnern geerbt werden.
- Eine zentrale Datenbank ist nicht erforderlich.

### PageOff-Core

Der Core verwaltet Works, Ordner, Ressourcen, dauerhafte Work-IDs, ID-zu-Pfad-Auflösung, lokale Parentfolder-Beziehungen, Metadaten, Layout-Vererbung, öffentliche Bereitstellung und grundlegende Zugriffsprüfungen.

Dateilayouts, gespeicherte Layout-Vorgaben und Worktype-Zuordnungen werden nur bis zur nächsten erkannten Node-Wurzel vererbt. Die Suche erkennt die lokale Node-ID, Auth-Dateien und den vom Betreiber gesetzten Pfad `POFF_BASE_DIR`. Layout-Sammlungen schließen Vorlagen aus erkennbaren verschachtelten Nodes aus. Direkte PHP-Aufrufe außerhalb der Installation, für die keine Node-Wurzel erkennbar ist, behalten den bisherigen Elternordner-Fallback.

Beim Bearbeiten eines Originallayouts prüfen Editor und Node API das Layout-Verzeichnis innerhalb der eigenen Node. Die Sicherung für die Wiederherstellung und der Schreibvorgang verwenden denselben aufgelösten Pfad. Ein Save überträgt nur die Layout-Dateien, die im Request ausdrücklich angegeben sind. Der Editor wertet ältere Feldnamen vor der Sicherung ebenso aus wie die aktuellen.

Eine lokale Work-ID liegt bei Foldern in `poff.config.json`, bei Files in `.works/<Dateiname>.config.json`. Die stabile Referenz ist `nodeId + workId`; Domain und URL sind nur veränderliche Adressen. `poff.node.json` speichert die Node-ID. Der lesende Resolver akzeptiert eine eindeutige sichtbare Work-ID und meldet Mehrdeutigkeit ausdrücklich. Der authentifizierte Browser-Editor persistiert eine frische Folder-ID beim Laden der Editor-Konfiguration unter dem Node-Mutations-Lock; ein Save mit expliziter alter ID scheitert, wenn am Ziel eine ID-lose Ersatz-Work liegt. Editor-Snapshots speichern zusätzlich Zielpfad und Device/Inode; auch Path-only Legacy-Saves bleiben request-kompatibel, werden aber bei einem ersetzten Ziel am alten Pfad zurückgewiesen. Der authentifizierte `edit=move`-Pfad bewegt Folder-Metadaten beziehungsweise File und filename-bound Sidecars gemeinsam. Kopien erhalten neue Work-IDs. Ein Pfadindex wird derzeit nicht persistiert.

### Node API und MCP-Adapter

Die bestehenden JSON-Routen unter `?mcp=1&route=…` sind PageOffs rückwärtskompatible Node API mit historischem Namen. Der eigenständige `src/mcp/server.php` ist ein weiterer JSON-Einstieg. Das Streamable-MCP-Tool-Protokoll liegt separat in `src/mcp/http-server.php`. Viewer, Standalone-JSON und Builder verwenden denselben JSON-Dispatcher mit bewusst verschiedenen Info-/Kontextadaptern. Das optionale Streamable MCP behält sein eigenes kleineres Tool-Protokoll und seine Transportgrenzen.

Im `edit-config`-Pfad liest der Dispatcher HTTP-Methode und Request-Body und reicht sie als Handler-Eingaben weiter. Der Handler selbst greift dadurch nicht auf `$_SERVER` oder den HTTP-Body-Reader zu; bestehende GET-/POST-Verträge bleiben erhalten. Auch `converters` erhält normalisierte Body-/Query-Werte explizit vom Dispatcher; Streamable MCP übergibt die Tool-Felder direkt. Die Conversion-Handler `convert`, `save-converted-work` und `bulk-convert` konsumieren ebenfalls nur die Payload, die ihr Adapter übergibt. Katalog-, Registrierungs- und signierte Peer-Handler konsumieren explizite Request-Payloads. Converter Offers erhält die Node-URL als explizites Handler-Argument. Export Content erhält seine öffentliche Basis-URL vom JSON-Dispatcher. Beim optionalen Streamable-Tool löst der Adapter die Request-URL auf, falls kein `baseUrl` angegeben ist, und übergibt den Wert ausdrücklich. `prompt-template`, `remote-work-presentation` und `create-converter` erhalten ihre Body-Daten ebenfalls als explizite Handler-Eingaben. Ein Routing-Vertragstest hält Request-Kontext in den Adapterdateien und sperrt Transport-Helper in Core- und Route-Modulen. Remote Presentation verwendet weiterhin Host-/Scheme-Kontext für seine Same-Origin-Preview-Grenze; dieser Vertrauensvertrag bleibt separat offen. Andere Handler werden schrittweise auf dieselbe klare Grenze geprüft.

Zielrichtung: Core-Operationen bleiben ohne Netzwerk oder MCP verfügbar. Die Node API adaptiert Requests in die vorhandenen JSON-Routen; das Streamable-MCP-Protokoll ist ein optionaler Adapter. Der Einzeldatei-Builder behält die bestehende JSON-Node-API bei, damit vorhandene Clients weiter funktionieren. Der Streamable-HTTP-Einstieg und seine Composer-Abhängigkeit sind separat installierbar. Seine Tools verwenden derzeit noch gemeinsame Route-Handler, deren fachliche Logik schrittweise in den Core gehört.

### Optionales Host-Modul

Das optionale Host-Modul verwendet bestehende Folder Works, stabile IDs und direkte Einträge im lokalen `tree`. `PoffHost` trifft Entscheidungen unter der Node-Sperre, der Editor-Adapter verarbeitet HTTP und die Ordneransicht bietet Einreichung und Moderation an. Die bisherige Link-Einreichung bleibt für gewöhnliche Ordner erhalten.

Ein Host kann einen ganzen Node oder einzelne Works verknüpfen. Die Originalressource bleibt beim Ursprungs-Node. Eine Verbindung erstellt weder automatisch eine Dateikopie noch erfordert sie Synchronisation. Der lokale Host-Eintrag liegt im eigenen Parentfolder. Mehrere Hosts können dieselbe externe Ressource in unterschiedlichen Parentfoldern führen.

### Frontend-Kit

Das Frontend-Kit rendert Works, stellt Layouts und Gestaltung bereit, bietet Ordner- und Netzwerknavigation, zeigt externe Ressourcen als normale Works und kann gemountete Nodes durchsuchbar machen. Es kann unerreichbare Ressourcen als offline anzeigen.

Ob ein fremder Node wie ein Ordner durchsuchbar ist oder als Einstiegspunkt erscheint, entscheidet das Frontend-Kit. Core stellt dafür die nötigen öffentlichen Informationen und Zugriffe bereit.

**Code-Stand:** Viewer und Navigation liegen in `src/includes/viewer/`, `src/includes/nav-render.php` und `src/assets/js/`. Gemountete Folder Works öffnen lokal, wenn ihre Node-Adresse bestätigt ist: Der Empfänger lädt den sichtbaren Folder-Export über `(nodeId, workId)`, rendert die allowlist-basierten Einträge mit seinem lokalen Folder-Worktype und dem Layout des empfangenden Parentfolders. Verschachtelte Folder-Links behalten die Identität des lokalen Mount-Eintrags getrennt von der Ziel-Work-ID; der Viewer prüft die Mount-Kante erneut, bevor er den Unterordner abruft. Ohne bestätigte Adresse bleibt der vorhandene HTTP(S)-Link-Fallback. File Works verwenden weiterhin ihre vorhandenen Preview-/Snapshot-Pfade. Die Sidebar bietet **Reconnect**, Move und für gemountete Folder Works/Nodes einen manuellen **Check**. Persistenter Health-Status und Hintergrundprüfungen bleiben offen.

**Frontend-Zielregel:** Ein lokales Layout darf die Präsentation einer Verbindung ändern, aber weder Quell-Work noch Identität verändern. Die UI folgt einer Verbindung über ihre stabile Referenz, zeigt Offline-Verfügbarkeit als Zustand der Verbindung und bewahrt sie bei Fehlern. Navigation in einen fremden Node bleibt eine bewusste Frontend-Entscheidung; direkte Graph-Kanten werden nicht stillschweigend zu rekursivem Crawling.

### Erweiterbare Fähigkeiten

Worktypes beschreiben, wie erkannte Ressourcen fachlich eingeordnet und gerendert werden. Layout-Pakete bestimmen die Präsentation eines Works. Converter transformieren Ressourcen ausdrücklich und können daraus neue Works erzeugen. Diese Fähigkeiten bleiben getrennt: Ressourcenerkennung löst weder Rendering noch Konvertierung aus; ein Layout ändert weder Ressource noch Work-Identität; ein entdeckter Remote-Converter erlaubt keine lokale Ausführung seines Codes.

Der heutige Code registriert Worktypes und Converter über Dateien, Bundles und Build-Einbettung; einen gemeinsamen Plugin-Manager gibt es nicht. Architektur-Ziel führt deshalb keinen generischen Plugin-Rahmen ein. Exakte Matching-, Fallback-, Template- und Builder-Regeln stehen in der [Erweiterbarkeits-Baseline](erweiterbarkeit-baseline.md) und müssen als Kompatibilitätsverträge erhalten bleiben.

**Remote Converter:** `converter-offers`, `remote-converters` und `convert-offered` sind im aktuellen Viewer-Router, Standalone-JSON-Router und Builder vorhanden. Die bestehende Integration umfasst Provider-Abfrage im Work Editor, Remote-Ausführung und lokales Speichern. Vertrag und offene Sicherheitsgrenzen stehen in der [Remote-Converter-Protokollreferenz](remote-converter-protocol.md). Öffentliche Offer-/Execution-Autorisierung ist nicht mit lokaler Editor-Authentifizierung gleichzusetzen.

## Node, Host, Work und Verbindung

- **Node:** unabhängige PageOff-Installation mit eigener Adresse und eigenen Ressourcen.
- **Host:** aktivierter Ordner innerhalb einer Installation. Ein Node kann mehrere Hosts betreiben.
- **Work:** identifizierbare lokale oder externe Ressource beziehungsweise ein Eintrag.
- **Parentfolder:** Ordner, der einen Work-Eintrag enthält und dessen lokalen Kontext bestimmt.
- **Verbindung:** lokaler Eintrag, der auf einen externen Node oder ein externes Work verweist.

### Graph-Vertrag: Ist-Stand und Zielregel

Heute bestehen externe Einträge aus frei konfigurierten Links wie `linkUrl`, importierten Feed-Einträgen und direkten Mount-Referenzen im `tree`. Work-Mounts speichern den Ursprung als `remoteNodeId` + `remoteWorkId`; Node-Mounts speichern `externalNode` + `remoteNodeId` und eine `pageLink`-Adresshint ohne Work-ID. Ein Feed-Eintrag kann den direkt abfragbaren Feed getrennt als `remoteFeedNodeId` und aktuelle Adresse als `remoteFeedUrl` speichern. Auf Folder-Ebene hält `remoteSources` die Feed-Adresse und – sofern bekannt – die Node-ID. Ältere Einträge ohne stabile IDs bleiben gültig. Die Editoraktion **Mount this Work** legt eine einzelne File-/Folder-Referenz an; **Mount this Node** legt eine Node-Referenz an. Beide erstellen lokale Tree-Einträge und geben keine Berechtigungen. **Move** verschiebt eine direkte gemountete Referenz zwischen lokalen Parentfoldern oder benennt sie dort um. Es ändert nur den lokalen Tree-Eintrag und bewahrt Work-/Node-ID, Ursprungsadresse und Provenienz. Über ein privates Journal unter `.works` wird die Zielkante zuerst veröffentlicht und danach die Quellkante entfernt; die nächste Node-Mutation vervollständigt einen unterbrochenen Vorgang. Parentfolder-IDs, exakte Einträge und Zielkollisionen werden vor der Wiederherstellung geprüft; doppelte oder veränderte Kanten lassen das Journal zur manuellen Prüfung liegen. Die Sidebar zeigt **Move** und **Unmount** nur für direkte, lokal gespeicherte Graph-Kanten; dynamische verschachtelte Remote-Kinder erhalten diese Mutationsaktionen nicht. Der Delete-Pfad löst Remote-Work-, Folder- und Node-Referenzen unter dem Node-Mutations-Lock erneut auf und entfernt nur den lokalen Tree-Eintrag im jeweiligen physischen Parentfolder unter dessen Config-Lock. Dadurch serialisieren Unmount und Move mit verwalteten Node-Mutationen. Der Request setzt Unmount-only und scheitert sicher, falls eine lokale Ressource inzwischen denselben Pfad belegt. Regressionen prüfen Work-, Folder- und Node-Mounts, eine weitere Verbindung desselben Works in einem zweiten Parentfolder, verschachtelte Parentfolder-Config, Idempotenz, Adressmap, Ursprungsinhalte, Move-Absturz-Recovery, doppelte Kanten und Lock-Serialisierung gegen konkurrierende Node-Mutationen. Diese Editor-/Tree-Pfade sind implementiert; ein allgemeines graph-weites API-/Protokoll ist es noch nicht. Recovery serialisiert verwaltete lokale Mutationen; sie belegt weder Schutz vor direkten Dateisystemschreibern noch Cross-Host-Sperren oder Stromausfall-Dauerhaftigkeit.

Die gemeinsame Graph-Semantik lässt sich derzeit ohne Umschreiben der gespeicherten `tree`-Einträge so abbilden:

| Graph-Semantik | Gespeicherte Form heute | Interpretation im Graph-Vertrag |
| --- | --- | --- |
| Work-Verbindung | Direkter `tree`-Eintrag mit `remoteNodeId` + `remoteWorkId`; lokale Felder wie `name`, `title`, `slug`, `visible`, `path` | Ziel ist `(nodeId, workId)` am besitzenden Node. Der lokale Parentfolder steuert Platzierung und Darstellung. |
| Node-Verbindung | `externalNode: true`, `remoteNodeId`, `pageLink` | Ziel ist die Node-ID; `pageLink` ist nur der veränderliche Adresshinweis. Eine Work-ID ist dafür nicht erforderlich. |
| Feed-Provenienz | `remoteFeedNodeId`, `remoteFeedUrl`, `remoteSource`; auf Folder-Ebene `remoteSources` | `remoteNodeId`/`remoteWorkId` bleiben die Ursprungsidentität. Feed-Node und Feed-URL benennen den unmittelbaren Vermittler und Abrufweg. |
| URL-Verbindung | `linkUrl` oder `pageLink` ohne gültiges stabiles Work-/Node-Paar | Normale externe URL-Verbindung; nicht als stabile Node- oder Work-Referenz behandeln. |
| Beziehungstyp | Vorhandene Tree-Flags und Linkfelder | `externalWork: true` mit stabilem Zielpaar ist eine Work-Kante; `externalNode: true` mit Node-ID ist eine Node-Kante; ein Link ohne gültiges stabiles Zielpaar bleibt URL-only. Ein Feed-importierter Work bleibt eine Work-Kante; Feed-Felder liefern Provenienz, keine zweite Kante. |
| Lokale Kante | Physischer Parentfolder plus direkter Eintrag in dessen `tree` | Gehört nur dem lokalen Node. Ein eigenständiges `connectionId` ist derzeit nicht gespeichert; Move/Unmount müssen den direkten Eintrag samt Identitätsfeldern eindeutig auflösen und bei Mehrdeutigkeit abbrechen. |

Das ist eine semantische Lesesicht, kein neues Speicherformat. Ein künftiger Graph-Adapter muss diese Formen erhalten und darf weder `remoteFeedNodeId` mit der Work-Ursprungsidentität verwechseln noch aus einer Adresse Vertrauen oder Berechtigung ableiten.

Die gemeinsame Work-ID-Normalisierung akzeptiert nur getrimmte IDs im bestehenden `poff_…`-Format. Direkter Referenzleser, Mount-Importer, virtuelle Remote-Exporte, Node- und Snapshot-Resolver, Folder-Viewer, Tree-Konsistenzprüfung, Unmount-Recheck, Folder-Export-Eingang sowie Status- und Snapshot-Antwortprüfungen verwenden dieselbe Prüfung. Folder-Viewer validiert entfernte Work- und Mount-Identität vor jedem Abruf. Ungültige gespeicherte IDs werden nicht als stabile Referenzen ausgegeben; ungültige Work-IDs in Remote-Antworten ergeben `unknown`. Interne Recovery-Journale prüfen gespeicherte Identitätsbytes weiterhin exakt. Das vereinheitlicht die externe Identitätsgrenze, ist aber noch keine Graph-weite API.

Für den Graphen gilt als Zielregel:

- Eine Verbindung gehört dem lokalen Parentfolder und ist ein eigener lokaler Tree-Eintrag. Derselbe entfernte Work darf in mehreren Parentfoldern unabhängig präsentiert werden.
- Wenn bekannt, bezeichnet `target = (nodeId, workId)` eindeutig den ursprünglichen Work. Node-Adresse, Domain, Pfad und `pageLink` sind änderbare Erreichbarkeitshinweise und ändern die Identität nicht. Die Adresse muss dem jeweiligen Node zugeordnet sein; `remoteFeedUrl` kann bei einem Relay nur den Vermittler erreichen und reicht nicht zwingend, um den ursprünglichen Node aufzulösen.
- `remoteFeedNodeId` beschreibt bei weitergereichten Feeds den unmittelbaren Vermittler; `remoteNodeId` + `remoteWorkId` bleiben die Herkunft. Relay darf die Ursprungsreferenz nicht in eine neue Identität umschreiben.
- Der Editor kann über **Reconnect** die zuletzt bestätigte Adresse einer Node-ID aktualisieren. PageOff prüft die ID an der neuen öffentlichen HTTPS-Adresse und speichert höchstens eine Adresse pro Node-ID in `.poff-node-addresses.json` am lokalen Node-Root. Vor der ersten Bestätigung dienen die bestehenden URLs als Einstieg.
- Ein nicht erreichbarer Node löscht keine Verbindung. Für gemountete File Works zeigt die bestehende Vorschau das Ergebnis ihres Snapshot-Abrufs; für gemountete Folder Works und Nodes kann ein authentifizierter Editor **Check** auslösen. Diese verfügbaren/unverfügbaren/konfliktbehafteten Ergebnisse sind reine Abrufzeit-Zustände: kein gespeicherter Health-Cache und keine Hintergrundprüfung. Verfügbarkeit gehört nicht zur Identität.
- Mounten legt für Work, Folder Work oder Node nur eine lokale Parentfolder-Verbindung an. Unmount entfernt nur diesen Eintrag, niemals die Ressource am Ursprungs-Node. Transitive Verbindungen werden nicht automatisch importiert.
- Links ohne stabile Node-/Work-Paarung bleiben normale URL-Verbindungen und dürfen nicht fälschlich als dauerhafte Work-Referenzen behandelt werden.

Noch offen sind ein graphweiter Add-/Mount-Vertrag, persistenter oder automatisch aktualisierter Erreichbarkeitsstatus und Bereinigung gemeinsam genutzter Feed-Abos; manuelle Statuschecks sind implementiert. `import-remote` unterstützt Feed-Follow, einzelnen Work-Mount, Node-Mount und Copy als getrennte Modi; diese Editoraktion ersetzt keine eigenständige Graph-API. Der Chat/Prompt kann auf ausdrückliche Nutzeranfrage bis zu drei begrenzte Follow-/Mount-Vorschläge liefern. Der Editor zeigt Ziel und Modus an und fragt vor jedem Import über den authentifizierten Node-API-Aufruf; Vorschläge erteilen weder Vertrauen noch Rechte und führen keine Copy-/Replace-/Delete-Aktion aus. Verschachtelte Feed-Kinder werden nicht als weitere Verbindungen übernommen. Der Editor kann eine bekannte neue Adresse bereits manuell bestätigen.

In der empfangenden Sidebar öffnet ein gemounteter Folder Work bei bestätigter Node-Adresse lokal. Der Empfänger ruft den öffentlichen `export-content`-Endpunkt per stabilem Node-/Work-Paar ab und rendert die exportierten Einträge mit seinem Folder-Worktype und dem Layout des lokalen Parentfolders. Remote Layout-, Template- und HTML-Felder werden dafür nicht übernommen. Folder-Kinder erhalten lokale Identitätslinks; diese tragen zusätzlich die Identität des ursprünglichen Mount-Eintrags, damit der Empfänger dieselbe lokale Kante vor jedem Unterfolder-Abruf prüfen kann. Ohne bestätigte Adresse bleibt der bisherige HTTP(S)-Link-Fallback. Ein Mount übernimmt weiterhin keine dauerhaften Kinder und erteilt keine Rechte; der Viewer liest nur den jeweils angeforderten öffentlichen Export vom besitzenden Node.

Ein gemounteter File Work kann für die lokale Vorschau per `ajax=snapshot&nodeId=…&workId=…` aufgelöst werden. Der besitzende Node vergleicht seine Node-ID und sucht genau einen sichtbaren File Work; unbekannte oder mehrdeutige IDs scheitern. Folder Works sind über diesen HTML-Snapshot-Pfad weiterhin nicht verfügbar. Der öffentliche MCP-Export löst einen Folder über `route=export-content&nodeId=…&workId=…` auf: Node-ID muss stimmen, Work-ID muss genau einen sichtbaren Folder treffen, und eine gleichzeitige Pfadangabe wird abgelehnt. Nach der ersten Auflösung prüft der Node unter dem Mutations-Lock erneut Node-, Folder- und Pfadidentität. Der begrenzte rekursive Metadatenbaum wird unter demselben Lock gelesen; fehlende ausgegebene Work-IDs werden dort ebenfalls initialisiert. So kann eine verwaltete Move-/Save-Operation keine Child-Works während des Export-Snapshots austauschen. Wird der Root-Folder vor Lock-Erwerb verschoben/ersetzt oder die Node-ID rotiert, scheitert die Antwort geschlossen. Operator-Rotation verwendet denselben Node-Mutations-Lock. Direkte Dateisystemschreiber außerhalb dieses Locks und konsistente Reads über Betriebssystem-/Host-Grenzen sind davon nicht erfasst. Die empfangende Sidebar und der lokale Folder-Viewer nutzen diesen Export für bestätigte Mounts. Der Empfänger begrenzt Antwortgröße, Eintragszahl und Rekursion, akzeptiert nur HTTPS-URLs desselben bestätigten Owners und rendert eine kleine Allowlist statt fremdes HTML/Layout. Die bestehende Exportlogik kann beim ersten Export weiterhin fehlende Work-IDs für die Ausgabe initialisieren.

Der Editor bietet zusätzlich **Mount this Work** neben Feed-Follow und Copy. Der Request wählt genau den Root-Folder des Exports oder einen direkten Eintrag aus. Er verlangt ein stabiles Node-/Work-Paar und einen sicheren HTTP(S)-Viewer-Link; verschachtelte Kinder werden nicht als zusätzliche Kanten übernommen. Mehrere direkte Einträge mit demselben ausgewählten Pfad und ein Pfadkonflikt zwischen Export-Root und direktem Eintrag werden als mehrdeutig abgelehnt, statt willkürlich eine Work-Identität zu wählen. Die lokale Node-ID wird unter dem Node-Mutations-Lock unmittelbar vor dem Commit erneut geprüft, damit eine zwischenzeitliche Identitätsänderung keinen Selbst-Mount erzeugt. Wiederholtes Mount derselben Identität im selben Parentfolder ist idempotent; der Vergleich nutzt normalisierte `(nodeId, workId)`-Werte, sodass nichtkanonischer Leerraum keine zweite Kante erzeugt. Die Feed-Antwort liefert dabei eine Identitätsreferenz, keine Authentifizierung oder Berechtigung: nur eine separat bestätigte Node-Adresse darf als bestätigte Adresse gelten. Der Parentfolder speichert die lokale Referenz; der Mount registriert weder einen Feed-Abonnement-Datensatz noch eine Berechtigung am Quell-Node. Feed-Follow speichert eine Momentaufnahme direkter Links; Aktualisierung erfolgt durch erneuten Import. Ein Node lässt sich separat ohne Folder/File-Auswahl als eigene Referenz mounten; gespeichert werden Node-ID und Adresshinweis, nicht Vertrauen oder Berechtigung.

Ein Host speichert nur direkte Verbindungen; indirekte Verbindungen fremder Nodes werden nicht automatisch übernommen. Mounten erstellt eine Verbindung. Unmounten entfernt diese Verbindung, nicht die Ursprungsressource. Bei Nichterreichbarkeit bleibt die Verbindung bestehen; der manuelle Check zeigt den Abrufstatus, speichert ihn aber nicht.

Das Zurücksetzen einer Folder-Work-Konfiguration läuft ebenfalls unter dem Node-Mutations-Lock und prüft die geladene Work-ID erneut. Vor dem Metadaten-Commit wird `.layout` innerhalb desselben Folders in einen privaten Staging-Namen umbenannt; bei fehlgeschlagenem Config-Write wird das Original zurückbenannt. Scheitert nur die anschließende Bereinigung, meldet die UI den verbliebenen Cleanup. Das schützt vor gemeldeten Schreibfehlern und parallelen Moves, ist aber keine stromausfallsichere Multi-Datei-Transaktion.

## Hosting und Redaktion

Der Node-Besitzer aktiviert einen Ordner im Work Editor unter **Host · Connections and moderation**. `work.capabilities.host` in der vorhandenen `poff.config.json` bindet den Modus an Node-ID, Work-ID und Aktivierung. Der private Eingang `hostInbox` liegt außerhalb des öffentlichen `tree` in derselben geschützten Konfiguration. Es gibt keine zusätzliche Aktivierungsdatei.

- **OPEN** veröffentlicht zulässige direkte Verweise sofort.
- **CURATED** hält sie bis zur Freigabe zurück. Einreichende können ihren eigenen offenen Beitrag mit dem einmal angezeigten Beleg zurückziehen.
- **OFF** beendet die Annahme und die bisherige Delegation. Offene Beiträge müssen vorher entschieden werden. Bestehende Verbindungen bleiben erhalten.

Der Node-Besitzer kann selbst moderieren und pro Host einen eigenen Kuratorenschlüssel ausstellen oder widerrufen. Kuratoren dürfen sichten, freigeben, ablehnen und die vom Host aufgenommenen Verbindungen entfernen. Ihre Rechte gelten ausschließlich im zugewiesenen Ordner. Auch verschachtelte Hosts brauchen eigene Freigaben. Layout-Vererbung bleibt davon unabhängig. Der Ursprungs-Node behält seine Works. Die [Rechtematrix](permissions-model.md#optional-host-permissions) beschreibt Laufzeiten, Pfadbindung, Grenzwerte und Migration.

## `index.php` und Host-Modul

Logische Module und ausgelieferte PHP-Dateien sind getrennte Entscheidungen. `index.php` bleibt der einzige ausgelieferte Einstieg. Ein Node funktioniert ohne aktivierten Host und stellt öffentliche Works über stabile IDs bereit. Der Builder bündelt heute Viewer, Editor und die historisch `mcp` genannten JSON-Node-API-Routen gemeinsam. Das Streamable-MCP-Tool-Protokoll läuft separat; es gibt noch keinen optionalen Build-Schalter für seine weitere Adapterassemblierung.

Host-Funktionen werden im Quellcode eigenständig organisiert. Vorläufig bleibt es bei einer ausgelieferten `index.php`; ein zusätzliches `host.php` ist nur sinnvoll, wenn es Auslieferung, Wartung oder Funktionstrennung verbessert. `server.php` ist kein festgelegter Architekturbaustein.

## Netzwerk

Nodes nehmen einander auf, ohne ihre Unabhängigkeit aufzugeben. Jeder Host bestimmt seine Verbindungen, Einreichungen, Rechte und Layouts. `off.page` kann gemeinsamer Einstieg und kuratierter Host sein, hat aber keine Sonderrechte. Netzwerkbereiche können unabhängig erreichbar, zeitweise offline oder neu verbunden sein.

## Stand und offene Punkte

**Bereits vorhanden:** dateibasiertes CMS, Viewer, Editor, Worktypes, Layout-Vererbung, externe Links, Remote-Exporte, lokale Kopien, Node-Anmeldungen, Einreichungs- und Freigabefunktionen, stabile Node- und lokale Work-IDs, additive Remote-Referenzen, eindeutige Work-ID-Auflösung und ein authentifizierter Move-Pfad. Diese Funktionen liegen noch teilweise in gemischten Schichten.

**Beschlossen, aber noch nicht vollständig implementiert:** transportfreie Node-API-Services, MCP als optionaler Adapter, einheitliche Graph-Verbindungen, ein dokumentierter und getesteter Klon-Betriebsablauf. Ein Offline-Rotationswerkzeug für Node-IDs besteht; der Dienststart eines geklonten Nodes wird dadurch nicht automatisch blockiert.

**Noch offen:** Migration echter Work-ID-Kollisionen, ob ein Node-Fork zusätzlich alle Work-IDs erneuert, wie ein Rotationsschritt in Klonabläufen verpflichtend wird, endgültiger PHP-Dateisplit und Schnittstelle für dynamische Netzwerknavigation. Domainwechsel ändern die Identität nicht; Node-ID-Rotation ist dagegen ein expliziter Identitätswechsel.

## Architekturprinzip

PageOff soll als einzelner Node einfach und unabhängig bleiben und durch freiwillige Verbindungen zu einem dezentralen, redaktionell gestaltbaren Netzwerk wachsen. Erweiterbarkeit entsteht durch gemeinsame Ressourcenidentitäten, lokale Parentfolder-Beziehungen und ein optionales Host-Modul – nicht durch eine zentrale Plattform.


## Umgesetzte Source-Vereinfachung

Converter bleibt die öffentliche Fassade; zehn explizite Module trennen Discovery/Identität/Definition, Owner-Ausführung, Operator-Vertrauen, Remote-Transport, Persistenz und Engines. Gewöhnliche Work-Metadaten sind kanonisch, Legacy-ID-Maps bleiben Kompatibilitätsprojektionen. Stabile Paare bestimmen Auswahl, Templates, Vorschau, Ausführung und Ergebnisprovenienz; explizit ungültige Identitäten fallen nicht auf Namen zurück. Gemeinsame begrenzte Operationen ersetzen die parallelen Text-/Bildtransformationen, während alte direkte Endpunkte bewachte Adapter bleiben. Neue Vorlageninstallationen erzeugen normale unveröffentlichte Owner-Works ohne feste Provideradresse oder PHP-Installation. Der gemeinsame JSON-Dispatcher bleibt unabhängig vom optionalen MCP-Transport. Inventar, konkrete Migration, Nachweise und bewusst blockierter physischer Legacy-Abbau stehen in architecture-simplification.md; Source-Abnahme ist keine Deployment-/Isolationsfreigabe.


Für gemountete Folder Works und Nodes gibt es im Sidebar-Editmodus eine explizite, editor-authentifizierte Aktion **Check**. Sie fragt ausschließlich auf Nutzeraktion den in der lokalen Addressmap gespeicherten HTTPS-Endpunkt ab. Work-Referenzen vergleichen `nodeId` und `workId` über `ajax=resolve`; Node-Referenzen vergleichen `nodeId` über `ajax=node-identity`. Der Request folgt keinen Redirects und ist zeit- und größenbegrenzt. Der Status wird nur im UI angezeigt, nicht gespeichert oder automatisch aktualisiert. Fehler lassen lokale Kante und Adresse unverändert. Eine Identitätsübereinstimmung ist keine kryptografische Vertrauensbestätigung.

Remote Copy erstellt Dateien in einem privaten temporären Ordner und veröffentlicht den vollständigen Folder erst nach erfolgreichem Import. Asset- und Player-Layout-Writes prüfen die exakte Bytezahl; ein Short-Write bricht ab, entfernt den Stage-Ordner bestmöglich und veröffentlicht keinen Ziel-Folder. Unter dem Node-Mutations-Lock wird ein zwischenzeitlich belegter Zielname neu aufgelöst; Foldername und Slug in `poff.config.json` werden vor der Veröffentlichung gemeinsam angepasst. Das schützt vor gemeldeten Teilschreibvorgängen, nicht vor abruptem Prozess-/Stromausfall.

Node-ID- und Move-Metadaten werden erst nach einem vollständigen temporären Write atomar umbenannt. Erkannte Short-Writes veröffentlichen weder eine Node-ID noch unvollständiges Move-JSON; beim Move greift die bestehende Pfad-Rollback-Logik. Eine Multi-Datei-Operation ist dadurch weiterhin nicht stromausfallsicher.

Uploads vergleichen vor der atomaren Ersetzung die Größe der temporären Quelle mit der privat gestagten Datei. Ein Short-Copy veröffentlicht keine unvollständige Datei und lässt die bisherige Work-Datei bestehen.

Ein geklonter Node darf nicht mit kopierter Node-ID als unabhängiger Peer online gehen. Der Operator rotiert die Identität des Klons vor dem ersten Netzwerkkontakt über `php scripts/runtime/rotate-node-identity.php <clone-node-root>`. Das Werkzeug ändert die Node-ID, behält aber Work-IDs. Alte Referenzen bleiben beim Original; der Klon benötigt seine neue Node-ID und eine separat bestätigte Adresse. Es gibt keine automatische Clone-Erkennung oder globale Kollisionssuche.
