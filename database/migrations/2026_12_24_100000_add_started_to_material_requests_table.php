<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Warehouse menekan Mulai: siapa dan kapan bahan mulai disiapkan. Status tetap open sampai Karu menekan Selesai. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('material_requests', function (Blueprint $table) {
            $table->foreignId('started_by')->nullable()->after('requested_by')->constrained('users');
            $table->timestamp('started_at')->nullable()->after('started_by');
        });
    }

    public function down(): void
    {
        Schema::table('material_requests', function (Blueprint $table) {
            $table->dropConstrainedForeignId('started_by');
            $table->dropColumn('started_at');
        });
    }
};
