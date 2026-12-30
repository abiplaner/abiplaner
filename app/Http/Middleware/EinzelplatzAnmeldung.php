<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Einzelplatz-App: ohne Anmeldemaske direkt angemeldet.
 *
 * Wer das Fenster der App vor sich hat, sitzt am Rechner mit der unverschlüsselten
 * Datenbankdatei; ein Passwort schützte dort nichts. Schutz ist die Anmeldung am
 * Rechner, fremde Prozesse hält DesktopZugang ab. Auf dem Schulserver ist kein
 * Startschlüssel gesetzt, dort tut die Middleware nichts.
 */
class EinzelplatzAnmeldung
{
    public function handle(Request $request, Closure $next): Response
    {
        if (DesktopZugang::aktiv() && Auth::guest()) {
            $nutzer = User::query()
                ->where('is_active', true)
                ->orderByRaw("CASE WHEN role = 'admin' THEN 0 ELSE 1 END")
                ->orderBy('id')
                ->first();

            if ($nutzer !== null) {
                Auth::login($nutzer);
            }
        }

        return $next($request);
    }
}
