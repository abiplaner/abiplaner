<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\TenantBackupService;
use App\Support\Einrichtungscode;
use App\Http\Middleware\DesktopZugang;
use App\Services\ActivityLogger;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;

class BackupController extends Controller
{
    public function __construct(
        protected TenantBackupService $backupService
    ) {}
    
    /**
     * Zeige Backup-Verwaltungsseite
     */
    public function index()
    {
        // Die Schule des laufenden Schul-Kontexts (AktuelleSchule)
        /** @var \App\Models\School|null $school */
        $school = app(\App\Services\AktuelleSchule::class)->schule();
        
        if (!$school) {
            return redirect()->route('dashboard')
                ->with('error', 'Keine Schule im Tenant-Kontext gefunden');
        }
        
        $backups = $this->backupService->listBackups($school);
        $dbExists = $this->backupService->tenantDatabaseExists($school);
        $datenbankDatei = $this->backupService->datenbankDatei();
        $sicherungsOrdner = $this->backupService->sicherungsVerzeichnis($school);
        $ordnerOeffnenMoeglich = DesktopZugang::aktiv();
        $ordnerOeffnenText = match (PHP_OS_FAMILY) {
            'Windows' => 'Im Explorer öffnen',
            'Darwin' => 'Im Finder öffnen',
            default => 'Ordner öffnen',
        };

        return view('backups.index', compact(
            'school', 'backups', 'dbExists', 'datenbankDatei', 'sicherungsOrdner',
            'ordnerOeffnenMoeglich', 'ordnerOeffnenText'
        ));
    }

    /**
     * Sicherungsordner im Dateimanager des Rechners öffnen.
     *
     * Nur in der Desktop-App: Dort laufen Webserver und Fenster auf demselben
     * Rechner, der Befehl öffnet den Ordner also beim Benutzer. Auf einem
     * Server gäbe es dort niemanden, der ihn sieht.
     */
    public function ordnerOeffnen(): RedirectResponse
    {
        abort_unless(DesktopZugang::aktiv(), 404);

        $ordner = $this->backupService->sicherungsVerzeichnis();
        if (! is_dir($ordner)) {
            @mkdir($ordner, 0775, true);
        }

        $befehl = match (PHP_OS_FAMILY) {
            'Windows' => ['explorer.exe', $ordner],
            'Darwin' => ['open', $ordner],
            default => ['xdg-open', $ordner],
        };

        try {
            // explorer.exe meldet auch bei Erfolg den Code 1 — der Rückgabewert
            // sagt nichts, deshalb wird er nicht ausgewertet.
            (new Process($befehl))->setTimeout(15)->run();
        } catch (\Throwable $e) {
            return redirect()->route('backups.index')
                ->with('error', 'Der Ordner ließ sich nicht öffnen: ' . $e->getMessage());
        }

        return redirect()->route('backups.index');
    }
    
    /**
     * Datenbank komplett zurücksetzen (Neustart mit der Einrichtung).
     *
     * Doppelt abgesichert: das Wort ZURÜCKSETZEN eintippen und das eigene
     * Passwort angeben (entfällt in der Einzelplatz-App, dort gibt es keins).
     * Vorher sichert der Dienst den Stand.
     */
    public function zuruecksetzen(Request $request): RedirectResponse
    {
        $request->validate([
            'bestaetigung' => ['required', 'string', 'in:ZURÜCKSETZEN'],
            'password' => DesktopZugang::aktiv() ? ['exclude'] : ['required', 'current_password'],
        ], [
            'bestaetigung.in' => 'Bitte genau „ZURÜCKSETZEN“ (in Großbuchstaben) eintippen.',
        ], [
            'bestaetigung' => 'Bestätigung',
        ]);

        try {
            $sicherung = $this->backupService->zuruecksetzen();
        } catch (\Throwable $e) {
            return redirect()->route('backups.index')->with('error', $e->getMessage());
        }

        // Die Benutzerkonten sind mit der Datenbank weg.
        auth()->guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('ersteinrichtung.show')
            ->with('success', "Abiplaner wurde zurückgesetzt. Der bisherige Stand liegt als Sicherung {$sicherung} im Sicherungsordner."
                // Wer zurücksetzt, hat sich gerade mit Passwort ausgewiesen.
                . (Einrichtungscode::noetig() ? ' Der neue Einrichtungscode lautet ' . Einrichtungscode::code() . '.' : ''));
    }

