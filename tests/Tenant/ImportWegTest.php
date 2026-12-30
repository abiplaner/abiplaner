<?php

namespace Tests\Tenant;

use App\Models\Student;
use App\Models\StudentExam;
use App\Models\Teacher;
use App\Models\TimetableEntry;
use App\Models\User;
use App\Services\ImportLeitfadenService;
use App\Services\SetupChecklistService;
use App\Services\TenantBackupService;
use App\Support\Importablage;
use App\Support\SchoolYear;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Testing\TestResponse;

/**
 * Die drei Importe der Einrichtung über ihre HTTP-Routen, so wie man sie
 * klickt: hochladen, Vorschau, bestätigen.
 *
 * Anlass war der Test unter Windows (29.12.2026): Der Stundenplan-Import fand
 * seine eigene Datei nicht, „Abbrechen“ startete den Import, und nach dem
 * Einlesen der Lehrkräfte war nicht zu sehen, wie es weitergeht. Die
 * vorhandenen Tests fuhren nur gegen die Dienste und sahen nichts davon.
 */
class ImportWegTest extends TenantTestCase
{
    private string $ablage;

    private User $planer;

    protected function setUp(): void
    {
        parent::setUp();

        // Eigener Ordner: Das Aufräumen darf keine echten Dateien treffen.
        $this->ablage = sys_get_temp_dir() . '/abiplaner-importweg-' . bin2hex(random_bytes(4));
        File::makeDirectory($this->ablage . '/framework', 0775, true);
        $this->app->useStoragePath($this->ablage);

        $schule = $this->createTestSchool();
        $this->planer = User::factory()->create(['role' => 'planner', 'school_id' => $schule->school_number]);
        $this->actingAs($this->planer);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->ablage);

