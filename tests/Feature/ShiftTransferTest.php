<?php

namespace Tests\Feature;

use App\Models\PayrollRun;
use App\Models\Shift;
use App\Models\User;
use App\Services\ShiftTransferService;
use App\Support\XlsxWriter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Ekspor/impor jadwal shift: aturan sama dengan form Buat Jadwal, pratinjau dulu baru simpan.
 */
class ShiftTransferTest extends TestCase
{
    use RefreshDatabase;

    private $branch;

    private $other;

    private User $vanessa;

    private User $fikri;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-30 09:00:00');
        $this->branch = $this->createBranch(['code' => 'MK', 'name' => 'Muara Karang']);
        $this->other = $this->createBranch(['code' => 'GG', 'name' => 'Green Garden']);
        $this->vanessa = $this->createUser(['name' => 'Vanessa', 'email' => 'vanessa@example.test', 'username' => 'vanessa', 'branch_id' => $this->branch->id]);
        $this->fikri = $this->createUser(['name' => 'Fikri', 'email' => 'fikri@example.test', 'branch_id' => $this->other->id]);
    }

    private function upload(array $rows, string $type = 'xlsx'): UploadedFile
    {
        if ($type === 'csv') {
            return UploadedFile::fake()->createWithContent('jadwal.csv', ShiftTransferService::csv($rows));
        }

        return UploadedFile::fake()->createWithContent('jadwal.xlsx', XlsxWriter::build('Jadwal', $rows));
    }

    public function test_export_xlsx_and_csv_follow_filters_and_branch_scope(): void
    {
        $this->createShift($this->vanessa, $this->branch, ['start_at' => '2027-01-05 08:00:00', 'end_at' => '2027-01-05 16:00:00']);
        $this->createShift($this->fikri, $this->other, ['start_at' => '2027-01-05 10:00:00', 'end_at' => '2027-01-05 18:00:00']);

        $this->actingAsAdmin();
        $res = $this->get('/shifts/export?format=csv&date_from=2027-01-01&date_to=2027-01-31')->assertOk();
        $csv = $res->getContent();
        $this->assertStringContainsString('Tanggal,"Jam Mulai","Jam Selesai"', $csv);
        $this->assertStringContainsString('2027-01-05,08:00,16:00,vanessa@example.test,MK,Vanessa', $csv);
        $this->assertStringContainsString('fikri@example.test,GG', $csv);
        $this->get('/shifts/export?date_from=2027-01-01&date_to=2027-01-31')->assertOk()
            ->assertHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');

        // Manajer Muara Karang hanya mendapat shift cabangnya dan tidak bisa meminta cabang lain.
        $this->actingAsManager($this->branch);
        $csv = $this->get('/shifts/export?format=csv&date_from=2027-01-01&date_to=2027-01-31')->assertOk()->getContent();
        $this->assertStringContainsString('vanessa@example.test', $csv);
        $this->assertStringNotContainsString('fikri@example.test', $csv);
        $this->get("/shifts/export?branch_id={$this->other->id}")->assertForbidden();

        $this->actingAsEmployee($this->branch);
        $this->get('/shifts/export')->assertForbidden();
        $this->get('/shifts/import')->assertForbidden();
    }

    public function test_preview_reports_each_row_and_commit_saves_only_valid_rows(): void
    {
        $this->createShift($this->vanessa, $this->branch, ['start_at' => '2027-01-06 08:00:00', 'end_at' => '2027-01-06 16:00:00']);
        $this->actingAsAdmin();
        $rows = [
            ['Tanggal', 'Jam Mulai', 'Jam Selesai', 'Email/Username Karyawan', 'Kode Cabang'],
            ['# contoh, diabaikan', '', '', '', ''],
            ['2027-01-05', '08:00', '16:00', 'vanessa@example.test', ''],      // ok, cabang karyawan
            ['06/01/2027', '08:00', '16:00', '@vanessa', 'MK'],              // sama persis -> dilewati
            ['2027-01-07', '22:00', '06:00', 'fikri@example.test', 'GG'],     // shift malam ok
            ['2027-01-07', '23:00', '05:00', 'fikri@example.test', 'GG'],     // tabrakan dengan baris di atas
            ['2027-01-08', '08:00', '16:00', 'tidakada@example.test', 'MK'],  // karyawan tidak ada
            ['2027-01-08', '08:00', '16:00', 'vanessa@example.test', 'XX'],   // cabang tidak ada
            ['31-02-2027', '08:00', '16:00', 'vanessa@example.test', 'MK'],   // tanggal salah
            ['46396', '0.3333333333', '0.6666666667', 'vanessa@example.test', 'MK'], // format angka Excel = 2027-01-09 08:00-16:00
        ];
        $view = $this->post('/shifts/import/preview', ['file' => $this->upload($rows)])->assertOk()
            ->assertSee('3 siap disimpan')->assertSee('1 dilewati')->assertSee('4 bermasalah')
            ->assertSee('Shift yang sama sudah ada')->assertSee('Bertumpang tindih dengan baris lain di file ini')
            ->assertSee('tidak ditemukan')->assertSee('Tanggal tidak dikenali');
        $this->assertSame(1, Shift::count(), 'Pratinjau tidak boleh menyimpan.');

        $this->post('/shifts/import/commit', ['auto_approve' => '1'])->assertRedirect(route('shifts'))->assertSessionHas('ok', fn ($m) => str_starts_with($m, '3 jadwal shift berhasil diimpor.'));
        $this->assertSame(4, Shift::count());
        $night = Shift::where('user_id', $this->fikri->id)->firstOrFail();
        $this->assertSame('2027-01-07 22:00:00', $night->start_at->toDateTimeString());
        $this->assertSame('2027-01-08 06:00:00', $night->end_at->toDateTimeString());
        $this->assertSame('approved', $night->status);
        $this->assertTrue(Shift::where('user_id', $this->vanessa->id)->where('start_at', '2027-01-09 08:00:00')->exists());
        $this->assertTrue(DB::table('audit_logs')->where('subject_type', 'shift_import')->exists());

        // Sesi impor sudah dipakai: simpan ulang tidak membuat dobel.
        $this->post('/shifts/import/commit')->assertRedirect(route('shifts.import'));
        $this->assertSame(4, Shift::count());
    }

    public function test_manager_import_respects_branch_locked_period_and_resigned_employee(): void
    {
        PayrollRun::create(['branch_id' => $this->branch->id, 'month' => '2026-12', 'status' => 'locked']);
        $resigned = $this->createUser(['email' => 'keluar@example.test', 'branch_id' => $this->branch->id, 'ended_at' => '2027-01-01']);
        $this->actingAsManager($this->branch);
        $rows = [
            ['Tanggal', 'Jam Mulai', 'Jam Selesai', 'Email', 'Cabang'],
            ['2027-01-05', '08:00', '16:00', 'vanessa@example.test', 'MK'], // ok, dibuat sebagai draf
            ['2026-12-10', '08:00', '16:00', 'vanessa@example.test', 'MK'], // periode terkunci
            ['2027-01-05', '08:00', '16:00', 'fikri@example.test', 'GG'],   // cabang lain
            ['2027-01-05', '08:00', '16:00', 'keluar@example.test', 'MK'],  // sudah berhenti
        ];
        $this->post('/shifts/import/preview', ['file' => $this->upload($rows, 'csv')])->assertOk()
            ->assertSee('1 siap disimpan')->assertSee('Periode payroll sudah disetujui atau dikunci')
            ->assertSee('Anda tidak punya akses ke cabang GG')->assertDontSee('>Fikri<', false)
            ->assertSee('tidak aktif bekerja');

        $this->post('/shifts/import/commit', ['auto_approve' => '1'])->assertSessionHas('ok');
        $shift = Shift::where('user_id', $this->vanessa->id)->firstOrFail();
        $this->assertSame('draft', $shift->status, 'Manajer tidak bisa langsung menyetujui lewat impor.');
        $this->assertSame(0, Shift::where('user_id', $resigned->id)->count());
    }

    public function test_exported_file_can_be_reimported_and_missing_columns_are_explained(): void
    {
        $this->createShift($this->vanessa, $this->branch, ['start_at' => '2027-01-05 08:00:00', 'end_at' => '2027-01-05 16:00:00']);
        $this->actingAsAdmin();
        $bytes = $this->get('/shifts/export?date_from=2027-01-01&date_to=2027-01-31')->getContent();
        $this->post('/shifts/import/preview', ['file' => UploadedFile::fake()->createWithContent('ekspor.xlsx', $bytes)])->assertOk()
            ->assertSee('0 siap disimpan')->assertSee('1 dilewati');

        $this->from(route('shifts.import'))->post('/shifts/import/preview', ['file' => $this->upload([['Nama', 'Hari'], ['Vanessa', 'Senin']])])
            ->assertSessionHasErrors(['file' => 'Kolom wajib tidak ditemukan: Tanggal, Jam Mulai, Jam Selesai, Email/Username Karyawan. Pakai template dari tombol "Unduh Template".']);
        $this->get('/shifts/import/template')->assertOk();
        $this->get('/shifts')->assertOk()->assertSee('Ekspor')->assertSee('Impor');
    }

    public function test_time_and_date_parsers(): void
    {
        $this->assertSame('2027-01-05', ShiftTransferService::parseDate('05/01/2027'));
        $this->assertSame('2027-01-05', ShiftTransferService::parseDate('2027-01-05 00:00:00'));
        $this->assertNull(ShiftTransferService::parseDate('2027-13-01'));
        $this->assertSame('07:30', ShiftTransferService::parseTime('7.30'));
        $this->assertSame('08:00', ShiftTransferService::parseTime('8'));
        $this->assertSame('22:00', ShiftTransferService::parseTime('0.9166666667'));
        $this->assertNull(ShiftTransferService::parseTime('25:00'));
    }
}
