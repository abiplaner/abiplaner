<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Kennung der automatischen Verteilung, aus der eine Aufsicht stammt. Damit
 * lässt sich eine Verteilung als Ganzes zurücknehmen, ohne von Hand
 * eingetragene Aufsichten anzurühren. Leer = von Hand eingeteilt.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('supervisions', function (Blueprint $table) {
            $table->string('verteilung_id', 36)->nullable();
            $table->index('verteilung_id');
        });
    }

    public function down(): void
    {
        Schema::table('supervisions', function (Blueprint $table) {
            $table->dropIndex(['verteilung_id']);
            $table->dropColumn('verteilung_id');
        });
    }
};
