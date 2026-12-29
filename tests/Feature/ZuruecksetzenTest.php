<?php

namespace Tests\Feature;

use App\Models\School;
use App\Models\User;
use App\Services\TenantBackupService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * „Abiplaner zurücksetzen“ gegen eine echte Datenbankdatei: Danach ist die
 * Datenbank wie frisch installiert (Stammdaten ja, Schule und Konten nein),
 * und der vorige Stand liegt als Sicherung im Sicherungsordner.
 */
class ZuruecksetzenTest extends TestCase
{
    private string $ordner;

    private string $vorher;

    protected function setUp(): void
    {
        parent::setUp();

        $this->vorher = (string) config('database.connections.sqlite.database');
        $this->ordner = sys_get_temp_dir() . '/abiplaner-zuruecksetzen-' . bin2hex(random_bytes(4));
        mkdir($this->ordner);

        // „vorbereiten“ räumt alte Importdateien auf — hier nicht die echten.
        $this->app->useStoragePath($this->ordner . '/storage');
        File::makeDirectory($this->ordner . '/storage/framework', 0775, true);

        config(['database.connections.sqlite.database' => $this->ordner . '/abiplaner.sqlite']);
        DB::purge('sqlite');
        $this->assertSame(0, Artisan::call('abiplaner:vorbereiten'));
    }

    protected function tearDown(): void
    {
        DB::purge('sqlite');
        config(['database.connections.sqlite.database' => $this->vorher]);
        DB::purge('sqlite');

        File::deleteDirectory($this->ordner);

        parent::tearDown();
    }

    public function test_zuruecksetzen_leert_die_datenbank_und_sichert_vorher(): void
    {
        School::query()->create(['school_number' => '4321', 'name' => 'Altschule', 'short_name' => 'AS', 'state' => 'Bayern', 'is_active' => true]);
        User::factory()->create(['role' => 'admin', 'school_id' => '4321']);

        $dienst = app(TenantBackupService::class);
        $sicherung = $dienst->zuruecksetzen();

        $this->assertFalse(School::query()->exists());
        $this->assertSame(0, User::query()->count());
        $this->assertTrue(DB::table('subjects')->exists(), 'Stammdaten fehlen nach dem Zurücksetzen.');
        $this->assertFileExists($dienst->sicherungsVerzeichnis() . '/' . $sicherung);
        $this->assertStringContainsString('vor-zuruecksetzen', $sicherung);
        $this->assertSame([], glob($this->ordner . '/abiplaner.sqlite.zuruecksetzen-*'));
    }

    /** Vorlagen übersetzen: nur in der Desktop-App und nur einmal je Programmversion. */
    public function test_vorbereiten_uebersetzt_vorlagen_nur_bei_neuer_version(): void
    {
        File::makeDirectory($this->ordner . '/storage/framework/views');
        config(['view.compiled' => $this->ordner . '/storage/framework/views']);
        $merker = $this->ordner . '/storage/framework/vorlagen-stand.txt';
        $this->assertFileDoesNotExist($merker, 'Ohne Desktop-App darf nichts übersetzt werden.');

        $uebersetzt = function (): bool {
            $this->assertSame(0, Artisan::call('abiplaner:vorbereiten'));

            return str_contains(Artisan::output(), '[schritt] Seiten der neuen Version');
        };

        config(['abiplaner.desktop_token' => 'testtoken']);
        $this->assertTrue($uebersetzt());
        $this->assertFileExists($merker);
        $this->assertFalse($uebersetzt());

        File::put($merker, 'Stand der vorigen Version');
        $this->assertTrue($uebersetzt());
    }
}
