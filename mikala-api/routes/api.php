<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Auth\AuthController;
use App\Http\Controllers\Internal\DashboardController;
use App\Http\Controllers\Internal\RekrutmenController;
use App\Http\Controllers\Internal\TrainingController;
use App\Http\Controllers\Internal\CustomerCareController;
use App\Http\Controllers\Internal\CmsController;
use App\Http\Controllers\UploadController;
use App\Http\Controllers\Internal\FinanceController;
use App\Http\Controllers\Internal\MarketingController;
use App\Http\Controllers\Internal\SettingController;
use App\Http\Controllers\Mitra\MitraProfileController;
use App\Http\Controllers\Mitra\MitraJobController;
use App\Http\Controllers\Mitra\MitraPayrollController;
use App\Http\Controllers\Klien\KlienProfileController;
use App\Http\Controllers\Klien\KlienLayananController;
use App\Http\Controllers\Klien\KlienBillingController;
use App\Http\Controllers\Public\MGMController;
use App\Http\Controllers\Public\MGAController;
use App\Http\Controllers\Internal\MgaController as InternalMgaController;
use App\Http\Controllers\NotifikasiController;
use App\Http\Controllers\Auth\MitraRegisterController;

// Public Website MGM & MGA
Route::prefix('public/mgm')->group(function () {
    Route::get('/layanan', [MGMController::class, 'layanan']);
    Route::get('/about', [MGMController::class, 'about']);
    Route::post('/leads', [MGMController::class, 'submitLeads']);
});

Route::prefix('public/mga')->group(function () {
    Route::get('/programs', [MGAController::class, 'programPelatihan']);
    Route::post('/register', [MGAController::class, 'daftarPelatihan']);
});

// ============================================================================
// PROTECTED ROUTES (Require Authentication)
// ============================================================================

// CMS Public Routes (untuk frontend MGM)
Route::prefix('cms')->group(function () {
    Route::get('search', [CmsController::class, 'search']);
    Route::get('artikel', [CmsController::class, 'indexArtikel']);
    Route::get('artikel/{slug}', [CmsController::class, 'showArtikel']);
    Route::get('layanan', [CmsController::class, 'indexLayanan']);
    Route::get('penunjang', [CmsController::class, 'indexPenunjang']);
    Route::get('galeri', [CmsController::class, 'indexGaleri']);
    Route::get('testimoni', [CmsController::class, 'indexTestimoni']);
    Route::get('settings', [CmsController::class, 'getSettings']);
    // form testimoni publik: dibatasi 5 kiriman/menit per IP (anti spam)
    Route::post('testimoni', [CmsController::class, 'storeTestimoni'])->middleware('throttle:5,1');
});

// Public auth — login (TANPA middleware, user belum punya token)
Route::post('/auth/login', [\App\Http\Controllers\Auth\AuthController::class, 'login']);
Route::post('/auth/forgot-password', [\App\Http\Controllers\Auth\ResetPasswordController::class, 'forgotPassword']);
Route::post('/auth/reset-password', [\App\Http\Controllers\Auth\ResetPasswordController::class, 'resetPassword']);
Route::post('/auth/validate-reset-token', [\App\Http\Controllers\Auth\ResetPasswordController::class, 'validateToken']);

