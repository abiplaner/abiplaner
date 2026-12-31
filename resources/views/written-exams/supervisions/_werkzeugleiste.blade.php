{{-- Stand, automatische Verteilung und Einrichtung in einer Leiste --}}
@php
    $offenGesamt = $plaetze->sum(fn ($p) => max(0, $p['soll'] - $p['ist']));
    $komplett = $raumstand['ist'] >= $raumstand['soll'];
@endphp
<div class="bg-white dark:bg-gray-800 shadow-sm rounded-lg border dark:border-gray-700">
    <div class="px-4 py-2.5 flex flex-wrap items-center gap-x-4 gap-y-2 text-sm">
        <span class="font-semibold {{ $komplett ? 'text-green-700 dark:text-green-300' : 'text-gray-800 dark:text-gray-100' }}">
            {{ $raumstand['ist'] }} von {{ $raumstand['soll'] }} Raumaufsichten besetzt
        </span>
        <span class="text-xs text-gray-500 dark:text-gray-400">
            Gang {{ $plaetze->where('typ', 'corridor')->sum('ist') }}/{{ $plaetze->where('typ', 'corridor')->sum('soll') }}
            · Reserve {{ $plaetze->where('typ', 'reserve')->sum('ist') }}/{{ $plaetze->where('typ', 'reserve')->sum('soll') }}
            @if($centralTypes->isNotEmpty())
                · Zusatz {{ $plaetze->where('typ', 'extra')->sum('ist') }}/{{ $plaetze->where('typ', 'extra')->sum('soll') }}
            @endif
        </span>
        @unlessarchive
        <div class="flex flex-wrap items-center gap-2 ml-auto">
            @if($letzteVerteilung && !$vorschlag)
                <form method="POST" action="{{ route('written-exams.supervisions.verteilung.zuruecknehmen', $writtenExamYearDate) }}"
                      data-confirm="Die automatische Verteilung vom {{ $letzteVerteilung['zeitpunkt'] }} Uhr zurücknehmen? {{ $letzteVerteilung['anzahl'] === 1 ? '1 Aufsicht wird' : $letzteVerteilung['anzahl'] . ' Aufsichten werden' }} gelöscht. Von Hand eingeteilte bleiben.">
                    @csrf
                    <input type="hidden" name="verteilung" value="{{ $letzteVerteilung['id'] }}">
                    <button type="submit" class="px-3 py-1.5 rounded-lg text-sm bg-gray-100 hover:bg-gray-200 dark:bg-gray-700 dark:hover:bg-gray-600 text-gray-700 dark:text-gray-200"
                            title="Verteilung vom {{ $letzteVerteilung['zeitpunkt'] }} Uhr">Verteilung rückgängig ({{ $letzteVerteilung['anzahl'] }})</button>
                </form>
            @endif
            @if($entfernt > 0 && !$vorschlag)
                <form method="POST" action="{{ route('written-exams.supervisions.entfernte-zurueckholen', $writtenExamYearDate) }}">
                    @csrf
                    <button type="submit" class="px-3 py-1.5 rounded-lg text-sm bg-gray-100 hover:bg-gray-200 dark:bg-gray-700 dark:hover:bg-gray-600 text-gray-700 dark:text-gray-200">Entfernen rückgängig ({{ $entfernt }})</button>
                </form>
            @endif
            @if($eingeteilt > 0 && !$vorschlag)
                <form method="POST" action="{{ route('written-exams.supervisions.clear', $writtenExamYearDate) }}"
                      data-confirm="{{ $eingeteilt === 1 ? 'Die eine Aufsicht dieses Tages entfernen?' : 'Alle ' . $eingeteilt . ' Aufsichten dieses Tages entfernen, auch die von Hand eingeteilten?' }}">
                    @csrf @method('DELETE')
                    <button type="submit" class="px-3 py-1.5 rounded-lg text-sm bg-gray-100 hover:bg-red-100 dark:bg-gray-700 dark:hover:bg-red-900/40 text-red-700 dark:text-red-300">Alle entfernen</button>
                </form>
            @endif
            <button type="button" @click="einrichten = !einrichten" :aria-expanded="einrichten"
                    class="px-3 py-1.5 rounded-lg text-sm bg-gray-100 hover:bg-gray-200 dark:bg-gray-700 dark:hover:bg-gray-600 text-gray-700 dark:text-gray-200">Raster und Positionen</button>
            @if(!$vorschlag)
                @if($offenGesamt === 0)
                    <span id="nichts-offen" class="text-xs text-gray-500 dark:text-gray-400">Alle Plätze sind besetzt.</span>
                @endif
                <button type="button" @if($offenGesamt === 0) aria-describedby="nichts-offen" @endif @click="verteilen = !verteilen" :aria-expanded="verteilen" @disabled($offenGesamt === 0)
                        class="px-3 py-1.5 rounded-lg text-sm font-medium bg-indigo-600 hover:bg-indigo-700 disabled:opacity-50 disabled:cursor-not-allowed text-white">Automatisch verteilen</button>
            @endif
        </div>
        @endarchive
    </div>

    @unlessarchive
    @if(!$vorschlag)
        <form x-show="verteilen" x-cloak method="POST" action="{{ route('written-exams.supervisions.vorschlag', $writtenExamYearDate) }}"
              class="px-4 py-3 border-t dark:border-gray-700 text-sm space-y-3">
            @csrf
            <p class="text-gray-600 dark:text-gray-300">
                Schlägt Lehrkräfte für die offenen Plätze vor. Eingeteilte Aufsichten bleiben unverändert, gespeichert wird erst nach der Vorschau.
            </p>
            <div class="flex flex-wrap gap-x-5 gap-y-2">
                @foreach(['waiting' => 'Räume', 'corridor' => 'Gangaufsicht', 'extra' => 'Zusätzliche Positionen', 'reserve' => 'Reserve'] as $typ => $typName)
                    @php $offenHier = $plaetze->where('typ', $typ)->sum(fn ($p) => max(0, $p['soll'] - $p['ist'])); @endphp
                    @if($plaetze->contains('typ', $typ))
                        <label class="inline-flex items-center gap-2">
                            <input type="checkbox" name="typen[]" value="{{ $typ }}" @checked($offenHier > 0) @disabled($offenHier === 0) class="rounded border-gray-300 text-indigo-600">
                            {{ $typName }} <span class="text-gray-400">({{ $offenHier }} offen)</span>
                        </label>
                    @endif
                @endforeach
            </div>
            <label class="flex items-center gap-2">
                <input type="checkbox" name="trotz_unterricht" value="1" class="rounded border-gray-300 text-indigo-600">
                Wenn sonst niemand frei ist, auch Lehrkräfte einteilen, die Unterricht hätten (Vertretung nötig)
            </label>
            <button type="submit" class="px-4 py-1.5 rounded-lg font-medium bg-indigo-600 hover:bg-indigo-700 text-white">Vorschlag berechnen</button>
        </form>
    @else
        <div id="vorschlag" class="px-4 py-3 border-t-2 border-indigo-400 bg-indigo-50/60 dark:bg-indigo-900/20 text-sm space-y-2">
            <div class="flex flex-wrap items-center gap-3">
                <p class="font-semibold text-gray-900 dark:text-gray-100">
                    Vorschlag: {{ count($vorschlag['eintraege']) }} von {{ $vorschlag['offen'] }} offenen Plätzen besetzt
                    <span class="font-normal text-gray-600 dark:text-gray-300">– noch nicht gespeichert, im Plan gestrichelt umrandet</span>
                </p>
                <div class="flex items-center gap-2 ml-auto">
                    <form method="POST" action="{{ route('written-exams.supervisions.vorschlag.verwerfen', $writtenExamYearDate) }}">
                        @csrf
                        <button type="submit" class="px-3 py-1.5 rounded-lg bg-white hover:bg-gray-100 dark:bg-gray-700 dark:hover:bg-gray-600 border border-gray-300 dark:border-gray-600 text-gray-700 dark:text-gray-200">Verwerfen</button>
                    </form>
                    @if(count($vorschlag['eintraege']) > 0)
                        <form method="POST" action="{{ route('written-exams.supervisions.vorschlag.uebernehmen', $writtenExamYearDate) }}">
                            @csrf
                            <button type="submit" class="px-4 py-1.5 rounded-lg font-medium bg-indigo-600 hover:bg-indigo-700 text-white">Übernehmen</button>
                        </form>
                    @endif
                </div>
            </div>
            @if(count($vorschlag['luecken']) > 0)
                <div class="text-red-800 dark:text-red-200">
                    <p class="font-medium">Diese Plätze bleiben offen:</p>
                    <ul class="list-disc ml-5">
                        @foreach($vorschlag['luecken'] as $luecke)
                            <li>{{ $luecke['platz'] }}, {{ $luecke['zeit'] }} Uhr{{ $luecke['fehlen'] > 1 ? ' (' . $luecke['fehlen'] . ' Aufsichten)' : '' }}: {{ $luecke['gruende'] }}</li>
                        @endforeach
                    </ul>
                </div>
            @endif
            @php $mitVertretung = collect($vorschlag['eintraege'])->where('lage', 'unterricht'); @endphp
            @if($mitVertretung->isNotEmpty())
                <p class="text-amber-800 dark:text-amber-200">Vertretung nötig für: {{ $mitVertretung->pluck('kuerzel')->unique()->join(', ') }}.</p>
            @endif
            @if(count($vorschlag['belastung']) > 0)
                <details>
                    <summary class="cursor-pointer text-gray-600 dark:text-gray-300">Belastung der {{ count($vorschlag['belastung']) }} eingeteilten Lehrkräfte ansehen</summary>
                    <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">Neue Aufsichten an diesem Tag, dahinter die gesamte Aufsichtszeit im schriftlichen Abitur.</p>
                    <ul class="mt-1 grid sm:grid-cols-2 lg:grid-cols-4 gap-x-6 text-xs text-gray-700 dark:text-gray-200 tabular-nums">
                        @foreach($vorschlag['belastung'] as $zeile)
                            <li class="flex justify-between gap-3"><span class="truncate">{{ $zeile['name'] }}</span><span class="whitespace-nowrap">+{{ $zeile['neu'] }} · {{ $zeile['minuten'] }} Min.</span></li>
                        @endforeach
                    </ul>
                </details>
            @endif
        </div>
    @endif
    @endarchive
</div>
