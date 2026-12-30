<?php

namespace App\Http\Controllers;

use App\Exceptions\AbgleichVeraltet;
use App\Services\CurrentExamPeriodService;
use App\Models\ExamPeriod;
use App\Models\Student;
use App\Models\Teacher;
use App\Services\ActivityLogger;
use App\Services\ImportAbschlussService;
use App\Services\StudentCsvImportService;
use App\Support\Importablage;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\View\View;

/**
 * Steuert den Schueler-CSV-Import (Vorschau + finaler Import).
 *
 * Die gesamte fachliche Logik (Parsen, Validieren, Persistieren) liegt im
 * StudentCsvImportService. Dieser Controller ist rein fuer HTTP-Handling.
 *
 * Routen:
 *   GET  /import              → showForm()
 *   POST /import/preview      → preview()
 *   POST /import              → import()
 */
class StudentImportController extends Controller
{
    public function __construct(
        private StudentCsvImportService $importService,
        private ImportAbschlussService $abschluss,
    ) {}

    /**
     * Zeigt das Upload-Formular.
     */
    public function showForm()
    {
        $examPeriod = app(CurrentExamPeriodService::class)->current();

        if (!$examPeriod) {
            return redirect()->route('dashboard')
                ->with('error', 'Kein Pruefungszeitraum gefunden.');
        }

        return view('import.form', compact('examPeriod'));
    }

    /**
     * Verarbeitet den Upload, erzeugt eine interaktive Vorschau: je Datei ein
     * eigener Abschnitt, ein gemeinsamer Import-Knopf.
     */
    public function preview(Request $request)
    {
        $examPeriod = app(CurrentExamPeriodService::class)->current();

        if (!$examPeriod) {
            return redirect()->route('dashboard')
                ->with('error', 'Kein Pruefungszeitraum gefunden.');
        }

        $this->uploadPruefen($request);
        $delimiter = (string) $request->input('delimiter');

        try {
            $dateien = $this->dateienLesen($request, $examPeriod);
        } catch (\Exception $e) {
            return $this->zurueckZumFormular('Fehler beim Lesen: ' . $e->getMessage());
        }

        // Nur sicher erkannte Stufen: Ist eine geraten, lässt sie sich in der
        // Vorschau noch umstellen; bis dahin sperrt sie den Import.
        $erkannt = array_column(array_filter($dateien, fn (array $datei): bool => $datei['erkannt']), 'grade');
        $doppelt = $this->importService->doppelteStufe($erkannt);
        if ($doppelt !== null) {
            $this->ablageLeeren($dateien);

            return $this->zurueckZumFormular($this->importService->meldungDoppelteStufe($doppelt));
        }

        foreach ($dateien as $i => $datei) {
            $fremd = $this->importService->kurseFremderStufe($datei['pfad'], $delimiter, $datei['grade']);
            $dateien[$i]['fremdeStufe'] = $fremd !== []
                ? $this->importService->meldungFremdeStufe($datei['grade'], $fremd)
                : '';
            $dateien[$i]['zahlen'] = $this->importService->zahlen($datei['preview']);
        }

        return view('import.preview-interactive', [
            'examPeriod'        => $examPeriod,
            'dateien'           => $dateien,
            'delimiter'         => $delimiter,
            'availableTeachers' => Teacher::active()->orderByRaw("CASE WHEN shortcode = 'EXTERN' THEN 0 ELSE 1 END")
                ->orderBy('lastname')
                ->orderBy('firstname')
                ->get(['shortcode', 'firstname', 'lastname'])
                ->toArray(),
        ]);
    }

    /**
     * Berechnet Diff zwischen CSV und DB und zeigt nur die Änderungen.
     */
    public function diffPreview(Request $request)
    {
        $examPeriod = app(CurrentExamPeriodService::class)->current();

        if (!$examPeriod) {
            return redirect()->route('dashboard')
                ->with('error', 'Kein Pruefungszeitraum gefunden.');
        }

        $this->uploadPruefen($request);
        $delimiter = (string) $request->input('delimiter');

        try {
            $dateien = $this->dateienLesen($request, $examPeriod);

            $doppelt = $this->importService->doppelteStufe(array_column($dateien, 'grade'));
            if ($doppelt !== null) {
                $this->ablageLeeren($dateien);

                return $this->zurueckZumFormular($this->importService->meldungDoppelteStufe($doppelt));
            }

            return $this->aenderungenZeigen($dateien, $delimiter, $examPeriod);
        } catch (\Exception $e) {
            return $this->zurueckZumFormular('Fehler beim Vergleich: ' . $e->getMessage());
        }
    }

