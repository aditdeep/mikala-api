<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Lead extends Model
{
    use HasFactory, SoftDeletes;

    // Catatan: tabel dinamai 'cc_leads' (bukan 'leads') karena nama 'leads' sudah dipakai
    // oleh tabel marketing-leads lama (App\Models\Leads, lihat MarketingController/MGMController).
    protected $table = 'cc_leads';

    // status: 0 = baru/proses, 1 = deal, 2 = batal (loss), 3 = gantung (on-hold),
    // 4 = stop (kontrak selesai pakai jasa, bisa Lanjutkan kembali ke Proses dgn nomor+data sama)
    const STATUS_PROSES = 0;
    const STATUS_DEAL = 1;
    const STATUS_BATAL = 2;
    const STATUS_GANTUNG = 3;
    const STATUS_STOP = 4;

    protected $fillable = [
        'nomor',
        'nomor_kontrak_klien',
        'nomor_kontrak_mitra',
        'nomor_kontrak_klien_mitra',
        'invoice_admin_nomor',
        'invoice_admin_ditagih_at',
        'nik',
        'nomor_deal',
        'cms_layanan_id',
        'tier_nama',
        'klien_id',
        'lead_asal_id',
        // Cust/PJ = penanggung jawab pasien (yang bayar/kontak)
        'nama_leads',
        'kontak',
        'no_rumah',
        'alamat_cust_pj',
        'no_ktp_cust_pj',
        'hubungan_dengan_pasien',
        'email_cust_pj',
        // Klien = pasien (istilah baru; nama_pasien tetap dipakai sebagai nama kolom)
        'nama_pasien',
        'alamat_klien',
        'alamat_klien_2',
        'tanggal_lahir_klien',
        'no_wa_klien',
        'tinggi_badan',
        'berat_badan',
        'jenis_kelamin_klien',
        'agama_klien',
        'diagnosis_awal',
        'deskripsi_diagnosa',
        'alat_pendukung',
        'alat_medis',
        // Referensi
        'sumber',
        'referensi_tipe',
        'referensi_sub',
        'referensi_klien_id',
        'referensi_mitra_id',
        'nama_referensi',
        'kontak_referensi',
        'catatan',
        'mitra_id',
        'mitra_nim',
        'biaya_admin',
        'honor_mitra',
        'management_fee',
        'rekom_fee',
        'rekom_fee_fee_log_id',
        'tagihan_admin_id',
        'refund_amount',
        'refund_at',
        'refund_catatan',
        'uang_cuti_mitra',
        'biaya_transport',
        'status',
        'alasan_batal',
        'alasan_status',
        'catatan_revisi_kontrak',
        // Field tahap Deal
        'kesadaran',
        'komunikasi',
        'kelemahan',
        'mobilisasi',
        'jasa_diminta',
        'jasa_disarankan',
        'jasa_disetujui',
        'pembantu',
        'cara_mencuci_baju',
        'deal_at',
        'batal_at',
        'stop_at',
        'created_by',
    ];

    protected $casts = [
        'status' => 'integer',
        'deal_at' => 'datetime',
        'batal_at' => 'datetime',
        'stop_at' => 'datetime',
        'tanggal_lahir_klien' => 'date:Y-m-d',
        'invoice_admin_ditagih_at' => 'datetime',
        'biaya_admin' => 'decimal:2',
        'honor_mitra' => 'decimal:2',
        'management_fee' => 'decimal:2',
        'rekom_fee' => 'decimal:2',
        'refund_amount' => 'decimal:2',
        'refund_at' => 'datetime',
        'uang_cuti_mitra' => 'decimal:2',
        'biaya_transport' => 'decimal:2',
    ];

    public function layanan()
    {
        return $this->belongsTo(CmsLayanan::class, 'cms_layanan_id');
    }

    public function klien()
    {
        return $this->belongsTo(Klien::class, 'klien_id');
    }

    public function mitra()
    {
        return $this->belongsTo(Mitra::class, 'mitra_id');
    }

    public function referensiKlien()
    {
        return $this->belongsTo(Klien::class, 'referensi_klien_id');
    }

    public function referensiMitra()
    {
        return $this->belongsTo(Mitra::class, 'referensi_mitra_id');
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function exchanges()
    {
        return $this->hasMany(LeadExchange::class, 'lead_id');
    }

    // Tagihan Biaya Admin yg beneran (bukan cuma nomor invoice nempel di kolom Lead) --
    // supaya nongol & bisa di-track Lunas/Belum di Menu Finance.
    public function tagihanAdmin()
    {
        return $this->belongsTo(Tagihan::class, 'tagihan_admin_id');
    }

    public function payrolls()
    {
        return $this->hasMany(Payroll::class, 'lead_id');
    }

    public function scopeDeal($query)
    {
        return $query->where('status', self::STATUS_DEAL);
    }

    public function scopeBatal($query)
    {
        return $query->where('status', self::STATUS_BATAL);
    }

    public function scopeProses($query)
    {
        return $query->where('status', self::STATUS_PROSES);
    }

    public function scopeGantung($query)
    {
        return $query->where('status', self::STATUS_GANTUNG);
    }

    // Ditambahkan utk card Dashboard CC "Pasien Non Aktif" -- sebelumnya belum ada scope
    // khusus utk status Stop (dipakai fitur Exchange Stop/Lanjutkan, bukan status Batal).
    public function scopeStop($query)
    {
        return $query->where('status', self::STATUS_STOP);
    }

    // Generator nomor di bawah pakai count()+1 -> bisa bentrok (lead terhapus, NIK dihitung dari tgl dibuat
    // padahal tanggalnya tgl Deal, dll). Naikkan urutannya sampai nomornya benar2 belum dipakai (termasuk yg terhapus).
    public static function nomorBebas(string $table, string $kolom, int $n, callable $fmt): string
    {
        while (\Illuminate\Support\Facades\DB::table($table)->where($kolom, $fmt($n))->exists()) $n++;
        return $fmt($n);
    }

    // No. Order, dibuat sekali saat intake, format: T-LN.MGM.01.00001
    public static function generateNomor(): string
    {
        $count = self::count() + 1;
        return self::nomorBebas('cc_leads', 'nomor', $count, fn ($count) => 'T-LN.MGM.01.' . str_pad($count, 5, '0', STR_PAD_LEFT));
    }

    // NIK (Nomor Induk Klien), dibuat saat lead ditandai Deal. Format: V1.DD.MM.YY-001
    public static function generateNik(): string
    {
        $now = now();
        $prefix = 'V1.' . str_pad($now->day, 2, '0', STR_PAD_LEFT) . '.' . str_pad($now->month, 2, '0', STR_PAD_LEFT) . '.' . $now->format('y');
        $count = self::whereYear('created_at', $now->year)->whereMonth('created_at', $now->month)->whereDay('created_at', $now->day)->count() + 1;
        return self::nomorBebas('cc_leads', 'nik', $count, fn ($count) => $prefix . '-' . str_pad($count, 3, '0', STR_PAD_LEFT));
    }

    // E-Ticket Order Deal, dibuat sekali saat lead ditandai Deal. Format: T-LD.MGM.02.00001.
    public static function generateNomorDeal(): string
    {
        $count = self::whereNotNull('nomor_deal')->count() + 1;
        return self::nomorBebas('cc_leads', 'nomor_deal', $count, fn ($count) => 'T-LD.MGM.02.' . str_pad($count, 5, '0', STR_PAD_LEFT));
    }

    // Nomor Kontrak MGM-Klien (Kontrak 1.1/1.2), dibuat sekali saat kontrak pertama kali
    // di-generate/download. Format: {urut}/MGM/KLIEN/{bulan romawi}/{tahun}, sesuai dok kontrak.
    public static function generateNomorKontrakKlien(): string
    {
        $now = now();
        $romawi = ['','I','II','III','IV','V','VI','VII','VIII','IX','X','XI','XII'];
        $count = self::whereNotNull('nomor_kontrak_klien')->count() + 1;
        return self::nomorBebas('cc_leads', 'nomor_kontrak_klien', $count, fn ($count) => str_pad($count, 3, '0', STR_PAD_LEFT) . '/MGM/KLIEN/' . $romawi[(int)$now->format('n')] . '/' . $now->format('Y'));
    }

    // Nomor Kontrak 2 (Perjanjian Penempatan MGM-Mitra). Format: {urut}/MGM/KK/{bulan romawi}/{tahun}.
    public static function generateNomorKontrakMitra(): string
    {
        $now = now();
        $romawi = ['','I','II','III','IV','V','VI','VII','VIII','IX','X','XI','XII'];
        $count = self::whereNotNull('nomor_kontrak_mitra')->count() + 1;
        return self::nomorBebas('cc_leads', 'nomor_kontrak_mitra', $count, fn ($count) => str_pad($count, 3, '0', STR_PAD_LEFT) . '/MGM/KK/' . $romawi[(int)$now->format('n')] . '/' . $now->format('Y'));
    }

    // Nomor Kontrak 3 (Perjanjian Kerja Mitra-Klien). Format: {urut}/MGM/{layanan disetujui}-KLIEN/{bulan romawi}/{tahun}.
    public static function generateNomorKontrakKlienMitra(string $layananSegment = 'LAYANAN'): string
    {
        $now = now();
        $romawi = ['','I','II','III','IV','V','VI','VII','VIII','IX','X','XI','XII'];
        $count = self::whereNotNull('nomor_kontrak_klien_mitra')->count() + 1;
        $segment = strtoupper(preg_replace('/[^A-Za-z0-9]+/', '-', trim($layananSegment))) ?: 'LAYANAN';
        return self::nomorBebas('cc_leads', 'nomor_kontrak_klien_mitra', $count, fn ($count) => str_pad($count, 3, '0', STR_PAD_LEFT) . '/MGM/' . $segment . '-KLIEN/' . $romawi[(int)$now->format('n')] . '/' . $now->format('Y'));
    }

    // Nomor Invoice Biaya Admin (step "Financial"). Format: INV/{urut}/MGM/{bulan romawi}/{tahun}.
    public static function generateNomorInvoiceAdmin(): string
    {
        $now = now();
        $romawi = ['','I','II','III','IV','V','VI','VII','VIII','IX','X','XI','XII'];
        $count = self::whereNotNull('invoice_admin_nomor')->count() + 1;
        return self::nomorBebas('cc_leads', 'invoice_admin_nomor', $count, fn ($count) => 'INV/' . str_pad($count, 4, '0', STR_PAD_LEFT) . '/MGM/' . $romawi[(int)$now->format('n')] . '/' . $now->format('Y'));
    }
}
