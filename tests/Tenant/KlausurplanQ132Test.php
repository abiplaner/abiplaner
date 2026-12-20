<?php

namespace Tests\Tenant;

use App\Models\CourseTrack;
use App\Models\ExamScheduleEntry;
use App\Models\ExamSchedulePeriod;
use App\Models\User;
use App\Support\KlausurRegelQ132;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;

/**
 * Klausurenplan in 13/2 (Wilfried, 20.12.2026): Nur Deutsch, Mathematik und
 * die Leistungsfächer schreiben eine Klausur, alle anderen Kurse eine
 * Kurzarbeit. In Mathematik wird zusätzlich die Kurzarbeit geplant.
 */
class KlausurplanQ132Test extends TenantTestCase
{
    private const JAHR = '2040/41';

    private User $planner;
    private ExamSchedulePeriod $period;

    protected function setUp(): void
    {
        parent::setUp();

        $school = $this->createTestSchool();
        $this->planner = User::factory()->create([
            'email' => 'planner-q132-9999@test.invalid',
            'role' => 'planner',
            'school_id' => $school->school_number,
        ]);
        $this->period = $this->zeitraum('Q13/2', '2041-01-28', '2041-04-12');
    }

    private function zeitraum(string $name, string $von, string $bis): ExamSchedulePeriod
    {
        return ExamSchedulePeriod::create([
            'name' => $name, 'school_year' => self::JAHR,
            'start_date' => $von, 'end_date' => $bis, 'is_active' => true,
        ]);
    }

    /** @param list<string> $kurse */
    private function schiene(string $name, array $kurse): CourseTrack
    {
        return CourseTrack::create([
            'school_year' => self::JAHR, 'grade' => 'Q13', 'name' => $name,
            'course_codes' => $kurse,
            'time_slots' => [['day_short' => 'Mi', 'periods' => [3, 4]]],
        ]);
    }

    private function eintragen(CourseTrack $schiene, string $datum, string $art, ?ExamSchedulePeriod $zeitraum = null): TestResponse
    {
        return $this->actingAs($this->planner)->postJson(route('timetable.exam-schedule.assign-track'), [
            'period_id' => ($zeitraum ?? $this->period)->id,
            'track' => [
                'courses' => $schiene->course_codes,
                'number' => $schiene->id,
                'period' => 3,
                'day_period_ranges' => [3 => ['start' => 3, 'end' => 4]],
                'all_time_slots' => 'Mi 3./4',
            ],
            'exam_date' => $datum,
            'exam_type' => $art,
            'is_conflict' => false,
        ]);
    }

    private function seite(): TestResponse
    {
        return $this->actingAs($this->planner)
            ->get(route('timetable.exam-schedule', ['school_year' => self::JAHR, 'period' => 'Q13/2']))
            ->assertOk();
    }

    /** @return array<string, mixed>|null */
    private function offen(string $name): ?array
    {
        $tracks = $this->seite()->viewData('courseTracks')->get('Q13')['all']['tracks'] ?? collect();

        return $tracks->firstWhere('name', $name)['offen'] ?? null;
    }

    #[Test]
    public function regel_erkennt_die_kurse_des_echten_plans(): void
    {
        foreach (['2d1', '2m4', '2m-cas5', '2m-cas5_1M_C', '2PuG-L', '2E-L1', '2Smw-L', '2Ku-L'] as $kurs) {
            $this->assertTrue(KlausurRegelQ132::schreibtKlausur($kurs), $kurs);
        }
        foreach (['2mu1', '2dsp1', '2geo1', '2e1', '3l1', '3inf1', '2ort1', '2psy1'] as $kurs) {
            $this->assertFalse(KlausurRegelQ132::schreibtKlausur($kurs), $kurs);
            $this->assertTrue(KlausurRegelQ132::schreibtKurzarbeit($kurs), $kurs);
        }
        $this->assertTrue(KlausurRegelQ132::schreibtKurzarbeit('2m-cas5'));
        $this->assertFalse(KlausurRegelQ132::schreibtKurzarbeit('2d1'));
        $this->assertFalse(KlausurRegelQ132::schreibtKurzarbeit('2PuG-L'));
    }

