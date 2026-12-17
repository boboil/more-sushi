<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Надбавка касирам: виторг салатів і напоїв за день (null — правило на цей день не діє або ще не синхронізовано). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('salary_days', function (Blueprint $table) {
            $table->decimal('salads_cash', 12, 2)->nullable()->after('cash');
            $table->decimal('drinks_cash', 12, 2)->nullable()->after('salads_cash');
        });
    }

    public function down(): void
    {
        Schema::table('salary_days', function (Blueprint $table) {
            $table->dropColumn(['salads_cash', 'drinks_cash']);
        });
    }
};
