<?php

namespace App\Services;

use App\Models\School;
use Carbon\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Sicherungen der Abiplaner-Datenbank (eine SQLite-Datei).
 *
 * Seit 22.11.2026 gibt es nur noch eine Datenbank für genau eine Schule —
 * Sicherung und Wiederherstellung betreffen immer die ganze Datei, also auch
 * die Benutzerkonten. Der Klassenname und der School-Parameter stammen aus
 * der Mandantenzeit; die Schule dient nur noch den Metadaten.
 *
 * Eine Sicherung ist eine konsistente Kopie per VACUUM INTO (auch während
 * gearbeitet wird), mit PHP gepackt: sicherung_<zeit>[_<slug>].sqlite.gz plus
 * .meta.json. Bis Version 1.0.4 begann der Name mit „backup_“; solche Dateien
 * gelten weiter. Kein exec(), kein gzip — beides gibt es auf Windows nicht.
 * Ablage: Ordner `sicherungen/` neben der Datenbankdatei.
 */
class TenantBackupService
{
    /** sicherung_<zeit>[_<slug>].sqlite.gz — nur Wortzeichen, Punkt, Bindestrich. */
    private const BACKUP_FILENAME_PATTERN = '/^[A-Za-z0-9._-]+\.(sqlite\.gz|sqlite)$/';

    /**
     * Validiert und säubert einen vom Client gelieferten Dateinamen (M1):
     * basename() gegen Path-Traversal, dazu ein striktes Namensmuster.
     *
     * @throws \InvalidArgumentException wenn der Name nicht dem Muster entspricht
     */
    public static function sanitizeBackupFilename(string $filename): string
    {
        $filename = basename($filename);

        if (preg_match(self::BACKUP_FILENAME_PATTERN, $filename) !== 1) {
            throw new \InvalidArgumentException("Ungültiger Name der Sicherungsdatei: {$filename}");
        }

        return $filename;
    }

    /** Größer wird eine entpackte Abiplaner-Datenbank nie; schützt vor vollgeschriebener Platte. */
    private const HOECHSTENS_ENTPACKT = 2 * 1024 ** 3;

    /** Verständliche Namen der Sicherungen, die Abiplaner selbst anlegt. */
    private const VON_SELBST = [
        'auto' => 'Tägliche automatische Sicherung',
        'vor-update' => 'Vor einem Programm-Update',
        'vor-wiederherstellung' => 'Vor einer Wiederherstellung',
        'vor-zuruecksetzen' => 'Vor dem Zurücksetzen',
        YearChangeWizardService::BACKUP_DESCRIPTION => 'Vor dem Schuljahreswechsel',
    ];

    /** Pfad der Datenbankdatei. */
    public function datenbankDatei(): string
    {
        return (string) config('database.connections.sqlite.database');
    }

    /** Ordner der Sicherungen (neben der Datenbankdatei). */
    public function sicherungsVerzeichnis(?School $school = null): string
    {
        $datei = $this->datenbankDatei();

        // :memory: (Tests) hat keinen Ordner — dirname() ergäbe '.', also
        // das Arbeitsverzeichnis.
        if ($datei === ':memory:' || $datei === '') {
            return storage_path('app' . DIRECTORY_SEPARATOR . 'sicherungen');
        }

        return dirname($datei) . DIRECTORY_SEPARATOR . 'sicherungen';
    }

