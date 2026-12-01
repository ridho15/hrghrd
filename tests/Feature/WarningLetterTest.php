<?php

namespace Tests\Feature;

use App\Models\WarningLetter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Surat Peringatan: unggah/hapus hanya Super Admin/HR, karyawan hanya melihat
 * miliknya, daftar dengan filter, audit, dan data SP pertama.
 */
class WarningLetterTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->travelTo('2026-12-01 10:00:00');
    }

    private function pdf(int $kb = 100): UploadedFile
    {
        return UploadedFile::fake()->create('sp.pdf', $kb, 'application/pdf');
    }

    private function payload(array $extra = []): array
    {
        return $extra + [
            'type' => 'SP1', 'letter_number' => '021/SP1/HRG/HRGA/XII/2026', 'letter_date' => '2026-12-01',
            'reason' => 'Tidak menjalankan SOP Lead Roller', 'file' => $this->pdf(),
        ];
    }

    public function test_hr_uploads_sp_with_default_six_months_and_audit(): void
    {
        $branch = $this->createBranch();
        $emp = $this->createUser(['branch_id' => $branch->id]);
        $hr = $this->createUser(['role' => 'hr', 'branch_id' => $branch->id]);

        $this->actingAs($hr)->post("/people/{$emp->id}/warning-letters", $this->payload())
            ->assertRedirect(route('people.show', $emp->id))->assertSessionHas('ok');

        $sp = WarningLetter::firstOrFail();
        $this->assertSame('2027-06-01', $sp->valid_until->toDateString());
        $this->assertTrue($sp->isActive());
        Storage::disk('local')->assertExists($sp->file_path);
        $this->assertDatabaseHas('audit_logs', ['subject_type' => 'warning_letter', 'subject_id' => $sp->id, 'action' => 'upload', 'actor_id' => $hr->id]);

        $this->get("/people/{$emp->id}")->assertOk()->assertSee('021/SP1/HRG/HRGA/XII/2026')->assertSee('Aktif');
    }

    public function test_validation_pdf_only_max_5mb_unique_number(): void
    {
        $this->actingAsAdmin();
        $emp = $this->createUser();
        $url = "/people/{$emp->id}/warning-letters";

        $this->from("/people/{$emp->id}")->post($url, $this->payload(['file' => UploadedFile::fake()->create('sp.docx', 10)]))->assertSessionHasErrors('file');
        $this->from("/people/{$emp->id}")->post($url, $this->payload(['file' => $this->pdf(6000)]))->assertSessionHasErrors('file');
        $this->from("/people/{$emp->id}")->post($url, $this->payload(['type' => 'SP4']))->assertSessionHasErrors('type');
        $this->post($url, $this->payload())->assertSessionHasNoErrors();
        $this->from("/people/{$emp->id}")->post($url, $this->payload())->assertSessionHasErrors('letter_number');
        $this->assertSame(1, WarningLetter::count());
    }

    public function test_only_admin_and_hr_can_upload_delete_and_list(): void
    {
        $branch = $this->createBranch();
        $emp = $this->createUser(['branch_id' => $branch->id]);
        $manager = $this->createUser(['role' => 'manager', 'branch_id' => $branch->id]);

        $this->actingAs($manager)->post("/people/{$emp->id}/warning-letters", $this->payload())->assertForbidden();
        $this->actingAs($emp)->post("/people/{$emp->id}/warning-letters", $this->payload())->assertForbidden();
        $this->actingAs($manager)->get('/warning-letters')->assertForbidden();

        $this->actingAsAdmin();
        $this->post("/people/{$emp->id}/warning-letters", $this->payload());
        $sp = WarningLetter::firstOrFail();
        $this->actingAs($manager)->post("/warning-letters/{$sp->id}/delete", ['delete_reason' => 'salah input'])->assertForbidden();
        $this->assertSame(1, WarningLetter::count());
    }

    public function test_employee_sees_only_own_sp_and_can_download_it(): void
    {
        $branch = $this->createBranch();
        $owner = $this->createUser(['branch_id' => $branch->id]);
        $other = $this->createUser(['branch_id' => $branch->id]);
        $this->actingAsAdmin();
        $this->post("/people/{$owner->id}/warning-letters", $this->payload());
        $sp = WarningLetter::firstOrFail();

        $this->actingAs($owner)->get("/people/{$owner->id}")->assertOk()->assertSee('Surat Peringatan')->assertDontSee('Upload SP');
        $this->actingAs($owner)->get("/warning-letters/{$sp->id}/file")->assertOk()->assertDownload();
        $this->actingAs($owner)->get("/warning-letters/{$sp->id}/file?inline=1")->assertOk();
        $this->actingAs($other)->get("/warning-letters/{$sp->id}/file")->assertForbidden();
        $this->actingAs($other)->get("/people/{$other->id}")->assertOk()->assertDontSee('021/SP1/HRG/HRGA/XII/2026');

        // Manajer cabang bisa membuka profil, tetapi tidak melihat SP.
        $manager = $this->createUser(['role' => 'manager', 'branch_id' => $branch->id]);
        $this->actingAs($manager)->get("/people/{$owner->id}")->assertOk()->assertDontSee('021/SP1/HRG/HRGA/XII/2026');
        $this->actingAs($manager)->get("/warning-letters/{$sp->id}/file")->assertForbidden();
    }

    public function test_delete_removes_file_and_is_audited(): void
    {
        $admin = $this->actingAsAdmin();
        $emp = $this->createUser();
        $this->post("/people/{$emp->id}/warning-letters", $this->payload());
        $sp = WarningLetter::firstOrFail();
        $path = $sp->file_path;

        $this->from("/people/{$emp->id}")->post("/warning-letters/{$sp->id}/delete", [])->assertSessionHasErrors('delete_reason');
        $this->post("/warning-letters/{$sp->id}/delete", ['delete_reason' => 'Salah karyawan'])->assertSessionHas('ok');

        $this->assertSame(0, WarningLetter::count());
        Storage::disk('local')->assertMissing($path);
        $this->assertDatabaseHas('audit_logs', ['subject_type' => 'warning_letter', 'subject_id' => $sp->id, 'action' => 'delete', 'actor_id' => $admin->id]);
    }

    public function test_list_filters_by_branch_type_and_status(): void
    {
        $this->actingAsAdmin();
        $a = $this->createBranch(['name' => 'Cabang A']);
        $b = $this->createBranch(['name' => 'Cabang B']);
        $ea = $this->createUser(['name' => 'Karyawan A', 'branch_id' => $a->id]);
        $eb = $this->createUser(['name' => 'Karyawan B', 'branch_id' => $b->id]);
        WarningLetter::create(['employee_id' => $ea->id, 'type' => 'SP1', 'letter_number' => 'SP-A', 'letter_date' => '2026-12-01', 'valid_until' => '2027-06-01', 'reason' => 'Alasan cukup panjang']);
        WarningLetter::create(['employee_id' => $eb->id, 'type' => 'SP2', 'letter_number' => 'SP-B-LAMA', 'letter_date' => '2026-01-01', 'valid_until' => '2026-07-01', 'reason' => 'Alasan cukup panjang']);

        $this->get('/warning-letters')->assertOk()->assertSee('SP-A')->assertSee('SP-B-LAMA');
        $this->get("/warning-letters?branch_id={$a->id}")->assertSee('SP-A')->assertDontSee('SP-B-LAMA');
        $this->get('/warning-letters?type=SP2')->assertSee('SP-B-LAMA')->assertDontSee('SP-A<');
        $this->get('/warning-letters?status=active')->assertSee('SP-A')->assertDontSee('SP-B-LAMA');
        $this->get('/warning-letters?status=expired')->assertSee('SP-B-LAMA')->assertDontSee('>SP-A<', false);
    }

    public function test_initial_data_command_creates_both_letters_once_and_pdf_can_be_attached(): void
    {
        $putri = $this->createUser(['name' => 'Putri Salsabila']);
        $this->createUser(['name' => 'Aura Jasmina']);

        $this->artisan('hrd:input-sp-awal --dry-run')->assertSuccessful();
        $this->assertSame(0, WarningLetter::count());

        $this->artisan('hrd:input-sp-awal')->assertSuccessful();
        $this->artisan('hrd:input-sp-awal')->assertSuccessful();
        $this->assertSame(2, WarningLetter::count());

        $sp = WarningLetter::where('letter_number', '021/SP1/HRG/HRGA/XII/2026')->firstOrFail();
        $this->assertSame([$putri->id, 'SP1', '2026-12-01', '2027-06-01'], [$sp->employee_id, $sp->type, $sp->letter_date->toDateString(), $sp->valid_until->toDateString()]);
        $this->assertStringContainsString('SOP Lead Roller', $sp->reason);
        $this->assertNull($sp->file_path);

        $this->actingAsAdmin();
        $this->get("/people/{$putri->id}")->assertSee('PDF belum diunggah');
        $this->post("/warning-letters/{$sp->id}/file", ['file' => $this->pdf()])->assertSessionHas('ok');
        Storage::disk('local')->assertExists($sp->fresh()->file_path);
        $this->assertDatabaseHas('audit_logs', ['subject_type' => 'warning_letter', 'subject_id' => $sp->id, 'action' => 'attach_pdf']);
    }

    public function test_initial_data_command_reports_missing_employee(): void
    {
        $this->createUser(['name' => 'Putri Salsabila']);
        $this->artisan('hrd:input-sp-awal')->expectsOutputToContain('GAGAL: nama tidak ditemukan')->assertFailed();
        $this->assertSame(1, WarningLetter::count());
    }

    public function test_menu_shows_hubungan_industrial_for_hr_only(): void
    {
        $this->actingAsAdmin();
        $this->get('/warning-letters')->assertOk()->assertSee('Hubungan Industrial');
        $emp = $this->createUser();
        $this->actingAs($emp)->get("/people/{$emp->id}")->assertOk()->assertDontSee('route(\'warning-letters.index\')')->assertDontSee('>Surat Peringatan</span>', false);
    }
}
