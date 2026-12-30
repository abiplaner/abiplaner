<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Die Einrichtung verlangt seit Version 1.0.5 neben der Q13 auch die Q12 (oder
 * den Klick auf „Q12 überspringen“). Schulen, die mit Lehrkräften, Q13 und
 * Stundenplan schon fertig eingerichtet waren, fielen damit in die Einrichtung
 * zurück. Für sie gilt die Q12 als übersprungen.
 */
return new class extends Migration
{
    private const VERMERK = 'einrichtung.ohne_q12.';

    public function up(): void
    {
        if (! DB::table('timetable_entries')->exists() || ! DB::table('teachers')->where('shortcode', '!=', 'EXTERN')->exists()) {
            return;
        }

        $mitQ12 = DB::table('students')->where('grade', '12')->distinct()->pluck('exam_period_id');
        $zeitraeume = DB::table('students')->where('grade', '13')->whereNotIn('exam_period_id', $mitQ12)
            ->distinct()->pluck('exam_period_id');

        foreach ($zeitraeume as $id) {
            DB::table('school_settings')->updateOrInsert(
                ['key' => self::VERMERK . $id],
                ['value' => '1', 'created_at' => now(), 'updated_at' => now()]
            );
        }
    }

    public function down(): void
    {
        DB::table('school_settings')->where('key', 'like', self::VERMERK . '%')->delete();
    }
};
