<?php

namespace Tests\Feature;

use App\Models\LeaveDay;
use App\Models\LeaveRequest;
use App\Services\LeaveService;
use App\Services\PayrollCalculator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Aturan sakit (dengan surat maks 2 hari kerja per kejadian, tanpa surat = Alfa),
 * jenis Izin, saldo cuti sebelum/sesudah, dan revisi keputusan oleh admin.
 */
class SickLeaveAndLeaveRevisionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-11-25 10:00:00');
    }

    /**
     * @param  array<int, string>  $dates
     */
    private function leave(int $userId, string $type, array $dates, ?string $certificate = null): LeaveRequest
    {
        $leave = LeaveRequest::create([
            'user_id' => $userId, 'created_by' => $userId, 'type' => $type,
            'start_date' => $dates[0], 'end_date' => end($dates), 'reason' => 'Alasan pengajuan cukup panjang',
            'certificate_path' => $certificate, 'certificate_name' => $certificate ? 'surat.pdf' : null, 'status' => 'pending',
        ]);
        foreach ($dates as $d) {
            LeaveDay::create(['leave_request_id' => $leave->id, 'date' => $d, 'status' => 'pending', 'paid' => false]);
        }

        return $leave;
    }

    private function paidDates(LeaveRequest $leave): array
    {
        return LeaveDay::where('leave_request_id', $leave->id)->where('paid', true)->orderBy('date')->pluck('date')
            ->map(fn ($d) => substr((string) $d, 0, 10))->all();
    }

    public function test_sick_with_certificate_pays_two_working_days_skipping_days_off(): void
    {
        $branch = $this->createBranch();
        $emp = $this->createUser(['branch_id' => $branch->id]);
        $manager = $this->actingAsManager($branch);
        // Shift Jumat 20 dan Senin 23; Sabtu-Minggu libur.
        foreach (['2026-11-20', '2026-11-23', '2026-11-24'] as $d) {
            $this->createShift($emp, $branch, ['start_at' => "{$d} 08:00:00", 'end_at' => "{$d} 16:00:00"]);
        }
        $dates = ['2026-11-20', '2026-11-21', '2026-11-22', '2026-11-23', '2026-11-24'];
        $leave = $this->leave($emp->id, 'sick', $dates, 'certificates/x.pdf');

        app(LeaveService::class)->review($leave, $manager, $dates, [], 'Surat dokter valid');

        $this->assertSame(['2026-11-20', '2026-11-23'], $this->paidDates($leave));
    }

    public function test_sick_without_certificate_counts_as_alfa(): void
    {
        $branch = $this->createBranch();
        $emp = $this->createUser(['branch_id' => $branch->id, 'base_salary' => 3000000]);
        $manager = $this->actingAsManager($branch);
        $this->createShift($emp, $branch, ['start_at' => '2026-11-24 08:00:00', 'end_at' => '2026-11-24 16:00:00']);
        $leave = $this->leave($emp->id, 'sick', ['2026-11-24']);

        app(LeaveService::class)->review($leave, $manager, ['2026-11-24'], [], 'Tanpa surat');

        $this->assertSame([], $this->paidDates($leave));
        $this->assertSame(['2026-11-24'], app(PayrollCalculator::class)->calculate($emp->fresh(), '2026-12')['unpaid_dates']);
    }

    public function test_izin_is_a_separate_type_that_does_not_use_annual_quota(): void
    {
        $branch = $this->createBranch();
        $emp = $this->createUser(['branch_id' => $branch->id]);
        $manager = $this->actingAsManager($branch);
        $leave = $this->leave($emp->id, 'izin', ['2026-11-26', '2026-11-27']);

        app(LeaveService::class)->review($leave, $manager, ['2026-11-26', '2026-11-27'], ['2026-11-26'], 'Ok');

        $this->assertSame('Izin', $leave->fresh()->type_label);
        $this->assertSame(['2026-11-26'], $this->paidDates($leave));
        $this->assertSame(12, $emp->fresh()->remainingLeaveDays(2026));
    }

    public function test_admin_can_revise_a_decided_leave_from_unpaid_to_paid_with_audit(): void
    {
        $branch = $this->createBranch();
        $emp = $this->createUser(['branch_id' => $branch->id]);
        $manager = $this->actingAsManager($branch);
        $leave = $this->leave($emp->id, 'leave', ['2026-11-26', '2026-11-27']);
        app(LeaveService::class)->review($leave, $manager, ['2026-11-26', '2026-11-27'], [], 'Disetujui tanpa bayar');
        $this->assertSame([], $this->paidDates($leave));

        // Manajer tidak boleh merevisi.
        $this->post("/leave/{$leave->id}/revise", ['approved_dates' => ['2026-11-26'], 'revision_reason' => 'coba ubah'])->assertForbidden();

        $this->actingAsAdmin();
        $this->post("/leave/{$leave->id}/revise", [
            'approved_dates' => ['2026-11-26', '2026-11-27'], 'paid_dates' => ['2026-11-26', '2026-11-27'],
            'revision_reason' => 'Salah pilih, seharusnya dibayar',
        ])->assertRedirect()->assertSessionHas('ok');

        $this->assertSame(['2026-11-26', '2026-11-27'], $this->paidDates($leave));
        $this->assertStringContainsString('Salah pilih', $leave->fresh()->review_note);
        $this->assertDatabaseHas('audit_logs', ['subject_type' => 'leave_request', 'subject_id' => $leave->id, 'action' => 'revise']);
    }

    public function test_leave_page_shows_balance_before_and_after(): void
    {
        $branch = $this->createBranch();
        $emp = $this->createUser(['branch_id' => $branch->id, 'annual_leave_quota' => 12]);
        $manager = $this->actingAsManager($branch);
        $first = $this->leave($emp->id, 'leave', ['2026-11-02', '2026-11-03', '2026-11-04']);
        app(LeaveService::class)->review($first, $manager, ['2026-11-02', '2026-11-03', '2026-11-04'], [], 'Ok');
        $second = $this->leave($emp->id, 'leave', ['2026-11-26', '2026-11-27']);

        $balance = app(LeaveService::class)->balance($second);
        $this->assertSame([3, 9, 2, 7], [$balance['used_before'], $balance['remaining_before'], $balance['this_request'], $balance['remaining_after']]);
        $this->get("/leave/{$second->id}")->assertOk()->assertSee('sisa sesudahnya 7 hari');
    }

    public function test_cannot_revise_into_a_locked_payroll_period(): void
    {
        $branch = $this->createBranch();
        $emp = $this->createUser(['branch_id' => $branch->id]);
        $manager = $this->actingAsManager($branch);
        $leave = $this->leave($emp->id, 'izin', ['2026-11-10']);
        app(LeaveService::class)->review($leave, $manager, ['2026-11-10'], [], 'Ok');
        \App\Models\PayrollRun::create(['branch_id' => $branch->id, 'month' => '2026-11', 'status' => 'locked', 'period_start' => '2026-10-21', 'period_end' => '2026-11-20']);

        $this->actingAsAdmin();
        $this->post("/leave/{$leave->id}/revise", ['approved_dates' => ['2026-11-10'], 'paid_dates' => ['2026-11-10'], 'revision_reason' => 'ubah bayar'])->assertStatus(409);
    }
}
