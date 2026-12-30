<?php

namespace Tests\Tenant;

use App\Models\ExamPeriod;
use App\Models\Supervision;
use App\Models\Teacher;
use App\Models\TeacherUnavailability;
use App\Models\TimetableEntry;
use App\Models\User;
use App\Models\WrittenExamSupervisionTimeSlot;
use App\Models\WrittenExamYearDate;
use App\Services\AufsichtsplanService;
use App\Services\AufsichtsverteilungService;
use Carbon\Carbon;
use PHPUnit\Framework\Attributes\Test;

/**
 * Übersicht, Planung und automatische Verteilung der schriftlichen Aufsichten.
 *
 * Ausfuehren:
 * docker compose exec abiplaner_app php vendor/bin/phpunit --filter SchriftlicheAufsichten
 */
class SchriftlicheAufsichtenTest extends TenantTestCase
{
    use MitTestschule;

    private const TAG = '2027-04-27'; // Deutsch eA

    private const ALLES = [AufsichtsplanService::RAUM, AufsichtsplanService::GANG, AufsichtsplanService::RESERVE, AufsichtsplanService::ZUSATZ];

    private User $planer;

    private WrittenExamYearDate $termin;

    private AufsichtsplanService $plan;

    private AufsichtsverteilungService $verteilung;

    protected function setUp(): void
    {
        parent::setUp();

        $schule = $this->createTestSchool();
        $this->seedTestschule();
        $this->planer = User::factory()->create(['role' => 'planner', 'school_id' => $schule->school_number]);
        $this->termin = WrittenExamYearDate::whereDate('exam_date', self::TAG)->firstOrFail();
        $this->plan = app(AufsichtsplanService::class);
        $this->verteilung = app(AufsichtsverteilungService::class);
    }

    #[Test]
    public function die_uebersicht_zeigt_nur_das_gewaehlte_jahr_in_zeitlicher_folge(): void
    {
        $antwort = $this->actingAs($this->planer)->get(route('written-exams.supervisions.index'))->assertOk();

        $tage = $antwort->viewData('tage')->keys()->all();
        $sortiert = $tage;
        sort($sortiert);

        $this->assertNotEmpty($tage);
        $this->assertSame($sortiert, $tage);
        $this->assertSame(['2027'], array_values(array_unique(array_map(fn ($t) => substr($t, 0, 4), $tage))));
    }

    #[Test]
    public function die_verteilung_besetzt_offene_plaetze_ohne_doppelte_und_ohne_unterricht(): void
    {
        $this->assertGreaterThan(20, $this->verteilen());

        $plaetze = $this->plan->plaetze($this->tag());
        foreach ($plaetze as $platz) {
            $this->assertLessThanOrEqual($platz['soll'], $platz['ist'], $platz['schluessel']);
        }

        foreach ($this->plan->belegung($this->tag()) as $lehrkraft => $zeiten) {
            usort($zeiten, fn ($a, $b) => $a['von'] <=> $b['von']);
            for ($i = 1; $i < count($zeiten); $i++) {
                $this->assertGreaterThanOrEqual($zeiten[$i - 1]['bis'], $zeiten[$i]['von'], "Lehrkraft $lehrkraft doppelt");
            }
        }

        // Unabhängig nachgerechnet: niemand hat zugleich anderen Unterricht.
        $stunden = \App\Models\SchoolPeriod::where('is_break', false)->whereNotNull('period_number')->get()->keyBy('period_number');
        foreach (Supervision::with('writtenExamSupervisionTimeSlot')->whereNotNull('verteilung_id')->get() as $aufsicht) {
            $slot = $aufsicht->writtenExamSupervisionTimeSlot;
            $unterricht = TimetableEntry::where('teacher_id', $aufsicht->teacher_id)
                ->where('day_of_week', $this->tag()->dayOfWeekIso)
                ->whereNotIn('class_name', ['Q13', 'BER'])
                ->get()
                ->filter(fn ($e) => $stunden[$e->period]->start_time->format('H:i:s') < $slot->end_time
                    && $stunden[$e->period]->end_time->format('H:i:s') > $slot->start_time);
            $this->assertCount(0, $unterricht, 'Lehrkraft ' . $aufsicht->teacher_id . ' hat Unterricht.');
        }
    }

    #[Test]
    public function ein_zweiter_lauf_verdoppelt_nichts_und_vorhandenes_bleibt(): void
    {
        $platz = $this->plan->plaetze($this->tag())->firstWhere('typ', AufsichtsplanService::RAUM);
        $vonHand = $this->vonHand(Teacher::active()->orderBy('id')->first(), $platz);

        $this->verteilen();
        $anzahl = Supervision::count();

        $this->assertSame($vonHand->teacher_id, $vonHand->fresh()->teacher_id);
        $this->assertNull($vonHand->fresh()->verteilung_id);

        $this->verteilen();
        $zweiter = $this->verteilung->vorschlag($this->tag(), ['typen' => self::ALLES, 'trotz_unterricht' => false]);

        $this->assertSame([], $zweiter['eintraege']);
        $this->assertSame($anzahl, Supervision::count());
    }

