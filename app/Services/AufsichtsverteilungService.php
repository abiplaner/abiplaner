<?php

namespace App\Services;

use App\Models\Supervision;
use App\Models\Teacher;
use App\Models\TeacherUnavailability;
use App\Models\TimetableEntry;
use App\Models\WrittenExamAssignment;
use App\Models\WrittenExamCentralSupervisionType;
use App\Models\WrittenExamSupervisionTimeSlot;
use App\Models\WrittenExamYearDate;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Automatische Verteilung der schriftlichen Aufsichten (neu 30.12.2026).
 *
 * Die Vorgängerin zählte Kurse statt Räume, kannte keine Zeitslots und schrieb
 * einen Aufsichtstyp, den die Datenbank ablehnt — sie hat nie eine Aufsicht
 * gespeichert.
 *
 * Diese hier füllt ausschließlich offene Plätze, in drei Schritten: Vorschlag
 * rechnen (schreibt nichts), übernehmen (prüft jeden Eintrag noch einmal gegen
 * den aktuellen Stand), als Ganzes zurücknehmen. Alle Einträge einer Übernahme
 * tragen dieselbe `verteilung_id`; wer von Hand ersetzt wird, verliert sie und
 * bleibt beim Zurücknehmen stehen.
 *
 * Regeln, in dieser Reihenfolge:
 * 1. Ausgeschlossen ist, wer abwesend ist, im selben Zeitraum schon Aufsicht
 *    oder Kolloquium hat, die Tageshöchstzahl erreicht hat oder anderen
 *    Unterricht hat (Letzteres auf Wunsch als letzter Ausweg erlaubt).
 * 2. Referendare und Lehrkräfte ohne Amtsbezeichnung kommen erst zum Zug, wenn
 *    sonst niemand frei ist.
 * 3. Darunter entscheidet die bisherige Aufsichtszeit im Prüfungsjahr,
 *    gewichtet mit der Unterrichtsverpflichtung. Wer an dem Tag gar keinen
 *    Unterricht hat, bekommt einen Aufschlag, damit ein freier Tag möglichst
 *    frei bleibt.
 *
 * @phpstan-import-type Platz from AufsichtsplanService
 * @phpstan-type Eintrag array{schluessel: string, lehrkraft_id: int, kuerzel: string, name: string, lage: string}
 * @phpstan-type Luecke array{schluessel: string, platz: string, zeit: string, fehlen: int, gruende: string}
 */
class AufsichtsverteilungService
{
    private const REFERENDARE = ['StRef', 'Studienreferendar', 'Studienreferendarin'];

    /** Aufschläge in Minuten auf die bisherige Aufsichtszeit. */
    private const AUFSCHLAG = [
        'im_haus' => 0,
        'anwesend' => 0,
        'frueher_spaeter' => 30,
        'unbekannt' => 45,
        'freier_tag' => 120,
        'unterricht' => 0,
    ];

    public function __construct(private AufsichtsplanService $plan)
    {
    }

