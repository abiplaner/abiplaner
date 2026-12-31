---
titel: Datensicherung
gruppe: Weitere Aufgaben
reihenfolge: 650
routen: backups
stichworte: backup, sicherung, wiederherstellen, restore, datensicherung
---

Die Seite (nur für Schuladmins) sichert **die gesamte Datenbank** — alles, was
in der Anwendung gespeichert ist, auch die Benutzerkonten.

Abiplaner sichert außerdem selbst: einmal täglich und vor jedem
Programm-Update. Oben steht der **Speicherort** der Sicherungen; in der
Desktop-App öffnet ein Knopf den Ordner im Explorer bzw. Finder. Kopieren Sie
die Sicherungen regelmäßig auf ein anderes Laufwerk — eine Sicherung auf
demselben Rechner hilft nicht, wenn der Rechner ausfällt. Für den Schulserver
beschreibt das Kapitel **Schulserver betreiben**, wie das automatisch geht.

## Erstellen

Ein Knopf, dazu ein freiwilliges Feld **Beschreibung** (höchstens 100 Zeichen).
Sie wird in den Dateinamen übernommen — nutzen Sie sie, etwa „vor
Schuljahreswechsel" oder „vor Neuimport Stundenplan".

Jede Sicherung besteht aus der komprimierten Datenbank und einer Beschreibungs-
datei mit Programmversion, Tabellenzahl und Prüfsumme. Die Liste zeigt
Beschreibung, Dateiname, Größe, Version, Status und den Stand der Daten.

## Wiederherstellen

> **Das Wiederherstellen überschreibt die gesamte Datenbank Ihrer Schule.** Alles,
> was seit der Sicherung entstanden ist, ist danach fort. Den Stand unmittelbar
> davor sichert Abiplaner von selbst („Vor einer Wiederherstellung“).

1. Oben auf der Seite **Sicherung wiederherstellen …** anklicken.
2. Eine Sicherung aus der Liste wählen. Sie zeigt alles, was im
   Sicherungsordner liegt, mit Beschreibung, Datum, Größe und Programmversion.
3. **Jetzt wiederherstellen** anklicken und die Rückmeldung abwarten.

Liegt die Sicherung woanders, etwa auf einem USB-Stick: im selben Fenster unter
**Andere Datei** auswählen und **Datei prüfen** anklicken. Abiplaner legt sie in
den Sicherungsordner und wählt sie aus; ersetzt ist damit noch nichts. Ist die
Datei zu groß zum Hochladen, kopieren Sie sie direkt in den Sicherungsordner.

Eine Sicherung aus einer älteren Programmversion passt Abiplaner automatisch an.
Stammt sie aus einer neueren, aktualisieren Sie zuerst das Programm.

Auf dem Schulserver gelten danach die Benutzerkonten aus der Sicherung. Alle
müssen sich neu anmelden; Sie selbst bleiben angemeldet, wenn Ihr Konto dort
schon als Schuladmin bestand.

## Von der Desktop-App auf den Schulserver umziehen

Erstellen Sie in der Desktop-App eine Sicherung und stellen Sie sie auf dem
Schulserver über **Andere Datei** wieder her. Danach gilt dort das Konto aus der
Desktop-App. Es braucht erst ein Passwort; das setzt die Systembetreuung am
Server, siehe *Schulserver betreiben* unter „Passwort vergessen“.

## Wann sich eine Sicherung lohnt

Vor jedem Schritt, der viel auf einmal verändert:

- vor dem **Schuljahreswechsel** (der Assistent legt in Schritt 2 selbst eine an),
- vor einem großen **Import**, der bestehende Daten ersetzt,
- vor dem Löschen eines Prüfungszeitraums,
- vor einer **LK-Zuteilung**, die Kurse neu anlegt.

## Abiplaner zurücksetzen

Ganz unten auf der Seite: löscht **alle Daten** — Schule, Benutzerkonten,
Schüler, Lehrkräfte, Planungen — und startet neu mit der Einrichtung. Zur
Bestätigung tippen Sie das Wort ZURÜCKSETZEN ein und geben auf dem Schulserver Ihr Passwort an.

Vorher legt Abiplaner automatisch eine Sicherung „vor-zuruecksetzen“ an. Sie
bleibt im Sicherungsordner; nach der neuen Einrichtung können Sie sie hier
wiederherstellen, falls das Zurücksetzen ein Versehen war.

## In der Archivansicht

Dort sind alle Aktionen abgeschaltet.
