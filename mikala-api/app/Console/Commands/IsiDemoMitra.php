<?php

namespace App\Console\Commands;

use App\Models\CmsLayanan;
use App\Models\Lead;
use App\Models\Mitra;
use App\Models\MitraKreditPelatihan;
use App\Models\Notifikasi;
use App\Models\Payroll;
use App\Models\TrainingChecklist;
use App\Models\TrainingMateri;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Isi akun demo Mitra (Mitra::EMAIL_DEMO) dgn data karangan utk peninjau Google Play.
 *
 *   php artisan demo:isi-mitra              DRY RUN
 *   php artisan demo:isi-mitra --jalankan   eksekusi (aman diulang: tanggalnya ikut disegarkan)
 *
 * Deal & payroll demo (nomor DEMO-*) langsung soft-deleted, lihat Mitra::isDemo().
 */
class IsiDemoMitra extends Command
{
    protected $signature = 'demo:isi-mitra {--jalankan}';
    protected $description = 'Isi akun demo Mitra dgn data karangan (default dry-run)';

    const TANDA = 'Data demo Google Play';
    const GAJI = 3900000;
    const CICILAN = 250000;

    public function handle()
    {
        $user = User::where('email', Mitra::EMAIL_DEMO)->first();
        $mitra = $user?->mitra;
        if (!$mitra || $user->role !== 'mitra') {
            $this->error('Akun mitra ' . Mitra::EMAIL_DEMO . ' tidak ditemukan' . ($user ? " (role: {$user->role})" : ''));
            return 1;
        }
        $this->info("Akun: #{$mitra->id} {$mitra->nama_lengkap} | tipe " . ($mitra->tipe_pekerjaan ?: '-')
            . " | rekrutmen {$mitra->status_rekrutmen} | status {$mitra->status} | dibuat {$mitra->created_at}");

        // jangan sampai mitra asli tertimpa
        $asli = Lead::withTrashed()->where('mitra_id', $mitra->id)->where(fn ($q) => $q->whereNull('nomor')->orWhere('nomor', 'not like', 'DEMO-%'))->count()
            + Payroll::withTrashed()->where('mitra_id', $mitra->id)->where('payroll_number', 'not like', 'DEMO-%')->count();
        if ($asli) {
            $this->error("Akun ini punya {$asli} Deal/payroll yg bukan data demo -- dibatalkan.");
            return 1;
        }

        // 4 periode gaji terakhir yg sudah selesai (tgl 1-15 / 16-akhir bulan), terbaru dulu
        $periode = [];
        $akhir = now()->day > 15 ? now()->startOfMonth()->day(15) : now()->startOfMonth()->subDay()->startOfDay();
        while (count($periode) < 4) {
            $awal = $akhir->copy()->day($akhir->day > 15 ? 16 : 1);
            $periode[] = [$awal, $akhir];
            $akhir = $awal->copy()->subDay();
        }
        $mulai = $periode[3][0];

        $this->line('Akan diisi: 2 tugas (1 berjalan sejak ' . $mulai->format('d/m/Y') . ', 1 selesai), 4 payroll, kredit pelatihan, checklist training, 3 notifikasi.');
        $this->line('Status rekrutmen jadi "verified" (syarat login), status mitra jadi "inactive" (tidak ditawarkan ke klien).');
        if (!$this->option('jalankan')) {
            $this->info('DRY RUN -- jalankan ulang dgn --jalankan untuk eksekusi.');
            return 0;
        }

        DB::transaction(function () use ($user, $mitra, $periode, $mulai) {
            $isi = ['tipe_pekerjaan' => 'Perawat Lansia / Caregiver', 'jabatan' => 'Caregiver', 'gaji_bulanan' => self::GAJI,
                'price_rate' => 130000, 'payment_type' => 'kredit', 'pendidikan_terakhir' => 'SMK Keperawatan',
                'pengalaman' => '2 tahun merawat lansia di rumah', 'vaksin' => 'Covid-19 dosis 3', 'agama' => 'Islam'];
            $mitra->update(array_filter($isi, fn ($v, $k) => !$mitra->$k || $mitra->$k === '0.00', ARRAY_FILTER_USE_BOTH)
                + ['status_rekrutmen' => 'verified', 'status' => 'inactive', 'verified_at' => $mitra->verified_at ?: now()]);

            Payroll::withTrashed()->where('mitra_id', $mitra->id)->where('payroll_number', 'like', 'DEMO-%')->forceDelete();
            Lead::withTrashed()->where('mitra_id', $mitra->id)->where('nomor', 'like', 'DEMO-%')->forceDelete();

            // kontak PJ = nomor akun demo sendiri, supaya tombol WhatsApp/Telepon tidak nyasar ke orang lain
            $umum = ['mitra_id' => $mitra->id, 'sumber' => self::TANDA, 'kontak' => $user->phone, 'honor_mitra' => self::GAJI,
                'cms_layanan_id' => CmsLayanan::whereRaw('LOWER(nama) LIKE ?', ['%lansia%'])->value('id')];
            $aktif = Lead::create($umum + [
                'nomor' => "DEMO-{$mitra->id}-1", 'status' => Lead::STATUS_DEAL, 'deal_at' => $mulai,
                'nama_leads' => 'Rina Contoh', 'hubungan_dengan_pasien' => 'Anak', 'nama_pasien' => 'Ibu Siti Contoh',
                'jenis_kelamin_klien' => 'P', 'tanggal_lahir_klien' => '1952-03-14', 'alamat_klien' => 'Jl. Contoh No. 10, Jakarta Selatan',
                'diagnosis_awal' => 'Pemulihan pasca stroke ringan', 'mobilisasi' => 'Kursi roda', 'alat_medis' => 'Tensimeter',
                'jasa_disetujui' => 'Pendampingan lansia menginap', 'catatan' => 'Latihan jalan ringan setiap pagi.',
            ]);
            $selesai = Lead::create($umum + [
                'nomor' => "DEMO-{$mitra->id}-2", 'status' => Lead::STATUS_STOP, 'deal_at' => $mulai->copy()->subDays(130), 'stop_at' => $mulai->copy()->subDays(10),
                'nama_leads' => 'Dewi Contoh', 'hubungan_dengan_pasien' => 'Anak', 'nama_pasien' => 'Bapak Hasan Contoh',
                'jenis_kelamin_klien' => 'L', 'tanggal_lahir_klien' => '1948-08-02', 'alamat_klien' => 'Jl. Contoh No. 25, Depok',
                'diagnosis_awal' => 'Hipertensi', 'mobilisasi' => 'Mandiri dengan tongkat', 'jasa_disetujui' => 'Pendampingan lansia menginap',
            ]);

            foreach ($periode as $i => [$awal, $akhir]) {
                $hari = (int) $awal->diffInDays($akhir) + 1;
                $tarif = round(self::GAJI / $awal->daysInMonth);
                Payroll::create([
                    'payroll_number' => "DEMO-{$mitra->id}-" . ($i + 1), 'mitra_id' => $mitra->id, 'lead_id' => $aktif->id,
                    'periode_mulai' => $awal->toDateString(), 'periode_selesai' => $akhir->toDateString(), 'periode_label' => $awal->day === 1 ? '15' : '30',
                    'jumlah_hari_kerja' => $hari, 'tarif_per_hari' => $tarif, 'gaji_pokok' => $tarif * $hari,
                    'potongan_kredit' => self::CICILAN, 'total' => $tarif * $hari - self::CICILAN,
                    'status' => 'paid', 'metode_pembayaran' => 'transfer', 'catatan' => self::TANDA,
                    'approved_at' => $akhir->copy()->addDay(), 'paid_at' => $akhir->copy()->addDay(),
                ])->delete();
            }
            $aktif->delete();
            $selesai->delete();

            $kredit = MitraKreditPelatihan::firstOrNew(['mitra_id' => $mitra->id]);
            if (!$kredit->exists || $kredit->keterangan === self::TANDA) {
                $bayar = self::CICILAN * count($periode);
                $kredit->fill(['total_biaya' => 2500000, 'total_terbayar' => $bayar, 'sisa_tagihan' => 2500000 - $bayar,
                    'cicilan_per_job' => self::CICILAN, 'status' => 'active', 'keterangan' => self::TANDA])->save();
            }

            if (!TrainingChecklist::where('mitra_id', $mitra->id)->exists()) {
                $materi = TrainingMateri::whereRaw('is_active = true')->whereIn('kategori', Mitra::kategoriTraining($mitra))->orderBy('id')->get();
                $daun = TrainingMateri::pohon($materi, [])['daun'];
                foreach (array_slice($daun, 0, (int) ceil(count($daun) * 0.7)) as $i => $id) {
                    TrainingChecklist::create(['mitra_id' => $mitra->id, 'materi_id' => $id, 'tanggal_dapat' => $mulai->copy()->subDays(160)->toDateString(),
                        'pengajar' => 'Instruktur Demo', 'rating' => $i % 3 ? 5 : 4, 'catatan' => self::TANDA, 'checked_at' => now()]);
                }
            }

            // langsung ke tabel (bukan NotifikasiService) supaya tidak mengirim push
            Notifikasi::where('user_id', $user->id)->where('related_type', 'demo')->delete();
            foreach ([
                ['payroll', 'Gaji sudah dibayar', 'Gaji periode ' . $periode[0][0]->format('d/m') . ' - ' . $periode[0][1]->format('d/m/Y') . ' sudah ditransfer.', 0, 1],
                ['order', 'Penempatan baru', 'Anda ditempatkan di rumah Ibu Siti Contoh. Buka menu Tugas untuk detailnya.', 1, 20],
                ['info', 'Selamat datang', 'Akun Mikala Mitra Anda sudah aktif.', 1, 40],
            ] as [$tipe, $judul, $pesan, $baca, $hariLalu]) {
                (new Notifikasi)->forceFill(['user_id' => $user->id, 'type' => $tipe, 'title' => $judul, 'message' => $pesan,
                    'related_type' => 'demo', 'is_read' => $baca, 'created_at' => now()->subDays($hariLalu)])->save();
            }
        });

        $this->info('Selesai. Login pakai akun demo lalu cek Beranda, Tugas, Gaji, Pelatihan.');
        return 0;
    }
}
