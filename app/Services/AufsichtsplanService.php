<?php

namespace App\Services;

use App\Models\ExamAssignment;
use App\Models\ExternalApplicant;
use App\Models\Supervision;
use App\Models\WrittenExamAssignment;
use App\Models\WrittenExamCentralSupervisionType;
use App\Models\WrittenExamSupervisionGrid;
use App\Models\WrittenExamSupervisionTimeSlot;
use App\Models\WrittenExamYearDate;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * Der Aufsichtsplan eines schriftlichen Prüfungstags: Welche Plätze gibt es,
 * wie viele Lehrkräfte braucht jeder, wer steht schon drin?
 *
 * Einzige Stelle, an der gezählt wird — Übersicht, Planungsseite und
 * automatische Verteilung rechnen damit zwangsläufig gleich.
 *
 * Ein Platz ist ein Raum (oder Gang, Reserve, Zusatzposition) in einem
 * Zeitslot. Räume brauchen Aufsichten nur in Zeitslots, die ihre eigene
 * Prüfungszeit berühren, einschließlich Nachteilsausgleich.
 *
 * Zeiten rechnet dieser Dienst in Minuten seit Mitternacht.
 *
 * @phpstan-type Platz array{
 *     schluessel: string, typ: string, name: string, anker: string,
 *     slot: WrittenExamSupervisionTimeSlot|null, von: int, bis: int,
 *     soll: int, ist: int, zuordnung_id: int|null, raum_id: int|null,
 *     position_id: int|null, termin_id: int
 * }
 */
class AufsichtsplanService
{
    public const RAUM = 'waiting';
    public const GANG = 'corridor';
    public const RESERVE = 'reserve';
    public const ZUSATZ = 'extra';

    /**
     * Alle Aufsichtsplätze eines Tages.
     *
     * @return Collection<int, covariant Platz>
     */
    public function plaetze(CarbonInterface $tag): Collection
    {
        $termine = $this->termine($tag);

        if ($termine->isEmpty()) {
            return collect();
        }

        $dateIds = $termine->pluck('id');
        $zuordnungen = WrittenExamAssignment::with(['room', 'course.writtenStudents', 'seatAssignments.externalApplicant'])
            ->whereIn('written_exam_year_date_id', $dateIds)
            ->whereNotNull('room_id')
            ->orderBy('id')
            ->get();

        if ($zuordnungen->isEmpty()) {
            return collect();
        }

        $aufsichten = Supervision::whereIn('written_exam_year_date_id', $dateIds)->get();
        $raster = WrittenExamSupervisionGrid::with('timeSlots')->orderByDesc('is_default')->orderBy('name')->get();
        $standard = $raster->first();
        $zeiten = $this->raumzeiten($zuordnungen, $termine);
        $plaetze = [];

        foreach ($zuordnungen->groupBy('room_id') as $raumId => $gruppe) {
            /** @var WrittenExamAssignment $erste */
            $erste = $gruppe->first();
            $eigenes = $raster->firstWhere('id', $erste->written_exam_supervision_grid_id) ?? $standard;
            $ids = $gruppe->pluck('id')->all();

            foreach ($this->slotsFuer($eigenes, $zeiten[$raumId]) as $slot) {
                $plaetze[] = $this->platz(
                    'raum-' . $raumId,
                    self::RAUM,
                    $erste->room->bezeichnung ?? 'Raum ?',
                    $slot,
                    $zeiten[$raumId],
                    max(1, (int) $gruppe->max('required_supervisors') ?: 2),
                    $aufsichten->filter(fn ($a) => in_array($a->written_exam_assignment_id, $ids, true)),
                    (int) $erste->written_exam_year_date_id,
                    $erste
                );
            }
        }

        $gesamt = [
            min(array_column($zeiten, 0)),
            max(array_column($zeiten, 1)),
        ];
        $zentral = $aufsichten->whereNull('written_exam_assignment_id');
        $termin = (int) $dateIds->first();

        foreach ($this->slotsFuer($standard, $gesamt) as $slot) {
            $plaetze[] = $this->platz('gang', self::GANG, 'Gangaufsicht', $slot, $gesamt, 1,
                $zentral->where('supervision_type', self::GANG)->whereNull('central_supervision_type_id'), $termin);
            $plaetze[] = $this->platz('reserve', self::RESERVE, 'Reserve', $slot, $gesamt, 1,
                $zentral->where('supervision_type', self::RESERVE), $termin);
        }

        $positionen = WrittenExamCentralSupervisionType::whereIn('written_exam_year_date_id', $dateIds)
            ->orderBy('sort_order')->orderBy('name')->get();

        foreach ($positionen as $position) {
            foreach ($this->slotsFuer($standard, $gesamt) as $slot) {
                $platz = $this->platz('position-' . $position->id, self::ZUSATZ, $position->name, $slot, $gesamt, 1,
                    $zentral->where('central_supervision_type_id', $position->id), (int) $position->written_exam_year_date_id);
                $platz['position_id'] = (int) $position->id;
                $plaetze[] = $platz;
            }
        }

        return collect($plaetze);
    }

