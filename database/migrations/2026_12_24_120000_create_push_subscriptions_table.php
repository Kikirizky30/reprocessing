<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Perangkat (browser) warehouse yang mengaktifkan notifikasi permintaan bahan. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('push_subscriptions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->text('endpoint'); // alamat perangkat di layanan push browser
            $table->char('endpoint_hash', 64)->unique(); // sha256 endpoint: satu baris per perangkat
            $table->string('p256dh', 100);
            $table->string('auth', 30);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('push_subscriptions');
    }
};
