<?php

namespace Tests\Tenant;

use App\Models\School;
use App\Models\User;
use App\Http\Middleware\DesktopZugang;
use App\Support\Einrichtungscode;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Testing\TestResponse;

/**
 * „Einrichten“ zweimal geklickt (Windows-Test vom 29.12.2026): Der zweite
 * Aufruf lief neben dem ersten her und löschte im Fehlerzweig dessen Schule.
 */
class ErsteinrichtungDoppeltTest extends TenantTestCase
{
    private string $ablage;

    private const FORMULAR = [
        'school_number' => '1234',
        'name' => 'Gymnasium Neu',
        'short_name' => 'GN',
        'admin_name' => 'Erste Person',
        'admin_email' => 'erste@example.org',
        'password' => 'Erst-Passwort-2026',
        'password_confirmation' => 'Erst-Passwort-2026',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        User::query()->delete();
        School::query()->delete();

        $this->ablage = sys_get_temp_dir() . '/abiplaner-ersteinrichtung-' . bin2hex(random_bytes(4));
        $this->app->useStoragePath($this->ablage);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->ablage);

        parent::tearDown();
    }

    /** @param array<string, string> $felder */
    private function einrichten(array $felder = []): TestResponse
    {
        return $this->post(route('ersteinrichtung.store'), $felder + ['einrichtungscode' => Einrichtungscode::code()] + self::FORMULAR);
    }

    public function test_ohne_richtigen_einrichtungscode_entsteht_kein_konto(): void
    {
        $code = Einrichtungscode::code();
        $this->get(route('ersteinrichtung.show'))->assertOk()->assertSee('Einrichtungscode')->assertDontSee($code);

        $this->post(route('ersteinrichtung.store'), self::FORMULAR)->assertSessionHasErrors('einrichtungscode');
        $this->einrichten(['einrichtungscode' => 'AAAAA-AAAAA'])->assertSessionHasErrors('einrichtungscode');
        $this->einrichten(['einrichtungscode' => '-'])->assertSessionHasErrors('einrichtungscode');
        $this->assertSame(0, School::query()->count());

        // Klein und ohne Bindestrich geht auch; danach ist der Code verbraucht.
        $this->einrichten(['einrichtungscode' => strtolower(str_replace('-', ' ', $code))])->assertRedirect(route('dashboard'));
        $this->assertNotSame($code, Einrichtungscode::code());
    }

    public function test_der_befehl_zeigt_den_code_nur_vor_der_einrichtung(): void
    {
        $this->artisan('abiplaner:einrichtungscode')->expectsOutputToContain(Einrichtungscode::code())->assertSuccessful();
        $this->einrichten();
        $this->artisan('abiplaner:einrichtungscode')->expectsOutputToContain('schon eingerichtet')->assertSuccessful();
    }

    public function test_die_desktop_app_fragt_nicht_nach_einem_code(): void
    {
        config(['abiplaner.desktop_token' => 'probe']);
        $this->withUnencryptedCookie(DesktopZugang::COOKIE, hash('sha256', 'probe'))
            ->get(route('ersteinrichtung.show'))->assertOk()->assertDontSee('Einrichtungscode');
    }

    public function test_zweites_absenden_laesst_eine_schule_und_einen_zugang_uebrig(): void
    {
        $this->einrichten()->assertRedirect(route('dashboard'));
        // Angemeldet leitet die Seite weiter, abgemeldet gibt es sie nicht mehr.
        $this->einrichten()->assertRedirect(route('dashboard'));
        auth()->logout();
        $this->einrichten()->assertNotFound();

        $this->assertSame(['1234'], School::query()->pluck('school_number')->all());
        $this->assertSame(1, User::query()->count());
    }

    /** Der zweite Klick kommt, während der erste noch arbeitet: Er wartet und landet auf der Startseite. */
    public function test_ein_gleichzeitiger_zweiter_klick_wartet_und_meldet_an(): void
    {
        $this->einrichten();
        auth()->logout();

        // Die Sperre des ersten Aufrufs; sie läuft nach einer Sekunde ab.
        $this->assertTrue(Cache::store('file')->getStore()->lock('ersteinrichtung', 1)->get());

        $this->einrichten()->assertRedirect(route('dashboard'));

        $this->assertAuthenticated();
        $this->assertSame(1, School::query()->count());
        $this->assertSame(1, User::query()->count());
    }

    public function test_ein_wartender_aufruf_mit_falschem_passwort_wird_nicht_angemeldet(): void
    {
        $this->einrichten();
        auth()->logout();
        $this->assertTrue(Cache::store('file')->getStore()->lock('ersteinrichtung', 1)->get());

        $this->einrichten(['password' => 'falsch'])
            ->assertRedirect(route('login'));

        $this->assertGuest();
    }

    public function test_ein_fehler_beim_anlegen_hinterlaesst_nichts_und_nennt_keine_einzelheiten(): void
    {
        User::creating(fn () => throw new \RuntimeException('geheimer Pfad'));

        try {
            $this->einrichten()
                ->assertRedirect()
                ->assertSessionHas('error', fn (string $text): bool => ! str_contains($text, 'geheimer Pfad'));
        } finally {
            User::flushEventListeners();
        }

        $this->assertSame(0, School::query()->count());
        $this->assertSame(0, User::query()->count());
    }
}
