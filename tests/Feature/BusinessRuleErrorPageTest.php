<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * Penolakan aturan bisnis (422) di web harus menampilkan pesannya, bukan halaman "Oops! An Error Occurred".
 */
class BusinessRuleErrorPageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Route::middleware('web')->post('/_t/rule', fn () => abort(422, 'Sisa kuota cuti tahunan tidak mencukupi.'));
        Route::middleware('web')->get('/_t/rule', fn () => abort(422, 'Periode payroll untuk masa depan belum dapat diproses.'));
        Route::middleware('web')->get('/_t/form', fn () => 'form');
    }

    public function test_form_submission_returns_to_form_with_message_and_input(): void
    {
        $this->actingAsAdmin();
        $this->from(url('/_t/form'))->post('/_t/rule', ['reason' => 'Acara keluarga', 'password' => 'rahasia'])
            ->assertRedirect(url('/_t/form'))
            ->assertSessionHas('error', 'Sisa kuota cuti tahunan tidak mencukupi.')
            ->assertSessionHasInput('reason', 'Acara keluarga')
            ->assertSessionMissing('_old_input.password');
    }

    public function test_foreign_referer_is_not_followed(): void
    {
        $this->actingAsAdmin();
        $this->withHeader('referer', 'https://evil.example/form')->post('/_t/rule')
            ->assertStatus(422)->assertSee('Sisa kuota cuti tahunan tidak mencukupi.');
    }

    public function test_page_view_shows_message_on_hris_error_page(): void
    {
        $this->actingAsAdmin();
        $this->get('/_t/rule')->assertStatus(422)
            ->assertSee('Periode payroll untuk masa depan belum dapat diproses.')
            ->assertSee('Belum Sesuai Aturan')
            ->assertDontSee('Oops! An Error Occurred');
    }

    public function test_api_still_gets_json_422(): void
    {
        $this->postJson('/_t/rule')->assertStatus(422)->assertJson(['message' => 'Sisa kuota cuti tahunan tidak mencukupi.']);
    }
}
