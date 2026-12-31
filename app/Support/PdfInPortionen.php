<?php

namespace App\Support;

use Barryvdh\DomPDF\Facade\Pdf;
use Dompdf\Adapter\CPDF;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Illuminate\Http\Response;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Große PDFs mit vielen gleichartigen Seiten.
 *
 * dompdf hält das ganze Dokument als Baum im Speicher; bei 200 Niederschriften
 * war das über 1 GB, und die Zeit wuchs mit dem Quadrat der Anzahl. Hier läuft
 * die Ansicht für jeweils wenige Einträge, und alle Portionen schreiben auf
 * dieselbe Leinwand. Es entsteht ein einziges PDF, Schriften stecken nur
 * einmal darin.
 *
 * Jede Portion beginnt auf einer neuen Seite. Die Ansicht bekommt zusätzlich
 * `$versatz` (Einträge vor dieser Portion), `$gesamt` und `$letztePortion`.
 */
class PdfInPortionen
{
    /**
     * @param  array<array-key, mixed>|Collection<array-key, covariant mixed>  $eintraege
     * @param  array<string, mixed>  $daten  für jede Portion gleich
     */
    public static function erzeugen(
        string $ansicht,
        string $variable,
        array|Collection $eintraege,
        array $daten = [],
        int $groesse = 10,
        string $papier = 'a4',
        string $lage = 'portrait',
    ): string {
        $eintraege = collect($eintraege);
        $portionen = $eintraege->isEmpty() ? collect([$eintraege]) : $eintraege->chunk(max(1, $groesse));
        $gesamt = $eintraege->count();
        $grenze = (int) ini_get('max_execution_time');
        $leinwand = null;
        $versatz = 0;

        foreach ($portionen as $portion) {
            // Die Zeitgrenze gilt je Portion, nicht für das ganze Dokument.
            if ($grenze > 0) {
                set_time_limit($grenze);
            }

            $pdf = Pdf::loadView($ansicht, [
                ...$daten,
                $variable => $portion,
                'versatz' => $versatz,
                'gesamt' => $gesamt,
                'letztePortion' => $versatz + $portion->count() >= $gesamt,
            ])->setPaper($papier, $lage);
            $dompdf = $pdf->getDomPDF();

            if ($leinwand !== null) {
                $dompdf->setCanvas($leinwand);
                $dompdf->getFontMetrics()->setCanvas($leinwand);
                $leinwand->new_page();
            }

            $pdf->render();

            if ($leinwand !== null && $dompdf->getCanvas() !== $leinwand) {
                throw new \LogicException("Die Ansicht {$ansicht} wechselt das Papierformat; die Portionen passen nicht zusammen.");
            }

            $leinwand = $dompdf->getCanvas();
            $versatz += $portion->count();
            PdfStand::melden($versatz, $gesamt);

            // Der Baum verweist im Kreis auf sich selbst.
            unset($pdf, $dompdf);
            gc_collect_cycles();
        }

        return $leinwand instanceof CPDF ? (string) $leinwand->output() : '';
    }

    public static function download(string $pdf, string $dateiname): Response
    {
        return new Response($pdf, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => HeaderUtils::makeDisposition('attachment', $dateiname, str_replace('%', '', Str::ascii($dateiname))),
            'Content-Length' => (string) strlen($pdf),
        ]);
    }
}
