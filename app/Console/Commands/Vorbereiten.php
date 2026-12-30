<?php

namespace App\Console\Commands;

use App\Http\Middleware\DesktopZugang;
use App\Support\Einrichtungscode;
use App\Support\Importablage;
use Illuminate\Console\Command;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;

/**
 * Bereitet die Datenbank vor jedem Start vor. Die Desktop-App ruft den
 * Befehl auf, bevor sie das Fenster öffnet, der Docker-Container beim Start.
 * Mehrfach aufrufbar:
 *
 *   1. Ordner und Datenbankdatei anlegen, falls sie fehlen.
 *   2. Stehen Migrationen an (Programm-Update), vorher sichern — so ist der
 *      Stand vor dem Update immer wiederherstellbar.
 *   3. Migrationen einspielen.
 *   4. Beim allerersten Start die Stammdaten (DatabaseSeeder), sonst die
 *      Hilfekapitel auffrischen (hilfe:einspielen lässt redigierte stehen)
 *      und die bayernweiten Termine abgleichen (termine:einspielen).
 *   5. Einmal täglich eine automatische Sicherung.
 *   6. Liegen gebliebene Importdateien (Namen von Schülern!) entfernen.
 *   7. Desktop-App und Windows-Server, nur nach einem Update: alle
 *      Blade-Vorlagen übersetzen.
 *   8. Schulserver vor der Einrichtung: Einrichtungscode ausgeben.
 *
 * Die Schule selbst legt der Einrichtungsassistent an.
 */
class Vorbereiten extends Command
{
    protected $signature = 'abiplaner:vorbereiten';

    protected $description = 'Datenbank anlegen, vor Updates sichern, migrieren, Stammdaten einspielen';

    public function handle(Migrator $migrator): int
    {
        $datei = (string) config('database.connections.sqlite.database');
        $ordner = dirname($datei);

        if (! is_dir($ordner) && ! mkdir($ordner, 0775, true) && ! is_dir($ordner)) {
            $this->error("Datenordner {$ordner} lässt sich nicht anlegen.");

            return self::FAILURE;
        }

        if (! file_exists($datei)) {
            touch($datei);
            $this->info("Neue Datenbank angelegt: {$datei}");
        }

        $this->schritt('Datenbank wird geprüft');
        $ersterStart = ! Schema::hasTable('migrations');
        $hatSchule = ! $ersterStart && Schema::hasTable('schools') && DB::table('schools')->exists();

        // Vor einem Update sichern: Gibt es Migrationen, die noch nicht liefen?
        if ($hatSchule && $this->stehenMigrationenAn($migrator)) {
            $this->schritt('Sicherung vor dem Update');
            $this->info('Programm-Update erkannt: Sicherung vor dem Einspielen …');
            if ($this->call('abiplaner:sichern', ['--art' => 'vor-update', '--keep' => 10]) !== self::SUCCESS) {
                $this->error('Ohne Sicherung kein Update der Datenbank. Abbruch.');

                return self::FAILURE;
            }
        }

        $this->schritt('Datenbank wird aktualisiert');
        if ($this->call('migrate', ['--force' => true]) !== self::SUCCESS) {
            return self::FAILURE;
        }

        // Zweites Merkmal für den ersten Start (falls er beim Seeden abbrach):
        // keine Prüfungsperiode.
        if ($ersterStart || DB::table('exam_periods')->doesntExist()) {
            $this->schritt('Stammdaten werden eingespielt');
            $this->info('Erster Start: Stammdaten werden eingespielt …');
            $this->call('db:seed', ['--force' => true]);
        } else {
            $this->schritt('Hilfe und Termine werden abgeglichen');
            $this->call('hilfe:einspielen');
            // Neue Schuljahre und Berichtigungen aus database/data/termine.
            // Ein Fehler darin meldet der Befehl selbst; der Start geht weiter.
            $this->call('termine:einspielen');
        }

        if ($hatSchule && ! $this->heuteSchonGesichert()) {
            $this->schritt('Tägliche Sicherung');
            $this->call('abiplaner:sichern', ['--art' => 'auto', '--keep' => 14]);
        }

        Importablage::aufraeumen();
        $this->vorlagenUebersetzen();
        $this->einrichtungscodeZeigen();

        return self::SUCCESS;
    }

