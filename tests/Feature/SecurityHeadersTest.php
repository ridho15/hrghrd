<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SecurityHeadersTest extends TestCase
{
    use RefreshDatabase;

    public function test_security_headers_are_present_in_responses(): void
    {
        $response = $this->get('/login');

        $response->assertStatus(200);

        // Header proteksi browser
        $response->assertHeader('X-Frame-Options', 'SAMEORIGIN');
        $response->assertHeader('X-Content-Type-Options', 'nosniff');
        $response->assertHeader('X-XSS-Protection', '1; mode=block');
        $response->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin');
        $response->assertHeader('Permissions-Policy', 'camera=(self), microphone=(), geolocation=(self)');

        // Content-Security-Policy
        $csp = $response->headers->get('Content-Security-Policy');
        $this->assertNotNull($csp);
        $this->assertStringContainsString("default-src 'self'", $csp);
        $this->assertStringContainsString("object-src 'none'", $csp);
        $this->assertStringContainsString("base-uri 'self'", $csp);
        $this->assertStringContainsString("frame-ancestors 'self'", $csp);
        $this->assertStringNotContainsString("'unsafe-eval'", $csp);
        $this->assertMatchesRegularExpression("/script-src[^;]*'nonce-[A-Za-z0-9+\/=]+'/", $csp);
        $this->assertDoesNotMatchRegularExpression("/script-src[^;]*'unsafe-inline'/", $csp);
        $this->assertStringContainsString('https://unpkg.com', $csp);
        $this->assertStringContainsString('https://tile.openstreetmap.org', $csp);
        $this->assertStringContainsString('https://fonts.googleapis.com', $csp);

        // Header versi PHP disembunyikan
        $this->assertFalse($response->headers->has('X-Powered-By'));
    }

    public function test_blade_views_have_zero_inline_event_handlers_and_nonceless_scripts(): void
    {
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator(resource_path('views'))
        );

        $inlineHandlerHits = [];
        $noncelessScripts = [];

        foreach ($iterator as $file) {
            if (! $file->isFile() || ! str_ends_with($file->getFilename(), '.blade.php')) {
                continue;
            }
            $content = file_get_contents($file->getPathname());
            if ($content === false) {
                continue;
            }
            $rel = str_replace(resource_path('views') . DIRECTORY_SEPARATOR, '', $file->getPathname());

            if (preg_match('/\bon[a-z]+\s*=/i', $content, $m)) {
                $inlineHandlerHits[] = "{$rel} ({$m[0]})";
            }

            if (preg_match_all('/<script\b([^>]*)>/i', $content, $matches)) {
                foreach ($matches[1] as $attrs) {
                    if (! str_contains($attrs, 'nonce')) {
                        $noncelessScripts[] = $rel;
                        break;
                    }
                }
            }
        }

        $this->assertSame([], $inlineHandlerHits, 'Inline event handlers found in Blade views.');
        $this->assertSame([], $noncelessScripts, 'Script tags without nonce found in Blade views.');
    }
}
