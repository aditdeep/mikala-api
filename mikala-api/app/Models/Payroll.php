<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Payroll extends Model
{
    use HasFactory, SoftDeletes;

    protected $table = 'payroll';

    protected $fillable = [
        'payroll_number',
        'mitra_id',
        'order_id',
        'lead_id',
        'periode_mulai',
        'periode_selesai',
        'periode_label',
        'jumlah_hari_kerja',
        'tarif_per_hari',
        'gaji_pokok',
        'hari_cuti',
        'rate_cuti',
        'uang_cuti',
        'bonus',
        'potongan',
        'potongan_kasbon',
        'potongan_kredit',
        'adjustment',
        'catatan_adjustment',
        'transport',
        'total',
        'status',
        'metode_pembayaran',
        'bank_name',
        'bank_account',
        'bukti_transfer',
        'catatan',
        'approved_at',
        'approved_by',
        'paid_at',
    ];

    protected $casts = [
        'periode_mulai' => 'date:Y-m-d',
        'periode_selesai' => 'date:Y-m-d',
        'tarif_per_hari' => 'decimal:2',
        'gaji_pokok' => 'decimal:2',
        'hari_cuti' => 'integer',
        'rate_cuti' => 'decimal:2',
        'uang_cuti' => 'decimal:2',
        'bonus' => 'decimal:2',
        'potongan' => 'decimal:2',
        'potongan_kasbon' => 'decimal:2',
        'potongan_kredit' => 'decimal:2',
        'adjustment' => 'decimal:2',
        'transport' => 'decimal:2',
        'total' => 'decimal:2',
        'approved_at' => 'datetime',
        'paid_at' => 'datetime',
    ];

    // Relationships
    public function mitra()
    {
        return $this->belongsTo(Mitra::class);
    }

    public function order()
    {
        return $this->belongsTo(Order::class);
    }

    // Sumber data payroll yg sebenarnya sejak sistem pindah ke CC Leads/Deal --
    // order_id/relasi order() di atas dipertahankan cuma utk kompatibilitas data lama.
    public function lead()
    {
        return $this->belongsTo(Lead::class, 'lead_id');
    }

    public function approver()
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    // Scopes
    public function scopePending($query)
    {
        return $query->where('status', 'pending');
    }

    public function scopeApproved($query)
    {
        return $query->where('status', 'approved');
    }

    public function scopePaid($query)
    {
        return $query->where('status', 'paid');
    }

    // Helpers
    /** Hari kerja Deal di satu periode, per tanggal WIB (jam diabaikan); tgl mulai & selesai ikut dihitung. */
    public static function hariKerja(Lead $lead, $awal, $akhir): int
    {
        $tgl = fn ($d) => Carbon::parse(Carbon::parse($d)->setTimezone('Asia/Jakarta')->toDateString());
        $mulai   = max($tgl($lead->deal_at), Carbon::parse($awal)->startOfDay());
        $selesai = Carbon::parse($akhir)->startOfDay();
        if ($lead->stop_at) $selesai = min($tgl($lead->stop_at), $selesai);
        return max(0, (int) round($mulai->diffInDays($selesai)) + 1);
    }

    public static function generatePayrollNumber(): string
    {
        $date = now()->format('Ym');
        $count = self::whereYear('created_at', now()->year)
            ->whereMonth('created_at', now()->month)
            ->count() + 1;
        return Lead::nomorBebas('payroll', 'payroll_number', $count, fn ($count) => "PAY-{$date}-" . str_pad($count, 4, '0', STR_PAD_LEFT));
    }

    public function calculateTotal(): void
    {
        $this->gaji_pokok = $this->tarif_per_hari * $this->jumlah_hari_kerja;
        $this->total = $this->gaji_pokok + $this->bonus + $this->transport - $this->potongan;
        $this->save();
    }
}
