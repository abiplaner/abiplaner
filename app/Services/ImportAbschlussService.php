<?php

namespace App\Services;

use Illuminate\Http\RedirectResponse;

/**
 * Wohin es nach einem Import geht.
 *
 * Solange die Einrichtung läuft, führt jeder der drei Importe zurück auf die
 * Startseite: Dort steht, welche Datei als Nächstes kommt. Vorher landete man
 * in der Lehrer- bzw. Schülerliste und musste den Rückweg selbst finden. Ist
 * die Schule eingerichtet, bleibt es bei den Listen.
 *
 * Ob die Einrichtung läuft, muss VOR dem Import feststehen — der letzte Import
 * schließt sie ja gerade ab. Deshalb zwei Schritte: einrichtungOffen() vor dem
 * Schreiben, weiter() danach.
 */
class ImportAbschlussService
{
    public function __construct(
        private readonly SetupChecklistService $checkliste,
    ) {
    }

    public function einrichtungOffen(): bool
    {
        return ! $this->checkliste->isComplete();
    }

    /**
     * @param bool   $einrichtungWarOffen Ergebnis von einrichtungOffen() vor dem Import
     * @param string $listenRoute         Ziel, wenn die Schule schon eingerichtet war
     */
    public function weiter(bool $einrichtungWarOffen, string $listenRoute, string $meldung): RedirectResponse
    {
        if (! $einrichtungWarOffen) {
            return redirect()->route($listenRoute)->with('success', $meldung);
        }

        $meldung = rtrim($meldung);
        $einlesen = array_filter($this->checkliste->items(), fn (array $punkt): bool => $punkt['required']);
        $fehlend = array_column(array_filter(
            $einlesen,
            fn (array $punkt): bool => $punkt['status'] === SetupChecklistService::STATUS_OPEN
        ), 'title');

        if ($fehlend !== []) {
            return redirect()->route('dashboard')
                ->with('success', $meldung . "\nAls Nächstes: " . implode(', dann ', $fehlend) . '.');
        }

        // Alles eingelesen, aber etwa ein Kurs noch ohne Lehrkraft: dazusagen.
        $hinweise = array_filter(array_column($einlesen, 'hint'));

        return redirect()->route('dashboard')
            ->with('success', implode("\n", [
                $meldung,
                'Alle Daten sind eingelesen. Weiter geht es mit der Kolloquiumsplanung.',
                ...$hinweise,
            ]))
            ->with('success_link', ['url' => route('planning.index'), 'text' => 'Zur Kolloquiumsplanung →']);
    }
}
