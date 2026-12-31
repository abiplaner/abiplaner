<?php

namespace Tests\Tenant;

use App\Models\ExamAssignment;
use App\Models\ExamPeriod;
use App\Models\ExternalApplicant;
use App\Models\ExternalExamSubject;
use App\Models\OralExamDayRoom;
use App\Models\Room;
use App\Models\StudentExam;
use App\Models\Subject;
use App\Models\Teacher;
use App\Models\TimeSlot;
use App\Models\User;
use App\Services\CurrentExamPeriodService;
use App\Services\ExternalApplicantStudentExamService;
use App\Services\ValidationService;
use Barryvdh\DomPDF\Facade\Pdf;
use PHPUnit\Framework\Attributes\Test;

/** Externe Bewerber im Kolloquium: Beisitzer, Belegung, Niederschrift, Matrix. */
class ExterneImKolloquiumTest extends TenantTestCase
{
    use MitTestschule;

    private ExamPeriod $zeitraum;

    private ExternalApplicant $bewerber;

    private StudentExam $pruefung;

    private Teacher $pruefer;

    private Teacher $beisitzer;

    protected function setUp(): void
    {
        parent::setUp();

        $schule = $this->createTestSchool();
        $this->seedTestschule();
        $this->actingAs(User::factory()->create(['role' => 'planner', 'school_id' => $schule->school_number]));
        $this->zeitraum = app(CurrentExamPeriodService::class)->currentOrFail();

        $fach = Subject::where('code', 'G')->firstOrFail();
        $this->pruefer = $this->lehrkraft('XPR', $fach);
        $this->beisitzer = $this->lehrkraft('XBE', $fach);
        $this->bewerber = ExternalApplicant::factory()->forExamPeriod($this->zeitraum)
            ->create(['first_name' => 'Franzi', 'last_name' => 'Externmann']);
        ExternalExamSubject::create([
            'external_applicant_id' => $this->bewerber->id, 'subject_id' => $fach->id,
            'exam_part' => 'part2_oral', 'subject_number' => 1, 'examiner_id' => $this->pruefer->id,
        ]);
        app(ExternalApplicantStudentExamService::class)->generateStudentExams($this->bewerber);
        $this->pruefung = StudentExam::query()->where('examiner_id', $this->pruefer->id)->firstOrFail();
    }

    private function lehrkraft(string $kuerzel, Subject $fach): Teacher
    {
        $lehrkraft = Teacher::create(['shortcode' => $kuerzel, 'firstname' => 'Test', 'lastname' => 'Kraft' . $kuerzel, 'is_active' => true]);
        $lehrkraft->subjects()->attach($fach->id);

        return $lehrkraft;
    }

    private function eintragen(?Teacher $lehrkraft): \Illuminate\Testing\TestResponse
    {
        return $this->postJson(route('student-exams.assign-assessor', $this->pruefung), ['assessor_id' => $lehrkraft?->id]);
    }

    private function termin(StudentExam $pruefung, ?TimeSlot $slot, array $frei = []): ExamAssignment
    {
        return ExamAssignment::updateOrCreate(['student_exam_id' => $pruefung->id], $frei + [
            'time_slot_id' => $slot?->id, 'exam_room_id' => Room::query()->value('id'),
            'exam_week' => $slot !== null ? 1 : ExamAssignment::WOCHE_VORGEZOGEN, 'status' => 'planned',
        ]);
    }

    private function slot(): TimeSlot
    {
        return TimeSlot::where('exam_period_id', $this->zeitraum->id)->orderBy('date')->firstOrFail();
    }

    private function eigenePruefung(): StudentExam
    {
        return StudentExam::where('exam_type', 'oral')->whereNotNull('course_id')
            ->whereHas('student', fn ($q) => $q->where('exam_period_id', $this->zeitraum->id))->firstOrFail();
    }

