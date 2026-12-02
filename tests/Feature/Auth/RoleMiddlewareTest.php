<?php

namespace Tests\Feature\Auth;

use App\Models\Agency;
use App\Models\User;
use App\Models\Employer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class RoleMiddlewareTest extends TestCase
{
    use RefreshDatabase;

    private Agency $agency;

    protected function setUp(): void
    {
        parent::setUp();

        $this->agency = Agency::factory()->create();
    }

    // ─── ROLE MIDDLEWARE: ADMIN ──────────────────────────────────────

    #[Test]
    public function admin_can_access_admin_routes(): void
    {
        $user = User::factory()->create([
            'agency_id' => $this->agency->id,
            'user_type' => 'admin',
        ]);

        $response = $this->actingAs($user)->get(route('employers.index'));

        $response->assertOk();
    }

    #[Test]
    public function admin_can_access_billing_routes(): void
    {
        $user = User::factory()->create([
            'agency_id' => $this->agency->id,
            'user_type' => 'admin',
        ]);

        $response = $this->actingAs($user)->get(route('bills.index'));

        $response->assertOk();
    }

    // ─── ROLE-BASED ACCESS RESTRICTIONS ─────────────────────────────

    #[Test]
    public function billing_user_can_access_billing_routes(): void
    {
        $user = User::factory()->create([
            'agency_id' => $this->agency->id,
            'user_type' => 'billing',
        ]);

        $response = $this->actingAs($user)->get(route('bills.index'));

        $response->assertOk();
    }

    #[Test]
    public function billing_user_is_gated_by_the_module_denylist_not_by_applicants(): void
    {
        $user = User::factory()->create([
            'agency_id' => $this->agency->id,
            'user_type' => 'billing',
        ]);

        // ModuleAccess: Accounting is "admin MINUS ACCOUNTING_DENIED", and
        // `applicants` is not on that denylist. Billing therefore reaches the
        // applicant list by design — this test used to assert 403 on it, which
        // was never true of the shipped module map. What actually separates
        // billing from admin is the denylist, so assert THAT: the applicant
        // list opens, and a denied module such as Settings does not.
        $this->actingAs($user)->get(route('applicants.index'))->assertOk();

        $this->actingAs($user)->get(route('settings.index'))
            ->assertForbidden();

        $this->actingAs($user)->get(route('status-codes.index'))
            ->assertForbidden();
    }

    #[Test]
    public function staff_user_cannot_access_billing_routes(): void
    {
        $user = User::factory()->create([
            'agency_id' => $this->agency->id,
            'user_type' => 'staff',
        ]);

        $response = $this->actingAs($user)->get(route('bills.index'));

        $response->assertForbidden();
    }

    #[Test]
    public function report_viewer_can_view_employers_list_but_not_manage(): void
    {
        $user = User::factory()->create([
            'agency_id' => $this->agency->id,
            'user_type' => 'report_viewer',
        ]);

        // Rest of Account keeps read access to the FRA list (client 2026-10-07);
        // adding/importing FRAs is reserved for Admin + Accounting.
        $this->actingAs($user)->get(route('employers.index'))->assertOk();
        $this->actingAs($user)->get(route('employers.create'))->assertForbidden();
    }

    #[Test]
    public function recruiter_can_access_applicant_routes(): void
    {
        $user = User::factory()->create([
            'agency_id' => $this->agency->id,
            'user_type' => 'recruiter',
        ]);

        $response = $this->actingAs($user)->get(route('applicants.index'));

        $response->assertOk();
    }

    #[Test]
    public function recruiter_cannot_access_billing_routes(): void
    {
        $user = User::factory()->create([
            'agency_id' => $this->agency->id,
            'user_type' => 'recruiter',
        ]);

        $response = $this->actingAs($user)->get(route('bills.index'));

        $response->assertForbidden();
    }

    #[Test]
    public function processor_can_view_employers_but_not_add_or_bulk(): void
    {
        $user = User::factory()->create([
            'agency_id' => $this->agency->id,
            'user_type' => 'processor',
        ]);

        // FRA Module card (2026-10-07): Processing keeps the list, loses Add/Bulk.
        $this->actingAs($user)->get(route('employers.index'))->assertOk();
        $this->actingAs($user)->get(route('employers.create'))->assertForbidden();
        $this->actingAs($user)->get(route('employers.bulk'))->assertForbidden();
    }

    // ─── SUPER ADMIN ACCESS ─────────────────────────────────────────

    #[Test]
    public function super_admin_can_access_all_routes(): void
    {
        $user = User::factory()->create([
            'agency_id' => null,
            'user_type' => 'super_admin',
        ]);

        $response = $this->actingAs($user)->get(route('dashboard'));

        $response->assertOk();
    }

    // ─── GUEST RESTRICTIONS ─────────────────────────────────────────

    #[Test]
    public function unauthenticated_user_is_redirected_to_login(): void
    {
        $response = $this->get(route('employers.index'));

        $response->assertRedirect(route('login'));
    }

    // ─── MIDDLEWARE REGISTRATION ────────────────────────────────────

    #[Test]
    public function role_middleware_is_registered_in_kernel(): void
    {
        $middleware = app('router')->getMiddleware();

        $this->assertArrayHasKey('role', $middleware,
            'The role middleware alias "role" must be registered in bootstrap/app.php'
        );
    }

    #[Test]
    public function role_or_middleware_is_registered(): void
    {
        $middleware = app('router')->getMiddleware();

        // Either a generic 'role' middleware or specific role aliases should be registered
        $hasRoleMiddleware = isset($middleware['role']);
        $hasCanMiddleware = isset($middleware['can']);

        $this->assertTrue($hasRoleMiddleware,
            'The role middleware alias "role" must be registered in bootstrap/app.php'
        );
    }
}
