<x-app-layout>
    <x-slot name="header">
        <div class="flex justify-between items-center">
            <h2 class="font-semibold text-xl text-gray-800 dark:text-gray-200 leading-tight">
                Aufsichten – Schriftliche Prüfungen {{ $jahr }}
            </h2>
            <div class="flex items-center gap-2">
                <a href="{{ route('written-exams.exports.supervisions-signature-sheets-pdf') }}" data-pdf-stand
                   target="_blank"
                   class="inline-flex items-center px-4 py-2 bg-purple-100 hover:bg-purple-200 dark:bg-purple-900/30 dark:hover:bg-purple-900/50 text-purple-700 dark:text-purple-300 text-sm font-medium rounded-lg transition-colors shadow-sm">
                    <svg class="w-4 h-4 mr-2" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z"/>
                    </svg>
                    PDF Unterschriftsbögen
                </a>
                <a href="{{ route('written-exams.exports.supervisions-overview-pdf') }}" data-pdf-stand
                   target="_blank"
                   class="inline-flex items-center px-4 py-2 bg-red-100 hover:bg-red-200 dark:bg-red-900/30 dark:hover:bg-red-900/50 text-red-700 dark:text-red-300 text-sm font-medium rounded-lg transition-colors shadow-sm">
                    <svg class="w-4 h-4 mr-2" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 10v6m0 0l-3-3m3 3l3-3m2 8H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"/>
                    </svg>
                    PDF Gesamtplan
                </a>
                <a href="{{ route('written-exams.exports.supervisions-overview-excel') }}"
                   class="inline-flex items-center px-4 py-2 bg-green-100 hover:bg-green-200 dark:bg-green-900/30 dark:hover:bg-green-900/50 text-green-700 dark:text-green-300 text-sm font-medium rounded-lg transition-colors shadow-sm">
                    <svg class="w-4 h-4 mr-2" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 10v6m0 0l-3-3m3 3l3-3m2 8H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"/>
                    </svg>
                    Excel Gesamtplan
                </a>
                <a href="{{ route('written-exams.exports.supervisions-teacher-list-pdf') }}" data-pdf-stand
                   target="_blank"
                   class="inline-flex items-center px-4 py-2 bg-orange-100 hover:bg-orange-200 dark:bg-orange-900/30 dark:hover:bg-orange-900/50 text-orange-700 dark:text-orange-300 text-sm font-medium rounded-lg transition-colors shadow-sm">
                    <svg class="w-4 h-4 mr-2" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 20h5v-2a3 3 0 00-5.356-1.857M17 20H7m10 0v-2c0-.656-.126-1.283-.356-1.857M7 20H2v-2a3 3 0 015.356-1.857M7 20v-2c0-.656.126-1.283.356-1.857m0 0a5.002 5.002 0 019.288 0M15 7a3 3 0 11-6 0 3 3 0 016 0z"/>
                    </svg>
                    PDF Lehrkräfte
                </a>
                <a href="{{ route('written-exams.supervisions.time-slots.index') }}"
                   class="inline-flex items-center px-4 py-2 bg-indigo-600 hover:bg-indigo-700 text-white text-sm font-medium rounded-lg transition-colors shadow-sm">
                    <svg class="w-4 h-4 mr-2" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z"/>
                    </svg>
                    Zeitslots verwalten
                </a>
            </div>
        </div>
    </x-slot>

    <div class="py-12">
        <div class="max-w-7xl mx-auto sm:px-6 lg:px-8">
            <div class="bg-white dark:bg-gray-800 overflow-hidden shadow-sm sm:rounded-lg">
                <div class="p-6 text-gray-900 dark:text-gray-100">

                    @if($tage->isEmpty())
                        <div class="text-center py-12 text-gray-500 dark:text-gray-400">
                            <p class="text-lg font-medium">Für das Abitur {{ $jahr }} sind noch keine Prüfungstermine hinterlegt.</p>
                        </div>
                    @else
                        @php
                            $mitRaum  = $tage->filter(fn ($t) => $t['raeume'] > 0);
                            $fertig   = $mitRaum->filter(fn ($t) => $t['ist'] >= $t['soll'])->count();
                        @endphp
                        <p class="mb-4 text-sm text-gray-600 dark:text-gray-300">
                            @if($mitRaum->isEmpty())
                                Noch kein Prüfungstag hat Räume. Zuerst unter
                                <a href="{{ route('written-exams.dates.index') }}" class="text-blue-600 dark:text-blue-400 underline">Schriftliche Prüfungstermine</a>
                                Räume zuordnen, dann die Aufsichten planen.
                            @else
                                {{ $fertig }} von {{ $mitRaum->count() }} {{ $mitRaum->count() === 1 ? 'Prüfungstag' : 'Prüfungstagen' }} mit Räumen {{ $fertig === 1 ? 'ist' : 'sind' }} vollständig besetzt.
                            @endif
                        </p>

                        <div class="overflow-x-auto">
                            <table class="min-w-full divide-y divide-gray-200 dark:divide-gray-700">
                                <thead class="bg-gray-50 dark:bg-gray-700">
                                    <tr class="text-xs font-medium text-gray-500 dark:text-gray-300">
                                        <th class="px-4 py-3 text-left">Datum</th>
                                        <th class="px-4 py-3 text-left">Prüfungen</th>
                                        <th class="px-4 py-3 text-right">Räume</th>
                                        <th class="px-4 py-3 text-right">Raumaufsichten</th>
                                        <th class="px-4 py-3 text-left">Status</th>
                                        <th class="px-4 py-3"><span class="sr-only">Aktion</span></th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y divide-gray-200 dark:divide-gray-700">
                                    @foreach($tage as $tagString => $tag)
                                        @php
                                            $carbon = \Carbon\Carbon::parse($tagString)->locale('de');
                                            $erster = $tag['termine']->first();
                                        @endphp
                                        <tr class="hover:bg-gray-50 dark:hover:bg-gray-700/50 transition-colors {{ $tag['raeume'] === 0 ? 'text-gray-400 dark:text-gray-500' : '' }}">
                                            <td class="px-4 py-3 whitespace-nowrap text-sm">
                                                <span class="font-semibold">{{ $carbon->isoFormat('DD.MM.YYYY') }}</span>
                                                <span class="block text-xs text-gray-400 dark:text-gray-500">{{ $carbon->isoFormat('dddd') }}</span>
                                            </td>
                                            <td class="px-4 py-3 text-sm">
                                                @foreach($tag['termine'] as $termin)
                                                    <span class="block">
                                                        <span class="text-xs tabular-nums text-gray-500 dark:text-gray-400">{{ $termin->getStartTime()->format('H:i') }}–{{ $termin->getEndTime()->format('H:i') }}</span>
                                                        {{ $termin->slot->name }}
                                                    </span>
                                                @endforeach
                                            </td>
                                            <td class="px-4 py-3 text-right text-sm tabular-nums">{{ $tag['raeume'] ?: '–' }}</td>
                                            <td class="px-4 py-3 text-right text-sm tabular-nums whitespace-nowrap">
                                                @if($tag['raeume'] > 0)
                                                    {{ $tag['ist'] }} von {{ $tag['soll'] }}
                                                @else
                                                    –
                                                @endif
                                            </td>
                                            <td class="px-4 py-3 whitespace-nowrap">
                                                @if($tag['raeume'] === 0)
                                                    <span class="text-xs">noch keine Räume</span>
                                                @elseif($tag['ist'] >= $tag['soll'])
                                                    <span class="inline-flex px-2.5 py-1 rounded-full text-xs font-medium bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-300">vollständig</span>
                                                @else
                                                    <span class="inline-flex px-2.5 py-1 rounded-full text-xs font-medium bg-yellow-100 text-yellow-700 dark:bg-yellow-900/30 dark:text-yellow-300">{{ $tag['soll'] - $tag['ist'] }} offen</span>
                                                @endif
                                            </td>
                                            <td class="px-4 py-3 text-right whitespace-nowrap">
                                                @if($tag['raeume'] > 0)
                                                    <a href="{{ route('written-exams.supervisions.plan', $erster) }}"
                                                       class="inline-flex items-center px-3 py-1.5 rounded-lg text-sm font-medium bg-blue-600 hover:bg-blue-700 text-white transition-colors">
                                                        Planen
                                                    </a>
                                                @else
                                                    <a href="{{ route('written-exams.dates.day-assign', $tagString) }}" class="text-sm text-blue-600 dark:text-blue-400 hover:underline">Räume zuordnen</a>
                                                @endif
                                            </td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    @endif
                </div>
            </div>
        </div>
    </div>
</x-app-layout>
