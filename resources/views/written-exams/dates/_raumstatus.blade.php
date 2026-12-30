{{--
    Raumstatus eines Prüfungstags: grün, wenn alle Kurse versorgt sind, sonst
    gelb mit Sprung in die Kurs-Raum-Zuordnung.
    Parameter: $offen (Collection aus SchriftlicheRaumStatusService), $tag (Y-m-d)
--}}
@if($offen->isEmpty())
    <span class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full text-xs font-semibold bg-green-100 text-green-800 dark:bg-green-900/30 dark:text-green-300">
        <svg class="w-3 h-3" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="3" d="M5 13l4 4L19 7"/></svg>
        alle Räume zugeordnet
    </span>
@else
    @php
        $statusText = \App\Services\SchriftlicheRaumStatusService::text($offen->count());
        $statusTip  = $offen->map(fn ($o) => $o['kurs']->course_code . ' – ' . \App\Services\SchriftlicheRaumStatusService::hinweis($o))->join(', ');
        $statusCss  = 'inline-flex items-center gap-1 px-2 py-0.5 rounded-full text-xs font-semibold bg-amber-100 text-amber-800 dark:bg-amber-900/40 dark:text-amber-300';
    @endphp
    @if(auth()->user()?->can('create', \App\Models\WrittenExamAssignment::class) && !app(\App\Services\CurrentExamPeriodService::class)->isArchiveView())
        <a href="{{ route('written-exams.dates.day-assign', $tag) }}#ohne-raum" title="{{ $statusTip }}"
           class="{{ $statusCss }} hover:bg-amber-200 dark:hover:bg-amber-900/60 transition-colors">
            {{ $statusText }}
            <svg class="w-3 h-3" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M9 5l7 7-7 7"/></svg>
        </a>
    @else
        <span title="{{ $statusTip }}" class="{{ $statusCss }}">{{ $statusText }}</span>
    @endif
@endif
