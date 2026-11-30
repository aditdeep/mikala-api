<?php

namespace App\Http\Controllers\Internal;

use App\Http\Controllers\Controller;
use App\Models\Mitra;
use App\Models\Training;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class TrainingController extends Controller
{
    /**
     * List mitra with training status
     */
    public function indexMitra(Request $request)
    {
        try {
            $query = Mitra::with(['user'])
                ->where('status', 'training');

            if ($request->has('training_status')) {
                $query->where('training_status', $request->training_status);
            }

            if ($request->has('search')) {
                $search = $request->search;
                $query->where(function($q) use ($search) {
                    $q->where('nama_lengkap', 'like', "%{$search}%")
                      ->orWhereHas('user', fn($u) => $u->where('name', 'like', "%{$search}%"));
                });
            }

            $mitra = $query->orderBy('nama_lengkap')->paginate($request->get('per_page', 20));
            $total = \App\Models\TrainingMateri::whereRaw('is_active = true')->count();

            $items = collect($mitra->items())->map(function($m) use ($total) {
                $selesai = \App\Models\TrainingChecklist::where('mitra_id', $m->id)->count();
                return array_merge($m->toArray(), [
                    'training_total'   => $total,
                    'training_selesai' => $selesai,
                    'training_persen'  => $total > 0 ? round($selesai / $total * 100) : 0,
                ]);
            });

            return response()->json([
                'success' => true,
                'data'    => $items,
                'pagination' => [
                    'total'        => $mitra->total(),
                    'per_page'     => $mitra->perPage(),
                    'current_page' => $mitra->currentPage(),
                    'last_page'    => $mitra->lastPage(),
                ],
            ], 200);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to retrieve mitra list: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Show training detail for mitra
     */
    public function showMitra($id)
    {
        try {
            $mitra = Mitra::with(['user'])->findOrFail($id);

            return response()->json([
                'success' => true,
                'data' => $mitra
            ], 200);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Mitra not found'
            ], 404);
        }
    }

    /**
     * Submit training checklist item
     */
    public function submitChecklist(Request $request, $id)
    {
        $request->validate([
            'checklist_item' => 'required|integer',
            'done' => 'required|boolean',
        ]);

        try {
            $training = Training::findOrFail($id);
            $checklist = $training->checklist ?? [];

            // Update specific checklist item
            if (isset($checklist[$request->checklist_item])) {
                $checklist[$request->checklist_item]['done'] = $request->done;
                if ($request->done) {
                    $checklist[$request->checklist_item]['completed_at'] = now()->toDateTimeString();
                }
            }

            $training->checklist = $checklist;
            $training->save();
            $training->updateChecklistProgress();

            // Auto-complete training if all checklist done
            $completed = collect($checklist)->where('done', true)->count();
            if ($completed === count($checklist) && $training->status !== 'completed') {
                $training->update([
                    'status' => 'completed',
                    'completed_at' => now(),
                ]);
                
                // Update mitra training status
                // FIX: sebelumnya diisi 'available' (bukan value valid utk training_status,
                // enum-nya pending/in_progress/completed/failed - lihat updateStatus() di bawah),
                // sehingga mitra yg selesai training lewat jalur checklist lama ini tidak pernah
                // muncul di tab "Selesai". Samakan dgn pola updateStatus().
                $training->mitra->training_status = 'completed';
                $training->mitra->training_completed_at = now();
                $training->mitra->status = 'available';
                $training->mitra->save();
            }

            return response()->json([
                'success' => true,
                'message' => 'Checklist updated successfully',
                'data' => $training
            ], 200);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to update checklist: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Submit training feedback
     */
    public function submitFeedback(Request $request, $id)
    {
        $request->validate([
            'score' => 'required|integer|min:0|max:100',
            'feedback' => 'required|string',
        ]);

        try {
            // $id adalah mitra_id, cari atau buat training record
            $mitra = \App\Models\Mitra::findOrFail($id);

            $training = Training::firstOrCreate(
                ['mitra_id' => $id],
                [
                    'tipe'         => 'initial',
                    'program_name' => 'Training Awal',
                    'status'       => 'in_progress',
                    'tanggal_mulai'=> now(),
                ]
            );

            $training->update([
                'score'       => $request->score,
                'feedback'    => $request->feedback,
                'rekomendasi' => $request->rekomendasi ?? 'lanjut',
            ]);

            // Update mitra training_score juga
            try { $mitra->update(['training_score' => $request->score]); } catch (\Exception $e) {}

            return response()->json([
                'success' => true,
                'message' => 'Feedback berhasil disimpan',
                'data'    => $training
            ], 200);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to submit feedback: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Update training status
     */
    public function updateStatus(Request $request, $id)
    {
        $request->validate([
            'training_status' => 'required|in:pending,in_progress,completed,failed',
        ]);

        try {
            $mitra = Mitra::with('user')->findOrFail($id);
            $mitra->training_status = $request->training_status;

            if ($request->training_status === 'completed') {
                $mitra->training_completed_at = now();
                $mitra->status = 'available';
            }

            $mitra->save();

            return response()->json([
                'success' => true,
                'message' => 'Status training berhasil diupdate',
                'data' => $mitra
            ], 200);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to update training status: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Create new training for mitra
     */
    public function store(Request $request)
    {
        $request->validate([
            'mitra_id' => 'required|exists:mitras,id',
            'tipe' => 'required|string',
            'program_name' => 'required|string',
            'deskripsi' => 'nullable|string',
            'tanggal_mulai' => 'required|date',
            'tanggal_selesai' => 'required|date|after:tanggal_mulai',
            'durasi_hari' => 'required|integer',
            'biaya' => 'required|numeric',
            'trainer_id' => 'nullable|exists:users,id',
        ]);

        try {
            $training = Training::create([
                'mitra_id' => $request->mitra_id,
                'tipe' => $request->tipe,
                'program_name' => $request->program_name,
                'deskripsi' => $request->deskripsi,
                'tanggal_mulai' => $request->tanggal_mulai,
                'tanggal_selesai' => $request->tanggal_selesai,
                'durasi_hari' => $request->durasi_hari,
                'biaya' => $request->biaya,
                'trainer_id' => $request->trainer_id,
                'status' => 'pending',
                'checklist' => [], // Default empty checklist
                'checklist_completed' => 0,
                'checklist_total' => 0,
            ]);

            return response()->json([
                'success' => true,
                'message' => 'Training created successfully',
                'data' => $training->load('mitra.user')
            ], 201);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to create training: ' . $e->getMessage()
            ], 500);
        }
    }

    // ========== REPORTS ==========


    /**
     * Report: General training summary
     */
    public function report(Request $request)
    {
        try {
            $total = Mitra::count();
            $byStatus = Mitra::selectRaw('training_status, count(*) as total')
                ->groupBy('training_status')
                ->pluck('total', 'training_status');

            return response()->json([
                'success' => true,
                'data' => [
                    'total' => $total,
                    'by_status' => $byStatus,
                ]
            ], 200);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Report: Available mitra count
     */
    public function reportAvailable(Request $request)
    {
        try {
            $available = Mitra::where('training_status', 'available')
                ->with('user')
                ->get();

            return response()->json([
                'success' => true,
                'data' => [
                    'total' => $available->count(),
                    'mitra' => $available
                ]
            ], 200);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to generate report: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Report: On-job mitra count
     */
    public function reportOnJob(Request $request)
    {
        try {
            $onJob = Mitra::where('status', 'on_job')->with('user')->get();

            return response()->json([
                'success' => true,
                'data' => [
                    'total' => $onJob->count(),
                    'mitra' => $onJob
                ]
            ], 200);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to generate report: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Report: Re-training mitra
     */
    public function reportReTraining(Request $request)
    {
        try {
            $reTraining = Mitra::where('training_status', 're-training')
                ->with('user')
                ->get();

            return response()->json([
                'success' => true,
                'data' => [
                    'total' => $reTraining->count(),
                    'mitra' => $reTraining
                ]
            ], 200);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to generate report: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * List training pricing
     */

    public function indexFeedback(Request $request)
    {
        try {
            $trainings = Training::with(['mitra.user'])
                ->whereNotNull('feedback')
                ->where('feedback', '!=', '')
                ->orderBy('updated_at', 'desc')
                ->get();
            return response()->json(['success' => true, 'data' => $trainings]);
        } catch (\Exception $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 500);
        }
    }

    public function indexPricing(Request $request)
    {
        try {
            $tipeLayanan = ['homecare_harian','homecare_live_in','medical_checkup','konsultasi','fisioterapi','perawatan_luka','vaksinasi','lainnya'];
            $pricing = collect($tipeLayanan)->map(function($t) {
                $perJam  = \App\Models\Setting::where('key', 'pricing_'.$t.'_per_jam')->first();
                $perHari = \App\Models\Setting::where('key', 'pricing_'.$t.'_per_hari')->first();
                return [
                    'id'             => $t,
                    'tipe_layanan'   => $t,
                    'harga_per_jam'  => $perJam  ? floatval($perJam->value)  : 0,
                    'harga_per_hari' => $perHari ? floatval($perHari->value) : 0,
                ];
            });

            return response()->json([
                'success' => true,
                'data' => $pricing
            ], 200);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to retrieve pricing: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Update training pricing (placeholder)
     */
    public function updatePricing(Request $request, $id)
    {
        $request->validate([
            'harga_per_jam'  => 'nullable|numeric|min:0',
            'harga_per_hari' => 'nullable|numeric|min:0',
            'biaya'          => 'nullable|numeric|min:0',
        ]);

        try {
            // Update setting per tipe layanan
            $tipe = $id;
            \App\Models\Setting::updateOrCreate(
                ['key' => 'pricing_'.$tipe.'_per_jam'],
                ['value' => $request->harga_per_jam ?? 0]
            );
            \App\Models\Setting::updateOrCreate(
                ['key' => 'pricing_'.$tipe.'_per_hari'],
                ['value' => $request->harga_per_hari ?? 0]
            );

            return response()->json([
                'success' => true,
                'message' => 'Pricing berhasil diupdate',
                'data'    => ['tipe_layanan' => $tipe, 'harga_per_jam' => $request->harga_per_jam, 'harga_per_hari' => $request->harga_per_hari]
            ], 200);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to update pricing: ' . $e->getMessage()
            ], 500);
        }
    }


    // ── Checklist Materi ──────────────────────────────────────────────────────
    public function materiList() {
        $materi = \App\Models\TrainingMateri::whereRaw('is_active = true')
            ->orderBy('kategori')->orderByRaw("CAST(NULLIF(regexp_replace(urutan::text, '[^0-9]', '', 'g'), '') AS INTEGER) NULLS LAST")->get(); // urutan bisa bertipe teks -> paksa urut angka
        return response()->json(['success'=>true,'data'=>$materi]);
    }

    // Aturan kategori materi per tipe pekerjaan ada di Mitra::kategoriTraining()
    // (dipakai juga oleh halaman Pelatihan di apps mitra, supaya selalu sama).
    private function isMitraPhc($mitra): bool
    {
        return in_array('PHC', \App\Models\Mitra::kategoriTraining($mitra), true);
    }

    private function relevantKategoriFor($mitra): array
    {
        return \App\Models\Mitra::kategoriTraining($mitra);
    }

    public function mitraProgress($mitraId)
    {
        $mitra = \DB::table('mitra')->find($mitraId);
        $isPhc = $this->isMitraPhc($mitra);
        $relevantKat = $this->relevantKategoriFor($mitra);

        $materi = \DB::table('training_materi')->whereRaw('is_active = true')
            ->whereIn('kategori', $relevantKat)->orderByRaw("CAST(NULLIF(regexp_replace(urutan::text, '[^0-9]', '', 'g'), '') AS INTEGER) NULLS LAST")->get();
        $checks = \App\Models\TrainingChecklist::where('mitra_id',$mitraId)
            ->whereHas('materi', fn($q) => $q->whereIn('kategori', $relevantKat)->whereRaw('is_active = true')) // materi nonaktif (dihapus dari daftar) tidak dihitung
            ->with('checker:id,name')->get()->keyBy('materi_id');

        // Materi induk (punya sub) tercentang otomatis kalau semua sub-nya tercentang; yg
        // dihitung progress & nilai hanya materi tanpa sub. Baris ceklis lama di materi induk diabaikan.
        $pohon = \App\Models\TrainingMateri::pohon($materi, $checks->keys()->all());
        $induk = array_flip($pohon['induk']);
        $checks = $checks->only($pohon['daun']);

        $total   = count($pohon['daun']);
        $selesai = $checks->count();
        $persen  = $total > 0 ? round(($selesai/$total)*100) : 0;
        $nilaiRata = $checks->count() > 0 ? round($checks->avg('rating'), 2) : 0;

        // CV cuma menampilkan materi besar (tanpa induk) yg sudah selesai -- materi besar yg
        // sub-nya belum keceklis semua tidak muncul.
        $cvMateri = $materi->filter(fn($m) => \App\Models\TrainingMateri::normKode($m->parent_kode) === '' && $pohon['checked'][$m->id])
            ->map(fn($m) => [
                'materi_id' => $m->id,
                'nama'      => $m->nama,
                'kategori'  => $m->kategori,
                'rating'    => $checks->get($m->id)?->rating,
            ])->values();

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
                    'kategori' => $m->kategori, 'parent_kode' => $m->parent_kode, 'urutan' => $m->urutan,
                    'is_induk' => isset($induk[$m->id]),
                    'checked' => $pohon['checked'][$m->id],
                    'rating' => $checks->get($m->id)?->rating ?? 0,
                    'tanggal_dapat' => $checks->get($m->id)?->tanggal_dapat?->format('Y-m-d'),
                    'pengajar' => $checks->get($m->id)?->pengajar,
                    'checked_by' => $checks->get($m->id)?->checker?->name,
                ])->values(),
            ];
        })->values();

        // Cek sertifikat
        $sertifikat = \DB::table('sertifikat_mitra')->where('mitra_id', $mitraId)->first();

        return response()->json([
            'success' => true,
            'total' => $total, 'selesai' => $selesai, 'persen' => $persen,
            'nilai_rata' => $nilaiRata,
            'status_lulus' => $mitra->status_lulus ?? 'training',
            'sertifikat' => $sertifikat,
            'by_kategori' => $byKat,
            'is_phc' => $isPhc,
            'cv_materi' => $cvMateri,
        ]);
    }

    public function toggleChecklist(\Illuminate\Http\Request $request, $mitraId, $materiId) {
        $mitra = \DB::table('mitra')->find($mitraId);
        $relevantKat = $this->relevantKategoriFor($mitra);

        $materiObj = \App\Models\TrainingMateri::find($materiId);
        if ($materiObj && !in_array($materiObj->kategori, $relevantKat)) {
            return response()->json([
                'success' => false,
                'message' => 'Materi kategori "'.$materiObj->kategori.'" tidak berlaku utk tipe pekerjaan mitra ini.',
            ], 422);
        }

        if ($materiObj) {
            $semua = \App\Models\TrainingMateri::whereRaw('is_active = true')->where('kategori', $materiObj->kategori)->get(['id','kode','kategori','parent_kode']);
            if (in_array($materiObj->id, \App\Models\TrainingMateri::pohon($semua, [])['induk'], true)) {
                return response()->json(['success' => false, 'message' => 'Materi besar tercentang otomatis kalau semua sub materinya sudah diceklis.'], 422);
            }
        }

        $existing = \App\Models\TrainingChecklist::where('mitra_id',$mitraId)->where('materi_id',$materiId)->first();
        if ($existing) {
            $existing->delete();
        } else {
            $request->validate(['tanggal_dapat'=>'required|date','pengajar'=>'required|string|max:100']);
            \App\Models\TrainingChecklist::create([
                'mitra_id'=>$mitraId,'materi_id'=>$materiId,
                'tanggal_dapat'=>$request->tanggal_dapat,'pengajar'=>$request->pengajar,
                'rating'=>$request->rating ?? 5,
                'catatan'=>$request->catatan,'checked_by'=>auth()->id(),'checked_at'=>now(),
            ]);
        }

        ['avg' => $avgRating, 'status_lulus' => $statusLulus, 'training_status' => $trainingStatus] = $this->hitungUlangStatus($mitraId);

        return response()->json([
            'success' => true,
            'nilai_rata' => $avgRating,
            'status_lulus' => $statusLulus,
            'training_status' => $trainingStatus,
        ]);
    }


    /**
     * Hitung ulang nilai rata2, status_lulus & training_status mitra dari checklist materi
     * yg relevan utk tipe pekerjaannya. Dipakai tiap ceklis berubah, dan oleh command
     * training:pisah-bs (jumlah materi per tipe berubah).
     */
    public function hitungUlangStatus($mitraId): array
    {
        // Recalculate rata-rata + status lulus -- hanya dari materi kategori yg relevan
        // buat mitra ini (CG-only mitra tidak boleh kena pengaruh materi PHC, dan sebaliknya).
        $relevantKat = $this->relevantKategoriFor(\DB::table('mitra')->find($mitraId));
        $checks = \App\Models\TrainingChecklist::where('mitra_id', $mitraId)
            ->whereHas('materi', fn($q) => $q->whereIn('kategori', $relevantKat)->whereRaw('is_active = true')) // materi nonaktif (dihapus dari daftar) tidak dihitung
            ->get();
        $materi = \App\Models\TrainingMateri::whereRaw('is_active = true')
            ->whereIn('kategori', $relevantKat)->get(['id','kode','kategori','parent_kode']);
        $daun = \App\Models\TrainingMateri::pohon($materi, [])['daun']; // materi induk tidak dihitung
        $checks = $checks->whereIn('materi_id', $daun);
        $avgRating = $checks->count() > 0 ? round($checks->avg('rating'), 2) : 0;
        $totalMateri = count($daun);

        $statusLulus = 'training';
        if ($checks->count() >= $totalMateri && $avgRating >= 4.5) $statusLulus = 'lulus';
        elseif ($checks->count() >= $totalMateri && $avgRating < 4.5) $statusLulus = 'tidak_lulus';

        // FIX (tab "Selesai" Training Center kosong): sebelumnya toggleChecklist tidak pernah
        // menyentuh kolom training_status sama sekali -- hanya status_lulus yg terupdate.
        // Padahal tab status di halaman Training pakai training_status (pending/in_progress/
        // completed/failed). Sinkronkan training_status di sini berdasar progress checklist
        // (dibatasi kategori materi yg relevan buat mitra ybs -- lihat relevantKategoriFor()).
        if ($checks->count() === 0) {
            $trainingStatus = 'pending';
        } elseif ($checks->count() < $totalMateri) {
            $trainingStatus = 'in_progress';
        } else {
            $trainingStatus = $avgRating >= 4.5 ? 'completed' : 'failed';
        }

        $updateData = [
            'nilai_rata' => $avgRating,
            'status_lulus' => $statusLulus,
            'training_status' => $trainingStatus,
            'updated_at' => now(),
        ];
        if ($trainingStatus === 'completed') {
            $updateData['training_completed_at'] = now();
            $updateData['status'] = 'available'; // samakan dgn updateStatus() manual
        }

        \DB::table('mitra')->where('id', $mitraId)->update($updateData);

        return ['avg' => $avgRating, 'status_lulus' => $statusLulus, 'training_status' => $trainingStatus];
    }

    public function terbitkanSertifikat(Request $request, $mitraId)
    {
        $mitra = \App\Models\Mitra::with('user')->find($mitraId);
        if (!$mitra) return response()->json(['success'=>false,'message'=>'Mitra not found'],404);
        if ($mitra->status_lulus !== 'lulus') {
            return response()->json(['success'=>false,'message'=>'Mitra belum lulus training'],400);
        }

        $exist = \DB::table('sertifikat_mitra')->where('mitra_id', $mitraId)->first();
        if ($exist) return response()->json(['success'=>true,'data'=>$exist,'message'=>'Sertifikat sudah ada']);

        // Generate nomor sertifikat format: tahun(2) + bulan(2) + tahunFull(4) + mitra_id(8 digit)
        $nomor = date('y') . date('m') . date('Y') . str_pad($mitraId, 8, '0', STR_PAD_LEFT);

        // Generate PDF
        try {
            $pdfUrl = $this->generateSertifikatPDF($mitra, $nomor);
        } catch (\Exception $e) {
            \Log::error('Generate PDF error: ' . $e->getMessage());
            $pdfUrl = null;
        }

        $id = \DB::table('sertifikat_mitra')->insertGetId([
            'mitra_id'         => $mitraId,
            'nomor_sertifikat' => $nomor,
            'nilai_rata'       => $mitra->nilai_rata,
            'tanggal_terbit'   => now()->toDateString(),
            'url_pdf'          => $pdfUrl,
            'issued_by'        => auth()->id(),
            'catatan'          => $request->catatan,
            'created_at'       => now(),
            'updated_at'       => now(),
        ]);


        // Notif realtime ke mitra: sertifikat terbit
        if ($mitra->user_id) {
            \App\Services\NotifikasiService::send(
                $mitra->user_id,
                'sertifikat',
                'Sertifikat Terbit 🎓',
                "Selamat! Anda telah lulus training. Sertifikat No. {$nomor} sudah diterbitkan dan bisa diunduh.",
                ['related_type' => 'sertifikat', 'related_id' => $id]
            );
        }
        return response()->json(['success'=>true,'data'=>\DB::table('sertifikat_mitra')->find($id)]);
    }

    private function generateSertifikatPDF($mitra, $nomor)
    {
        $namaMitra = $mitra->nama_lengkap ?? $mitra->user->name ?? 'Mitra';
        $bgUrl = 'https://res.cloudinary.com/djgtchmsx/image/upload/v1781023999/mikala/sertifikat/sertifikat_2_1781023056.pdf.png';

        // Download Niconne font
        $fontDir = storage_path('app/fonts');
        if (!is_dir($fontDir)) mkdir($fontDir, 0755, true);
        $ttfPath = $fontDir . '/Niconne.ttf';
        $niconneFont = null;

        if (!file_exists($ttfPath) || filesize($ttfPath) < 1000) {
            $sources = [
                'https://github.com/googlefonts/Niconne/raw/master/fonts/Niconne-Regular.ttf',
                'https://raw.githubusercontent.com/google/fonts/main/ofl/niconne/Niconne-Regular.ttf',
                'https://fonts.gstatic.com/s/niconne/v17/w8gaH2QvRug1_rTfrQut2F4OuOo.ttf',
            ];
            foreach ($sources as $url) {
                $ctx = stream_context_create(['http' => ['timeout' => 10, 'header' => 'User-Agent: Mozilla/5.0']]);
                $ttfContent = @file_get_contents($url, false, $ctx);
                if ($ttfContent && strlen($ttfContent) > 1000) {
                    file_put_contents($ttfPath, $ttfContent);
                    \Log::info('Niconne downloaded from: ' . $url);
                    break;
                }
            }
        }

        if (file_exists($ttfPath) && filesize($ttfPath) > 1000) {
            try {
                $niconneFont = \TCPDF_FONTS::addTTFfont($ttfPath, 'TrueTypeUnicode', '', 32);
                \Log::info('Niconne registered: ' . $niconneFont);
            } catch (\Exception $e) {
                \Log::warning('Niconne load failed: ' . $e->getMessage());
            }
        }

        // Download background
        $bgPath = storage_path('app/temp_bg_' . $mitra->id . '.png');
        file_put_contents($bgPath, file_get_contents($bgUrl));

        // Create PDF landscape A4
        $pdf = new \TCPDF('L', 'mm', 'A4', true, 'UTF-8', false);
        $pdf->SetCreator('Mikala Global Medika');
        $pdf->SetAuthor('MGM');
        $pdf->SetTitle('Sertifikat ' . $nomor);
        $pdf->setPrintHeader(false);
        $pdf->setPrintFooter(false);
        $pdf->SetAutoPageBreak(false);
        $pdf->SetMargins(0, 0, 0);
        $pdf->AddPage();

        // Background image
        $pdf->Image($bgPath, 0, 0, 297, 210, 'PNG', '', '', false, 300);

        // ┌──────────────────────────────────────────────────────────────────┐
        // │  POSISI TEXT — adjust di sini saja                                │
        // │  Page A4 landscape: width=297mm, height=210mm                     │
        // │  X offset: + ke kanan, - ke kiri  (0 = center exact)              │
        // │  Y absolute: 0 = paling atas, 210 = paling bawah                  │
        // └──────────────────────────────────────────────────────────────────┘
        $nomorOffsetX = -3.5;   // geser horizontal nomor sertifikat
        $nomorY       = 77;   // posisi vertikal nomor sertifikat
        $namaOffsetX  = -3.5;   // geser horizontal nama mitra
        $namaY        = 93;   // posisi vertikal nama mitra
        $namaFontSize = 60;   // ukuran font nama mitra

        // Nomor sertifikat — auto center + offset
        $nomorText = 'No : ' . $nomor;
        $pdf->SetFont('helvetica', '', 14);
        $pdf->SetTextColor(50, 50, 50);
        $textWidth = $pdf->GetStringWidth($nomorText);
        $pdf->Text((297 - $textWidth) / 2 + $nomorOffsetX, $nomorY, $nomorText);

        // Nama mitra — Niconne cursive + auto center + offset
        if ($niconneFont) {
            $pdf->SetFont($niconneFont, '', $namaFontSize);
        } else {
            $pdf->SetFont('helvetica', 'BI', 48);
        }
        $pdf->SetTextColor(30, 58, 138);
        $nameWidth = $pdf->GetStringWidth($namaMitra);
        $pdf->Text((297 - $nameWidth) / 2 + $namaOffsetX, $namaY, $namaMitra);

        $pdfContent = $pdf->Output('', 'S');
        @unlink($bgPath);

        // Upload to Cloudinary
        return $this->uploadToCloudinary($pdfContent, 'sertifikat_' . $mitra->id . '_' . time());
    }

    private function uploadToCloudinary($pdfContent, $filename)
    {
        $cloudName = 'djgtchmsx';
        $apiKey = '783424446124453';
        $apiSecret = env('CLOUDINARY_API_SECRET', '');
        $timestamp = time();

        $folder = 'mikala/sertifikat';
        $publicId = $filename;

        // Generate signature
        $paramsToSign = "folder={$folder}&public_id={$publicId}&timestamp={$timestamp}";
        $signature = sha1($paramsToSign . $apiSecret);

        $tmpFile = storage_path('app/temp_pdf_' . time() . '.pdf');
        file_put_contents($tmpFile, $pdfContent);

        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, "https://api.cloudinary.com/v1_1/{$cloudName}/raw/upload");
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, [
            'file'      => new \CURLFile($tmpFile, 'application/pdf', $publicId . '.pdf'),
            'api_key'   => $apiKey,
            'timestamp' => $timestamp,
            'signature' => $signature,
            'folder'    => $folder,
            'public_id' => $publicId,
        ]);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        $response = curl_exec($ch);
        curl_close($ch);
        @unlink($tmpFile);

        $data = json_decode($response, true);
        return $data['secure_url'] ?? null;
    }
    
}