    /**
     * @param  array{typen: list<string>, trotz_unterricht: bool}  $optionen
     * @return array{eintraege: list<Eintrag>, luecken: list<Luecke>, belastung: list<array{name: string, neu: int, minuten: int}>, offen: int}
     */
    public function vorschlag(CarbonInterface $tag, array $optionen): array
    {
        $plaetze = $this->plan->plaetze($tag)->filter(fn (array $p) => in_array($p['typ'], $optionen['typen'], true));
        $lehrkraefte = $this->lehrkraefte();
        $lage = $this->tageslage($tag, $lehrkraefte);

        // Jeder fehlende Platz einzeln, reihum: erst eine Aufsicht für jeden
        // Raum, dann die zweite, dann Gang, Zusatzpositionen und Reserve. Wird
        // es eng, bleibt so eher die Reserve leer als ein Raum.
        $rang = [
            AufsichtsplanService::RAUM => 0,
            AufsichtsplanService::GANG => 100,
            AufsichtsplanService::ZUSATZ => 200,
            AufsichtsplanService::RESERVE => 300,
        ];
        $offen = [];
        foreach ($plaetze as $platz) {
            for ($nr = $platz['ist']; $nr < $platz['soll']; $nr++) {
                $offen[] = ['platz' => $platz, 'rang' => $rang[$platz['typ']] + $nr];
            }
        }

        // Knappe Zeiten zuerst, sonst verbraucht ein bequemer Slot die wenigen
        // Lehrkräfte, die im engen noch könnten.
        $frei = [];
        foreach ($offen as $eintrag) {
            $zeit = $eintrag['platz']['von'] . '-' . $eintrag['platz']['bis'];
            $frei[$zeit] ??= $lehrkraefte->filter(
                fn ($l) => $this->hindernis($l, $eintrag['platz'], $lage, $optionen['trotz_unterricht']) === null
            )->count();
        }
        $bedarf = array_count_values(array_map(fn ($o) => $o['platz']['von'] . '-' . $o['platz']['bis'], $offen));

        usort($offen, function ($a, $b) use ($frei, $bedarf) {
            $za = $a['platz']['von'] . '-' . $a['platz']['bis'];
            $zb = $b['platz']['von'] . '-' . $b['platz']['bis'];

            return [$frei[$za] - $bedarf[$za], $a['platz']['von'], $a['rang'], $a['platz']['schluessel']]
                <=> [$frei[$zb] - $bedarf[$zb], $b['platz']['von'], $b['rang'], $b['platz']['schluessel']];
        });

        $eintraege = [];
        $luecken = [];
        $neu = [];

        foreach ($offen as $eintrag) {
            $platz = $eintrag['platz'];
            $gruende = [];
            $kandidaten = [];

            foreach ($lehrkraefte as $lehrkraft) {
                $hindernis = $this->hindernis($lehrkraft, $platz, $lage, $optionen['trotz_unterricht']);
                if ($hindernis !== null) {
                    $gruende[$hindernis] = ($gruende[$hindernis] ?? 0) + 1;
                    continue;
                }
                $kandidaten[] = $lehrkraft;
            }

            if ($kandidaten === []) {
                $schluessel = $platz['schluessel'];
                $luecken[$schluessel] ??= [
                    'schluessel' => $schluessel,
                    'platz' => $platz['name'],
                    'zeit' => AufsichtsplanService::uhrzeit($platz['von']) . '–' . AufsichtsplanService::uhrzeit($platz['bis']),
                    'fehlen' => 0,
                    'gruende' => $this->begruendung($gruende),
                ];
                $luecken[$schluessel]['fehlen']++;
                continue;
            }

            usort($kandidaten, fn ($a, $b) => $this->reihung($a, $platz, $lage) <=> $this->reihung($b, $platz, $lage));
            $gewaehlt = $kandidaten[0];
            $id = (int) $gewaehlt->id;

            $eintraege[] = [
                'schluessel' => $platz['schluessel'],
                'lehrkraft_id' => $id,
                'kuerzel' => (string) $gewaehlt->shortcode,
                'name' => (string) $gewaehlt->lastname,
                'lage' => $this->unterrichtslage($id, $platz['von'], $platz['bis'], $lage),
            ];

            $lage['belegt'][$id][] = ['von' => $platz['von'], 'bis' => $platz['bis'], 'aufsicht_id' => null];
            $lage['heute'][$id] = ($lage['heute'][$id] ?? 0) + 1;
            $lage['minuten'][$id] = ($lage['minuten'][$id] ?? 0) + $platz['bis'] - $platz['von'];
            $neu[$id] = ($neu[$id] ?? 0) + 1;
        }

        $belastung = [];
        foreach ($neu as $id => $anzahl) {
            /** @var Teacher $lehrkraft */
            $lehrkraft = $lehrkraefte->firstWhere('id', $id);
            $belastung[] = [
                'name' => $lehrkraft->shortcode . ' (' . $lehrkraft->lastname . ')',
                'neu' => $anzahl,
                'minuten' => $lage['minuten'][$id],
            ];
        }
        usort($belastung, fn ($a, $b) => [$b['minuten'], $a['name']] <=> [$a['minuten'], $b['name']]);

        return [
            'eintraege' => $eintraege,
            'luecken' => array_values($luecken),
            'belastung' => $belastung,
            'offen' => count($offen),
        ];
    }

