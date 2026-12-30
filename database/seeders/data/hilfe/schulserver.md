---
titel: Schulserver betreiben
gruppe: Weitere Aufgaben
reihenfolge: 655
routen: admin.version
stichworte: schulserver, server, dienst, windows, docker, https, zertifikat, stammzertifikat, update, umzug, passwort vergessen, einrichtungscode
---

Dieses Kapitel ist für die Systembetreuung. In der Desktop-App brauchen Sie
nichts davon.

Die vollständige Anleitung mit allen Befehlen steht auf
**abiplaner-bayern.de/schulserver**: Installation, Verschlüsselung,
Gruppenrichtlinie, Umzug und die Angaben für die IT des Sachaufwandsträgers.

## Läuft der Server?

- **Windows:** Startmenü → Abiplaner-Server → **Status und Einrichtungscode**.
  Dort stehen Zustand, Adresse, Datenordner und der letzte Fehler. Starten und
  anhalten können Sie ihn in der Windows-Diensteverwaltung unter
  „Abiplaner-Server“.
- **Docker:** `docker compose ps` und `docker compose logs abiplaner` im Ordner
  mit der `compose.yaml`.

Der Server startet mit dem Rechner, auch ohne Anmeldung. Der Rechner darf nicht
in den Ruhezustand gehen: Sonst kann niemand arbeiten, und die nächtliche
Sicherung fällt aus.

## Andere Rechner erreichen den Server nicht

Klappt die Adresse nur auf dem Server selbst, stuft Windows dort das Netz
vermutlich als „öffentlich“ ein und sperrt es. Stellen Sie es auf dem Server um:
Windows-Einstellungen → Netzwerk und Internet → Eigenschaften der Verbindung →
**Privates Netzwerk**. „Status und Einrichtungscode“ weist darauf hin.

## Der Browser warnt vor dem Zertifikat

Dann fehlt auf diesem Rechner das Stammzertifikat `abiplaner-ca.crt`, oder in
der Adresszeile steht ein anderer Name als bei der Installation. Die Datei liegt
unter Windows in `C:\Program Files\Abiplaner-Server`. Verteilen Sie sie am
besten per Gruppenrichtlinie an alle Rechner.

## Neue Version einspielen

Der Server fragt einmal am Tag bei abiplaner-bayern.de nach, ob es eine neue
Version gibt. Dann sieht der Schuladmin auf der Startseite einen Hinweis mit den
Neuerungen. Er lässt sich für diese Version ausblenden. Unter **Verwaltung →
Version** stehen die installierte Version und die letzte Prüfung; dort können Sie
auch sofort prüfen oder die tägliche Nachfrage ausschalten. Daten der Schule
überträgt der Server dabei nicht.

Installiert wird nie von selbst:

- **Windows:** das neue Installationsprogramm ausführen. Einstellungen und Daten
  bleiben erhalten.
- **Docker:** `docker compose pull`, dann `docker compose up -d`.

Vor jeder Änderung an der Datenbank legt der Server eine Sicherung an.

## Sicherungen auf ein anderes Laufwerk

Die nächtliche Sicherung liegt auf demselben Rechner. Lassen Sie sie täglich auf
ein anderes Laufwerk kopieren; den fertigen Befehl für die Windows-
Aufgabenplanung finden Sie in der Anleitung auf der Website. Den Speicherort
zeigt die Seite **Datensicherung**.

## Passwort vergessen

Jeder Schuladmin kann anderen Konten ein neues Passwort geben. Kommt kein
Schuladmin mehr hinein:

- **Windows:** Startmenü → Abiplaner-Server → **Passwort neu setzen**.
- **Docker:**
  `docker compose exec abiplaner php artisan abiplaner:passwort name@schule.de`
