<?php

namespace App\Support;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;

/**
 * Wie weit ist ein PDF? Der Browser hängt dem Aufruf eine Kennung an
 * (`?pdf_stand=…`, siehe resources/js/pdf.js) und fragt damit den Stand ab.
 * Den Beginn und das Ende hält die Middleware PdfStandMelden fest.
 */
class PdfStand
{
    public const PARAMETER = 'pdf_stand';

    private const HALTBAR = 900;

    public static function kennung(Request $request): ?string
    {
        $kennung = $request->query(self::PARAMETER);

        return is_string($kennung) && preg_match('/^[A-Za-z0-9-]{8,64}$/', $kennung) === 1 ? $kennung : null;
    }

    public static function melden(int $fertig, int $gesamt): void
    {
        self::schreiben(self::kennung(request()), ['fertig' => $fertig, 'gesamt' => $gesamt, 'ende' => null]);
    }

    public static function beginn(string $kennung): void
    {
        self::schreiben($kennung, ['fertig' => 0, 'gesamt' => 0, 'ende' => null]);
    }

    public static function ende(string $kennung, bool $gelungen): void
    {
        self::schreiben($kennung, ['ende' => $gelungen ? 'fertig' : 'fehler'] + self::lesen($kennung));
    }

    /** @return array{fertig: int, gesamt: int, ende: ?string} */
    public static function lesen(string $kennung): array
    {
        return Cache::get(self::schluessel($kennung)) ?? ['fertig' => 0, 'gesamt' => 0, 'ende' => null];
    }

    /** @param array<string, mixed> $stand */
    private static function schreiben(?string $kennung, array $stand): void
    {
        if ($kennung !== null) {
            Cache::put(self::schluessel($kennung), $stand, self::HALTBAR);
        }
    }

    private static function schluessel(string $kennung): string
    {
        return 'pdf-stand:' . Auth::id() . ':' . $kennung;
    }
}