Route::middleware('auth:sanctum')->group(function () {

    // Auth routes (logged-in users)
    Route::prefix('auth')->group(function () {
        Route::post('/logout', [AuthController::class, 'logout']);
        Route::get('/me', [AuthController::class, 'me']);
        Route::post('/refresh', [AuthController::class, 'refresh']);
    });

    // ========================================================================
    // INTERNAL ROUTES (Staff Only)
    // ========================================================================
    Route::middleware('internal')->prefix('internal')->group(function () {
        Route::middleware('role:manajemen')->group(function () {
            Route::get('settings', [SettingController::class, 'index']);
            Route::patch('settings', [SettingController::class, 'update']);
            // User management
            Route::get('users', [SettingController::class, 'indexUsers']);
            Route::post('users', [SettingController::class, 'storeUser']);
            Route::patch('users/{id}', [SettingController::class, 'updateUser']);
            Route::delete('users/{id}', [SettingController::class, 'deleteUser']);
        });

        // Dashboard
        Route::prefix('dashboard')->group(function () {
            Route::get('/summary', [DashboardController::class, 'summary']);
            Route::get('/notifikasi', [DashboardController::class, 'notifikasi']);
        });

        // Upload
        Route::post('upload', [UploadController::class, 'upload']);
        Route::post('upload/base64', [UploadController::class, 'uploadBase64']);

        // Shared - semua divisi internal bisa akses
        Route::get('klien-list', function(\Illuminate\Http\Request $request) {
            $klien = \App\Models\Klien::with('user')->orderBy('created_at','desc')->get();
            return response()->json(['success' => true, 'data' => $klien]);
        });
        Route::get('mitra-list', function(\Illuminate\Http\Request $request) {
            $query = \App\Models\Mitra::with('user')->orderBy('created_at','desc');
            if ($request->has('status')) {
                $query->where('status', $request->status);
            }
            $mitra = $query->get();
            return response()->json(['success' => true, 'data' => $mitra]);
        });

        // Reset password akun Mitra/Klien oleh admin (tindak lanjut "Lupa Password" via WA).
        // Pembatasan role mana boleh reset akun apa ada di AkunController::ACCESS.
        Route::middleware('role:manajemen,rekrutmen,training_center,customer_care')->prefix('akun')->group(function () {
            Route::get('search', [\App\Http\Controllers\Internal\AkunController::class, 'search']);
            Route::post('{userId}/reset-password', [\App\Http\Controllers\Internal\AkunController::class, 'resetPassword']);
            Route::post('klien-dari-lead/{leadId}', [\App\Http\Controllers\Internal\AkunController::class, 'buatAkunKlienDariLead']);
        });

        // Rekrutmen
        Route::middleware('role:manajemen,rekrutmen')->prefix('rekrutmen')->group(function () {
            Route::apiResource('mitra', RekrutmenController::class);
            Route::delete('mitra/{id}/permanen', [RekrutmenController::class, 'hapusPermanen']);
            Route::post('mitra-import', [RekrutmenController::class, 'importXlsx']);
            Route::get('mitra/{id}/riwayat', [RekrutmenController::class, 'riwayat']);
            Route::get('report', [RekrutmenController::class, 'report']);
            Route::get('report/mitra-baru', [RekrutmenController::class, 'reportMitraBaru']);
            Route::get('report/mitra-keluar', [RekrutmenController::class, 'reportMitraKeluar']);
            Route::get('report/agen-institusi', [RekrutmenController::class, 'reportAgenInstitusi']);
        });

        // Lembaga (Rekrutmen & Manajemen)
        Route::middleware('role:manajemen,rekrutmen')->prefix('lembaga')->group(function () {
            Route::get('/',               [\App\Http\Controllers\Internal\LembagaController::class, 'index']);
            Route::post('/',              [\App\Http\Controllers\Internal\LembagaController::class, 'store']);
            Route::get('/{id}',           [\App\Http\Controllers\Internal\LembagaController::class, 'show']);
            Route::put('/{id}',           [\App\Http\Controllers\Internal\LembagaController::class, 'update']);
            Route::delete('/{id}',        [\App\Http\Controllers\Internal\LembagaController::class, 'destroy']);
            Route::get('/fee/list',       [\App\Http\Controllers\Internal\LembagaController::class, 'feeList']);
            Route::post('/fee/{id}/bayar',[\App\Http\Controllers\Internal\LembagaController::class, 'bayarFee']);
        });

        // Training Center
        Route::middleware('role:manajemen,training_center')->prefix('training')->group(function () {
            Route::get('mitra', [TrainingController::class, 'indexMitra']);
            Route::get('mitra/{id}/progress',              [TrainingController::class, 'mitraProgress']);
            Route::post('mitra/{id}/checklist/{materiId}',  [TrainingController::class, 'toggleChecklist']);
            Route::post('mitra/{id}/sertifikat',              [TrainingController::class, 'terbitkanSertifikat']);
            Route::get('mitra/{id}', [TrainingController::class, 'showMitra']);
            Route::post('mitra/{id}/checklist', [TrainingController::class, 'updateChecklist']);
            Route::post('mitra/{id}/feedback', [TrainingController::class, 'submitFeedback']);
            Route::patch('mitra/{id}/status', [TrainingController::class, 'updateStatus']);
            Route::get('feedback', [TrainingController::class, 'indexFeedback']);
            Route::get('report', [TrainingController::class, 'report']);
            Route::get('report/available', [TrainingController::class, 'reportAvailable']);
            Route::get('report/on-job', [TrainingController::class, 'reportOnJob']);
            Route::get('report/re-training', [TrainingController::class, 'reportReTraining']);
            Route::get('pricing', [TrainingController::class, 'indexPricing']);
            Route::patch('pricing/{id}', [TrainingController::class, 'updatePricing']);
        });

        // Customer Care
        Route::middleware('role:manajemen,customer_care')->prefix('cc')->group(function () {
            Route::post('registrasi/klien', [CustomerCareController::class, 'registrasiKlien']);
            Route::post('registrasi/pasien', [CustomerCareController::class, 'registerPasien']);
            Route::get('klien', [CustomerCareController::class, 'indexKlien']);
            Route::get('klien/{id}', [CustomerCareController::class, 'showKlien']);
            Route::patch('klien/{id}', [CustomerCareController::class, 'updateKlien']);
            Route::get('mitra', [CustomerCareController::class, 'indexMitra']);
            Route::get('mitra/{id}', [CustomerCareController::class, 'showMitra']);
            Route::get('layanan', [CustomerCareController::class, 'indexLayanan']);
            Route::post('layanan', [CustomerCareController::class, 'storeLayanan']);
            Route::patch('layanan/{id}/status', [CustomerCareController::class, 'updateLayananStatus']);
            Route::get('feedback', [CustomerCareController::class, 'indexFeedback']);
            Route::post('feedback', [CustomerCareController::class, 'submitFeedback']);
            Route::patch('layanan/{id}/assign', [CustomerCareController::class, 'assignMitra']);
            Route::get('report', [CustomerCareController::class, 'report']);
            Route::get('report/handling', [CustomerCareController::class, 'reportHandling']);
            Route::get('report/deal', [CustomerCareController::class, 'reportDeal']);
            Route::get('report/loss', [CustomerCareController::class, 'reportLoss']);
            Route::get('leads/summary', [CustomerCareController::class, 'leadsSummary']);
            Route::get('leads', [CustomerCareController::class, 'indexLeads']);
            Route::post('leads', [CustomerCareController::class, 'storeLead']);
            Route::patch('leads/{id}', [CustomerCareController::class, 'updateLead']);
            Route::patch('leads/{id}/layanan', [CustomerCareController::class, 'updateLeadLayanan']);
            Route::patch('leads/{id}/deal', [CustomerCareController::class, 'markLeadDeal']);
            Route::patch('leads/{id}/batal', [CustomerCareController::class, 'markLeadBatal']);
            Route::patch('leads/{id}/gantung', [CustomerCareController::class, 'markLeadGantung']);
            Route::patch('leads/{id}/stop', [CustomerCareController::class, 'markLeadStop']);
            Route::patch('leads/{id}/lanjutkan', [CustomerCareController::class, 'markLeadLanjutkan']);
            Route::post('leads/{id}/duplicate', [CustomerCareController::class, 'duplicateLeadForNewOrder']);
            Route::patch('leads/{id}/kontrak', [CustomerCareController::class, 'updateKontrakKlien']);
            Route::get('leads/{id}/kontrak/download', [CustomerCareController::class, 'downloadKontrakKlien']);
            Route::get('leads/{id}/kontrak2/download', [CustomerCareController::class, 'downloadKontrakMitra']);
            Route::get('leads/{id}/kontrak3/download', [CustomerCareController::class, 'downloadKontrakKlienMitra']);
            Route::get('leads-exchange', [CustomerCareController::class, 'indexLeadsExchange']);
            Route::post('leads/{id}/exchange', [CustomerCareController::class, 'storeLeadExchange']);
            Route::patch('leads-exchange/{id}/tanggal', [CustomerCareController::class, 'updateTanggalExchange']);
            Route::get('leads-exchange/{id}/adendum/download', [CustomerCareController::class, 'downloadAdendumExchange']);
            Route::post('leads-exchange/{id}/tagih-transport', [CustomerCareController::class, 'tagihBiayaTransport']);
            Route::get('leads-exchange/{id}/invoice-transport/download', [CustomerCareController::class, 'downloadInvoiceTransport']);
            Route::post('leads/{id}/tagih-admin', [CustomerCareController::class, 'tagihBiayaAdmin']);
            Route::get('leads/{id}/invoice-admin/download', [CustomerCareController::class, 'downloadInvoiceAdmin']);
            Route::post('leads/{id}/refund', [CustomerCareController::class, 'prosesRefund']);
        });

        // Finance
        Route::middleware('role:manajemen,finance')->prefix('finance')->group(function () {
            Route::get('tagihan', [FinanceController::class, 'indexTagihan']);
            Route::post('tagihan', [FinanceController::class, 'storeTagihan']);
            Route::get('tagihan/{id}', [FinanceController::class, 'showTagihan']);
            Route::patch('tagihan/{id}/status', [FinanceController::class, 'updateStatusTagihan']);
            Route::get('payroll', [FinanceController::class, 'indexPayroll']);
            // Cuti management
            Route::get('cuti',                  [FinanceController::class, 'indexCuti']);
            Route::patch('cuti/{id}/approve',   [FinanceController::class, 'approveCuti']);

            // Kasbon (pinjaman mitra) -- sebelumnya cuma bisa diajukan dari app mitra, gak ada
            // tempat admin approve, jadi potongan kasbon di payroll otomatis selalu 0.
            Route::get('kasbon',                [FinanceController::class, 'indexKasbon']);
            Route::post('kasbon',               [FinanceController::class, 'storeKasbon']);
            Route::get('kasbon/mitra',          [FinanceController::class, 'mitraKasbon']);
            Route::patch('kasbon/{id}/approve',  [FinanceController::class, 'approveKasbon']);
            // Payroll workflow
            Route::patch('payroll/{id}/adjust', [FinanceController::class, 'adjustPayroll']);
            Route::patch('payroll/{id}/approve',[FinanceController::class, 'approvePayroll']);
            Route::patch('payroll/{id}/paid',   [FinanceController::class, 'markPaid']);
            // Settings
            Route::get('payroll-settings',    [FinanceController::class, 'getPayrollSettings']);
            Route::patch('payroll-settings',  [FinanceController::class, 'updatePayrollSettings']);

            Route::post('payroll/generate', [FinanceController::class, 'generatePayroll']);
            Route::get('payroll/{id}', [FinanceController::class, 'showPayroll']);
            Route::patch('payroll/{id}/status', [FinanceController::class, 'updateStatusPayroll']);
            Route::get('jurnal', [FinanceController::class, 'indexJurnal']);
            Route::post('jurnal', [FinanceController::class, 'storeJurnal']);
            Route::get('jurnal/balancing', [FinanceController::class, 'balancing']);
            Route::get('report/income', [FinanceController::class, 'reportIncome']);
            Route::get('report/outcome', [FinanceController::class, 'reportOutcome']);
            Route::get('report/saldo', [FinanceController::class, 'reportSaldo']);
            Route::get('report/piutang', [FinanceController::class, 'reportPiutang']);
            Route::get('report/utang', [FinanceController::class, 'reportUtang']);
        });

        // CMS Management
        Route::middleware('role:manajemen,marketing')->prefix('cms')->group(function () {
            Route::get('artikel', [CmsController::class, 'indexArtikel']);
            Route::post('artikel', [CmsController::class, 'storeArtikel']);
            Route::patch('artikel/{id}', [CmsController::class, 'updateArtikel']);
            Route::delete('artikel/{id}', [CmsController::class, 'deleteArtikel']);
            Route::get('layanan', [CmsController::class, 'indexLayanan']);
            Route::post('layanan', [CmsController::class, 'storeLayanan']);
            Route::patch('layanan/{id}', [CmsController::class, 'updateLayanan']);
            Route::delete('layanan/{id}', [CmsController::class, 'deleteLayanan']);
            Route::get('penunjang', [CmsController::class, 'indexPenunjang']);
            Route::post('penunjang', [CmsController::class, 'storePenunjang']);
            Route::patch('penunjang/{id}', [CmsController::class, 'updatePenunjang']);
            Route::delete('penunjang/{id}', [CmsController::class, 'deletePenunjang']);
            Route::get('galeri', [CmsController::class, 'indexGaleri']);
            Route::post('galeri', [CmsController::class, 'storeGaleri']);
            Route::delete('galeri/{id}', [CmsController::class, 'deleteGaleri']);
            Route::get('testimoni', [CmsController::class, 'indexTestimoniAdmin']);
            Route::post('testimoni', [CmsController::class, 'storeTestimoniAdmin']);
            Route::patch('testimoni/{id}', [CmsController::class, 'updateTestimoni']);
            Route::delete('testimoni/{id}', [CmsController::class, 'deleteTestimoni']);
            Route::get('settings', [CmsController::class, 'getSettings']);
            Route::post('settings', [CmsController::class, 'updateSettings']);
        });

        // Marketing
        Route::middleware('role:manajemen,marketing')->prefix('marketing')->group(function () {
            Route::get('leads', [MarketingController::class, 'indexLeads']);
            Route::post('leads', [MarketingController::class, 'storeLeads']);
            Route::get('leads/{id}', [MarketingController::class, 'showLeads']);
            Route::patch('leads/{id}/status', [MarketingController::class, 'updateLeadsStatus']);
            Route::get('kerjasama', [MarketingController::class, 'indexKerjasama']);
            Route::post('kerjasama', [MarketingController::class, 'storeKerjasama']);
            Route::get('kerjasama/{id}', [MarketingController::class, 'showKerjasama']);
            Route::get('report/order-in', [MarketingController::class, 'reportOrderIn']);
            Route::get('report/deal', [MarketingController::class, 'reportDeal']);
            Route::get('report/gap-analysis', [MarketingController::class, 'reportGapAnalysis']);
            Route::patch('leads/{id}/status', [MarketingController::class, 'updateLeadsStatus']);
            Route::get('kerjasama', [MarketingController::class, 'indexKerjasama']);
            Route::post('kerjasama', [MarketingController::class, 'storeKerjasama']);
            Route::get('kerjasama/{id}', [MarketingController::class, 'showKerjasama']);
            Route::get('report/order-in', [MarketingController::class, 'reportOrderIn']);
            Route::get('report/deal', [MarketingController::class, 'reportDeal']);
            Route::get('report/gap-analysis', [MarketingController::class, 'reportGapAnalysis']);
        });
    });

    // ========================================================================
    // MITRA ROUTES
    // ========================================================================
    Route::middleware('role:mitra')->prefix('mitra')->group(function () {
        Route::post('upload', [UploadController::class, 'upload']);
        // Ringkasan Beranda mitra -- dulu baca model Order (sudah mati), sekarang dari Deal CC
        Route::get('dashboard', [MitraJobController::class, 'summary']);
        Route::get('profile', [MitraProfileController::class, 'show']);
        Route::patch('profile', [MitraProfileController::class, 'update']);
        Route::get('jobs', [MitraJobController::class, 'index']);
        Route::get('jobs/{id}', [MitraJobController::class, 'show']);
        Route::patch('jobs/{id}/status', [MitraJobController::class, 'updateStatus']);
        Route::get('payroll', [MitraPayrollController::class, 'index']);
        Route::get('payroll/{id}', [MitraPayrollController::class, 'show']);
        Route::get('notifikasi', [NotifikasiController::class, 'index']);
    });

    // ========================================================================
    // KLIEN ROUTES
    // ========================================================================
    Route::get('payment-settings', [SettingController::class, 'publicPayment']);
    Route::middleware('role:klien')->prefix('klien')->group(function () {
        // Isi apps Klien dibaca dari Deal CC (cc_leads) -- lihat KlienDealController.
        // (Order lama / KlienOrderController tidak dipakai lagi.)
        $deal = \App\Http\Controllers\Klien\KlienDealController::class;
        Route::get('profile', [KlienProfileController::class, 'show']);
        Route::patch('profile', [KlienProfileController::class, 'update']);
        Route::get('dashboard', [$deal, 'dashboard']);
        Route::get('layanan', [$deal, 'index']);
        Route::post('layanan', [$deal, 'store']);
        Route::get('layanan/{id}', [$deal, 'show']);
        Route::post('layanan/{id}/feedback', [$deal, 'feedback']);
        Route::get('pasien', [$deal, 'indexPasien']);
        Route::post('pasien', [KlienLayananController::class, 'storePasien']);
        Route::patch('pasien/{id}', [KlienLayananController::class, 'updatePasien']);
        Route::get('tagihan', [KlienBillingController::class, 'index']);
        Route::get('tagihan/{id}', [KlienBillingController::class, 'show']);
        Route::post('tagihan/{id}/bayar', [KlienBillingController::class, 'bayar']);
        Route::get('notifikasi', [NotifikasiController::class, 'index']);
    });

    // ========================================================================
    // SHARED ROUTES (Accessible by authenticated users)
    // ========================================================================
    Route::prefix('notifikasi')->group(function () {
        Route::get('/', [NotifikasiController::class, 'index']);
        Route::get('/unread-count', [NotifikasiController::class, 'unreadCount']);
        Route::patch('/{id}/read', [NotifikasiController::class, 'markAsRead']);
        Route::post('/mark-all-read', [NotifikasiController::class, 'markAllAsRead']);
    });
});

