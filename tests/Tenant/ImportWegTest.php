<?php

namespace Tests\Tenant;

use App\Models\Student;
use App\Models\Teacher;
use App\Models\TimetableEntry;
use App\Models\User;
use App\Services\ImportLeitfadenService;
use App\Services\SetupChecklistService;
use App\Support\Importablage;
use App\Support\SchoolYear;
use Illuminate\Http\UploadedFile;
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
            ->assertSee('Zur Kolloquiumsplanung →');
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
            'timetable.upload' => ['name="timetable_file"', 'Untis Export'],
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
        Student::create([
            'exam_period_id' => $schueler->exam_period_id,
            'grade' => '12',
            'external_id' => $schueler->external_id,
            'firstname' => 'Erika',
            'lastname' => 'Muster',
        ]);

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
            route('import.process') => ['delimiter' => ';', 'grade' => '13'],
            route('import.simple-process') => ['grade' => '12'],
        ];

        foreach ($routen as $adresse => $felder) {
            foreach (['temp/../geheim.csv', '../app/geheim.csv', 'geheim.csv', $fremd, $anderer, "temp/import_1_ab.csv\n"] as $pfad) {
                $this->post($adresse, ['temp_path' => $pfad] + $felder)->assertSessionHasErrors('error');
            }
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

    /** @return array<string, mixed> */
    private function schuelerFormular(): array
    {
        return ['file' => $this->datei(ImportLeitfadenService::SCHUELER), 'delimiter' => ';', 'grade' => '13'];
    }

    private function lehrkraefteEinlesen(): TestResponse
    {
        $vorschau = $this->post(route('teachers.import.preview'), ['file' => $this->datei(ImportLeitfadenService::LEHRKRAEFTE)])->assertOk();

        return $this->post(route('teachers.import'), ['temp_path' => $vorschau->viewData('tempPath')])->assertSessionHasNoErrors();
    }

    private function schuelerEinlesen(): TestResponse
    {
        $vorschau = $this->post(route('import.preview'), $this->schuelerFormular())->assertOk();

        return $this->post(route('import.process'), [
            'temp_path' => $vorschau->viewData('tempPath'),
            'delimiter' => ';',
            'grade' => '13',
            'corrections' => '{}',
            'clear_existing' => '1',
        ])->assertSessionHasNoErrors();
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
