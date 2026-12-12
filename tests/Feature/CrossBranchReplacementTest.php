<?php

namespace Tests\Feature;

use App\Models\LeaveDay;
use App\Models\LeaveRequest;
use App\Models\Shift;
use App\Services\AttendanceService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CrossBranchReplacementTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_assign_cross_branch_replacement_when_approving_leave_and_replacement_can_checkin(): void
    {
        $admin = $this->actingAsAdmin();
        $branchA = $this->createBranch(['name' => 'Cabang Jakarta', 'code' => 'JKT', 'latitude' => -6.175392, 'longitude' => 106.827153, 'radius_m' => 100]);
        $branchB = $this->createBranch(['name' => 'Cabang Bandung', 'code' => 'BDG', 'latitude' => -6.917464, 'longitude' => 107.619123, 'radius_m' => 100]);

        $soleStaffB = $this->createUser(['name' => 'Staf Tunggal B', 'branch_id' => $branchB->id, 'active' => true]);
        $bkoStaffA = $this->createUser([
            'name' => 'Staf BKO A',
            'branch_id' => $branchA->id,
            'allow_all_branches' => false,
            'active' => true,
            'device_hash' => hash('sha256', 'bko_dev_01'),
        ]);

        $today = Carbon::now('Asia/Jakarta');
        $shift = $this->createShift($soleStaffB, $branchB, [
            'status' => 'approved',
            'start_at' => $today->copy()->format('Y-m-d H:i:s'),
            'end_at' => $today->copy()->addHours(8)->format('Y-m-d H:i:s'),
        ]);

        $leave = LeaveRequest::create([
            'user_id' => $soleStaffB->id,
            'created_by' => $soleStaffB->id,
            'type' => 'leave',
            'start_date' => $today->toDateString(),
            'end_date' => $today->toDateString(),
            'days_count' => 1,
            'reason' => 'Keperluan keluarga',
            'status' => 'pending',
        ]);
        LeaveDay::create([
            'leave_request_id' => $leave->id,
            'date' => $today->toDateString(),
            'status' => 'pending',
            'paid' => true,
        ]);

        // Admin melihat kandidat lintas cabang di halaman detail cuti
        $this->actingAs($admin)
            ->get("/leave/{$leave->id}")
            ->assertOk()
            ->assertSee('Staf BKO A')
            ->assertSee('Cabang Jakarta');

        // Admin menyetujui cuti sekaligus menugaskan Staf BKO A
        $res = $this->actingAs($admin)->post("/leave/{$leave->id}/review", [
            'approved_dates' => [$today->toDateString()],
            'paid_dates' => [$today->toDateString()],
            'review_note' => 'Digantikan staf BKO',
            'replacements' => [$shift->id => $bkoStaffA->id],
        ]);
        $res->assertRedirect(route('leave.show', $leave->id));

        $shift->refresh();
        $this->assertSame($bkoStaffA->id, $shift->user_id);
        $this->assertSame($branchB->id, $shift->branch_id);
        $this->assertTrue($shift->allow_cross_branch);

        // Staf BKO A berhasil check-in di Cabang Bandung walaupun allow_all_branches = false
        $this->actingAs($bkoStaffA);
        $challenge = 'chal_' . uniqid();
        session(['attendance_challenge' => $challenge]);

        $checkin = $this->withCookie('hrd_device', 'bko_dev_01')->post("/attendance/{$shift->id}", [
            'action' => 'in',
            'qr_code' => AttendanceService::qr($branchB),
            'latitude' => -6.917464,
            'longitude' => 107.619123,
            'accuracy' => 10,
            'challenge' => $challenge,
        ]);

        $checkin->assertSessionHasNoErrors();
        $this->assertDatabaseHas('attendances', [
            'shift_id' => $shift->id,
            'user_id' => $bkoStaffA->id,
        ]);
    }

    public function test_admin_can_direct_reassign_and_create_cross_branch_single_shift(): void
    {
        $admin = $this->actingAsAdmin();
        $branchA = $this->createBranch(['name' => 'Cabang A', 'code' => 'CA1']);
        $branchB = $this->createBranch(['name' => 'Cabang B', 'code' => 'CB1']);

        $staffA = $this->createUser(['name' => 'Karyawan A', 'branch_id' => $branchA->id, 'active' => true]);
        $staffB = $this->createUser(['name' => 'Karyawan B', 'branch_id' => $branchB->id, 'active' => true]);

        $shiftB = $this->createShift($staffB, $branchB, [
            'status' => 'approved',
            'start_at' => Carbon::now('Asia/Jakarta')->addDay()->setTime(9, 0),
            'end_at' => Carbon::now('Asia/Jakarta')->addDay()->setTime(17, 0),
        ]);

        // Dropdown direct reassign di /shifts/{id} menampilkan Karyawan A dari Cabang A
        $this->actingAs($admin)
            ->get("/shifts/{$shiftB->id}")
            ->assertOk()
            ->assertSee('Karyawan A')
            ->assertSee('Cabang A');

        // Direct reassign oleh Admin ke Karyawan A
        $this->actingAs($admin)
            ->post("/shifts/{$shiftB->id}/reassign", [
                'replacement_id' => $staffA->id,
                'reason' => 'Tugas BKO menggantikan staf libur',
            ])
            ->assertSessionHas('ok');

        $shiftB->refresh();
        $this->assertSame($staffA->id, $shiftB->user_id);
        $this->assertSame($branchB->id, $shiftB->branch_id);
        $this->assertTrue($shiftB->allow_cross_branch);

        // Buat shift tunggal baru di Cabang B untuk Karyawan A
        $targetDate = Carbon::now('Asia/Jakarta')->addDays(2)->toDateString();
        $this->actingAs($admin)
            ->post('/shifts', [
                'mode' => 'single',
                'branch_id' => $branchB->id,
                'user_id' => $staffA->id,
                'date' => $targetDate,
                'start_time' => '09:00',
                'end_time' => '17:00',
                'auto_approve' => 1,
            ])
            ->assertSessionHas('ok');

        $created = Shift::where('user_id', $staffA->id)
            ->where('branch_id', $branchB->id)
            ->whereDate('start_at', $targetDate)
            ->first();
        $this->assertNotNull($created);
        $this->assertTrue($created->allow_cross_branch);
    }

    public function test_branch_manager_cannot_assign_cross_branch_replacement(): void
    {
        $branchA = $this->createBranch(['name' => 'Cabang A', 'code' => 'MGA']);
        $branchB = $this->createBranch(['name' => 'Cabang B', 'code' => 'MGB']);

        $managerB = $this->createUser(['role' => 'manager', 'branch_id' => $branchB->id, 'active' => true]);
        $staffB = $this->createUser(['role' => 'employee', 'branch_id' => $branchB->id, 'active' => true]);
        $staffA = $this->createUser(['role' => 'employee', 'branch_id' => $branchA->id, 'active' => true]);

        $shiftB = $this->createShift($staffB, $branchB, [
            'status' => 'approved',
            'start_at' => Carbon::now('Asia/Jakarta')->addDay()->setTime(9, 0),
            'end_at' => Carbon::now('Asia/Jakarta')->addDay()->setTime(17, 0),
        ]);

        // Manager Cabang B tidak bisa direct-reassign ke staf Cabang A
        $this->actingAs($managerB)
            ->post("/shifts/{$shiftB->id}/reassign", [
                'replacement_id' => $staffA->id,
                'reason' => 'Coba tarik cabang lain',
            ])
            ->assertStatus(422);

        // Manager Cabang B tidak bisa buat shift di Cabang B untuk staf Cabang A
        $this->actingAs($managerB)
            ->post('/shifts', [
                'mode' => 'single',
                'branch_id' => $branchB->id,
                'user_id' => $staffA->id,
                'date' => Carbon::now('Asia/Jakarta')->addDays(2)->toDateString(),
                'start_time' => '09:00',
                'end_time' => '17:00',
            ])
            ->assertSessionHasErrors('shift');
    }
}