// ── REKRUTMEN: Verifikasi routes (injected) ──────────────────────────────────
Route::middleware(['auth:sanctum','internal','role:manajemen,rekrutmen'])->prefix('internal/rekrutmen')->group(function () {
    Route::post('mitra/{id}/terima',       [RekrutmenController::class, 'terima']);
    Route::post('mitra/{id}/tolak',        [RekrutmenController::class, 'tolak']);
    Route::post('mitra/{id}/interview',    [RekrutmenController::class, 'buatJadwalInterview']);
    Route::post('mitra/{id}/price-rate',    [RekrutmenController::class, 'setPriceRate']);
    Route::get('gaji-config', function () {
        return response()->json(['success'=>true,'data'=>\Illuminate\Support\Facades\DB::table('gaji_jabatan_config')->whereRaw('aktif = true')->orderBy('urutan')->get()]);
    });
    Route::get('interview/list',           [RekrutmenController::class, 'jadwalInterviewList']);
    Route::post('interview/{id}/selesai',  [RekrutmenController::class, 'selesaiInterview']);
    Route::get('kredit',                   [RekrutmenController::class, 'kreditPelatihanList']);
    Route::put('kredit/{id}',              [RekrutmenController::class, 'updateKredit']);
});

// ── MITRA: Status Rekrutmen & Data ──────────────────────────────────────────
Route::middleware(['auth:sanctum','role:mitra'])->prefix('mitra')->group(function () {
    Route::get('status-rekrutmen', function () {
        $mitra = auth()->user()->mitra;
        $jadwal = $mitra?->jadwalInterview()->where('status','scheduled')->orderBy('jadwal_at')->first();
        return response()->json(['success'=>true,'data'=>[
            'status_rekrutmen'=>$mitra?->status_rekrutmen,
            'price_rate'=>$mitra?->price_rate,
            'payment_type'=>$mitra?->payment_type,
            'jabatan'=>$mitra?->jabatan,
            'gaji_bulanan'=>$mitra?->gaji_bulanan,
            'jabatan'=>$mitra?->jabatan,
            'gaji_bulanan'=>$mitra?->gaji_bulanan,
            'jadwal_interview'=>$jadwal,
            'catatan'=>$mitra?->catatan_rekrutmen,
        ]]);
    });

    // Cuti — Mitra
    Route::get('cuti',  [\App\Http\Controllers\Mitra\CutiController::class, 'index']);
    Route::post('cuti', [\App\Http\Controllers\Mitra\CutiController::class, 'store']);
    Route::get('kredit-pelatihan', function () {
        $mitra = auth()->user()->mitra;
        $kredit = $mitra?->kreditPelatihan()->with('potongan.order:id,kode_order,created_at')->first();
        // Potongan dari payroll tidak punya order: isi nomor slipnya. `jumlah` dibaca APK Mitra.
        $kredit?->potongan->each(function ($p) {
            $p->jumlah = $p->jumlah_potongan;
            if (!$p->order) $p->setRelation('order', collect(['kode_order' => $p->keterangan, 'created_at' => $p->created_at]));
        });
        return response()->json(['success'=>true,'data'=>$kredit]);
    });
    Route::get('jadwal-interview', function () {
        $mitra = auth()->user()->mitra;
        $jadwal = $mitra?->jadwalInterview()->with('interviewer:id,name')->orderBy('jadwal_at','desc')->get();
        return response()->json(['success'=>true,'data'=>$jadwal]);
    });
});

