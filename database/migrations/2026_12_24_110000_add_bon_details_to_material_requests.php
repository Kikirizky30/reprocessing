<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Permintaan bahan mengikuti kertas Bon Permintaan Pipa: shift, kegunaan, ukuran, dan baris per No. Batch. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('material_requests', function (Blueprint $table) {
            $table->unsignedTinyInteger('shift')->nullable()->after('order_no');
            $table->string('purpose', 10)->default('cutting')->after('shift'); // cutting | packing | other
            $table->string('diameter_mm', 20)->nullable()->after('dimension');
            $table->decimal('thickness_mm', 6, 2)->nullable()->after('diameter_mm');
            $table->decimal('cut_length_mm', 8, 2)->nullable()->after('thickness_mm');
        });
        Schema::create('material_request_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('material_request_id')->constrained('material_requests')->cascadeOnDelete();
            $table->string('batch_no', 40);
            $table->unsignedInteger('length_mm'); // panjang pipa panjang
            $table->unsignedInteger('qty'); // Bon
            $table->unsignedInteger('used_qty')->nullable(); // Pakai, diisi Karu saat Selesai; Sisa = Bon - Pakai
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('material_request_items');
        Schema::table('material_requests', function (Blueprint $table) {
            $table->dropColumn(['shift', 'purpose', 'diameter_mm', 'thickness_mm', 'cut_length_mm']);
        });
    }
};
