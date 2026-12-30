<?php

namespace Tests\Tenant;

use App\Models\User;
use App\Services\VersionsHinweisService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;

/** Hinweis auf neue Versionen: nur Schulserver, nur Schuladmin. */
class VersionsHinweisTest extends TenantTestCase
{
    private User $admin;

    private User $planer;

    private string $datei;

    private ?string $vorher = null;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-30 10:00:00');
        Http::preventStrayRequests();
        $schule = $this->createTestSchool();
        $this->admin = User::factory()->create(['role' => 'admin', 'school_id' => $schule->school_number]);
        $this->planer = User::factory()->create(['role' => 'planner', 'school_id' => $schule->school_number]);
        $this->datei = storage_path('app/private/versionshinweis.json');
        $this->vorher = is_file($this->datei) ? (string) file_get_contents($this->datei) : null;
        @unlink($this->datei);
        config(['abiplaner.version' => '1.9.0', 'abiplaner.installation' => 'docker']);
    }

    protected function tearDown(): void
    {
        @unlink($this->datei);
        if ($this->vorher !== null) {
            file_put_contents($this->datei, $this->vorher);
        }
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function dienst(): VersionsHinweisService
    {
        return app(VersionsHinweisService::class);
    }

    private function antwort(mixed $version, string $notizen = ''): void
    {
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::preventStrayRequests();
        Http::fake(['abiplaner-bayern.de/*' => Http::response(['version' => $version, 'notes' => $notizen])]);
    }

    public function test_der_schuladmin_sieht_hinweis_neuerungen_und_anleitung(): void
    {
        $this->antwort('1.10.0', "Neu:\n<script>alert(1)</script>");
        $this->artisan('abiplaner:version-pruefen')->assertExitCode(0);

        $this->actingAs($this->admin)->get(route('dashboard'))->assertOk()
            ->assertSee('Neue Version 1.10.0')
            ->assertSee('docker compose pull')
            ->assertSee('<script>alert(1)</script>')
            ->assertDontSee('<script>alert(1)</script>', false);
        $this->actingAs($this->planer)->get(route('dashboard'))->assertOk()->assertDontSee('1.10.0');
        $this->actingAs($this->planer)->get(route('admin.version.index'))->assertForbidden();

        config(['abiplaner.windows_dienst' => true]);
        $this->actingAs($this->admin)->get(route('dashboard'))
            ->assertSee('Abiplaner-Server-Setup.exe')->assertDontSee('docker compose');
        // Die Anfrage verrät nichts über die Schule.
        Http::assertSent(fn ($anfrage) => $anfrage->header('User-Agent') === ['Abiplaner'] && $anfrage->body() === ''
            && $anfrage->url() === 'https://abiplaner-bayern.de/downloads/desktop/latest.json');
    }

    public function test_ausblenden_gilt_nur_fuer_diese_version(): void
    {
        $this->antwort('1.10.0');
        $this->dienst()->pruefen();
        $this->actingAs($this->admin)->post(route('admin.version.ausblenden'), ['version' => '1.10.0'])->assertRedirect(route('dashboard'));
        $this->assertNull($this->dienst()->hinweisFuer($this->admin));
        $this->get(route('admin.version.index'))->assertSee('Version 1.10.0 ist da');

        $this->antwort('1.10.1');
        $this->dienst()->pruefen();
        $this->assertSame('1.10.1', $this->dienst()->hinweisFuer($this->admin)['version'] ?? null);
    }

    public function test_gleiche_aeltere_und_vorabversionen_sind_keine_neuen(): void
    {
        foreach (['1.9.0', '1.8.9', '1.10.0-beta', 'v2', ['x'], null] as $version) {
            $this->antwort($version);
            $this->dienst()->pruefen();
            $this->assertNull($this->dienst()->neuere(), json_encode($version) ?: '');
        }
    }

    public function test_ohne_internet_bleibt_der_letzte_stand_und_die_seite_sagt_es(): void
    {
        $this->antwort('1.10.0');
        $this->dienst()->pruefen();
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(fn () => throw new ConnectionException('geheimer Rechnername'));

        $this->actingAs($this->admin)->followingRedirects()->post(route('admin.version.pruefen'))->assertOk()
            ->assertSee('nicht erreicht')->assertSee('releases/latest', false)
            ->assertDontSee('geheimer Rechnername')->assertSee('Version 1.10.0 ist da');
    }

    public function test_geprueft_wird_einmal_am_tag_und_nur_eingeschaltet(): void
    {
        $this->antwort('1.9.0');
        $this->assertTrue($this->dienst()->faellig());
        $this->artisan('abiplaner:version-pruefen');
        $this->artisan('abiplaner:version-pruefen');
        Http::assertSentCount(1);
        Carbon::setTestNow('2026-12-31 10:00:00');
        $this->assertTrue($this->dienst()->faellig());

        $this->actingAs($this->admin)->post(route('admin.version.schalten'), ['an' => 0]);
        $this->assertFalse($this->dienst()->faellig());
        $this->get(route('admin.version.index'))->assertSee('Tägliche Nachfrage einschalten');
    }

    public function test_ausserhalb_des_schulservers_gibt_es_nichts_davon(): void
    {
        config(['abiplaner.installation' => null]);
        $this->assertFalse($this->dienst()->faellig());
        $this->actingAs($this->admin)->get(route('admin.version.index'))->assertNotFound();
        $this->get(route('dashboard'))->assertDontSee(route('admin.version.index'));
    }

    public function test_die_desktop_app_bietet_die_suche_nach_updates_an(): void
    {
        $admin = $this->admin;
        config(['abiplaner.windows_dienst' => false, 'abiplaner.installation' => null, 'abiplaner.desktop_token' => 'geheim']);
        $this->withoutMiddleware(\App\Http\Middleware\DesktopZugang::class);

        $this->actingAs($admin)->get(route('admin.version.index'))->assertOk()
            ->assertSee('Nach Updates suchen')->assertSee(route('admin.version.desktop-suche'));
        // Die Desktop-Hülle fängt genau diesen Pfad ab.
        $pfad = (string) parse_url(route('admin.version.desktop-suche'), PHP_URL_PATH);
        $this->assertStringContainsString('"' . $pfad . '"', (string) file_get_contents(base_path('desktop/src-tauri/src/aktualisierung.rs')));

        config(['abiplaner.desktop_token' => '']);
        $this->actingAs($admin)->get(route('admin.version.index'))->assertNotFound();
        $this->actingAs($admin)->get(route('admin.version.desktop-suche'))->assertNotFound();
    }

    public function test_die_version_stimmt_mit_der_desktop_app_ueberein(): void
    {
        $tauri = json_decode((string) file_get_contents(base_path('desktop/src-tauri/tauri.conf.json')), true);
        $this->assertSame($tauri['version'], (require config_path('abiplaner.php'))['version']);
    }
}