    #[Test]
    public function abwesende_und_gesperrte_werden_nicht_eingeteilt(): void
    {
        $vorher = $this->vorschlag();
        [$ganz, $halb, $gesperrt] = array_values(array_unique(array_column($vorher['eintraege'], 'lehrkraft_id')));

        TeacherUnavailability::create(['exam_period_id' => ExamPeriod::where('year', 2027)->value('id'), 'teacher_id' => $ganz, 'date' => self::TAG, 'all_day' => true]);
        TeacherUnavailability::create(['exam_period_id' => ExamPeriod::where('year', 2027)->value('id'), 'teacher_id' => $halb, 'date' => self::TAG, 'all_day' => false, 'time_from' => '07:00', 'time_to' => '11:00']);
        Teacher::whereKey($gesperrt)->update(['is_available_for_supervision' => false]);

        $plaetze = $this->plan->plaetze($this->tag())->keyBy('schluessel');
        foreach ($this->vorschlag()['eintraege'] as $eintrag) {
            $this->assertNotSame($ganz, $eintrag['lehrkraft_id']);
            $this->assertNotSame($gesperrt, $eintrag['lehrkraft_id']);
            if ($eintrag['lehrkraft_id'] === $halb) {
                $this->assertGreaterThanOrEqual(11 * 60, $plaetze[$eintrag['schluessel']]['von']);
            }
        }
    }

    #[Test]
    public function die_belastung_bleibt_ueber_mehrere_tage_ausgeglichen(): void
    {
        TimetableEntry::query()->delete();
        Teacher::query()->update(['hours' => 23, 'title' => 'Studienrat']);

        $this->verteilen();
        $this->verteilen(Carbon::parse('2027-05-05'));

        $anzahlen = Supervision::selectRaw('teacher_id, COUNT(*) as n')->groupBy('teacher_id')->pluck('n');
        $this->assertLessThanOrEqual(1, $anzahlen->max() - $anzahlen->min());
    }

    #[Test]
    public function luecken_nennen_den_grund_und_die_reserve_bleibt_zuerst_leer(): void
    {
        $behalten = Teacher::active()->where('shortcode', '!=', 'EXTERN')->orderBy('id')->limit(2)->pluck('id');
        Teacher::whereNotIn('id', $behalten)->update(['is_available_for_supervision' => false]);
        TimetableEntry::query()->delete();

        $vorschlag = $this->vorschlag();
        $plaetze = $this->plan->plaetze($this->tag())->keyBy('schluessel');

        $this->assertNotEmpty($vorschlag['eintraege']);
        foreach ($vorschlag['eintraege'] as $eintrag) {
            $this->assertSame(AufsichtsplanService::RAUM, $plaetze[$eintrag['schluessel']]['typ']);
        }
        $this->assertStringContainsString('2 schon eingeteilt', $vorschlag['luecken'][0]['gruende']);
        $this->assertSame($vorschlag['offen'], count($vorschlag['eintraege']) + array_sum(array_column($vorschlag['luecken'], 'fehlen')));
    }

    #[Test]
    public function vorschau_uebernehmen_und_zuruecknehmen(): void
    {
        $seite = route('written-exams.supervisions.plan', $this->termin);
        $platz = $this->plan->plaetze($this->tag())->firstWhere('typ', AufsichtsplanService::GANG);
        $vonHand = $this->vonHand(Teacher::active()->orderBy('id')->first(), $platz);

        $this->actingAs($this->planer)->post(route('written-exams.supervisions.vorschlag', $this->termin), ['typen' => self::ALLES])
            ->assertRedirect($seite);
        $this->assertSame(1, Supervision::count(), 'Die Vorschau speichert nichts.');
        $this->get($seite)->assertOk()->assertSee('noch nicht gespeichert')->assertSee('Übernehmen');

        // Zwischen Vorschau und Übernehmen fällt jemand aus.
        $erste = session('aufsichtsvorschlag')['eintraege'][0]['lehrkraft_id'];
        TeacherUnavailability::create(['exam_period_id' => ExamPeriod::where('year', 2027)->value('id'), 'teacher_id' => $erste, 'date' => self::TAG, 'all_day' => true]);

        $this->post(route('written-exams.supervisions.vorschlag.uebernehmen', $this->termin))->assertRedirect($seite);
        $this->assertSame(0, Supervision::where('teacher_id', $erste)->whereNotNull('verteilung_id')->count());
        $this->assertGreaterThan(1, Supervision::count());

        // Wer von Hand ersetzt wurde, bleibt beim Zurücknehmen stehen.
        $automatisch = Supervision::whereNotNull('verteilung_id')->first();
        $ersatz = $this->freieLehrkraft($automatisch);
        $this->patch(route('written-exams.supervisions.replace-teacher', [$this->termin, $automatisch]), ['kuerzel' => $ersatz->shortcode])
            ->assertSessionHasNoErrors();
        $this->assertSame($ersatz->id, $automatisch->fresh()->teacher_id);

        $letzte = $this->verteilung->letzte($this->tag());
        $this->post(route('written-exams.supervisions.verteilung.zuruecknehmen', $this->termin), ['verteilung' => $letzte['id']]);

        $this->assertEqualsCanonicalizing([$vonHand->id, $automatisch->id], Supervision::pluck('id')->all());
    }

