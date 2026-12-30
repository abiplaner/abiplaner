<?php

namespace App\Console\Commands;

use App\Models\School;
use App\Support\Einrichtungscode;
use Illuminate\Console\Command;

class EinrichtungscodeZeigen extends Command
{
    protected $signature = 'abiplaner:einrichtungscode';

    protected $description = 'Code für die Ersteinrichtung des Schulservers anzeigen';

    public function handle(): int
    {
        if (School::query()->exists()) {
            $this->info('Die Schule ist schon eingerichtet; es gibt keinen Einrichtungscode mehr.');

            return self::SUCCESS;
        }

        $this->line('Einrichtungscode: ' . Einrichtungscode::code());

        return self::SUCCESS;
    }
}
