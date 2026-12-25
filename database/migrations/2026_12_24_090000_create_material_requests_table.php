<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Permintaan bahan baku (pipa panjang) dari mesin ke warehouse. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('material_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('machine_id')->constrained('machines');
            // baris schedule bisa terhapus saat schedule diimport ulang, jadi data PRO disalin ke sini
            $table->foreignId('production_schedule_id')->nullable()->constrained('production_schedules')->nullOnDelete();
            $table->string('order_no', 20);
            $table->string('customer_name', 150)->nullable();
            $table->string('material_code', 60)->nullable();
            $table->string('spec', 60)->nullable();
            $table->string('dimension', 80)->nullable();
            $table->unsignedInteger('qty'); // batang pipa panjang
            $table->string('note', 255)->nullable();
            $table->string('status', 10)->default('open')->index(); // open | done | cancelled
            $table->foreignId('requested_by')->constrained('users');
            $table->foreignId('closed_by')->nullable()->constrained('users');
            $table->timestamp('closed_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('material_requests');
    }
};
