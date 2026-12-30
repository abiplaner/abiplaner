<?php

namespace App\Console\Commands;

use App\Models\School;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;

/**
 * Notausgang „Passwort vergessen“ für den Schulserver (Docker):
 *
 *   docker compose exec abiplaner php artisan abiplaner:passwort lehrer@schule.de
 *   docker compose exec abiplaner php artisan abiplaner:passwort lehrer@schule.de --admin
 *
 * Setzt das Passwort eines Kontos neu, auf Wunsch mit Rolle Schuladmin. Gibt
 * es das Konto nicht, legt der Befehl es an (mit --admin als Schuladmin) —
 * so kommt man auch nach versehentlich gelöschtem letztem Schuladmin wieder
 * hinein. Beim Windows-Server ruft ihn der Startmenü-Eintrag „Passwort neu
 * setzen“ auf (desktop/server). Die Desktop-App hat keine Anmeldung.
 */
class PasswortSetzen extends Command
{
    protected $signature = 'abiplaner:passwort
                            {email? : E-Mail-Adresse des Kontos}
                            {--admin : Konto zum Schuladmin machen}
                            {--name= : Name, falls das Konto neu angelegt wird}';

    protected $description = 'Passwort eines Kontos neu setzen (legt es bei Bedarf an)';

    public function handle(): int
    {
        if (! School::query()->exists()) {
            $this->error('Es ist noch keine Schule eingerichtet. Bitte zuerst die Einrichtung im Browser durchlaufen.');

            return self::FAILURE;
        }

        [$email, $nutzer] = $this->kontoErfragen();
        if ($email === null) {
            return self::FAILURE;
        }

        $passwort = $this->passwortErfragen();
        if ($passwort === null) {
            return self::FAILURE;
        }

        // Ohne einen Schuladmin käme niemand mehr an die Verwaltung.
        $admin = $this->option('admin')
            || (! $nutzer instanceof User && ! User::query()->where('role', 'admin')->where('is_active', true)->exists());

        $nutzer ??= new User([
            'name' => (string) ($this->option('name') ?: strstr($email, '@', true)),
            'email' => $email,
            'role' => 'planner',
        ]);

        $nutzer->forceFill([
            'password' => Hash::make($passwort),
            'school_id' => School::query()->value('school_number'),
            'is_active' => true,
            'email_verified_at' => $nutzer->email_verified_at ?? now(),
        ]);
        if ($admin) {
            $nutzer->role = 'admin';
        }
        $nutzer->save();

        $this->info("Passwort für {$nutzer->email} ({$nutzer->rollenName()}) gesetzt.");

        return self::SUCCESS;
    }

    /**
     * @return array{0: ?string, 1: ?User} Adresse (null = abgebrochen) und vorhandenes Konto
     */
    private function kontoErfragen(): array
    {
        $email = trim((string) $this->argument('email'));

        while (true) {
            if ($email === '') {
                $email = trim((string) $this->ask('E-Mail-Adresse des Kontos (leer = abbrechen)'));
            }
            if ($email === '') {
                return [null, null];
            }

            $nutzer = User::query()->where('email', $email)->first();
            if ($nutzer instanceof User) {
                return [$email, $nutzer];
            }

            if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
                $this->error("„{$email}“ ist keine E-Mail-Adresse.");
            } else {
                $this->warn("Ein Konto {$email} gibt es nicht.");
                $vorhanden = User::query()->orderBy('email')->limit(20)->pluck('email');
                if ($vorhanden->isNotEmpty()) {
                    $this->line('Vorhandene Konten: ' . $vorhanden->implode(', '));
                }
                // Vorgabe „nein“: Ein Tippfehler soll kein Konto anlegen.
                $antwort = mb_strtolower(trim((string) $this->ask('Neues Konto anlegen? (ja/nein)', 'nein')));
                if (in_array($antwort, ['ja', 'j'], true)) {
                    return [$email, null];
                }
            }

            if (! $this->input->isInteractive()) {
                return [null, null];
            }
            $email = '';
        }
    }

    /** Fragt bis zu dreimal; null = kein brauchbares Passwort. */
    private function passwortErfragen(): ?string
    {
        for ($versuch = 1; $versuch <= 3; $versuch++) {
            $passwort = (string) $this->secret('Neues Passwort (die Eingabe bleibt unsichtbar)');
            $wiederholung = (string) $this->secret('Passwort wiederholen');

            // Die Windows-Konsole liefert Umlaute nicht als UTF-8; mit dem so
            // gespeicherten Passwort käme im Browser niemand hinein.
            if (PHP_OS_FAMILY === 'Windows' && preg_match('/[^\x20-\x7E]/', $passwort)) {
                $this->error('Bitte hier ein Passwort ohne Umlaute und ß wählen. Im Browser können Sie es danach beliebig ändern.');

                continue;
            }

            $pruefung = Validator::make(
                ['password' => $passwort, 'password_confirmation' => $wiederholung],
                ['password' => ['required', 'confirmed', Password::defaults()]],
            );
            if ($pruefung->passes()) {
                return $passwort;
            }
            foreach ($pruefung->errors()->all() as $fehler) {
                $this->error($fehler);
            }
        }

        $this->line('Das Passwort wurde nicht geändert.');

        return null;
    }
}
