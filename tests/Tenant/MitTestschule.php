<?php

namespace Tests\Tenant;

use Database\Seeders\TestschuleSeeder;

/** Spielt die erfundene Testschule ein: Personen, Kurse, Räume, Prüfungen, Stundenplan. */
trait MitTestschule
{
    private function seedTestschule(): void
    {
        config(['testschule.seed' => TestschuleSeeder::STANDARD_SEED]);

        $seeder = new TestschuleSeeder();
        $seeder->setCommand($this->kommandoAttrappe());
        $seeder->run();
    }

    /**
     * Der Seeder meldet seinen Fortschritt über `$this->command`. Im Test gibt
     * es kein Artisan-Kommando, deshalb eine stille Attrappe — sonst müsste der
     * Seeder seine Ausgabe umständlich abschaltbar machen.
     */
    private function kommandoAttrappe(): \Illuminate\Console\Command
    {
        return new class extends \Illuminate\Console\Command
        {
            public function info($string, $verbosity = null): void
            {
            }

            public function warn($string, $verbosity = null): void
            {
            }

            public function line($string, $style = null, $verbosity = null): void
            {
            }
        };
    }
}
