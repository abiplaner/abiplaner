{{--
    Auswahlfeld, das eine Lehrkraft einteilt ($aufsicht = null) oder eine
    vorhandene Aufsicht ersetzt.
    Parameter:
      $termin       – WrittenExamYearDate
      $slot         – WrittenExamSupervisionTimeSlot|null
      $felder       – array<string, mixed>, z. B. ['supervision_type' => 'corridor']
      $anker        – Zeile, zu der die Seite zurückspringt
      $beschriftung – Text des Feldes für Vorleseprogramme
      $aufsicht     – Supervision|null

    Die Optionen stehen je Zeitslot einmal als <template> auf der Seite
    (_vorschlagsliste) und kommen erst beim Berühren ins Feld. Vorher trug jede
    Zelle die ganze Lehrerliste mehrfach mit sich.
--}}
@unlessarchive
<form method="POST"
      action="{{ $aufsicht ? route('written-exams.supervisions.replace-teacher', [$termin, $aufsicht]) : route('written-exams.supervisions.assign-teacher', $termin) }}"
      class="mt-1">
    @csrf
    @if($aufsicht) @method('PATCH') @endif
    <input type="hidden" name="anker" value="{{ $anker }}">
    @unless($aufsicht)
        @foreach($felder as $feldname => $feldwert)
            <input type="hidden" name="{{ $feldname }}" value="{{ $feldwert }}">
        @endforeach
        @if($slot)
            <input type="hidden" name="written_exam_supervision_time_slot_id" value="{{ $slot->id }}">
        @endif
    @endunless
    <select name="kuerzel" required data-submit-on-change data-vorschlagsliste="{{ $slot?->id ?? 'ohne' }}"
            aria-label="{{ $beschriftung }}"
            class="w-full max-w-[10rem] text-xs border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-gray-100 rounded py-1 pl-2 pr-7 focus:ring-indigo-500 focus:border-indigo-500">
        <option value="" disabled selected>{{ $aufsicht ? 'Ersetzen durch …' : 'Einteilen …' }}</option>
    </select>
</form>
@endarchive
