<?php

namespace Tests\Feature;

use App\Models\Brand;
use App\Models\User;
use App\Models\WarningLetter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Admin Brand (Ddose, Limitless, Little Rollers): hak HRD penuh, hanya brand-nya.
 */
class BrandAdminAccessTest extends TestCase
{
    use RefreshDatabase;

    private User $ddoseAdmin;

    private $ddoseBranch;

    private $limitlessBranch;

    private User $ddoseEmp;

    private User $limitlessEmp;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-13 10:00:00');
        $ddose = Brand::where('code', 'DDOSE')->firstOrFail();
        $limitless = Brand::where('code', 'LIMITLESS')->firstOrFail();
        $this->ddoseBranch = $this->createBranch(['name' => 'Ddose Kemang', 'brand_id' => $ddose->id]);
        $this->limitlessBranch = $this->createBranch(['name' => 'Limitless BSD', 'brand_id' => $limitless->id]);
        $this->ddoseEmp = $this->createUser(['name' => 'Karyawan Ddose', 'branch_id' => $this->ddoseBranch->id]);
        $this->limitlessEmp = $this->createUser(['name' => 'Karyawan Limitless', 'branch_id' => $this->limitlessBranch->id]);
        $this->ddoseAdmin = $this->createUser(['name' => 'Admin Ddose', 'role' => 'brand_admin', 'brand_id' => $ddose->id, 'branch_id' => null]);
    }

    public function test_three_brands_exist(): void
    {
        $this->assertSame(['Ddose', 'Limitless', 'Little Rollers'], Brand::orderBy('name')->pluck('name')->all());
    }

    public function test_people_list_and_profiles_are_limited_to_own_brand(): void
    {
        $this->actingAs($this->ddoseAdmin);
        $this->get('/people')->assertOk()->assertSee('Karyawan Ddose')->assertDontSee('Karyawan Limitless');
        $this->get("/people/{$this->ddoseEmp->id}")->assertOk();
        $this->get("/people/{$this->limitlessEmp->id}")->assertForbidden();
        $this->get("/people/{$this->limitlessEmp->id}/edit")->assertForbidden();
    }

    public function test_brand_admin_cannot_create_super_admin_or_staff_in_other_brand(): void
    {
        $this->actingAs($this->ddoseAdmin);
        $base = ['name' => 'Baru', 'password' => 'Password123!', 'hired_at' => '2026-12-01', 'base_salary' => 3000000];

        $this->from('/people/create')->post('/people', $base + ['email' => 'a@x.test', 'role' => 'admin', 'branch_id' => $this->ddoseBranch->id])->assertSessionHasErrors('role');
        $this->from('/people/create')->post('/people', $base + ['email' => 'b@x.test', 'role' => 'employee', 'branch_id' => $this->limitlessBranch->id])->assertSessionHasErrors('branch_id');
        $this->post('/people', $base + ['email' => 'c@x.test', 'role' => 'employee', 'branch_id' => $this->ddoseBranch->id])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('users', ['email' => 'c@x.test', 'branch_id' => $this->ddoseBranch->id, 'role' => 'employee']);
    }

    public function test_editing_own_profile_never_escalates_to_super_admin(): void
    {
        $this->actingAs($this->ddoseAdmin);
        $this->post("/people/{$this->ddoseAdmin->id}", [
            'name' => 'Admin Ddose', 'email' => $this->ddoseAdmin->email, 'role' => 'admin', 'hired_at' => '2026-01-01', 'base_salary' => 5000000, 'active' => 1,
        ]);
        $this->assertSame('brand_admin', $this->ddoseAdmin->fresh()->role);
    }

    public function test_payroll_overtime_and_recap_are_limited_to_own_brand(): void
    {
        $this->actingAs($this->ddoseAdmin);
        $this->get('/payroll')->assertOk()->assertSee('Ddose Kemang')->assertDontSee('Limitless BSD');
        $this->post('/payroll/generate', ['branch_id' => $this->limitlessBranch->id, 'month' => '2026-12'])->assertForbidden();
        $this->post('/payroll/adjustment', ['user_id' => $this->limitlessEmp->id, 'month' => '2026-12', 'amount' => 100000, 'reason' => 'Bonus coba coba'])->assertForbidden();

        $this->get('/overtime')->assertOk()->assertDontSee('Karyawan Limitless');
        $this->from('/overtime')->post('/overtime', ['user_id' => $this->limitlessEmp->id, 'date' => '2026-12-12', 'start_time' => '17:00', 'end_time' => '19:00', 'reason' => 'Coba', 'approve_now' => 1])
            ->assertSessionHasErrors();
        $this->post('/overtime', ['user_id' => $this->ddoseEmp->id, 'date' => '2026-12-12', 'start_time' => '17:00', 'end_time' => '19:00', 'reason' => 'Stok opname', 'approve_now' => 1])
            ->assertSessionHasNoErrors();

        $this->get("/attendance-recap?branch_id={$this->limitlessBranch->id}")->assertForbidden();
        $this->get("/attendance-recap?branch_id={$this->ddoseBranch->id}")->assertOk()->assertSee('Karyawan Ddose');
    }

    public function test_warning_letters_limited_to_own_brand(): void
    {
        Storage::fake('local');
        $this->actingAs($this->ddoseAdmin);
        $pdf = fn () => UploadedFile::fake()->create('sp.pdf', 50, 'application/pdf');
        $payload = fn (string $no) => ['type' => 'SP1', 'letter_number' => $no, 'letter_date' => '2026-12-12', 'reason' => 'Melanggar SOP berulang', 'file' => $pdf()];

        $this->post("/people/{$this->ddoseEmp->id}/warning-letters", $payload('SP-D-1'))->assertSessionHasNoErrors();
        $this->post("/people/{$this->limitlessEmp->id}/warning-letters", $payload('SP-L-1'))->assertForbidden();

        WarningLetter::create(['employee_id' => $this->limitlessEmp->id, 'type' => 'SP1', 'letter_number' => 'SP-L-ADMIN', 'letter_date' => '2026-12-12', 'valid_until' => '2027-06-12', 'reason' => 'Dibuat admin pusat']);
        $this->get('/warning-letters')->assertOk()->assertSee('SP-D-1')->assertDontSee('SP-L-ADMIN');
        $other = WarningLetter::where('letter_number', 'SP-L-ADMIN')->firstOrFail();
        $this->post("/warning-letters/{$other->id}/delete", ['delete_reason' => 'coba hapus'])->assertForbidden();
    }

    public function test_global_settings_stay_with_head_office(): void
    {
        $this->actingAs($this->ddoseAdmin);
        $this->get('/settings')->assertForbidden();
        $this->get('/branches')->assertForbidden();
        $this->get('/brands')->assertForbidden();
        $this->get('/audit')->assertForbidden();
    }

    public function test_super_admin_assigns_branch_brand_and_creates_brand_admin(): void
    {
        $this->actingAsAdmin();
        $little = Brand::where('code', 'LITTLEROLLERS')->firstOrFail();
        $branch = $this->createBranch(['name' => 'Sunrise']);
        $this->post("/branches/{$branch->id}", ['name' => 'Sunrise', 'latitude' => -6.1, 'longitude' => 106.8, 'radius_m' => 100, 'brand_id' => $little->id])->assertSessionHasNoErrors();
        $this->assertSame($little->id, $branch->fresh()->brand_id);

        $this->post('/people', ['name' => 'Admin LR', 'email' => 'lr@x.test', 'password' => 'Password123!', 'role' => 'brand_admin', 'brand_id' => $little->id,
            'hired_at' => '2026-12-01', 'base_salary' => 0])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('users', ['email' => 'lr@x.test', 'role' => 'brand_admin', 'brand_id' => $little->id]);
        $this->get('/brands')->assertOk()->assertSee('Sunrise')->assertSee('Admin LR');
    }

    public function test_attendance_review_and_notifications_scoped(): void
    {
        \App\Support\AdminNotifier::push('x', 'k1', $this->limitlessBranch->id, $this->limitlessEmp->id, 'Notif Limitless', 'isi');
        \App\Support\AdminNotifier::push('x', 'k2', $this->ddoseBranch->id, $this->ddoseEmp->id, 'Notif Ddose', 'isi');
        $this->actingAs($this->ddoseAdmin);
        $this->get('/notifications')->assertOk()->assertSee('Notif Ddose')->assertDontSee('Notif Limitless');
        $this->get('/attendance-review?view=calendar')->assertOk()->assertDontSee('Karyawan Limitless');
    }

    public function test_every_menu_page_opens_for_brand_admin(): void
    {
        $this->actingAs($this->ddoseAdmin);
        foreach (['/', '/attendance/today', '/shifts', '/shifts/calendar', '/shifts/exchanges', '/attendance-review?view=calendar', '/attendance-review?view=table',
            '/attendance-bulk', '/attendance-recap', '/attendance-selfies', '/notifications', '/overtime', '/leave', '/people', '/people/create',
            '/payroll', '/warning-letters', "/payroll/slip/{$this->ddoseEmp->id}", route('qr.page')] as $url) {
            $res = $this->get($url);
            $this->assertContains($res->getStatusCode(), [200, 302], "{$url} -> {$res->getStatusCode()}");
        }
        $this->get('/')->assertSee('Surat Peringatan')->assertSee('Payroll')->assertDontSee('Aturan & Kebijakan');
    }
}