    /**
     * @param list<array<string, mixed>> $dateien je mit name, tempPath, pfad, grade, erkannt
     */
    private function aenderungenZeigen(array $dateien, string $delimiter, ExamPeriod $examPeriod, ?string $hinweis = null): View
    {
        foreach ($dateien as $i => $datei) {
            $diff = $this->importService->computeDiff($datei['pfad'], $delimiter, $examPeriod, $datei['grade']);
            $dateien[$i]['diff'] = $diff;
            $dateien[$i]['abgleich'] = $this->importService->kennung($diff);
        }

        return view('import.diff-preview', [
            'examPeriod' => $examPeriod,
            'dateien'    => $dateien,
            'delimiter'  => $delimiter,
            'hinweis'    => $hinweis,
        ]);
    }

    /**
     * Fuehrt den finalen Import durch: alle Dateien oder keine.
     */
    public function import(Request $request)
    {
        $examPeriod = app(CurrentExamPeriodService::class)->current();

        if (!$examPeriod) {
            return redirect()->route('dashboard')
                ->with('error', 'Kein Pruefungszeitraum gefunden.');
        }

        \Log::info('=== IMPORT GESTARTET ===', [
            'exam_period_id' => $examPeriod->id,
            'user_id'        => auth()->id(),
            'request_data'   => $request->all(),
        ]);

        $request->validate([
            'dateien'                  => 'required|array|min:1|max:3',
            'dateien.*.temp_path'      => 'required|string',
            'dateien.*.grade'          => 'required|in:11,12,13',
            'dateien.*.clear_existing' => 'sometimes|boolean',
            'dateien.*.abgleich'       => 'sometimes|string|size:64',
            'dateien.*.name'           => 'sometimes|nullable|string|max:255',
            'dateien.*.erkannt'        => 'sometimes|boolean',
            'delimiter'                => 'required|in:;,\t',
            'corrections'              => 'sometimes|string',
        ]);

        $dateien = [];
        foreach (array_values((array) $request->input('dateien')) as $eintrag) {
            $tempPath = (string) $eintrag['temp_path'];
            $pfad     = Importablage::pfad($tempPath, Importablage::SCHUELER);

            if ($pfad === null) {
                \Log::error('Importdatei nicht gefunden!', ['temp_path' => $tempPath]);

                return $this->zurueckZumFormular('Die hochgeladene Datei ist nicht mehr vorhanden. Bitte laden Sie die CSV-Datei erneut hoch.');
            }

            $dateien[] = [
                'tempPath' => $tempPath,
                'pfad'     => $pfad,
                'grade'    => (string) $eintrag['grade'],
                'leeren'   => (bool) ($eintrag['clear_existing'] ?? false),
                'abgleich' => $eintrag['abgleich'] ?? null,
                'name'     => (string) ($eintrag['name'] ?? ''),
                'erkannt'  => (bool) ($eintrag['erkannt'] ?? false),
            ];
        }

        $einrichtungOffen = $this->abschluss->einrichtungOffen();
        $delimiter = (string) $request->input('delimiter');

        if ($this->ersetztBestehendes($dateien, $delimiter, $examPeriod)
            && Artisan::call('abiplaner:sichern', ['--art' => 'vor-import', '--keep' => 5]) !== 0) {
            $this->ablageLeeren($dateien);

            return $this->zurueckZumFormular('Die Sicherung vor dem Import ist fehlgeschlagen. Es wurde nichts geändert. Bitte prüfen Sie, ob genug Speicherplatz frei ist.');
        }

        try {
            $this->importService->importDateien(
                $dateien,
                $delimiter,
                $examPeriod,
                json_decode((string) $request->input('corrections', '{}'), true) ?? [],
                (string) auth()->user()->school_id
            );
        } catch (AbgleichVeraltet) {
            return $this->aenderungenZeigen($dateien, $delimiter, $examPeriod,
                'Die Daten haben sich seit der Vorschau geändert. Es wurde noch nichts importiert. '
                . 'Unten steht der neue Vergleich; bitte prüfen und bestätigen Sie ihn noch einmal.');
        } catch (\InvalidArgumentException $e) {
            $this->ablageLeeren($dateien);

            return $this->zurueckZumFormular($e->getMessage());
        } catch (\Exception $e) {
            \Log::error('Import-Fehler', [
                'exception'   => $e->getMessage(),
                'trace'       => $e->getTraceAsString(),
                'exam_period' => $examPeriod->id,
            ]);
            $this->ablageLeeren($dateien);

            return $this->zurueckZumFormular('Fehler beim Import: ' . $e->getMessage() . ' Es wurde nichts geändert.');
        }

        $this->ablageLeeren($dateien);
        $stats = $this->importService->getStats();

        ActivityLogger::log(
            'students_imported',
            'ExamPeriod',
            $examPeriod->id,
            "CSV-Import: {$stats['students_created']} Schueler, {$stats['exams_created']} Pruefungen, {$stats['courses_created']} neue Kurse"
                . ($stats['exams_deleted'] > 0 ? ", {$stats['exams_deleted']} Pruefungen geloescht" : '')
        );

        \Log::info('Import erfolgreich!', ['stats' => $stats]);

        return $this->abschluss->weiter(
            $einrichtungOffen,
            'students.index',
            $this->importService->buildSuccessMessage()
        );
    }

