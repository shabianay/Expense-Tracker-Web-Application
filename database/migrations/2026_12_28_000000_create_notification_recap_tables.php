<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Rekap Notifikasi Uang: HP yang terhubung dan notifikasi uang yang sudah dibaca. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('notification_devices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->onDelete('cascade');
            $table->uuid('install_id');
            $table->string('name', 100);
            // Hanya hash SHA-256 yang disimpan; token aslinya cuma ada di HP.
            $table->char('token_hash', 64)->unique();
            $table->dateTime('last_used_at')->nullable();
            $table->timestamps();
            $table->unique(['user_id', 'install_id']);
        });

        Schema::create('money_notifications', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->onDelete('cascade');
            // Transaksi yang dihapus tidak menghapus riwayat notifikasinya.
            $table->foreignId('transaction_id')->nullable()->constrained()->nullOnDelete();
            // ID dari HP: notifikasi yang terkirim dua kali tidak dicatat dua kali.
            $table->char('external_id', 64);
            $table->string('app_package', 100);
            $table->string('title')->default('');
            $table->string('body', 500)->default('');
            $table->enum('type', ['income', 'expense'])->nullable();
            $table->decimal('amount', 15, 2);
            $table->string('note')->nullable();
            // recorded = jadi transaksi, review = menunggu keputusan pengguna, dismissed = diabaikan
            $table->enum('status', ['recorded', 'review', 'dismissed']);
            $table->string('reason')->nullable();
            $table->dateTime('posted_at');
            $table->timestamps();
            $table->unique(['user_id', 'external_id']);
            $table->index(['user_id', 'posted_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('money_notifications');
        Schema::dropIfExists('notification_devices');
    }
};
