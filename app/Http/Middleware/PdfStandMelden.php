<?php

namespace App\Http\Middleware;

use App\Support\PdfStand;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Hält Beginn und Ende eines PDF-Aufrufs für die Anzeige im Browser fest. */
class PdfStandMelden
{
    public function handle(Request $request, Closure $next): Response
    {
        $kennung = PdfStand::kennung($request);

        if ($kennung === null) {
            return $next($request);
        }

        PdfStand::beginn($kennung);

        // Speicher- oder Zeitgrenze: PHP bricht ab, ohne hierher zurückzukehren.
        $lauf = new \stdClass();
        $lauf->offen = true;
        register_shutdown_function(function () use ($lauf, $kennung): void {
            if ($lauf->offen) {
                PdfStand::ende($kennung, false);
            }
        });

        $antwort = $next($request);
        $lauf->offen = false;
        PdfStand::ende($kennung, str_contains((string) $antwort->headers->get('Content-Type'), 'application/pdf'));

        return $antwort;
    }
}