    #[Test]
    public function einteilen_weist_dieselbe_uhrzeit_auch_im_anderen_raster_ab(): void
    {
        [$raum] = $this->plan->plaetze($this->tag())->where('typ', AufsichtsplanService::RAUM)->values();
        $lehrkraft = Teacher::active()->where('shortcode', '!=', 'EXTERN')->orderBy('id')->first();
        $this->vonHand($lehrkraft, $raum);

        $anderes = WrittenExamSupervisionTimeSlot::where('written_exam_supervision_grid_id', '!=', $raum['slot']->written_exam_supervision_grid_id)
            ->where('start_time', '<', $raum['slot']->end_time)->where('end_time', '>', $raum['slot']->start_time)->firstOrFail();

        $this->actingAs($this->planer)->post(route('written-exams.supervisions.assign-teacher', $this->termin), [
            'kuerzel' => $lehrkraft->shortcode,
            'supervision_type' => 'corridor',
            'written_exam_supervision_time_slot_id' => $anderes->id,
        ])->assertSessionHasErrors('kuerzel');

        $this->assertSame(1, Supervision::count());
    }

    #[Test]
    public function die_zahl_der_aufsichten_gilt_fuer_den_ganzen_raum(): void
    {
        $raum = $this->plan->plaetze($this->tag())->firstWhere('typ', AufsichtsplanService::RAUM);

        $this->actingAs($this->planer)->post(
            route('written-exams.supervisions.set-required', [$this->termin, $raum['zuordnung_id']]),
            ['required_supervisors' => 1]
        )->assertSessionHas('success');

        $this->assertSame(1, $this->plan->plaetze($this->tag())->firstWhere('raum_id', $raum['raum_id'])['soll']);
    }

    #[Test]
    public function eine_aufsicht_eines_anderen_tages_ist_hier_nicht_erreichbar(): void
    {
        $raum = $this->plan->plaetze($this->tag())->firstWhere('typ', AufsichtsplanService::RAUM);
        $aufsicht = $this->vonHand(Teacher::active()->orderBy('id')->first(), $raum);
        $fremd = WrittenExamYearDate::whereDate('exam_date', '2027-05-05')->firstOrFail();

        $this->actingAs($this->planer)
            ->delete(route('written-exams.supervisions.unassign-teacher', [$fremd, $aufsicht]))
            ->assertNotFound();
        $this->assertModelExists($aufsicht);
    }

    private function tag(): Carbon
    {
        return Carbon::parse(self::TAG);
    }

    /** @return array<string, mixed> */
    private function vorschlag(?Carbon $tag = null): array
    {
        return $this->verteilung->vorschlag($tag ?? $this->tag(), ['typen' => self::ALLES, 'trotz_unterricht' => false]);
    }

    private function verteilen(?Carbon $tag = null): int
    {
        $tag ??= $this->tag();

        return $this->verteilung->uebernehmen($tag, $this->vorschlag($tag)['eintraege'], false)['gespeichert'];
    }

    /** @param array<string, mixed> $platz */
    private function vonHand(Teacher $lehrkraft, array $platz): Supervision
    {
        return Supervision::create([
            'teacher_id' => $lehrkraft->id,
            'room_id' => $platz['raum_id'],
            'supervision_type' => $platz['typ'],
            'written_exam_assignment_id' => $platz['zuordnung_id'],
            'written_exam_year_date_id' => $platz['termin_id'],
            'written_exam_supervision_time_slot_id' => $platz['slot']?->id,
        ]);
    }

    private function freieLehrkraft(Supervision $aufsicht): Teacher
    {
        $slot = $aufsicht->writtenExamSupervisionTimeSlot;
        $belegung = $this->plan->belegung($this->tag());

        return Teacher::active()->where('shortcode', '!=', 'EXTERN')->get()->first(
            fn ($l) => !AufsichtsplanService::ueberschneidet(
                $belegung[$l->id] ?? [],
                AufsichtsplanService::minuten($slot->start_time),
                AufsichtsplanService::minuten($slot->end_time)
            )
        );
    }
}
