<?php

namespace Tests\Feature\AgentReportModule;

use App\Models\Agency;
use App\Models\Agent;
use App\Models\AgentPreviousPayment;
use App\Models\StartingBalance;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Cyd 2026-12-18: the reconciliation note above the Previous Payment table
 * (the yellow "N opening balance(s) are missing from this ledger" warning and
 * its sub-text) must no longer show on the tab.
 */
class PreviousPaymentNoteRemovedTest extends TestCase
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

    #[Test]
    public function previous_payment_tab_does_not_show_the_reconciliation_note(): void
    {
        $agent = Agent::factory()->create(['agency_id' => $this->agency->id]);

        // One opening balance with no matching ledger row => the old warning
        // ("1 opening balance(s) are missing from this ledger") used to show.
        StartingBalance::create([
            'agency_id' => $this->agency->id,
            'agent_id'  => $agent->id,
            'date'      => '2024-05-10',
            'account'   => StartingBalance::ACCOUNT,
            'amount'    => 1000.00,
        ]);

        AgentPreviousPayment::create([
            'agency_id' => $this->agency->id,
            'agent_id'  => $agent->id,
            'date'      => '2024-06-01',
            'currency'  => 'PHP',
            'kind'      => AgentPreviousPayment::KIND_PAYMENT,
            'amount'    => 500.00,
            'particular' => 'Previous payment row',
        ]);

        $this->actingAs($this->user)
            ->get(route('agent_report.index', ['tab' => 'previous-payments']))
            ->assertOk()
            ->assertSee('Previous Payment')
            ->assertDontSee('opening balance(s) are missing from this ledger')
            ->assertDontSee('Starting balances recorded for this agency have no matching row')
            ->assertDontSee('Reconciled with legacy starting balances');
    }
}
