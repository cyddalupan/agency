<?php

namespace Tests\Feature\BranchUser;

use App\Models\Account;
use App\Models\Agency;
use App\Models\Branch;
use App\Models\ExpenseRequest;
use App\Models\ExpenseRequestItem;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Expense & Payments module branch scoping (Mjolnir: branch user types).
 *
 * Expense routes are role:admin,super_admin,billing — a branch-locked billing
 * user (branch_id > 0) may use the module but only for requests of their OWN
 * branch (ExpenseRequest.branch_id). Index hides other branches; show on a
 * foreign-branch request 404. Admins are branch-locked too when they carry a
 * branch_id (rule changed in c0125113); only super_admin and branch-less main
 * office accounts are unrestricted. Status changes are admin-only, so the
 * status-change tests use a branch-locked ADMIN (branch_id > 0, user_type
 * admin): single update on a foreign-branch request 404s and batch status
 * updates silently skip foreign-branch ids.
 */
class BranchUserExpenseScopeTest extends TestCase
{
    use RefreshDatabase;

    private Agency $agency;
    private Branch $branchA;
    private Branch $branchB;
    private User $billingA; // branch-locked billing (view/filing only)
    private User $branchAdminA; // branch-locked admin (status changes)
    private User $encoder;

    protected function setUp(): void
    {
        parent::setUp();

        $this->agency = Agency::factory()->create();
        $this->branchA = Branch::factory()->create(['agency_id' => $this->agency->id, 'name' => 'CEBU Branch']);
        $this->branchB = Branch::factory()->create(['agency_id' => $this->agency->id, 'name' => 'MAKATI Branch']);

        $this->encoder = User::factory()->create([
            'agency_id' => $this->agency->id,
            'user_type' => 'admin',
        ]);
        $this->billingA = User::factory()->create([
            'agency_id' => $this->agency->id,
            'user_type' => 'billing',
            'branch_id' => $this->branchA->id,
        ]);
        // Branch-locked admin: branch_id > 0 and not super_admin means
        // isBranchLocked() applies, but user_type admin passes the
        // admin-only status-change guard.
        $this->branchAdminA = User::factory()->create([
            'agency_id' => $this->agency->id,
            'user_type' => 'admin',
            'branch_id' => $this->branchA->id,
        ]);
    }

    private function makeRequest(Branch $branch, string $ref): ExpenseRequest
    {
        $request = ExpenseRequest::create([
            'agency_id'    => $this->agency->id,
            'user_id'      => $this->encoder->id,
            'branch_id'    => $branch->id,
            'reference_no' => $ref,
            'date'         => now()->toDateString(),
            'status'       => ExpenseRequest::STATUS_PENDING,
        ]);

        $account = Account::factory()->create(['agency_id' => $this->agency->id]);

        ExpenseRequestItem::create([
            'expense_request_id' => $request->id,
            'charge'             => 'office',
            'agent_id'           => null,
            'applicant_id'       => null,
            'currency'           => 'PHP',
            'amount'             => 100.00,
            'account_id'         => $account->id,
            'particular'         => 'Branch scope item',
        ]);

        return $request;
    }

    // ─── INDEX SCOPING ───────────────────────────────────────────────

    #[Test]
    public function index_only_lists_own_branch_requests(): void
    {
        $own = $this->makeRequest($this->branchA, 'REF-OWN-1001');
        $this->makeRequest($this->branchB, 'REF-OTHER-2001');

        $response = $this->actingAs($this->billingA)
            ->get(route('expense_request.index'))
            ->assertOk();

        $response->assertViewHas('requests', fn ($requests) => $requests->contains('id', $own->id));
        $response->assertDontSee('REF-OTHER-2001');
        $response->assertSee('REF-OWN-1001');
    }

    // ─── SHOW GUARD ──────────────────────────────────────────────────

    #[Test]
    public function cannot_show_other_branch_request(): void
    {
        $other = $this->makeRequest($this->branchB, 'REF-OTHER-2002');

        $this->actingAs($this->billingA)
            ->get(route('expense_request.show', $other))
            ->assertNotFound();
    }

    #[Test]
    public function can_show_own_branch_request(): void
    {
        $own = $this->makeRequest($this->branchA, 'REF-OWN-1002');

        $this->actingAs($this->billingA)
            ->get(route('expense_request.show', $own))
            ->assertOk();
    }

    // ─── STATUS CHANGE GUARD (admin-only; actor = branch-locked admin) ─

    #[Test]
    public function billing_cannot_change_any_status(): void
    {
        $own = $this->makeRequest($this->branchA, 'REF-OWN-1003');

        $this->actingAs($this->billingA)
            ->patch(route('expense_request.status', $own), ['status' => ExpenseRequest::STATUS_APPROVED])
            ->assertForbidden();
    }

    #[Test]
    public function cannot_update_status_of_other_branch_request(): void
    {
        $other = $this->makeRequest($this->branchB, 'REF-OTHER-2003');

        $this->actingAs($this->branchAdminA)
            ->patch(route('expense_request.status', $other), ['status' => ExpenseRequest::STATUS_APPROVED])
            ->assertNotFound();
    }

    #[Test]
    public function can_update_status_of_own_branch_request(): void
    {
        $own = $this->makeRequest($this->branchA, 'REF-OWN-1004');

        $this->actingAs($this->branchAdminA)
            ->patch(route('expense_request.status', $own), ['status' => ExpenseRequest::STATUS_APPROVED])
            ->assertRedirect(route('expense_request.show', $own));

        $this->assertDatabaseHas('expense_requests', [
            'id'     => $own->id,
            'status' => ExpenseRequest::STATUS_APPROVED,
        ]);
    }

    // ─── BATCH STATUS GUARD ──────────────────────────────────────────

    #[Test]
    public function batch_status_skips_other_branch_ids(): void
    {
        $own = $this->makeRequest($this->branchA, 'REF-OWN-1005');
        $other = $this->makeRequest($this->branchB, 'REF-OTHER-2005');

        $this->actingAs($this->branchAdminA)
            ->post(route('expense_request.bulk_status'), [
                'ids'    => [$own->id, $other->id],
                'status' => ExpenseRequest::STATUS_APPROVED,
            ])
            ->assertRedirect();

        // Own-branch request changed; foreign-branch request untouched.
        $this->assertDatabaseHas('expense_requests', ['id' => $own->id, 'status' => ExpenseRequest::STATUS_APPROVED]);
        $this->assertDatabaseHas('expense_requests', ['id' => $other->id, 'status' => ExpenseRequest::STATUS_PENDING]);
    }
}