    /**
     * Übersetzt alle Blade-Vorlagen, bevor der Webserver läuft.
     *
     * Sonst übersetzt sie der erste Aufruf jeder Seite. Kommen zwei Anfragen
     * gleichzeitig, ersetzen beide dieselbe Datei; Windows verweigert das, solange
     * die andere sie liest („Zugriff verweigert (code: 5)“) — ein 500er.
     *
     * Nur in der Desktop-App und beim Windows-Server und nur bei einer neuen
     * Programmversion: Der Docker-Container ruft ohnehin `artisan optimize` auf (docker/schule/start.sh),
     * in der Entwicklung sollen geänderte Vorlagen sofort wirken. Aus einer
     * laufenden Seite heraus (Sicherung einspielen) darf es nicht laufen.
     */
    private function vorlagenUebersetzen(): void
    {
        $gewuenscht = DesktopZugang::aktiv() || config('abiplaner.windows_dienst');
        if (! $gewuenscht || ! app()->runningInConsole()) {
            return;
        }

        $merker = storage_path('framework/vorlagen-stand.txt');
        $stand = $this->vorlagenStand();
        if (is_file($merker) && file_get_contents($merker) === $stand) {
            return;
        }

        $this->schritt('Seiten der neuen Version werden vorbereitet');
        try {
            if ($this->callSilently('view:cache') === self::SUCCESS) {
                file_put_contents($merker, $stand);
            }
        } catch (\Throwable $e) {
            // Kein Grund, den Start abzubrechen: Dann übersetzt wie bisher der
            // erste Aufruf der Seite, und der nächste Start versucht es erneut.
            $this->warn('Vorlagen nicht übersetzt: ' . $e->getMessage());
        }
    }

    private function einrichtungscodeZeigen(): void
    {
        if (! Einrichtungscode::noetig()) {
            return;
        }
        if (DB::table('schools')->exists()) {
            Einrichtungscode::verwerfen();

            return;
        }

        $this->line(str_repeat('=', 60));
        $this->line('  Einrichtungscode: ' . Einrichtungscode::code());
        $this->line('  Der Assistent im Browser fragt beim ersten Aufruf danach.');
        $this->line(str_repeat('=', 60));
    }

    /**
     * Kennung der ausgelieferten Vorlagen. Der Ordner gehört dazu, weil Laravel
     * die übersetzten Dateien nach dem vollen Pfad der Vorlage benennt.
     */
    private function vorlagenStand(): string
    {
        $teile = [resource_path('views'), (string) @filemtime(base_path('vendor/composer/installed.json'))];
        foreach (File::allFiles(resource_path('views')) as $datei) {
            $teile[] = $datei->getRelativePathname() . '|' . $datei->getSize() . '|' . $datei->getMTime();
        }
        sort($teile);

        return hash('sha256', implode("\n", $teile));
    }

    /**
     * Fortschrittsmarke für die Startanzeige der Desktop-App: laufzeit.rs
     * liest die Ausgabe zeilenweise und zeigt den Text im Startfenster.
     */
    private function schritt(string $text): void
    {
        $this->line('[schritt] ' . $text);
    }

    private function stehenMigrationenAn(Migrator $migrator): bool
    {
        $gelaufen = DB::table('migrations')->pluck('migration')->all();
        $vorhanden = array_keys($migrator->getMigrationFiles([database_path('migrations')]));

        return array_diff($vorhanden, $gelaufen) !== [];
    }

    private function heuteSchonGesichert(): bool
    {
        return collect(app(\App\Services\TenantBackupService::class)->listBackups())
            ->contains(fn (array $b): bool => str_contains($b['filename'], '_auto.')
                && $b['created_at']->isToday());
    }
}
