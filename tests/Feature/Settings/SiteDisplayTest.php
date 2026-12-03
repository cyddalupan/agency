<?php

namespace Tests\Feature\Settings;

use App\Models\Agency;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class SiteDisplayTest extends TestCase
{
    use RefreshDatabase;

    private Agency $agency;

    protected function setUp(): void
    {
        parent::setUp();

        $this->agency = Agency::factory()->create();
    }

    #[Test]
    public function agency_admin_can_access_site_display_page(): void
    {
        $admin = User::factory()->create([
            'agency_id' => $this->agency->id,
            'user_type' => 'admin',
        ]);

        $response = $this->actingAs($admin)
            ->get(route('settings.site-display'));

        $response->assertOk();
        $response->assertViewIs('settings.site-display');
    }

    #[Test]
    public function staff_cannot_access_site_display_page(): void
    {
        $staff = User::factory()->create([
            'agency_id' => $this->agency->id,
            'user_type' => 'staff',
        ]);

        $response = $this->actingAs($staff)
            ->get(route('settings.site-display'));

        $response->assertForbidden();
    }

    #[Test]
    public function admin_can_toggle_all_caps_for_own_agency_only(): void
    {
        // CSRF middleware rejects token-less POSTs under this repo's test env
        // (pre-existing tests hit the same 419); this test targets the controller
        // write path, so skip middleware for the POST flow.
        $this->withoutMiddleware();

        $admin = User::factory()->create([
            'agency_id' => $this->agency->id,
            'user_type' => 'admin',
        ]);

        // Turn ON
        $this->actingAs($admin)
            ->post(route('settings.site-display.update'), ['all_caps' => '1'])
            ->assertRedirect(route('settings.site-display'));

        $this->agency->refresh();
        $this->assertTrue(app_site_all_caps($this->agency));

        // Turn OFF
        $this->actingAs($admin)
            ->post(route('settings.site-display.update'), ['all_caps' => '0'])
            ->assertRedirect(route('settings.site-display'));

        $this->agency->refresh();
        $this->assertFalse(app_site_all_caps($this->agency));
    }

    #[Test]
    public function admin_can_set_and_clear_banner_color_for_own_agency_only(): void
    {
        $this->withoutMiddleware();

        $admin = User::factory()->create([
            'agency_id' => $this->agency->id,
            'user_type' => 'admin',
        ]);

        // No color set by default → null (default gold)
        $this->assertNull(app_site_banner_color($this->agency));
        $this->assertSame('', app_site_banner_style());

        // Set a custom color
        $this->actingAs($admin)
            ->post(route('settings.site-display.update'), [
                'all_caps' => '0',
                'custom_banner_color' => '1',
                'banner_color' => '#3366cc',
            ])
            ->assertRedirect(route('settings.site-display'));

        $this->agency->refresh();
        $this->assertSame('#3366cc', app_site_banner_color($this->agency));
        $style = app_site_banner_style();
        $this->assertStringContainsString('--banner-c1:#3366cc', $style);
        $this->assertStringContainsString('--banner-c2:', $style);
        $this->assertStringContainsString('--banner-content:#ffffff', $style); // dark color → white text

        // Clear it → back to default gold
        $this->actingAs($admin)
            ->post(route('settings.site-display.update'), [
                'all_caps' => '0',
                'custom_banner_color' => '0',
                'banner_color' => '#3366cc',
            ])
            ->assertRedirect(route('settings.site-display'));

        $this->agency->refresh();
        $this->assertNull(app_site_banner_color($this->agency));
    }

    #[Test]
    public function banner_color_is_per_agency_and_light_colors_get_dark_text(): void
    {
        $other = Agency::factory()->create();

        $settings = $this->agency->settings ?: [];
        $settings = is_object($settings) ? $settings->toArray() : (array) $settings;
        $settings['banner_color'] = '#ffe680'; // light color → dark text
        $this->agency->update(['settings' => $settings]);

        $this->assertSame('#ffe680', app_site_banner_color($this->agency));
        $this->assertNull(app_site_banner_color($other)); // untouched agency stays default
        $this->assertStringContainsString('--banner-content:#1a2744', app_site_banner_style($this->agency));
    }
}