    /**
     * Zeitslots, die an diesem Tag niemand braucht: Es wird nicht geprüft, und
     * es ist auch niemand eingeteilt. Anzeige und Ausdrucke lassen sie weg.
     *
     * Im Zweifel bleibt ein Slot stehen: der letzte vor Prüfungsbeginn, wenn
     * sonst niemand vorher da wäre, und die Verlängerung externer Bewerber, die
     * noch keinen Sitzplatz haben. Ein Raster verliert nie alle Slots.
     *
     * @param  Collection<int, covariant Platz>|null  $plaetze
     * @return list<int>
     */
    public function ruhendeSlots(CarbonInterface $tag, ?Collection $plaetze = null): array
    {
        $plaetze ??= $this->plaetze($tag);

        if ($plaetze->isEmpty()) {
            return [];
        }

        $termine = $this->geprueft($this->termine($tag));

        if ($termine->isEmpty()) {
            return [];
        }

        $dateIds = $termine->pluck('id');
        $beginn = (int) $termine->min(fn (WrittenExamYearDate $t) => self::minuten($t->getStartTime()));
        $ende = (int) $plaetze->max('bis');
        $extern = $this->externerZuschlag($dateIds);

        if ($extern > 0) {
            $ende = max($ende, (int) $termine->max(fn (WrittenExamYearDate $t) => self::minuten($t->getEndTime($extern))));
        }

        $noetig = $plaetze->pluck('slot.id')
            ->merge(Supervision::whereIn('written_exam_year_date_id', $dateIds)->pluck('written_exam_supervision_time_slot_id'))
            ->filter()
            ->unique();
        $ruhend = [];

        foreach (WrittenExamSupervisionTimeSlot::orderBy('start_time')->get()->groupBy('written_exam_supervision_grid_id') as $slots) {
            $gebraucht = $slots->whereIn('id', $noetig);

            if ($gebraucht->isEmpty()) {
                continue;
            }

            $vorher = null;
            if (!$slots->contains(fn ($s) => self::minuten($s->start_time) < $beginn && self::minuten($s->end_time) > $beginn)) {
                $vorher = $slots->filter(fn ($s) => self::minuten($s->end_time) <= $beginn)->last()?->id;
            }

            foreach ($slots->whereNotIn('id', $noetig) as $slot) {
                $verlaengerung = $extern > 0
                    && self::minuten($slot->end_time) > $beginn
                    && self::minuten($slot->start_time) < $ende;

                if ($slot->id !== $vorher && !$verlaengerung) {
                    $ruhend[] = (int) $slot->id;
                }
            }
        }

        return $ruhend;
    }

    /**
     * Termine, in denen wirklich geprüft wird. An Sammeltagen stehen alle
     * Fächer im Kalender, auch solche ohne Prüflinge; deren Zeiten zählen nicht.
     *
     * @param  Collection<int, WrittenExamYearDate>  $termine
     * @return Collection<int, WrittenExamYearDate>
     */
    public function geprueft(Collection $termine): Collection
    {
        $ids = $termine->pluck('id');
        $belegt = WrittenExamAssignment::whereIn('written_exam_year_date_id', $ids)->pluck('written_exam_year_date_id')
            ->merge(ExternalApplicant::whereHas('examSubjects.studentExam', fn ($q) => $q->whereIn('written_exam_year_date_id', $ids))
                ->with('examSubjects.studentExam')->get()
                ->flatMap(fn (ExternalApplicant $e) => $e->examSubjects->pluck('studentExam.written_exam_year_date_id')));

        return $termine->whereIn('id', $belegt->filter()->unique())->values();
    }

    /**
     * Höchster Nachteilsausgleich der externen Bewerber dieser Termine.
     *
     * @param  Collection<int, int>  $dateIds
     */
    public function externerZuschlag(Collection $dateIds): int
    {
        return (int) ExternalApplicant::whereHas(
            'examSubjects.studentExam',
            fn ($q) => $q->whereIn('written_exam_year_date_id', $dateIds)
        )->max('disability_compensation_percent');
    }