    /**
     * Speichert einen Vorschlag. Inzwischen besetzte Plätze und inzwischen
     * gebundene Lehrkräfte werden übergangen — vorhandene Aufsichten bleiben
     * immer, wie sie sind.
     *
     * @param  list<Eintrag>  $eintraege
     * @return array{gespeichert: int, uebergangen: int}
     */
    public function uebernehmen(CarbonInterface $tag, array $eintraege, bool $trotzUnterricht): array
    {
        return DB::transaction(function () use ($tag, $eintraege, $trotzUnterricht) {
            $plaetze = $this->plan->plaetze($tag)->keyBy('schluessel')->all();
            $lehrkraefte = $this->lehrkraefte();
            $lage = $this->tageslage($tag, $lehrkraefte);
            $verteilung = (string) Str::uuid();
            $gespeichert = 0;

            foreach ($eintraege as $eintrag) {
                $platz = $plaetze[$eintrag['schluessel']] ?? null;
                $lehrkraft = $lehrkraefte->firstWhere('id', $eintrag['lehrkraft_id']);

                if ($platz === null || $lehrkraft === null || $platz['ist'] >= $platz['soll']
                    || $this->hindernis($lehrkraft, $platz, $lage, $trotzUnterricht) !== null) {
                    continue;
                }

                Supervision::create([
                    'teacher_id' => $lehrkraft->id,
                    'room_id' => $platz['raum_id'],
                    'supervision_type' => $platz['typ'],
                    'written_exam_assignment_id' => $platz['zuordnung_id'],
                    'written_exam_year_date_id' => $platz['termin_id'],
                    'written_exam_supervision_time_slot_id' => $platz['slot']?->id,
                    'central_supervision_type_id' => $platz['position_id'],
                    'verteilung_id' => $verteilung,
                ]);

                $id = (int) $lehrkraft->id;
                $plaetze[$eintrag['schluessel']]['ist']++;
                $lage['belegt'][$id][] = ['von' => $platz['von'], 'bis' => $platz['bis'], 'aufsicht_id' => null];
                $lage['heute'][$id] = ($lage['heute'][$id] ?? 0) + 1;
                $gespeichert++;
            }

            return ['gespeichert' => $gespeichert, 'uebergangen' => count($eintraege) - $gespeichert];
        });
    }

    /**
     * Die jüngste noch vorhandene Verteilung des Tages.
     *
     * @return array{id: string, anzahl: int, zeitpunkt: string}|null
     */
    public function letzte(CarbonInterface $tag): ?array
    {
        $dateIds = $this->plan->termine($tag)->pluck('id');
        $juengste = Supervision::whereIn('written_exam_year_date_id', $dateIds)
            ->whereNotNull('verteilung_id')
            ->orderByDesc('id')
            ->first();

        if ($juengste === null) {
            return null;
        }

        return [
            'id' => (string) $juengste->verteilung_id,
            'anzahl' => Supervision::where('verteilung_id', $juengste->verteilung_id)->count(),
            'zeitpunkt' => $juengste->created_at->format('d.m.Y, H:i'),
        ];
    }

    public function zuruecknehmen(CarbonInterface $tag, string $verteilung): int
    {
        return Supervision::whereIn('written_exam_year_date_id', $this->plan->termine($tag)->pluck('id'))
            ->where('verteilung_id', $verteilung)
            ->delete();
    }

