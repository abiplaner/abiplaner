{{-- Was für die neue Version zu tun ist. Erwartet $art und $neuerungen. --}}
@if ($neuerungen !== '')
    <details class="mt-2 text-sm">
        <summary class="cursor-pointer font-medium">Was ist neu?</summary>
        <p class="mt-1 whitespace-pre-line">{{ $neuerungen }}</p>
    </details>
@endif
<div class="mt-2 text-sm">
    @if ($art === \App\Services\VersionsHinweisService::WINDOWS)
        <p>Auf dem Windows-Rechner, auf dem der Server läuft:
            <a href="https://abiplaner-bayern.de/downloads/windows-server" target="_blank" rel="noopener" class="underline">Abiplaner-Server-Setup.exe laden</a>
            und als Administrator ausführen. Daten und Einstellungen bleiben erhalten.</p>
    @else
        <p>Auf dem Server im Ordner mit der <code>compose.yaml</code>:</p>
        <pre class="mt-1 rounded bg-gray-900 px-3 py-2 text-gray-100">docker compose pull
docker compose up -d</pre>
    @endif
    <p class="mt-1">Währenddessen ist der Abiplaner kurz nicht erreichbar. Vor Änderungen an der Datenbank sichert er selbst.</p>
</div>
