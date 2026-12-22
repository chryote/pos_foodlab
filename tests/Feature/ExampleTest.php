<?php

namespace Tests\Feature;

// use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ExampleTest extends TestCase
{
    public function test_root_and_preview_routes_are_registered(): void
    {
        $this->assertSame('/', route('home', absolute: false));
        $this->assertSame('/preview', route('erp.overview', absolute: false));
    }

    public function test_root_displays_only_three_portal_button_cards(): void
    {
        $response = $this->get('/');

        $response->assertOk()
            ->assertSee('Admin')
            ->assertSee(route('staff.login'), false)
            ->assertSee('POS')
            ->assertSee(route('pos.home'), false)
            ->assertSee('Preview')
            ->assertSee(route('erp.overview'), false)
            ->assertDontSee('Masa review')
            ->assertDontSee('Buka semua')
            ->assertDontSee('Demo@2026');
    }
}
