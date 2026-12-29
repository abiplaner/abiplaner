{{-- Leiste mit dem Import-Knopf, für alle Import-Vorschauen gleich.

     Sie steht über der Tabelle und bleibt beim Scrollen am oberen Rand. Das
     klappt nur, wenn kein umgebendes Element `overflow-hidden` trägt: Die
     Leiste gehört also neben die weißen Kästen, nicht hinein. Der Knopf liegt
     deshalb meist außerhalb seines Formulars und nennt es über `form`.

     form            id des Import-Formulars
     anzahl          Text hinter „Importieren“, z. B. „56 Lehrkräfte“
     gesperrt        Grund, warum der Import nicht geht — sperrt den Knopf
     abbrechen-url   Ziel von „Abbrechen“ oder
     abbrechen-form  id eines Formulars, das den Import verwirft
     Slot            Hinweis links
     Slot knopf      eigener Knopf, wenn Anzahl und Sperre im Browser entstehen --}}
@props([
    'form',
    'anzahl' => null,
    'gesperrt' => null,
    'abbrechenUrl' => null,
    'abbrechenForm' => null,
    'knopf' => null,
])

@php
    $abbrechenKlassen = 'px-4 py-2 bg-gray-300 text-gray-700 rounded-md hover:bg-gray-400';
@endphp

<div class="sticky top-0 z-30 bg-white dark:bg-gray-800 border border-gray-200 dark:border-gray-700 shadow-md sm:rounded-lg px-4 py-3 sm:px-6 flex flex-wrap items-center justify-between gap-3">
    <div class="text-sm text-gray-600 dark:text-gray-300 min-w-0">{{ $slot }}</div>

    <div class="flex flex-wrap items-center justify-end gap-3">
        @if ($abbrechenForm)
            <button type="submit" form="{{ $abbrechenForm }}" class="{{ $abbrechenKlassen }}">Abbrechen</button>
        @elseif ($abbrechenUrl)
            <a href="{{ $abbrechenUrl }}" class="{{ $abbrechenKlassen }}">Abbrechen</a>
        @endif

        @if ($knopf)
            {{ $knopf }}
        @else
            @if ($gesperrt)
                <p id="{{ $form }}-grund" class="text-sm text-red-700">{{ $gesperrt }}</p>
            @endif
            <button type="submit" form="{{ $form }}" data-busy="Wird importiert …"
                    @if ($gesperrt) disabled aria-describedby="{{ $form }}-grund" @endif
                    class="px-6 py-2 bg-green-600 text-white font-semibold rounded-md hover:bg-green-700 focus:outline-none focus:ring-2 focus:ring-green-500 focus:ring-offset-2 disabled:bg-gray-400 disabled:cursor-not-allowed">
                Importieren{{ $anzahl ? " ({$anzahl})" : '' }}
            </button>
        @endif
    </div>
</div>
