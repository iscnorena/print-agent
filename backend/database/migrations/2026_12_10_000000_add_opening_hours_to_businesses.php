<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The shop's hours per day (they used to be one range for printer alerts),
 * and "Cerrar hoy" from the counter.
 */
return new class extends Migration
{
    private const DAYS = ['mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun'];

    public function up(): void
    {
        Schema::table('businesses', function (Blueprint $table): void {
            $table->json('opening_hours')->nullable()->after('alert_hours');
            $table->timestamp('closed_until')->nullable()->after('opening_hours');
        });

        foreach (DB::table('businesses')->get(['id', 'alert_hours']) as $business) {
            $range = array_pad(explode('-', (string) $business->alert_hours), 2, '');
            $hours = preg_match('/^\d{2}:\d{2}$/', $range[0]) === 1 && preg_match('/^\d{2}:\d{2}$/', $range[1]) === 1 ? $range : ['09:00', '18:00'];
            DB::table('businesses')->where('id', $business->id)->update(['opening_hours' => json_encode(array_fill_keys(self::DAYS, $hours))]);
        }

        Schema::table('businesses', function (Blueprint $table): void {
            $table->dropColumn('alert_hours');
        });
    }

    public function down(): void
    {
        Schema::table('businesses', function (Blueprint $table): void {
            $table->string('alert_hours', 11)->default('09:00-18:00');
        });
        Schema::table('businesses', function (Blueprint $table): void {
            $table->dropColumn(['opening_hours', 'closed_until']);
        });
    }
};
