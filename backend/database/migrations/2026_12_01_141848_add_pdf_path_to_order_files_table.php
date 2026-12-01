<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Word, Excel, PowerPoint and Publisher files keep the original in "path"
     * and the PDF that prints in "pdf_path".
     */
    public function up(): void
    {
        Schema::table('order_files', function (Blueprint $table) {
            $table->string('pdf_path')->nullable()->after('path');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('order_files', function (Blueprint $table) {
            $table->dropColumn('pdf_path');
        });
    }
};
