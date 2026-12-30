<?php

namespace Tests\Tenant;

use App\Models\User;
use App\Services\TenantBackupService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Tests\Tenant\Concerns\MitDateiDatenbank;

/** Der Dialog „Sicherung wiederherstellen“: auswählen, andere Datei, Anmeldung danach. */
class SicherungWiederherstellenTest extends TenantTestCase
{
    use MitDateiDatenbank;

    private function admin(): User
    {
        $school = $this->createTestSchool();

        return User::factory()->create(['school_id' => $school->school_number, 'role' => 'admin', 'is_active' => true]);
    }

    private function dienst(): TenantBackupService
    {
        return new TenantBackupService();
    }

    public function test_der_dialog_zeigt_beschreibung_datum_und_programmversion(): void
    {
        $admin = $this->admin();
        $this->dienst()->createBackup(null, 'auto');
        $this->travel(2)->seconds();
        $this->dienst()->createBackup(null, 'vor Neuimport Stundenplan');

        $this->actingAs($admin)->get(route('backups.index'))
            ->assertOk()
            ->assertSee('Sicherung wiederherstellen …')
            ->assertSee('Tägliche automatische Sicherung')
            ->assertSee('vor Neuimport Stundenplan')
            ->assertSee('Abiplaner ' . config('abiplaner.version'))
            ->assertSee(now()->format('d.m.Y'));
    }

    public function test_wiederherstellen_meldet_sofort_und_nennt_die_sicherung_davor(): void
    {
        $admin = $this->admin();
        $sicherung = $this->dienst()->createBackup(null, 'stand')['filename'];
        DB::table('schools')->update(['name' => 'Später geändert']);
        DB::table('sessions')->insert(['id' => 'fremd', 'payload' => '', 'last_activity' => time()]);

        $antwort = $this->actingAs($admin)->post(route('backups.restore'), ['filename' => $sicherung]);

        $antwort->assertRedirect(route('backups.index'));
        $this->assertStringContainsString('vor-wiederherstellung', (string) session('success'));
        $this->assertAuthenticatedAs($admin);
        $this->assertDatabaseMissing('schools', ['name' => 'Später geändert']);
        $this->assertDatabaseMissing('sessions', ['id' => 'fremd']);
        $this->assertCount(2, $this->dienst()->listBackups());
    }

    public function test_wer_in_der_sicherung_kein_schuladmin_ist_muss_sich_neu_anmelden(): void
    {
        $admin = $this->admin();
        // Dieselbe Benutzernummer gehört in der Sicherung jemand anderem.
        DB::table('users')->where('id', $admin->id)->update(['email' => 'anders@example.test']);
        $sicherung = $this->dienst()->createBackup(null, 'fremd')['filename'];
        DB::table('users')->where('id', $admin->id)->update(['email' => $admin->email]);

        $this->actingAs($admin)->post(route('backups.restore'), ['filename' => $sicherung])
            ->assertRedirect(route('login'))
            ->assertSessionHas('status');
        $this->assertGuest();
    }

    public function test_andere_datei_wird_geprueft_abgelegt_und_ausgewaehlt(): void
    {
        $admin = $this->admin();
        $dienst = $this->dienst();
        $name = $dienst->createBackup(null, 'stick')['filename'];
        $ordner = $dienst->sicherungsVerzeichnis() . DIRECTORY_SEPARATOR;
        $inhalt = (string) file_get_contents($ordner . $name);
        $dienst->deleteBackup(null, $name);
        DB::table('schools')->update(['name' => 'Später geändert']);

        $datei = UploadedFile::fake()->createWithContent('backup_2026-05-04_10-20-30_stick.sqlite.gz', $inhalt);
        $antwort = $this->actingAs($admin)->post(route('backups.einlesen'), ['datei' => $datei]);

        $liste = $dienst->listBackups();
        $this->assertCount(1, $liste);
        $antwort->assertRedirect(route('backups.index', ['wiederherstellen' => $liste[0]['filename']]));
        $this->assertSame('04.05.2026 10:20', $liste[0]['stand']->format('d.m.Y H:i'));
        $this->assertDatabaseHas('schools', ['name' => 'Später geändert']);

        // Zweimal dieselbe Datei: nicht doppelt ablegen.
        $datei = UploadedFile::fake()->createWithContent('kopie.sqlite.gz', $inhalt);
        $this->actingAs($admin)->post(route('backups.einlesen'), ['datei' => $datei]);
        $this->assertCount(1, $dienst->listBackups());

        // Ungepackt und ohne Datum im Namen: Der Dialog behauptet kein Datum.
        $roh = (string) gzdecode($inhalt);
        foreach ([1, 2] as $_) {
            $this->actingAs($admin)->post(route('backups.einlesen'), ['datei' => UploadedFile::fake()->createWithContent('kopie.sqlite', $roh)]);
        }
        $this->assertCount(2, $dienst->listBackups());
        $this->get(route('backups.index'))->assertOk()->assertSee('Eingelesen aus kopie.sqlite')->assertSee('eingelesen am ' . now()->format('d.m.Y'));

        $this->actingAs($admin)->post(route('backups.restore'), ['filename' => $liste[0]['filename']])
            ->assertRedirect(route('backups.index'));
        $this->assertDatabaseMissing('schools', ['name' => 'Später geändert']);
    }

    public function test_fremde_und_beschaedigte_dateien_werden_abgelehnt(): void
    {
        $admin = $this->admin();
        $fremd = tempnam(sys_get_temp_dir(), 'fremd');
        (new \PDO('sqlite:' . $fremd))->exec('CREATE TABLE irgendwas (id INTEGER)');

        foreach (['liste.sqlite' => 'a;b;c', 'fremd.sqlite' => (string) file_get_contents($fremd), 'kaputt.sqlite.gz' => (string) gzencode('kein SQLite')] as $name => $inhalt) {
            $this->actingAs($admin)
                ->post(route('backups.einlesen'), ['datei' => UploadedFile::fake()->createWithContent($name, $inhalt)])
                ->assertSessionHasErrors('datei');
        }
        unlink($fremd);

        $ordner = $this->dienst()->sicherungsVerzeichnis();
        $this->assertSame([], is_dir($ordner) ? array_values(array_diff((array) scandir($ordner), ['.', '..'])) : []);
    }

    public function test_nur_der_schuladmin_kommt_heran(): void
    {
        $admin = $this->admin();
        $planer = User::factory()->create(['school_id' => $admin->school_id, 'role' => 'planner', 'is_active' => true]);

        $this->actingAs($planer)->post(route('backups.einlesen'))->assertForbidden();
        $this->actingAs($planer)->post(route('backups.restore'))->assertForbidden();
    }
}
