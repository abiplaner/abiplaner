<?php

namespace App\Support;

/**
 * Aufteilung einer Woche im Klausurenplan, gemeinsam für Seite und PDF.
 */
final class KlausurplanWoche
{
    /**
     * Mehrtägige Schultermine (z. B. Musikprobentage), in deren Zeitraum
     * Prüfungen liegen. Sie laufen als Kopfzeile über die Tage, die Prüfungen
     * stehen darunter in ihrer Tagesspalte – wie bei einem mehrtägigen
     * Prüfungsblock. Beginnt am selben Tag ein solcher Block, hat er Vorrang.
     *
     * @param array<int, array<string, mixed>> $tage Montag bis Freitag
     * @return array<int, int> Index des ersten Tages => Anzahl der Tage
     */
    public static function terminKopfzeilen(array $tage): array
    {
        $kopfzeilen = [];

        for ($i = 0; $i < count($tage); $i++) {
            $block = 1;
            foreach ($tage[$i]['exams'] as $pruefung) {
                if ($pruefung->isMultiDay() && $pruefung->exam_date->isSameDay($tage[$i]['date'])) {
                    $block = max($block, self::spanne($tage, $i, 'exams', $pruefung->id));
                }
            }
            if ($block > 1) {
                $i += $block - 1;
                continue;
            }

            $termin = 1;
            foreach ($tage[$i]['school_events'] as $schultermin) {
                if ($schultermin->end_date && !$schultermin->start_date->isSameDay($schultermin->end_date)) {
                    $termin = max($termin, self::spanne($tage, $i, 'school_events', $schultermin->id));
                }
            }
            if ($termin > 1) {
                foreach (array_slice($tage, $i, $termin) as $tag) {
                    if ($tag['exams']->isNotEmpty()) {
                        $kopfzeilen[$i] = $termin;
                        break;
                    }
                }
                $i += $termin - 1;
            }
        }

        return $kopfzeilen;
    }

    /** @param array<int, array<string, mixed>> $tage */
    private static function spanne(array $tage, int $ab, string $art, int $id): int
    {
        $bis = $ab;
        while (isset($tage[$bis + 1]) && $tage[$bis + 1][$art]->contains('id', $id)) {
            $bis++;
        }

        return $bis - $ab + 1;
    }
}