// ── PUBLIC: Register Mitra (dari Apps Mitra) ─────────────────────────────────
Route::post('/auth/mitra/register', [MitraRegisterController::class, 'register']);

// Public register mitra
Route::post('/auth/mitra/register', [\App\Http\Controllers\Auth\MitraRegisterController::class, 'register']);

// Public routes untuk form register mitra
Route::get('/public/lembaga', function() {
    $data = \App\Models\Lembaga::where('status','aktif')
        ->select('id','nama','tipe','kota')
        ->orderBy('nama')->get();
    return response()->json(['success'=>true,'data'=>$data]);
});

Route::get('/public/mitra-list', function() {
    $data = \App\Models\Mitra::where('status_rekrutmen','verified')
        ->whereNotIn('status',['inactive','keluar'])
        ->select('id','nama_lengkap','kota')
        ->orderBy('nama_lengkap')->get();
    return response()->json(['success'=>true,'data'=>$data]);
});

// Set fee referral manual (rekrutmen/finance)
Route::middleware(['auth:sanctum','internal','role:manajemen,rekrutmen,finance'])->put('internal/referral/{id}/set-fee', function(\Illuminate\Http\Request $req, $id) {
    $req->validate(['fee_amount'=>'required|numeric|min:0']);
    $ref = \App\Models\MitraReferral::findOrFail($id);
    $ref->update(['fee_amount'=>$req->fee_amount]);
    return response()->json(['success'=>true,'data'=>$ref]);
});

