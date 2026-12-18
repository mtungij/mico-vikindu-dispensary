<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class UpgradeInsecureRequestsTest extends TestCase
{
    use RefreshDatabase;

    private const META = '<meta http-equiv="Content-Security-Policy" content="upgrade-insecure-requests">';

    public function test_plain_http_on_the_local_network_keeps_assets_on_http(): void
    {
        $this->get('http://192.168.1.100:8080/login')->assertOk()->assertDontSee(self::META, false);
    }

    public function test_https_pages_upgrade_insecure_requests(): void
    {
        $this->get('https://hekima.example.test/login')->assertOk()->assertSee(self::META, false);
    }

    public function test_pages_load_fonts_locally_without_internet(): void
    {
        $this->seed(DatabaseSeeder::class);
        $admin = User::query()->where('email', 'admin@gmail.com')->sole();

        // A fresh install opens the facility setup page, which uses the main app layout.
        $this->actingAs($admin)->get(route('facility.setup'))
            ->assertOk()
            ->assertSee('/build/assets/', false)
            ->assertDontSee('fonts.googleapis.com')
            ->assertDontSee('fonts.gstatic.com');
        $this->get('/login')->assertDontSee('fonts.googleapis.com');
    }
}
