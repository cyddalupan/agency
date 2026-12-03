<?php

namespace Tests\Feature\BranchUser;

use App\Models\Agency;
use App\Models\Agent;
use App\Models\Applicant;
use App\Models\Branch;
use App\Models\Receivable;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Receivable module branch scoping (Mjolnir: branch user types).
 *
 * Receivable routes are role:admin,super_admin,billing — a branch-locked
 * billing user may file receivables but only for agents of their OWN branch
 * plus main-office (no-branch) agents (mirroring create()). Index hides
 * receivables filed for foreign-branch agents; show on one 404s. Status
 * changes are admin-only, so the status-change tests use a branch-locked
 * ADMIN: single update on a foreign-branch receivable 404s and batch status
 * updates skip them.
 */
class BranchUserReceivableScopeTest extends TestCase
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

    private function receivableFor(Agent $agent, string $code): Receivable
    {
        $applicant = Applicant::factory()->create([
            'agency_id' => $this->agency->id,
            'agent_id'  => $agent->id,
        ]);

        return Receivable::factory()->create([
            'agency_id'    => $this->agency->id,
            'user_id'      => $this->encoder->id,
            'agent_id'     => $agent->id,
            'applicant_id' => $applicant->id,
            'code'         => $code,
            'status'       => Receivable::STATUS_PENDING,
        ]);
    }

    // ─── INDEX SCOPING ───────────────────────────────────────────────

    #[Test]
    public function index_only_lists_own_branch_agent_receivables(): void
    {
        $agentA = Agent::factory()->create(['agency_id' => $this->agency->id, 'branch_id' => $this->branchA->id]);
        $agentB = Agent::factory()->create(['agency_id' => $this->agency->id, 'branch_id' => $this->branchB->id]);

        $own = $this->receivableFor($agentA, '111111');
        $other = $this->receivableFor($agentB, '222222');

        $response = $this->actingAs($this->billingA)
            ->get(route('receivable.index'))
            ->assertOk();

        $response->assertViewHas('receivables', fn ($receivables) => $receivables->contains('id', $own->id));
        $response->assertDontSee('222222');
        $response->assertSee('111111');
    }

    #[Test]
    public function index_includes_main_office_agent_receivables(): void
    {
        $mainOfficeAgent = Agent::factory()->create(['agency_id' => $this->agency->id, 'branch_id' => null]);
        $receivable = $this->receivableFor($mainOfficeAgent, '333333');

        $response = $this->actingAs($this->billingA)
            ->get(route('receivable.index'))
            ->assertOk();

        $response->assertViewHas('receivables', fn ($receivables) => $receivables->contains('id', $receivable->id));
    }

    // ─── SHOW GUARD ──────────────────────────────────────────────────

    #[Test]
    public function cannot_show_receivable_of_other_branch_agent(): void
    {
        $agentB = Agent::factory()->create(['agency_id' => $this->agency->id, 'branch_id' => $this->branchB->id]);
        $other = $this->receivableFor($agentB, '444444');

        $this->actingAs($this->billingA)
            ->get(route('receivable.show', $other))
            ->assertNotFound();
    }

    #[Test]
    public function can_show_receivable_of_own_branch_agent(): void
    {
        $agentA = Agent::factory()->create(['agency_id' => $this->agency->id, 'branch_id' => $this->branchA->id]);
        $own = $this->receivableFor($agentA, '555555');

        $this->actingAs($this->billingA)
            ->get(route('receivable.show', $own))
            ->assertOk();
    }

    // ─── STATUS CHANGE GUARD (admin-only; actor = branch-locked admin) ─

    #[Test]
    public function billing_cannot_change_any_status(): void
    {
        $agentA = Agent::factory()->create(['agency_id' => $this->agency->id, 'branch_id' => $this->branchA->id]);
        $own = $this->receivableFor($agentA, '666666');

        $this->actingAs($this->billingA)
            ->patch(route('receivable.status', $own), ['status' => Receivable::STATUS_RECEIVED])
            ->assertForbidden();
    }

    #[Test]
    public function cannot_update_status_of_other_branch_receivable(): void
    {
        $agentB = Agent::factory()->create(['agency_id' => $this->agency->id, 'branch_id' => $this->branchB->id]);
        $other = $this->receivableFor($agentB, '777777');

        $this->actingAs($this->branchAdminA)
            ->patch(route('receivable.status', $other), ['status' => Receivable::STATUS_RECEIVED])
            ->assertNotFound();
    }

    #[Test]
    public function can_update_status_of_own_branch_receivable(): void
    {
        $agentA = Agent::factory()->create(['agency_id' => $this->agency->id, 'branch_id' => $this->branchA->id]);
        $own = $this->receivableFor($agentA, '888888');

        $this->actingAs($this->branchAdminA)
            ->patch(route('receivable.status', $own), ['status' => Receivable::STATUS_RECEIVED])
            ->assertRedirect(route('receivable.show', $own));

        $this->assertDatabaseHas('receivables', [
            'id'     => $own->id,
            'status' => Receivable::STATUS_RECEIVED,
        ]);
    }

    // ─── BATCH STATUS GUARD ──────────────────────────────────────────

    #[Test]
    public function batch_status_skips_other_branch_receivables(): void
    {
        $agentA = Agent::factory()->create(['agency_id' => $this->agency->id, 'branch_id' => $this->branchA->id]);
        $agentB = Agent::factory()->create(['agency_id' => $this->agency->id, 'branch_id' => $this->branchB->id]);

        $own = $this->receivableFor($agentA, '999999');
        $other = $this->receivableFor($agentB, '101010');

        $this->actingAs($this->branchAdminA)
            ->post(route('receivable.bulk_status'), [
                'ids'    => [$own->id, $other->id],
                'status' => Receivable::STATUS_RECEIVED,
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('receivables', ['id' => $own->id, 'status' => Receivable::STATUS_RECEIVED]);
        $this->assertDatabaseHas('receivables', ['id' => $other->id, 'status' => Receivable::STATUS_PENDING]);
    }
}
