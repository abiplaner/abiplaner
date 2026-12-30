<?php

namespace Tests\Tenant;

use App\Models\StudentExam;
use App\Models\User;
use App\Services\CurrentExamPeriodService;

/** Niederschriften im Menü, Hinweis auf fehlende Beisitzer vor der Auto-Planung. */
class KolloquiumNiederschriftenUndBeisitzerTest extends TenantTestCase
{
    use MitTestschule;

    protected function setUp(): void
    {
        parent::setUp();
        $schule = $this->createTestSchool();
        $this->seedTestschule();
        $this->actingAs(User::factory()->create(['role' => 'admin', 'school_id' => $schule->school_number]));
    }

    public function test_niederschriften_stehen_im_menue_und_als_reiter(): void
    {
        $adresse = route('planning.niederschrift-auswahl', app(CurrentExamPeriodService::class)->current());

        $this->get(route('dashboard'))->assertOk()->assertSee($adresse);
        foreach (['planning.index', 'planning.rooms.index', 'planning.time-slots.index'] as $seite) {
            $this->get(route($seite))->assertOk()->assertSee('📝 Niederschriften');
        }
        $this->get($adresse)->assertOk()->assertSee('Niederschriften zum Kolloquium');
    }

    public function test_hinweis_nennt_kurse_ohne_beisitzer_und_verschwindet_danach(): void
    {
        StudentExam::query()->update(['assessor_id' => null]);
        $kurs = StudentExam::query()->where('exam_type', 'oral')->whereNotNull('course_id')->with('course')->firstOrFail()->course;

        $this->get(route('planning.index'))->assertOk()
            ->assertSee('noch keinen Beisitzer')
            ->assertSee($kurs->course_code . ' (')
            ->assertSee('Beisitzer unter „Abitur → Kurse“ einteilen');

        StudentExam::query()->update(['assessor_id' => \App\Models\Teacher::query()->value('id')]);
        $this->get(route('planning.index'))->assertOk()->assertDontSee('noch keinen Beisitzer');
    }

    public function test_pruefungsmaterial_steht_nicht_mehr_im_menue_bleibt_aber_erreichbar(): void
    {
        $this->get(route('dashboard'))->assertOk()->assertDontSee(route('written-exams.materials.index'));
        $this->get(route('written-exams.materials.index'))->assertOk();
    }

    public function test_stundenplan_import_beginnt_mit_dem_formular(): void
    {
        $this->get(route('timetable.upload'))->assertOk()
            ->assertSeeInOrder(['Datei hochladen', 'Vorschau anzeigen', 'Woher stammen die Daten?']);
    }
}
