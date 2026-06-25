# Retention Guard

Retention Guard is a small Nextcloud app for retention setups that use system tags.

It removes the `last_used` system tag from files and folders that are protected by the `protected` system tag. If a protected item is a folder, all files and folders below it are treated as protected as well.

## Purpose

Nextcloud retention workflows can use system tags such as `last_used` and `protected` to decide whether content should be deleted. In some retention setups, content below protected folders must never keep the `last_used` tag, because that tag can make the content eligible for deletion.

Retention Guard provides an OCC command that scans protected content and removes `last_used` where necessary.

## Requirements

- Nextcloud 32
- The `systemtags` app enabled
- A system tag named `protected`
- A system tag named `last_used`

## Command

Run a dry run first:

```bash
php occ protected-retention:cleanup --dry-run -v
```

Remove `last_used` from all protected content:

```bash
php occ protected-retention:cleanup -v
```

Restrict the scan to a path:

```bash
php occ protected-retention:cleanup --path="/Kunden/Archiv" -v
```

Limit the number of removals in one run:

```bash
php occ protected-retention:cleanup --limit=100 -v
```

Options:

- `--dry-run`: Only reports what would be changed.
- `--path`: Restricts cleanup to a Nextcloud path.
- `--limit`: Stops after the given number of removed `last_used` tags.
- `-v`: Shows the per-file output and summary.

## Logging

Retention Guard writes its own log file:

```text
data/retention_guard.log
```

The log file is stored inside the configured Nextcloud data directory. Entries are JSON lines and are written only for real changes or errors. Dry runs do not write log entries.

## Operational Notes

- Always run with `--dry-run` before a real cleanup.
- Use `--limit` for controlled first production runs.
- The command exits with a failure status if errors occur.
- The app does not provide a web UI.

---

# Retention Guard (Deutsch)

Retention Guard ist eine kleine Nextcloud-App fuer Retention-Setups, die System-Tags verwenden.

Die App entfernt den System-Tag `last_used` von Dateien und Ordnern, die durch den System-Tag `protected` geschuetzt sind. Wenn ein geschuetztes Element ein Ordner ist, werden alle darunterliegenden Dateien und Ordner ebenfalls als geschuetzt behandelt.

## Zweck

Nextcloud-Retention-Workflows koennen System-Tags wie `last_used` und `protected` verwenden, um zu entscheiden, ob Inhalte geloescht werden sollen. In manchen Retention-Setups darf Inhalt unter geschuetzten Ordnern den Tag `last_used` nicht behalten, weil dieser Tag den Inhalt fuer eine Loeschung qualifizieren kann.

Retention Guard stellt dafuer einen OCC-Befehl bereit, der geschuetzte Inhalte durchsucht und `last_used` bei Bedarf entfernt.

## Voraussetzungen

- Nextcloud 32
- Die App `systemtags` ist aktiviert
- Ein System-Tag mit dem Namen `protected`
- Ein System-Tag mit dem Namen `last_used`

## Befehl

Zuerst einen Probelauf ausfuehren:

```bash
php occ protected-retention:cleanup --dry-run -v
```

`last_used` von allen geschuetzten Inhalten entfernen:

```bash
php occ protected-retention:cleanup -v
```

Scan auf einen Pfad einschraenken:

```bash
php occ protected-retention:cleanup --path="/Kunden/Archiv" -v
```

Anzahl der Entfernungen pro Lauf begrenzen:

```bash
php occ protected-retention:cleanup --limit=100 -v
```

Optionen:

- `--dry-run`: Zeigt nur, was geaendert wuerde.
- `--path`: Beschraenkt die Bereinigung auf einen Nextcloud-Pfad.
- `--limit`: Stoppt nach der angegebenen Anzahl entfernter `last_used`-Tags.
- `-v`: Zeigt Ausgabe pro Datei und eine Zusammenfassung.

## Logging

Retention Guard schreibt in eine eigene Logdatei:

```text
data/retention_guard.log
```

Die Logdatei liegt im konfigurierten Nextcloud-Datenverzeichnis. Eintraege sind JSON-Zeilen und werden nur bei echten Aenderungen oder Fehlern geschrieben. Dry-Runs schreiben keine Logeintraege.

## Betriebshinweise

- Vor einer echten Bereinigung immer zuerst `--dry-run` verwenden.
- Fuer erste produktive Laeufe `--limit` nutzen.
- Der Befehl endet mit einem Fehlerstatus, wenn Fehler auftreten.
- Die App hat keine Weboberflaeche.