// Mitra: fee referral saya
Route::middleware(['auth:sanctum','role:mitra'])->get('/mitra/fee-saya', function() {
    $mitra = auth()->user()->mitra;
    if (!$mitra) return response()->json(['success'=>false,'message'=>'Mitra not found'],404);

    $feeReferrer = \App\Models\MitraReferral::where('referrer_mitra_id', $mitra->id)
        ->with('mitra:id,nama_lengkap,foto_url')
        ->get();

    return response()->json([
        'success'       => true,
        'referral'      => $mitra->referral,
        'fee_referrer'  => $feeReferrer,
        'total_pending' => $feeReferrer->where('fee_status','pending')->sum('fee_amount'),
        'total_paid'    => $feeReferrer->where('fee_status','paid')->sum('fee_amount'),
    ]);
});

// ── TRAINING: Checklist Materi ────────────────────────────────────────────────
Route::middleware(['auth:sanctum','internal','role:manajemen,training_center'])->prefix('internal/training')->group(function() {
    Route::get('/materi',                           [\App\Http\Controllers\Internal\TrainingController::class, 'materiList']);
    Route::get('/mitra/{id}/progress',              [\App\Http\Controllers\Internal\TrainingController::class, 'mitraProgress']);
    Route::post('/mitra/{id}/checklist/{materiId}', [\App\Http\Controllers\Internal\TrainingController::class, 'toggleChecklist']);
});

