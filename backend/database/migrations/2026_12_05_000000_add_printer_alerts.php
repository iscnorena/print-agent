<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * What the agent says about its printer, the problem the watcher sees and the
     * one it already warned about; who gets the warnings and when.
     */
    public function up(): void
    {
        Schema::table('printers', function (Blueprint $table) {
            $table->string('printer_state', 20)->nullable()->after('last_seen_at');
            $table->string('printer_detail', 120)->nullable()->after('printer_state');
            $table->string('problem', 20)->nullable()->after('printer_detail');
            $table->timestamp('problem_since')->nullable()->after('problem');
            $table->string('notified_problem', 20)->nullable()->after('problem_since');
        });

        Schema::table('businesses', function (Blueprint $table) {
            $table->json('telegram_chat_ids')->nullable();
            $table->string('telegram_link_code', 40)->nullable()->unique();
            $table->string('alert_hours', 11)->default('09:00-18:00');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('printers', fn (Blueprint $table) => $table->dropColumn(['printer_state', 'printer_detail', 'problem', 'problem_since', 'notified_problem']));
        Schema::table('businesses', function (Blueprint $table) {
            $table->dropUnique(['telegram_link_code']);
            $table->dropColumn(['telegram_chat_ids', 'telegram_link_code', 'alert_hours']);
        });
    }
};
