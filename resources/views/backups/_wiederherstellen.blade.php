{{-- Knopf und Dialog „Sicherung wiederherstellen“ --}}
@php
    $gewaehlt = (string) request('wiederherstellen', '');
    $eingelesen = collect($backups)->contains('filename', $gewaehlt);
    $dialogOffen = $gewaehlt !== '' || $errors->has('datei') || $errors->has('filename');
@endphp
<div x-data="{ offen: @js($dialogOffen), datei: @js($eingelesen ? $gewaehlt : '') }"
     x-on:sicherung-waehlen.window="datei = $event.detail; offen = true"
     x-on:keydown.escape.window="offen = false">
    <div class="bg-white shadow-sm sm:rounded-lg p-6 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
        <div>
            <h3 class="text-lg font-semibold">Sicherung wiederherstellen</h3>
            <p class="mt-1 text-sm text-gray-600">
                @if(count($backups) > 0)
                    {{ count($backups) === 1 ? 'Eine Sicherung liegt' : count($backups) . ' Sicherungen liegen' }} im Sicherungsordner, die neueste vom {{ collect($backups)->where('stand_unbekannt', false)->max('stand')?->format('d.m.Y, H:i') ?? '–' }} Uhr.
                @else
                    Im Sicherungsordner liegt noch keine Sicherung. Sie können eine Datei von anderswo auswählen.
                @endif
            </p>
        </div>
        <button type="button" x-on:click="offen = true"
                class="shrink-0 rounded-md bg-blue-600 px-4 py-2 text-sm font-semibold text-white hover:bg-blue-700">
            Sicherung wiederherstellen …
        </button>
    </div>

    <div x-show="offen" x-cloak class="fixed inset-0 z-50 flex items-center justify-center p-4 bg-black bg-opacity-50"
         role="dialog" aria-modal="true" aria-labelledby="wiederherstellen-titel" x-on:click.self="offen = false">
        <div class="flex w-full max-w-2xl flex-col rounded-lg bg-white shadow-xl" style="max-height: calc(100vh - 2rem)">
            <div class="border-b px-6 py-4">
                <h3 id="wiederherstellen-titel" class="text-lg font-semibold text-gray-900">Welche Sicherung möchten Sie wiederherstellen?</h3>
            </div>

            <div class="overflow-y-auto px-6 py-4">
                @if($eingelesen)
                    <p class="mb-3 rounded border border-green-200 bg-green-50 p-3 text-sm text-green-800">
                        Die Datei ist geprüft und unten ausgewählt. Wiederhergestellt ist sie noch nicht.
                    </p>
                @endif
                <x-input-error :messages="$errors->get('filename')" class="mb-3" />

                <form id="wiederherstellen-form" method="POST" action="{{ route('backups.restore') }}">
                    @csrf
                    <div class="divide-y rounded-lg border {{ count($backups) === 0 ? 'hidden' : '' }}">
                        @foreach($backups as $backup)
                            @php $zuNeu = $backup['compatible'] === false; @endphp
                            <label class="flex items-start gap-3 px-4 py-3 {{ $zuNeu ? 'opacity-60' : 'cursor-pointer hover:bg-gray-50' }}">
                                <input type="radio" name="filename" value="{{ $backup['filename'] }}" x-model="datei" required
                                       @disabled($zuNeu) class="mt-1 border-gray-300 text-blue-600 focus:ring-blue-500">
                                <span class="min-w-0 flex-1">
                                    <span class="flex flex-wrap justify-between gap-x-4">
                                        <span class="font-medium text-gray-900 break-words">{{ $backup['bezeichnung'] }}</span>
                                        <span class="text-sm text-gray-700">{{ $backup['stand_unbekannt'] ? 'eingelesen am ' : '' }}{{ $backup['stand']->format('d.m.Y, H:i') }} Uhr</span>
                                    </span>
                                    <span class="block text-xs text-gray-500">
                                        {{ $backup['size_human'] }} ·
                                        @if($zuNeu)
                                            aus einer neueren Programmversion, bitte zuerst Abiplaner aktualisieren
                                        @elseif($backup['programmversion'] !== null)
                                            Abiplaner {{ $backup['programmversion'] }}
                                        @elseif($backup['outdated'])
                                            aus einer älteren Programmversion, wird angepasst
                                        @else
                                            Programmversion nicht vermerkt
                                        @endif
                                        @if(($backup['metadata']['school_name'] ?? null) && $backup['metadata']['school_name'] !== $school->name)
                                            · {{ $backup['metadata']['school_name'] }}
                                        @endif
                                    </span>
                                </span>
                            </label>
                        @endforeach
                    </div>
                </form>

                <form method="POST" action="{{ route('backups.einlesen') }}" enctype="multipart/form-data"
                      class="mt-4 rounded-lg border border-dashed border-gray-300 p-4">
                    @csrf
                    <label for="sicherung-datei" class="block text-sm font-medium text-gray-700">Andere Datei, zum Beispiel vom USB-Stick oder aus einem anderen Ordner</label>
                    <div class="mt-2 flex flex-wrap items-center gap-3">
                        <input id="sicherung-datei" type="file" name="datei" accept=".gz,.sqlite" required class="min-w-0 flex-1 text-sm">
                        <button type="submit" data-busy="Wird geprüft …"
                                class="rounded-md bg-gray-200 px-4 py-2 text-sm font-semibold text-gray-700 hover:bg-gray-300">Datei prüfen</button>
                    </div>
                    <x-input-error :messages="$errors->get('datei')" class="mt-2" />
                </form>
            </div>

            <div class="border-t bg-gray-50 px-6 py-4 rounded-b-lg">
                <p class="text-sm text-amber-900">
                    <strong>Ersetzt alle Daten</strong> samt Benutzerkonten. Den jetzigen Stand sichert Abiplaner vorher von selbst.
                    @unless (\App\Http\Middleware\DesktopZugang::aktiv()) Alle anderen müssen sich danach neu anmelden. @endunless
                </p>
                <div class="mt-3 flex justify-end gap-3">
                    <button type="button" x-on:click="offen = false"
                            class="rounded-md bg-gray-200 px-4 py-2 text-sm font-semibold text-gray-700 hover:bg-gray-300">Abbrechen</button>
                    <button type="submit" form="wiederherstellen-form" data-busy="Wird wiederhergestellt …" x-bind:disabled="!datei"
                            class="rounded-md bg-blue-600 px-4 py-2 text-sm font-semibold text-white hover:bg-blue-700 disabled:cursor-not-allowed disabled:opacity-50">
                        Jetzt wiederherstellen
                    </button>
                </div>
            </div>
        </div>
    </div>
</div>
