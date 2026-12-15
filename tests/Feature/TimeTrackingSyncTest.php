<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class TimeTrackingSyncTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.time_tracking.url' => 'https://tracker.example.test',
            'services.time_tracking.public_url' => 'http://localhost:3017',
            'services.time_tracking.secret' => 'rahasia-uji',
        ]);
    }

    public function test_sync_command_pushes_branches_and_only_employee_and_manager_roles(): void
    {
        Http::fake([
            'tracker.example.test/api/integration/hris/sync' => Http::response(['ok' => true, 'branches_synced' => 1, 'users_synced' => 2]),
        ]);

        $branch = $this->createBranch(['code' => 'BDG01', 'name' => 'Cabang Bandung']);
        $employee = $this->createUser(['name' => 'Rina Staff', 'email' => 'rina@hrg.test', 'role' => 'employee', 'branch_id' => $branch->id]);
        $manager = $this->createUser(['name' => 'Dodi Mgr', 'email' => 'dodi@hrg.test', 'role' => 'manager', 'branch_id' => $branch->id]);
        $admin = $this->createUser(['name' => 'Super Admin', 'email' => 'sa@hrg.test', 'role' => 'admin']);

        $this->artisan('time-tracking:sync')
            ->expectsOutputToContain('Sinkronisasi Time Tracking selesai: 1 cabang, 2 karyawan/manajer.')
            ->assertExitCode(0);

        Http::assertSent(function (ClientRequest $r) use ($employee, $manager, $admin): bool {
            if ($r->url() !== 'https://tracker.example.test/api/integration/hris/sync') {
                return false;
            }
            $body = json_decode($r->body(), true);
            $userIds = collect($body['users'] ?? [])->pluck('id')->all();
            $branchCodes = collect($body['branches'] ?? [])->pluck('code')->all();

            return in_array($employee->id, $userIds, true)
                && in_array($manager->id, $userIds, true)
                && ! in_array($admin->id, $userIds, true)
                && in_array('BDG01', $branchCodes, true);
        });
    }

    public function test_admin_and_owner_can_view_employee_tracker_token_and_admin_can_regenerate(): void
    {
        $branch = $this->createBranch(['code' => 'JKT01', 'name' => 'Cabang Jakarta']);
        $admin = $this->createUser(['name' => 'Admin HR', 'email' => 'admin@hrg.test', 'role' => 'admin']);
        $employee = $this->createUser(['name' => 'Siti Staff', 'email' => 'siti@hrg.test', 'role' => 'employee', 'branch_id' => $branch->id]);

        Http::fake([
            'tracker.example.test/api/integration/hris/sync' => Http::response(['ok' => true, 'branches_synced' => 0, 'users_synced' => 1]),
            "tracker.example.test/api/integration/hris/employees/{$employee->id}" => Http::response([
                'employee' => [
                    'id' => 7,
                    'hris_user_id' => $employee->id,
                    'name' => 'Siti Staff',
                    'agent_token' => 'tok_rahasia_siti_123',
                    'agent' => ['state' => 'online'],
                ],
            ]),
            "tracker.example.test/api/integration/hris/employees/{$employee->id}/token" => Http::response([
                'employee' => [
                    'id' => 7,
                    'hris_user_id' => $employee->id,
                    'name' => 'Siti Staff',
                    'agent_token' => 'tok_baru_siti_456',
                ],
            ]),
        ]);

        $this->actingAs($admin)->get("/people/{$employee->id}")
            ->assertOk()
            ->assertSee('Aplikasi Desktop Time Tracking (HrgTracker.exe)')
            ->assertSee('http://localhost:3017')
            ->assertSee('tok_rahasia_siti_123', false)
            ->assertSee('Buat Token Baru');

        $this->actingAs($employee)->get("/people/{$employee->id}")
            ->assertOk()
            ->assertSee('tok_rahasia_siti_123', false)
            ->assertDontSee('Buat Token Baru');

        $this->actingAs($admin)->post("/people/{$employee->id}/tracker-token")
            ->assertRedirect()
            ->assertSessionHas('ok');
    }

    public function test_branch_show_displays_shared_computers_and_allows_adding_extra_pc(): void
    {
        $branch = $this->createBranch(['code' => 'SBY01', 'name' => 'Cabang Surabaya']);
        $admin = $this->createUser(['name' => 'Admin HR', 'email' => 'admin2@hrg.test', 'role' => 'admin']);

        Http::fake([
            'tracker.example.test/api/integration/hris/sync' => Http::response(['ok' => true, 'branches_synced' => 1, 'users_synced' => 0]),
            'tracker.example.test/api/integration/hris/branches/SBY01/devices' => Http::sequence()
                ->push([
                    'branch_code' => 'SBY01',
                    'devices' => [[
                        'code' => 'ABCD1234',
                        'label' => 'PC Cabang Surabaya',
                        'is_default' => 1,
                        'device_token' => 'dev_sby_default_tok',
                        'current_employee_name' => null,
                    ]],
                ])
                ->push([
                    'device' => [
                        'code' => 'EFGH5678',
                        'label' => 'Kasir 2',
                        'is_default' => 0,
                        'device_token' => 'dev_sby_extra_tok',
                    ],
                ], 201),
        ]);

        $this->actingAs($admin)->get("/branches/{$branch->id}")
            ->assertOk()
            ->assertSee('Komputer Bersama Cabang (Time Tracking)')
            ->assertSee('PC Cabang Surabaya')
            ->assertSee('Utama Cabang (Fallback Otomatis)')
            ->assertSee('ABCD1234')
            ->assertSee('dev_sby_default_tok', false);

        $this->actingAs($admin)->post("/branches/{$branch->id}/devices", ['label' => 'Kasir 2'])
            ->assertRedirect()
            ->assertSessionHas('ok');
    }
}