    /**
     * Nimmt alle Aufsichten des Tages heraus, auch die von Hand eingeteilten.
     *
     * @return list<array<string, mixed>> die gelöschten Zeilen, für alleZurueckholen()
     */
    public function alleEntfernen(CarbonInterface $tag): array
    {
        return DB::transaction(function () use ($tag) {
            $aufsichten = Supervision::whereIn('written_exam_year_date_id', $this->plan->termine($tag)->pluck('id'))
                ->orderBy('id')
                ->get();
            Supervision::whereKey($aufsichten->modelKeys())->delete();

            return array_values($aufsichten->map(fn (Supervision $a) => collect($a->getAttributes())->except('id')->all())->all());
        });
    }

    /**
     * Setzt die Zeilen aus alleEntfernen() wieder ein. Übergangen wird, was es
     * nicht mehr gibt (Lehrkraft, Raumzuordnung, Zeitslot, Position) oder wer
     * inzwischen anders gebunden ist.
     *
     * @param  list<array<string, mixed>>  $zeilen
     * @return array{gespeichert: int, uebergangen: int}
     */
    public function alleZurueckholen(CarbonInterface $tag, array $zeilen): array
    {
        return DB::transaction(function () use ($tag, $zeilen) {
            $termine = $this->plan->termine($tag)->pluck('id')->all();
            $gibtEs = fn (string $modell, string $spalte): array => $modell::whereKey(array_filter(array_column($zeilen, $spalte)))->pluck('id')->all();
            $vorhanden = [
                'teacher_id' => $gibtEs(Teacher::class, 'teacher_id'),
                'written_exam_assignment_id' => $gibtEs(WrittenExamAssignment::class, 'written_exam_assignment_id'),
                'central_supervision_type_id' => $gibtEs(WrittenExamCentralSupervisionType::class, 'central_supervision_type_id'),
            ];
            $slots = WrittenExamSupervisionTimeSlot::all()->keyBy('id');
            $belegt = $this->plan->belegung($tag);
            $gespeichert = 0;

            foreach ($zeilen as $zeile) {
                $slotId = $zeile['written_exam_supervision_time_slot_id'];
                $slot = $slotId !== null ? $slots->get($slotId) : null;
                $fehlt = collect($vorhanden)->contains(fn ($ids, $spalte) => $zeile[$spalte] !== null && !in_array($zeile[$spalte], $ids));

                if ($fehlt || ($slotId !== null && $slot === null) || !in_array($zeile['written_exam_year_date_id'], $termine)
                    || AufsichtsplanService::ueberschneidet(
                        $belegt[(int) $zeile['teacher_id']] ?? [],
                        $slot ? AufsichtsplanService::minuten($slot->start_time) : 0,
                        $slot ? AufsichtsplanService::minuten($slot->end_time) : 24 * 60
                    )) {
                    continue;
                }

                (new Supervision())->forceFill($zeile)->save();
                $gespeichert++;
            }

            return ['gespeichert' => $gespeichert, 'uebergangen' => count($zeilen) - $gespeichert];
        });
    }

    /** @return Collection<int, Teacher> */
    private function lehrkraefte(): Collection
    {
        // „EXTERN“ ist der Platzhalter für fremde Prüfer, keine Person.
        return Teacher::active()
            ->where('can_supervise', true)
            ->where('is_available_for_supervision', true)
            ->where('shortcode', '!=', 'EXTERN')
            ->orderBy('shortcode')
            ->get();
    }

