<?php

namespace App\Services;

use App\Models\Course;
use App\Models\StudentExam;
use App\Models\WrittenExamAssignment;
use Illuminate\Support\Collection;

/**
 * Welche Kurse eines schriftlichen Termins haben noch keinen Raum?
 *
 * Eine Zuordnung gilt für den ganzen Kurs, wenn sie keine Schülerliste führt.
 * Mit Schülerliste (geteilter Kurs, Nachteilsausgleich) deckt sie nur diese
 * Schüler ab — ein Kurs ist dann erst versorgt, wenn alle irgendwo sitzen. Der
 * Hörverstehen-Raum zählt nicht: Er wird nur für den 30-Minuten-Teil belegt.
 *
 * @phpstan-type OffenerKurs array{kurs: Course, art: string, fehlend: int}
 */
class SchriftlicheRaumStatusService
{
    /**
     * @param  Collection<int, Course>  $kurse  die an diesem Termin schreibenden Kurse
     * @param  Collection<int, WrittenExamAssignment>  $zuordnungen  des Termins
     * @param  array<int, list<int>>  $pruefling  Kurs-ID => Schüler-IDs mit schriftlicher Prüfung
     * @return Collection<int, OffenerKurs>
     */
    public function offeneKurse(Collection $kurse, Collection $zuordnungen, array $pruefling): Collection
    {
        $offen = [];

        foreach ($kurse as $kurs) {
            $schueler = $pruefling[$kurs->id] ?? [];

            if ($schueler === []) {
                continue;
            }

            $desKurses = $zuordnungen->where('course_id', $kurs->id)->filter(fn ($z) => $z->room_id !== null);
            $regulaer = $desKurses->filter(fn ($z) => !$z->is_hoerverstaendnis);

            if ($regulaer->contains(fn ($z) => empty($z->student_ids))) {
                continue;
            }

            $versorgt = $regulaer->flatMap(fn ($z) => array_map('intval', $z->student_ids ?? []))->unique()->all();
            $fehlend = count(array_diff($schueler, $versorgt));

            if ($fehlend === 0) {
                continue;
            }

            $offen[] = [
                'kurs' => $kurs,
                'art' => match (true) {
                    $regulaer->isNotEmpty() => 'teilweise',
                    $desKurses->isNotEmpty() => 'nur_hv',
                    default => 'ohne',
                },
                'fehlend' => $fehlend,
            ];
        }

        return collect($offen);
    }

    /**
     * Prüflinge je Kurs mit schriftlicher Prüfung.
     *
     * @return array<int, list<int>>
     */
    public function prueflingeJeKurs(): array
    {
        return StudentExam::where('exam_type', 'written')
            ->whereNotNull('course_id')
            ->whereNotNull('student_id')
            ->get(['course_id', 'student_id'])
            ->groupBy('course_id')
            ->map(fn ($zeilen) => array_values($zeilen->pluck('student_id')->map(fn ($id) => (int) $id)->unique()->all()))
            ->all();
    }

    /**
     * „1 Kurs ohne Raum“, „3 Kurse ohne Raum“.
     */
    public static function text(int $anzahl): string
    {
        return $anzahl === 1 ? '1 Kurs ohne Raum' : $anzahl . ' Kurse ohne Raum';
    }

    /** @param OffenerKurs $eintrag */
    public static function hinweis(array $eintrag): string
    {
        return match ($eintrag['art']) {
            'teilweise' => $eintrag['fehlend'] === 1 ? '1 Schüler ohne Raum' : $eintrag['fehlend'] . ' Schüler ohne Raum',
            'nur_hv' => 'nur Hörverstehen-Raum',
            default => 'kein Raum',
        };
    }
}
