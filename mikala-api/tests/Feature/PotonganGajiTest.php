<?php

namespace Tests\Feature;

use App\Http\Controllers\Internal\FinanceController;
use App\Models\{Cuti, JurnalKeuangan, Lead, Mitra, MitraKreditPelatihan, MitraKreditPotongan, Payroll, User};
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{DB, Schema};
use Tests\TestCase;

/** Kasbon & kredit pelatihan tidak boleh terpotong dobel, minus, atau lunas tanpa dipotong. */
class PotonganGajiTest extends TestCase
{
    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();
        // Selalu database sementara, jangan pernah menyentuh database di .env
        config(['app.timezone' => 'UTC', 'database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());

        $uang = ['jumlah_hari_kerja', 'tarif_per_hari', 'gaji_pokok', 'hari_cuti', 'rate_cuti', 'uang_cuti', 'bonus', 'potongan',
            'potongan_kasbon', 'potongan_kredit', 'adjustment', 'total', 'jumlah_hari', 'jumlah', 'honor_mitra', 'management_fee',
            'total_biaya', 'total_terbayar', 'sisa_tagihan', 'cicilan_per_job'];
        foreach ([User::class, Mitra::class, Lead::class, Payroll::class, Cuti::class, MitraKreditPelatihan::class, JurnalKeuangan::class] as $m) {
            $o = new $m;
            Schema::create($o->getTable(), function (Blueprint $t) use ($o, $uang) {
                $t->id();
                foreach ($o->getFillable() as $k) in_array($k, $uang) ? $t->decimal($k, 15, 2)->nullable() : $t->text($k)->nullable();
                $t->timestamps();
                $t->softDeletes();
            });
        }
        Schema::create('payroll_settings', function (Blueprint $t) { $t->id(); $t->text('key'); $t->text('value'); });
        Schema::create('orders', fn (Blueprint $t) => $t->id());
        (require database_path('migrations/2026_05_19_000003_create_mitra_kredit_potongan_table.php'))->up();
        (require database_path('migrations/2026_09_28_120200_add_admin_columns_to_mitra_kasbon.php'))->up();
        (require database_path('migrations/2026_12_29_000001_potongan_kasbon_kredit_sebagian.php'))->up();
    }

    private function mitra(): Mitra
    {
        $m = Mitra::create(['nama_lengkap' => 'M' . ++$this->n, 'status' => 'on_job']);
        $this->deal($m);
        return $m;
    }

    private function deal(Mitra $m, array $x = []): Lead
    {
        return Lead::create($x + ['nomor' => 'L' . ++$this->n, 'mitra_id' => $m->id, 'status' => Lead::STATUS_DEAL,
            'deal_at' => '2026-01-01', 'honor_mitra' => 3000000, 'management_fee' => 0]);
    }

    private function kasbon(Mitra $m, $jumlah)
    {
        DB::table('mitra_kasbon')->insert(['mitra_id' => $m->id, 'jumlah' => $jumlah, 'status' => 'approved']);
    }

    private function kredit(Mitra $m, $total, $cicilan): MitraKreditPelatihan
    {
        return MitraKreditPelatihan::create(['mitra_id' => $m->id, 'total_biaya' => $total, 'total_terbayar' => 0,
            'sisa_tagihan' => $total, 'cicilan_per_job' => $cicilan, 'status' => 'active']);
    }

    private function generate($periode, $bagian)
    {
        $r = app(FinanceController::class)->generatePayroll(new Request(compact('periode', 'bagian')));
        $this->assertSame(201, $r->status(), $r->getContent());
    }

    private function bayar(Payroll $p): int
    {
        $f = app(FinanceController::class);
        if ($p->fresh()->status === 'draft') $f->approvePayroll($p->id);
        return $f->markPaid($p->id)->status();
    }

    private function popup(Payroll $p, $status): int
    {
        $r = new Request(['status' => $status]);
        $r->setUserResolver(fn () => User::firstOrCreate(['email' => 'f@x.id']));
        return app(FinanceController::class)->updateStatusPayroll($r, $p->id)->status();
    }

    private function slip(Mitra $m) { return Payroll::where('mitra_id', $m->id)->orderBy('id')->get(); }
    private function dipotong(Mitra $m, $jenis = 'kasbon') { return (float) $this->slip($m)->sum("potongan_$jenis"); }
    private function statusKasbon(Mitra $m) { return DB::table('mitra_kasbon')->where('mitra_id', $m->id)->orderBy('id')->pluck('status')->all(); }

    public function test_dua_periode_digenerate_sebelum_dibayar_dipotong_sekali()
    {
        $m = $this->mitra(); $this->kasbon($m, 500000); $k = $this->kredit($m, 500000, 400000);
        $this->generate('2026-06', '15'); $this->generate('2026-06', '30'); $this->generate('2026-06', '15');
        $this->assertEquals(500000, $this->dipotong($m));
        $this->assertEquals(500000, $this->dipotong($m, 'kredit'));
        foreach ($this->slip($m) as $p) $this->assertSame(200, $this->bayar($p));
        $this->assertSame(['paid'], $this->statusKasbon($m));
        $k->refresh();
        $this->assertSame('lunas', $k->status);
        $this->assertNotNull($k->lunas_at);
        $this->assertEquals(500000, $k->total_terbayar);
        $this->assertEquals([400000, 100000], $k->potongan->map(fn ($p) => (float) $p->jumlah_potongan)->all());
        $this->assertEquals([100000, 0], $k->potongan->map(fn ($p) => (float) $p->sisa_setelah_potong)->all());
    }

    public function test_dua_deal_satu_periode_dipotong_sekali()
    {
        $m = $this->mitra(); $this->deal($m, ['status' => Lead::STATUS_STOP, 'deal_at' => '2026-05-01', 'stop_at' => '2026-06-05']);
        $this->kasbon($m, 500000);
        $this->generate('2026-06', '15');
        $this->assertCount(2, $this->slip($m));
        $this->assertEquals(500000, $this->dipotong($m));
    }

    public function test_kasbon_baru_setelah_slip_dibuat_tetap_belum_lunas()
    {
        $m = $this->mitra(); $this->kasbon($m, 200000);
        $this->generate('2026-06', '15');
        $this->kasbon($m, 700000);
        $this->bayar($this->slip($m)[0]);
        $this->assertSame(['paid', 'approved'], $this->statusKasbon($m));
        $this->generate('2026-06', '30');
        $this->assertEquals(900000, $this->dipotong($m));
    }

    public function test_kasbon_lebih_besar_dari_gaji_dicicil_tanpa_minus()
    {
        $m = $this->mitra(); $this->kasbon($m, 2000000); $this->kredit($m, 1000000, 400000);
        $this->generate('2026-06', '15');
        $p = $this->slip($m)[0];
        $this->assertEquals([1500000, 0, 0], [(float) $p->potongan_kasbon, (float) $p->potongan_kredit, (float) $p->total]);
        $this->bayar($p);
        $this->assertSame(['approved'], $this->statusKasbon($m));
        $this->generate('2026-06', '30');
        $p = $this->slip($m)[1];
        $this->assertEquals([500000, 400000, 600000], [(float) $p->potongan_kasbon, (float) $p->potongan_kredit, (float) $p->total]);
        $this->bayar($p);
        $this->assertSame(['paid'], $this->statusKasbon($m));
    }

    public function test_tombol_dibayar_di_popup_ikut_mencatat_potongan_sekali()
    {
        $m = $this->mitra(); $this->kasbon($m, 500000); $k = $this->kredit($m, 1000000, 400000);
        $this->generate('2026-06', '15');
        $p = $this->slip($m)[0];
        $this->assertSame(200, $this->popup($p, 'paid'));
        $this->assertSame(422, $this->popup($p, 'paid'));
        $this->assertSame(422, $this->popup($p, 'cancelled'));
        $this->assertSame(['paid'], $this->statusKasbon($m));
        $this->assertEquals(400000, $k->fresh()->total_terbayar);
        $this->assertSame(1, JurnalKeuangan::count());
    }

    public function test_slip_lama_yang_dobel_ditolak_lalu_bisa_dihitung_ulang()
    {
        $m = $this->mitra(); $this->kasbon($m, 500000);
        $this->generate('2026-06', '15'); $this->generate('2026-06', '30');
        // Kondisi sebelum perbaikan: dua slip approved, dua-duanya memotong penuh
        Payroll::where('mitra_id', $m->id)->update(['status' => 'approved', 'potongan_kasbon' => 500000, 'potongan' => 500000, 'total' => 1000000]);
        [$a, $b] = $this->slip($m);
        $this->assertSame(200, $this->bayar($a));
        $this->assertSame(422, $this->bayar($b));
        $this->assertSame('approved', $b->fresh()->status);
        $this->assertSame(200, $this->popup($b, 'pending'));
        $this->generate('2026-06', '30');
        $this->assertSame('draft', $b->fresh()->status);
        $this->assertEquals([0, 1500000], [(float) $b->fresh()->potongan_kasbon, (float) $b->fresh()->total]);
        $this->assertSame(200, $this->bayar($b));
    }

    public function test_potongan_manual_boleh_dikecilkan_tapi_tidak_melebihi_sisa()
    {
        $m = $this->mitra(); $this->kasbon($m, 500000);
        $this->generate('2026-06', '15');
        $p = $this->slip($m)[0];
        $ubah = fn ($x) => app(FinanceController::class)->adjustPayroll(new Request($x), $p->id)->status();
        $this->assertSame(422, $ubah(['potongan_kasbon' => 600000]));
        $this->assertSame(422, $ubah(['jumlah_hari_kerja' => 2]));
        $this->assertSame(200, $ubah(['potongan_kasbon' => 100000]));
        $this->bayar($p);
        $this->assertSame(['approved'], $this->statusKasbon($m));
        $this->assertEquals(100000, DB::table('mitra_kasbon')->where('mitra_id', $m->id)->value('terpotong'));
        $this->generate('2026-06', '30');
        $this->assertEquals(500000, $this->dipotong($m));
    }

    public function test_draft_deal_yang_dibatalkan_tidak_menahan_potongan()
    {
        $m = $this->mitra(); $this->kasbon($m, 500000);
        $lama = Lead::where('mitra_id', $m->id)->first();
        $this->generate('2026-06', '15');
        $lama->update(['deal_at' => '2026-07-01']);
        $this->deal($m);
        $this->generate('2026-06', '15');
        $this->assertCount(1, $this->slip($m));
        $this->assertEquals(500000, $this->dipotong($m));
    }

    public function test_hari_kerja_per_tanggal_wib()
    {
        // [deal_at, stop_at, periode, bagian, hari] -- jam di database = UTC
        foreach ([
            ['2026-01-01', null, '2026-06', '15', 15],
            ['2026-01-01', null, '2026-06', '30', 15],
            ['2026-01-01', null, '2026-07', '30', 16],
            ['2026-01-01', null, '2026-02', '30', 13],
            ['2026-06-10 14:00:00', null, '2026-06', '15', 6],
            ['2026-06-15 09:00:00', null, '2026-06', '15', 1],
            ['2026-06-09 20:00:00', null, '2026-06', '15', 6],                  // 10 Juni 03.00 WIB
            ['2026-06-15 20:00:00', null, '2026-06', '15', null],               // 16 Juni WIB: belum mulai
            ['2026-01-01', '2026-06-20 08:00:00', '2026-06', '30', 5],
            ['2026-01-01', '2026-06-15 20:00:00', '2026-06', '30', 1],          // 16 Juni 03.00 WIB
            ['2026-01-01', '2026-06-15 08:00:00', '2026-06', '30', null],
        ] as $i => [$deal, $stop, $periode, $bagian, $hari]) {
            $m = Mitra::create(['nama_lengkap' => "H$i", 'status' => 'on_job']);
            $this->deal($m, ['deal_at' => $deal, 'stop_at' => $stop, 'status' => $stop ? Lead::STATUS_STOP : Lead::STATUS_DEAL]);
            $this->generate($periode, $bagian);
            $p = $this->slip($m)->first(fn ($p) => $p->periode_mulai->format('Y-m') === $periode && $p->periode_label === $bagian);
            $this->assertEquals($hari, $p?->jumlah_hari_kerja, "kasus $i");
            Lead::where('mitra_id', $m->id)->delete();
        }
        // Dua slip sebulan penuh = tepat satu bulan gaji
        $m = $this->mitra(); $this->generate('2026-06', '15'); $this->generate('2026-06', '30');
        $this->assertEquals(3000000, $this->slip($m)->sum('total'));
    }

    public function test_cek_slip_dibayar_menemukan_selisih_lama_tanpa_mengubah_data()
    {
        $slip = function (Mitra $m, $x = []) {
            return Payroll::create($x + ['payroll_number' => 'P' . ++$this->n, 'mitra_id' => $m->id, 'lead_id' => Lead::where('mitra_id', $m->id)->value('id'),
                'periode_mulai' => '2026-06-16', 'periode_selesai' => '2026-06-30', 'periode_label' => '30', 'jumlah_hari_kerja' => 15,
                'tarif_per_hari' => 100000, 'gaji_pokok' => 1500000, 'potongan_kasbon' => 0, 'potongan_kredit' => 0, 'status' => 'paid']);
        };
        $slip($this->mitra());                                                                    // M1 cocok
        $slip($this->mitra(), ['jumlah_hari_kerja' => 16, 'gaji_pokok' => 1600000]);              // bug +1 hari
        $slip($this->mitra(), ['jumlah_hari_kerja' => 10, 'gaji_pokok' => 1000000]);              // diedit
        $m = $this->mitra(); $this->kasbon($m, 500000); DB::table('mitra_kasbon')->update(['status' => 'paid']);
        $slip($m, ['potongan_kasbon' => 500000]); $slip($m, ['potongan_kasbon' => 500000]);       // dobel
        $m = $this->mitra(); DB::table('mitra_kasbon')->insert(['mitra_id' => $m->id, 'jumlah' => 700000, 'status' => 'paid']); // lunas tanpa dipotong
        $isi = fn () => json_encode([Payroll::all(), DB::table('mitra_kasbon')->get(), Lead::all()]);
        $sebelum = $isi();

        \Illuminate\Support\Facades\Artisan::call('payroll:cek-dibayar');
        $o = \Illuminate\Support\Facades\Artisan::output();
        $this->assertStringContainsString('Slip dibayar yang dicek: 5', $o);
        $this->assertStringContainsString('kelebihan Rp 100.000, kekurangan Rp 0', $o);
        $this->assertSame(1, substr_count($o, 'bug hitungan hari'));
        $this->assertSame(1, substr_count($o, 'cek manual'));
        $this->assertMatchesRegularExpression('/Kasbon.*Rp 1\.000\.000.*Rp 500\.000.*Rp 500\.000.*lebih dari/', $o);
        $this->assertMatchesRegularExpression('/Kasbon.*Rp 0.*Rp 700\.000.*-Rp 700\.000.*tanpa dipotong/', $o);
        $this->assertSame($sebelum, $isi());
    }

    public function test_riwayat_kredit_terbaca_apps_mitra()
    {
        $u = User::create(['name' => 'A', 'email' => 'a@x.id', 'role' => 'mitra']);
        $m = $this->mitra(); $m->update(['user_id' => $u->id]);
        $this->kredit($m, 1000000, 400000);
        Schema::table('orders', function (Blueprint $t) { $t->text('kode_order')->nullable(); $t->timestamps(); $t->softDeletes(); });
        Payroll::create(['payroll_number' => 'PAY-X', 'mitra_id' => $m->id, 'potongan_kredit' => 400000, 'total' => 1, 'status' => 'approved']);
        $m->update(['user_id' => null]); $this->bayar($this->slip($m)[0]); $m->update(['user_id' => $u->id]);
        \Laravel\Sanctum\Sanctum::actingAs($u);
        $p = $this->getJson('/api/mitra/kredit-pelatihan')->assertOk()->json('data.potongan.0');
        $this->assertEquals([400000, 'PAY-X'], [(float) $p['jumlah'], $p['order']['kode_order']]);
        $this->assertNotEmpty($p['order']['created_at']);
    }
}
