<x-app-layout>
    <x-slot name="header">
        <div class="flex justify-between items-center">
            <h2 class="font-semibold text-xl text-gray-800 leading-tight">
                Änderungsvorschau: {{ $examPeriod->name }} – {{ implode(' und ', array_map(fn (array $d): string => 'Q' . $d['grade'], $dateien)) }}
            </h2>
            <a href="{{ route('import.form') }}"
               class="px-4 py-2 bg-gray-300 text-gray-700 rounded-md hover:bg-gray-400">
                Zurück
            </a>
        </div>
    </x-slot>

    <div class="py-12">
        <div class="max-w-7xl mx-auto sm:px-6 lg:px-8 space-y-6">

            @php
                $anzahl = fn (array $diff): int => count($diff['new_students'])
                    + count($diff['updated_students'])
                    + count($diff['new_exams'])
                    + count($diff['updated_exams'])
                    + count($diff['removed_exams']);
                $loeschen = array_sum(array_map(fn (array $datei): int => count($datei['diff']['removed_exams']), $dateien));
                $mitPlanung = array_sum(array_map(
                    fn (array $datei): int => count(array_filter($datei['diff']['removed_exams'], fn (array $p): bool => $p['verlust'] !== [])),
                    $dateien
                ));
                $pruefungen = fn (int $n): string => $n === 1 ? '1 Prüfung' : "{$n} Prüfungen";
                $frage = $loeschen === 0 ? null : $pruefungen($loeschen) . ' löschen?'
                    . ($mitPlanung > 0 ? " Bei {$mitPlanung} davon gehen auch Planung oder Punkte verloren." : '')
                    . ' Vorher wird automatisch gesichert.';
                $gesamt = array_sum(array_map(fn (array $datei): int => $anzahl($datei['diff']), $dateien));
            @endphp

            <form action="{{ route('import.process') }}" method="POST" id="importForm" hidden
                  @if ($frage) data-confirm="{{ $frage }}" @endif>
                @csrf
                <input type="hidden" name="delimiter" value="{{ $delimiter }}">
                <input type="hidden" name="corrections" value="{}">
                {{-- Kein clear_existing. `abgleich` erlaubt das Löschen genau der unten
                     aufgeführten Prüfungen (StudentCsvImportService::importDateien). --}}
                @foreach ($dateien as $i => $datei)
                    <input type="hidden" name="dateien[{{ $i }}][temp_path]" value="{{ $datei['tempPath'] }}">
                    <input type="hidden" name="dateien[{{ $i }}][grade]" value="{{ $datei['grade'] }}">
                    <input type="hidden" name="dateien[{{ $i }}][abgleich]" value="{{ $datei['abgleich'] }}">
                    <input type="hidden" name="dateien[{{ $i }}][name]" value="{{ $datei['name'] }}">
                    <input type="hidden" name="dateien[{{ $i }}][erkannt]" value="{{ $datei['erkannt'] ? 1 : 0 }}">
                @endforeach
            </form>

            <x-import-leiste form="importForm" :abbrechen-url="route('import.form')"
                             :anzahl="($gesamt === 1 ? '1 Änderung' : $gesamt . ' Änderungen') . ($loeschen > 0 ? ', davon ' . $pruefungen($loeschen) . ' löschen' : '')"
                             :gesperrt="$gesamt === 0 ? 'Es gibt nichts zu ändern.' : null">
                {{ implode(' und ', array_map(fn (array $d): string => 'Q' . $d['grade'], $dateien)) }}
            </x-import-leiste>

            @if ($hinweis ?? null)
                <div class="p-4 bg-amber-50 border-l-4 border-amber-400 rounded" role="alert">
                    <p class="text-amber-800 font-medium">{{ $hinweis }}</p>
                </div>
            @endif

            @foreach ($dateien as $datei)
            @php
                $diff = $datei['diff'];
                $totalChanges = $anzahl($diff);
                // Vor- und Nachname anders: Unter der Nummer steht jetzt jemand anderes.
                $andere = array_filter($diff['updated_students'], fn (array $s): bool =>
                    $s['old_lastname'] !== $s['new_lastname'] && $s['old_firstname'] !== $s['new_firstname']);
            @endphp

            {{-- Zusammenfassung --}}
            <div class="bg-white overflow-hidden shadow-sm sm:rounded-lg p-6">
                <h3 class="text-lg font-semibold mb-4">Q{{ $datei['grade'] }}: Zusammenfassung der Änderungen</h3>
                <p class="text-sm text-gray-500 -mt-3 mb-4 break-words">
                    {{ $datei['name'] }} · {{ $datei['erkannt'] ? 'Stufe an den Kurscodes erkannt' : 'Stufe nicht erkannt, bitte prüfen' }}
                </p>
                <div class="grid grid-cols-2 md:grid-cols-4 gap-4">
                    <div class="text-center p-4 bg-green-50 rounded-lg">
                        <div class="text-2xl font-bold text-green-600">{{ count($diff['new_students']) }}</div>
                        <div class="text-sm text-gray-600">Neue Schüler</div>
                    </div>
                    <div class="text-center p-4 bg-blue-50 rounded-lg">
                        <div class="text-2xl font-bold text-blue-600">{{ count($diff['new_exams']) + count($diff['updated_exams']) }}</div>
                        <div class="text-sm text-gray-600">Neue/geänd. Prüfungen</div>
                    </div>
                    <div class="text-center p-4 bg-red-50 rounded-lg">
                        <div class="text-2xl font-bold text-red-600">{{ count($diff['removed_exams']) }}</div>
                        <div class="text-sm text-gray-600">Entfernte Prüfungen</div>
                    </div>
                    <div class="text-center p-4 bg-gray-50 rounded-lg">
                        <div class="text-2xl font-bold text-gray-600">{{ $diff['unchanged_count'] }}</div>
                        <div class="text-sm text-gray-600">Unverändert</div>
                    </div>
                </div>

                @if ($totalChanges === 0)
                    <div class="mt-4 p-4 bg-green-50 border-l-4 border-green-400 rounded">
                        <p class="text-green-800 font-medium">✅ Keine Änderungen erkannt – die Datenbank ist bereits aktuell.</p>
                    </div>
                @else
                    <div class="mt-4 p-4 bg-amber-50 border-l-4 border-amber-400 rounded">
                        <p class="text-amber-800 font-medium">⚠️ {{ $totalChanges }} Änderung(en) gefunden. Prüfen Sie die Details unten und bestätigen Sie den Import.</p>
                    </div>
                @endif

                @if ($totalChanges > 0)
                    <p class="text-sm text-gray-600 mt-4">
                        Der Update-Import fügt neue Schüler und Prüfungen hinzu, aktualisiert geänderte Prüfer
                        und löscht die unten aufgeführten Prüfungen, die nicht mehr in der CSV stehen. Bestehende
                        Schüler ohne CSV-Eintrag bleiben unverändert.
                    </p>
                @endif

                @if ($andere !== [])
                    <div class="mt-4 p-4 bg-red-50 border-l-4 border-red-500 rounded" role="alert">
                        <p class="text-red-800 font-medium">
                            Bei {{ count($andere) }} {{ count($andere) === 1 ? 'Nummer' : 'Nummern' }} steht jetzt eine andere Person als bisher.
                        </p>
                        <p class="text-red-800 text-sm mt-1">
                            Wahrscheinlich wurden die Nummern in ASV neu vergeben. Dieser Import würde dann Prüfungen,
                            Planung und Absenzen der falschen Person zuordnen. Brechen Sie ab und nehmen Sie den
                            vollständigen Import über „Vorschau anzeigen“.
                        </p>
                    </div>
                @endif
            </div>

            {{-- Neue Schüler --}}
            @if (count($diff['new_students']) > 0)
            <div class="bg-white overflow-hidden shadow-sm sm:rounded-lg">
                <div class="p-6">
                    <h3 class="text-lg font-semibold mb-4 text-green-700">
                        ➕ Neue Schüler ({{ count($diff['new_students']) }})
                    </h3>
                    <div class="overflow-x-auto">
                        <table class="min-w-full divide-y divide-gray-200 text-sm">
                            <thead class="bg-gray-50">
                                <tr>
                                    <th class="px-4 py-2 text-left text-xs font-medium text-gray-500 uppercase">Nr.</th>
                                    <th class="px-4 py-2 text-left text-xs font-medium text-gray-500 uppercase">Name</th>
                                    <th class="px-4 py-2 text-left text-xs font-medium text-gray-500 uppercase">Prüfungen</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-gray-200">
                                @foreach ($diff['new_students'] as $s)
                                <tr class="bg-green-50">
                                    <td class="px-4 py-2 text-gray-500">{{ $s['external_id'] }}</td>
                                    <td class="px-4 py-2 font-medium">{{ $s['lastname'] }}, {{ $s['firstname'] }}</td>
                                    <td class="px-4 py-2">
                                        @foreach ($s['courses'] as $c)
                                            <span class="inline-block mr-1 px-2 py-0.5 rounded text-xs {{ $c['exam_type'] === 'written' ? 'bg-blue-100 text-blue-700' : 'bg-purple-100 text-purple-700' }}">
                                                {{ $c['course_code'] }} / {{ $c['teacher'] }}
                                            </span>
                                        @endforeach
                                    </td>
                                </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
            @endif


            {{-- Geänderte Schülernamen --}}
            @if (count($diff['updated_students']) > 0)
            <div class="bg-white overflow-hidden shadow-sm sm:rounded-lg">
                <div class="p-6">
                    <h3 class="text-lg font-semibold mb-4 text-blue-700">
                        ✏️ Geänderte Schülernamen ({{ count($diff['updated_students']) }})
                    </h3>
                    <table class="min-w-full divide-y divide-gray-200 text-sm">
                        <thead class="bg-gray-50">
                            <tr>
                                <th class="px-4 py-2 text-left text-xs font-medium text-gray-500 uppercase">Nr.</th>
                                <th class="px-4 py-2 text-left text-xs font-medium text-gray-500 uppercase">Bisher</th>
                                <th class="px-4 py-2 text-left text-xs font-medium text-gray-500 uppercase">Neu</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-200">
                            @foreach ($diff['updated_students'] as $s)
                            <tr class="bg-blue-50">
                                <td class="px-4 py-2 text-gray-500">{{ $s['external_id'] }}</td>
                                <td class="px-4 py-2 line-through text-gray-500">{{ $s['old_lastname'] }}, {{ $s['old_firstname'] }}</td>
                                <td class="px-4 py-2 font-medium text-blue-700">{{ $s['new_lastname'] }}, {{ $s['new_firstname'] }}</td>
                            </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>
            @endif

            {{-- Neue Prüfungen für bestehende Schüler --}}
            @if (count($diff['new_exams']) > 0)
            <div class="bg-white overflow-hidden shadow-sm sm:rounded-lg">
                <div class="p-6">
                    <h3 class="text-lg font-semibold mb-4 text-green-700">
                        ➕ Neue Prüfungen (bestehende Schüler) ({{ count($diff['new_exams']) }})
                    </h3>
                    <table class="min-w-full divide-y divide-gray-200 text-sm">
                        <thead class="bg-gray-50">
                            <tr>
                                <th class="px-4 py-2 text-left text-xs font-medium text-gray-500 uppercase">Schüler</th>
                                <th class="px-4 py-2 text-left text-xs font-medium text-gray-500 uppercase">Kurs</th>
                                <th class="px-4 py-2 text-left text-xs font-medium text-gray-500 uppercase">Lehrer</th>
                                <th class="px-4 py-2 text-left text-xs font-medium text-gray-500 uppercase">Typ</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-200">
                            @foreach ($diff['new_exams'] as $e)
                            <tr class="bg-green-50">
                                <td class="px-4 py-2">{{ $e['student_name'] }}</td>
                                <td class="px-4 py-2 font-mono">{{ $e['course_code'] }}</td>
                                <td class="px-4 py-2">{{ $e['teacher'] }}</td>
                                <td class="px-4 py-2">
                                    <span class="px-2 py-0.5 rounded text-xs {{ $e['exam_type'] === 'written' ? 'bg-blue-100 text-blue-700' : 'bg-purple-100 text-purple-700' }}">
                                        {{ $e['exam_type'] === 'written' ? 'Schriftlich' : 'Mündlich' }}
                                    </span>
                                </td>
                            </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>
            @endif


            {{-- Geänderte Prüfer --}}
            @if (count($diff['updated_exams']) > 0)
            <div class="bg-white overflow-hidden shadow-sm sm:rounded-lg">
                <div class="p-6">
                    <h3 class="text-lg font-semibold mb-4 text-amber-700">
                        ✏️ Geänderte Prüfer ({{ count($diff['updated_exams']) }})
                    </h3>
                    <table class="min-w-full divide-y divide-gray-200 text-sm">
                        <thead class="bg-gray-50">
                            <tr>
                                <th class="px-4 py-2 text-left text-xs font-medium text-gray-500 uppercase">Schüler</th>
                                <th class="px-4 py-2 text-left text-xs font-medium text-gray-500 uppercase">Kurs</th>
                                <th class="px-4 py-2 text-left text-xs font-medium text-gray-500 uppercase">Bisher</th>
                                <th class="px-4 py-2 text-left text-xs font-medium text-gray-500 uppercase">Neu</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-200">
                            @foreach ($diff['updated_exams'] as $e)
                            <tr class="bg-amber-50">
                                <td class="px-4 py-2">{{ $e['student_name'] }}</td>
                                <td class="px-4 py-2 font-mono">{{ $e['course_code'] }}</td>
                                <td class="px-4 py-2 line-through text-gray-500">{{ $e['old_teacher'] }}</td>
                                <td class="px-4 py-2 font-medium text-amber-700">{{ $e['new_teacher'] }}</td>
                            </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>
            @endif

            {{-- Entfernte Prüfungen --}}
            @if (count($diff['removed_exams']) > 0)
            <div class="bg-white overflow-hidden shadow-sm sm:rounded-lg">
                <div class="p-6">
                    <h3 class="text-lg font-semibold mb-4 text-red-700">
                        🗑️ Entfernte Prüfungen ({{ count($diff['removed_exams']) }})
                        <span class="text-sm font-normal text-gray-500 ml-2">(werden beim Importieren gelöscht)</span>
                    </h3>
                    <table class="min-w-full divide-y divide-gray-200 text-sm">
                        <thead class="bg-gray-50">
                            <tr>
                                <th class="px-4 py-2 text-left text-xs font-medium text-gray-500 uppercase">Schüler</th>
                                <th class="px-4 py-2 text-left text-xs font-medium text-gray-500 uppercase">Kurs</th>
                                <th class="px-4 py-2 text-left text-xs font-medium text-gray-500 uppercase">Lehrer</th>
                                <th class="px-4 py-2 text-left text-xs font-medium text-gray-500 uppercase">Typ</th>
                                <th class="px-4 py-2 text-left text-xs font-medium text-gray-500 uppercase">Geht mit verloren</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-200">
                            @foreach ($diff['removed_exams'] as $e)
                            <tr class="bg-red-50">
                                <td class="px-4 py-2">{{ $e['student_name'] }}</td>
                                <td class="px-4 py-2 font-mono">{{ $e['course_code'] }}</td>
                                <td class="px-4 py-2">{{ $e['teacher'] }}</td>
                                <td class="px-4 py-2">
                                    <span class="px-2 py-0.5 rounded text-xs {{ $e['exam_type'] === 'written' ? 'bg-blue-100 text-blue-700' : 'bg-purple-100 text-purple-700' }}">
                                        {{ $e['exam_type'] === 'written' ? 'Schriftlich' : 'Mündlich' }}
                                    </span>
                                </td>
                                <td class="px-4 py-2">
                                    @if ($e['verlust'] !== [])
                                        <span class="font-medium text-red-700">⚠️ {{ implode(', ', $e['verlust']) }}</span>
                                    @else
                                        <span class="text-gray-500">nichts weiter</span>
                                    @endif
                                </td>
                            </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>
            @endif


            {{-- Entfernte Schüler --}}
            @if (count($diff['removed_students']) > 0)
            <div class="bg-white overflow-hidden shadow-sm sm:rounded-lg">
                <div class="p-6">
                    <h3 class="text-lg font-semibold mb-4 text-red-700">
                        👤 Nur in DB (nicht in CSV) ({{ count($diff['removed_students']) }})
                        <span class="text-sm font-normal text-gray-500 ml-2">(werden beim Update-Import NICHT gelöscht)</span>
                    </h3>
                    <table class="min-w-full divide-y divide-gray-200 text-sm">
                        <thead class="bg-gray-50">
                            <tr>
                                <th class="px-4 py-2 text-left text-xs font-medium text-gray-500 uppercase">Nr.</th>
                                <th class="px-4 py-2 text-left text-xs font-medium text-gray-500 uppercase">Name</th>
                                <th class="px-4 py-2 text-left text-xs font-medium text-gray-500 uppercase">Prüfungen</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-200">
                            @foreach ($diff['removed_students'] as $s)
                            <tr class="bg-red-50 opacity-60">
                                <td class="px-4 py-2 text-gray-500">{{ $s['external_id'] }}</td>
                                <td class="px-4 py-2">{{ $s['lastname'] }}, {{ $s['firstname'] }}</td>
                                <td class="px-4 py-2 text-gray-500">{{ $s['exam_count'] }} Prüfung(en)</td>
                            </tr>
                            @endforeach
                        </tbody>
                    </table>
                    <p class="mt-3 text-xs text-gray-500">
                        ℹ️ Diese Schüler bleiben in der Datenbank. Verwenden Sie den vollständigen Import mit "Bestehende Daten löschen", um sie zu entfernen.
                    </p>
                </div>
            </div>
            @endif
            @endforeach

        </div>
    </div>
</x-app-layout>
