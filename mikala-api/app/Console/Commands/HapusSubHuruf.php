<?php

namespace App\Console\Commands;

use App\Http\Controllers\Internal\TrainingController;
use App\Models\TrainingMateri;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Sisa daftar materi lama berkode huruf (XIV-A, XVI-F, XXVI-B ...) di semua kategori.
 * Daftar Dasar baru (training:ganti-materi-dasar) sudah memuat sub materinya, jadi yg berkode
 * huruf ini dobel -> dinonaktifkan (hilang dari daftar, riwayat ceklis tetap tersimpan).
 *
 *   php artisan training:hapus-sub-huruf              DRY RUN
 *   php artisan training:hapus-sub-huruf --jalankan   eksekusi + hitung ulang status mitra
 */
class HapusSubHuruf extends Command
{
    protected $signature = 'training:hapus-sub-huruf {--jalankan}';
    protected $description = 'Nonaktifkan materi lama berkode huruf (XIV-A dst) (default dry-run)';

    public static function kodeHuruf(?string $kode): bool
    {
        // "~" = sisa materi lama yg kodenya sudah dilepas training:ganti-materi-dasar tapi masih aktif
        return str_contains((string) $kode, '~') || (bool) preg_match('/^[IVXLC]+\s*-\s*[A-Z]\d*\.?$/i', trim((string) $kode));
    }

    public function handle()
    {
        $jalankan = (bool) $this->option('jalankan');
        $this->info($jalankan ? '*** MODE EKSEKUSI ***' : '*** DRY RUN (tambah --jalankan untuk eksekusi) ***');

        $aktif = TrainingMateri::whereRaw('is_active = true')->orderBy('kategori')->orderBy('id')->get()->keyBy('id');
        $hapus = $aktif->filter(fn ($m) => self::kodeHuruf($m->kode));
        $jml = fn ($id) => DB::table('training_checklist')->where('materi_id', $id)->count();

        $this->line('Jumlah materi aktif per kategori: ' . $aktif->countBy('kategori')->map(fn ($n, $k) => "{$k} {$n}")->implode(', '));
        $this->table(['ID', 'Kategori', 'Kode', 'Induk', 'Nama', 'Ceklis'], $hapus->map(fn ($m) => [
            $m->id, $m->kategori, $m->kode, $m->parent_kode ?: '-', mb_strimwidth($m->nama, 0, 50, '…'), $jml($m->id),
        ])->values()->all());

        if ($hapus->isEmpty()) { $this->info('Tidak ada materi berkode huruf.'); return 0; }
        $this->warn($hapus->count() . ' materi berkode huruf akan dinonaktifkan.');
        if (!$jalankan) { $this->newLine(); $this->info('Jalankan ulang dengan --jalankan untuk eksekusi.'); return 0; }

        TrainingMateri::whereIn('id', $hapus->keys())->update(['is_active' => DB::raw('false')]);

        $tc = app(TrainingController::class);
        $ids = DB::table('mitra')->whereIn('training_status', ['pending', 'in_progress'])
            ->whereExists(fn ($q) => $q->select(DB::raw(1))->from('training_checklist')->whereColumn('training_checklist.mitra_id', 'mitra.id'))
            ->pluck('id');
        foreach ($ids as $id) $tc->hitungUlangStatus($id);

        $this->info("Selesai: {$hapus->count()} materi dinonaktifkan. Status {$ids->count()} mitra yg masih training dihitung ulang.");
        return 0;
    }
}
