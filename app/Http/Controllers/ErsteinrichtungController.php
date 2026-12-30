<?php

namespace App\Http\Controllers;

use App\Http\Middleware\DesktopZugang;
use App\Models\School;
use App\Models\User;
use App\Services\ActivityLogger;
use App\Support\Einrichtungscode;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules;
use Illuminate\View\View;

/**
 * Einrichtungsassistent der lokalen Edition (erster Start).
 *
 * Legt genau einmal die Schule und den ersten Nutzer an. Die Schule läuft
 * durch dieselbe stancl-Pipeline wie in der Web-Version (Variante A):
 * Datei anlegen, Tenant-Migrationen, TenantSeeder.
 *
 * Der erste Nutzer wird Schuladmin — das ist fast immer der
 * Oberstufenkoordinator, der Stammdaten pflegt und plant (User::isAdmin()).
 *
 * Erreichbar nur, solange es keine Schule gibt; danach 404. Die Weiterleitung
 * dorthin macht App\Http\Middleware\ErsteinrichtungErzwingen.
 */
class ErsteinrichtungController extends Controller
{
    public function show(): View
    {
        $this->nurVorDerEinrichtung();

        return view('ersteinrichtung');
    }

    /**
     * Ein Doppelklick auf „Einrichten“ schickt das Formular zweimal ab. Ohne
     * Sperre liefen beide Aufrufe nebeneinander; der zweite scheiterte an der
     * schon vorhandenen Schulnummer und löschte im Fehlerzweig die Schule des
     * ersten (Windows-Test vom 29.12.2026). Jetzt wartet der zweite und landet
     * dort, wo der erste hinführt.
     */
    public function store(Request $request): RedirectResponse
    {
        // Ausdrücklich der Datei-Cache: Er braucht keine Tabelle und sperrt
        // auch in der Entwicklung, wo der Standard-Cache die Datenbank ist.
        /** @var \Illuminate\Cache\FileStore $speicher */
        $speicher = Cache::store('file')->getStore();
        $sperre = $speicher->lock('ersteinrichtung', 180);
        $gewartet = ! $sperre->get();

        if ($gewartet) {
            try {
                $sperre->block(60);
            } catch (LockTimeoutException) {
                return back()->withInput($request->except('password', 'password_confirmation'))
                    ->with('error', 'Die Einrichtung läuft bereits. Bitte warten Sie einen Moment und laden Sie die Seite neu.');
            }
        }

        try {
            if ($gewartet && School::query()->exists()) {
                return $this->nachDemErstenAbsenden($request);
            }

            return $this->einrichten($request);
        } finally {
            $sperre->release();
        }
    }

    /** Der wartende zweite Klick: anmelden wie der erste, nichts mehr anlegen. */
    private function nachDemErstenAbsenden(Request $request): RedirectResponse
    {
        $angemeldet = Auth::attempt([
            'email' => $request->string('admin_email')->toString(),
            'password' => $request->string('password')->toString(),
        ]);

        if (! $angemeldet) {
            return redirect()->route('login');
        }

        $request->session()->regenerate();

        return $this->willkommen(School::query()->firstOrFail());
    }

    private function einrichten(Request $request): RedirectResponse
    {
        $this->nurVorDerEinrichtung();

        $daten = $request->validate([
            'einrichtungscode' => Einrichtungscode::noetig()
                ? ['bail', 'required', 'string', 'max:50', function (string $feld, mixed $wert, \Closure $fehler): void {
                    if (! Einrichtungscode::stimmt((string) $wert)) {
                        $fehler('Der Einrichtungscode stimmt nicht.');
                    }
                }]
                : ['exclude'],
            'school_number' => ['required', 'string', 'regex:/^[0-9]{4}$/'],
            'name' => ['required', 'string', 'max:255'],
            'short_name' => ['required', 'string', 'max:50'],
            'city' => ['nullable', 'string', 'max:100'],
            'admin_name' => ['required', 'string', 'max:255'],
            'admin_email' => ['required', 'string', 'email', 'max:255'],
            // Die Einzelplatz-App kennt keine Anmeldung (EinzelplatzAnmeldung).
            'password' => DesktopZugang::aktiv()
                ? ['exclude']
                : ['required', 'confirmed', Rules\Password::defaults()],
        ], [
            'einrichtungscode.required' => 'Bitte geben Sie den Einrichtungscode ein.',
            'school_number.regex' => 'Die Schulnummer hat vier Ziffern, ggf. mit führender Null.',
        ]);

        // Alles oder nichts: Scheitert ein Schritt, nimmt die Transaktion genau
        // das zurück, was dieser Aufruf angelegt hat — und nichts anderes. Eine
        // halb angelegte Schule würde den Assistenten sperren.
        try {
            [$schule, $nutzer] = DB::transaction(fn (): array => $this->anlegen($daten));
        } catch (\Throwable $e) {
            Log::error('Ersteinrichtung fehlgeschlagen: ' . $e->getMessage(), ['exception' => $e]);

            return back()->withInput($request->except('password', 'password_confirmation'))
                ->with('error', 'Die Schule konnte nicht angelegt werden. Es wurde nichts gespeichert; bitte versuchen Sie es noch einmal.');
        }

        Einrichtungscode::verwerfen();
        Auth::login($nutzer);
        $nutzer->anmeldungVermerken();
        $request->session()->regenerate();

        ActivityLogger::log('school_created', 'School', $schule->getKey(),
            "Ersteinrichtung: Schule {$schule->name} ({$schule->getKey()}) und Zugang {$nutzer->email} angelegt");

        return $this->willkommen($schule);
    }

    /**
     * @param array<string, mixed> $daten
     * @return array{0: School, 1: User}
     */
    private function anlegen(array $daten): array
    {
        $schule = School::create([
            'school_number' => $daten['school_number'],
            'name' => $daten['name'],
            'short_name' => $daten['short_name'],
            'city' => $daten['city'] ?? null,
            'state' => 'Bayern',
            'is_active' => true,
        ]);

        // Grunddaten der Schule (Räume, Zeitraster, Vorlagen). Früher hing das
        // an der stancl-Pipeline (InitializeTenantDatabase).
        if (Artisan::call('db:seed', ['--class' => 'TenantSeeder', '--force' => true]) !== 0) {
            throw new \RuntimeException('TenantSeeder: ' . trim(Artisan::output()));
        }

        $nutzer = User::create([
            'name' => $daten['admin_name'],
            'email' => $daten['admin_email'],
            'password' => Hash::make($daten['password'] ?? Str::random(40)),
            'role' => 'admin',
            'school_id' => $schule->getKey(),
            'is_active' => true,
        ]);
        // Nicht in $fillable; ohne Bestätigung sperrt die 'verified'-Middleware.
        $nutzer->forceFill(['email_verified_at' => now()])->save();

        return [$schule, $nutzer];
    }

    private function willkommen(School $schule): RedirectResponse
    {
        return redirect()->route('dashboard')
            ->with('success', "Willkommen! {$schule->name} ist eingerichtet.");
    }

    private function nurVorDerEinrichtung(): void
    {
        if (School::query()->exists()) {
            abort(404);
        }
    }
}