    #[Test]
    public function beisitzer_laesst_sich_unter_kurse_eintragen_und_bleibt_beim_speichern_der_faecher(): void
    {
        $this->get(route('courses.index'))->assertOk()
            ->assertSee('Beisitzer für externe Bewerber')
            ->assertSee('Externmann, Franzi')
            ->assertSee(route('student-exams.assign-assessor', $this->pruefung));

        $this->eintragen($this->beisitzer)->assertOk()->assertJson(['success' => true]);
        app(ExternalApplicantStudentExamService::class)->generateStudentExams($this->bewerber);
        $this->assertSame($this->beisitzer->id, $this->pruefung->refresh()->assessor_id);

        // Wird der Beisitzer in der Fächerwahl zum Prüfer, fällt er als Beisitzer weg.
        ExternalExamSubject::where('external_applicant_id', $this->bewerber->id)->update(['examiner_id' => $this->beisitzer->id]);
        app(ExternalApplicantStudentExamService::class)->generateStudentExams($this->bewerber->fresh());
        $this->assertNull($this->pruefung->refresh()->assessor_id);
    }

    #[Test]
    public function der_pruefer_kann_nicht_zugleich_beisitzer_sein(): void
    {
        $this->eintragen($this->pruefer)->assertStatus(422)->assertJsonPath('message', 'XPR ist in dieser Prüfung schon Prüfer.');
        $this->assertNull($this->pruefung->refresh()->assessor_id);
    }

    #[Test]
    public function belegte_lehrkraefte_werden_abgelehnt(): void
    {
        $eigene = $this->eigenePruefung();
        $eigene->update(['examiner_id' => $this->beisitzer->id]);
        $this->termin($eigene, $this->slot());
        $this->termin($this->pruefung, $this->slot());

        $this->eintragen($this->beisitzer)->assertStatus(422)->assertJsonPath('success', false);

        // Abgesagte Termine belegen niemanden.
        ExamAssignment::where('student_exam_id', $eigene->id)->update(['status' => 'cancelled']);
        $this->eintragen($this->beisitzer)->assertOk();
    }

    #[Test]
    public function auch_vorgezogene_pruefungen_belegen_eine_lehrkraft(): void
    {
        $andere = StudentExam::externalApplicants()->where('exam_type', 'oral')->where('id', '!=', $this->pruefung->id)->first()
            ?? $this->eigenePruefung();
        $andere->update(['assessor_id' => $this->beisitzer->id]);
        $this->termin($andere, null, ['free_date' => '2027-04-12', 'free_time_start' => '09:00', 'free_time_end' => '09:30']);

        $this->termin($this->pruefung, null, ['free_date' => '2027-04-12', 'free_time_start' => '09:15', 'free_time_end' => '09:45']);
        $this->eintragen($this->beisitzer)->assertStatus(422);

        $this->termin($this->pruefung, null, ['free_date' => '2027-04-12', 'free_time_start' => '09:30', 'free_time_end' => '10:00']);
        $this->eintragen($this->beisitzer)->assertOk();
    }

