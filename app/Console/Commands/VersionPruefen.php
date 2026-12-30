<?php

namespace App\Console\Commands;

use App\Services\VersionsHinweisService;
use Illuminate\Console\Command;

/** Tägliche Frage nach einer neuen Version (nur Schulserver, siehe VersionsHinweisService). */
class VersionPruefen extends Command
{
    protected $signature = 'abiplaner:version-pruefen {--sofort : auch wenn erst kürzlich geprüft wurde}';

    protected $description = 'Nachsehen, ob es eine neue Version des Schulservers gibt';

    public function handle(VersionsHinweisService $hinweis): int
    {
        if (! $this->option('sofort') && ! $hinweis->faellig()) {
            return self::SUCCESS;
        }

        // Ohne Internet ist das kein Fehler des Servers; die Verwaltung zeigt es an.
        $fehler = $hinweis->pruefen();
        $neu = $hinweis->neuere();
        $this->line($fehler ?? ($neu === null ? 'Der Schulserver ist aktuell.' : "Neue Version: {$neu}"));

        return self::SUCCESS;
    }
}
