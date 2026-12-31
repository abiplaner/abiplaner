{{-- Prüfer und Beisitzer für die Kolloquien externer Bewerber: Sie haben keinen Kurs und stehen deshalb nicht in der Kursliste.
     $externeKolloquien: StudentExam[], $teachers wie in der Kursliste --}}
<div id="externe-beisitzer" class="mt-6 scroll-mt-24 bg-white dark:bg-gray-800 overflow-hidden shadow-sm sm:rounded-lg">
    <div class="p-6 text-gray-900 dark:text-gray-100">
        <h3 class="text-lg font-semibold">Prüfer und Beisitzer für externe Bewerber</h3>
        <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">
            Externe Bewerber gehören zu keinem Kurs. Teilen Sie Prüfer und Beisitzer deshalb hier für jede mündliche Prüfung ein.
            Zur Wahl stehen die Lehrkräfte des Fachs. Einen Termin bekommt eine Prüfung erst, wenn der Prüfer feststeht.
            Ohne Prüfer: <span id="externe-ohne-pruefer" class="font-semibold">{{ $externeKolloquien->whereNull('examiner_id')->count() }}</span>,
            ohne Beisitzer: <span id="externe-ohne-beisitzer" class="font-semibold">{{ $externeKolloquien->whereNull('assessor_id')->count() }}</span>
        </p>
        <p id="externe-beisitzer-meldung" role="alert" class="mt-3 rounded-md bg-red-50 px-3 py-2 text-sm text-red-800" hidden></p>
        <div class="mt-4 overflow-x-auto">
            <table class="min-w-full divide-y divide-gray-200 dark:divide-gray-700 text-sm">
                <thead>
                    <tr class="text-left text-xs font-medium uppercase text-gray-500 dark:text-gray-400">
                        <th class="px-3 py-2">Bewerber</th>
                        <th class="px-3 py-2">Fach</th>
                        <th class="px-3 py-2">Termin</th>
                        <th class="px-3 py-2">Prüfer</th>
                        <th class="px-3 py-2">Beisitzer</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-200 dark:divide-gray-700">
                    @foreach($externeKolloquien as $pruefung)
                        @php
                            $fachId = $pruefung->externalExamSubject?->subject_id;
                            $termin = $pruefung->assignment;
                            $tag = $termin?->timeSlot?->date ?? $termin?->free_date;
                            $beginn = substr((string) ($termin?->timeSlot?->exam_start_time ?? $termin?->free_time_start), 0, 5);
                            $rollen = [
                                ['Prüfer', 'examiner_id', $pruefung->examiner_id, route('student-exams.assign-examiner', $pruefung)],
                                ['Beisitzer', 'assessor_id', $pruefung->assessor_id, route('student-exams.assign-assessor', $pruefung)],
                            ];
                        @endphp
                        <tr>
                            <td class="px-3 py-2 font-medium">{{ $pruefung->getStudentName() }}</td>
                            <td class="px-3 py-2">{{ $pruefung->getSubjectLabel() }}</td>
                            <td class="px-3 py-2 whitespace-nowrap">{{ $tag ? $tag->format('d.m.Y') . ', ' . $beginn . ' Uhr' : 'noch offen' }}</td>
                            @foreach($rollen as [$rolle, $feld, $gewaehlt, $ziel])
                            <td class="px-3 py-2">
                                <select data-externe-pruefung="{{ $ziel }}"
                                        data-feld="{{ $feld }}"
                                        data-gespeichert="{{ $gewaehlt }}"
                                        aria-label="{{ $rolle }} für {{ $pruefung->getStudentName() }}, {{ $pruefung->getSubjectLabel() }}"
                                        class="block w-full rounded-md border-gray-300 dark:border-gray-600 dark:bg-gray-700 text-sm"
                                        @disabled(! auth()->user()->isPlanner())>
                                    <option value="">-- Nicht zugeordnet --</option>
                                    @foreach($teachers->filter(fn ($t) => $t['id'] === $gewaehlt || in_array($fachId, $t['subject_ids'])) as $t)
                                        <option value="{{ $t['id'] }}" @selected($t['id'] === $gewaehlt)>{{ $t['shortcode'] }} - {{ $t['name'] }}{{ in_array($fachId, $t['subject_ids']) ? '' : ' (ohne Fakultas für dieses Fach)' }}</option>
                                    @endforeach
                                </select>
                                @if($loop->first && $teachers->every(fn ($t) => ! in_array($fachId, $t['subject_ids'])))
                                    <p class="mt-1 text-xs text-amber-700">Keine Lehrkraft vertritt dieses Fach.
                                        <a href="{{ route('teachers.index') }}" class="underline">Fakultas ergänzen</a></p>
                                @endif
                            </td>
                            @endforeach
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </div>
</div>

@push('scripts')
<script @cspNonce>
    // Wer in einer Prüfung schon die andere Rolle hat, ist dort nicht wählbar.
    const externeRollenAbgleichen = (zeile) => {
        const [pruefer, beisitzer] = zeile.querySelectorAll('[data-externe-pruefung]');
        for (const [feld, anderes] of [[pruefer, beisitzer], [beisitzer, pruefer]]) {
            [...feld.options].forEach((o) => { o.disabled = o.value !== '' && o.value === anderes.value; });
        }
    };
    document.querySelectorAll('#externe-beisitzer tbody tr').forEach(externeRollenAbgleichen);
    document.querySelectorAll('[data-externe-pruefung]').forEach((feld) => {
        feld.addEventListener('change', async () => {
            const meldung = document.getElementById('externe-beisitzer-meldung');
            meldung.hidden = true;
            feld.disabled = true;
            let fehler = 'Die Auswahl konnte nicht gespeichert werden. Bitte versuchen Sie es noch einmal.';
            try {
                const antwort = await fetch(feld.dataset.externePruefung, {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'Accept': 'application/json',
                        'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
                    },
                    body: JSON.stringify({ [feld.dataset.feld]: feld.value || null }),
                });
                const daten = await antwort.json();
                if (antwort.ok && daten.success) {
                    fehler = null;
                } else if (daten.success === false && daten.message) {
                    fehler = daten.message;
                }
            } catch (e) {
                console.error(e);
            }
            if (fehler === null) {
                feld.dataset.gespeichert = feld.value;
                feld.style.backgroundColor = '#d1fae5';
                setTimeout(() => { feld.style.backgroundColor = ''; }, 1000);
            } else {
                feld.value = feld.dataset.gespeichert;
                meldung.textContent = fehler;
                meldung.hidden = false;
            }
            feld.disabled = false;
            externeRollenAbgleichen(feld.closest('tr'));
            for (const [anzeige, spalte] of [['externe-ohne-pruefer', 'examiner_id'], ['externe-ohne-beisitzer', 'assessor_id']]) {
                document.getElementById(anzeige).textContent =
                    [...document.querySelectorAll(`[data-externe-pruefung][data-feld=${spalte}]`)].filter((f) => f.value === '').length;
            }
        });
    });
</script>
@endpush
