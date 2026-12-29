<?php

namespace App\Support;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;

/**
 * Zwischenablage der Importe zwischen Hochladen und Bestätigen.
 *
 * Alle Importe legen ihre Datei über diese Klasse ab, holen sie hier wieder
 * und löschen sie hier. Vorher hatte jeder Controller eine eigene Fassung;
 * beim Stundenplan zeigten Schreiben (Disk „local" = storage/app/private) und
 * Lesen (storage/app) auf verschiedene Ordner, der Import lief nie.
 *
 * Die Dateien enthalten Namen von Schülern und Lehrkräften. Deshalb:
 * - Der Name kommt mit dem Formular zurück und ist damit eine Eingabe:
 *   pfad() nimmt nur Namen an, die ablegen() selbst vergeben haben kann.
 * - Ein fehlgeschlagenes Löschen steht im Protokoll.
 * - aufraeumen() entfernt beim Programmstart, was liegen blieb.
 */
final class Importablage
{
    public const LEHRKRAEFTE = 'teacher_import';
    public const SCHUELER = 'import';
    public const JAHRGANGSLISTE = 'roster_import';
    public const ABSENZEN = 'absence_import';
    public const STUNDENPLAN = 'timetable_preview';
    public const STUNDENPLAN_LEHRKRAEFTE = 'teachers_preview';

    private const ARTEN = [
        self::LEHRKRAEFTE,
        self::SCHUELER,
        self::JAHRGANGSLISTE,
        self::ABSENZEN,
        self::STUNDENPLAN,
        self::STUNDENPLAN_LEHRKRAEFTE,
    ];

    /** Ordner relativ zu storage/app. */
    private const ORDNER = 'temp';

    /** Hier lagen die Stundenplandateien bis Version 1.0.2. */
    private const ORDNER_FRUEHER = 'private/temp';

    /** Kopiert die hochgeladene Datei in die Ablage; liefert den Namen fürs Formular. */
    public static function ablegen(UploadedFile $datei, string $art): string
    {
        $name = self::neuerName($art);

        if (! @copy((string) $datei->getRealPath(), self::absolut($name))) {
            throw new \RuntimeException('Die hochgeladene Datei ließ sich nicht zwischenspeichern.');
        }

        return $name;
    }

    /**
     * Ein neuer Name in der Ablage („temp/import_1735460000_….csv"). Den
     * Ordner gibt es danach; die Datei schreibt der Aufrufer.
     */
    public static function neuerName(string $art): string
    {
        if (! in_array($art, self::ARTEN, true)) {
            throw new \InvalidArgumentException("Unbekannte Importart: {$art}");
        }

        $ordner = storage_path('app/' . self::ORDNER);
        // Security-Checkliste M2: 0750 statt 0777 (kein Zugriff für „andere").
        if (! is_dir($ordner) && ! @mkdir($ordner, 0750, true) && ! is_dir($ordner)) {
            throw new \RuntimeException('Der Ordner für Importdateien ließ sich nicht anlegen.');
        }

        return self::ORDNER . '/' . $art . '_' . time() . '_' . bin2hex(random_bytes(8)) . '.csv';
    }

    /**
     * Der vollständige Pfad zu einem Namen aus dem Formular — oder null, wenn
     * der Name nicht zur Importart passt oder die Datei nicht (mehr) da ist.
     */
    public static function pfad(?string $name, string $art): ?string
    {
        if ($name === null || preg_match('#\A' . self::ORDNER . '/' . preg_quote($art, '#') . '_\d+_[0-9a-f]+\.csv\z#', $name) !== 1) {
            return null;
        }

        $pfad = self::absolut($name);

        return is_file($pfad) ? $pfad : null;
    }

    /** Löscht eine Datei der Ablage. Ein Fehler hält den Import nicht auf, wird aber protokolliert. */
    public static function loeschen(?string $name, string $art): void
    {
        $pfad = self::pfad($name, $art);

        if ($pfad !== null) {
            self::entfernen($pfad);
        }
    }

    /**
     * Entfernt liegen gebliebene Importdateien, auch aus dem früheren Ordner.
     * Fremde Dateien bleiben stehen.
     *
     * @return int Anzahl der gelöschten Dateien
     */
    public static function aufraeumen(int $hoechstalterSekunden = 86400): int
    {
        $muster = '/\A(' . implode('|', self::ARTEN) . ')_(\d+_)?[0-9a-f]+\.(csv|txt)\z/';
        $grenze = time() - $hoechstalterSekunden;
        $geloescht = 0;

        foreach ([self::ORDNER, self::ORDNER_FRUEHER] as $unterordner) {
            $ordner = storage_path('app/' . $unterordner);

            foreach (is_dir($ordner) ? (scandir($ordner) ?: []) : [] as $eintrag) {
                $pfad = $ordner . '/' . $eintrag;

                if (preg_match($muster, $eintrag) === 1 && is_file($pfad)
                    && filemtime($pfad) < $grenze && self::entfernen($pfad)) {
                    $geloescht++;
                }
            }
        }

        return $geloescht;
    }

    private static function absolut(string $name): string
    {
        return storage_path('app/' . $name);
    }

    private static function entfernen(string $pfad): bool
    {
        if (@unlink($pfad)) {
            return true;
        }

        Log::warning('Importdatei ließ sich nicht löschen; der nächste Programmstart versucht es erneut.', [
            'datei' => basename($pfad),
            'grund' => str_replace($pfad, basename($pfad), (string) (error_get_last()['message'] ?? '')),
        ]);

        return false;
    }
}