    /**
     * Erstelle neuen Backup
     */
    public function create(Request $request)
    {
        /** @var \App\Models\School|null $school */
        $school = app(\App\Services\AktuelleSchule::class)->schule();
        
        if (!$school) {
            return redirect()->route('dashboard')
                ->with('error', 'Keine Schule im Tenant-Kontext gefunden');
        }
        
        $request->validate([
            'description' => 'nullable|string|max:100',
        ]);
        
        try {
            $backup = $this->backupService->createBackup($school, $request->description);
            
            ActivityLogger::log(
                'backup_created', 
                'School', 
                $school->school_number, 
                "Sicherung erstellt: {$backup['filename']}"
            );
            
            return redirect()
                ->route('backups.index')
                ->with('success', "Sicherung erstellt: {$backup['filename']}");
        } catch (\Exception $e) {
            return redirect()
                ->route('backups.index')
                ->with('error', 'Sicherung fehlgeschlagen: ' . $e->getMessage());
        }
    }
    
    /**
     * Stelle Backup wieder her
     */
    public function restore(Request $request)
    {
        /** @var \App\Models\School|null $school */
        $school = app(\App\Services\AktuelleSchule::class)->schule();
        
        if (!$school) {
            return redirect()->route('dashboard')
                ->with('error', 'Keine Schule im Tenant-Kontext gefunden');
        }
        
        $request->validate([
            // Security-Checkliste H4: Strikte Whitelist gegen Path Traversal im Dateinamen.
            'filename' => ['required', 'string', 'regex:/^(sicherung|backup)_[\w\-\.]+\.(sql|sql\.gz|sqlite\.gz)$/'],
        ]);
        
        /** @var \App\Models\User $ich */
        $ich = $request->user();
        $email = $ich->email;

        try {
            $vorher = $this->backupService->restoreBackup($school, (string) $request->filename);
        } catch (\Throwable $e) {
            return redirect()
                ->route('backups.index')
                ->with('error', 'Die Wiederherstellung ist fehlgeschlagen: ' . $e->getMessage());
        }

        // Ab hier gelten Benutzerkonten und Sitzungen aus der Sicherung. Alte
        // Anmeldungen daraus dürfen nicht wieder aufleben, und die eigene
        // Benutzernummer kann dort jemand anderem gehören: Angemeldet bleibt
        // nur, wer mit derselben E-Mail-Adresse auch dort Schuladmin ist.
        DB::table('sessions')->delete();
        auth()->guard('web')->logoutCurrentDevice();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        $nutzer = User::query()->where('email', $email)->where('is_active', true)->first();
        $text = "Die Sicherung ist wiederhergestellt. Der Stand unmittelbar davor liegt als „{$vorher}“ im Sicherungsordner.";

        if ($nutzer?->isAdmin()) {
            auth()->guard('web')->login($nutzer);
            ActivityLogger::log('backup_restored', 'School', $school->school_number, "Sicherung wiederhergestellt: {$request->filename}");

            return redirect()->route('backups.index')->with('success', $text);
        }

        // In der Desktop-App meldet EinzelplatzAnmeldung gleich wieder an.
        return DesktopZugang::aktiv()
            ? redirect()->route('dashboard')->with('success', $text)
            : redirect()->route('login')->with('status', $text . ' Bitte melden Sie sich mit einem Konto aus dieser Sicherung an.');
    }

