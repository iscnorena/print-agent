<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Cashier accounts log in with a 4-digit PIN, kept hashed as their password.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            // Still has the first PIN: she must choose her own before anything else.
            $table->boolean('must_change_pin')->default(false)->after('password');
            // Wrong PINs in a row; too many lock the account until the counter resets it.
            $table->unsignedSmallInteger('pin_failures')->default(0)->after('must_change_pin');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['must_change_pin', 'pin_failures']);
        });
    }
};