        parent::tearDown();
    }

    // --- Stundenplan ---------------------------------------------------------

    public function test_stundenplan_laesst_sich_hochladen_pruefen_und_einlesen(): void
    {
        $this->lehrkraefteEinlesen();

        $this->stundenplanHochladen()->assertRedirect(route('timetable.preview.show'));
        $this->assertCount(1, $this->abgelegteDateien());

        $this->get(route('timetable.preview.show'))
            ->assertOk()
            ->assertSee('Importieren (4 Einträge)');

        $this->post(route('timetable.confirm-import'), ['truncate' => '1'])->assertSessionHasNoErrors();

        $this->assertSame(4, TimetableEntry::query()->count());
        $this->assertSame(0, TimetableEntry::query()->whereNull('teacher_id')->count());
        $this->assertSame([], $this->abgelegteDateien(), 'Die Importdatei muss nach dem Einlesen weg sein.');
    }

    public function test_lehrkraefte_datei_laesst_sich_beim_stundenplan_mitgeben(): void
    {
        $this->stundenplanHochladen(['teachers_file' => $this->datei(ImportLeitfadenService::LEHRKRAEFTE)])
            ->assertRedirect(route('timetable.preview.show'));

        $this->post(route('timetable.confirm-import'), ['truncate' => '1'])->assertSessionHasNoErrors();

        $this->assertSame('Muster', Teacher::query()->where('shortcode', 'MUS')->value('lastname'));
        $this->assertSame([], $this->abgelegteDateien());
    }

    public function test_abbrechen_aendert_keine_eintraege(): void
    {
        $this->lehrkraefteEinlesen();
        $this->stundenplanEinlesen();
        $vorher = TimetableEntry::query()->pluck('id')->all();

        $this->stundenplanHochladen();
        $this->post(route('timetable.cancel-import'))
            ->assertRedirect()
            ->assertSessionMissing('timetable_preview');

        $this->assertNotEmpty($vorher);
        $this->assertSame($vorher, TimetableEntry::query()->pluck('id')->all());
        $this->assertSame([], $this->abgelegteDateien());
    }

    public function test_vorschau_verschachtelt_keine_formulare(): void
    {
        $this->stundenplanHochladen();
        $html = (string) $this->get(route('timetable.preview.show'))->assertOk()->getContent();

        $this->assertKeinFormularImFormular($html);
        $this->assertMatchesRegularExpression('/<button type="submit" form="stundenplanAbbrechen"/', $html);
        $this->assertStringContainsString('id="stundenplanAbbrechen"', $html);
        $this->assertMatchesRegularExpression('/<button type="submit" form="stundenplanImport"/', $html);
    }

    public function test_vorschau_benennt_unbekannte_lehrkraefte(): void
    {
        $this->stundenplanHochladen();

        $this->get(route('timetable.preview.show'))
            ->assertOk()
            ->assertSee('Unbekannte Lehrkräfte im Stundenplan (3)')
            ->assertDontSee('ASV-Daten')
            ->assertDontSee('Lehrbefähigung');
    }

    public function test_eine_unlesbare_datei_meldet_sich_einmal_und_ohne_pfad(): void
    {
        // Die Ablage lässt sich nicht anlegen: An ihrer Stelle liegt eine Datei.
        File::ensureDirectoryExists($this->ablage . '/app');
        File::put($this->ablage . '/app/temp', '');

        $antwort = $this->from(route('timetable.upload'))->stundenplanHochladen();
        $antwort->assertRedirect(route('timetable.upload'))->assertSessionHasErrors('preview');

        $html = (string) $this->get(route('timetable.upload'))->assertOk()->getContent();
        $this->assertSame(1, substr_count($html, 'Die Datei ließ sich nicht lesen.'));
        $this->assertStringNotContainsString($this->ablage, $html);
    }

    public function test_upload_seite_ohne_lehrkraefte_schickt_zuerst_dorthin(): void
    {
        Teacher::query()->delete();

        $this->get(route('timetable.upload'))
            ->assertOk()
            ->assertSee('Bitte lesen Sie zuerst die Lehrkräfte ein.')
            ->assertSee(route('teachers.import.form'))
            ->assertDontSee('eingelesen.');
    }

    public function test_upload_seite_mit_lehrkraeften_nennt_die_anzahl(): void
    {
        $this->lehrkraefteEinlesen();
        // Der Platzhalter des Schülerimports ist keine eingelesene Lehrkraft.
        Teacher::query()->firstOrCreate(['shortcode' => 'EXTERN'], ['firstname' => '', 'lastname' => 'Extern']);

        $this->get(route('timetable.upload'))
            ->assertOk()
            ->assertSee('3 Lehrkräfte sind eingelesen.')
            ->assertSee('Lehrkräfte gleichzeitig aktualisieren (nur bei Änderungen)')
            ->assertDontSee('Bitte lesen Sie zuerst die Lehrkräfte ein.')
            ->assertDontSee('Kombinierter Import')
            ->assertDontSee('Source of Truth')
            ->assertDontSee('ASV Lehrbefähigung');
    }

    // --- Ziel nach dem Import ------------------------------------------------

    public function test_waehrend_der_einrichtung_fuehrt_jeder_import_zurueck_zur_startseite(): void
    {
        $this->lehrkraefteEinlesen()->assertRedirect(route('dashboard'));
        $this->assertStringContainsString(
            'Als Nächstes: Schüler und Kurse, dann Stundenplan.',
            (string) session('success')
        );

        $this->schuelerEinlesen()->assertRedirect(route('dashboard'));
        $this->assertStringContainsString('Als Nächstes: Stundenplan.', (string) session('success'));
        $this->assertStringNotContainsString('Alle Daten sind eingelesen', (string) session('success'));

        $this->stundenplanEinlesen()->assertRedirect(route('dashboard'));
        $this->assertStringContainsString('Alle Daten sind eingelesen', (string) session('success'));
        $this->assertTrue(app(SetupChecklistService::class)->isComplete());

        $this->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Alle Daten sind eingelesen')
            ->assertSee('Zum schriftlichen Abitur →');
    }

    public function test_ohne_q12_ist_der_schritt_nicht_fertig_laesst_sich_aber_ueberspringen(): void
    {
        $this->lehrkraefteEinlesen();
        $this->stundenplanEinlesen();
        $this->schuelerEinlesen([$this->datei(ImportLeitfadenService::SCHUELER)])->assertRedirect(route('dashboard'));
        $this->assertStringContainsString('Als Nächstes: Schüler der Q12.', (string) session('success'));
        $this->assertFalse(app(SetupChecklistService::class)->isComplete());

        $this->get(route('dashboard'))->assertOk()
            ->assertSee('2 von 3 erledigt')
            ->assertSee('Q12 fehlt noch')
            ->assertSee('Q12 einlesen')
            ->assertSee('Q12 überspringen');

        $this->post(route('setup.q12-ueberspringen'))->assertRedirect(route('dashboard'));
        $this->assertStringContainsString('Alle Daten sind eingelesen', (string) session('success'));
        $this->assertTrue(app(SetupChecklistService::class)->isComplete());
        $this->get(route('dashboard'))->assertOk()->assertDontSee('Daten einlesen');

        // Später doch: Der Vermerk verdeckt die eingelesene Q12 nicht.
        $this->schuelerEinlesen([$this->q12Datei()]);
        $this->get(route('setup.index'))->assertOk()->assertSee('Q12: 2 Schüler')->assertDontSee('Q12 übersprungen');
    }

    public function test_eine_fertig_eingerichtete_schule_ohne_q12_faellt_nicht_in_die_einrichtung_zurueck(): void
    {
        $migration = require database_path('migrations/2026_12_30_000000_q12_vermerk_fuer_eingerichtete_schulen.php');

        // Mitten in der Einrichtung: Stundenplan fehlt, die Q12 bleibt gefordert.
        $this->lehrkraefteEinlesen();
        $this->schuelerEinlesen([$this->datei(ImportLeitfadenService::SCHUELER)]);
        $migration->up();
        $this->stundenplanEinlesen();
        $this->assertFalse(app(SetupChecklistService::class)->isComplete());

        $migration->up();
        $this->assertTrue(app(SetupChecklistService::class)->isComplete());
    }

    // --- Q13 und Q12 zusammen -------------------------------------------------

    public function test_q13_und_q12_lassen_sich_zusammen_einlesen(): void
    {
        $this->lehrkraefteEinlesen();

        // Q12 zuerst ausgewählt; die Stufe kommt aus den Kurscodes.
        $vorschau = $this->post(route('import.preview'), $this->schuelerFormular([
            $this->q12Datei(), $this->datei(ImportLeitfadenService::SCHUELER),
        ]))->assertOk();
        $dateien = $vorschau->viewData('dateien');
        $this->assertSame(['13', '12'], array_column($dateien, 'grade'));
        $this->assertSame(['schueler' => 2, 'kurse' => 5, 'pruefungen' => 10], $dateien[1]['zahlen']);

        $this->post(route('import.process'), $this->importFormular($vorschau))->assertSessionHasNoErrors();
        $this->assertStringContainsString('Q13 (2 Schüler), Q12 (2 Schüler)', (string) session('success'));

        foreach (['12', '13'] as $stufe) {
            $this->assertSame(2, Student::query()->where('grade', $stufe)->has('exams', '=', 5)->count(), "Q{$stufe}");
        }
        $this->assertSame([], $this->abgelegteDateien());
    }

    public function test_zwei_dateien_derselben_stufe_werden_abgelehnt(): void
    {
        $doppelt = fn (): array => $this->schuelerFormular([$this->q12Datei(), $this->q12Datei()]);

        foreach (['import.preview', 'import.diff-preview'] as $route) {
            $this->post(route($route), $doppelt())->assertRedirect(route('import.form'))->assertSessionHasErrors('error');
        }
        $this->assertSame([], $this->abgelegteDateien());

        // Auch wenn die Stufe erst in der Vorschau verstellt wird.
        $formular = $this->importFormular($this->post(route('import.preview'), $this->schuelerFormular([
            $this->q12Datei(), $this->datei(ImportLeitfadenService::SCHUELER),
        ])));
        $formular['dateien'][1]['grade'] = '13';
        $this->post(route('import.process'), $formular)->assertSessionHasErrors('error');
        $this->assertSame(0, Student::query()->count());
    }

    /** Die Q13 steht schon im Speicher, wenn die Q12 scheitert — es darf nichts davon bleiben. */
    public function test_scheitert_eine_datei_bleibt_der_alte_stand_beider_stufen(): void
    {
        $this->lehrkraefteEinlesen();
        $this->schuelerEinlesen();
        $vorher = Student::query()->orderBy('id')->pluck('id')->all();
        $this->assertCount(4, $vorher);

        $formular = $this->importFormular($this->post(route('import.preview'), $this->schuelerFormular([
            $this->datei(ImportLeitfadenService::SCHUELER), $this->q12Datei(),
        ])));
        Student::creating(function (Student $schueler): void {
            if ($schueler->grade === '12') {
                throw new \RuntimeException('Platte voll');
            }
        });

        try {
            $this->post(route('import.process'), $formular)
                ->assertRedirect(route('import.form'))
                ->assertSessionHasErrors('error');
        } finally {
            Student::flushEventListeners();
            Student::clearBootedModels();
        }

        $this->assertSame($vorher, Student::query()->orderBy('id')->pluck('id')->all());
        $this->assertSame(4, Student::query()->has('exams', '=', 5)->count());
    }

    public function test_abgleich_vergleicht_jede_datei_mit_ihrer_stufe(): void
    {
        $this->lehrkraefteEinlesen();
        $this->schuelerEinlesen([$this->datei(ImportLeitfadenService::SCHUELER)]);

        $vorschau = $this->post(route('import.diff-preview'), $this->schuelerFormular([
            $this->datei(ImportLeitfadenService::SCHUELER), $this->q12Datei(),
        ]))->assertOk()->assertSee('Importieren (2 Änderungen)');
        [$q13, $q12] = $vorschau->viewData('dateien');
        $this->assertCount(0, $q13['diff']['new_students']);
        $this->assertSame(10, $q13['diff']['unchanged_count']);
        $this->assertCount(2, $q12['diff']['new_students']);

        $this->post(route('import.process'), $this->importFormular($vorschau, leeren: false))->assertSessionHasNoErrors();
        $this->assertSame(4, Student::query()->count());
    }

    public function test_abgleich_loescht_genau_die_angezeigten_weggefallenen_pruefungen(): void
    {
        $this->lehrkraefteEinlesen();
        $this->schuelerEinlesen();
        [$weg13, $weg12] = [$this->zweitePruefung('13'), $this->zweitePruefung('12')];
        $kurs = $weg13->course;
        $andere = StudentExam::query()->whereNotIn('id', [$weg13->id, $weg12->id])->orderBy('id')->pluck('id')->all();

        // Planung an der wegfallenden Prüfung der Q13.
        $weg13->forceFill(['second_corrector_id' => $weg13->examiner_id])->save();
        DB::table('zusatzpruef_exam_scores')->insert([
            'student_id' => $weg13->student_id, 'student_exam_id' => $weg13->id,
            'exam_period_id' => $kurs->exam_period_id, 'score' => 7,
        ]);
        $slot = DB::table('time_slots')->insertGetId([
            'exam_period_id' => $kurs->exam_period_id, 'date' => '2027-06-01', 'slot_number' => 99,
            'prep_start_time' => '08:00', 'prep_end_time' => '08:30', 'exam_start_time' => '08:30', 'exam_end_time' => '09:00',
        ]);
        $zimmer = DB::table('rooms')->value('id');
        DB::table('exam_assignments')->insert([
            'student_exam_id' => $weg13->id, 'time_slot_id' => $slot, 'exam_week' => 1, 'status' => 'planned',
            'exam_room_id' => $zimmer, 'prep_room_id' => $zimmer,
        ]);
        $raum = DB::table('written_exam_assignments')->insertGetId([
            'written_exam_year_date_id' => $weg13->written_exam_year_date_id ?? 1, 'course_id' => $kurs->id,
            'room_id' => $zimmer,
        ]);
        // Zwei Plätze im selben Raum: Nur der des Betroffenen wird frei.
        $nachbar = Student::query()->where('grade', '13')->whereKeyNot($weg13->student_id)->value('id');
        foreach ([$weg13->student_id, $nachbar] as $i => $id) {
            DB::table('written_exam_seat_assignments')->insert(['written_exam_assignment_id' => $raum, 'student_id' => $id, 'seat_id' => $i + 1, 'sort_order' => $i]);
        }

        $vorschau = $this->abgleich([$this->ohnePruefung($weg13), $this->ohnePruefung($weg12, q12: true)])
            ->assertOk()
            ->assertSee('Importieren (2 Änderungen, davon 2 Prüfungen löschen)')
            ->assertSee('Kolloquiumstermin am 01.06.2027, Sitzplatz in der schriftlichen Prüfung, eingetragene Punkte (7), zugeteilte Zweitkorrektur')
            ->assertSee('Bei 1 davon gehen auch Planung oder Punkte verloren.');
        [$q13, $q12] = $vorschau->viewData('dateien');
        $this->assertSame([$weg13->id], array_column($q13['diff']['removed_exams'], 'id'));
        $this->assertSame([$weg12->id], array_column($q12['diff']['removed_exams'], 'id'));

        $this->post(route('import.process'), $this->importFormular($vorschau, leeren: false))->assertSessionHasNoErrors();

        $this->assertStringContainsString('2 weggefallene gelöscht', (string) session('success'));
        $this->assertSame($andere, StudentExam::query()->orderBy('id')->pluck('id')->all());
        $this->assertSame(0, DB::table('zusatzpruef_exam_scores')->count());
        $this->assertSame(0, DB::table('exam_assignments')->count());
        $this->assertSame([$nachbar], DB::table('written_exam_seat_assignments')->pluck('student_id')->all());
        $this->assertSame(4, Student::query()->count());
        $this->assertCount(1, glob($this->sicherungen() . '/*_vor-import.sqlite.gz') ?: []);
    }

    public function test_abgleich_mit_inzwischen_geaenderten_daten_loescht_nichts_und_zeigt_neu(): void
    {
        $this->lehrkraefteEinlesen();
        $this->schuelerEinlesen();
        $weg = $this->zweitePruefung('13');
        $vorschau = $this->abgleich([$this->ohnePruefung($weg)])->assertSee('nichts weiter');

        // Jemand trägt inzwischen Punkte ein.
        DB::table('zusatzpruef_exam_scores')->insert([
            'student_id' => $weg->student_id, 'student_exam_id' => $weg->id,
            'exam_period_id' => $weg->course->exam_period_id, 'score' => 3,
        ]);

        $neu = $this->post(route('import.process'), $this->importFormular($vorschau, leeren: false))
            ->assertOk()
            ->assertSee('Die Daten haben sich seit der Vorschau geändert.')
            ->assertSee('eingetragene Punkte (3)');
        $this->assertTrue($weg->newQuery()->whereKey($weg->id)->exists());
        $this->assertSame(1, DB::table('zusatzpruef_exam_scores')->count());

        // Der neue Vergleich lässt sich bestätigen.
        $this->post(route('import.process'), $this->importFormular($neu, leeren: false))->assertSessionHasNoErrors();
        $this->assertFalse($weg->newQuery()->whereKey($weg->id)->exists());
        $this->assertSame([], $this->abgelegteDateien());
    }

    public function test_ohne_kennung_aus_der_vorschau_wird_keine_pruefung_geloescht(): void
    {
        $this->lehrkraefteEinlesen();
        $this->schuelerEinlesen();
        $weg = $this->zweitePruefung('13');

        $formular = $this->importFormular($this->abgleich([$this->ohnePruefung($weg)]), leeren: false);
        unset($formular['dateien'][0]['abgleich']);
        $this->post(route('import.process'), $formular)->assertSessionHasNoErrors();

        $this->assertTrue($weg->newQuery()->whereKey($weg->id)->exists());
    }

    public function test_abgleich_warnt_wenn_unter_einer_nummer_jemand_anderes_steht(): void
    {
        $this->lehrkraefteEinlesen();
        $this->schuelerEinlesen();
        Student::query()->where('grade', '13')->firstOrFail()->update(['firstname' => 'Ganz', 'lastname' => 'Anders']);

        $this->abgleich([$this->datei(ImportLeitfadenService::SCHUELER)])
            ->assertOk()
            ->assertSee('Bei 1 Nummer steht jetzt eine andere Person als bisher.');
    }

    public function test_nach_der_einrichtung_bleibt_es_bei_den_listen(): void
    {
        $this->lehrkraefteEinlesen();
        $this->schuelerEinlesen();
        $this->stundenplanEinlesen();
        $this->assertTrue(app(SetupChecklistService::class)->isComplete());

        $this->lehrkraefteEinlesen()->assertRedirect(route('teachers.index'));
        $this->schuelerEinlesen()->assertRedirect(route('students.index'));
        $this->stundenplanEinlesen()->assertRedirect(route('teachers.index'));
        $this->assertStringNotContainsString('Alle Daten sind eingelesen', (string) session('success'));
    }

    // --- Vorschauen ----------------------------------------------------------

    public function test_vorschauen_zeigen_den_importknopf_vor_der_tabelle(): void
    {
        $seiten = [
            'Lehrkräfte' => $this->post(route('teachers.import.preview'), ['file' => $this->datei(ImportLeitfadenService::LEHRKRAEFTE)]),
            'Lehrkräfte, Änderungen' => $this->post(route('teachers.import.diff-preview'), ['file' => $this->datei(ImportLeitfadenService::LEHRKRAEFTE)]),
            'Schüler' => $this->post(route('import.preview'), $this->schuelerFormular()),
            'Schüler, Änderungen' => $this->post(route('import.diff-preview'), $this->schuelerFormular()),
        ];

        foreach ($seiten as $name => $antwort) {
            $html = (string) $antwort->assertOk()->getContent();
            $knopf = strpos($html, 'Importieren (');
            $this->assertNotFalse($knopf, "{$name}: kein Import-Knopf");
            $this->assertLessThan(strpos($html, '<table'), $knopf, "{$name}: Der Knopf steht unter der Tabelle.");
            $this->assertKeinFormularImFormular($html);
        }
    }

    public function test_import_seiten_zeigen_das_formular_vor_der_anleitung(): void
    {
        $seiten = [
            'teachers.import.form' => ['name="file"', 'Woher stammen die Daten?', 'CSV-Format für Lehrer-Import'],
            'import.form' => [
                'id="file"', 'Woher stammen die Daten?', 'CSV-Format & Validierung', 'Was wird importiert?',
                'id="simple_file"', 'eine Zeile pro Schüler',
            ],
            'absences.import.form' => ['name="files[]"', 'CSV-Export aus dem Infoportal'],
            'lk-wahlen.import' => ['name="csv_file"', 'Die CSV-Datei muss folgendes Format haben'],
            'wseminar-wahlen.import' => ['name="csv_file"', 'Die CSV-Datei muss folgendes Format haben'],
            'timetable.upload' => ['name="timetable_file"', 'Woher stammen die Daten?', 'Format der Stundenplan-Datei'],
        ];

        foreach ($seiten as $route => $reihenfolge) {
            $this->get(route($route))->assertOk()->assertSeeInOrder($reihenfolge, false);
        }
    }

    public function test_upload_masken_zeigen_eine_fehlermeldung_nur_einmal(): void
    {
        $masken = [
            [route('teachers.import.form'), route('teachers.import.preview')],
            [route('import.form'), route('import.preview')],
            [route('absences.import.form'), route('absences.import.preview')],
        ];

        foreach ($masken as [$maske, $ziel]) {
            // Ohne Datei abgeschickt.
            $this->from($maske)->post($ziel)->assertRedirect($maske)->assertSessionHasErrors();
            $meldungen = session('errors')->all();

            $html = (string) $this->get($maske)->assertOk()->getContent();
            foreach ($meldungen as $meldung) {
                $this->assertSame(1, substr_count($html, e($meldung)), "{$maske}: „{$meldung}“");
            }
        }
    }

    // --- Ablage --------------------------------------------------------------

    /** Q12 und Q13 sind in den Listen beide ab 1 durchnummeriert. */
    public function test_schueler_laesst_sich_bei_gleicher_nummer_in_der_anderen_stufe_speichern(): void
    {
        $this->lehrkraefteEinlesen();
        $this->schuelerEinlesen();

        [$schueler, $anderer] = Student::query()->derStufe('13')->has('exams', '=', 5)->orderBy('id')->take(2)->get()->all();
        $this->assertTrue(Student::query()->derStufe('12')->where('external_id', $schueler->external_id)->exists());

        $schriftlich = $schueler->exams()->where('exam_type', 'written')->orderBy('id')->pluck('course_id');
        $muendlich = $schueler->exams()->where('exam_type', 'oral')->orderBy('id')->pluck('course_id');
        $formular = [
            'external_id' => $schueler->external_id,
            'firstname' => 'Geändert',
            'lastname' => $schueler->lastname,
            'bestanden' => '1',
            's1_course_id' => $schriftlich[0],
            's2_course_id' => $schriftlich[1],
            's3_course_id' => $schriftlich[2],
            'k1_course_id' => $muendlich[0],
            'k2_course_id' => $muendlich[1],
        ];

        $this->put(route('students.update', $schueler), $formular)
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('students.index'));
        $this->assertSame('Geändert', $schueler->refresh()->firstname);

        // Im eigenen Jahrgang bleibt die Nummer eindeutig.
        $this->put(route('students.update', $schueler), ['external_id' => $anderer->external_id] + $formular)
            ->assertSessionHasErrors('external_id');
    }

    public function test_temp_path_ausserhalb_der_ablage_wird_abgewiesen(): void
    {
        File::ensureDirectoryExists($this->ablage . '/app/temp');
        $fremd = $this->ablage . '/app/geheim.csv';
        File::put($fremd, (string) app(ImportLeitfadenService::class)->vorlage(ImportLeitfadenService::LEHRKRAEFTE));
        // Passt zum Muster, gehört aber einem anderen Import.
        $anderer = Importablage::neuerName(Importablage::ABSENZEN);
        File::copy($fremd, $this->ablage . '/app/' . $anderer);

        $routen = [
            route('teachers.import') => [],
            route('import.simple-process') => ['grade' => '12'],
        ];

        foreach ($routen as $adresse => $felder) {
            foreach (['temp/../geheim.csv', '../app/geheim.csv', 'geheim.csv', $fremd, $anderer, "temp/import_1_ab.csv\n"] as $pfad) {
                $this->post($adresse, ['temp_path' => $pfad] + $felder)->assertSessionHasErrors('error');
            }
        }

        foreach (['temp/../geheim.csv', $fremd, $anderer] as $pfad) {
            $this->post(route('import.process'), [
                'delimiter' => ';',
                'dateien' => [['temp_path' => $pfad, 'grade' => '13']],
            ])->assertSessionHasErrors('error');
        }

        $this->post(route('absences.import.process'), [
            'temp_path' => 'temp/../geheim.csv',
            'original_filename' => 'absenzen.csv',
        ])->assertSessionHasErrors('error');

        $this->assertFileExists($fremd);
        $this->assertFileExists($this->ablage . '/app/' . $anderer);
        $this->assertFalse(Teacher::query()->where('shortcode', 'MUS')->exists());
        $this->assertSame(0, Student::query()->count());
    }

    public function test_aufraeumen_entfernt_nur_alte_importdateien(): void
    {
        $alt = time() - 2 * 86400;
        $dateien = [
            // [Pfad, Änderungszeit, bleibt]
            ['app/temp/import_1735300000_ab12.csv', $alt, false],
            ['app/temp/teacher_import_1735300000_6922ea7d6d43b.csv', $alt, false],
            ['app/private/temp/timetable_preview_6922ea7d6d43b.txt', $alt, false],
            ['app/private/temp/teachers_preview_6922ea7d6d43b.csv', $alt, false],
            ['app/temp/import_1735300001_cd34.csv', time(), true],
            ['app/temp/.gitkeep', $alt, true],
            ['app/temp/notizen.csv', $alt, true],
            ['app/private/temp/iBwCwLjJDoINfwLRcGso9zVBho5fGPwCy0LpGIIJ.pdf', $alt, true],
        ];
        foreach ($dateien as [$pfad, $zeit]) {
            File::ensureDirectoryExists(dirname($this->ablage . '/' . $pfad));
            File::put($this->ablage . '/' . $pfad, 'x');
            touch($this->ablage . '/' . $pfad, $zeit);
        }

        $this->assertSame(4, Importablage::aufraeumen());

        foreach ($dateien as [$pfad, , $bleibt]) {
            $this->assertSame($bleibt, file_exists($this->ablage . '/' . $pfad), $pfad);
        }
    }

    // --- Hilfen --------------------------------------------------------------

    private function datei(string $schluessel): UploadedFile
    {
        $dienst = app(ImportLeitfadenService::class);

        return UploadedFile::fake()->createWithContent(
            (string) ($dienst->fuer($schluessel)['dateiname'] ?? ''),
            (string) $dienst->vorlage($schluessel)
        );
    }

    /**
     * @param list<UploadedFile> $dateien
     * @return array<string, mixed>
     */
    private function schuelerFormular(array $dateien = []): array
    {
        return ['files' => $dateien ?: [$this->datei(ImportLeitfadenService::SCHUELER)], 'delimiter' => ';', 'grade' => '13'];
    }

    private function lehrkraefteEinlesen(): TestResponse
    {
        $vorschau = $this->post(route('teachers.import.preview'), ['file' => $this->datei(ImportLeitfadenService::LEHRKRAEFTE)])->assertOk();

        return $this->post(route('teachers.import'), ['temp_path' => $vorschau->viewData('tempPath')])->assertSessionHasNoErrors();
    }

    /** Dieselben Prüflinge wie in der Vorlage, aber mit Kursen der Q12 (1d1 statt 2d1). */
    private function q12Datei(): UploadedFile
    {
        $inhalt = (string) app(ImportLeitfadenService::class)->vorlage(ImportLeitfadenService::SCHUELER);

        return UploadedFile::fake()->createWithContent('q12.csv', (string) preg_replace('/;2(?=[A-Za-z])/', ';1', $inhalt));
    }

    /** @param list<UploadedFile> $dateien */
    private function abgleich(array $dateien): TestResponse
    {
        return $this->post(route('import.diff-preview'), $this->schuelerFormular($dateien));
    }

    private function zweitePruefung(string $stufe): StudentExam
    {
        $schueler = Student::query()->where('grade', $stufe)->orderBy('external_id')->firstOrFail();

        return $schueler->exams()->with(['course', 'student'])->orderBy('id')->skip(1)->firstOrFail();
    }

    /** Die Datei der Stufe, in der bei diesem Prüfling diese Prüfung fehlt. */
    private function ohnePruefung(StudentExam $pruefung, bool $q12 = false): UploadedFile
    {
        $inhalt = (string) ($q12 ? $this->q12Datei() : $this->datei(ImportLeitfadenService::SCHUELER))->getContent();
        $zeilen = explode("\n", $inhalt);
        foreach ($zeilen as $i => $zeile) {
            $felder = explode(';', $zeile);
            if (trim($felder[0], "\" \r") !== (string) $pruefung->student->external_id) {
                continue;
            }
            foreach ($felder as $j => $feld) {
                if (trim($feld, "\" \r") === $pruefung->course->course_code) {
                    $felder[$j] = $felder[$j + 1] = '';
                }
            }
            $zeilen[$i] = implode(';', $felder);
        }
        $neu = implode("\n", $zeilen);
        $this->assertNotSame($inhalt, $neu);

        return UploadedFile::fake()->createWithContent('ohne.csv', $neu);
    }

    private function sicherungen(): string
    {
        return app(TenantBackupService::class)->sicherungsVerzeichnis();
    }

    /** @param list<UploadedFile> $dateien ohne Angabe Q13 und Q12 */
    private function schuelerEinlesen(array $dateien = [], bool $leeren = true): TestResponse
    {
        $vorschau = $this->post(route('import.preview'), $this->schuelerFormular(
            $dateien ?: [$this->datei(ImportLeitfadenService::SCHUELER), $this->q12Datei()]
        ))->assertOk();

        return $this->post(route('import.process'), $this->importFormular($vorschau, $leeren))->assertSessionHasNoErrors();
    }

    /** @return array<string, mixed> Was die Vorschau abschickt. */
    private function importFormular(TestResponse $vorschau, bool $leeren = true): array
    {
        return [
            'delimiter' => ';',
            'corrections' => '{}',
            'dateien' => array_map(
                fn (array $datei): array => ['temp_path' => $datei['tempPath'], 'grade' => $datei['grade']]
                    + ($leeren ? ['clear_existing' => '1'] : [])
                    + (isset($datei['abgleich']) ? ['abgleich' => $datei['abgleich'], 'name' => $datei['name'], 'erkannt' => '1'] : []),
                $vorschau->viewData('dateien')
            ),
        ];
    }

    /** @param array<string, mixed> $felder */
    private function stundenplanHochladen(array $felder = []): TestResponse
    {
        return $this->post(route('timetable.preview'), $felder + [
            'timetable_file' => $this->datei(ImportLeitfadenService::STUNDENPLAN),
            'school_year' => SchoolYear::current(),
        ]);
    }

    private function stundenplanEinlesen(): TestResponse
    {
        $this->stundenplanHochladen()->assertRedirect(route('timetable.preview.show'));

        return $this->post(route('timetable.confirm-import'), ['truncate' => '1'])->assertSessionHasNoErrors();
    }

    /** @return list<string> */
    private function abgelegteDateien(): array
    {
        return array_map('basename', glob($this->ablage . '/app/{temp,private/temp}/*', GLOB_BRACE) ?: []);
    }

    private function assertKeinFormularImFormular(string $html): void
    {
        preg_match_all('#<(/?)form\b#i', $html, $treffer);
        $tiefe = 0;
        foreach ($treffer[1] as $schliessend) {
            $tiefe += $schliessend === '/' ? -1 : 1;
            $this->assertContains($tiefe, [0, 1], 'Ein Formular steckt in einem anderen.');
        }
        $this->assertSame(0, $tiefe);
    }
}
