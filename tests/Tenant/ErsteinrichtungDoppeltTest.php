<?php

namespace Tests\Tenant;

use App\Models\School;
use App\Models\User;
use Illuminate\Support\Facades\Cache;

/**
 * „Einrichten“ zweimal geklickt (Windows-Test vom 29.12.2026): Der zweite
 * Aufruf lief neben dem ersten her und löschte im Fehlerzweig dessen Schule.
 */
class ErsteinrichtungDoppeltTest extends TenantTestCase
{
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
    }

    public function test_zweites_absenden_laesst_eine_schule_und_einen_zugang_uebrig(): void
    {
        $this->post(route('ersteinrichtung.store'), self::FORMULAR)->assertRedirect(route('dashboard'));
        // Angemeldet leitet die Seite weiter, abgemeldet gibt es sie nicht mehr.
        $this->post(route('ersteinrichtung.store'), self::FORMULAR)->assertRedirect(route('dashboard'));
        auth()->logout();
        $this->post(route('ersteinrichtung.store'), self::FORMULAR)->assertNotFound();

        $this->assertSame(['1234'], School::query()->pluck('school_number')->all());
        $this->assertSame(1, User::query()->count());
    }

    /** Der zweite Klick kommt, während der erste noch arbeitet: Er wartet und landet auf der Startseite. */
    public function test_ein_gleichzeitiger_zweiter_klick_wartet_und_meldet_an(): void
    {
        $this->post(route('ersteinrichtung.store'), self::FORMULAR);
        auth()->logout();

        // Die Sperre des ersten Aufrufs; sie läuft nach einer Sekunde ab.
        $this->assertTrue(Cache::store('file')->getStore()->lock('ersteinrichtung', 1)->get());

        $this->post(route('ersteinrichtung.store'), self::FORMULAR)->assertRedirect(route('dashboard'));

        $this->assertAuthenticated();
        $this->assertSame(1, School::query()->count());
        $this->assertSame(1, User::query()->count());
    }

    public function test_ein_wartender_aufruf_mit_falschem_passwort_wird_nicht_angemeldet(): void
    {
        $this->post(route('ersteinrichtung.store'), self::FORMULAR);
        auth()->logout();
        $this->assertTrue(Cache::store('file')->getStore()->lock('ersteinrichtung', 1)->get());

        $this->post(route('ersteinrichtung.store'), ['password' => 'falsch'] + self::FORMULAR)
            ->assertRedirect(route('login'));

        $this->assertGuest();
    }

    public function test_ein_fehler_beim_anlegen_hinterlaesst_nichts_und_nennt_keine_einzelheiten(): void
    {
        User::creating(fn () => throw new \RuntimeException('geheimer Pfad'));

        try {
            $this->post(route('ersteinrichtung.store'), self::FORMULAR)
                ->assertRedirect()
                ->assertSessionHas('error', fn (string $text): bool => ! str_contains($text, 'geheimer Pfad'));
        } finally {
            User::flushEventListeners();
        }

        $this->assertSame(0, School::query()->count());
        $this->assertSame(0, User::query()->count());
    }
}
