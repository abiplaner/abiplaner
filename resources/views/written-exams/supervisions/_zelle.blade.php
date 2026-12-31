{{--
    Eine Zelle des Aufsichtsplans.
    Besetzt: Name mit „Ersetzen“ und „Entfernen“. Offen: je fehlender Aufsicht
    ein Auswahlfeld. Voll besetzt gibt es kein leeres Feld, nur „weitere“.
    Parameter: $aufsichten, $slot, $anker, $felder, $name
--}}
@php
    $slotKey    = $slot?->id ?? 'none';
    $platz      = $plaetze->get(\App\Services\AufsichtsplanService::schluessel($anker, $slot?->id));
    $soll       = $platz['soll'] ?? 0;
    $geplant    = collect($vorschlag['eintraege'] ?? [])->where('schluessel', $platz['schluessel'] ?? null);
    $luecke     = collect($vorschlag['luecken'] ?? [])->firstWhere('schluessel', $platz['schluessel'] ?? null);
    $fehlen     = max(0, $soll - $aufsichten->count());
    $wo         = $name . ($slot ? ', ' . substr($slot->start_time, 0, 5) . ' Uhr' : '');
@endphp
<td @if($slot && in_array($slot->id, $ruhend, true)) x-show="alleZeiten" x-cloak @endif class="px-2 py-2 align-top border-l dark:border-l-gray-700 {{ $platz === null ? 'bg-gray-50/70 dark:bg-gray-900/20' : '' }}">
    @foreach($aufsichten as $aufsicht)
        @php
            $lage = $teacherCategoryMaps[$slotKey][$aufsicht->teacher_id] ?? 'unknown';
        @endphp
        <div x-data="{ ersetzen: false }" class="mb-1.5">
            <span class="inline-flex max-w-full px-2 py-0.5 rounded text-xs font-medium {{ $catBadge[$lage] }}" title="{{ $catTitle[$lage] }}">
                <span class="truncate"><span class="font-semibold">{{ $aufsicht->teacher->shortcode ?? '?' }}</span> {{ $aufsicht->teacher->lastname ?? '' }}</span>
            </span>
            @unlessarchive
            <div class="flex items-center gap-2 mt-0.5 text-xs text-gray-500 dark:text-gray-400">
                <button type="button" @click="ersetzen = !ersetzen; if (ersetzen) $nextTick(() => $root.querySelector('select').focus())" :aria-expanded="ersetzen"
                        class="hover:text-blue-700 dark:hover:text-blue-300 hover:underline">Ersetzen</button>
                <form method="POST" action="{{ route('written-exams.supervisions.unassign-teacher', [$writtenExamYearDate, $aufsicht]) }}"
                      data-confirm="{{ $aufsicht->teacher->shortcode ?? 'Diese Lehrkraft' }} aus „{{ $wo }}“ entfernen?" class="inline">
                    @csrf @method('DELETE')
                    <input type="hidden" name="anker" value="{{ $anker }}">
                    <button type="submit" class="hover:text-red-700 dark:hover:text-red-300 hover:underline">Entfernen</button>
                </form>
            </div>
            <div x-show="ersetzen" x-cloak>
                @include('written-exams.supervisions._assign-form', ['termin' => $writtenExamYearDate, 'aufsicht' => $aufsicht, 'beschriftung' => ($aufsicht->teacher->shortcode ?? 'Lehrkraft') . ' ersetzen, ' . $wo])
            </div>
            @endarchive
        </div>
    @endforeach

    @foreach($geplant as $eintrag)
        <span class="flex max-w-full w-fit mb-1.5 px-2 py-0.5 rounded text-xs border-2 border-dashed border-indigo-400 text-indigo-800 dark:text-indigo-200 dark:border-indigo-500" title="Vorschlag, noch nicht gespeichert">
            <span class="truncate"><span class="font-semibold">{{ $eintrag['kuerzel'] }}</span> {{ $eintrag['name'] }}</span>
        </span>
    @endforeach
    @if($luecke)
        <span class="block mb-1 text-xs font-medium text-red-700 dark:text-red-300" title="{{ $luecke['gruende'] }}">{{ $luecke['fehlen'] === 1 ? 'niemand frei' : $luecke['fehlen'] . ' × niemand frei' }}</span>
    @endif

    @if($vorschlag === null)
        @for($i = 0; $i < $fehlen; $i++)
            @include('written-exams.supervisions._assign-form', ['termin' => $writtenExamYearDate, 'aufsicht' => null, 'beschriftung' => 'Aufsicht einteilen, ' . $wo])
        @endfor
        @if($fehlen === 0)
            @unlessarchive
            <div x-data="{ offen: false }">
                <button type="button" x-show="!offen" @click="offen = true; $nextTick(() => $root.querySelector('select').focus())"
                        class="text-xs text-gray-400 dark:text-gray-500 hover:text-gray-700 dark:hover:text-gray-200 hover:underline"
                        @if($platz === null) title="In dieser Zeit wird hier nicht geprüft" @endif>+ {{ $platz === null ? 'zusätzlich' : 'weitere' }}</button>
                <div x-show="offen" x-cloak>
                    @include('written-exams.supervisions._assign-form', ['termin' => $writtenExamYearDate, 'aufsicht' => null, 'beschriftung' => 'Weitere Aufsicht einteilen, ' . $wo])
                </div>
            </div>
            @endarchive
        @endif
    @endif
</td>
