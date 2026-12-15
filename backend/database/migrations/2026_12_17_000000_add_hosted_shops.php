<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Shops served by another shop's bot (its WhatsApp number), with their plan
     * and address, and where each customer picks up.
     */
    public function up(): void
    {
        Schema::table('businesses', function (Blueprint $table) {
            $table->string('plan', 20)->default('package')->after('name');
            $table->unsignedBigInteger('host_business_id')->nullable()->index()->after('plan');
            $table->string('address', 160)->nullable()->after('subdomain');
        });
        Schema::table('customers', function (Blueprint $table) {
            $table->unsignedBigInteger('pickup_business_id')->nullable()->after('profile_name');
            $table->timestamp('pickup_chosen_at')->nullable()->after('pickup_business_id');
        });
    }

    public function down(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            $table->dropColumn(['pickup_business_id', 'pickup_chosen_at']);
        });
        Schema::table('businesses', function (Blueprint $table) {
            $table->dropIndex(['host_business_id']);
            $table->dropColumn(['plan', 'host_business_id', 'address']);
        });
    }
};
