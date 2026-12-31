<?php

namespace App\Http\Controllers;

use App\Models\WrittenExamYearDate;
use App\Models\WrittenExamAssignment;
use App\Models\WrittenExamSupervisionGrid;
use App\Models\WrittenExamSupervisionTimeSlot;
use App\Models\WrittenExamCentralSupervisionType;
use App\Models\Supervision;
use App\Models\Teacher;
use App\Services\AufsichtsplanService;
use App\Services\AufsichtsverteilungService;
use App\Services\CurrentExamPeriodService;
use App\Services\SupervisionDistributionService;
use Illuminate\Http\Request;
use Illuminate\Http\RedirectResponse;
use Illuminate\Validation\Rule;

class SupervisionDistributionController extends Controller
{
    public function __construct(
        private SupervisionDistributionService $distributionService,
        private AufsichtsplanService $plan,
        private AufsichtsverteilungService $verteilung
    ) {
    }

    /**
     * Übersicht der Prüfungstage des gewählten Abiturjahrs, nach Datum.
     */
    public function index()
    {
        $this->authorize('viewAny', Supervision::class);

        $jahr = app(CurrentExamPeriodService::class)->currentYear();

        $tage = WrittenExamYearDate::with(['slot.subjects'])
            ->where('exam_year', $jahr)
            ->orderBy('exam_date')
            ->orderBy('id')
            ->get()
            ->groupBy(fn ($d) => $d->exam_date->format('Y-m-d'))
            ->map(function ($termine) {
                $plaetze = $this->plan->plaetze($termine->first()->exam_date);
                $stand = $this->plan->raumstand($plaetze);

                return [
                    'termine' => $termine->sortBy(fn ($d) => $d->slot->start_time)->values(),
                    'raeume' => $plaetze->whereNotNull('raum_id')->unique('raum_id')->count(),
                    'soll' => $stand['soll'],
                    'ist' => $stand['ist'],
                    'gang' => $plaetze->where('typ', AufsichtsplanService::GANG)->sum('ist'),
                ];
            });

        return view('written-exams.supervisions.index', compact('tage', 'jahr'));
    }

