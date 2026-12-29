<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        // Kasbon bisa terpotong sebagian (gaji tidak cukup), sisanya lanjut ke slip berikutnya
        if (!Schema::hasColumn('mitra_kasbon', 'terpotong')) {
            Schema::table('mitra_kasbon', fn (Blueprint $t) => $t->decimal('terpotong', 15, 2)->default(0));
        }
        // Potongan kredit sekarang berasal dari payroll, bukan orders lama
        Schema::table('mitra_kredit_potongan', fn (Blueprint $t) => $t->unsignedBigInteger('order_id')->nullable()->change());
    }

    public function down(): void
    {
        // order_id dibiarkan nullable: riwayat dari payroll memang tidak punya order
        Schema::table('mitra_kasbon', fn (Blueprint $t) => $t->dropColumn('terpotong'));
    }
};
