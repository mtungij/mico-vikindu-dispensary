<?php

namespace Tests\Feature;

use App\Enums\UserStatus;
use App\Livewire\Settings\Facility\Index as FacilitySettings;
use App\Models\Facility;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

class AuthenticationTest extends TestCase
{
    use RefreshDatabase;

    public function test_login_preserves_localized_labels_and_password_reset_link(): void
    {
        foreach ([
            'sw' => ['Ingia kwenye mfumo', 'Barua pepe', 'Nenosiri', 'Nikumbuke', 'Umesahau nenosiri?'],
            'en' => ['Sign in to the system', 'Email address', 'Password', 'Remember me', 'Forgot password?'],
        ] as $locale => $labels) {
            app()->setLocale($locale);
            $this->get(route('login'))->assertOk()->assertSee($labels)
                ->assertSee('href="'.route('password.request').'"', false);
        }

        $this->get(route('password.request'))->assertOk();
    }

    public function test_login_branding_reads_the_updated_facility_name_and_uploaded_logo(): void
    {
        Storage::fake('public');
        $admin = User::factory()->superAdmin()->create();
        $facility = Facility::factory()->create(['name' => 'Original Clinic']);
        $this->get(route('login'))->assertOk()->assertSee($facility->name)->assertDontSee('src="'.route('facility.logo').'"', false);

        $file = UploadedFile::fake()->image('landscape-logo.png', 220, 80);
        Livewire::actingAs($admin)->test(FacilitySettings::class)
            ->set('name', 'Updated Clinic')
            ->call('saveBasic')->assertHasNoErrors()
            ->set('logo', $file)
            ->call('updateBranding')->assertHasNoErrors();

        Auth::logout();
        $this->get(route('login'))->assertOk()->assertSee('Updated Clinic')->assertDontSee('Original Clinic')
            ->assertSee('src="'.route('facility.logo').'"', false);
        $facility->refresh();
        Storage::disk('public')->assertExists($facility->logo_path);
        $response = $this->get(route('facility.logo'))->assertOk()->assertHeader('Content-Type', 'image/png')
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeaderMissing('Set-Cookie');
        $this->assertSame(Storage::disk('public')->get($facility->logo_path), file_get_contents($response->baseResponse->getFile()->getPathname()));

        // The sidebar uses the same route, so the logo shows even without the public/storage link.
        $this->actingAs($admin)->get(route('dashboard'))->assertOk()
            ->assertSee('src="'.route('facility.logo', ['v' => $facility->updated_at->timestamp]).'"', false)
            ->assertDontSee('storage/'.$facility->logo_path, false);
    }

    public function test_missing_and_invalid_logo_files_render_the_fallback_without_an_image_request(): void
    {
        $disk = Storage::fake('public');
        $path = 'branding/logo.png';
        Facility::factory()->create(['logo_path' => $path]);

        $this->get(route('login'))->assertOk()->assertSee('id="login-logo-fallback"', false)->assertDontSee('src="'.route('facility.logo').'"', false);
        $this->get(route('facility.logo'))->assertNotFound();

        $disk->put($path, '<svg xmlns="http://www.w3.org/2000/svg"></svg>');
        $this->get(route('login'))->assertOk()->assertSee('id="login-logo-fallback"', false)->assertDontSee('src="'.route('facility.logo').'"', false);
        $this->get(route('facility.logo'))->assertNotFound();
    }

    public function test_login_uses_https_urls_from_the_existing_trusted_proxy(): void
    {
        Storage::fake('public');
        $file = UploadedFile::fake()->image('logo.png');
        Facility::factory()->create(['logo_path' => $file->storeAs('branding', 'logo.png', 'public')]);

        $this->withServerVariables(['REMOTE_ADDR' => '172.18.0.2'])->withHeaders([
            'X-Forwarded-Proto' => 'https',
            'X-Forwarded-Port' => '443',
            'X-Forwarded-Host' => 'clinic.example.test',
        ])->get('http://internal.example.test/login')->assertOk()
            ->assertSee('action="https://clinic.example.test/login"', false)
            ->assertSee('src="https://clinic.example.test/facility-logo"', false)
            ->assertSee('href="https://clinic.example.test/forgot-password"', false)
            ->assertDontSee('http://clinic.example.test', false)
            ->assertDontSee('http://internal.example.test', false);
    }

    public function test_invalid_credentials_preserve_email_and_remember_choice(): void
    {
        $email = User::factory()->create()->email;
        $response = $this->from(route('login'))->post(route('login'), [
            'email' => $email, 'password' => 'incorrect', 'remember' => '1',
        ])->assertRedirect(route('login'))->assertSessionHasErrors('email');
        $this->assertGuest();

        $sessionCookie = config('session.cookie');
        $this->withCookie($sessionCookie, $response->getCookie($sessionCookie)->getValue())
            ->get(route('login'))->assertOk()
            ->assertSee('value="'.$email.'"', false)
            ->assertSee('aria-describedby="login-email-error"', false)
            ->assertSee('id="login-email-error"', false)
            ->assertSee('name="remember" value="1" checked=', false);
    }

    public function test_active_user_can_login(): void
    {
        $user = User::factory()->create(['email' => 'active@example.test']);

        $this->post(route('login'), [
            'email' => $user->email,
            'password' => 'password',
        ])->assertRedirect(route('dashboard'));

        $this->assertAuthenticatedAs($user);
    }

    public function test_login_remember_me_sets_the_recaller_cookie(): void
    {
        $user = User::factory()->create();

        $this->post(route('login'), [
            'email' => $user->email, 'password' => 'password', 'remember' => '1',
        ])->assertRedirect(route('dashboard'))->assertCookie(Auth::guard('web')->getRecallerName());

        $this->assertAuthenticatedAs($user);
        $this->assertNotEmpty($user->fresh()->getRememberToken());
    }

    public function test_suspended_user_cannot_login(): void
    {
        $user = User::factory()->suspended()->create(['email' => 'suspended@example.test']);

        $this->post(route('login'), [
            'email' => $user->email,
            'password' => 'password',
        ])->assertSessionHasErrors('email');

        $this->assertGuest();
    }

    public function test_inactive_user_cannot_login(): void
    {
        $user = User::factory()->inactive()->create(['email' => 'inactive@example.test']);

        $this->post(route('login'), [
            'email' => $user->email,
            'password' => 'password',
        ])->assertSessionHasErrors('email');

        $this->assertGuest();
    }

    public function test_login_updates_last_login_fields(): void
    {
        $user = User::factory()->create(['email' => 'login@example.test']);

        $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.10'])
            ->post(route('login'), [
                'email' => $user->email,
                'password' => 'password',
            ]);

        $user->refresh();

        $this->assertNotNull($user->last_login_at);
        $this->assertSame('127.0.0.10', $user->last_login_ip);
    }

    public function test_active_user_middleware_logs_out_non_active_user(): void
    {
        $user = User::factory()->create(['status' => UserStatus::Pending]);

        $this->actingAs($user)->get(route('dashboard'))
            ->assertRedirect(route('login'));
    }
}
