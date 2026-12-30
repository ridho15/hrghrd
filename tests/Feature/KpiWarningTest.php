<?php

namespace Tests\Feature;

use App\Models\Attendance;
use App\Models\User;
use App\Models\WarningLetter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * SP otomatis: skor KPI di bawah 60 membuat usulan SP berisi rincian penyebab, HR menerbitkan.
 */
class KpiWarningTest extends TestCase
{
    use RefreshDatabase;

    private $branch;

    private User $low;

    private User $good;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.time_tracking.url' => null, 'services.lrmsmm_kpi.url' => null]);
        $this->travelTo('2026-12-22 08:00:00'); // periode berjalan Januari 2027, periode lalu Desember 2026
        Cache::flush();
        $this->branch = $this->createBranch(['name' => 'Delitos Muara Karang']);
        $this->low = $this->createUser(['name' => 'Rendah Satu', 'branch_id' => $this->branch->id]);
        $this->good = $this->createUser(['name' => 'Baik Dua', 'branch_id' => $this->branch->id]);

        // Rendah: masuk 1 hari, alfa 3 hari -> kehadiran 25, tepat waktu 100 -> (50*25 + 20*100)/70 = 46,4
        $this->work($this->low, '2026-12-08');
        foreach (['2026-12-09', '2026-12-10', '2026-12-11'] as $d) {
            $this->createShift($this->low, $this->branch, ['start_at' => "{$d} 08:00:00", 'end_at' => "{$d} 16:00:00"]);
        }
        // Baik: masuk 4 hari tepat waktu
        foreach (['2026-12-08', '2026-12-09', '2026-12-10', '2026-12-11'] as $d) {
            $this->work($this->good, $d);
        }
    }

    private function work(User $u, string $date): void
    {
        $shift = $this->createShift($u, $this->branch, ['start_at' => "{$date} 08:00:00", 'end_at' => "{$date} 16:00:00"]);
        Attendance::create(['shift_id' => $shift->id, 'user_id' => $u->id, 'checkin_at' => "{$date} 08:00:00", 'checkout_at' => "{$date} 16:00:00",
            'status' => 'present', 'late_minutes' => 0, 'late_units' => 0, 'overtime_minutes' => 0]);
    }

    public function test_command_proposes_sp_with_reasons_only_for_low_kpi_and_is_idempotent(): void
    {
        $this->artisan('hrd:kpi-sp')->assertSuccessful();
        $this->artisan('hrd:kpi-sp')->assertSuccessful();

        $drafts = WarningLetter::draft()->get();
        $this->assertCount(1, $drafts);
        $sp = $drafts->first();
        $this->assertSame($this->low->id, (int) $sp->employee_id);
        $this->assertSame('SP1', $sp->type);
        $this->assertSame('2026-12', $sp->kpi_month);
        $this->assertSame(46.4, $sp->kpi_score);
        $this->assertStringContainsString('di bawah batas minimal 60', $sp->reason);
        $this->assertStringContainsString('Kehadiran 25/100 (bobot 50): masuk 1 hari, alfa 3 hari', $sp->reason);
        $this->assertStringContainsString('Komponen terendah: Kehadiran', $sp->reason);
        $this->assertTrue(DB::table('admin_notifications')->where('type', 'kpi_sp')->exists());
        $this->assertTrue(DB::table('audit_logs')->where('action', 'kpi_propose')->exists());

        // Usulan belum terlihat oleh karyawan.
        $this->actingAs($this->low)->get("/warning-letters/{$sp->id}/surat")->assertForbidden();
        $this->actingAs($this->low)->get("/people/{$this->low->id}")->assertDontSee('USULAN-KPI');
    }

    public function test_hr_issues_proposal_with_auto_number_and_employee_sees_letter_with_kpi_breakdown(): void
    {
        $this->artisan('hrd:kpi-sp', ['month' => '2026-12'])->assertSuccessful();
        $sp = WarningLetter::draft()->firstOrFail();
        $admin = $this->actingAsAdmin();

        $this->get('/warning-letters')->assertOk()->assertSee('Usulan SP dari KPI')->assertSee('Rendah Satu')->assertSee('Terbitkan SP1');
        $this->get("/warning-letters/{$sp->id}/surat")->assertOk()->assertSee('DRAF')->assertSee('SURAT PERINGATAN PERTAMA');

        $this->post("/warning-letters/{$sp->id}/issue", ['letter_number' => '', 'letter_date' => '2026-12-22'])->assertSessionHas('ok');
        $sp->refresh();
        $this->assertSame('issued', $sp->status);
        $this->assertSame('001/SP1/HRG/HRGA/XII/2026', $sp->letter_number);
        $this->assertSame('2027-06-22', $sp->valid_until->toDateString());
        $this->assertTrue($sp->isActive());
        $this->assertTrue(DB::table('audit_logs')->where('action', 'kpi_issue')->where('actor_id', $admin->id)->exists());

        $this->actingAs($this->low)->get("/warning-letters/{$sp->id}/surat")->assertOk()
            ->assertSee('001/SP1/HRG/HRGA/XII/2026')->assertSee('Kehadiran')->assertSee('Masuk 1 hari, alfa 3 hari')->assertSee('Komponen terendah: Kehadiran')
            ->assertSee('46,4')->assertDontSee('DRAF');
        $this->actingAs($this->low)->get("/people/{$this->low->id}")->assertOk()->assertSee('001/SP1/HRG/HRGA/XII/2026');
        $this->actingAs($this->good)->get("/warning-letters/{$sp->id}/surat")->assertForbidden();
    }

    public function test_active_sp1_makes_the_next_proposal_sp2(): void
    {
        WarningLetter::create(['employee_id' => $this->low->id, 'type' => 'SP1', 'status' => 'issued', 'letter_number' => '010/SP1/HRG/HRGA/X/2026',
            'letter_date' => '2026-10-01', 'valid_until' => '2027-04-01', 'reason' => 'Telat berulang']);
        $this->artisan('hrd:kpi-sp', ['month' => '2026-12'])->assertSuccessful();

        $this->assertSame('SP2', WarningLetter::draft()->firstOrFail()->type);
    }

    public function test_issue_is_refused_when_corrected_attendance_lifts_the_score(): void
    {
        $this->artisan('hrd:kpi-sp', ['month' => '2026-12'])->assertSuccessful();
        $sp = WarningLetter::draft()->firstOrFail();

        // Admin mengoreksi alfa karena gangguan sistem: semua shift jadi hadir.
        foreach ($this->low->shifts()->whereDoesntHave('attendance')->get() as $shift) {
            Attendance::create(['shift_id' => $shift->id, 'user_id' => $this->low->id, 'checkin_at' => $shift->start_at, 'checkout_at' => $shift->end_at,
                'status' => 'present', 'late_minutes' => 0, 'late_units' => 0, 'overtime_minutes' => 0]);
        }
        Cache::flush();

        $this->actingAsAdmin();
        $this->from('/warning-letters')->post("/warning-letters/{$sp->id}/issue", ['letter_date' => '2026-12-22'])->assertSessionHasErrors('issue');
        $this->assertTrue($sp->fresh()->isDraft());
    }

    public function test_cancel_needs_reason_and_is_audited(): void
    {
        $this->artisan('hrd:kpi-sp', ['month' => '2026-12'])->assertSuccessful();
        $sp = WarningLetter::draft()->firstOrFail();
        $this->actingAsAdmin();

        $this->from('/warning-letters')->post("/warning-letters/{$sp->id}/cancel", [])->assertSessionHasErrors('cancel_reason');
        $this->post("/warning-letters/{$sp->id}/cancel", ['cancel_reason' => 'Absen error sistem 28 Des'])->assertSessionHas('ok');
        $this->assertSame('cancelled', $sp->fresh()->status);
        $this->assertSame(0, WarningLetter::draft()->count());
        $this->assertTrue(DB::table('audit_logs')->where('action', 'kpi_cancel')->where('reason', 'Absen error sistem 28 Des')->exists());
        $this->get('/warning-letters')->assertOk()->assertDontSee('Rendah Satu');

        // Usulan yang dibatalkan tidak dibuat ulang oleh jadwal harian maupun tombol manual.
        $this->artisan('hrd:kpi-sp', ['month' => '2026-12'])->assertSuccessful();
        $this->post('/warning-letters/kpi-proposals', ['month' => '2026-12'])->assertSessionHas('ok');
        $this->assertSame(0, WarningLetter::draft()->count());
        $this->actingAs($this->low)->get("/warning-letters/{$sp->id}/surat")->assertForbidden();
    }

    public function test_threshold_zero_disables_and_only_hr_can_propose(): void
    {
        $this->actingAsEmployee($this->branch);
        $this->post('/warning-letters/kpi-proposals', ['month' => '2026-12'])->assertForbidden();

        DB::table('settings')->updateOrInsert(['key' => 'kpi_sp_threshold'], ['value' => '0']);
        $this->artisan('hrd:kpi-sp', ['month' => '2026-12'])->assertSuccessful();
        $this->assertSame(0, WarningLetter::draft()->count());

        $this->actingAsAdmin();
        $this->get('/settings')->assertOk()->assertSee('kpi_sp_threshold')->assertSee('Batas Skor KPI Usulan SP');
    }
}
