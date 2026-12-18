<?php

namespace Tests\Feature\AgentReportModule;

use App\Models\Agency;
use App\Models\Agent;
use App\Models\AgentDeduction;
use App\Models\Applicant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class AgentDeductionTest extends TestCase
{
    use RefreshDatabase;

    private Agency $agency;
    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->agency = Agency::factory()->create(['subdomain' => 'gulf']);
        $this->user = User::factory()->create([
            'agency_id' => $this->agency->id,
            'user_type' => 'admin',
        ]);
    }

    private function makeAgent(): Agent
    {
        return Agent::factory()->create(['agency_id' => $this->agency->id]);
    }

    private function validPayload(Agent $agent, array $overrides = []): array
    {
        return array_merge([
            'agency_id'    => $this->agency->id,
            'user_id'      => $this->user->id,
            'date'         => now()->toDateString(),
            'account'      => AgentDeduction::ACCOUNT_DEDUCTION,
            'agent_id'     => $agent->id,
            'applicant_id' => null,
            'amount'       => 2500.00,
            'particular'   => 'Penalty for late placement',
        ], $overrides);
    }

    // ---------- Access control ----------

    #[Test]
    public function unauthenticated_user_cannot_access_deduction_create(): void
    {
        $this->get(route('agent_report.deduction.create'))->assertRedirect(route('login'));
    }

    #[Test]
    public function unauthorized_role_cannot_access_deduction_create(): void
    {
        $staff = User::factory()->create([
            'agency_id' => $this->agency->id,
            'user_type' => 'staff',
        ]);
        $this->actingAs($staff)
            ->get(route('agent_report.deduction.create'))
            ->assertForbidden();
    }

    // ---------- Store ----------

    #[Test]
    public function store_creates_a_deduction_entry(): void
    {
        $agent = $this->makeAgent();

        $this->actingAs($this->user)
            ->post(route('agent_report.deduction.store'), $this->validPayload($agent))
            ->assertRedirect();

        $this->assertDatabaseHas('agent_deductions', [
            'agency_id'   => $this->agency->id,
            'user_id'     => $this->user->id,
            'agent_id'    => $agent->id,
            'account'     => AgentDeduction::ACCOUNT_DEDUCTION,
            'amount'      => 2500.00,
            'particular'  => 'Penalty for late placement',
        ]);
    }

    #[Test]
    public function store_always_forces_account_to_deduction(): void
    {
        $agent = $this->makeAgent();

        // The account dropdown is gone; even a stale 'Paid'/'Refund' payload saves as Deduction.
        $this->actingAs($this->user)
            ->post(route('agent_report.deduction.store'), $this->validPayload($agent, ['account' => 'Paid']))
            ->assertRedirect();

        $this->assertDatabaseHas('agent_deductions', [
            'agent_id' => $agent->id,
            'account'  => AgentDeduction::ACCOUNT_DEDUCTION,
        ]);
    }

    #[Test]
    public function amount_accepts_zero_but_not_negative(): void
    {
        // Cyd 2026-12-18: a deduction may be encoded with amount 0.
        $agent = $this->makeAgent();

        $this->actingAs($this->user)
            ->post(route('agent_report.deduction.store'), $this->validPayload($agent, ['amount' => 0]))
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $this->assertDatabaseHas('agent_deductions', [
            'agent_id' => $agent->id,
            'amount'   => 0,
        ]);

        $this->actingAs($this->user)
            ->post(route('agent_report.deduction.store'), $this->validPayload($agent, ['amount' => -5]))
            ->assertSessionHasErrors('amount');

        $this->assertDatabaseCount('agent_deductions', 1);
    }

    #[Test]
    public function update_accepts_zero_amount(): void
    {
        // Cyd 2026-12-18: editing a deduction to amount 0 must save.
        $agent = $this->makeAgent();
        $deduction = AgentDeduction::create($this->validPayload($agent, ['amount' => 2500.00]));

        $this->actingAs($this->user)
            ->put(route('agent_report.deduction.update', $deduction), [
                'date'       => $deduction->date->toDateString(),
                'amount'     => 0,
                'particular' => 'Zeroed out',
            ])
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $this->assertDatabaseHas('agent_deductions', [
            'id'     => $deduction->id,
            'amount' => 0,
        ]);
    }

    #[Test]
    public function update_rejects_negative_amount(): void
    {
        $agent = $this->makeAgent();
        $deduction = AgentDeduction::create($this->validPayload($agent, ['amount' => 2500.00]));

        $this->actingAs($this->user)
            ->put(route('agent_report.deduction.update', $deduction), [
                'date'       => $deduction->date->toDateString(),
                'amount'     => -1,
                'particular' => 'Negative',
            ])
            ->assertSessionHasErrors('amount');

        $this->assertDatabaseHas('agent_deductions', [
            'id'     => $deduction->id,
            'amount' => 2500.00,
        ]);
    }

    #[Test]
    public function applicant_dropdown_is_sorted_by_first_name_then_last_name(): void
    {
        // Cyd 2026-12-18: the dropdown labels applicants "First Middle Last",
        // so the list must be alphabetical in that same order.
        $agent = $this->makeAgent();

        $last = Applicant::factory()->create([
            'agency_id'   => $this->agency->id,
            'agent_id'    => $agent->id,
            'first_name'  => 'Zara',
            'last_name'   => 'Alpha',
        ]);
        $first = Applicant::factory()->create([
            'agency_id'   => $this->agency->id,
            'agent_id'    => $agent->id,
            'first_name'  => 'Ana',
            'last_name'   => 'Zulu',
        ]);

        $response = $this->actingAs($this->user)
            ->get(route('agent_report.deduction.create'))
            ->assertOk();

        $html = $response->getContent();
        $posAna  = strpos($html, (string) $first->full_name);
        $posZara = strpos($html, (string) $last->full_name);

        $this->assertNotFalse($posAna);
        $this->assertNotFalse($posZara);
        $this->assertLessThan($posZara, $posAna, 'Applicant with first name Ana must appear before Zara.');
    }

    #[Test]
    public function agent_must_belong_to_the_same_agency(): void
    {
        $otherAgency = Agency::factory()->create();
        $otherAgent = Agent::factory()->create(['agency_id' => $otherAgency->id]);

        $this->actingAs($this->user)
            ->post(route('agent_report.deduction.store'), $this->validPayload($otherAgent))
            ->assertNotFound(); // agency mismatch -> 404 (Receivable pattern)

        $this->assertDatabaseCount('agent_deductions', 0);
    }

    #[Test]
    public function applicant_must_belong_to_the_selected_agent(): void
    {
        $agentA = $this->makeAgent();
        $agentB = $this->makeAgent();
        $applicant = Applicant::factory()->create([
            'agency_id' => $this->agency->id,
            'agent_id'  => $agentB->id,
        ]);

        $this->actingAs($this->user)
            ->post(route('agent_report.deduction.store'), $this->validPayload($agentA, ['applicant_id' => $applicant->id]))
            ->assertSessionHasErrors('applicant_id');

        $this->assertDatabaseCount('agent_deductions', 0);
    }

    // ---------- List / tab ----------

    #[Test]
    public function deductions_tab_lists_entries_and_filters_by_agent(): void
    {
        $agentA = $this->makeAgent();
        $agentB = $this->makeAgent();

        AgentDeduction::create($this->validPayload($agentA, ['particular' => 'Deduction for A']));
        AgentDeduction::create($this->validPayload($agentB, ['particular' => 'Deduction for B']));

        $this->actingAs($this->user)
            ->get(route('agent_report.index', ['tab' => 'deductions']))
            ->assertOk()
            ->assertSee('Deduction for A')
            ->assertSee('Deduction for B');

        $this->actingAs($this->user)
            ->get(route('agent_report.index', ['tab' => 'deductions', 'agent_id' => $agentA->id]))
            ->assertOk()
            ->assertSee('Deduction for A')
            ->assertDontSee('Deduction for B');
    }

    // ---------- Totals (Cyd 2026-11-01) ----------

    #[Test]
    public function deductions_tab_shows_total_amount_at_the_bottom(): void
    {
        $agent = $this->makeAgent();

        AgentDeduction::create($this->validPayload($agent, ['amount' => 16000.00]));
        AgentDeduction::create($this->validPayload($agent, ['amount' => 250.75]));

        $this->actingAs($this->user)
            ->get(route('agent_report.index', ['tab' => 'deductions']))
            ->assertOk()
            ->assertSee('Total Deductions')
            ->assertSee('₱16,000.00')
            ->assertSee('₱250.75')
            ->assertSee('₱16,250.75');
    }

    #[Test]
    public function deductions_total_follows_the_agent_filter(): void
    {
        $agentA = $this->makeAgent();
        $agentB = $this->makeAgent();

        AgentDeduction::create($this->validPayload($agentA, ['amount' => 1000.00]));
        AgentDeduction::create($this->validPayload($agentB, ['amount' => 5000.00]));

        $this->actingAs($this->user)
            ->get(route('agent_report.index', ['tab' => 'deductions', 'agent_id' => $agentA->id]))
            ->assertOk()
            ->assertSee('Total Deductions')
            ->assertSee('₱1,000.00')
            ->assertDontSee('₱6,000.00');
    }

    // ---------- Agency isolation ----------

    #[Test]
    public function deductions_are_scoped_to_current_agency(): void
    {
        $otherAgency = Agency::factory()->create();
        $otherAgent = Agent::factory()->create(['agency_id' => $otherAgency->id]);
        AgentDeduction::create($this->validPayload($otherAgent, [
            'agency_id' => $otherAgency->id,
            'particular' => 'Foreign deduction',
        ]));

        $this->actingAs($this->user)
            ->get(route('agent_report.index', ['tab' => 'deductions']))
            ->assertOk()
            ->assertDontSee('Foreign deduction');
    }
}
