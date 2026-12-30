<?php

namespace App\Services;

use App\Models\WrittenExamYearDate;
use App\Models\WrittenExamSupervisionTimeSlot;
use App\Models\Teacher;
use App\Models\TeacherUnavailability;
use App\Models\TimetableEntry;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * Wer passt in welchen Zeitslot? Liefert die gruppierten Vorschlagslisten und
 * die Farben des Aufsichtsplans. Die automatische Verteilung steht seit
 * 30.12.2026 in AufsichtsverteilungService.
 */
class SupervisionDistributionService
{
    public function __construct(private AufsichtsplanService $plan)
    {
    }

    /**
     * Lehrkräfte, die an diesem Tag — oder in diesem Zeitslot — nicht abwesend
     * sind. Eine Abwesenheit für einen Teil des Tages sperrt nur die Zeitslots,
     * die sie berührt.
     *
     * @param string $schoolId Die Schul-ID
     * @return Collection Verfügbare Lehrer
     */
    public function getAvailableTeachers(string $schoolId, Carbon $date, ?WrittenExamSupervisionTimeSlot $slot = null): Collection
    {
        $abwesend = TeacherUnavailability::whereDate('date', $date->format('Y-m-d'))->get()
            ->filter(function (TeacherUnavailability $eintrag) use ($slot) {
                if ($eintrag->all_day || !$eintrag->time_from || !$eintrag->time_to || $slot === null) {
                    return (bool) $eintrag->all_day || $slot !== null;
                }

                return max(AufsichtsplanService::minuten($eintrag->time_from), AufsichtsplanService::minuten($slot->start_time))
                    < min(AufsichtsplanService::minuten($eintrag->time_to), AufsichtsplanService::minuten($slot->end_time));
            })
            ->pluck('teacher_id');

        return Teacher::active()
            ->where('is_available_for_supervision', true)
            ->where('shortcode', '!=', 'EXTERN')
            ->whereNotIn('id', $abwesend)
            ->get();
    }

    /**
     * Map a time range to school periods.
     */
    public function getPeriodsForTimeRange(string $start, string $end): array
    {
        $periods = [];
        $startMinutes = (int)substr($start, 0, 2) * 60 + (int)substr($start, 3, 2);
        $endMinutes = (int)substr($end, 0, 2) * 60 + (int)substr($end, 3, 2);

        $schoolPeriods = \App\Models\SchoolPeriod::where('is_break', false)
            ->whereNotNull('period_number')
            ->orderBy('start_time')
            ->get();

        foreach ($schoolPeriods as $schoolPeriod) {
            // Check if start_time is null before formatting
            if (!$schoolPeriod->start_time || !$schoolPeriod->end_time) {
                continue;
            }
            
            $pStartString = $schoolPeriod->start_time->format('H:i');
            $pEndString = $schoolPeriod->end_time->format('H:i');

            $pStart = (int)substr($pStartString, 0, 2) * 60 + (int)substr($pStartString, 3, 2);
            $pEnd = (int)substr($pEndString, 0, 2) * 60 + (int)substr($pEndString, 3, 2);

            // Overlap condition: latest start < earliest end
            if (max($startMinutes, $pStart) < min($endMinutes, $pEnd)) {
                $periods[] = $schoolPeriod->period_number;
            }
        }
        return $periods;
    }

    /**
     * Generates categorized teacher suggestions for a specific time slot based on their timetable.
     * 
     * Categories:
     * 1. Q13 lesson (course_code starts with 2)
     * 2. Free period during slot, but lesson right before (already in school)
     * 3. Free period during slot
     * 4. Has other lessons (warning)
     */
    public function getTeacherSuggestionsForTimeSlot(
        WrittenExamYearDate $examDate, 
        ?\App\Models\WrittenExamSupervisionTimeSlot $slot, 
        string $schoolId
    ): array {
        $availableTeachers = $this->getAvailableTeachers($schoolId, Carbon::parse($examDate->exam_date), $slot);
        
        // Wer in dieser Zeit schon gebunden ist, wird nicht vorgeschlagen — auch
        // dann nicht, wenn die andere Aufsicht in einem anderen Raster steht.
        if ($slot) {
            $belegung = $this->plan->belegung(Carbon::parse($examDate->exam_date));
            $von = AufsichtsplanService::minuten($slot->start_time);
            $bis = AufsichtsplanService::minuten($slot->end_time);

            $availableTeachers = $availableTeachers->filter(
                fn ($teacher) => !AufsichtsplanService::ueberschneidet($belegung[$teacher->id] ?? [], $von, $bis)
            );
        }
        
        $suggestions = [
            'q13_lesson' => [],
            'free_already_there' => [],
            'free' => [],
            'has_lesson' => [],
            'trainee' => [],
            'no_title' => [],
        ];

        // If no time slot is defined, just return all as "free"
        if (!$slot) {
            $suggestions['free'] = $availableTeachers->sortBy('lastname')->values()->all();

            return $suggestions;
        }

        // Get the day of week (1 = Monday, ..., 5 = Friday)
        $dayOfWeek = Carbon::parse($examDate->exam_date)->dayOfWeekIso;
        
        // If it's the weekend, return all as "free"
        if ($dayOfWeek > 5) {
            $suggestions['free'] = $availableTeachers->sortBy('lastname')->values()->all();

            return $suggestions;
        }

        $categories = $this->categorizeTeachersForSlot($slot, $availableTeachers, Carbon::parse($examDate->exam_date));

        foreach ($availableTeachers as $teacher) {
            $suggestions[$categories[$teacher->id]][] = $teacher;
        }

        // Sort inside categories by lastname
        foreach ($suggestions as $key => $list) {
            usort($suggestions[$key], fn($a, $b) => strcmp($a->lastname, $b->lastname));
        }

        return $suggestions;
    }

