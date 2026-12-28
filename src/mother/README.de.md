# PageOff mit einer Datei starten

**Du brauchst PHP und die fertige `index.php`.** Lege die Datei in einen leeren Ordner. Wenn du diesen Ordner über einen PHP-Server öffnest, zeigt PageOff die Dateien und Unterordner an, die du dort ablegst. Diese eigene PageOff-Installation heisst **Node**.

[**index.php herunterladen**](https://eggman4.uber.space/pages/mother-test/actual/.layout/pageoff-starter.bin) · [Quellcode auf GitHub](https://github.com/eggermann/poff.index_php/tree/dev)

Für den Download brauchst du den Zugang zum Testserver. Für den lokalen Start brauchst du weder diesen Zugang noch Git, npm oder eine Datenbank. Die Vorschau wurde mit PHP 8.4 getestet.

## Auf dem Mac mit MAMP starten

1. Starte die Server in MAMP. Lege unter `/Applications/MAMP/htdocs/` einen **neuen** Ordner namens `mein-pageoff` an.
2. Speichere den Download darin als `index.php`. Prüfe den Dateinamen, falls dein Browser die Endung `.bin` übernommen hat.
3. Öffne [localhost:8888/mein-pageoff/](http://localhost:8888/mein-pageoff/) im Browser. Das Beispiel setzt den MAMP-Standardordner und Port 8888 voraus. Falls du andere Einstellungen verwendest, passe den Pfad und den Port an.
4. Lege im Finder neben `index.php` eine Datei namens `Hallo.txt` an. Lade die Seite neu und öffne **Hallo.txt**. Jetzt siehst du deinen ersten eigenen Inhalt.

So sieht dein Ordner aus. Die Konfigurationsdateien, die PageOff selbst anlegt, sind hier ausgeblendet.

```text
mein-pageoff/
├── index.php       ← startet PageOff
└── Hallo.txt       ← dein Inhalt
```

**Alternative ohne MAMP** · Öffne ein Terminal im Ordner mit der heruntergeladenen Datei. Wenn PHP installiert ist, starte dort den lokalen Server.

```sh
php -S 127.0.0.1:8080
```

Öffne [127.0.0.1:8080](http://127.0.0.1:8080/). Mit **Ctrl+C** beendest du den Server. Ein Doppelklick auf `index.php` im Finder führt PHP nicht aus.

## Markdown schreiben und lesen

Lege eine Datei `Hallo.md` neben `index.php` an. Schreibe `# Hallo` in die erste Zeile und darunter nach einer Leerzeile `Das ist **mein** Text.` Öffne die Datei in PageOff. Die Überschrift und der Fettdruck erscheinen im Layout des Ordners.

**Ohne Editorpasswort** kannst du über **Ausprobieren** eine Kopie im Browser bearbeiten. Daneben siehst du die Vorschau. **Lesen** zeigt wieder das Original. Dein Entwurf bleibt beim Umschalten erhalten, geht aber beim Verlassen der Seite verloren. Sichere ihn vorher mit **Kopie herunterladen**. In dieser Vorschau sind Links und Bilder inaktiv. Die Darstellung kann bei komplexem Markdown abweichen.

**Um das Original zu ändern**, melde dich unter **Editor tools → Enable edit mode** an. Öffne die Datei und wähle unter **Convert file → Converter node** die Option **Local converters**. Wähle **Convert Text Editor**. Für **Live preview** sendet der Editor den Entwurf zur Darstellung an deinen Node.

Prüfe vor dem Speichern, dass **Convert all** ausgeschaltet ist. Wähle unter **Output and visibility** das Format **same as source** und den Modus **replace-source-file**. Mit **Convert** ersetzt du das Original.

## Was bedeutet „Mother“?

[Mother](https://eggman4.uber.space/pages/mother-test/actual/?view=1&path=) ist der Name der PageOff-Beispielseite, von der du die Datei herunterlädst. **Mother läuft selbst mit einer `index.php`.** Deine Kopie läuft in deinem Ordner. Du kannst sie auch dann öffnen, wenn Mother offline ist.

| Was du siehst | Was es bedeutet |
| --- | --- |
| `index.php` | Das ausführbare PageOff-Programm. Dieselbe Datei kann in verschiedenen Ordnern jeweils andere Inhalte anzeigen. |
| **0 entries** | Dein Ordner enthält noch keine eigenen Inhalte. Die Programmdatei und der Link zu Mother zählen hier nicht mit. |
| **PageOff · Parent Node** | Die Infobox über **Explore work** zeigt die Herkunft der Kopie. **Mother ↗** öffnet die Beispielseite in einem neuen Tab. |
| **Node-ID** in der Box | Die öffentliche Kennung von Mother. Deine Installation erzeugt bei Bedarf ihre eigene Kennung. |

Der Starter legt in einem frischen Stammordner einmalig einen Link vom Typ `parentlink` an. Ein Ordner mit bestehender PageOff-Konfiguration oder Node-ID bekommt diesen Eintrag nicht nachträglich. In einem leeren Ordner ist die Infobox aufgeklappt. Sobald du eigene Inhalte hast, kannst du sie über den Titel öffnen.

**Was wird übertragen?** Der Start löst keine Anfrage an Mother aus. Die Verknüpfung gibt Mother keinen Zugriff auf deine Dateien und übernimmt keine Passwörter oder Rechte. Es gibt keine automatische Synchronisation. Wenn du den Link als angemeldeter Bearbeiter mit **Unmount** entfernst, bleibt deine Installation samt Inhalten erhalten. Der Link bleibt auch nach dem Neustart entfernt.

## Woher kommen die drei Layouts?

Die Zeitung, die Dateiliste und das Spiel sind Beispiele auf Mother. Die heruntergeladene `index.php` startet mit dem Standardlayout. Du kannst die Beispiele später aus [src/mother auf GitHub](https://github.com/eggermann/poff.index_php/tree/dev/src/mother) übernehmen.

| Ansicht | Ordner im Quellcode |
| --- | --- |
| Zeitung | `src/mother/.layout/` |
| Dateiliste | `src/mother/file-system/.layout/` |
| Bubble World | `src/mother/bubble-world/.layout/` |

Kopiere zum Ausprobieren den **ganzen** Ordner `file-system` neben deine `index.php`. Öffne danach in PageOff **file-system**. Der Unterordner **Archive** erbt die Dateiliste. Ein eigener `.layout`-Ordner im Unterordner hat Vorrang. Mit **⌘ + Umschalt + .** blendest du versteckte Ordner im Finder ein.

Diese Vererbung passiert innerhalb deiner Installation. Der Link zu Mother lädt keine Layouts nach. Prüfe mitgelieferte Skripte vor dem Übernehmen.

In **Bubble World** startest du mit **Dive in**. Zwei Personen steuern die Taucher an einer Tastatur mit **W A S D** und den **Pfeiltasten**. Die **Leertaste** pausiert das Spiel, **F** schaltet den Vollbildmodus um. Alle Links bleiben auch als Liste zugänglich.

## Was legt PageOff selbst an?

- `poff.config.json` enthält unter anderem Titel, Sichtbarkeit und Einträge eines Ordners.
- `.works/` enthält bei Bedarf Metadaten einzelner Dateien.
- `poff.node.json` speichert die eigene Node-ID, sobald eine Funktion sie benötigt.

PHP braucht Schreibrechte für die lokale Konfiguration. Sichere beim Umzug deinen ganzen Ordner inklusive versteckter Dateien. Wenn du eine unabhängige zweite Installation möchtest, starte mit der heruntergeladenen `index.php` in einem neuen Ordner.

## Bearbeiten und veröffentlichen

`?edit=true` öffnet die Bearbeitungsansicht. Änderungen erfordern eine Anmeldung auf deiner eigenen Node und die Erlaubnis zum Bearbeiten. Der Testserver-Zugang gilt nur für die Beispielseite und den Download.

Nutze den Schnellstart für lokale Tests. Vor einer öffentlichen Installation musst du einen eigenen Editor-Zugang einrichten und den Zugriff auf private Dateien im Webserver sperren. Prüfe die Regeln auf deinem Server. Hinweise dazu findest du im [Sicherheitsmodell](https://github.com/eggermann/poff.index_php/blob/dev/src/docs/pageoff-node-konzept/security-architecture.md) und im [Berechtigungsmodell](https://github.com/eggermann/poff.index_php/blob/dev/src/docs/pageoff-node-konzept/permissions-model.md).

## Wenn du am Programm arbeiten möchtest

Der [Quellcode](https://github.com/eggermann/poff.index_php/tree/dev) liegt in `src/`. Aus PHP, JavaScript, CSS und Handlebars-Vorlagen erstellt der Build die fertige Datei. Änderungen am Programm gehören in die Quelldateien. Für eigene Texte, Bilder und Ordner genügt der Download.

- **Build** · `npm run build:production` erzeugt die Ausgabe in `dist/`. Der lokale Befehl `npm run build` kann zusätzlich konfigurierte MAMP-Ziele aktualisieren.
- **Herkunft** · Beim Erstellen des Starters werden `POFF_PARENT_NODE_URL` und `POFF_PARENT_NODE_ID` gemeinsam gesetzt. Ohne beide Angaben entsteht eine Version ohne vorbelegten Parent-Link. Verteile eine frisch gebaute Kopie als Download.
- **Tests** · `npm run test:mcp` prüft die MCP-Funktionen. Die Tests in `tests/build.parent-node.test.js` und `tests/mother-layout.test.js` prüfen den Parent-Link und die Layouts.
- **Schnittstellen** · Die [technische README auf Englisch](https://github.com/eggermann/poff.index_php/blob/dev/README.md) beschreibt Editor, Prompt-Vorlagen, MCP-Aufrufe und Deployment.
