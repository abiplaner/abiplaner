<?php

namespace Tests\Tenant;

use App\Models\ExamScheduleEntry;
use App\Models\ExamSchedulePeriod;
use App\Models\SchoolEvent;
use App\Models\User;
use PHPUnit\Framework\Attributes\Test;

/**
 * Klausurplan: Ein mehrtägiger Schultermin (z. B. Musikprobentage) mit
 * Prüfungen im selben Zeitraum läuft als Kopfzeile über die Tage, die
 * Prüfungen stehen darunter in ihrer Tagesspalte – einheitlich mit den
 * mehrtägigen Prüfungsblöcken (20.12.2026).
 */
class KlausurplanSchulterminKopfzeileTest extends TenantTestCase
{
    private const JAHR = '2040/41';

    private User $planner;
    private ExamSchedulePeriod $period;

    protected function setUp(): void
    {
        parent::setUp();

        $school = $this->createTestSchool();
        $this->planner = User::factory()->create([
            'email' => 'planner-kopfzeile-9999@test.invalid',
            'role' => 'planner',
            'school_id' => $school->school_number,
        ]);
        $this->period = ExamSchedulePeriod::create([
            'name' => 'Q13/1', 'school_year' => self::JAHR,
            'start_date' => '2040-10-08', 'end_date' => '2041-01-25', 'is_active' => true,
        ]);
        // Mo 07.01.2041 – Fr 11.01.2041
        $this->termin('Probentage-Test', '2041-01-07', '2041-01-11');
    }

    private function termin(string $name, string $von, ?string $bis = null): void
    {
        SchoolEvent::create([
            'school_year' => self::JAHR, 'name' => $name, 'type' => 'veranstaltung',
            'start_date' => $von, 'end_date' => $bis, 'affected_grades' => ['Q13'],
        ]);
    }

    private function pruefung(string $kurs, string $datum, ?string $bis = null): void
    {
        ExamScheduleEntry::create([
            'exam_schedule_period_id' => $this->period->id,
            'course_codes' => $kurs, 'subject' => 'x',
            'exam_type' => $bis ? 'kolloquium' : 'schriftlich',
            'exam_date' => $datum, 'exam_end_date' => $bis,
            'start_period' => 3, 'end_period' => 4,
        ]);
    }

    private function seite(): \DOMXPath
    {
        $html = $this->actingAs($this->planner)
            ->get(route('timetable.exam-schedule', ['school_year' => self::JAHR, 'period' => 'Q13/1']))
            ->assertOk()->getContent();
        $this->assertStringStartsWith('%PDF', (string) $this
            ->get(route('timetable.exam-schedule.export-pdf', ['school_year' => self::JAHR, 'period' => 'Q13/1']))
            ->assertOk()->getContent());

        $dom = new \DOMDocument();
        @$dom->loadHTML('<?xml encoding="UTF-8">' . $html);

        return new \DOMXPath($dom);
    }

    /** Text der einzelnen Tageszelle (ohne die Kopfzeile). */
    private function tag(\DOMXPath $seite, string $datum): string
    {
        $zellen = $seite->query('//td[@data-date="' . $datum . '"][not(@colspan) or @colspan="1"]');
        $this->assertSame(1, $zellen->length, $datum);

        return $zellen->item(0)->textContent;
    }

    #[Test]
    public function pruefungen_stehen_unter_dem_termin_in_ihrer_tagesspalte(): void
    {
        $this->pruefung('2montag', '2041-01-07');
        $this->pruefung('2mittwoch', '2041-01-09');
        $this->termin('Einzelabend-Test', '2041-01-10');

        $seite = $this->seite();
        $kopf = $seite->query('//td[@data-date="2041-01-07"][@colspan="5"]');
        $this->assertSame(1, $kopf->length);
        $this->assertStringContainsString('Probentage-Test', $kopf->item(0)->textContent);
        $this->assertStringNotContainsString('2montag', $kopf->item(0)->textContent);

        $this->assertStringContainsString('2montag', $this->tag($seite, '2041-01-07'));
        $this->assertStringNotContainsString('2m', $this->tag($seite, '2041-01-08'));
        $this->assertStringContainsString('2mittwoch', $this->tag($seite, '2041-01-09'));
        $this->assertStringContainsString('Einzelabend-Test', $this->tag($seite, '2041-01-10'));
        $this->assertStringNotContainsString('Probentage-Test', $this->tag($seite, '2041-01-10'));
    }

    #[Test]
    public function ohne_pruefung_bleibt_der_termin_einzeilig(): void
    {
        $seite = $this->seite();
        $this->assertSame(1, $seite->query('//td[@data-date="2041-01-07"][@colspan="5"]')->length);
        $this->assertSame(0, $seite->query('//td[@rowspan="2"]')->length);
    }

    #[Test]
    public function kuerzerer_pruefungsblock_verdeckt_keine_pruefung_am_rest_des_termins(): void
    {
        $this->pruefung('2block', '2041-01-07', '2041-01-09');
        $this->pruefung('2donnerstag', '2041-01-10');

        $seite = $this->seite();
        $block = $seite->query('//td[@data-date="2041-01-07"][@colspan="3"]');
        $this->assertSame(1, $block->length);
        $this->assertStringContainsString('2block', $block->item(0)->textContent);
        $this->assertStringContainsString('2donnerstag', $this->tag($seite, '2041-01-10'));
    }
}
