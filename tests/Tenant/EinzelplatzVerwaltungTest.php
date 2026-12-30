<?php

namespace Tests\Tenant;

use App\Http\Middleware\DesktopZugang;
use App\Models\GlobalCalendarEvent;
use App\Models\School;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;

/**
 * Rückmeldungen zur Einzelplatz-Version (27.11.2026): Sicherungsseite,
 * Zurücksetzen, Anmeldung, Rollen Schuladmin/Planer, deutsches
 * Profil, Schuljahr in Verwaltung und globalem Kalender.
 */
class EinzelplatzVerwaltungTest extends TenantTestCase
{
    private const TOKEN = 'testtoken-einzelplatz';

    protected School $school;

    protected User $admin;

    protected User $planer;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-27 10:00:00');

        $this->school = $this->createTestSchool();
        $this->admin = User::factory()->create([
            'name' => 'Ada Admin',
            'role' => 'admin',
            'school_id' => $this->school->school_number,
        ]);
        $this->planer = User::factory()->create([
            'name' => 'Paul Planer',
            'role' => 'planner',
            'school_id' => $this->school->school_number,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** Desktop-Modus: Token setzen und das Cookie der App mitschicken. */
    private function alsDesktop(): static
    {
        config(['abiplaner.desktop_token' => self::TOKEN]);

        return $this->withUnencryptedCookie(DesktopZugang::COOKIE, hash('sha256', self::TOKEN));
    }

    // --- Sicherungen -----------------------------------------------------

    public function test_die_sicherungsseite_steht_im_layout_und_zeigt_den_speicherort(): void
    {
        $this->actingAs($this->admin)->get(route('backups.index'))
            ->assertOk()
            // Navigation = Layout wurde gerendert (vorher hing ein verwaistes
            // @else an der Layout-Komponente, die Seite kam ohne CSS).
            ->assertSee('Verwaltung')
            ->assertSee('Speicherort der Sicherungen')
            ->assertSee('Abiplaner zurücksetzen')
            ->assertDontSee('Im Explorer öffnen');
    }

    public function test_in_der_desktop_app_gibt_es_den_knopf_zum_ordner(): void
    {
        $antwort = $this->alsDesktop()->actingAs($this->admin)->get(route('backups.index'))->assertOk();
        $antwort->assertSee(match (PHP_OS_FAMILY) {
            'Windows' => 'Im Explorer öffnen',
            'Darwin' => 'Im Finder öffnen',
            default => 'Ordner öffnen',
        });
    }

    public function test_ordner_oeffnen_gibt_es_nur_in_der_desktop_app(): void
    {
        $this->actingAs($this->admin)->post(route('backups.ordner'))->assertNotFound();
    }

    public function test_planer_kommen_nicht_an_die_sicherungen(): void
    {
        $this->actingAs($this->planer)->get(route('backups.index'))->assertForbidden();
        $this->actingAs($this->planer)->post(route('backups.zuruecksetzen'), [
            'bestaetigung' => 'ZURÜCKSETZEN', 'password' => 'password',
        ])->assertForbidden();
    }

    public function test_zuruecksetzen_verlangt_wort_und_passwort(): void
    {
        $this->actingAs($this->admin)->post(route('backups.zuruecksetzen'), [
            'bestaetigung' => 'zurücksetzen', 'password' => 'falsch',
        ])->assertSessionHasErrors(['bestaetigung', 'password']);

        $this->assertTrue(School::query()->exists());
    }

    // --- Passwort vergessen ----------------------------------------------

    public function test_die_desktop_app_kommt_ohne_anmeldung_aus(): void
    {
        $this->alsDesktop()->get(route('dashboard'))->assertOk()->assertDontSee('Abmelden');
        $this->assertAuthenticatedAs($this->admin);

        $this->alsDesktop()->get(route('login'))->assertRedirect();
        $this->alsDesktop()->get(route('profile.edit'))
            ->assertOk()
            ->assertSee('Profilangaben')
            ->assertDontSee('Passwort ändern')
            ->assertDontSee('Konto löschen');
        $this->alsDesktop()->get(route('backups.index'))->assertOk()->assertDontSee('Ihr Passwort');
        $this->alsDesktop()->post(route('backups.zuruecksetzen'), ['bestaetigung' => 'falsch'])
            ->assertSessionHasErrors('bestaetigung')
            ->assertSessionDoesntHaveErrors('password');
    }

    public function test_die_desktop_app_meldet_kein_gesperrtes_konto_an(): void
    {
        $this->admin->update(['is_active' => false]);

        $this->alsDesktop()->get(route('dashboard'))->assertOk();
        $this->assertAuthenticatedAs($this->planer);
    }

    public function test_der_schulserver_verlangt_weiter_die_anmeldung(): void
    {
        $this->get(route('dashboard'))->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_die_einrichtung_in_der_desktop_app_fragt_kein_passwort_ab(): void
    {
        User::query()->delete();
        School::query()->delete();

        $this->alsDesktop()->get(route('ersteinrichtung.show'))->assertOk()->assertDontSee('Passwort');
        $this->alsDesktop()->post(route('ersteinrichtung.store'), [
            'school_number' => '1234',
            'name' => 'Gymnasium Neu',
            'short_name' => 'GN',
            'admin_name' => 'Erste Person',
            'admin_email' => 'erste@example.org',
        ])->assertSessionHasNoErrors()->assertRedirect(route('dashboard'));

        $this->alsDesktop()->get(route('dashboard'))->assertOk();
    }

    public function test_passwort_vergessen_auf_dem_server_schickt_eine_mail(): void
    {
        $this->get(route('password.request'))
            ->assertOk()
            ->assertSee('Link senden')
            ->assertDontSee('Ada Admin');

        // Unbekannte Adresse: dieselbe Antwort, kein Hinweis auf vorhandene Konten.
        $this->post(route('password.email'), ['email' => 'niemand@example.org'])
            ->assertSessionHas('status');
    }

    public function test_der_befehl_setzt_ein_passwort_und_macht_zum_schuladmin(): void
    {
        $this->artisan('abiplaner:passwort', ['email' => $this->planer->email, '--admin' => true])
            ->expectsQuestion('Neues Passwort (die Eingabe bleibt unsichtbar)', 'Befehl-Passwort-2026')
            ->expectsQuestion('Passwort wiederholen', 'Befehl-Passwort-2026')
            ->assertExitCode(0);

        $planer = $this->planer->fresh();
        $this->assertTrue($planer?->isAdmin());
        $this->assertTrue(Hash::check('Befehl-Passwort-2026', (string) $planer?->password));
    }

    public function test_ein_tippfehler_legt_kein_konto_an(): void
    {
        $this->artisan('abiplaner:passwort', ['email' => 'tippfehler@example.test'])
            ->expectsOutputToContain($this->planer->email)
            ->expectsQuestion('Neues Konto anlegen? (ja/nein)', 'nein')
            ->expectsQuestion('E-Mail-Adresse des Kontos (leer = abbrechen)', $this->planer->email)
            ->expectsQuestion('Neues Passwort (die Eingabe bleibt unsichtbar)', 'kurz')
            ->expectsQuestion('Passwort wiederholen', 'anders')
            ->expectsQuestion('Neues Passwort (die Eingabe bleibt unsichtbar)', 'Zweiter-Versuch-2026')
            ->expectsQuestion('Passwort wiederholen', 'Zweiter-Versuch-2026')
            ->assertExitCode(0);

        $this->assertFalse(User::query()->where('email', 'tippfehler@example.test')->exists());
        $this->assertTrue(Hash::check('Zweiter-Versuch-2026', (string) $this->planer->fresh()?->password));
        $this->assertFalse((bool) $this->planer->fresh()?->isAdmin());
    }

    public function test_ohne_schuladmin_wird_ein_neues_konto_schuladmin(): void
    {
        User::query()->where('role', 'admin')->update(['role' => 'planner']);

        $this->artisan('abiplaner:passwort', ['email' => 'neu@example.test'])
            ->expectsQuestion('Neues Konto anlegen? (ja/nein)', 'ja')
            ->expectsQuestion('Neues Passwort (die Eingabe bleibt unsichtbar)', 'Neues-Konto-2026')
            ->expectsQuestion('Passwort wiederholen', 'Neues-Konto-2026')
            ->assertExitCode(0);

        $this->assertTrue(User::query()->where('email', 'neu@example.test')->sole()->isAdmin());
    }

    // --- Rollen ------------------------------------------------------------

    public function test_der_schuladmin_plant_und_verwaltet(): void
    {
        $this->assertTrue($this->admin->isAdmin());
        $this->assertTrue($this->admin->isPlanner());
        $this->assertFalse($this->planer->isAdmin());

        $this->actingAs($this->admin)->get(route('dashboard'))->assertOk()->assertSee('Verwaltung');
        $this->actingAs($this->admin)->get(route('admin.users.index'))->assertOk()->assertSee('Schuladmin');
        $this->actingAs($this->planer)->get(route('admin.users.index'))->assertForbidden();
    }

    public function test_der_schuladmin_legt_einen_planer_an(): void
    {
        $this->actingAs($this->admin)->get(route('admin.users.index'))
            ->assertOk()->assertSee('Benutzer hinzufügen')->assertSee(route('admin.users.create'), false);
        $this->get(route('admin.users.create'))->assertOk()->assertSee('Benutzer erstellen');

        $neu = [
            'name' => 'Petra Planerin',
            'email' => 'petra@example.test',
            'password' => 'Planer-Passwort-2026',
            'password_confirmation' => 'anders',
            'role' => 'planner',
            'is_active' => 1,
        ];
        $this->post(route('admin.users.store'), $neu)->assertSessionHasErrors('password');
        $this->post(route('admin.users.store'), ['password_confirmation' => $neu['password']] + $neu)
            ->assertSessionHasNoErrors()->assertRedirect(route('admin.users.index'));

        $petra = User::query()->where('email', 'petra@example.test')->sole();
        $this->assertSame('planner', $petra->role);
        $this->assertTrue($petra->is_active);
        $this->assertSame($this->school->school_number, $petra->school_id);
        $this->assertTrue(Hash::check($neu['password'], $petra->password));
        // Eine Detailseite gibt es nicht (früher Fehler 500).
        $this->get('/admin/users/' . $petra->id)->assertMethodNotAllowed();
    }

    public function test_die_liste_zeigt_die_letzte_anmeldung_und_loescht_nicht_das_eigene_konto(): void
    {
        $this->planer->forceFill(['password' => Hash::make('Planer-Passwort-2026')])->save();
        $this->post(route('login'), ['email' => $this->planer->email, 'password' => 'falsch']);
        $this->assertNull($this->planer->fresh()?->last_login_at);
        $this->post(route('login'), ['email' => $this->planer->email, 'password' => 'Planer-Passwort-2026']);
        $this->assertAuthenticatedAs($this->planer);

        $this->actingAs($this->admin)->get(route('admin.users.index'))->assertOk()
            ->assertSee('27.11.2026 10:00')
            ->assertSee('action="' . route('admin.users.destroy', $this->planer) . '"', false)
            ->assertDontSee('action="' . route('admin.users.destroy', $this->admin) . '"', false);
        // Am Einzelplatz meldet sich niemand an.
        $this->alsDesktop()->get(route('admin.users.index'))->assertOk()->assertDontSee('Letzter Login');
    }

    public function test_angemeldet_bleiben_zaehlt_als_anmeldung(): void
    {
        $this->planer->forceFill(['remember_token' => 'merk-token', 'updated_at' => '2026-01-01 00:00:00'])->saveQuietly();
        $this->planer->anmeldungVermerken();
        $this->assertSame('2026-01-01', $this->planer->fresh()?->updated_at?->format('Y-m-d'));
        User::query()->update(['last_login_at' => null]);

        $guard = \Illuminate\Support\Facades\Auth::guard('web');
        $this->assertInstanceOf(\Illuminate\Auth\SessionGuard::class, $guard);

        $this->withCookie($guard->getRecallerName(), $this->planer->id . '|merk-token|' . $guard->hashPasswordForCookie($this->planer->password))
            ->get(route('dashboard'))->assertOk();

        $this->assertSame('2026-11-27 10:00', $this->planer->fresh()?->last_login_at?->format('Y-m-d H:i'));
    }

    public function test_der_letzte_schuladmin_bleibt(): void
    {
        $this->actingAs($this->admin)->put(route('admin.users.update', $this->admin), [
            'name' => $this->admin->name,
            'email' => $this->admin->email,
            'role' => 'planner',
            'is_active' => 1,
        ])->assertSessionHas('error');

        $this->assertTrue($this->admin->fresh()?->isAdmin());
    }

    public function test_die_einrichtung_macht_den_ersten_benutzer_zum_schuladmin(): void
    {
        User::query()->delete();
        School::query()->delete();

        $this->post(route('ersteinrichtung.store'), [
            'einrichtungscode' => \App\Support\Einrichtungscode::code(),
            'school_number' => '1234',
            'name' => 'Gymnasium Neu',
            'short_name' => 'GN',
            'admin_name' => 'Erste Person',
            'admin_email' => 'erste@example.org',
            'password' => 'Erst-Passwort-2026',
            'password_confirmation' => 'Erst-Passwort-2026',
        ])->assertRedirect(route('dashboard'));

        $this->assertSame('admin', User::query()->where('email', 'erste@example.org')->value('role'));
    }

    // --- Profil, Schuljahre --------------------------------------------------

    public function test_das_profil_ist_deutsch(): void
    {
        $this->actingAs($this->planer)->get(route('profile.edit'))
            ->assertOk()
            ->assertSee('Profilangaben')
            ->assertSee('Passwort ändern')
            ->assertSee('Konto löschen')
            ->assertDontSee('Profile Information');
    }

    public function test_schriftliche_pruefungen_heben_das_laufende_abitur_hervor(): void
    {
        $this->actingAs($this->admin)->get(route('admin.written-exam-slots.index'))
            ->assertOk()
            ->assertSee('Abitur 2027');
    }

    public function test_globaler_kalender_zeigt_das_gewaehlte_schuljahr(): void
    {
        $termin = fn (string $titel, string $datum) => GlobalCalendarEvent::query()->create([
            'title' => $titel,
            'event_date' => $datum,
            'event_type' => 'info',
        ]);
        $termin('Termin im laufenden Schuljahr', '2027-03-10');
        $termin('Termin im Vorjahr', '2026-03-10');

        $this->actingAs($this->admin)->get(route('admin.global-calendar.index'))
            ->assertOk()
            ->assertSee('2026/27')
            ->assertSee('Termin im laufenden Schuljahr')
            ->assertDontSee('Termin im Vorjahr');

        $this->actingAs($this->admin)->get(route('admin.global-calendar.index', ['schuljahr' => '2025/26']))
            ->assertOk()
            ->assertSee('Termin im Vorjahr')
            ->assertDontSee('Termin im laufenden Schuljahr');

        // „Alle“ zeigt auch das Vorjahr (die Stammdaten bringen viele Termine
        // mit; der spätere landet deshalb auf einer Folgeseite).
        $this->actingAs($this->admin)->get(route('admin.global-calendar.index', ['schuljahr' => 'alle']))
            ->assertOk()
            ->assertSee('Termin im Vorjahr');
    }
}