    /**
     * Manual planning view: matrix of time slots × rooms.
     */
    public function plan(WrittenExamYearDate $writtenExamYearDate)
    {
        $this->authorize('viewAny', \App\Models\Supervision::class);

        $writtenExamYearDate->load('slot.subjects');

        // Finde alle WrittenExamYearDate IDs für diesen Kalendertag
        $dateIds = WrittenExamYearDate::whereDate('exam_date', $writtenExamYearDate->exam_date)->pluck('id');

        // Sammeltermin: mehrere Termine des gleichen Anforderungsniveaus am selben Tag
        $sameLevelCount = WrittenExamYearDate::whereDate('exam_date', $writtenExamYearDate->exam_date)
            ->whereHas('slot', fn($q) => $q->where('requirement_level', $writtenExamYearDate->slot->requirement_level))
            ->count();
        $isCollectiveDay = $sameLevelCount > 1;

        // Alle Raumzuordnungen für diesen Prüfungstermin
        $assignments = WrittenExamAssignment::with([
                'room',
                'course.teacher',
                'course.subject',
                'supervisions.teacher',
                'supervisions.writtenExamSupervisionTimeSlot',
            ])
            ->whereIn('written_exam_year_date_id', $dateIds)
            ->get();

        // Gangaufsichten (fest, supervision_type='corridor', kein central_type)
        $corridorSupervisions = Supervision::with(['teacher', 'writtenExamSupervisionTimeSlot'])
            ->whereIn('written_exam_year_date_id', $dateIds)
            ->where('supervision_type', 'corridor')
            ->whereNull('written_exam_assignment_id')
            ->whereNull('central_supervision_type_id')
            ->get();

        // Reserve / Lehrerzimmer (fest, supervision_type='reserve')
        $reserveSupervisions = Supervision::with(['teacher', 'writtenExamSupervisionTimeSlot'])
            ->whereIn('written_exam_year_date_id', $dateIds)
            ->where('supervision_type', 'reserve')
            ->whereNull('written_exam_assignment_id')
            ->get();

        // Terminspezifische Zusatz-Aufsichtstypen (z.B. "2. Gangaufsicht")
        $centralTypes = WrittenExamCentralSupervisionType::whereIn('written_exam_year_date_id', $dateIds)
            ->orderBy('sort_order')->orderBy('name')->get();
        $centralSupervisions = Supervision::with(['teacher', 'writtenExamSupervisionTimeSlot'])
            ->whereIn('written_exam_year_date_id', $dateIds)
            ->where('supervision_type', 'extra')
            ->whereNull('written_exam_assignment_id')
            ->whereNotNull('central_supervision_type_id')
            ->get()
            ->groupBy('central_supervision_type_id');

        // Zeitslots
        $timeSlots = WrittenExamSupervisionTimeSlot::orderBy('slot_number')->get();

        // Alle Raster laden
        $grids = WrittenExamSupervisionGrid::withCount('timeSlots')
            ->orderByDesc('is_default')
            ->orderBy('name')
            ->get();

        $defaultGrid   = $grids->where('is_default', true)->first() ?? $grids->first();
        $defaultGridId = $defaultGrid?->id;

        // Lehrer-Empfehlungen für jeden Timeslot berechnen
        $schoolId = auth()->user()->school_id;
        $teacherSuggestions = [];
        $teacherSuggestions['none'] = collect($this->distributionService->getTeacherSuggestionsForTimeSlot($writtenExamYearDate, null, $schoolId));
        
        foreach ($timeSlots as $slot) {
            $teacherSuggestions[$slot->id] = collect($this->distributionService->getTeacherSuggestionsForTimeSlot($writtenExamYearDate, $slot, $schoolId));
        }

        // Kategorie-Map für farbliche Markierung bereits zugewiesener Aufsichten
        $teacherCategoryMaps = [];
        $teacherCategoryMaps['none'] = $this->distributionService->getTeacherCategoryMap($writtenExamYearDate, null, $schoolId);
        foreach ($timeSlots as $slot) {
            $teacherCategoryMaps[$slot->id] = $this->distributionService->getTeacherCategoryMap($writtenExamYearDate, $slot, $schoolId);
        }

        // Nach Raum gruppieren
        $assignmentsByRoom = $assignments->groupBy('room_id');

        // Prüfen ob an diesem Tag eine Fremdsprache geprüft wird
        // (erkennbar an Räumen mit is_hoerverstaendnis = true)
        $hasForeignLanguage = $assignments->some(fn($a) => $a->is_hoerverstaendnis);

        // ---- Prüfungszeiten für diesen Tag berechnen ----
        $yearDatesWithSlots = WrittenExamYearDate::with(['slot', 'slot.subjects'])
            ->whereIn('id', $dateIds)
            ->get()
            ->sortBy('slot.start_time')
            ->values();

        // Früheste Startzeit / späteste Endzeit der Fächer, die geprüft werden
        $geprueft = $this->plan->geprueft($yearDatesWithSlots);
        $geprueft = $geprueft->isEmpty() ? $yearDatesWithSlots : $geprueft;
        $examStartTime = $geprueft
            ->map(fn($yd) => \Carbon\Carbon::parse($yd->slot->start_time))
            ->sort()->first() ?? \Carbon\Carbon::parse('08:00');

        $examEndTime = $geprueft
            ->map(fn($yd) => \Carbon\Carbon::parse($yd->slot->end_time))
            ->sort()->last() ?? \Carbon\Carbon::parse('12:00');

        // Raster-IDs die tatsächlich Räumen zugewiesen sind (für Coverage-Check)
        $usedGridIds = $assignments
            ->pluck('written_exam_supervision_grid_id')
            ->filter()
            ->unique()
            ->push($defaultGridId) // Standard-Raster immer einbeziehen
            ->filter()
            ->unique()
            ->values();

        // Max NTA-Prozent aus allen Schülern der Raumzuordnungen ermitteln
        $maxNtaPercent = 0;
        foreach ($assignments as $assignment) {
            $ntaMax = $assignment->getEffectiveStudents()
                ->max('disability_compensation_percent') ?? 0;
            if ((int) $ntaMax > $maxNtaPercent) {
                $maxNtaPercent = (int) $ntaMax;
            }
        }

        $maxNtaPercent = max($maxNtaPercent, $this->plan->externerZuschlag($dateIds));

        // Späteste Endzeit MIT NTA
        $examEndTimeWithMaxNta = $maxNtaPercent > 0
            ? $geprueft
                ->map(fn($yd) => $yd->slot->getEndTimeWithNta($maxNtaPercent))
                ->sort()->last() ?? $examEndTime
            : $examEndTime;

        $tag = AufsichtsplanService::tagAus($writtenExamYearDate);
        $plaetze = $this->plan->plaetze($tag)->keyBy('schluessel');
        $raumstand = $this->plan->raumstand($plaetze);
        $letzteVerteilung = $this->verteilung->letzte($tag);
        $vorschlag = $this->gemerkterVorschlag($tag);
        $ruhend = $this->plan->ruhendeSlots($tag, $plaetze->values());
        $eingeteilt = $this->anzahlAufsichten($tag);
        $entfernt = $eingeteilt === 0 ? count($this->entfernteAufsichten($tag)) : 0;

        return view('written-exams.supervisions.plan', compact(
            'plaetze',
            'raumstand',
            'letzteVerteilung',
            'vorschlag',
            'ruhend',
            'eingeteilt',
            'entfernt',
            'writtenExamYearDate',
            'assignments',
            'assignmentsByRoom',
            'corridorSupervisions',
            'reserveSupervisions',
            'centralTypes',
            'centralSupervisions',
            'timeSlots',
            'grids',
            'defaultGridId',
            'teacherSuggestions',
            'teacherCategoryMaps',
            'hasForeignLanguage',
            'examStartTime',
            'examEndTime',
            'examEndTimeWithMaxNta',
            'maxNtaPercent',
            'yearDatesWithSlots',
            'usedGridIds',
            'isCollectiveDay'
        ));
    }

