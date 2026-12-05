<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The agent version each printer's computer runs, so the counter can say when to update.
     */
    public function up(): void
    {
        Schema::table('printers', fn (Blueprint $table) => $table->string('agent_version', 20)->nullable()->after('papers'));
    }

    public function down(): void
    {
        Schema::table('printers', fn (Blueprint $table) => $table->dropColumn('agent_version'));
    }
};
