{{-- Kurse mit Kolloquien ohne Beisitzer. $ohneBeisitzer: Kurscode => Anzahl, $ohneBeisitzerExtern: Anzahl --}}
@if($ohneBeisitzer->isNotEmpty())
    <div class="bg-amber-50 border border-amber-300 rounded-lg p-4 text-left text-sm text-amber-900">
        <p class="font-semibold">
            {{ $ohneBeisitzer->sum() === 1 ? '1 Kolloquium hat' : $ohneBeisitzer->sum() . ' Kolloquien haben' }} noch keinen Beisitzer.
        </p>
        <p class="mt-1">
            Teilen Sie die Beisitzer vor der Auto-Planung ein. Sonst kann sie nicht darauf achten, ob der Beisitzer zur selben Zeit schon prüft oder abwesend ist.
        </p>
        <details class="mt-1">
            <summary class="cursor-pointer">{{ $ohneBeisitzer->count() === 1 ? '1 Kurs' : $ohneBeisitzer->count() . ' Kurse' }} ansehen</summary>
            <p class="mt-1 max-h-32 overflow-y-auto">{{ $ohneBeisitzer->map(fn ($n, $kurs) => $kurs . ' (' . $n . ')')->join(', ') }}</p>
        </details>
        <p class="mt-2">
            <a href="{{ route('courses.index') }}" class="font-medium text-blue-700 hover:underline">Beisitzer unter „Abitur → Kurse“ einteilen</a>
        </p>
        @if($ohneBeisitzerExtern > 0)
            <p class="mt-2 text-xs">Nicht mitgezählt: {{ $ohneBeisitzerExtern === 1 ? '1 Prüfung' : $ohneBeisitzerExtern . ' Prüfungen' }} externer Bewerber. Für sie lässt sich hier noch kein Beisitzer eintragen.</p>
        @endif
    </div>
@endif
