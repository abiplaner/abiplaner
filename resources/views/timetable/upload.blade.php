<x-app-layout>
    <x-slot name="header">
        <div class="flex justify-between items-center">
            <h2 class="font-semibold text-xl text-gray-800 leading-tight">
                Stundenplan importieren
            </h2>
            <a href="{{ route('timetable.exam-schedule') }}" class="px-4 py-2 bg-gray-300 text-gray-700 rounded-md hover:bg-gray-400">
                Zum Klausurenplan
            </a>
        </div>
    </x-slot>

    <div class="py-12">
        <div class="max-w-4xl mx-auto sm:px-6 lg:px-8">
            
            {{-- Fehlermeldungen gibt bereits layouts/app.blade.php aus. --}}

            <div class="bg-white overflow-hidden shadow-sm sm:rounded-lg">
                <div class="p-6">
                    @unlessarchive
                    <h3 class="text-lg font-semibold mb-4">Datei hochladen</h3>

                    <form method="POST" action="{{ route('timetable.preview') }}" enctype="multipart/form-data" class="space-y-6">
                        @csrf

                        <div>
                            <label for="timetable_file" class="block text-sm font-medium text-gray-700 mb-2">
                                Stundenplan aus Untis *
                            </label>
                            <input type="file"
                                   name="timetable_file"
                                   id="timetable_file"
                                   accept=".txt,.csv"
                                   required
                                   class="block w-full text-sm text-gray-900 border border-gray-300 rounded-lg cursor-pointer bg-gray-50 focus:outline-none focus:border-blue-500">
                            <p class="mt-1 text-sm text-gray-500">TXT- oder CSV-Datei, höchstens 10 MB</p>

                            @if ($lehrkraefteAnzahl > 0)
                                <p class="mt-3 text-sm text-green-700">
                                    ✓ {{ $lehrkraefteAnzahl === 1 ? '1 Lehrkraft ist' : $lehrkraefteAnzahl . ' Lehrkräfte sind' }} eingelesen.
                                    Sie brauchen hier nur den Stundenplan.
                                </p>
                            @else
                                <div class="mt-3 flex flex-wrap items-center justify-between gap-3 bg-amber-50 border border-amber-300 rounded-lg p-4">
                                    <p class="text-sm text-amber-900">
                                        <strong>Bitte lesen Sie zuerst die Lehrkräfte ein.</strong>
                                        Der Stundenplan enthält nur ihre Kürzel, keine Namen.
                                    </p>
                                    <a href="{{ route('teachers.import.form') }}"
                                       class="px-4 py-2 bg-blue-600 text-white rounded-md hover:bg-blue-700">
                                        Lehrkräfte einlesen
                                    </a>
                                </div>
                            @endif
                        </div>

                        <div class="flex flex-wrap items-center gap-x-8 gap-y-3">
                            <div class="flex items-center gap-3">
                                <label for="school_year" class="text-sm font-medium text-gray-700">Schuljahr</label>
                                <select name="school_year" id="school_year" required
                                        class="rounded-md border-gray-300 text-sm shadow-sm focus:border-blue-500 focus:ring-blue-500">
                                    @php($laufendesJahr = old('school_year', \App\Support\SchoolYear::current()))
                                    @foreach(\App\Support\SchoolYear::options($laufendesJahr) as $jahr)
                                        <option value="{{ $jahr }}" @selected($laufendesJahr === $jahr)>{{ $jahr }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <label class="flex items-center gap-2 text-sm text-gray-700">
                                <input type="checkbox" name="only_oberstufe" value="1" @checked(old('only_oberstufe'))
                                       class="rounded border-gray-300 text-blue-600 shadow-sm focus:ring-blue-500">
                                Nur Q12 und Q13 einlesen
                            </label>
                        </div>

                        {{-- Dieselbe Datei wie beim Lehrkräfte-Import; hier nur die Abkürzung,
                             beides in einem Zug zu aktualisieren. --}}
                        <details class="border border-gray-200 rounded-lg" @error('teachers_file') open @enderror>
                            <summary class="cursor-pointer px-4 py-3 text-sm font-medium text-gray-700">
                                Lehrkräfte gleichzeitig aktualisieren (nur bei Änderungen)
                            </summary>
                            <div class="px-4 pb-4 space-y-3">
                                <p class="text-sm text-gray-600">
                                    Das ist dieselbe Datei wie beim Import „Lehrkräfte aus ASV“. Sie brauchen sie nur,
                                    wenn sich seit dem letzten Einlesen Namen, Amtsbezeichnungen, Fächer oder Stunden
                                    geändert haben. Aktualisiert werden nur Lehrkräfte, die im Stundenplan vorkommen.
                                    <a href="{{ route('setup.imports') }}#lehrkraefte" class="font-medium text-indigo-600 hover:text-indigo-800">Anleitung zu „Lehrkräfte aus ASV“</a>
                                </p>
                                <div>
                                    <label for="teachers_file" class="block text-sm font-medium text-gray-700 mb-2">
                                        Lehrkräfte aus ASV
                                    </label>
                                    <input type="file"
                                           name="teachers_file"
                                           id="teachers_file"
                                           accept=".csv,.txt"
                                           class="block w-full text-sm text-gray-900 border border-gray-300 rounded-lg cursor-pointer bg-gray-50 focus:outline-none focus:border-blue-500">
                                    <p class="mt-1 text-sm text-gray-500">CSV-Datei, höchstens 2 MB</p>
                                </div>
                            </div>
                        </details>

                        <div class="flex gap-4">
                            <button type="submit" data-busy="Datei wird gelesen …"
                                    class="px-4 py-2 bg-blue-600 text-white rounded-md hover:bg-blue-700 focus:outline-none focus:ring-2 focus:ring-blue-500 focus:ring-offset-2">
                                Vorschau anzeigen
                            </button>
                            <a href="{{ route('timetable.exam-schedule') }}"
                               class="px-4 py-2 bg-gray-300 text-gray-700 rounded-md hover:bg-gray-400">
                                Abbrechen
                            </a>
                        </div>
                    </form>
                    @else
                    <p class="text-sm text-gray-500">Der Stundenplan-Import ist in der Archivansicht deaktiviert.</p>
                    @endarchive
                </div>
            </div>

            {{-- Herkunft und Format, in derselben Reihenfolge wie bei den anderen Importen --}}
            <div class="mt-6 bg-amber-50 border-2 border-amber-400 rounded-lg p-4 text-sm text-amber-900">
                <h3 class="text-base font-semibold mb-1">Woher stammen die Daten? (Untis)</h3>
                <p>
                    In Untis <strong>Datei → Export → Text</strong> öffnen, die Tabelle <strong>„Unterricht“</strong> wählen
                    und als <strong>TXT</strong> oder <strong>CSV</strong> speichern.
                </p>
            </div>

            <div class="mt-6 bg-blue-50 border-l-4 border-blue-400 p-4 text-sm text-blue-700">
                <h3 class="font-medium text-blue-800 mb-2">Format der Stundenplan-Datei</h3>
                <p>Felder: Nummer, Klasse, Lehrkraft, Fach oder Kurs, Raum, Tag, Stunde.</p>
                <p class="mt-2">Beispiel:</p>
                <code class="block bg-white p-2 mt-1 rounded text-xs break-all">1275,"Q12","SNA","1d1","A201",3,3,,</code>
            </div>
        </div>
    </div>
</x-app-layout>