// ── MITRA: Progress pelatihan ─────────────────────────────────────────────────
Route::middleware(['auth:sanctum','role:mitra'])->get('/mitra/pelatihan-saya', function() {
    $mitra = auth()->user()->mitra;
    if (!$mitra) return response()->json(['success'=>false],404);

    // Filter kategori materi sesuai tipe_pekerjaan mitra -- kolom asli `mitra.tipe_pekerjaan`
    // (dulu di-encode di blob `pengalaman`, sudah dipindah, lihat migration
    // split_pengalaman_blob_fields_on_mitra + TrainingController::isMitraPhc()). CG-only mitra
    // cuma lihat/dinilai materi Dasar; PHC lihat/dinilai Dasar+PHC.
    // aturan CG / BS / PHC -> Mitra::kategoriTraining()
    $relevantKat = \App\Models\Mitra::kategoriTraining($mitra);
    $isPhc = in_array('PHC', $relevantKat, true);

    $materi  = \App\Models\TrainingMateri::whereRaw('is_active = true')
        ->whereIn('kategori', $relevantKat)->orderBy('kategori')->orderByRaw("CAST(NULLIF(regexp_replace(urutan::text, '[^0-9]', '', 'g'), '') AS INTEGER) NULLS LAST")->get();
    $checks  = \App\Models\TrainingChecklist::where('mitra_id',$mitra->id)
        ->whereHas('materi', fn($q) => $q->whereIn('kategori', $relevantKat)->whereRaw('is_active = true')) // materi nonaktif (dihapus dari daftar) tidak dihitung
        ->get()->keyBy('materi_id');
    // materi induk tercentang otomatis kalau semua sub-nya tercentang (TrainingMateri::pohon)
    $pohon = \App\Models\TrainingMateri::pohon($materi, $checks->keys()->all());
    $induk = array_flip($pohon['induk']);
    $checks = $checks->only($pohon['daun']);
    $total   = count($pohon['daun']);
    $selesai = $checks->count();
    $nilaiRata = $checks->count() > 0 ? round($checks->avg('rating'), 2) : 0;

    $byKat = $materi->groupBy('kategori')->map(function($items, $kat) use ($checks, $pohon, $induk) {
        $daun = $items->reject(fn($m) => isset($induk[$m->id]));
        $checkedItems = $daun->filter(fn($m)=>$checks->has($m->id));
        $selesai = $checkedItems->count();
        $avgRating = $checkedItems->count() > 0
            ? round($checkedItems->avg(fn($m)=>$checks->get($m->id)->rating ?? 0), 2)
            : 0;
        return [
            'kategori' => $kat,
            'total'    => $daun->count(),
            'selesai'  => $selesai,
            'persen'   => $daun->count()>0 ? round($selesai/$daun->count()*100) : 0,
            'rating_rata' => $avgRating,
            'materi'   => $items->map(fn($m)=>[
                'id' => $m->id, 'kode' => $m->kode, 'nama' => $m->nama,
                'parent_kode' => $m->parent_kode,
                'is_induk' => isset($induk[$m->id]),
                'checked' => $pohon['checked'][$m->id],
                'rating' => $checks->get($m->id)?->rating ?? 0,
                'tanggal_dapat' => $checks->get($m->id)?->tanggal_dapat?->format('Y-m-d'),
                'pengajar' => $checks->get($m->id)?->pengajar,
            ])->values(),
        ];
    })->values();

    $sertifikat = \DB::table('sertifikat_mitra')->where('mitra_id', $mitra->id)->first();

    return response()->json([
        'success' => true,
        'total' => $total, 'selesai' => $selesai,
        'persen' => $total>0 ? round($selesai/$total*100) : 0,
        'nilai_rata' => $nilaiRata,
        'status_lulus' => $mitra->status_lulus ?? 'training',
        'sertifikat' => $sertifikat,
        'by_kategori' => $byKat,
    ]);
});

