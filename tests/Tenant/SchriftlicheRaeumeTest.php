<?php

namespace Tests\Tenant;

use App\Models\Room;
use App\Models\Supervision;
use App\Models\Teacher;
use App\Models\User;
use App\Models\WrittenExamAssignment;
use App\Models\WrittenExamYearDate;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

/**
 * Räume der schriftlichen Prüfungen: Stand je Tag, Warnung vor verlorenen
 * Sitzplätzen, Platzkarten und die Schreibweise des Raumnamens.
 *
 * Ausfuehren:
 * docker compose exec abiplaner_app php vendor/bin/phpunit --filter SchriftlicheRaeume
 */
class SchriftlicheRaeumeTest extends TenantTestCase
{
    use MitTestschule;

    private const TAG = '2027-05-11'; // Biologie: drei gA-Kurse, ein eA-Kurs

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
    public function die_uebersicht_nennt_je_tag_die_kurse_ohne_raum(): void
    {
        $this->get(route('written-exams.dates.index'))->assertOk()->assertSee('alle Räume zugeordnet');

        $kurse = $this->zuordnungen()->take(2);
        WrittenExamAssignment::whereKey($kurse->pluck('id'))->delete();

        $offen = $this->get(route('written-exams.dates.index'))->assertOk()->viewData('offeneKurseByDate');
        $fehlend = $this->termine()->flatMap(fn ($id) => $offen[$id] ?? [])->pluck('kurs.id')->all();

        $this->assertEqualsCanonicalizing($kurse->pluck('course_id')->all(), $fehlend);
        $this->get(route('written-exams.dates.index'))
            ->assertSee('2 Kurse ohne Raum')
            ->assertSee(route('written-exams.dates.day-assign', self::TAG) . '#ohne-raum', false);
    }

    #[Test]
    public function unveraendert_speichern_behaelt_sitzplaetze_und_aufsichten(): void
    {
        $zuordnung = $this->zuordnungen()->first();
        $this->aufsicht($zuordnung);
        $plaetze = $zuordnung->seatAssignments()->count();
        $this->assertGreaterThan(0, $plaetze);

        $this->speichern($this->zuordnungen());

        $this->assertSame($plaetze, $zuordnung->fresh()->seatAssignments()->count());
        $this->assertSame(1, Supervision::count());
    }

    #[Test]
    public function die_aufsicht_bleibt_beim_raum_wenn_der_kurs_wechselt(): void
    {
        [$a, $b] = $this->zuordnungen()->where('written_exam_year_date_id', $this->zuordnungen()->first()->written_exam_year_date_id)->values();
        $aufsicht = $this->aufsicht($a);
        $verloren = $a->seatAssignments()->count() + $b->seatAssignments()->count();
        $raumA = $a->room_id;

        // Die beiden Kurse tauschen ihre Räume.
        $neu = $this->zuordnungen()->each(function ($z) use ($a, $b) {
            $z->room_id = match ($z->id) {
                $a->id => $b->room_id,
                $b->id => $a->room_id,
                default => $z->room_id,
            };
        });
        $this->speichern($neu)->assertSessionHas('success', fn ($text) => str_contains($text, $verloren . ' Sitzplätze sind neu zu vergeben.')
            && !str_contains($text, 'entfallen'));

        $aufsicht = Supervision::sole();
        $this->assertSame($raumA, WrittenExamAssignment::find($aufsicht->written_exam_assignment_id)->room_id);
    }

    #[Test]
    public function platzkarten_gibt_es_nur_fuer_raeume_mit_vergebenen_plaetzen(): void
    {
        $zuordnung = $this->zuordnungen()->firstWhere(
            fn ($z) => $this->zuordnungen()->where('room_id', $z->room_id)->count() === 1
        );
        $adresse = route('written-exams.exports.room.seat-cards', [$zuordnung->written_exam_year_date_id, $zuordnung->room_id]);

        $this->get($adresse)->assertOk()->assertHeader('content-type', 'application/pdf');

        $zuordnung->seatAssignments()->delete();
        $this->get($adresse)->assertRedirect()->assertSessionHas('error', 'Für diesen Raum sind noch keine Sitzplätze vergeben.');
    }

    /** @return array<string, array{string, string, string}> */
    public static function raumnamen(): array
    {
        return [
            'nur Nummer' => ['002', 'Raum 002', '002'],
            'mit Buchstabe' => ['R101', 'Raum R101', 'R101'],
            'Raum steht schon da' => ['Raum 002', 'Raum 002', '002'],
            'eigener Name' => ['Aula', 'Aula', 'Aula'],
            'leer' => ['', 'Raum ?', '?'],
        ];
    }

    #[Test]
    #[DataProvider('raumnamen')]
    public function der_raumname_steht_nie_doppelt(string $eintrag, string $mitWort, string $ohneWort): void
    {
        $this->assertSame($mitWort, Room::mitWort($eintrag));
        $this->assertSame($ohneWort, Room::ohneWort($eintrag));
    }

    /** @return \Illuminate\Support\Collection<int, int> */
    private function termine(): \Illuminate\Support\Collection
    {
        return WrittenExamYearDate::whereDate('exam_date', self::TAG)->pluck('id');
    }

    /** @return \Illuminate\Database\Eloquent\Collection<int, WrittenExamAssignment> */
    private function zuordnungen(): \Illuminate\Database\Eloquent\Collection
    {
        return WrittenExamAssignment::whereIn('written_exam_year_date_id', $this->termine())->orderBy('id')->get();
    }

    private function aufsicht(WrittenExamAssignment $zuordnung): Supervision
    {
        return Supervision::create([
            'teacher_id' => Teacher::active()->first()->id,
            'room_id' => $zuordnung->room_id,
            'supervision_type' => 'waiting',
            'written_exam_assignment_id' => $zuordnung->id,
            'written_exam_year_date_id' => $zuordnung->written_exam_year_date_id,
        ]);
    }

    /** @param \Illuminate\Support\Collection<int, WrittenExamAssignment> $zuordnungen */
    private function speichern(\Illuminate\Support\Collection $zuordnungen): \Illuminate\Testing\TestResponse
    {
        $slots = [];
        foreach ($zuordnungen->groupBy('written_exam_year_date_id') as $termin => $gruppe) {
            $slot = ['date_id' => $termin, 'assignments' => [], 'nta_assignments' => []];
            foreach ($gruppe as $z) {
                if ($z->student_ids) {
                    $slot['nta_assignments'][] = ['room_id' => $z->room_id, 'course_id' => $z->course_id, 'student_ids' => $z->student_ids];
                    continue;
                }
                $slot['assignments'][] = ['room_id' => $z->room_id, 'course_ids' => [$z->course_id]];
            }
            $slots[] = $slot;
        }

        return $this->post(route('written-exams.dates.day-store', self::TAG), ['slots' => $slots]);
    }
}