    /**
     * Assign a teacher (by Kürzel) to a room assignment or corridor.
     */
    public function assignTeacher(Request $request, WrittenExamYearDate $writtenExamYearDate)
    {
        $this->authorize('create', \App\Models\Supervision::class);

        $request->validate([
            'kuerzel'                              => 'required|string|max:10',
            'written_exam_assignment_id'            => 'nullable|integer|exists:written_exam_assignments,id',
            'supervision_type'                      => 'required|in:waiting,corridor,reserve,extra',
            'written_exam_supervision_time_slot_id' => 'nullable|integer|exists:written_exam_supervision_time_slots,id',
            'central_supervision_type_id'           => 'nullable|integer|exists:written_exam_central_supervision_types,id',
        ]);

        $teacher = $this->lehrkraftZumKuerzel($request->kuerzel);

        if (!$teacher) {
            return $this->zurueck($request)->withErrors(['kuerzel' => "Keine Lehrkraft mit dem Kürzel „{$request->kuerzel}“ gefunden."]);
        }

        $roomId = null;
        $targetYearDateId = $writtenExamYearDate->id;

        if ($request->written_exam_assignment_id) {
            $assignment = WrittenExamAssignment::find($request->written_exam_assignment_id);
            $roomId = $assignment?->room_id;
            if ($assignment) {
                $targetYearDateId = $assignment->written_exam_year_date_id;
            }
        }

        $slot = WrittenExamSupervisionTimeSlot::find($request->written_exam_supervision_time_slot_id);

        if ($this->istGebunden($teacher, $writtenExamYearDate, $slot)) {
            return $this->zurueck($request)->withErrors(['kuerzel' => "„{$teacher->shortcode}“ ist in dieser Zeit schon eingeteilt."]);
        }

        Supervision::create([
            'teacher_id'                            => $teacher->id,
            'room_id'                               => $roomId,
            'supervision_type'                      => $request->supervision_type,
            'written_exam_assignment_id'            => $request->written_exam_assignment_id,
            'written_exam_year_date_id'             => $targetYearDateId,
            'written_exam_supervision_time_slot_id' => $request->written_exam_supervision_time_slot_id ?: null,
            'central_supervision_type_id'           => $request->central_supervision_type_id ?: null,
        ]);

        return $this->zurueck($request)->with('success', "„{$teacher->shortcode}“ ist eingeteilt.");
    }