// ── MGA PUBLIC ────────────────────────────────────────────────────────────────
Route::prefix('mga')->group(function() {
    Route::get('/settings', [InternalMgaController::class, 'getSettings']);
    Route::get('/artikel', [InternalMgaController::class, 'artikelIndex']);
    Route::get('/artikel/{slug}', function($slug) {
        \App\Support\ArtikelScheduler::publishDue();
        $a = \DB::table('mga_artikel')->where('slug',$slug)->where('status','published')->where('published_at','<=', now())->first();
        return $a ? response()->json(['success'=>true,'data'=>$a]) : response()->json(['success'=>false],404);
    });
    Route::get('/galeri', [InternalMgaController::class, 'galeriIndex']);
    Route::get('/program', [InternalMgaController::class, 'programIndex']);
    Route::get('/testimoni', [InternalMgaController::class, 'testimoniIndex']);
});

// ── MGA INTERNAL CMS ─────────────────────────────────────────────────────────
Route::middleware(['auth:sanctum','internal','role:manajemen,marketing'])->prefix('internal/mga')->group(function() {
    Route::get('/settings',         [InternalMgaController::class, 'getSettings']);
    Route::post('/settings',        [InternalMgaController::class, 'updateSettings']);
    Route::get('/artikel',          [InternalMgaController::class, 'artikelIndex']);
    Route::post('/artikel',         [InternalMgaController::class, 'artikelStore']);
    Route::put('/artikel/{id}',     [InternalMgaController::class, 'artikelUpdate']);
    Route::delete('/artikel/{id}',  [InternalMgaController::class, 'artikelDestroy']);
    Route::get('/galeri',           [InternalMgaController::class, 'galeriIndex']);
    Route::post('/galeri',          [InternalMgaController::class, 'galeriStore']);
    Route::put('/galeri/{id}',      [InternalMgaController::class, 'galeriUpdate']);
    Route::delete('/galeri/{id}',   [InternalMgaController::class, 'galeriDestroy']);
    Route::get('/program',          [InternalMgaController::class, 'programIndex']);
    Route::post('/program',         [InternalMgaController::class, 'programStore']);
    Route::put('/program/{id}',     [InternalMgaController::class, 'programUpdate']);
    Route::delete('/program/{id}',  [InternalMgaController::class, 'programDestroy']);
    Route::get('/testimoni',        [InternalMgaController::class, 'testimoniIndex']);
    Route::post('/testimoni',       [InternalMgaController::class, 'testimoniStore']);
    Route::put('/testimoni/{id}',   [InternalMgaController::class, 'testimoniUpdate']);
    Route::delete('/testimoni/{id}',[InternalMgaController::class, 'testimoniDestroy']);
});

