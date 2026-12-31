<?php

namespace App\Services;

use App\Models\ExamPeriod;
use App\Models\StudentExam;
use App\Models\Teacher;
use Illuminate\Support\Collection;

/**
 * Zeilen für externe Bewerber in den Listen der Fachausschüsse: eine je Fach.
 * Einen Kurs haben sie nicht, in der Spalte steht deshalb „extern D“.
 */
class ExterneFachausschuesse
{
    /**
     * @param 'oral'|'written' $art
     * @param callable(Teacher): string $name
     * @return list<array{kurs: string, anzahl: int, erst: string, zweit: string}>
     */
    public function zeilen(ExamPeriod $zeitraum, string $art, callable $name, string $leer): array
    {
        $zweiter = $art === 'oral' ? 'assessor' : 'secondCorrector';

        return array_values($this->pruefungen($zeitraum)
            ->where('exam_type', $art)
            ->groupBy(fn (StudentExam $p): string => 'extern ' . ($p->getSubjectCode() ?? '–'))
            ->sortKeys()
            ->map(fn (Collection $pruefungen, string $kurs): array => [
                'kurs' => $kurs,
                'anzahl' => $pruefungen->count(),
                'erst' => $this->namen($pruefungen, 'examiner', $name, $leer),
                'zweit' => $this->namen($pruefungen, $zweiter, $name, $leer),
            ])
            ->all());
    }

    /** @return Collection<int, StudentExam> */
    public function pruefungen(ExamPeriod $zeitraum): Collection
    {
        return StudentExam::imPruefungszeitraum($zeitraum)
            ->externeNichtAbgebrochen()
            ->with(['externalExamSubject.subject', 'examiner', 'assessor', 'secondCorrector'])
            ->get()
            ->toBase();
    }

    /**
     * @param Collection<int, StudentExam> $pruefungen
     * @param callable(Teacher): string $name
     */
    private function namen(Collection $pruefungen, string $rolle, callable $name, string $leer): string
    {
        $anzahl = $pruefungen->map(fn (StudentExam $p) => $p->getRelationValue($rolle))
            ->filter()
            ->countBy($name);

        if ($anzahl->isEmpty()) {
            return $leer;
        }

        // Die Anzahl steht dabei, sobald sich mehrere das Fach teilen oder jemand fehlt.
        return $anzahl->count() === 1 && $anzahl->sum() === $pruefungen->count()
            ? (string) $anzahl->keys()->first()
            : $anzahl->map(fn (int $n, string $wer): string => "{$wer} ({$n})")->implode(', ');
    }
}