    /**
     * Returns a [teacher_id => category] map for ALL available teachers for a given slot.
     * Unlike getTeacherSuggestionsForTimeSlot, does NOT filter out already-assigned teachers.
     * Used for color-coding supervision badges in the plan view.
     *
     * Categories: q13_lesson | free_already_there | free | has_lesson
     */
    public function getTeacherCategoryMap(
        WrittenExamYearDate $examDate,
        ?\App\Models\WrittenExamSupervisionTimeSlot $slot,
        string $schoolId
    ): array {
        $availableTeachers = $this->getAvailableTeachers($schoolId, Carbon::parse($examDate->exam_date), $slot);

        $map = [];

        if (!$slot) {
            foreach ($availableTeachers as $teacher) {
                $map[$teacher->id] = 'free';
            }
            return $map;
        }

        $dayOfWeek = Carbon::parse($examDate->exam_date)->dayOfWeekIso;

        if ($dayOfWeek > 5) {
            foreach ($availableTeachers as $teacher) {
                $map[$teacher->id] = 'free';
            }
            return $map;
        }

        return $this->categorizeTeachersForSlot($slot, $availableTeachers, Carbon::parse($examDate->exam_date))->all();
    }

    /**
     * Kategorisiert für jeden Lehrer aus $availableTeachers, was er während
     * des angegebenen Zeitfensters am Prüfungstag macht (Q13-Stunde, schon
     * anwesend, hat Stunde, Referendar, ohne Titel, sonst frei). Setzt
     * voraus, dass ein Zeitfenster übergeben wird und $date ein Werktag
     * (Mo-Fr) ist - die Sonderfälle "kein Zeitfenster"/"Wochenende"
     * (jeder gilt als "free") behandelt jeder Aufrufer selbst, weil sie sich
     * darin unterscheiden, ob die Ergebnisliste anschließend sortiert wird.
     * Gemeinsame Grundlage für getTeacherSuggestionsForTimeSlot()
     * (Vorschlagslisten, gefiltert um bereits zugeteilte Lehrer) und
     * getTeacherCategoryMap() (Farb-Mapping für ALLE verfügbaren Lehrer).
     *
     * @return \Illuminate\Support\Collection<int, string> teacher_id => category
     */
    private function categorizeTeachersForSlot(
        \App\Models\WrittenExamSupervisionTimeSlot $slot,
        Collection $availableTeachers,
        Carbon $date
    ): Collection {
        $categories = collect();

        $affectedPeriods = $this->getPeriodsForTimeRange($slot->start_time, $slot->end_time);

        // Load all timetable entries for the affected day for these teachers
        // Ohne Stundenraster gibt es keine betroffenen Stunden.
        $firstPeriod = $affectedPeriods === [] ? 0 : min($affectedPeriods);
        $timetableEntries = TimetableEntry::whereIn('period', [...$affectedPeriods, $firstPeriod - 1])
            ->where('school_year', TimetableEntry::schuljahrMitPlan($date))
            ->where('day_of_week', $date->dayOfWeekIso)
            ->whereIn('teacher_id', $availableTeachers->pluck('id'))
            ->get()
            ->groupBy('teacher_id');

        foreach ($availableTeachers as $teacher) {
            $teacherEntries = $timetableEntries->get($teacher->id, collect());

            $hasQ13Lesson = false;
            $hasOtherLesson = false;
            $hasLessonJustBefore = false;

            // Check what the teacher is doing in periods affected by the slot
            foreach ($affectedPeriods as $period) {
                $entryForPeriod = $teacherEntries->firstWhere('period', $period);
                if ($entryForPeriod) {
                    if ($entryForPeriod->istQ13()) {
                        $hasQ13Lesson = true;
                    } elseif ($entryForPeriod->istBereitschaft()) {
                        $hasLessonJustBefore = true;
                    } else {
                        $hasOtherLesson = true;
                    }
                }
            }

            // Check if teacher has lesson right before the first affected period
            if ($firstPeriod > 1 && $teacherEntries->firstWhere('period', $firstPeriod - 1)) {
                $hasLessonJustBefore = true;
            }

            // Studienreferendare immer in eigene Kategorie
            if (in_array($teacher->title, ['StRef', 'Studienreferendar', 'Studienreferendarin'], true)) {
                $categories[$teacher->id] = 'trainee';
            } elseif (empty($teacher->title)) {
                $categories[$teacher->id] = 'no_title';
            } elseif ($hasQ13Lesson) {
                $categories[$teacher->id] = 'q13_lesson';
            } elseif ($hasOtherLesson) {
                $categories[$teacher->id] = 'has_lesson';
            } elseif ($hasLessonJustBefore) {
                $categories[$teacher->id] = 'free_already_there';
            } else {
                $categories[$teacher->id] = 'free';
            }
        }

        return $categories;
    }
}
