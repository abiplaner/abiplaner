<?php

namespace App\Support;

use App\Http\Middleware\DesktopZugang;
use Illuminate\Support\Facades\File;

/**
 * Einmalcode für die Ersteinrichtung des Schulservers.
 *
 * Zwischen Installation und Einrichtung steht der Assistent jedem im Netz
 * offen, und das erste Konto darf alles. Deshalb verlangt er einen Code, den
 * nur sieht, wer an den Server kommt: im Docker-Protokoll, im Fenster des
 * Windows-Installers oder mit `php artisan abiplaner:einrichtungscode`.
 *
 * Die Desktop-App braucht ihn nicht; dort antwortet der Webserver nur dem
 * eigenen Fenster (DesktopZugang).
 */
class Einrichtungscode
{
    /** Ohne leicht verwechselbare Zeichen (0/O, 1/I/L). */
    private const ZEICHEN = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';

    public static function noetig(): bool
    {
        return ! DesktopZugang::aktiv();
    }

    /** Der gültige Code; beim ersten Aufruf wird er erzeugt. */
    public static function code(): string
    {
        $datei = self::datei();
        if (is_file($datei) && ($code = trim((string) file_get_contents($datei))) !== '') {
            return $code;
        }

        $code = '';
        for ($i = 0; $i < 10; $i++) {
            $code .= ($i === 5 ? '-' : '') . self::ZEICHEN[random_int(0, strlen(self::ZEICHEN) - 1)];
        }

        File::ensureDirectoryExists(dirname($datei));
        File::put($datei, $code);
        @chmod($datei, 0600);

        return $code;
    }

    /** Groß/klein, Leerzeichen und Bindestriche sind egal. */
    public static function stimmt(string $eingabe): bool
    {
        $nur = fn (string $text): string => (string) preg_replace('/[^A-Z0-9]/', '', strtoupper($text));

        return hash_equals($nur(self::code()), $nur($eingabe));
    }

    public static function verwerfen(): void
    {
        File::delete(self::datei());
    }

    private static function datei(): string
    {
        return storage_path('app/private/einrichtungscode.txt');
    }
}