    #[Test]
    public function gemischte_schiene_wird_in_klausur_und_kurzarbeit_aufgeteilt(): void
    {
        $schiene = $this->schiene('PuG-Test', ['2geo1', '2PuG-L', '2wr1']);
        $this->assertSame(['schriftlich' => ['2PuG-L'], 'kurzarbeit' => ['2geo1', '2wr1']], $this->offen('PuG-Test'));

        $this->eintragen($schiene, '2041-02-06', 'nach_regel')->assertOk();

        $this->assertSame(['2PuG-L'], ExamScheduleEntry::where('exam_type', 'schriftlich')->sole()->course_codes);
        $this->assertSame(['2geo1', '2wr1'], ExamScheduleEntry::where('exam_type', 'kurzarbeit')->sole()->course_codes);
        $this->assertNull($this->offen('PuG-Test'), 'fertig verplant, nicht mehr in der Seitenleiste');
    }

    #[Test]
    public function teile_lassen_sich_einzeln_eintragen(): void
    {
        $schiene = $this->schiene('NW-Test', ['2B-L', '2b3']);
        $this->eintragen($schiene, '2041-02-06', 'schriftlich')->assertOk();
        $this->assertSame(['schriftlich' => [], 'kurzarbeit' => ['2b3']], $this->offen('NW-Test'));

        // Nichts Halbes: Das LF ist schon verplant, also entsteht auch keine Kurzarbeit
        $this->eintragen($schiene, '2041-02-13', 'nach_regel')->assertStatus(409);
        $this->assertSame(1, ExamScheduleEntry::count());

        $this->eintragen($schiene, '2041-02-13', 'kurzarbeit')->assertOk();
        $this->assertNull($this->offen('NW-Test'));
    }

    #[Test]
    public function mathematik_braucht_klausur_und_kurzarbeit(): void
    {
        $schiene = $this->schiene('Mathe-Test', ['2m1', '2m-cas5']);
        $this->eintragen($schiene, '2041-02-27', 'schriftlich')->assertOk();
        $this->assertSame(['schriftlich' => [], 'kurzarbeit' => ['2m1', '2m-cas5']], $this->offen('Mathe-Test'));

        $this->eintragen($schiene, '2041-02-27', 'kurzarbeit')->assertStatus(409);
        $this->eintragen($schiene, '2041-03-20', 'kurzarbeit')->assertOk();
        $this->assertNull($this->offen('Mathe-Test'));
    }

    #[Test]
    public function falsche_art_wird_abgelehnt(): void
    {
        $this->eintragen($this->schiene('Reli-Test', ['2k1', '2ev1']), '2041-02-06', 'schriftlich')->assertStatus(422);
        $this->eintragen($this->schiene('Deutsch-Test', ['2d1', '2d2']), '2041-02-06', 'kurzarbeit')->assertStatus(422);
        $this->assertSame(0, ExamScheduleEntry::count());
    }

    #[Test]
    public function muendliche_pruefung_erledigt_die_schiene(): void
    {
        $this->eintragen($this->schiene('Mdl-Test', ['3ins1', '3voc1']), '2041-03-13', 'kolloquium')->assertOk();

        $this->assertSame(['3ins1', '3voc1'], ExamScheduleEntry::sole()->course_codes);
        $this->assertNull($this->offen('Mdl-Test'));
    }

    #[Test]
    public function andere_halbjahre_bleiben_unveraendert(): void
    {
        $q131 = $this->zeitraum('Q13/1', '2040-10-08', '2041-01-25');
        $schiene = $this->schiene('PuG-Test', ['2geo1', '2PuG-L']);

        $this->eintragen($schiene, '2040-11-14', 'nach_regel', $q131)->assertStatus(422);
        $this->eintragen($schiene, '2040-11-14', 'schriftlich', $q131)->assertOk();
        $this->assertSame(['2geo1', '2PuG-L'], ExamScheduleEntry::sole()->course_codes);
    }

    #[Test]
    public function seite_und_pdf_zeigen_klausur_und_kurzarbeit(): void
    {
        $this->schiene('Deutsch-Test', ['2d1']);
        $schiene = $this->schiene('PuG-Test', ['2geo1', '2PuG-L']);
        $this->eintragen($schiene, '2041-02-06', 'nach_regel')->assertOk();

        $seite = $this->seite()->assertSee('Klausur- und Kurzarbeitenplan')->assertSee('value="nach_regel"', false);
        $this->assertSame(['PuG-Test'], $seite->viewData('kurzarbeitSchienen')->pluck('name')->all());

        $pdf = $this->get(route('timetable.exam-schedule.export-pdf', ['school_year' => self::JAHR, 'period' => 'Q13/2']))->assertOk();
        $this->assertStringStartsWith('%PDF', $pdf->getContent());
        if ($ziel = getenv('Q132_PDF')) {
            file_put_contents($ziel, $pdf->getContent());
            file_put_contents($ziel . '.html', $seite->getContent());
        }
    }
}