// ── MITRA: Kasbon ─────────────────────────────────────────────────────────────
Route::middleware(['auth:sanctum','role:mitra'])->get('/mitra/kasbon', function() {
    $mitra = auth()->user()->mitra;
    if (!$mitra) return response()->json(['success'=>false,'message'=>'Mitra not found'],404);
    $kasbon = \DB::table('mitra_kasbon')
        ->where('mitra_id', $mitra->id)
        ->orderBy('created_at','desc')
        ->get();
    return response()->json(['success'=>true,'data'=>$kasbon]);
});

Route::middleware(['auth:sanctum','role:mitra'])->post('/mitra/kasbon', function(\Illuminate\Http\Request $request) {
    $request->validate(['jumlah'=>'required|numeric|min:10000','keperluan'=>'required|string|max:255']);
    $mitra = auth()->user()->mitra;
    if (!$mitra) return response()->json(['success'=>false,'message'=>'Mitra not found'],404);
    $id = \DB::table('mitra_kasbon')->insertGetId([
        'mitra_id'  => $mitra->id,
        'jumlah'    => $request->jumlah,
        'keperluan' => $request->keperluan,
        'status'    => 'pending',
        'created_at'=> now(),
        'updated_at'=> now(),
    ]);
    // Notif ke staff yg berwenang approve kasbon (sebelumnya tidak ada notif sama sekali)
    try {
        \App\Services\NotifikasiService::sendToRoles(
            ['manajemen', 'finance'],
            'kasbon',
            'Pengajuan Kasbon Baru 💸',
            ($mitra->nama_lengkap ?? 'Mitra') . ' mengajukan kasbon Rp ' . number_format((float) $request->jumlah, 0, ',', '.') . ' (' . $request->keperluan . '). Perlu persetujuan.',
            ['related_type' => 'kasbon', 'related_id' => $id]
        );
    } catch (\Throwable $e) { \Log::warning('Notif kasbon gagal: ' . $e->getMessage()); }
    return response()->json(['success'=>true,'data'=>\DB::table('mitra_kasbon')->find($id)],201);
});

// ── PUSH NOTIFICATION ─────────────────────────────────────────────────────────
// Simpan expo push token (mitra & klien)
Route::middleware('auth:sanctum')->post('/push-token', [NotifikasiController::class, 'saveExpoPushToken']);

// Broadcast ke semua mitra (internal only)
Route::middleware(['auth:sanctum','internal','role:manajemen'])->post('/internal/push/broadcast', [NotifikasiController::class, 'broadcastToMitra']);

// Broadcasting authentication untuk private channel (Pusher)
Route::middleware('auth:sanctum')->post('/broadcasting/auth', function (\Illuminate\Http\Request $request) {
    return \Illuminate\Support\Facades\Broadcast::auth($request);
});

