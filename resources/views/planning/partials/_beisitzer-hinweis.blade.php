{{-- Kurse mit Kolloquien ohne Beisitzer. $ohneBeisitzer: Kurscode => Anzahl, $ohneBeisitzerExtern, $ohnePrueferExtern: Anzahl --}}
@if($ohnePrueferExtern > 0)
    <div class="mb-3 bg-amber-50 border border-amber-300 rounded-lg p-4 text-left text-sm text-amber-900">
        <p class="font-semibold">
            {{ $ohnePrueferExtern === 1 ? '1 Prüfung' : $ohnePrueferExtern . ' Prüfungen' }} externer Bewerber {{ $ohnePrueferExtern === 1 ? 'hat' : 'haben' }} noch keinen Prüfer.
        </p>
        <p class="mt-1">Ohne Prüfer gibt es keinen Termin und keine Niederschrift.</p>
        <p class="mt-2">
            <a href="{{ route('courses.index') }}#externe-beisitzer" class="font-medium text-blue-700 hover:underline">Prüfer unter „Abitur → Kurse“ eintragen</a>
        </p>
    </div>
@endif
@php($ohneGesamt = $ohneBeisitzer->sum() + $ohneBeisitzerExtern)
@if($ohneGesamt > 0)
    <div class="bg-amber-50 border border-amber-300 rounded-lg p-4 text-left text-sm text-amber-900">
        <p class="font-semibold">
            {{ $ohneGesamt === 1 ? '1 Kolloquium hat' : $ohneGesamt . ' Kolloquien haben' }} noch keinen Beisitzer.
        </p>
        <p class="mt-1">
            Teilen Sie die Beisitzer vor der Auto-Planung ein. Sonst kann sie nicht darauf achten, ob der Beisitzer zur selben Zeit schon prüft oder abwesend ist.
        </p>
        @if($ohneBeisitzer->isNotEmpty())
        <details class="mt-1">
            <summary class="cursor-pointer">{{ $ohneBeisitzer->count() === 1 ? '1 Kurs' : $ohneBeisitzer->count() . ' Kurse' }} ansehen</summary>
            <p class="mt-1 max-h-32 overflow-y-auto">{{ $ohneBeisitzer->map(fn ($n, $kurs) => $kurs . ' (' . $n . ')')->join(', ') }}</p>
        </details>
        @endif
        @if($ohneBeisitzerExtern > 0)
            <p class="mt-1">Davon {{ $ohneBeisitzerExtern === 1 ? '1 Prüfung' : $ohneBeisitzerExtern . ' Prüfungen' }} externer Bewerber. Diese stehen unter der Kursliste.</p>
        @endif
        <p class="mt-2">
            <a href="{{ route('courses.index') }}" class="font-medium text-blue-700 hover:underline">Beisitzer unter „Abitur → Kurse“ einteilen</a>
        </p>
    </div>
@endif