    /**
     * Alles, was für den Tag über die Lehrkräfte bekannt ist.
     *
     * @param  Collection<int, Teacher>  $lehrkraefte
     * @return array{
     *     belegt: array<int, list<array{von: int, bis: int, aufsicht_id: int|null}>>,
     *     abwesend: array<int, list<array{von: int, bis: int}>>,
     *     stunden: array<int, list<array{von: int, bis: int, frei: bool}>>,
     *     mit_plan: array<int, true>,
     *     heute: array<int, int>, minuten: array<int, int>, gewicht: array<int, float>
     * }
     */
    private function tageslage(CarbonInterface $tag, Collection $lehrkraefte): array
    {
        $belegt = $this->plan->belegung($tag);

        $abwesend = [];
        foreach (TeacherUnavailability::whereDate('date', $tag->format('Y-m-d'))->get() as $eintrag) {
            $ganztags = $eintrag->all_day || !$eintrag->time_from || !$eintrag->time_to;
            $abwesend[(int) $eintrag->teacher_id][] = [
                'von' => $ganztags ? 0 : AufsichtsplanService::minuten($eintrag->time_from),
                'bis' => $ganztags ? 24 * 60 : AufsichtsplanService::minuten($eintrag->time_to),
            ];
        }

        [$stunden, $mitPlan] = $this->stunden($tag);

        // Aufsichten dieses Tages und Aufsichtszeit im Prüfungsjahr
        $jahr = $this->plan->termine($tag)->first()->exam_year ?? $tag->year;
        $jahresTermine = WrittenExamYearDate::where('exam_year', $jahr)->get(['id', 'exam_date'])->keyBy('id');
        $heute = [];
        $minuten = [];
        $aufsichten = Supervision::with('writtenExamSupervisionTimeSlot')
            ->whereIn('written_exam_year_date_id', $jahresTermine->keys())->get();
        foreach ($aufsichten as $aufsicht) {
            $id = (int) $aufsicht->teacher_id;
            $slot = $aufsicht->writtenExamSupervisionTimeSlot;
            $minuten[$id] = ($minuten[$id] ?? 0) + ($slot
                ? AufsichtsplanService::minuten($slot->end_time) - AufsichtsplanService::minuten($slot->start_time)
                : 45);
            if ($jahresTermine[$aufsicht->written_exam_year_date_id]->exam_date->isSameDay($tag)) {
                $heute[$id] = ($heute[$id] ?? 0) + 1;
            }
        }

        // Teilzeit: anteilig weniger Aufsicht. Ohne Stundenangabe zählt die
        // Lehrkraft wie Vollzeit; unter einem Viertel wird nicht weiter gesenkt.
        $voll = max(1.0, (float) $lehrkraefte->max('hours'));
        $gewicht = [];
        foreach ($lehrkraefte as $lehrkraft) {
            $deputat = (float) $lehrkraft->hours;
            $gewicht[(int) $lehrkraft->id] = $deputat > 0 ? max(0.25, $deputat / $voll) : 1.0;
        }

        return [
            'belegt' => $belegt,
            'abwesend' => $abwesend,
            'stunden' => $stunden,
            'mit_plan' => $mitPlan,
            'heute' => $heute,
            'minuten' => $minuten,
            'gewicht' => $gewicht,
        ];
    }

    /**
     * Unterricht des Wochentags je Lehrkraft, dazu alle, die überhaupt im
     * Stundenplan stehen — „kein Eintrag heute“ heißt nur bei ihnen „freier Tag“.
     *
     * @return array{0: array<int, list<array{von: int, bis: int, frei: bool}>>, 1: array<int, true>}
     */
    private function stunden(CarbonInterface $tag): array
    {
        $schuljahr = TimetableEntry::schuljahrMitPlan($tag);
        $raster = \App\Models\SchoolPeriod::where('is_break', false)
            ->whereNotNull('period_number')->whereNotNull('start_time')->whereNotNull('end_time')
            ->get()->keyBy('period_number');

        $stunden = [];
        $eintraege = TimetableEntry::where('school_year', $schuljahr)
            ->where('day_of_week', $tag->dayOfWeekIso)
            ->whereNotNull('teacher_id')->get();
        foreach ($eintraege as $eintrag) {
            $periode = $raster->get($eintrag->period);
            if ($periode === null) {
                continue;
            }
            $stunden[(int) $eintrag->teacher_id][] = [
                'von' => AufsichtsplanService::minuten($periode->start_time),
                'bis' => AufsichtsplanService::minuten($periode->end_time),
                'frei' => $eintrag->istQ13() || $eintrag->istBereitschaft(),
            ];
        }

        $mitPlan = array_fill_keys(
            TimetableEntry::where('school_year', $schuljahr)->whereNotNull('teacher_id')
                ->distinct()->pluck('teacher_id')->map(fn ($id) => (int) $id)->all(),
            true
        );

        return [$stunden, $mitPlan];
    }

