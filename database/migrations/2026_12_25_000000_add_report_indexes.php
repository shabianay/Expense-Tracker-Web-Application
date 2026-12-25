<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Index gabungan untuk query yang selalu memfilter pengguna + rentang tanggal
 * (dashboard, grafik bulanan/tahunan, export) dan daftar kategori per jenis.
 * Index tunggal yang lama tetap ada (dipakai foreign key).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('transactions', function (Blueprint $table) {
            $table->index(['user_id', 'transaction_date'], 'transactions_user_date_index');
        });

        Schema::table('categories', function (Blueprint $table) {
            $table->index(['user_id', 'type', 'sort_order'], 'categories_user_type_order_index');
        });
    }

    public function down(): void
    {
        Schema::table('transactions', function (Blueprint $table) {
            $table->dropIndex('transactions_user_date_index');
        });

        // MySQL/MariaDB menghapus sendiri index otomatis foreign key categories.user_id setelah
        // index gabungan (user_id, ...) dibuat. Buat lagi dulu, kalau tidak index gabungan
        // tidak bisa dihapus ("needed in a foreign key constraint").
        if (! Schema::hasIndex('categories', ['user_id'])) {
            Schema::table('categories', function (Blueprint $table) {
                $table->index('user_id', 'categories_user_id_foreign');
            });
        }

        Schema::table('categories', function (Blueprint $table) {
            $table->dropIndex('categories_user_type_order_index');
        });
    }
};
