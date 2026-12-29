---
titel: Stundenplan
gruppe: Stammdaten
reihenfolge: 150
routen: timetable
stichworte: stundenplan, untis, import, klausurenplan, unterricht, freie tage
---

Der Stundenplan hat in der Anwendung **einen** entscheidenden Zweck: Die
Kolloquiumsplanung liest daraus, an welchen Wochentagen eine Lehrkraft ohnehin
nicht an der Schule ist, und schont diese Tage. Daneben dient er als Nachschlage-
werk für Klassen- und Lehrerpläne.

## Import

Sie brauchen **eine** Datei: den **Stundenplan aus Untis** (Datei → Export →
Text, Tabelle *Unterricht*, Felder Klasse, Lehrer, Fach/Kurs, Raum, Tag, Stunde),
höchstens 10 MB. Lesen Sie vorher die **Lehrkräfte aus ASV** ein — der
Stundenplan enthält nur ihre Kürzel, keine Namen.

Dazu wählen Sie das **Schuljahr** und können auf **„Nur Oberstufe importieren
(Q12/Q13)"** einschränken.

Unter **„Lehrkräfte gleichzeitig aktualisieren (nur bei Änderungen)"** können Sie
die Datei *Lehrkräfte aus ASV* noch einmal mitgeben. Es ist dieselbe Datei wie
beim Import der Lehrkräfte. Nötig ist das nur, wenn sich seit dem letzten Einlesen
Namen, Amtsbezeichnungen, Fächer oder Stunden geändert haben. Aktualisiert werden
nur Lehrkräfte, die im Stundenplan vorkommen.

Der Ablauf ist zweistufig: hochladen, **Vorschau** prüfen, dann **Importieren**.
Kürzel, die noch nicht unter Ihren Lehrkräften stehen, zeigt die Vorschau als
**„Unbekannte Lehrkräfte im Stundenplan"**; dort tragen Sie den Namen ein oder
schließen das Kürzel aus. Vor dem Import können Sie die Einträge des Schuljahres vorher löschen lassen. Wird
die Sitzung unterbrochen, laden Sie die Datei neu hoch. In der Archivansicht ist
der Import gesperrt.

Der Dateiaufbau steht im Kapitel *Geführte Importe*, samt Vorlage.

## Ansichten

- **Stundenplan ansehen** — gefiltert nach Schuljahr und entweder Klasse oder
  Lehrerkürzel.
- **Klassenplan** und **Lehrerplan** als eigene Seiten.
- **Klausurenplan** — die Übersicht der Schulaufgaben; `/timetable` führt
  direkt dorthin.
  **In 13/2** schreiben nur noch Deutsch, Mathematik und die Leistungsfächer
  eine Klausur, alle anderen Kurse eine Kurzarbeit (KA); in Mathematik wird
  zusätzlich die Kurzarbeit geplant. Eine gemischte Schiene teilt die Anwendung
  beim Eintragen auf, beide Teile lassen sich danach einzeln verschieben.
- **Lehrerverfügbarkeit** — siehe eigenes Kapitel.

## Wo die freien Tage wirken

Nur in der automatischen Kolloquiumsplanung, und dort nur als **weiche
Präferenz** über die Option „Stundenplanfreie Tage möglichst meiden".

**Zwei Dinge dazu, die man wissen muss:** Ohne Stundenplanimport bleibt die
Option wirkungslos. Und eine Lehrkraft ohne jeden Stundenplaneintrag taucht in
dieser Auswertung gar nicht auf — „keine Daten" heißt nicht „die ganze Woche
frei".

Wer verlässlich freihalten will, trägt eine **Abwesenheit** bei der Lehrkraft
ein. Das ist ein hartes Kriterium.