    /**
     * Tauscht die Lehrkraft einer Aufsicht in einem Schritt.
     */
    public function replaceTeacher(Request $request, WrittenExamYearDate $writtenExamYearDate, Supervision $supervision): RedirectResponse
    {
        $this->authorize('update', $supervision);
        $this->gehoertZumTag($supervision, $writtenExamYearDate);

        $request->validate(['kuerzel' => 'required|string|max:10']);

        $teacher = $this->lehrkraftZumKuerzel($request->kuerzel);

        if (!$teacher) {
            return $this->zurueck($request)->withErrors(['kuerzel' => "Keine Lehrkraft mit dem Kürzel „{$request->kuerzel}“ gefunden."]);
        }

        if ($this->istGebunden($teacher, $writtenExamYearDate, $supervision->writtenExamSupervisionTimeSlot, $supervision->id)) {
            return $this->zurueck($request)->withErrors(['kuerzel' => "„{$teacher->shortcode}“ ist in dieser Zeit schon eingeteilt. Es wurde nichts geändert."]);
        }

        $vorher = $supervision->teacher->shortcode ?? '?';

        // Von Hand gesetzt: gehört ab jetzt nicht mehr zur automatischen
        // Verteilung und bleibt stehen, wenn diese zurückgenommen wird.
        $supervision->update(['teacher_id' => $teacher->id, 'verteilung_id' => null]);

        return $this->zurueck($request)->with('success', "„{$vorher}“ wurde durch „{$teacher->shortcode}“ ersetzt.");
    }

    /**
     * Remove a supervision assignment.
     */
    public function unassignTeacher(Request $request, WrittenExamYearDate $writtenExamYearDate, Supervision $supervision)
    {
        $this->authorize('delete', $supervision);
        $this->gehoertZumTag($supervision, $writtenExamYearDate);

        $kuerzel = $supervision->teacher->shortcode ?? 'Lehrer';
        $supervision->delete();

        return $this->zurueck($request)->with('success', "„{$kuerzel}“ wurde entfernt.");
    }

    /**
     * Update the required supervisor count for a room assignment.
     */
    public function setRequiredSupervisors(Request $request, WrittenExamYearDate $writtenExamYearDate, WrittenExamAssignment $writtenExamAssignment)
    {
        $this->authorize('create', \App\Models\Supervision::class);

        $request->validate([
            'required_supervisors' => 'required|integer|min:1|max:10',
        ]);

        // Die Zahl gilt für den Raum, nicht für den einzelnen Kurs darin.
        WrittenExamAssignment::where('room_id', $writtenExamAssignment->room_id)
            ->whereIn('written_exam_year_date_id', $this->plan->termine(AufsichtsplanService::tagAus($writtenExamYearDate))->pluck('id'))
            ->update(['required_supervisors' => (int) $request->required_supervisors]);

        return $this->zurueck($request)->with('success', 'Zahl der Aufsichten geändert.');
    }

    /**
     * Rechnet einen Vorschlag für die offenen Plätze. Gespeichert wird nichts —
     * der Vorschlag liegt bis zum Übernehmen in der Sitzung.
     */
    public function vorschlag(Request $request, WrittenExamYearDate $writtenExamYearDate): RedirectResponse
    {
        $this->authorize('create', Supervision::class);

        $request->validate([
            'typen' => 'required|array|min:1',
            'typen.*' => ['string', Rule::in([
                AufsichtsplanService::RAUM, AufsichtsplanService::GANG, AufsichtsplanService::RESERVE, AufsichtsplanService::ZUSATZ,
            ])],
        ], ['typen.required' => 'Bitte ankreuzen, was verteilt werden soll.']);

        $tag = AufsichtsplanService::tagAus($writtenExamYearDate);
        $optionen = [
            'typen' => array_values((array) $request->input('typen')),
            'trotz_unterricht' => $request->boolean('trotz_unterricht'),
        ];
        $vorschlag = $this->verteilung->vorschlag($tag, $optionen);
        $ziel = redirect()->route('written-exams.supervisions.plan', $writtenExamYearDate);

        if ($vorschlag['offen'] === 0) {
            session()->forget(self::VORSCHLAG);

            return $ziel->with('success', 'Hier ist nichts zu verteilen: Alle ausgewählten Plätze sind schon besetzt.');
        }

        session([self::VORSCHLAG => $vorschlag + ['tag' => $tag->format('Y-m-d'), 'optionen' => $optionen]]);

        return $ziel;
    }

