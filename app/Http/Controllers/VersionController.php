<?php

namespace App\Http\Controllers;

use App\Http\Middleware\DesktopZugang;
use App\Services\VersionsHinweisService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Verwaltung → Version: installierte Version und Hinweis auf neue (Schulserver).
 * In der Desktop-App steht dort „Nach Updates suchen“; suchen und installieren
 * erledigt die App selbst (desktop/src-tauri/src/aktualisierung.rs).
 */
class VersionController extends Controller
{
    public function __construct(private readonly VersionsHinweisService $hinweis)
    {
    }

    public function index(): View
    {
        abort_unless($this->hinweis->seiteSichtbar(), 404);

        if ($this->hinweis->art() === null) {
            return view('admin.version-desktop', ['installiert' => $this->hinweis->installiert()]);
        }

        return view('admin.version', [
            'art' => $this->hinweis->art(),
            'installiert' => $this->hinweis->installiert(),
            'stand' => $this->hinweis->stand(),
            'neuere' => $this->hinweis->neuere(),
            'eingeschaltet' => $this->hinweis->eingeschaltet(),
        ]);
    }

    /**
     * Diese Adresse fängt das Fenster der Desktop-App ab und startet die Suche.
     * Hier kommt der Aufruf nur an, wenn das nicht geklappt hat.
     */
    public function desktopSuche(): RedirectResponse
    {
        abort_unless(DesktopZugang::aktiv(), 404);

        return redirect()->route('admin.version.index')
            ->with('error', 'Die Suche ließ sich nicht starten. Beim nächsten Start sucht Abiplaner von selbst nach Updates.');
    }

    public function pruefen(): RedirectResponse
    {
        abort_if($this->hinweis->art() === null, 404);
        $fehler = $this->hinweis->pruefen();

        return $fehler === null
            ? redirect()->route('admin.version.index')->with('success', 'Die Prüfung ist abgeschlossen.')
            : redirect()->route('admin.version.index')->with('error', $fehler);
    }

    public function schalten(Request $request): RedirectResponse
    {
        abort_if($this->hinweis->art() === null, 404);
        $an = $request->boolean('an');
        $this->hinweis->einschalten($an);

        return redirect()->route('admin.version.index')
            ->with('success', $an ? 'Der Server sieht wieder täglich nach.' : 'Der Server sieht nicht mehr von selbst nach.');
    }

    public function ausblenden(Request $request): RedirectResponse
    {
        abort_if($this->hinweis->art() === null, 404);
        $daten = $request->validate(['version' => ['required', 'regex:/^\d{1,4}\.\d{1,4}\.\d{1,4}$/']]);
        $this->hinweis->ausblenden($daten['version']);

        return redirect()->route('dashboard')
            ->with('success', "Der Hinweis auf Version {$daten['version']} ist ausgeblendet. Er steht weiter unter Verwaltung → Version.");
    }
}
