<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Quality Issue: claim & QIR customer dengan origin problem Reprocessing (dari Excel QA atau input manual). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('quality_issues', function (Blueprint $table) {
            $table->id();
            $table->string('import_key', 64)->unique(); // penanda baris supaya import ulang tidak menggandakan data
            $table->date('claim_date')->index();
            $table->date('ncr_date')->nullable();
            $table->string('claim_no', 30)->nullable()->index();
            $table->string('ncr_no', 60)->nullable();
            $table->string('status', 10)->index();
            $table->string('customer_name', 150)->index();
            $table->string('industry', 30)->nullable();
            $table->string('pic_qa', 60)->nullable();
            $table->string('spec', 60)->nullable();
            $table->string('od', 30)->nullable(); // teks: pipa kotak ditulis "20/40"
            $table->decimal('thickness', 8, 2)->nullable();
            $table->decimal('length', 10, 2)->nullable();
            $table->string('batch_no', 60)->nullable();
            $table->string('machine', 40)->nullable();
            $table->unsignedInteger('total_delivery')->nullable();
            $table->decimal('delivery_kg', 12, 3)->nullable();
            $table->unsignedInteger('qty_claim')->default(0);
            $table->decimal('claim_kg', 12, 3)->nullable();
            $table->unsignedInteger('qty_sorted')->nullable();
            $table->unsignedInteger('qty_reject')->nullable();
            $table->unsignedInteger('qty_ng')->nullable();
            $table->decimal('ng_kg', 12, 3)->nullable();
            $table->string('level', 20)->nullable();
            $table->string('defect', 120); // nama defect baku (untuk grafik)
            $table->string('defect_detail', 190)->nullable(); // tulisan asli di Excel / keterangan
            $table->string('defect_category', 30)->nullable();
            $table->string('category', 30)->nullable();
            $table->text('finding')->nullable();
            $table->text('disposition')->nullable();
            // dari label Customer Card di kemasan
            $table->string('material_code', 40)->nullable();
            $table->string('order_no', 30)->nullable()->index();
            $table->date('production_date')->nullable();
            $table->string('operator_name', 120)->nullable();
            $table->string('heat_no', 40)->nullable();
            $table->string('mechanical_test', 120)->nullable();
            $table->unsignedInteger('label_qty')->nullable();
            $table->string('label_no', 40)->nullable(); // nomor di bawah QR
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('quality_issues');
    }
};
