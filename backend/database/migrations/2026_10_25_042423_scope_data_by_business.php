<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Every location, operator and customer now belongs to a business. Data that
 * existed before multi-tenancy is moved into one default business.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('locations', function (Blueprint $table) {
            $table->foreignId('business_id')->nullable()->after('id')->constrained();
        });
        Schema::table('customers', function (Blueprint $table) {
            $table->foreignId('business_id')->nullable()->after('id')->constrained();
        });
        Schema::table('users', function (Blueprint $table) {
            $table->foreignId('business_id')->nullable()->after('id')->constrained();
            $table->string('role')->default('operator')->after('email');
        });

        $hasData = DB::table('locations')->exists()
            || DB::table('customers')->exists()
            || DB::table('users')->exists();

        if ($hasData) {
            $businessId = DB::table('businesses')->insertGetId([
                'name' => 'Mi Papelería',
                'subdomain' => 'demo',
                'primary_color' => '#C8157A',
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            foreach (['locations', 'customers', 'users'] as $table) {
                DB::table($table)->update(['business_id' => $businessId]);
            }
        }

        Schema::table('locations', function (Blueprint $table) {
            $table->foreignId('business_id')->nullable(false)->change();
        });
        Schema::table('customers', function (Blueprint $table) {
            $table->foreignId('business_id')->nullable(false)->change();
            // Each business keeps its own customers: the same phone may exist in two businesses.
            $table->dropUnique(['phone']);
            $table->unique(['business_id', 'phone']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            $table->dropUnique(['business_id', 'phone']);
            $table->unique(['phone']);
            $table->dropConstrainedForeignId('business_id');
        });
        Schema::table('users', function (Blueprint $table) {
            $table->dropConstrainedForeignId('business_id');
            $table->dropColumn('role');
        });
        Schema::table('locations', function (Blueprint $table) {
            $table->dropConstrainedForeignId('business_id');
        });
    }
};
