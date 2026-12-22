<?php

namespace App\Console\Commands;

use App\Models\CmsLayanan;
use App\Models\Lead;
use Illuminate\Console\Command;

/**
 * Isi tier (Junior/Medium/Senior - Bulanan) leads yg masuk baris "Tier belum ditentukan"
 * berdasarkan Honor Mitra (gaji per bulan). Tier yg sudah dipilih CC tidak disentuh.
 *
 *   php artisan leads:isi-tier              DRY RUN
 *   php artisan leads:isi-tier --jalankan   eksekusi
 */
class IsiTierDariGaji extends Command
{
    protected $signature = 'leads:isi-tier {--jalankan}';
    protected $description = 'Isi tier leads yg kosong dari gaji mitra (default dry-run)';

    // batas bawah gaji per bulan; samakan dgn GAJI_TIER di customer-care/page.tsx (web internal)
    public const GAJI_TIER = [
        'Perawat Medis' => ['Senior' => 6000000, 'Medium' => 5000000, 'Junior' => 4000000],
        'Perawat Jiwa'  => ['Senior' => 6000000, 'Medium' => 5000000, 'Junior' => 4000000],
        'Caregiver'     => ['Senior' => 4000000, 'Medium' => 3500000, 'Junior' => 3000000],
    ];

    public static function level(string $layanan, $gaji): ?string
    {
        foreach (self::GAJI_TIER[$layanan] ?? [] as $level => $min) {
            if ((float) $gaji >= $min) return $level;
        }
        return null;
    }

    public function handle()
    {
        $jalankan = (bool) $this->option('jalankan');
        $this->info($jalankan ? '*** MODE EKSEKUSI ***' : '*** DRY RUN (tambah --jalankan untuk eksekusi) ***');

        $rekap = []; $sisa = [];
        foreach (CmsLayanan::whereIn('nama', array_keys(self::GAJI_TIER))->get() as $l) {
            $dikenal = []; $bulanan = [];
            foreach (json_decode($l->tier_data ?: '[]', true) ?: [] as $t) {
                $nama = !empty($t['frekuensi']) ? "{$t['nama']} - {$t['frekuensi']}" : $t['nama'];
                $dikenal[] = $nama;
                // nama tier di CMS bisa berembel-embel, mis. "Senior / Intensive Care"
                if (($t['frekuensi'] ?? '') === 'Bulanan') $bulanan[strtok($t['nama'], ' /')] = $nama;
            }
            $leads = Lead::where('cms_layanan_id', $l->id)
                ->where(fn ($q) => $q->whereNull('tier_nama')->orWhereNotIn('tier_nama', $dikenal))->get();
            foreach ($leads as $lead) {
                $tier = $bulanan[self::level($l->nama, $lead->honor_mitra) ?? ''] ?? null;
                if (!$tier) {
                    $sisa[] = [$l->nama, $lead->nomor, $lead->nama_pasien ?: $lead->nama_leads, $lead->honor_mitra ? number_format((float) $lead->honor_mitra, 0, ',', '.') : 'kosong'];
                    continue;
                }
                $rekap["{$l->nama} · {$tier}"] = ($rekap["{$l->nama} · {$tier}"] ?? 0) + 1;
                if ($jalankan) $lead->update(['tier_nama' => $tier]);
            }
        }

        $this->table(['Layanan · Tier', 'Jumlah leads'], collect($rekap)->map(fn ($n, $k) => [$k, $n])->values()->all());
        if ($sisa) {
            $this->warn(count($sisa) . ' leads tidak diisi (gaji kosong atau di bawah batas Junior):');
            $this->table(['Layanan', 'No. Order', 'Pasien', 'Gaji'], $sisa);
        }
        $this->info($jalankan ? 'Selesai.' : 'Jalankan ulang dengan --jalankan untuk eksekusi.');
        return 0;
    }
}
