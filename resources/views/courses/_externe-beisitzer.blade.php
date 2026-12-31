{{-- Beisitzer für die Kolloquien externer Bewerber: Sie haben keinen Kurs und stehen deshalb nicht in der Kursliste.
     $externeKolloquien: StudentExam[], $teachers wie in der Kursliste --}}
<div id="externe-beisitzer" class="mt-6 bg-white dark:bg-gray-800 overflow-hidden shadow-sm sm:rounded-lg">
    <div class="p-6 text-gray-900 dark:text-gray-100">
        <h3 class="text-lg font-semibold">Beisitzer für externe Bewerber</h3>
        <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">
            Externe Bewerber gehören zu keinem Kurs. Teilen Sie den Beisitzer deshalb hier für jede mündliche Prüfung ein.
            Ohne Beisitzer: <span id="externe-ohne-beisitzer" class="font-semibold">{{ $externeKolloquien->whereNull('assessor_id')->count() }}</span>
        </p>
        <p id="externe-beisitzer-meldung" role="alert" class="mt-3 rounded-md bg-red-50 px-3 py-2 text-sm text-red-800" hidden></p>
        <div class="mt-4 overflow-x-auto">
            <table class="min-w-full divide-y divide-gray-200 dark:divide-gray-700 text-sm">
                <thead>
                    <tr class="text-left text-xs font-medium uppercase text-gray-500 dark:text-gray-400">
                        <th class="px-3 py-2">Bewerber</th>
                        <th class="px-3 py-2">Fach</th>
                        <th class="px-3 py-2">Prüfer</th>
                        <th class="px-3 py-2">Termin</th>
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
                            $auswahl = $teachers->filter(fn ($t) => $t['id'] === $pruefung->assessor_id
                                || (in_array($fachId, $t['subject_ids']) && $t['id'] !== $pruefung->examiner_id));
                        @endphp
                        <tr>
                            <td class="px-3 py-2 font-medium">{{ $pruefung->getStudentName() }}</td>
                            <td class="px-3 py-2">{{ $pruefung->getSubjectLabel() }}</td>
                            <td class="px-3 py-2">{{ $pruefung->examiner?->shortcode ?? '–' }}</td>
                            <td class="px-3 py-2 whitespace-nowrap">{{ $tag ? $tag->format('d.m.Y') . ', ' . $beginn . ' Uhr' : 'noch offen' }}</td>
                            <td class="px-3 py-2">
                                <select data-externe-pruefung="{{ route('student-exams.assign-assessor', $pruefung) }}"
                                        data-gespeichert="{{ $pruefung->assessor_id }}"
                                        aria-label="Beisitzer für {{ $pruefung->getStudentName() }}, {{ $pruefung->getSubjectLabel() }}"
                                        class="block w-full rounded-md border-gray-300 dark:border-gray-600 dark:bg-gray-700 text-sm"
                                        @disabled(! auth()->user()->isPlanner())>
                                    <option value="">-- Nicht zugeordnet --</option>
                                    @foreach($auswahl as $t)
                                        <option value="{{ $t['id'] }}" @selected($t['id'] === $pruefung->assessor_id)>{{ $t['shortcode'] }} - {{ $t['name'] }}</option>
                                    @endforeach
                                </select>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </div>
</div>

@push('scripts')
<script @cspNonce>
    document.querySelectorAll('[data-externe-pruefung]').forEach((feld) => {
        feld.addEventListener('change', async () => {
            const meldung = document.getElementById('externe-beisitzer-meldung');
            meldung.hidden = true;
            feld.disabled = true;
            let fehler = 'Der Beisitzer konnte nicht gespeichert werden. Bitte versuchen Sie es noch einmal.';
            try {
                const antwort = await fetch(feld.dataset.externePruefung, {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'Accept': 'application/json',
                        'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
                    },
                    body: JSON.stringify({ assessor_id: feld.value || null }),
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
            document.getElementById('externe-ohne-beisitzer').textContent =
                [...document.querySelectorAll('[data-externe-pruefung]')].filter((f) => f.value === '').length;
        });
    });
</script>
@endpush
