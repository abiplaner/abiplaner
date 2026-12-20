<?php

namespace App\Support;

/**
 * Was im Ausbildungsabschnitt 13/2 geschrieben wird.
 *
 * In 13/2 schreiben nur noch die drei Fächer auf erhöhtem Anforderungsniveau
 * eine Klausur: Deutsch, Mathematik und das Leistungsfach. Alle anderen Kurse
 * schreiben stattdessen eine Kurzarbeit. Sonderfall Mathematik: Dort wird
 * zusätzlich zur Klausur auch die Kurzarbeit geplant.
 *
 * In den übrigen Abschnitten (12/1, 12/2, 13/1) gilt das nicht: Dort schreibt
 * jeder Kurs eine Klausur, eine Kurzarbeit kommt allenfalls freiwillig dazu.
 */
final class KlausurRegelQ132
{
    public const ZEITRAUM = 'Q13/2';

    public static function gilt(?string $zeitraum): bool
    {
        return $zeitraum === self::ZEITRAUM;
    }

    /** Deutsch, Mathematik (auch „2m-cas5") oder Leistungsfach („2PuG-L", „2E-L1"). */
    public static function schreibtKlausur(string $kurs): bool
    {
        return preg_match('/-L\d*$/i', $kurs) === 1
            || preg_match('/^\d+d(?![a-z])/i', $kurs) === 1
            || self::istMathematik($kurs);
    }

    /** Alle Kurse ohne Klausur, dazu Mathematik. */
    public static function schreibtKurzarbeit(string $kurs): bool
    {
        return !self::schreibtKlausur($kurs) || self::istMathematik($kurs);
    }

    /**
     * @param array<int, string> $kurse
     * @return list<string>
     */
    public static function klausurKurse(array $kurse): array
    {
        return array_values(array_filter($kurse, self::schreibtKlausur(...)));
    }

    /**
     * @param array<int, string> $kurse
     * @return list<string>
     */
    public static function kurzarbeitKurse(array $kurse): array
    {
        return array_values(array_filter($kurse, self::schreibtKurzarbeit(...)));
    }

    private static function istMathematik(string $kurs): bool
    {
        return preg_match('/^\d+m(?![a-z])/i', $kurs) === 1;
    }
}
