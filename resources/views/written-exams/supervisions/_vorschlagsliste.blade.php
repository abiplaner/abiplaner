{{-- Optionen eines Zeitslots, einmal je Seite. $vorschlaege: Gruppen aus SupervisionDistributionService --}}
<template id="vorschlagsliste-{{ $slotId }}">
    @foreach([
        'q13_lesson' => 'Q13-Unterricht entfällt',
        'free_already_there' => 'Frei und schon im Haus',
        'free' => 'Freistunde',
        'has_lesson' => 'Hat anderen Unterricht',
        'trainee' => 'Studienreferendare',
        'no_title' => 'Ohne Amtsbezeichnung',
    ] as $gruppe => $titel)
        @if(count($vorschlaege->get($gruppe, [])) > 0)
            <optgroup label="{{ $titel }}">
                @foreach($vorschlaege->get($gruppe, []) as $lehrkraft)
                    <option value="{{ $lehrkraft->shortcode }}">{{ $lehrkraft->shortcode }} ({{ $lehrkraft->lastname }})</option>
                @endforeach
            </optgroup>
        @endif
    @endforeach
</template>