    /** Übernimmt den angezeigten Vorschlag. */
    public function vorschlagUebernehmen(WrittenExamYearDate $writtenExamYearDate): RedirectResponse
    {
        $this->authorize('create', Supervision::class);

        $tag = AufsichtsplanService::tagAus($writtenExamYearDate);
        $vorschlag = $this->gemerkterVorschlag($tag);
        $ziel = redirect()->route('written-exams.supervisions.plan', $writtenExamYearDate);

        if ($vorschlag === null) {
            return $ziel->with('error', 'Es liegt kein Vorschlag mehr vor. Bitte neu berechnen.');
        }

        $ergebnis = $this->verteilung->uebernehmen($tag, $vorschlag['eintraege'], $vorschlag['optionen']['trotz_unterricht']);
        session()->forget(self::VORSCHLAG);

        $text = $ergebnis['gespeichert'] === 1 ? '1 Aufsicht wurde eingetragen.' : $ergebnis['gespeichert'] . ' Aufsichten wurden eingetragen.';
        if ($ergebnis['uebergangen'] > 0) {
            $text .= ' ' . $ergebnis['uebergangen'] . ' nicht, weil sich der Plan inzwischen geändert hat.';
        }

        return $ziel->with($ergebnis['gespeichert'] > 0 ? 'success' : 'error', $text);
    }

    public function vorschlagVerwerfen(WrittenExamYearDate $writtenExamYearDate): RedirectResponse
    {
        $this->authorize('create', Supervision::class);
        session()->forget(self::VORSCHLAG);

        return redirect()->route('written-exams.supervisions.plan', $writtenExamYearDate)
            ->with('success', 'Vorschlag verworfen. Am Plan wurde nichts geändert.');
    }

    /** Nimmt eine übernommene Verteilung als Ganzes zurück. */
    public function verteilungZuruecknehmen(Request $request, WrittenExamYearDate $writtenExamYearDate): RedirectResponse
    {
        $this->authorize('delete', Supervision::class);
        $request->validate(['verteilung' => 'required|uuid']);

        $anzahl = $this->verteilung->zuruecknehmen(
            AufsichtsplanService::tagAus($writtenExamYearDate),
            (string) $request->input('verteilung')
        );

        return redirect()->route('written-exams.supervisions.plan', $writtenExamYearDate)->with(
            $anzahl > 0 ? 'success' : 'error',
            $anzahl > 0
                ? $anzahl . ' automatisch verteilte Aufsichten zurückgenommen. Von Hand eingeteilte sind geblieben.'
                : 'Diese Verteilung gibt es nicht mehr.'
        );
    }

    /**
     * Terminspezifischen Zusatz-Aufsichtstyp anlegen.
     */
    public function storeCentralType(Request $request, WrittenExamYearDate $writtenExamYearDate)
    {
        $this->authorize('create', \App\Models\Supervision::class);

        $request->validate([
            'name'  => 'required|string|max:100',
            'color' => 'required|string|in:orange,teal,pink,yellow,blue,purple',
        ]);

        $maxOrder = WrittenExamCentralSupervisionType::where('written_exam_year_date_id', $writtenExamYearDate->id)
            ->max('sort_order') ?? 0;

        WrittenExamCentralSupervisionType::create([
            'written_exam_year_date_id' => $writtenExamYearDate->id,
            'name'                      => $request->name,
            'color'                     => $request->color,
            'sort_order'                => $maxOrder + 1,
        ]);

        return back()->with('success', "Aufsichtsposition \"{$request->name}\" hinzugefügt.");
    }

    /**
     * Terminspezifischen Zusatz-Aufsichtstyp löschen.
     */
    public function destroyCentralType(WrittenExamYearDate $writtenExamYearDate, WrittenExamCentralSupervisionType $centralType)
    {
        $this->authorize('delete', \App\Models\Supervision::class);

        if ($centralType->written_exam_year_date_id !== $writtenExamYearDate->id) {
            abort(403);
        }

        $name = $centralType->name;
        Supervision::where('central_supervision_type_id', $centralType->id)->delete();
        $centralType->delete();

        return back()->with('success', "Aufsichtsposition \"{$name}\" entfernt.");
    }

    /**
     * Entfernt alle Aufsichten des Tages. Bis zur Abmeldung lassen sie sich
     * zurückholen, solange der Tag leer bleibt.
     */
    public function clear(WrittenExamYearDate $writtenExamYearDate): RedirectResponse
    {
        $this->authorize('delete', Supervision::class);

        $tag = AufsichtsplanService::tagAus($writtenExamYearDate);
        $zeilen = $this->verteilung->alleEntfernen($tag);
        $ziel = redirect()->route('written-exams.supervisions.plan', $writtenExamYearDate);

        if ($zeilen === []) {
            return $ziel->with('error', 'An diesem Tag ist niemand eingeteilt.');
        }

        session()->forget(self::VORSCHLAG);
        session([self::ENTFERNT => ['tag' => $tag->format('Y-m-d'), 'zeilen' => $zeilen]]);

        return $ziel->with('success', count($zeilen) === 1 ? '1 Aufsicht entfernt.' : count($zeilen) . ' Aufsichten entfernt.');
    }

