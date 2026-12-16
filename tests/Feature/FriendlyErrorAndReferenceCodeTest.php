<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class FriendlyErrorAndReferenceCodeTest extends TestCase
{
    use RefreshDatabase;

    public function test_error_views_do_not_expose_http_codes_or_technical_jargon(): void
    {
        $forbidden = [
            'Kode Status',
            '403',
            '404',
            '409',
            '419',
            '500',
            'Internal Server',
            'CSRF',
        ];

        $views = [
            view('errors.403', ['exception' => null])->render(),
            view('errors.404', ['exception' => null])->render(),
            view('errors.409', ['exception' => null])->render(),
            view('errors.419', ['exception' => null])->render(),
            view('errors.500', ['referenceCode' => 'HRIS-ERR-A1B2'])->render(),
        ];

        foreach ($views as $html) {
            $visibleText = strip_tags($html);
            foreach ($forbidden as $term) {
                $this->assertStringNotContainsString($term, $visibleText);
            }
        }

        $this->assertStringContainsString('HRIS-ERR-A1B2', $views[4]);
    }

    public function test_unhandled_exception_renders_friendly_500_with_reference_code_when_debug_off(): void
    {
        config()->set('app.debug', false);

        Route::get('/__test-boom-500', function () {
            throw new \RuntimeException('SQLSTATE[HY000] internal secret leak');
        });

        $response = $this->get('/__test-boom-500');

        $response->assertStatus(500);
        $response->assertDontSee('SQLSTATE');
        $response->assertDontSee('Internal Server');
        $response->assertDontSee('Kode Status');
        $this->assertMatchesRegularExpression('/HRIS-ERR-[A-F0-9]{4}/', $response->getContent());

        $jsonResponse = $this->getJson('/__test-boom-500');
        $jsonResponse->assertStatus(500)
            ->assertJsonPath('success', false)
            ->assertDontSee('SQLSTATE');
        $this->assertMatchesRegularExpression('/^HRIS-ERR-[A-F0-9]{4}$/', (string) $jsonResponse->json('reference_code'));
    }

    public function test_unmatched_route_404_renders_indonesian_friendly_message_without_english_router_jargon(): void
    {
        $response = $this->get('/halaman-tidak-terdaftar-qa');

        $response->assertStatus(404);
        $response->assertDontSee('The route ');
        $response->assertDontSee('could not be found');
        $response->assertSee('Halaman atau data yang Anda buka sudah dipindahkan');
    }
}
