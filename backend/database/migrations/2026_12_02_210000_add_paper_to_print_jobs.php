<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Oficio files are no longer reduced on arrival: the counter chooses the
     * paper of each job, when the printer's agent can switch it.
     */
    public function up(): void
    {
        foreach (['order_files', 'print_jobs'] as $name) {
            Schema::table($name, fn (Blueprint $table) => $table->renameColumn('resized_from', 'page_size'));
        }
        Schema::table('print_jobs', fn (Blueprint $table) => $table->string('paper', 10)->default('letter')->after('duplex'));
        Schema::table('printers', fn (Blueprint $table) => $table->json('papers')->nullable()->after('supports_duplex'));
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('printers', fn (Blueprint $table) => $table->dropColumn('papers'));
        Schema::table('print_jobs', fn (Blueprint $table) => $table->dropColumn('paper'));
        foreach (['order_files', 'print_jobs'] as $name) {
            Schema::table($name, fn (Blueprint $table) => $table->renameColumn('page_size', 'resized_from'));
        }
    }
};
