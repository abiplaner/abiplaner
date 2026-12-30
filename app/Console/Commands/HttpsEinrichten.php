<?php

namespace App\Console\Commands;

use App\Support\ServerHttps;
use Illuminate\Console\Command;

/**
 * Schreibt die Webserver-Einstellungen des Schulservers (siehe ServerHttps).
 * Läuft bei jedem Start vor dem Webserver: docker/schule/start.sh und
 * desktop/server/src/dienst.rs.
 */
class HttpsEinrichten extends Command
{
    protected $signature = 'abiplaner:https';

    protected $description = 'Adresse und HTTPS des Schulservers aus den ABIPLANER_*-Variablen einrichten';

    public function handle(): int
    {
        $ordner = (string) getenv('ABIPLANER_HTTPS_ORDNER')
            ?: dirname((string) config('database.connections.sqlite.database')) . DIRECTORY_SEPARATOR . 'https';
        $https = new ServerHttps(array_filter(getenv(), fn (string $wert): bool => $wert !== ''), $ordner);
        $vorher = is_file($https->stammzertifikat()) ? md5_file($https->stammzertifikat()) : null;

        try {
            $umgebung = $https->einrichten();
        } catch (\RuntimeException $e) {
            $this->error('HTTPS: ' . $e->getMessage());

            return self::FAILURE;
        }

        if (isset($umgebung['APP_URL'])) {
            $this->info('Adresse: ' . $umgebung['APP_URL']);
        }
        if (is_file($https->stammzertifikat()) && md5_file($https->stammzertifikat()) !== $vorher) {
            $this->warn(($vorher === null ? 'Neues Stammzertifikat' : 'Das Stammzertifikat wurde ERSETZT (neuer Name oder abgelaufen)')
                . ', bitte an die Rechner der Schule verteilen: ' . $https->stammzertifikat());
        }

        return self::SUCCESS;
    }
}