    /**
     * Löscht dieser Import vorhandene Daten? Dann geht eine Sicherung voraus.
     *
     * @param list<array{pfad: string, grade: string, leeren: bool, abgleich: string|null, ...}> $dateien
     */
    private function ersetztBestehendes(array $dateien, string $delimiter, ExamPeriod $examPeriod): bool
    {
        foreach ($dateien as $datei) {
            if ($datei['leeren']) {
                if (Student::query()->where('exam_period_id', $examPeriod->id)->where('grade', $datei['grade'])->exists()) {
                    return true;
                }
            } elseif ($datei['abgleich'] !== null
                && $this->importService->computeDiff($datei['pfad'], $delimiter, $examPeriod, $datei['grade'])['removed_exams'] !== []) {
                return true;
            }
        }

        return false;
    }

    private function uploadPruefen(Request $request): void
    {
        $request->validate([
            'files'     => 'required|array|min:1|max:3',
            'files.*'   => 'file|mimes:csv,txt',
            'delimiter' => 'required|in:;,\t',
            'grade'     => 'required|in:11,12,13',
        ], [
            'files.required' => 'Bitte wählen Sie mindestens eine CSV-Datei aus.',
            'files.max'      => 'Bitte wählen Sie je Jahrgangsstufe nur eine Datei.',
            'files.*.mimes'  => 'Es lassen sich nur CSV-Dateien (.csv, .txt) einlesen.',
        ]);
    }

    /**
     * Legt die hochgeladenen Dateien ab und liest sie, Q13 zuerst.
     *
     * Die Stufe steht in den Kurscodes. Am 22.10.2026 landete die Q12 (Kurse
     * 1xx) als Stufe 13 im Abitur 2027, weil der Abgleich stumm die Vorgabe
     * nahm. Die Auswahl im Formular gilt deshalb nur, wenn die Codes nichts
     * hergeben.
     *
     * @return list<array{name: string, tempPath: string, pfad: string, grade: string, erkannt: bool, preview: array<string, mixed>}>
     */
    private function dateienLesen(Request $request, ExamPeriod $examPeriod): array
    {
        $dateien = [];

        foreach ((array) $request->file('files') as $upload) {
            $tempPath = Importablage::ablegen($upload, Importablage::SCHUELER);
            $pfad     = (string) Importablage::pfad($tempPath, Importablage::SCHUELER);
            $preview  = $this->importService->parseCSVPreview($pfad, (string) $request->input('delimiter'), $examPeriod);
            $erkannt  = $this->importService->detectGradeFromPreview($preview);

            $dateien[] = [
                'name'     => $upload->getClientOriginalName(),
                'tempPath' => $tempPath,
                'pfad'     => $pfad,
                'grade'    => $erkannt ?? (string) $request->input('grade'),
                'erkannt'  => $erkannt !== null,
                'preview'  => $preview,
            ];
        }

        usort($dateien, fn (array $a, array $b): int => $b['grade'] <=> $a['grade']);

        return $dateien;
    }

    /** @param array<int, array{tempPath: string, ...}> $dateien */
    private function ablageLeeren(array $dateien): void
    {
        foreach ($dateien as $datei) {
            Importablage::loeschen($datei['tempPath'], Importablage::SCHUELER);
        }
    }

    /** Nicht back(): Die Vorschau ist die Antwort auf ein POST und lässt sich nicht neu laden. */
    private function zurueckZumFormular(string $fehler): RedirectResponse
    {
        return redirect()->route('import.form')->withErrors(['error' => $fehler]);
    }
}