    /**
     * Besetzte und nötige Raumaufsichten.
     *
     * @param  Collection<covariant int|string, covariant Platz>  $plaetze
     * @return array{soll: int, ist: int}
     */
    public function raumstand(Collection $plaetze): array
    {
        $raeume = $plaetze->where('typ', self::RAUM);

        return [
            'soll' => (int) $raeume->sum('soll'),
            'ist' => (int) $raeume->sum(fn (array $p) => min($p['soll'], $p['ist'])),
        ];
    }

    /**
     * Wann ist wer an diesem Tag schon gebunden? Zählt schriftliche und mündliche
     * Aufsichten sowie Kolloquien, in denen die Lehrkraft prüft oder beisitzt.
     *
     * @return array<int, list<array{von: int, bis: int, aufsicht_id: int|null}>>
     */
    public function belegung(CarbonInterface $tag): array
    {
        $datum = $tag->format('Y-m-d');
        $dateIds = $this->termine($tag)->pluck('id');
        $belegt = [];

        $aufsichten = Supervision::with(['writtenExamSupervisionTimeSlot', 'timeSlot', 'supervisionTimeSlot'])
            ->where(function ($q) use ($dateIds, $datum) {
                $q->whereIn('written_exam_year_date_id', $dateIds)
                    ->orWhereHas('timeSlot', fn ($s) => $s->whereDate('date', $datum))
                    ->orWhereHas('supervisionTimeSlot', fn ($s) => $s->whereDate('date', $datum));
            })->get();

        foreach ($aufsichten as $aufsicht) {
            $schriftlich = $aufsicht->writtenExamSupervisionTimeSlot;
            $kolloquium = $aufsicht->supervisionTimeSlot;
            $pruefung = $aufsicht->timeSlot;

            // Ohne Zeitslot gilt die Aufsicht für den ganzen Tag.
            [$von, $bis] = match (true) {
                $schriftlich !== null => [$schriftlich->start_time, $schriftlich->end_time],
                $kolloquium !== null => [$kolloquium->start_time, $kolloquium->end_time],
                $pruefung !== null => [$pruefung->prep_start_time, $pruefung->exam_end_time],
                default => ['00:00', '24:00'],
            };

            $belegt[(int) $aufsicht->teacher_id][] = [
                'von' => self::minuten($von),
                'bis' => self::minuten($bis),
                'aufsicht_id' => (int) $aufsicht->id,
            ];
        }

        $kolloquien = ExamAssignment::with(['timeSlot', 'studentExam'])
            ->whereHas('timeSlot', fn ($s) => $s->whereDate('date', $datum))
            ->get();

        foreach ($kolloquien as $termin) {
            foreach ([$termin->studentExam?->examiner_id, $termin->studentExam?->assessor_id] as $lehrkraft) {
                if ($lehrkraft) {
                    $belegt[(int) $lehrkraft][] = [
                        'von' => self::minuten($termin->timeSlot->exam_start_time),
                        'bis' => self::minuten($termin->timeSlot->exam_end_time),
                        'aufsicht_id' => null,
                    ];
                }
            }
        }

        return $belegt;
    }

    /**
     * Ist die Lehrkraft in diesem Zeitraum schon gebunden?
     *
     * Verglichen wird die Uhrzeit, nicht der Zeitslot: Zwei Raster haben eigene
     * Slots für dieselbe Zeit.
     *
     * @param  list<array{von: int, bis: int, aufsicht_id: int|null}>  $belegung
     */
    public static function ueberschneidet(array $belegung, int $von, int $bis, ?int $ausserAufsicht = null): bool
    {
        foreach ($belegung as $eintrag) {
            if ($ausserAufsicht !== null && $eintrag['aufsicht_id'] === $ausserAufsicht) {
                continue;
            }
            if (max($von, $eintrag['von']) < min($bis, $eintrag['bis'])) {
                return true;
            }
        }

        return false;
    }

    /** @return Collection<int, WrittenExamYearDate> */
    public function termine(CarbonInterface $tag): Collection
    {
        return WrittenExamYearDate::with('slot')
            ->whereDate('exam_date', $tag->format('Y-m-d'))
            ->orderBy('id')
            ->get();
    }

    public static function minuten(string|\DateTimeInterface|null $zeit): int
    {
        if ($zeit instanceof \DateTimeInterface) {
            $zeit = $zeit->format('H:i');
        }

        [$stunden, $minuten] = array_pad(explode(':', (string) $zeit), 2, '0');

        return (int) $stunden * 60 + (int) $minuten;
    }

    public static function uhrzeit(int $minuten): string
    {
        return sprintf('%02d:%02d', intdiv($minuten, 60), $minuten % 60);
    }

