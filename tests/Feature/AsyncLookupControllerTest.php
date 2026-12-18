<?php

namespace Tests\Feature;

use App\Models\Brand;
use App\Models\Position;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AsyncLookupControllerTest extends TestCase
{
    use RefreshDatabase;

    public function test_unauthenticated_user_cannot_access_lookups(): void
    {
        $this->getJson('/lookups/employees')->assertUnauthorized();
        $this->getJson('/lookups/branches')->assertUnauthorized();
        $this->getJson('/lookups/positions')->assertUnauthorized();
        $this->getJson('/lookups/brands')->assertUnauthorized();
        $this->getJson('/lookups/geocode?q=Jakarta')->assertUnauthorized();
    }

    public function test_admin_can_search_employees_branches_positions_and_brands_with_limit(): void
    {
        $brand = Brand::create(['name' => 'Playgo Group', 'code' => 'PG01', 'active' => true]);
        $branchA = $this->createBranch(['name' => 'Cabang Menteng', 'code' => 'MNT01', 'brand_id' => $brand->id]);
        $this->createBranch(['name' => 'Cabang Kemang', 'code' => 'KMG01']);
        $pos = Position::create(['name' => 'Kasir Senior']);
        Position::create(['name' => 'Barista']);

        $this->actingAsAdmin();
        $this->createUser(['name' => 'Budi Santoso', 'branch_id' => $branchA->id, 'position_id' => $pos->id]);
        $this->createUser(['name' => 'Siti Rahma', 'branch_id' => $branchA->id]);

        $empRes = $this->getJson('/lookups/employees?q=Budi');
        $empRes->assertOk()
            ->assertJsonCount(1, 'results')
            ->assertJsonPath('results.0.label', 'Budi Santoso');

        $branchRes = $this->getJson('/lookups/branches?q=Menteng');
        $branchRes->assertOk()
            ->assertJsonCount(1, 'results')
            ->assertJsonPath('results.0.label', 'Cabang Menteng');

        $posRes = $this->getJson('/lookups/positions?q=Kasir');
        $posRes->assertOk()
            ->assertJsonCount(1, 'results')
            ->assertJsonPath('results.0.label', 'Kasir Senior');

        $brandRes = $this->getJson('/lookups/brands?q=Playgo');
        $brandRes->assertOk()
            ->assertJsonCount(1, 'results')
            ->assertJsonPath('results.0.label', 'Playgo Group');
    }

    public function test_manager_and_employee_lookups_are_strictly_scoped_to_own_branch_or_self(): void
    {
        $branchA = $this->createBranch(['name' => 'Alpha Branch', 'code' => 'ALP']);
        $branchB = $this->createBranch(['name' => 'Beta Branch', 'code' => 'BET']);

        $this->actingAsManager($branchA);
        $empA = $this->createUser(['name' => 'Staf Alpha', 'branch_id' => $branchA->id]);
        $empB = $this->createUser(['name' => 'Staf Beta', 'branch_id' => $branchB->id]);

        // Manager queries branch B explicitly (IDOR attempt) -> still strictly scoped to branch A
        $res = $this->getJson("/lookups/employees?q=Staf&branch_id={$branchB->id}");
        $res->assertOk();
        $labels = collect($res->json('results'))->pluck('label')->all();
        $this->assertContains('Staf Alpha', $labels);
        $this->assertNotContains('Staf Beta', $labels);

        $branchRes = $this->getJson('/lookups/branches');
        $branchRes->assertOk()
            ->assertJsonCount(1, 'results')
            ->assertJsonPath('results.0.label', 'Alpha Branch');

        // Plain employee can only see themselves
        $this->actingAs($empA);
        $selfRes = $this->getJson('/lookups/employees?q=Staf');
        $selfRes->assertOk();
        $selfIds = collect($selfRes->json('results'))->pluck('value')->all();
        $this->assertSame([(string) $empA->id], $selfIds);
    }

    public function test_brand_admin_lookup_is_scoped_to_own_brand(): void
    {
        $brand1 = Brand::create(['name' => 'Brand Satu', 'code' => 'B1', 'active' => true]);
        $brand2 = Brand::create(['name' => 'Brand Dua', 'code' => 'B2', 'active' => true]);
        $branch1 = $this->createBranch(['name' => 'Cabang B1', 'code' => 'CB1', 'brand_id' => $brand1->id]);
        $branch2 = $this->createBranch(['name' => 'Cabang B2', 'code' => 'CB2', 'brand_id' => $brand2->id]);

        $brandAdmin = $this->createUser([
            'role' => 'brand_admin',
            'brand_id' => $brand1->id,
            'branch_id' => null,
        ]);
        $this->createUser(['name' => 'Anak B1', 'branch_id' => $branch1->id]);
        $this->createUser(['name' => 'Anak B2', 'branch_id' => $branch2->id]);

        $this->actingAs($brandAdmin);

        $empRes = $this->getJson('/lookups/employees?q=Anak');
        $empRes->assertOk()
            ->assertJsonCount(1, 'results')
            ->assertJsonPath('results.0.label', 'Anak B1');

        $branchRes = $this->getJson('/lookups/branches');
        $branchRes->assertOk()
            ->assertJsonCount(1, 'results')
            ->assertJsonPath('results.0.label', 'Cabang B1');
    }

    public function test_geocode_lookup_returns_recommendations_caches_results_and_handles_upstream_failure(): void
    {
        $this->actingAsAdmin();

        Http::fake([
            'https://nominatim.openstreetmap.org/search*Sudirman*' => Http::response([
                [
                    'name' => 'Jalan Jenderal Sudirman',
                    'display_name' => 'Jalan Jenderal Sudirman, Karet Semanggi, Setiabudi, Jakarta Selatan, DKI Jakarta, Indonesia',
                    'lat' => '-6.2215432',
                    'lon' => '106.8132109',
                ],
                [
                    'name' => 'Stasiun Sudirman',
                    'display_name' => 'Stasiun Sudirman, Dukuh Atas, Jakarta Pusat, DKI Jakarta, Indonesia',
                    'lat' => '-6.2023456',
                    'lon' => '106.8234567',
                ],
            ], 200),
            'https://nominatim.openstreetmap.org/search*LokasiErrorTest*' => Http::response('Upstream Error', 500),
        ]);

        // Query terlalu pendek (<2 karakter) -> hasil kosong tanpa panggil upstream
        $this->getJson('/lookups/geocode?q=a')
            ->assertOk()
            ->assertExactJson(['results' => []]);
        Http::assertNothingSent();

        // Happy path: Nominatim mengembalikan daftar rekomendasi lokasi
        $res = $this->getJson('/lookups/geocode?q=Sudirman+Jakarta');
        $res->assertOk()
            ->assertJsonCount(2, 'results')
            ->assertJsonPath('results.0.label', 'Jalan Jenderal Sudirman')
            ->assertJsonPath('results.0.lat', -6.221543)
            ->assertJsonPath('results.0.lng', 106.813211)
            ->assertJsonPath('results.1.label', 'Stasiun Sudirman');

        // Permintaan kedua dengan query sama dilayani dari cache (tidak hit upstream lagi)
        $this->getJson('/lookups/geocode?q=Sudirman+Jakarta')->assertOk()->assertJsonCount(2, 'results');
        Http::assertSentCount(1);

        // Negative path: upstream error 500 -> respons ramah 502 tanpa stack trace
        $errRes = $this->getJson('/lookups/geocode?q=LokasiErrorTest');
        $errRes->assertStatus(502)
            ->assertJsonPath('results', [])
            ->assertJsonStructure(['results', 'message']);
    }
}
