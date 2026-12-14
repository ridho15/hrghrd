<?php

namespace Tests\Feature;

use App\Models\Shift;
use App\Services\ShiftService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

/**
 * Jadwal tidak boleh dibuat untuk karyawan yang sudah berhenti, dan jam shift
 * yang tidak wajar (18.00-15.00, 16 jam) ditolak.
 */
class ShiftScheduleSafetyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-11-01 08:00:00');
    }

    public function test_generator_skips_resigned_and_inactive_employees(): void
    {
        $this->actingAsAdmin();
        $branch = $this->createBranch();
        $active = $this->createUser(['branch_id' => $branch->id]);
        $resigned = $this->createUser(['branch_id' => $branch->id, 'ended_at' => '2026-11-10', 'active' => false]);
        $inactive = $this->createUser(['branch_id' => $branch->id, 'active' => false]);

        $result = app(ShiftService::class)->createBatch([
            'branch_id' => $branch->id,
            'user_ids' => [$active->id, $resigned->id, $inactive->id],
            'start_date' => '2026-11-05',
            'end_date' => '2026-11-14',
            'days_of_week' => [1, 2, 3, 4, 5, 6, 7],
            'start_time' => '08:00',
            'end_time' => '16:00',
            'auto_approve' => true,
        ]);

        $this->assertSame(10, Shift::where('user_id', $active->id)->count());
        $this->assertSame(6, Shift::where('user_id', $resigned->id)->count(), '5 s.d. 10 Nov saja');
        $this->assertSame(0, Shift::where('user_id', $inactive->id)->count());
        $this->assertSame(16 + 10 - 10, $result['created_count']);
    }

    public function test_setting_a_resignation_date_removes_later_shifts_without_attendance(): void
    {
        $branch = $this->createBranch();
        $employee = $this->createUser(['branch_id' => $branch->id]);
        foreach (['2026-11-03', '2026-11-12', '2026-11-20'] as $day) {
            $this->createShift($employee, $branch, ['start_at' => "{$day} 08:00:00", 'end_at' => "{$day} 16:00:00"]);
        }

        $employee->update(['ended_at' => '2026-11-12', 'active' => false]);

        $this->assertSame(
            ['2026-11-03', '2026-11-12'],
            Shift::where('user_id', $employee->id)->orderBy('start_at')->get()->map(fn ($s) => $s->start_at->toDateString())->all()
        );
    }

    public function test_cleanup_command_reports_and_removes(): void
    {
        $branch = $this->createBranch();
        $employee = $this->createUser(['branch_id' => $branch->id]);
        $this->createShift($employee, $branch, ['start_at' => '2026-11-20 08:00:00', 'end_at' => '2026-11-20 16:00:00']);
        $employee->ended_at = '2026-11-10';
        $employee->saveQuietly();
        $this->createUser(['name' => 'Nonaktif Tanpa Tanggal', 'branch_id' => $branch->id, 'active' => false]);

        $this->artisan('hrd:bersihkan-shift-resign --dry-run')->expectsOutputToContain('Nonaktif Tanpa Tanggal')->assertSuccessful();
        $this->assertSame(1, Shift::where('user_id', $employee->id)->count());

        $this->artisan('hrd:bersihkan-shift-resign')->assertSuccessful();
        $this->assertSame(0, Shift::where('user_id', $employee->id)->count());
    }

    public function test_unreasonable_shift_times_are_rejected(): void
    {
        $this->actingAsAdmin();
        $branch = $this->createBranch();
        $employee = $this->createUser(['branch_id' => $branch->id]);
        $service = app(ShiftService::class);

        foreach ([['18:00', '15:00'], ['06:00', '22:00'], ['08:00', '08:10']] as [$start, $end]) {
            try {
                $service->create(['branch_id' => $branch->id, 'user_id' => $employee->id, 'date' => '2026-11-05', 'start_time' => $start, 'end_time' => $end]);
                $this->fail("{$start}-{$end} seharusnya ditolak");
            } catch (HttpException $e) {
                $this->assertSame(422, $e->getStatusCode());
            }
        }

        $night = $service->create(['branch_id' => $branch->id, 'user_id' => $employee->id, 'date' => '2026-11-05', 'start_time' => '22:00', 'end_time' => '06:00']);
        $this->assertSame('2026-11-06 06:00', $night->end_at->format('Y-m-d H:i'));
    }

    public function test_shift_cannot_be_created_after_resignation(): void
    {
        $branch = $this->createBranch();
        $employee = $this->createUser(['branch_id' => $branch->id, 'ended_at' => '2026-11-10']);

        $this->expectException(HttpException::class);
        app(ShiftService::class)->create(['branch_id' => $branch->id, 'user_id' => $employee->id, 'date' => '2026-11-15', 'start_time' => '08:00', 'end_time' => '16:00']);
    }
}