    /**
     * Prüfungszeit je Raum, vom frühesten Beginn bis zum spätesten Ende mit
     * Nachteilsausgleich der Prüflinge, die wirklich in diesem Raum sitzen.
     *
     * @param  Collection<int, WrittenExamAssignment>  $zuordnungen
     * @param  Collection<int, WrittenExamYearDate>  $termine
     * @return array<int, array{0: int, 1: int}>
     */
    private function raumzeiten(Collection $zuordnungen, Collection $termine): array
    {
        $zeiten = [];

        foreach ($zuordnungen as $zuordnung) {
            /** @var WrittenExamYearDate $termin */
            $termin = $termine->firstWhere('id', $zuordnung->written_exam_year_date_id);
            // Externe Bewerber gehören zu keinem Kurs, nur zu ihrem Sitzplatz.
            $prozent = max(
                (int) $this->schueler($zuordnung, $zuordnungen)->max('disability_compensation_percent'),
                (int) $zuordnung->seatAssignments->max(fn ($platz) => $platz->externalApplicant?->disability_compensation_percent)
            );
            $ende = $zuordnung->is_hoerverstaendnis
                ? $termin->getEndTimeHv($prozent ?: null)
                : $termin->getEndTime($prozent ?: null);
            $von = self::minuten($termin->getStartTime());
            $bis = self::minuten($ende);
            $raum = (int) $zuordnung->room_id;

            $zeiten[$raum] = isset($zeiten[$raum])
                ? [min($zeiten[$raum][0], $von), max($zeiten[$raum][1], $bis)]
                : [$von, $bis];
        }

        return $zeiten;
    }

    /**
     * Wer eine eigene Zuordnung hat (Nachteilsausgleich, geteilter Kurs), sitzt
     * nicht im Hauptraum des Kurses und verlängert ihn auch nicht.
     *
     * @param  Collection<int, WrittenExamAssignment>  $alle
     * @return Collection<int, \App\Models\Student>
     */
    private function schueler(WrittenExamAssignment $zuordnung, Collection $alle): Collection
    {
        if ($zuordnung->course === null) {
            return collect();
        }

        $schueler = $zuordnung->getEffectiveStudents();

        if (!empty($zuordnung->student_ids)) {
            return $schueler;
        }

        $anderswo = $alle
            ->where('course_id', $zuordnung->course_id)
            ->where('written_exam_year_date_id', $zuordnung->written_exam_year_date_id)
            ->flatMap(fn ($z) => $z->student_ids ?? [])
            ->map(fn ($id) => (int) $id)
            ->all();

        return $schueler->whereNotIn('id', $anderswo);
    }

    /**
     * Zeitslots des Rasters, die in die Prüfungszeit fallen. Ohne Zeitslots gibt
     * es genau einen Platz für die ganze Prüfungszeit (null).
     *
     * @param  array{0: int, 1: int}  $zeit
     * @return list<WrittenExamSupervisionTimeSlot|null>
     */
    private function slotsFuer(?WrittenExamSupervisionGrid $raster, array $zeit): array
    {
        $slots = $raster !== null ? $raster->timeSlots->sortBy('start_time') : collect();

        if ($slots->isEmpty()) {
            return [null];
        }

        return array_values($slots->filter(
            fn ($s) => max(self::minuten($s->start_time), $zeit[0]) < min(self::minuten($s->end_time), $zeit[1])
        )->all());
    }

    /**
     * @param  array{0: int, 1: int}  $zeit
     * @param  Collection<int, Supervision>  $aufsichten
     * @return Platz
     */
    private function platz(
        string $anker,
        string $typ,
        string $name,
        ?WrittenExamSupervisionTimeSlot $slot,
        array $zeit,
        int $soll,
        Collection $aufsichten,
        int $terminId,
        ?WrittenExamAssignment $zuordnung = null
    ): array {
        return [
            'schluessel' => self::schluessel($anker, $slot?->id),
            'typ' => $typ,
            'name' => $name,
            'anker' => $anker,
            'slot' => $slot,
            'von' => $slot !== null ? self::minuten($slot->start_time) : $zeit[0],
            'bis' => $slot !== null ? self::minuten($slot->end_time) : $zeit[1],
            'soll' => $soll,
            'ist' => $aufsichten->filter(fn ($a) => $a->written_exam_supervision_time_slot_id == $slot?->id)->count(),
            'zuordnung_id' => $zuordnung?->id,
            'raum_id' => $zuordnung?->room_id,
            'position_id' => null,
            'termin_id' => $terminId,
        ];
    }

    public static function schluessel(string $anker, ?int $slotId): string
    {
        return $anker . ':' . ($slotId ?? 'ohne');
    }

    public static function tagAus(WrittenExamYearDate $termin): Carbon
    {
        return Carbon::parse($termin->exam_date);
    }
}
