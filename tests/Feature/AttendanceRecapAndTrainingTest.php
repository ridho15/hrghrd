<?php

namespace Tests\Feature;

use App\Models\Attendance;
use App\Models\LeaveDay;
use App\Models\LeaveRequest;
use App\Models\OvertimeEntry;
use App\Services\AttendanceRecapService;
use App\Services\PayrollCalculator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
use ZipArchive;

/**
 * Rekap presensi per cabang per periode (A/I/S/C, hari masuk, lembur, keterangan,
 * export Excel), status training dengan uang training flat, dan denda telat per cabang.
 */
class AttendanceRecapAndTrainingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-11-27 10:00:00');
    }

    private function shiftWith($user, $branch, string $date, ?string $status = 'present', int $lateUnits = 0)
    {
        $shift = $this->createShift($user, $branch, ['start_at' => "{$date} 08:00:00", 'end_at' => "{$date} 16:00:00"]);
        if ($status) {
            Attendance::create(['shift_id' => $shift->id, 'user_id' => $user->id, 'checkin_at' => "{$date} 08:00:00", 'checkout_at' => "{$date} 16:00:00",
                'status' => $status, 'late_minutes' => $lateUnits * 15, 'late_units' => $lateUnits, 'overtime_minutes' => 0]);
        }

        return $shift;
    }

    private function approvedLeave($user, string $type, string $date, ?string $cert = null): void
    {
        $leave = LeaveRequest::create(['user_id' => $user->id, 'created_by' => $user->id, 'type' => $type, 'start_date' => $date, 'end_date' => $date,
            'reason' => 'Alasan cukup panjang', 'certificate_path' => $cert, 'status' => 'approved']);
        LeaveDay::create(['leave_request_id' => $leave->id, 'date' => $date, 'status' => 'approved', 'paid' => false]);
    }

    public function test_recap_counts_codes_like_the_manual_sheet(): void
    {
        $branch = $this->createBranch(['code' => 'SNR']);
        $admin = $this->actingAsAdmin();
        $v = $this->createUser(['name' => 'Vanessa', 'branch_id' => $branch->id]);
        $this->shiftWith($v, $branch, '2026-11-21');
        $this->shiftWith($v, $branch, '2026-11-22', 'late', 2);
        $this->shiftWith($v, $branch, '2026-11-23', null);          // alfa
        $this->shiftWith($v, $branch, '2026-11-24', null);          // izin
        $this->approvedLeave($v, 'izin', '2026-11-24');
        $this->shiftWith($v, $branch, '2026-11-25', null);          // sakit dengan surat
        $this->approvedLeave($v, 'sick', '2026-11-25', 'certificates/a.pdf');
        $this->shiftWith($v, $branch, '2026-11-26', null);          // sakit tanpa surat = alfa
        $this->approvedLeave($v, 'sick', '2026-11-26');
        $this->approvedLeave($v, 'leave', '2026-11-27');
        OvertimeEntry::create(['user_id' => $v->id, 'branch_id' => $branch->id, 'date' => '2026-11-21', 'start_at' => '2026-11-21 16:00:00',
            'end_at' => '2026-11-21 19:00:00', 'minutes' => 180, 'reason' => 'Backup cuti Fikri', 'status' => 'approved', 'created_by' => $admin->id]);

        $recap = app(AttendanceRecapService::class)->build($branch->id, '2026-12');
        $row = $recap['rows'][0];

        $this->assertSame('2026-11-21', $recap['dates'][0]);
        $this->assertSame(['H', 'H', 'A', 'I', 'S', 'A', 'C'], array_values(array_slice($row['days'], 0, 7)));
        $this->assertSame(2, $row['present_total']);
        $this->assertSame([2, 1, 1, 1], [$row['counts']['A'], $row['counts']['I'], $row['counts']['S'], $row['counts']['C']]);
        $this->assertSame(1, $row['late_count']);
        $this->assertSame(3.0, $row['overtime_hours']);
        $this->assertStringContainsString('Alfa 23/11, 26/11', $row['notes']);
        $this->assertStringContainsString('26/11 sakit tanpa surat', $row['notes']);

        $this->get("/attendance-recap?branch_id={$branch->id}&month=2026-12")->assertOk()->assertSee('Vanessa')->assertSee('Export Excel');

        $res = $this->get("/attendance-recap/export?branch_id={$branch->id}&month=2026-12");
        $res->assertOk()->assertHeader('content-type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        $file = tempnam(sys_get_temp_dir(), 'x');
        file_put_contents($file, $res->getContent());
        $zip = new ZipArchive();
        $this->assertTrue($zip->open($file) === true);
        $sheet = $zip->getFromName('xl/worksheets/sheet1.xml');
        $this->assertStringContainsString('Vanessa', $sheet);
        $this->assertStringContainsString('Lembur (jam)', $sheet);
        $zip->close();
        unlink($file);
    }

    public function test_training_employee_gets_flat_training_allowance(): void
    {
        $branch = $this->createBranch();
        $emp = $this->createUser(['branch_id' => $branch->id, 'base_salary' => 3000000, 'employment_status' => 'training', 'training_allowance' => 150000]);
        $this->shiftWith($emp, $branch, '2026-11-21');
        $this->shiftWith($emp, $branch, '2026-11-22', null);

        $d = app(PayrollCalculator::class)->calculate($emp, '2026-12');
        $this->assertSame(150000, $d['prorated_base']);
        $this->assertSame(0, $d['unpaid_deduction']);
        $this->assertSame(150000, $d['net']);

        \Illuminate\Support\Facades\DB::table('settings')->updateOrInsert(['key' => 'training_allowance_basis'], ['value' => 'per_day']);
        $this->assertSame(150000, app(PayrollCalculator::class)->calculate($emp, '2026-12')['prorated_base'], '1 hari masuk x 150.000');

        $recap = app(AttendanceRecapService::class)->build($branch->id, '2026-12');
        $this->assertSame('T', $recap['rows'][0]['days']['2026-11-21']);
    }

    public function test_late_penalty_can_be_switched_off_per_branch(): void
    {
        $on = $this->createBranch();
        $off = $this->createBranch(['late_penalty_enabled' => false]);
        $a = $this->createUser(['branch_id' => $on->id]);
        $b = $this->createUser(['branch_id' => $off->id]);
        $this->shiftWith($a, $on, '2026-11-21', 'late', 2);
        $this->shiftWith($b, $off, '2026-11-21', 'late', 2);

        $this->assertSame(20000, app(PayrollCalculator::class)->calculate($a, '2026-12')['late_deduction']);
        $db = app(PayrollCalculator::class)->calculate($b, '2026-12');
        $this->assertSame(0, $db['late_deduction']);
        $this->assertSame(2, $db['late_units']);
    }

    public function test_calendar_shows_leave_instead_of_alfa(): void
    {
        $branch = $this->createBranch();
        $this->actingAsAdmin();
        $emp = $this->createUser(['name' => 'Cuti Orang', 'branch_id' => $branch->id]);
        $this->shiftWith($emp, $branch, '2026-11-24', null);
        $this->approvedLeave($emp, 'sick', '2026-11-24', 'certificates/a.pdf');

        $html = $this->get('/attendance-review?view=calendar&month=2026-11&branch_id=' . $branch->id . '&date=2026-11-24')->assertOk()->getContent();
        $this->assertStringContainsString('Sakit (surat)', $html);
    }

    public function test_settings_page_has_new_rules_and_sick_default_is_two(): void
    {
        $this->actingAsAdmin();
        $this->get('/settings')->assertOk()->assertSee('Sakit Tanpa Surat Dibayar')->assertSee('Durasi Shift Maksimal')->assertSee('Lupa Absen Pulang');
        $this->assertSame(2, \App\Support\Rules::int('sick_paid_days_per_case'));
    }
}