    /**
     * Warum kann diese Lehrkraft den Platz nicht übernehmen? null = sie kann.
     *
     * @param  Platz  $platz
     * @param  array<string, mixed>  $lage
     */
    private function hindernis(Teacher $lehrkraft, array $platz, array $lage, bool $trotzUnterricht): ?string
    {
        $id = (int) $lehrkraft->id;

        foreach ($lage['abwesend'][$id] ?? [] as $zeit) {
            if (max($platz['von'], $zeit['von']) < min($platz['bis'], $zeit['bis'])) {
                return 'abwesend';
            }
        }

        if (AufsichtsplanService::ueberschneidet($lage['belegt'][$id] ?? [], $platz['von'], $platz['bis'])) {
            return 'schon eingeteilt';
        }

        if (!$trotzUnterricht && $this->unterrichtslage($id, $platz['von'], $platz['bis'], $lage) === 'unterricht') {
            return 'im Unterricht';
        }

        $hoechstens = (int) $lehrkraft->max_supervisions_per_day;
        if ($hoechstens > 0 && ($lage['heute'][$id] ?? 0) >= $hoechstens) {
            return 'mit erreichter Tageshöchstzahl';
        }

        return null;
    }

    /**
     * Was macht die Lehrkraft laut Stundenplan in dieser Zeit?
     *
     * @param  array<string, mixed>  $lage
     */
    private function unterrichtslage(int $id, int $von, int $bis, array $lage): string
    {
        if (!isset($lage['mit_plan'][$id])) {
            return 'unbekannt';
        }

        // Die Q13 hat an Prüfungstagen keinen Unterricht. Ihre Lehrkräfte sind
        // im Haus und frei, ebenso wer Bereitschaft hat.
        $stunden = $lage['stunden'][$id] ?? [];
        $imHaus = false;
        $nahe = false;

        foreach ($stunden as $stunde) {
            if (max($von, $stunde['von']) < min($bis, $stunde['bis'])) {
                if (!$stunde['frei']) {
                    return 'unterricht';
                }
                $imHaus = true;
            } elseif (!$stunde['frei'] && ($von - $stunde['bis'] <= 60 && $stunde['von'] - $bis <= 60)) {
                $nahe = true;
            }
        }

        return match (true) {
            $imHaus => 'im_haus',
            $nahe => 'anwesend',
            $stunden !== [] => 'frueher_spaeter',
            default => 'freier_tag',
        };
    }

    /**
     * @param  Platz  $platz
     * @param  array<string, mixed>  $lage
     * @return array{0: int, 1: float, 2: string}
     */
    private function reihung(Teacher $lehrkraft, array $platz, array $lage): array
    {
        $id = (int) $lehrkraft->id;
        $wo = $this->unterrichtslage($id, $platz['von'], $platz['bis'], $lage);
        $rang = match (true) {
            $wo === 'unterricht' => 2,
            empty($lehrkraft->title), in_array($lehrkraft->title, self::REFERENDARE, true) => 1,
            default => 0,
        };

        return [
            $rang,
            ($lage['minuten'][$id] ?? 0) / $lage['gewicht'][$id] + self::AUFSCHLAG[$wo],
            (string) $lehrkraft->shortcode,
        ];
    }

    /** @param  array<string, int>  $gruende */
    private function begruendung(array $gruende): string
    {
        if ($gruende === []) {
            return 'Es ist keine Lehrkraft für Aufsichten eingetragen.';
        }

        arsort($gruende);
        $teile = [];
        foreach ($gruende as $grund => $anzahl) {
            $teile[] = $anzahl . ' ' . $grund;
        }

        return 'Von ' . array_sum($gruende) . ' Lehrkräften ist niemand frei: ' . implode(', ', $teile) . '.';
    }
}
