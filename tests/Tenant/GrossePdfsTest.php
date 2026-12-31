<?php

namespace Tests\Tenant;

use App\Models\ExamAssignment;
use App\Models\ExamPeriod;
use App\Models\User;
use App\Models\StudentExam;
use App\Models\TimeSlot;
use App\Services\CurrentExamPeriodService;
use App\Support\PdfInPortionen;
use App\Support\PdfStand;
use Illuminate\Support\Facades\Auth;
use PHPUnit\Framework\Attributes\Test;

/**
 * Große PDFs entstehen in Portionen (31.12.2026): 200 Niederschriften in einem
 * Stück brauchten über 1 GB Speicher und endeten auf dem Schulserver mit 500.
 */
class GrossePdfsTest extends TenantTestCase
{
    use MitTestschule;

    private User $planer;

    protected function setUp(): void
    {
        parent::setUp();

        $schule = $this->createTestSchool();
        $this->seedTestschule();
        $this->planer = User::factory()->create(['role' => 'planner', 'school_id' => $schule->school_number]);
        $this->actingAs($this->planer);
    }

    #[Test]
    public function portionen_ergeben_dieselben_seiten_in_derselben_reihenfolge(): void
    {
        $pages = [];
        foreach (range(1, 7) as $nummer) {
            $pages[] = ['date' => now(), 'week' => 1, 'room' => new \App\Models\Room(['room_number' => 'R' . $nummer]),
                'prepRooms' => collect(), 'waitRooms' => collect(), 'slots' => collect()];
        }
        $daten = ['examPeriod' => new ExamPeriod(['name' => 'Probe']), 'school' => null];
        $this->travelTo(now()->startOfMinute());

        $amStueck = $this->seiten(PdfInPortionen::erzeugen('exports.exam-room-day-schedule-pdf', 'pages', $pages, $daten, 100));
        $portionen = $this->seiten(PdfInPortionen::erzeugen('exports.exam-room-day-schedule-pdf', 'pages', $pages, $daten, 3));

        $this->assertCount(7, $amStueck);
        $this->assertSame($amStueck, $portionen);
        $this->assertCount(7, array_unique($portionen));
    }

    #[Test]
    public function jede_niederschrift_hat_zwei_seiten_und_der_stand_ist_abfragbar(): void
    {
        $zeitraum = app(CurrentExamPeriodService::class)->currentOrFail();
        $slot = TimeSlot::query()->where('exam_period_id', $zeitraum->id)->firstOrFail();
        $ids = StudentExam::query()->where('exam_type', 'oral')
            ->whereHas('student', fn ($q) => $q->where('exam_period_id', $zeitraum->id))
            ->limit(9)->get()
            ->map(fn (StudentExam $p) => ExamAssignment::query()->updateOrCreate(['student_exam_id' => $p->id], ['time_slot_id' => $slot->id])->id);
        $this->assertCount(9, $ids);
        $kennung = 'probe-kennung-1';

        $antwort = $this->get(route('planning.export-niederschrift-pdf', [
            $zeitraum, 'ids' => $ids->implode(','), PdfStand::PARAMETER => $kennung,
        ]))->assertOk()->assertDownload();

        $this->assertCount(18, $this->seiten((string) $antwort->getContent()));
        $this->get(route('pdf-stand', $kennung))->assertOk()
            ->assertExactJson(['fertig' => 9, 'gesamt' => 9, 'ende' => 'fertig']);
    }

    #[Test]
    public function ein_gescheiterter_export_meldet_das(): void
    {
        $zeitraum = app(CurrentExamPeriodService::class)->currentOrFail();

        $this->get(route('planning.export-niederschrift-pdf', [$zeitraum, 'ids' => '999999', PdfStand::PARAMETER => 'probe-kennung-2']))
            ->assertRedirect();
        $this->get(route('pdf-stand', 'probe-kennung-2'))->assertJsonPath('ende', 'fehler');
    }

    #[Test]
    public function den_stand_sieht_nur_wer_das_pdf_angefordert_hat(): void
    {
        PdfStand::beginn('probe-kennung-3');
        PdfStand::ende('probe-kennung-3', true);
        $this->assertSame('fertig', PdfStand::lesen('probe-kennung-3')['ende']);

        Auth::login(User::factory()->create(['school_id' => $this->planer->school_id]));
        $this->assertNull(PdfStand::lesen('probe-kennung-3')['ende']);
    }

    /** @return list<string> Inhalt der Seiten in der Reihenfolge des Dokuments */
    private function seiten(string $pdf): array
    {
        $this->assertStringStartsWith('%PDF', $pdf);
        preg_match('~/Kids \[([^\]]*)\]~', $pdf, $kinder);
        preg_match_all('~(\d+) 0 R~', $kinder[1] ?? '', $nummern);
        preg_match_all('~^(\d+) 0 obj\r?\n(.*?)\r?\nendobj~ms', $pdf, $objekte);
        $nach = array_combine($objekte[1], $objekte[2]);

        return array_map(function (string $nr) use ($nach): string {
            preg_match('~/Contents (\d+) 0 R~', $nach[$nr], $inhalt);
            preg_match('~stream\r?\n(.*)\r?\nendstream~s', $nach[$inhalt[1]], $strom);

            return (string) (@gzuncompress($strom[1]) ?: $strom[1]);
        }, $nummern[1]);
    }
}