    #[Test]
    public function planung_pruefen_meldet_doppelte_beisitzer_mit_externen(): void
    {
        $eigene = $this->eigenePruefung();
        foreach ([$eigene, $this->pruefung] as $pruefung) {
            $pruefung->update(['assessor_id' => $this->beisitzer->id]);
            $this->termin($pruefung, $this->slot());
        }

        $ergebnis = json_encode(app(ValidationService::class)->validateExamPeriod($this->zeitraum), JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString('Beisitzer XBE ist mehrfach eingeteilt', (string) $ergebnis);
    }

    #[Test]
    public function hinweis_nennt_externe_ohne_beisitzer(): void
    {
        StudentExam::query()->where('id', '!=', $this->pruefung->id)->update(['assessor_id' => $this->beisitzer->id]);
        $this->get(route('planning.index'))->assertOk()
            ->assertSee('1 Kolloquium hat')->assertSee('Davon 1 Prüfung externer Bewerber');

        $this->eintragen($this->beisitzer)->assertOk();
        $this->get(route('planning.index'))->assertOk()->assertDontSee('noch keinen Beisitzer');
    }

    #[Test]
    public function niederschrift_auch_fuer_externe_und_vorgezogene_ohne_kurs(): void
    {
        $this->pruefung->update(['assessor_id' => $this->beisitzer->id]);
        $termin = $this->termin($this->pruefung, null, ['free_date' => '2027-04-12', 'free_time_start' => '09:00', 'free_time_end' => '09:30']);

        $this->get(route('planning.niederschrift-auswahl', $this->zeitraum))->assertOk()->assertSee('Externmann')->assertSee('09:00');
        $this->get(route('planning.export-niederschrift-pdf', [$this->zeitraum, 'ids' => $termin->id]))->assertOk()->assertDownload();

        $blatt = $this->blatt($termin);
        foreach (['Bewerber/in:', 'Externmann, Franzi', 'Prüfungsfach:', 'Geschichte', 'KraftXPR', 'KraftXBE', '12.04.2027', '09:00'] as $text) {
            $this->assertStringContainsString($text, $blatt);
        }
        foreach (['Schüler/in', 'Kurs:', 'Themenbereiche', ' · –'] as $text) {
            $this->assertStringNotContainsString($text, $blatt);
        }

        // Abgesagte Prüfungen, etwa nach einem Abbruch, bekommen kein Blatt.
        $termin->update(['status' => 'cancelled']);
        $this->get(route('planning.niederschrift-auswahl', $this->zeitraum))->assertOk()->assertDontSee('Externmann');
    }

    #[Test]
    public function eigene_prueflinge_behalten_kurs_auf_der_niederschrift(): void
    {
        $eigene = $this->eigenePruefung();
        $blatt = $this->blatt($this->termin($eigene, $this->slot()));

        $this->assertStringContainsString('Schüler/in:', $blatt);
        $this->assertStringContainsString('Prüfungsfach / Kurs:', $blatt);
        $this->assertStringContainsString((string) $eigene->course->course_code, $blatt);
    }

    #[Test]
    public function matrix_und_aufgabenabgabe_nennen_externe_beim_namen(): void
    {
        $this->pruefung->update(['assessor_id' => $this->beisitzer->id]);
        ExamAssignment::query()->delete();
        $raum = OralExamDayRoom::where('exam_period_id', $this->zeitraum->id)->where('room_role', 'exam')->value('room_id');
        $this->termin($this->pruefung, $this->slot(), ['exam_room_id' => $raum]);

        $echt = app('dompdf.wrapper'); // vor dem Ersetzen durch Pdf::shouldReceive

        foreach (['colloquium-matrix-compact-pdf' => 'planning.export-compact-matrix-pdf', 'aufgabenabgabe-pdf' => 'planning.export-aufgabenabgabe-pdf'] as $ansicht => $route) {
            // Nur einmal rendern: Die Ansicht der Aufgabenabgabe legt Funktionen an.
            $html = '';
            Pdf::shouldReceive('loadView')->once()->andReturnUsing(function (string $name, array $daten) use (&$html, $echt) {
                $html = view($name, $daten)->render();

                return $echt->loadHTML('<p>Platzhalter</p>');
            });
            $this->get(route($route, $this->zeitraum))->assertOk();

            $this->assertStringContainsString('Externmann, F', $html, $ansicht);
            $this->assertStringContainsString('XBE', $html, $ansicht);
        }
    }

    private function blatt(ExamAssignment $termin): string
    {
        return view('exports.kolloquium-niederschrift-pdf', [
            'assignments' => collect([$termin->fresh()]), 'examPeriod' => $this->zeitraum, 'school' => null,
            'globalPrepRooms' => [], 'dayPrepRoomsMap' => collect(), 'couplingPartners' => [], 'topicsByCourse' => [],
        ])->render();
    }
}