    /**
     * Sicherung aus einer anderen Datei übernehmen. Danach öffnet sich der
     * Dialog wieder, die Datei ist ausgewählt.
     */
    public function einlesen(Request $request): RedirectResponse
    {
        $request->validate(['datei' => ['required', 'file']], [
            'datei.required' => 'Bitte wählen Sie eine Datei aus.',
            'datei.uploaded' => 'Die Datei ließ sich nicht hochladen. Vermutlich ist sie zu groß (Grenze: ' . ini_get('upload_max_filesize') . 'B). Kopieren Sie sie in diesem Fall direkt in den Sicherungsordner.',
        ]);
        /** @var \Illuminate\Http\UploadedFile $datei */
        $datei = $request->file('datei');

        try {
            $name = $this->backupService->einlesen((string) $datei->getRealPath(), $datei->getClientOriginalName());
        } catch (\RuntimeException $e) {
            return redirect()->route('backups.index', ['wiederherstellen' => 1])->withErrors(['datei' => $e->getMessage()]);
        }
        ActivityLogger::log('backup_imported', 'School', app(\App\Services\AktuelleSchule::class)->schule()?->school_number, "Sicherung eingelesen: {$name}");

        return redirect()->route('backups.index', ['wiederherstellen' => $name]);
    }
    
    /**
     * Lösche Backup
     */
    public function delete(Request $request)
    {
        /** @var \App\Models\School|null $school */
        $school = app(\App\Services\AktuelleSchule::class)->schule();
        
        if (!$school) {
            return redirect()->route('dashboard')
                ->with('error', 'Keine Schule im Tenant-Kontext gefunden');
        }
        
        $request->validate([
            // Security-Checkliste H4: Strikte Whitelist gegen Path Traversal im Dateinamen.
            'filename' => ['required', 'string', 'regex:/^(sicherung|backup)_[\w\-\.]+\.(sql|sql\.gz|sqlite\.gz)$/'],
        ]);
        
        try {
            $this->backupService->deleteBackup($school, $request->filename);
            
            ActivityLogger::log(
                'backup_deleted', 
                'School', 
                $school->school_number, 
                "Sicherung gelöscht: {$request->filename}"
            );
            
            return redirect()
                ->route('backups.index')
                ->with('success', 'Sicherung gelöscht');
        } catch (\Exception $e) {
            return redirect()
                ->route('backups.index')
                ->with('error', 'Löschen fehlgeschlagen: ' . $e->getMessage());
        }
    }
    
    /**
     * Lade Backup herunter
     */
    public function download(Request $request)
    {
        /** @var \App\Models\School|null $school */
        $school = app(\App\Services\AktuelleSchule::class)->schule();
        
        if (!$school) {
            return redirect()->route('dashboard')
                ->with('error', 'Keine Schule im Tenant-Kontext gefunden');
        }
        
        $request->validate([
            // Security-Checkliste H4: Strikte Whitelist gegen Path Traversal im Dateinamen.
            'filename' => ['required', 'string', 'regex:/^(sicherung|backup)_[\w\-\.]+\.(sql|sql\.gz|sqlite\.gz)$/'],
        ]);
        
        // Verwende school_number falls vorhanden
        $dbIdentifier = $school->school_number;
        $schoolDir = "backups/school_{$dbIdentifier}";
        
        // WICHTIG: Immer zentrales Storage verwenden, nicht tenant-spezifisches!
        // Lokal liegen die Sicherungen im Datenordner, nicht unter storage/.
        $path = $this->backupService->sicherungsVerzeichnis($school) . DIRECTORY_SEPARATOR
            . TenantBackupService::sanitizeBackupFilename((string) $request->filename);
        
        if (!file_exists($path)) {
            return redirect()
                ->route('backups.index')
                ->with('error', 'Sicherungsdatei nicht gefunden');
        }
        
        ActivityLogger::log(
            'backup_downloaded', 
            'School', 
            $school->school_number, 
            "Sicherung heruntergeladen: {$request->filename}"
        );
        
        return response()->download($path);
    }
}
