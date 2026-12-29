<?php

namespace App\Console\Commands;

use App\Models\{Lead, Mitra, Payroll};
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Cek slip gaji yang sudah DIBAYAR terhadap bug hitungan sebelum 29 Des 2026. READ-ONLY.
 *   1. Hari kerja: gaji pokok slip vs tarif x hari kerja yang benar.
 *   2. Kasbon & kredit: total dipotong di slip vs yang tercatat di utang mitra.
 *
 *   php artisan payroll:cek-dibayar
 */
class CekSlipDibayar extends Command
{
    protected $signature = 'payroll:cek-dibayar';
    protected $description = 'Laporan slip dibayar yang kelebihan/kekurangan (read-only)';

    public function handle(): int
    {
        $demo  = Mitra::withTrashed()->whereHas('user', fn ($q) => $q->where('email', Mitra::EMAIL_DEMO))->pluck('id');
        $slip  = Payroll::where('status', 'paid')->whereNotIn('mitra_id', $demo)->orderBy('periode_mulai')->orderBy('id')->get();
        $nama  = Mitra::withTrashed()->pluck('nama_lengkap', 'id');
        $leads = Lead::withTrashed()->whereIn('id', $slip->pluck('lead_id')->filter())->get()->keyBy('id');
        $rp    = fn ($n) => ($n < 0 ? '-' : '') . 'Rp ' . number_format(abs($n), 0, ',', '.');

        $hari = []; $lebih = 0; $kurang = 0; $dilewati = 0;
        foreach ($slip as $p) {
            $lead = $leads[$p->lead_id] ?? null;
            if (!$lead?->deal_at) { $dilewati++; continue; }
            $benar   = Payroll::hariKerja($lead, $p->periode_mulai, $p->periode_selesai);
            $selisih = round($p->gaji_pokok - $p->tarif_per_hari * $benar);
            if (abs($selisih) < 100) continue; // selisih pembulatan tarif

            // Rumus lama: jam ikut dihitung. Kalau cocok, selisihnya memang dari bug;
            // kalau tidak, slip diedit Finance atau tanggal Deal/Stop berubah setelah dibayar.
            $akhir = $p->periode_mulai->day === 16 ? $p->periode_selesai->copy()->endOfMonth() : $p->periode_selesai->copy()->startOfDay();
            $lama  = max(0, max(Carbon::parse($lead->deal_at), $p->periode_mulai)
                ->diffInDays($lead->stop_at ? min(Carbon::parse($lead->stop_at), $akhir) : $akhir) + 1);
            $bug   = abs($p->gaji_pokok - $p->tarif_per_hari * $lama) < 100;
            if ($bug) $selisih > 0 ? $lebih += $selisih : $kurang -= $selisih;
            $hari[] = [$p->payroll_number, $nama[$p->mitra_id] ?? "#{$p->mitra_id}", $p->periode_mulai->format('d/m/y') . '-' . $p->periode_selesai->format('d/m/y'),
                $p->jumlah_hari_kerja, $benar, $rp($selisih), $bug ? 'bug hitungan hari' : 'cek manual (diedit / tgl Deal berubah)'];
        }

        $kasbon = DB::table('mitra_kasbon')->whereIn('status', ['approved', 'paid'])->whereNotIn('mitra_id', $demo)->get()->groupBy('mitra_id');
        $kredit = DB::table('mitra_kredit_pelatihan')->whereNotIn('mitra_id', $demo)->get()->groupBy('mitra_id');
        $utang  = [];
        foreach ($slip->pluck('mitra_id')->merge($kasbon->keys())->merge($kredit->keys())->unique() as $id) {
            $milik = $slip->where('mitra_id', $id);
            foreach ([
                'Kasbon' => ['potongan_kasbon', $kasbon->get($id, collect())->sum(fn ($k) => $k->status === 'paid' ? $k->jumlah : $k->terpotong)],
                'Kredit' => ['potongan_kredit', $kredit->get($id, collect())->sum(fn ($k) => min($k->total_terbayar, $k->total_biaya))],
            ] as $jenis => [$kolom, $tercatat]) {
                $dipotong = $milik->sum($kolom);
                $beda = round($dipotong - $tercatat);
                if ($beda == 0) continue;
                $utang[] = [$nama[$id] ?? "#$id", $jenis, $rp($dipotong), $rp($tercatat), $rp($beda),
                    $beda > 0 ? 'mitra dipotong lebih dari yang tercatat' : 'tercatat lunas/terbayar tanpa dipotong di slip'];
            }
        }

        $this->info("Slip dibayar yang dicek: {$slip->count()}" . ($dilewati ? " ({$dilewati} tanpa data Deal, hari kerjanya dilewati)" : ''));
        foreach ($slip->groupBy('periode_label') as $label => $g) $this->line('  bagian ' . ($label ?: '-') . ": {$g->count()} slip");

        $this->newLine(); $this->info('1. HARI KERJA (selisih plus = mitra kelebihan dibayar)');
        $hari ? $this->table(['Slip', 'Mitra', 'Periode', 'Hari di slip', 'Hari benar', 'Selisih', 'Penyebab'], $hari) : $this->line('  Semua cocok.');
        if ($hari) $this->line("  Dari bug: kelebihan {$rp($lebih)}, kekurangan {$rp($kurang)}");

        $this->newLine(); $this->info('2. KASBON & KREDIT');
        $utang ? $this->table(['Mitra', 'Jenis', 'Dipotong di slip', 'Tercatat', 'Beda', 'Arti'], $utang) : $this->line('  Semua cocok.');

        $this->newLine(); $this->comment('Hanya membaca, tidak ada data yang diubah.');
        return self::SUCCESS;
    }
}
