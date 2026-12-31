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
            ->assertSee('Prüfer und Beisitzer für externe Bewerber')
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
        $this->bewerber->forceFill(['abgebrochen_am' => now()])->save();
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

    private function prueferEintragen(?Teacher $lehrkraft): \Illuminate\Testing\TestResponse
    {
        return $this->postJson(route('student-exams.assign-examiner', $this->pruefung), ['examiner_id' => $lehrkraft?->id]);
    }

    #[Test]
    public function pruefer_unter_kurse_und_in_der_faecherwahl_sind_derselbe(): void
    {
        $this->get(route('courses.index'))->assertOk()->assertSee(route('student-exams.assign-examiner', $this->pruefung));

        $this->prueferEintragen($this->beisitzer)->assertOk();
        $this->assertSame($this->beisitzer->id, $this->pruefung->refresh()->examiner_id);
        $fach = ExternalExamSubject::where('external_applicant_id', $this->bewerber->id)->firstOrFail();
        $this->assertSame($this->beisitzer->id, $fach->examiner_id);

        // Erneutes Erzeugen aus der Fächerwahl ändert nichts daran.
        app(ExternalApplicantStudentExamService::class)->generateStudentExams($this->bewerber->fresh());
        $this->assertSame($this->beisitzer->id, $this->pruefung->refresh()->examiner_id);

        // Eigene Prüflinge bekommen ihren Prüfer über den Kurs.
        $this->postJson(route('student-exams.assign-examiner', $this->eigenePruefung()), ['examiner_id' => $this->beisitzer->id])->assertNotFound();
    }

    #[Test]
    public function pruefer_braucht_fakultas_freie_zeit_und_eine_andere_rolle(): void
    {
        $fremd = Teacher::create(['shortcode' => 'XFR', 'firstname' => 'Test', 'lastname' => 'Fremd', 'is_active' => true]);
        $this->prueferEintragen($fremd)->assertStatus(422)->assertJsonPath('message', 'XFR hat keine Fakultas für dieses Fach.');
        $this->eintragen($fremd)->assertStatus(422);

        $this->eintragen($this->beisitzer)->assertOk();
        $this->prueferEintragen($this->beisitzer)->assertStatus(422)->assertJsonPath('message', 'XBE ist in dieser Prüfung schon Beisitzer.');
        $this->eintragen(null)->assertOk();

        $eigene = $this->eigenePruefung();
        $eigene->update(['examiner_id' => $this->beisitzer->id]);
        $this->termin($eigene, $this->slot());
        $this->termin($this->pruefung, $this->slot());
        $this->prueferEintragen($this->beisitzer)->assertStatus(422);
        // Mit Termin lässt sich der Prüfer wechseln, aber nicht streichen.
        $this->prueferEintragen(null)->assertStatus(422);
        $this->assertSame($this->pruefer->id, $this->pruefung->refresh()->examiner_id);
    }

    #[Test]
    public function auto_planung_laesst_pruefungen_ohne_pruefer_offen_und_sagt_es(): void
    {
        $this->prueferEintragen(null)->assertOk();
        $this->get(route('planning.index'))->assertOk()->assertSee('externer Bewerber hat noch keinen Prüfer');

        $antwort = $this->postJson(route('planning.auto'), ['clear_existing' => true])->assertOk();
        $this->assertContains('examiner_missing', array_column($antwort->json('warnings'), 'type'));
        $this->assertNull($this->pruefung->refresh()->assignment);
        $this->get(route('planning.niederschrift-auswahl', $this->zeitraum))->assertOk()
            ->assertSee('Prüfungen ohne Prüfer')->assertSee('Externmann');

        // Mit Prüfer: Termin durch die Auto-Planung, danach steht die Prüfung in der Liste.
        $this->prueferEintragen($this->pruefer)->assertOk();
        $this->get(route('planning.niederschrift-auswahl', $this->zeitraum))->assertOk()->assertSee('Prüfungen ohne Termin');
        $this->postJson(route('planning.auto'), ['clear_existing' => true])->assertOk();
        $this->assertNotNull($this->pruefung->refresh()->load('assignment')->assignment);
        $this->assertStringContainsString('Externmann, Franzi', $this->blatt($this->pruefung->assignment));
    }

    #[Test]
    public function nachtermin_ausserhalb_der_wochen_bekommt_eine_niederschrift(): void
    {
        $eigene = $this->eigenePruefung();
        $termin = $this->termin($eigene, null, ['free_date' => '2027-06-21', 'free_time_start' => '10:00', 'free_time_end' => '10:30', 'exam_week' => 0]);
        $this->assertStringContainsString('21.06.2027', $this->blatt($termin));
    }

    #[Test]
    public function externe_stehen_in_allen_fachausschuss_listen(): void
    {
        $this->eintragen($this->beisitzer)->assertOk();
        $zeile = ['extern G', 1, 'XPR', 'XBE'];
        $this->assertContains($zeile, (new \App\Exports\CoursesColloquiumSheet($this->zeitraum))->collection()->all());
        $statistik = (new \App\Exports\CoursesStatsSheet($this->zeitraum))->collection()->keyBy(0);
        $this->assertSame([1, 1], [$statistik['KraftXPR'][3], $statistik['KraftXBE'][4]]);
        $this->assertContains(['extern G', 1, 'KraftXPR T.', 'KraftXBE T.'], (new \App\Exports\OralFachausschuesseExport($this->zeitraum))->array());
        $this->get(route('kolloquium.forms.index'))->assertOk()->assertSee('extern G');

        // Die Testschule hat schon externe Bewerber mit schriftlicher Prüfung in Geschichte.
        $schriftlich = fn (string $liste) => (new $liste($this->zeitraum))->collection()->firstWhere(0, 'extern G');
        $listen = [\App\Exports\CoursesWrittenSheet::class, \App\Exports\FachausschuesseExport::class];
        $vorher = array_map(fn ($l) => $schriftlich($l)[1], $listen);
        $this->pruefung->update(['exam_type' => 'written', 'assessor_id' => null, 'examiner_id' => null]);
        $this->assertSame(array_map(fn ($n) => $n + 1, $vorher), array_map(fn ($l) => $schriftlich($l)[1], $listen));
        $this->get(route('written-exams.forms.index'))->assertOk()->assertSee('extern G');
        // Die Schriften für TCPDF baut erst ein Composer-Skript, das der CI-Job auslässt.
        $tcpdf = is_file(base_path('vendor/tecnickcom/tc-lib-pdf-font/target/fonts/core/helvetica.json'))
            ? ['written-exams.forms.fachausschuesse.pdf', 'kolloquium.forms.fachausschuesse.pdf'] : [];
        foreach (['courses.export-combined-pdf', 'courses.export-combined-excel', ...$tcpdf] as $liste) {
            $this->get(route($liste))->assertOk();
        }
    }

    /** @return array<string, mixed> die acht Fächer der Maske, Geschichte als Fach 5 */
    private function faecherwahl(?int $prueferId): array
    {
        $codes = ['M', 'D', 'E', 'B', 'G', 'F', 'K', 'Geo'];
        $ids = Subject::whereIn('code', $codes)->pluck('id', 'code');

        return ['subjects' => array_map(fn (string $code, int $i): array => [
            'subject_id' => $ids[$code], 'exam_part' => $i < 4 ? 'part1_written' : 'part2_oral',
            'subject_number' => $i % 4 + 1, 'examiner_id' => $code === 'G' ? $prueferId : null,
        ], $codes, array_keys($codes))];
    }

    #[Test]
    public function faecherwahl_lehnt_pruefer_ohne_fakultas_ab_und_behaelt_gespeicherte(): void
    {
        $speichern = fn (?int $id) => $this->from(route('external-applicants.subjects.edit', $this->bewerber))
            ->put(route('external-applicants.subjects.update', $this->bewerber), $this->faecherwahl($id));
        $gespeichert = fn (): ?int => ExternalExamSubject::where('external_applicant_id', $this->bewerber->id)
            ->where('subject_id', Subject::where('code', 'G')->value('id'))->value('examiner_id');
        $fremd = Teacher::create(['shortcode' => 'XFR', 'firstname' => 'Test', 'lastname' => 'Fremd', 'is_active' => true]);

        $speichern($fremd->id)->assertSessionHas('error', 'XFR hat keine Fakultas für Geschichte und kann dort nicht prüfen. Die Fächerwahl wurde nicht gespeichert.');
        $this->assertSame($this->pruefer->id, $gespeichert());
        $speichern($this->beisitzer->id)->assertSessionMissing('error');
        $this->assertSame($this->beisitzer->id, $gespeichert());

        // Wer schon eingetragen ist und die Fakultas verliert, wird nicht still entfernt.
        $this->beisitzer->subjects()->detach();
        $speichern($this->beisitzer->id)->assertSessionMissing('error');
        $this->assertSame($this->beisitzer->id, $gespeichert());
        $this->get(route('external-applicants.subjects.edit', $this->bewerber))->assertOk()
            ->assertSee('data-gespeichert="' . $this->beisitzer->id . '"', false);
        $this->get(route('courses.index'))->assertOk()->assertSee('KraftXBE, Test (ohne Fakultas für dieses Fach)');
    }

    #[Test]
    public function gleichwertige_fakultas_zaehlt_ueberall_gleich(): void
    {
        $dienst = app(\App\Services\LehrbefaehigungService::class);
        $id = fn (string $code): int => (int) Subject::where('code', $code)->value('id');
        foreach ([['Ww', 'WR'], ['Sm', 'Smw'], ['Sw', 'Smw'], ['F', 'Fs']] as $i => [$hat, $darf]) {
            $lehrkraft = $this->lehrkraft('Y' . $i, Subject::where('code', $hat)->firstOrFail());
            $this->assertTrue($dienst->darfPruefen($lehrkraft->load('subjects'), $id($darf)), "{$hat} für {$darf}");
            $this->assertFalse($dienst->darfPruefen($lehrkraft, $id('G')));
        }
    }
}