    /**
     * Sicherung anlegen.
     *
     * @return array{filename: string, path: string, size: int|false, metadata: array<string, mixed>, created_at: \Illuminate\Support\Carbon}
     */
    public function createBackup(?School $school = null, ?string $description = null): array
    {
        $zeit = now()->format('Y-m-d_H-i-s');
        $filename = $description
            ? "sicherung_{$zeit}_" . \Str::slug($description) . '.sqlite.gz'
            : "sicherung_{$zeit}.sqlite.gz";

        $ordner = $this->sicherungsVerzeichnis();
        if (! is_dir($ordner) && ! mkdir($ordner, 0775, true) && ! is_dir($ordner)) {
            throw new \Exception("Sicherungsordner {$ordner} lässt sich nicht anlegen.");
        }

        $ziel = $ordner . DIRECTORY_SEPARATOR . $filename;
        $roh = $ordner . DIRECTORY_SEPARATOR . '.entsteht-' . $zeit . '.sqlite';

        try {
            // Konsistente Momentaufnahme, auch im WAL-Modus und bei laufenden
            // Schreibzugriffen. Über eine eigene Verbindung: VACUUM darf nicht
            // innerhalb einer Transaktion laufen, und Aufrufer wie der
            // Schuljahreswechsel sichern mitten in einer. Gesichert wird damit
            // der festgeschriebene Stand.
            $pdo = new \PDO('sqlite:' . $this->datenbankDatei());
            $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
            $pdo->exec('PRAGMA busy_timeout = 5000');
            $pdo->exec('VACUUM INTO ' . $pdo->quote($roh));
            $pdo = null;

            $this->packen($roh, $ziel);
        } finally {
            if (file_exists($roh)) {
                unlink($roh);
            }
        }

        if (! file_exists($ziel) || filesize($ziel) === 0) {
            throw new \Exception('Sicherungsdatei wurde nicht korrekt erstellt');
        }

        $metadata = $this->createBackupMetadata($ziel, $description);
        file_put_contents($ziel . '.meta.json', json_encode($metadata, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

        Log::info("Sicherung erstellt: {$filename} (" . filesize($ziel) . ' Bytes)');

        return [
            'filename' => $filename,
            'path' => 'sicherungen/' . $filename,
            'size' => filesize($ziel),
            'metadata' => $metadata,
            'created_at' => now(),
        ];
    }

    /**
     * Alle Sicherungen, neueste zuerst.
     *
     * @return list<array<string, mixed>>
     */
    public function listBackups(?School $school = null): array
    {
        $ordner = $this->sicherungsVerzeichnis();
        if (! is_dir($ordner)) {
            return [];
        }

        $aktuell = count($this->getMigrationsList());
        $backups = [];

        foreach (array_diff(scandir($ordner) ?: [], ['..', '.']) as $file) {
            if (preg_match(self::BACKUP_FILENAME_PATTERN, $file) !== 1) {
                continue;
            }

            $pfad = $ordner . DIRECTORY_SEPARATOR . $file;
            $metadata = null;
            $compatible = null;
            $outdated = null;

            if (file_exists($pfad . '.meta.json')) {
                $metadata = json_decode((string) file_get_contents($pfad . '.meta.json'), true);
                $imBackup = (int) ($metadata['migration_count'] ?? 0);
                $compatible = $imBackup <= $aktuell;
                $outdated = $imBackup < $aktuell;
            }

            $beschreibung = trim((string) ($metadata['description'] ?? ''));

            $backups[] = [
                'filename' => $file,
                'bezeichnung' => self::VON_SELBST[$beschreibung] ?? ($beschreibung !== '' ? $beschreibung : 'Ohne Beschreibung'),
                // Ohne Datum im Dateinamen ist unbekannt, von wann die Daten sind.
                'stand_unbekannt' => isset($metadata['eingelesen_am']) && ! isset($metadata['created_at']),
                'stand' => $this->stand($file, is_array($metadata) ? $metadata : [], $pfad),
                'programmversion' => is_string($metadata['app_version'] ?? null) ? $metadata['app_version'] : null,
                'path' => 'sicherungen/' . $file,
                'size' => filesize($pfad),
                'size_human' => $this->formatBytes((int) filesize($pfad)),
                'created_at' => Carbon::createFromTimestamp((int) filemtime($pfad), config('app.timezone')),
                'metadata' => $metadata,
                'compatible' => $compatible,
                'outdated' => $outdated,
            ];
        }

        usort($backups, fn ($a, $b) => $b['created_at'] <=> $a['created_at']);

        return $backups;
    }

    /**
     * Von wann ist der gesicherte Stand? Das Dateidatum taugt dafür nicht: Es
     * ändert sich beim Kopieren und beim Übernehmen einer fremden Datei.
     *
     * @param array<string, mixed> $metadata
     */
    private function stand(string $dateiname, array $metadata, string $pfad): Carbon
    {
        try {
            if (is_string($metadata['created_at'] ?? null)) {
                return Carbon::parse($metadata['created_at'])->timezone(config('app.timezone'));
            }
        } catch (\Throwable) {
            // weiter mit dem Dateinamen
        }

        return self::zeitAusDateiname($dateiname) ?? Carbon::createFromTimestamp((int) filemtime($pfad), config('app.timezone'));
    }

    private static function zeitAusDateiname(string $dateiname): ?Carbon
    {
        if (preg_match('/^(?:sicherung|backup)_(\d{4}-\d{2}-\d{2}_\d{2}-\d{2}-\d{2})/', $dateiname, $treffer) !== 1) {
            return null;
        }
        $zeit = Carbon::createFromFormat('Y-m-d_H-i-s', $treffer[1], config('app.timezone'));

        return $zeit instanceof Carbon ? $zeit : null;
    }

    /**
     * Eine Sicherung von anderswo (USB-Stick, anderer Rechner) prüfen und in
     * den Sicherungsordner legen. An der laufenden Datenbank ändert das nichts;
     * wiederhergestellt wird danach wie jede andere Sicherung.
     *
     * @return string Dateiname im Sicherungsordner
     *
     * @throws \RuntimeException mit einer Meldung für den Benutzer
     */
    public function einlesen(string $quelle, string $originalname): string
    {
        $anfang = (string) file_get_contents($quelle, false, null, 0, 16);
        $gepackt = str_starts_with($anfang, "\x1f\x8b");
        if (! $gepackt && $anfang !== "SQLite format 3\0") {
            throw new \RuntimeException('Das ist keine Sicherung von Abiplaner. Sicherungen heißen „sicherung_….sqlite.gz“, ältere „backup_….sqlite.gz“.');
        }

        // Liegt sie schon im Ordner? Dann nicht doppelt ablegen.
        $pruefsumme = hash_file('sha256', $quelle);
        foreach ($this->listBackups() as $vorhanden) {
            if (in_array($pruefsumme, [$vorhanden['metadata']['checksum'] ?? null, $vorhanden['metadata']['quelle_checksum'] ?? null], true)) {
                return $vorhanden['filename'];
            }
        }

        $ordner = $this->sicherungsVerzeichnis();
        if (! is_dir($ordner) && ! mkdir($ordner, 0775, true) && ! is_dir($ordner)) {
            throw new \RuntimeException("Sicherungsordner {$ordner} lässt sich nicht anlegen.");
        }
        $kennung = now()->format('Y-m-d_H-i-s') . '_eingelesen-' . bin2hex(random_bytes(3));
        $roh = $ordner . DIRECTORY_SEPARATOR . '.' . $kennung . '.sqlite';
        $ziel = $ordner . DIRECTORY_SEPARATOR . 'sicherung_' . $kennung . '.sqlite.gz';

        try {
            $gepackt ? $this->entpacken($quelle, $roh) : copy($quelle, $roh);
            $inhalt = $this->datenbankPruefen($roh);

            if (count($inhalt['migrations']) > count($this->getMigrationsList())) {
                throw new \RuntimeException('Die Sicherung stammt aus einer neueren Programmversion. Bitte aktualisieren Sie zuerst Abiplaner.');
            }

            $gepackt ? copy($quelle, $ziel) : $this->packen($roh, $ziel);
            $stand = self::zeitAusDateiname($originalname);
            file_put_contents($ziel . '.meta.json', json_encode([
                'backup_version' => '2.0',
                'created_at' => $stand?->toIso8601String(),
                'eingelesen_am' => now()->toIso8601String(),
                'quelle_checksum' => $pruefsumme,
                'school_number' => $inhalt['school_number'],
                'school_name' => $inhalt['school_name'],
                'description' => 'Eingelesen aus ' . mb_substr(mb_scrub(basename($originalname)), 0, 120),
                'app_version' => null,
                'schema_version' => (string) (end($inhalt['migrations']) ?: 'none'),
                'migrations' => $inhalt['migrations'],
                'migration_count' => count($inhalt['migrations']),
                'last_migration' => (string) (end($inhalt['migrations']) ?: 'none'),
                'checksum' => hash_file('sha256', $ziel),
                'checksum_algorithm' => 'sha256',
                'compressed' => true,
                'size_bytes' => filesize($ziel),
                'table_count' => $inhalt['tabellen'],
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        } catch (\PDOException) {
            throw new \RuntimeException('Die Datei ist beschädigt oder keine Datenbank von Abiplaner.');
        } finally {
            foreach (['', '-wal', '-shm', '-journal'] as $endung) {
                if (file_exists($roh . $endung)) {
                    @unlink($roh . $endung);
                }
            }
        }

        Log::info('Sicherung eingelesen: ' . basename($ziel));

        return basename($ziel);
    }

    /**
     * Ist die Datei eine unbeschädigte Abiplaner-Datenbank?
     *
     * @return array{migrations: list<string>, tabellen: int, school_number: ?string, school_name: ?string}
     */
    private function datenbankPruefen(string $datei): array
    {
        $pdo = new \PDO('sqlite:' . $datei);
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $wert = fn (string $sql): mixed => $pdo->query($sql)->fetchColumn();

        $eigene = (int) $wert("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name IN ('schools', 'migrations', 'users')");
        if ($wert('PRAGMA integrity_check') !== 'ok' || $eigene !== 3) {
            throw new \RuntimeException('Die Datei ist beschädigt oder keine Datenbank von Abiplaner.');
        }
        $schule = $pdo->query('SELECT school_number, name FROM schools LIMIT 1')->fetch(\PDO::FETCH_ASSOC) ?: [];

        return [
            'migrations' => array_values(array_map(strval(...), $pdo->query('SELECT migration FROM migrations ORDER BY id')->fetchAll(\PDO::FETCH_COLUMN))),
            'tabellen' => (int) $wert("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%'"),
            'school_number' => isset($schule['school_number']) ? (string) $schule['school_number'] : null,
            'school_name' => isset($schule['name']) ? (string) $schule['name'] : null,
        ];
    }

    public function deleteBackup(?School $school, string $filename): void
    {
        $filename = self::sanitizeBackupFilename($filename);
        $pfad = $this->sicherungsVerzeichnis() . DIRECTORY_SEPARATOR . $filename;

        if (! file_exists($pfad)) {
            throw new \Exception("Sicherungsdatei nicht gefunden: {$filename}");
        }

        unlink($pfad);
        if (file_exists($pfad . '.meta.json')) {
            unlink($pfad . '.meta.json');
        }

        Log::info("Sicherung gelöscht: {$filename}");
    }

    /**
     * Datenbank durch eine Sicherung ersetzen.
     *
     * Ablauf: Prüfsumme und Version prüfen → Sicherheitskopie des jetzigen
     * Stands → Sicherung entpacken und prüfen (integrity_check) → Verbindung
     * schließen → Datei austauschen → fehlende Migrationen nachziehen
     * (Sicherung aus einer älteren Programmversion).
     *
     * @return string Dateiname der Sicherung vom Stand unmittelbar davor
     */
    public function restoreBackup(?School $school, string $filename): string
    {
        $filename = self::sanitizeBackupFilename($filename);
        $backupPath = $this->sicherungsVerzeichnis() . DIRECTORY_SEPARATOR . $filename;

        if (! file_exists($backupPath)) {
            throw new \Exception("Sicherungsdatei nicht gefunden: {$filename}");
        }
        $this->validateBackupCompatibility($backupPath);

        $ziel = $this->datenbankDatei();
        $neu = $ziel . '.wiederherstellung';

        Log::warning('Wiederherstellung aus ' . $filename);
        $vorher = $this->createBackup(null, 'vor-wiederherstellung')['filename'];

        try {
            str_ends_with($backupPath, '.gz')
                ? $this->entpacken($backupPath, $neu)
                : copy($backupPath, $neu);

            $pruefung = new \PDO('sqlite:' . $neu);
            $pruefung->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
            $ergebnis = $pruefung->query('PRAGMA integrity_check')->fetchColumn();
            $hatSchulen = (bool) $pruefung
                ->query("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = 'schools'")
                ->fetchColumn();
            $pruefung = null;

            if ($ergebnis !== 'ok' || ! $hatSchulen) {
                throw new \Exception('Die Sicherung ist beschädigt oder keine Abiplaner-Datenbank.');
            }

            DB::disconnect();

            foreach ([$ziel . '-wal', $ziel . '-shm'] as $begleiter) {
                if (file_exists($begleiter)) {
                    @unlink($begleiter);
                }
            }

            if (! @rename($neu, $ziel)) {
                throw new \Exception(
                    'Die Datenbank ist gerade geöffnet und lässt sich nicht ersetzen. '
                    . 'Bitte alle anderen Nutzer abmelden lassen und erneut versuchen.'
                );
            }
        } finally {
            if (file_exists($neu)) {
                @unlink($neu);
            }
        }

        DB::reconnect();
        Artisan::call('migrate', ['--force' => true]);

        Log::info('Wiederherstellung abgeschlossen: ' . $filename);

        return $vorher;
    }

    /**
     * Datenbank komplett zurücksetzen: Danach ist Abiplaner wie neu
     * installiert und startet mit dem Einrichtungsassistenten.
     *
     * Vorher entsteht eine Sicherung „vor-zuruecksetzen“; sie bleibt im
     * Sicherungsordner und lässt sich nach der neuen Einrichtung unter
     * „Sicherungen“ wiederherstellen. Die alte Datei wird erst gelöscht, wenn
     * die neue fertig ist — scheitert der Neuaufbau, kommt sie zurück.
     *
     * @return string Dateiname der Sicherung vor dem Zurücksetzen
     */
    public function zuruecksetzen(): string
    {
        $datei = $this->datenbankDatei();
        if ($datei === ':memory:' || $datei === '') {
            throw new \Exception('Diese Datenbank lässt sich nicht zurücksetzen.');
        }

        Log::warning('Datenbank wird zurückgesetzt');
        $sicherung = $this->createBackup(null, 'vor-zuruecksetzen')['filename'];

        $beiseite = $datei . '.zuruecksetzen-' . now()->format('YmdHis');

        DB::disconnect();
        foreach ([$datei . '-wal', $datei . '-shm'] as $begleiter) {
            if (file_exists($begleiter)) {
                @unlink($begleiter);
            }
        }
        if (! @rename($datei, $beiseite)) {
            DB::reconnect();
            throw new \Exception(
                'Die Datenbank ist gerade geöffnet und lässt sich nicht ersetzen. '
                . 'Bitte alle anderen Nutzer abmelden lassen und erneut versuchen.'
            );
        }

        try {
            touch($datei);
            DB::reconnect();
            if (Artisan::call('abiplaner:vorbereiten') !== 0) {
                throw new \Exception(trim(Artisan::output()) ?: 'Neuaufbau fehlgeschlagen.');
            }
        } catch (\Throwable $e) {
            DB::disconnect();
            @unlink($datei);
            @rename($beiseite, $datei);
            DB::reconnect();
            Log::error('Zurücksetzen fehlgeschlagen, alte Datenbank zurückgeholt: ' . $e->getMessage());

            throw new \Exception('Zurücksetzen fehlgeschlagen, die bisherigen Daten sind unverändert: ' . $e->getMessage());
        }

        @unlink($beiseite);
        Log::warning('Datenbank zurückgesetzt; Sicherung vorher: ' . $sicherung);

        return $sicherung;
    }

    /** Gibt es die Datenbankdatei? */
    public function tenantDatabaseExists(?School $school = null): bool
    {
        return is_file($this->datenbankDatei());
    }

    /** @return array<string, mixed> */
    private function createBackupMetadata(string $backupPath, ?string $description = null): array
    {
        $migrations = $this->getMigrationsList();
        $schule = School::query()->first();

        $tabellen = collect(DB::select(
            "SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%' ORDER BY name"
        ))->pluck('name')->all();

        return [
            'backup_version' => '2.0',
            'created_at' => now()->toIso8601String(),
            'school_number' => $schule?->school_number,
            'school_name' => $schule?->name,
            'description' => $description,
            'app_version' => (string) config('abiplaner.version'),
            'laravel_version' => app()->version(),
            'php_version' => phpversion(),
            'schema_version' => $migrations !== [] ? (string) end($migrations) : 'none',
            'migrations' => $migrations,
            'migration_count' => count($migrations),
            'last_migration' => $migrations !== [] ? (string) end($migrations) : 'none',
            'checksum' => hash_file('sha256', $backupPath),
            'checksum_algorithm' => 'sha256',
            'compressed' => str_ends_with($backupPath, '.gz'),
            'size_bytes' => filesize($backupPath),
            'tables' => $tabellen,
            'table_count' => count($tabellen),
        ];
    }

    /** @return list<string> */
    private function getMigrationsList(): array
    {
        try {
            return DB::table('migrations')->orderBy('id')->pluck('migration')->all();
        } catch (\Throwable $e) {
            Log::error('Migrationsliste nicht lesbar: ' . $e->getMessage());

            return [];
        }
    }

    private function validateBackupCompatibility(string $backupPath): void
    {
        $metaPfad = $backupPath . '.meta.json';
        if (! file_exists($metaPfad)) {
            Log::warning("Sicherung ohne Metadaten wird wiederhergestellt: {$backupPath}");

            return;
        }

        $metadata = json_decode((string) file_get_contents($metaPfad), true);
        if (! is_array($metadata)) {
            throw new \Exception('Die Angaben zur Sicherung sind beschädigt oder unlesbar!');
        }

        if (isset($metadata['checksum']) && hash_file('sha256', $backupPath) !== $metadata['checksum']) {
            throw new \Exception(
                "WARNUNG: Die Sicherungsdatei ist beschädigt oder wurde manipuliert!\n\n"
                . 'Das Wiederherstellen wurde aus Sicherheitsgründen abgebrochen.'
            );
        }

        $imBackup = (int) ($metadata['migration_count'] ?? 0);
        $aktuell = count($this->getMigrationsList());
        if ($imBackup > $aktuell) {
            throw new \Exception(
                "FEHLER: Die Sicherung stammt aus einer neueren Programmversion.\n\n"
                . 'Wiederherstellen nicht möglich! Bitte aktualisieren Sie zuerst die Anwendung.'
            );
        }
    }

    private function formatBytes(int $bytes, int $precision = 2): string
    {
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        for ($i = 0; $bytes > 1024 && $i < count($units) - 1; $i++) {
            $bytes /= 1024;
        }

        return round($bytes, $precision) . ' ' . $units[$i];
    }

    /** Datei mit PHP packen (gzip), in Blöcken statt ganz im Speicher. */
    private function packen(string $quelle, string $ziel): void
    {
        $ein = fopen($quelle, 'rb');
        $aus = gzopen($ziel, 'wb6');
        if ($ein === false || $aus === false) {
            throw new \Exception('Sicherungsdatei konnte nicht geschrieben werden.');
        }
        while (! feof($ein)) {
            gzwrite($aus, (string) fread($ein, 1 << 20));
        }
        fclose($ein);
        gzclose($aus);
    }

    private function entpacken(string $quelle, string $ziel): void
    {
        $ein = gzopen($quelle, 'rb');
        $aus = fopen($ziel, 'wb');
        if ($ein === false || $aus === false) {
            throw new \Exception('Sicherung konnte nicht entpackt werden.');
        }
        $geschrieben = 0;
        while (! gzeof($ein) && $geschrieben <= self::HOECHSTENS_ENTPACKT) {
            $stueck = gzread($ein, 1 << 20);
            if ($stueck === false || $stueck === '') {
                break;
            }
            $geschrieben += strlen($stueck);
            fwrite($aus, $stueck);
        }
        gzclose($ein);
        fclose($aus);
        if ($geschrieben > self::HOECHSTENS_ENTPACKT) {
            throw new \RuntimeException('Die Sicherung ist ungewöhnlich groß und wird nicht entpackt.');
        }
    }
}