    /** Holt die zuletzt mit clear() entfernten Aufsichten zurück. */
    public function entfernteZurueckholen(WrittenExamYearDate $writtenExamYearDate): RedirectResponse
    {
        $this->authorize('create', Supervision::class);

        $tag = AufsichtsplanService::tagAus($writtenExamYearDate);
        $zeilen = $this->entfernteAufsichten($tag);
        $ziel = redirect()->route('written-exams.supervisions.plan', $writtenExamYearDate);

        if ($zeilen === []) {
            return $ziel->with('error', 'Es gibt nichts mehr zurückzuholen.');
        }
        if ($this->anzahlAufsichten($tag) > 0) {
            return $ziel->with('error', 'An diesem Tag ist inzwischen wieder jemand eingeteilt. Es wurde nichts geändert.');
        }

        $ergebnis = $this->verteilung->alleZurueckholen($tag, $zeilen);
        session()->forget([self::ENTFERNT, self::VORSCHLAG]);

        $text = $ergebnis['gespeichert'] === 1 ? '1 Aufsicht ist wieder da.' : $ergebnis['gespeichert'] . ' Aufsichten sind wieder da.';
        if ($ergebnis['uebergangen'] > 0) {
            $text .= ' ' . $ergebnis['uebergangen'] . ' nicht, weil sich inzwischen etwas geändert hat.';
        }

        return $ziel->with($ergebnis['gespeichert'] > 0 ? 'success' : 'error', $text);
    }

    private const ENTFERNT = 'aufsichten_entfernt';

    /** @return list<array<string, mixed>> */
    private function entfernteAufsichten(\Carbon\CarbonInterface $tag): array
    {
        $entfernt = session(self::ENTFERNT);

        return is_array($entfernt) && ($entfernt['tag'] ?? null) === $tag->format('Y-m-d') ? $entfernt['zeilen'] : [];
    }

    private function anzahlAufsichten(\Carbon\CarbonInterface $tag): int
    {
        return Supervision::whereIn('written_exam_year_date_id', $this->plan->termine($tag)->pluck('id'))->count();
    }

    private const VORSCHLAG = 'aufsichtsvorschlag';

    /** @return array<string, mixed>|null */
    private function gemerkterVorschlag(\Carbon\CarbonInterface $tag): ?array
    {
        $vorschlag = session(self::VORSCHLAG);

        return is_array($vorschlag) && ($vorschlag['tag'] ?? null) === $tag->format('Y-m-d') ? $vorschlag : null;
    }

    private function lehrkraftZumKuerzel(?string $kuerzel): ?Teacher
    {
        $kuerzel = trim((string) $kuerzel);

        // Erst genau, dann in Großbuchstaben: Es gibt Schulen mit Kürzeln wie „Mü“.
        return Teacher::where('shortcode', $kuerzel)->first()
            ?? Teacher::where('shortcode', mb_strtoupper($kuerzel))->first();
    }

    /** Hat die Lehrkraft an diesem Tag zur selben Uhrzeit schon etwas anderes? */
    private function istGebunden(
        Teacher $teacher,
        WrittenExamYearDate $termin,
        ?WrittenExamSupervisionTimeSlot $slot,
        ?int $ausserAufsicht = null
    ): bool {
        $belegung = $this->plan->belegung(AufsichtsplanService::tagAus($termin))[$teacher->id] ?? [];

        return AufsichtsplanService::ueberschneidet(
            $belegung,
            $slot ? AufsichtsplanService::minuten($slot->start_time) : 0,
            $slot ? AufsichtsplanService::minuten($slot->end_time) : 24 * 60,
            $ausserAufsicht
        );
    }

    private function gehoertZumTag(Supervision $supervision, WrittenExamYearDate $termin): void
    {
        $dateIds = $this->plan->termine(AufsichtsplanService::tagAus($termin))->pluck('id');
        abort_unless($dateIds->contains($supervision->written_exam_year_date_id), 404);
    }

    /** Zurück zur selben Zeile des Plans statt an den Seitenanfang. */
    private function zurueck(Request $request): RedirectResponse
    {
        $anker = (string) $request->input('anker');

        return preg_match('/^[a-z]+(-\d+)?$/', $anker) === 1 ? back()->withFragment($anker) : back();
    }
}
