<?php

namespace App\Services;

use App\Http\Middleware\DesktopZugang;
use App\Models\SchoolSetting;
use App\Models\User;
use Composer\CaBundle\CaBundle;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Hinweis auf neue Versionen im Schulserver.
 *
 * Die Desktop-App aktualisiert sich selbst. Der Schulserver kann das nicht:
 * Unter Windows braucht es Adminrechte, bei Docker tauscht man das Image. Er
 * fragt deshalb nur einmal am Tag nach und sagt dem Schuladmin, was zu tun ist.
 *
 * Abgefragt wird nur im Hintergrund oder auf Knopfdruck, nie beim Aufruf einer
 * Seite. Übertragen wird nichts über die Schule, auch nicht die Version.
 */
class VersionsHinweisService
{
    public const WINDOWS = 'windows';
    public const DOCKER = 'docker';

    private const ADRESSE = 'https://abiplaner-bayern.de/downloads/desktop/latest.json';
    private const AUS = 'versionshinweis.aus';
    private const AUSGEBLENDET = 'versionshinweis.ausgeblendet';

    /** Wie der Schulserver installiert ist; null = Desktop-App oder Entwicklung. */
    public function art(): ?string
    {
        $art = config('abiplaner.windows_dienst') ? self::WINDOWS : config('abiplaner.installation');

        return in_array($art, [self::WINDOWS, self::DOCKER], true) ? $art : null;
    }

    /** Die Desktop-App zeigt dort ihre Version und sucht selbst nach Updates. */
    public function seiteSichtbar(): bool
    {
        return $this->art() !== null || DesktopZugang::aktiv();
    }

    public function installiert(): string
    {
        return (string) config('abiplaner.version');
    }

    public function eingeschaltet(): bool
    {
        return SchoolSetting::get(self::AUS) !== '1';
    }

    public function einschalten(bool $an): void
    {
        SchoolSetting::set(self::AUS, $an ? null : '1');
    }

    public function ausblenden(string $version): void
    {
        SchoolSetting::set(self::AUSGEBLENDET, $version);
    }

    /** Ist die tägliche Prüfung dran? Nach einem Fehler schon nach einigen Stunden. */
    public function faellig(): bool
    {
        if ($this->art() === null || ! $this->eingeschaltet()) {
            return false;
        }
        $stand = $this->stand();
        if ($stand['geprueft_am'] === null) {
            return true;
        }

        return $stand['geprueft_am']->lte(now()->subMinutes($stand['fehler'] === null ? 23 * 60 + 30 : 5 * 60 + 30));
    }

    /**
     * Fragt nach der neuesten Version und merkt sich das Ergebnis.
     *
     * @return string|null Fehlermeldung, null = geklappt
     */
    public function pruefen(): ?string
    {
        $fehler = null;
        $daten = [];
        try {
            $antwort = Http::connectTimeout(5)
                ->timeout(15)
                ->withUserAgent('Abiplaner')
                ->acceptJson()
                ->withOptions(array_filter([
                    'proxy' => config('abiplaner.internet_proxy') ?: null,
                    'allow_redirects' => ['max' => 5, 'protocols' => ['https']],
                    // PHP für Windows bringt keine Stammzertifikate mit.
                    'verify' => PHP_OS_FAMILY === 'Windows' ? CaBundle::getBundledCaBundlePath() : null,
                ]))
                ->get(self::ADRESSE);
            $daten = $antwort->successful() ? $antwort->json() : null;
            // Nur fertige Versionen; Vorabversionen (1.2.0-beta) gelten nicht.
            if (! is_array($daten) || ! is_string($daten['version'] ?? null) || ! preg_match('/^\d{1,4}\.\d{1,4}\.\d{1,4}$/', $daten['version'])) {
                // Etwa die Anmeldeseite eines Schulnetzes statt der Datei.
                $fehler = 'Die Antwort war unverständlich (HTTP ' . $antwort->status() . ').';
            }
        } catch (\Throwable $e) {
            Log::warning('Suche nach neuen Versionen: ' . $e->getMessage());
            $fehler = 'Der Server hat abiplaner-bayern.de nicht erreicht.';
        }

        $stand = $this->roh();
        $stand['geprueft_am'] = now()->toIso8601String();
        $stand['fehler'] = $fehler;
        if ($fehler === null) {
            $stand['version'] = $daten['version'];
            $notizen = is_string($daten['notes'] ?? null) ? $daten['notes'] : '';
            $stand['neuerungen'] = mb_substr(trim(mb_scrub($notizen)), 0, 5000);
        }
        $this->merken($stand);

        return $fehler;
    }

    /**
     * @return array{version: ?string, neuerungen: string, geprueft_am: ?Carbon, fehler: ?string}
     */
    public function stand(): array
    {
        $roh = $this->roh();
        $text = fn (string $name): ?string => is_string($roh[$name] ?? null) && $roh[$name] !== '' ? $roh[$name] : null;
        try {
            $zeit = $text('geprueft_am') !== null ? Carbon::parse($text('geprueft_am'))->timezone(config('app.timezone')) : null;
        } catch (\Throwable) {
            $zeit = null;
        }

        return [
            'version' => $text('version'),
            'neuerungen' => $text('neuerungen') ?? '',
            'geprueft_am' => $zeit,
            'fehler' => $text('fehler'),
        ];
    }

    /** Die neuere Version, falls es eine gibt. */
    public function neuere(): ?string
    {
        $version = $this->stand()['version'];

        return $version !== null && version_compare($version, $this->installiert(), '>') ? $version : null;
    }

    /**
     * Hinweis für die Startseite; null = nichts zu zeigen.
     *
     * @return array{version: string, neuerungen: string, art: string, installiert: string}|null
     */
    public function hinweisFuer(?User $user): ?array
    {
        $art = $this->art();
        if ($art === null || ! $user?->isAdmin() || ! $this->eingeschaltet()) {
            return null;
        }
        $version = $this->neuere();
        if ($version === null || SchoolSetting::get(self::AUSGEBLENDET) === $version) {
            return null;
        }

        return ['version' => $version, 'neuerungen' => $this->stand()['neuerungen'], 'art' => $art, 'installiert' => $this->installiert()];
    }

    /** @return array<string, mixed> */
    private function roh(): array
    {
        $inhalt = @file_get_contents($this->datei());
        $daten = $inhalt === false ? null : json_decode($inhalt, true);

        return is_array($daten) ? $daten : [];
    }

    /** @param array<string, mixed> $stand */
    private function merken(array $stand): void
    {
        $datei = $this->datei();
        if (! is_dir(dirname($datei))) {
            mkdir(dirname($datei), 0775, true);
        }
        file_put_contents($datei, json_encode($stand, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), LOCK_EX);
    }

    /** Neben der Datenbank und nicht darin: Eine Rücksicherung soll den Stand nicht zurückdrehen. */
    private function datei(): string
    {
        return storage_path('app/private/versionshinweis.json');
    }
}
