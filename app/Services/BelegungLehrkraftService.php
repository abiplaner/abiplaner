<?php

namespace App\Services;

use App\Models\ExamAssignment;
use App\Models\StudentExam;
use App\Models\Teacher;

/**
 * Prüft oder sitzt eine Lehrkraft zu einer Zeit schon in einem anderen Kolloquium?
 *
 * Vergleicht Datum und Uhrzeit statt des Zeitslots: Vorgezogene Prüfungen
 * externer Bewerber (§ 61 Abs. 4 BayGSO) haben keinen Zeitslot, sondern
 * free_date und free_time_*.
 */
class BelegungLehrkraftService
{
    /**
     * Warum kann diese Lehrkraft in dieser Prüfung nicht Beisitzer sein?
     * null, wenn nichts entgegensteht.
     */
    public function hindernisAlsBeisitzer(StudentExam $pruefung, Teacher $lehrkraft): ?string
    {
        if ($pruefung->examiner_id === $lehrkraft->id) {
            return "{$lehrkraft->shortcode} ist in dieser Prüfung schon Prüfer.";
        }

        return $this->zurSelbenZeit($pruefung, $lehrkraft);
    }

    /**
     * Warum kann diese Lehrkraft (oder niemand) in dieser Prüfung nicht Prüfer sein?
     * null, wenn nichts entgegensteht.
     */
    public function hindernisAlsPruefer(StudentExam $pruefung, ?Teacher $lehrkraft): ?string
    {
        if ($lehrkraft === null) {
            return ExamAssignment::query()->active()->where('student_exam_id', $pruefung->id)->exists()
                ? 'Die Prüfung hat schon einen Termin und braucht deshalb einen Prüfer. Wählen Sie eine andere Lehrkraft oder nehmen Sie zuerst den Termin heraus.'
                : null;
        }

        if ($pruefung->assessor_id === $lehrkraft->id) {
            return "{$lehrkraft->shortcode} ist in dieser Prüfung schon Beisitzer.";
        }

        return $this->zurSelbenZeit($pruefung, $lehrkraft);
    }

    private function zurSelbenZeit(StudentExam $pruefung, Teacher $lehrkraft): ?string
    {
        foreach (ExamAssignment::query()->active()->where('student_exam_id', $pruefung->id)->with('timeSlot')->get() as $termin) {
            $zeit = $this->zeit($termin);
            $grund = $zeit === null ? null : $this->belegt($lehrkraft->id, ...$zeit, ausser: $pruefung->id);

            if ($grund !== null) {
                return $grund;
            }
        }

        return null;
    }

    /**
     * @param string $tag Y-m-d
     * @param string $von H:i
     * @param string $bis H:i
     * @param int $ausser student_exams.id, die nicht mitzählt
     */
    public function belegt(?int $lehrkraftId, string $tag, string $von, string $bis, int $ausser): ?string
    {
        if ($lehrkraftId === null) {
            return null;
        }

        $termine = ExamAssignment::query()->active()
            ->where('student_exam_id', '!=', $ausser)
            ->whereHas('studentExam', fn ($q) => $q->where(
                fn ($r) => $r->where('examiner_id', $lehrkraftId)->orWhere('assessor_id', $lehrkraftId)
            ))
            ->where(fn ($q) => $q
                ->whereHas('timeSlot', fn ($s) => $s->whereDate('date', $tag))
                ->orWhereDate('free_date', $tag))
            ->with(['timeSlot', 'studentExam'])
            ->get();

        foreach ($termine as $termin) {
            $zeit = $this->zeit($termin);

            if ($zeit === null || $zeit[0] !== $tag || $zeit[1] >= $bis || $zeit[2] <= $von) {
                continue;
            }

            $rolle = $termin->studentExam?->assessor_id === $lehrkraftId ? 'Beisitzer' : 'Prüfer';
            $kuerzel = Teacher::query()->whereKey($lehrkraftId)->value('shortcode');

            return "{$kuerzel} ist am " . date('d.m.Y', (int) strtotime($tag))
                . " von {$zeit[1]} bis {$zeit[2]} Uhr schon als {$rolle} eingeteilt.";
        }

        return null;
    }

    /** @return array{0: string, 1: string, 2: string}|null Tag, Beginn, Ende */
    private function zeit(ExamAssignment $termin): ?array
    {
        $slot = $termin->timeSlot;
        $tag = $slot !== null ? $slot->date : $termin->free_date;

        if ($tag === null) {
            return null;
        }

        return [
            $tag->format('Y-m-d'),
            substr((string) ($slot !== null ? $slot->exam_start_time : $termin->free_time_start), 0, 5),
            substr((string) ($slot !== null ? $slot->exam_end_time : $termin->free_time_end), 0, 5),
        ];
    }
}
