<?php

namespace App\Services;

use App\Models\Subject;
use App\Models\Teacher;

/**
 * Welche Fächer kann eine Lehrkraft prüfen? Die eine Stelle für diese Regel:
 * Kurse, externe Bewerber und Zusatzprüfungen fragen hier.
 */
class LehrbefaehigungService
{
    /**
     * Fachkürzel => Fakultas-Kürzel, die dafür genügen. Wirtschaft und Recht
     * mit Wirtschaftswissenschaften, Sport mit Sm oder Sw, spätbeginnendes
     * Französisch mit F.
     */
    private const GLEICHWERTIG = [
        'WR'  => ['WR', 'Ww'],
        'Smw' => ['Smw', 'Sm', 'Sw'],
        'Fs'  => ['Fs', 'F'],
    ];

    /** @var array<string, list<int>>|null Fakultas-Kürzel => zusätzliche Fach-IDs */
    private ?array $zusaetzlich = null;

    public function darfPruefen(Teacher $lehrkraft, int $fachId): bool
    {
        return in_array($fachId, $this->fachIds($lehrkraft), true);
    }

    /** @return list<int> */
    public function fachIds(Teacher $lehrkraft): array
    {
        if ($this->zusaetzlich === null) {
            $this->zusaetzlich = [];
            $ids = Subject::query()->whereIn('code', array_keys(self::GLEICHWERTIG))->pluck('id', 'code');
            foreach (self::GLEICHWERTIG as $fach => $kuerzel) {
                foreach (isset($ids[$fach]) ? $kuerzel : [] as $k) {
                    $this->zusaetzlich[$k][] = (int) $ids[$fach];
                }
            }
        }

        $fachIds = [];
        foreach ($lehrkraft->subjects as $fach) {
            $fachIds = [...$fachIds, (int) $fach->id, ...($this->zusaetzlich[$fach->code] ?? [])];
        }

        return array_values(array_unique($fachIds));
    }
}
