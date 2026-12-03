<?php

namespace Tests\Feature\AgentReportModule;

use App\Models\Account;
use App\Models\Agency;
use App\Models\Agent;
use App\Models\AgentDeduction;
use App\Models\AgentPreviousPayment;
use App\Models\Branch;
use App\Models\ExpenseRequest;
use App\Models\ExpenseRequestItem;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Cyd 2026-12-03: the client screenshotted the AGENT LEDGER page (agents-report/
 * ledger/{agent}) still showing -168,413.26 for Emelyn Paggao (agent 1106) after
 * the Agents Report TABLE had been fixed.
 *
 * There are two independent balance builders:
 *   buildReportRows()    - the Agents Report table
 *   agentLedgerData()    - the single-agent Agent Ledger drill-down
 * The commission split was applied only to the first, so the two screens
 * disagreed. This test pins the ledger to the same figures.
 */
class AgentLedgerPreviousPaymentCommissionSplitTest extends TestCase
{
    use RefreshDatabase;

    private Agency $agency;
    private User $user;
    private Branch $branch;
    private Agent $agent;

    protected function setUp(): void
    {
        parent::setUp();

        $this->agency = Agency::factory()->create(['subdomain' => 'gulf']);
        $this->branch = Branch::factory()->create(['agency_id' => $this->agency->id, 'name' => 'PANGASINAN']);
        $this->user = User::factory()->create([
            'agency_id' => $this->agency->id,
            'user_type' => 'admin',
        ]);
        $this->agent = Agent::factory()->create([
            'agency_id' => $this->agency->id,
            'branch_id' => $this->branch->id,
            'name'      => 'EMELYN PAGGAO',
        ]);
    }

    private function account(string $name): Account
    {
        return Account::factory()->create([
            'agency_id' => $this->agency->id,
            'name'      => $name,
        ]);
    }

    private function releasedItem(Account $account, float $amount, float $payment = 0): void
    {
        $request = ExpenseRequest::create([
            'agency_id'    => $this->agency->id,
            'user_id'      => $this->user->id,
            'reference_no' => (string) random_int(10000, 99999),
            'date'         => '2026-10-01',
            'status'       => ExpenseRequest::STATUS_RELEASED,
            'branch_id'    => $this->branch->id,
        ]);

        ExpenseRequestItem::create([
            'expense_request_id' => $request->id,
            'branch_id'          => $this->branch->id,
            'charge'             => 'agent',
            'agent_id'           => $this->agent->id,
            'currency'           => 'PHP',
            'amount'             => $amount,
            'payment'            => $payment,
            'status'             => ExpenseRequest::STATUS_RELEASED,
            'account_id'         => $account->id,
            'particular'         => 'test line',
        ]);
    }

    private function previousPayment(float $amount, string $particular): void
    {
        AgentPreviousPayment::create([
            'agency_id'  => $this->agency->id,
            'agent_id'   => $this->agent->id,
            'date'       => '2026-10-01',
            'amount'     => $amount,
            'currency'   => 'PHP',
            'particular' => $particular,
        ]);
    }

    #[Test]
    public function the_agent_ledger_credits_commission_labelled_previous_payments(): void
    {
        $fitToWork = $this->account('Fit to work');
        $cashAdvance = $this->account('Cash advance');

        $this->releasedItem($fitToWork, 17965.00);
        $this->releasedItem($cashAdvance, 27800.00);
        $this->releasedItem($fitToWork, 25000.00, 25000.00);

        $this->previousPayment(303877.00, 'JENNYLYN ACABA PD FR. FTW COMM');
        $this->previousPayment(20200.00, 'MAE JARANGUE REPLACEMENT FOR VANESSA MALICIA');

        AgentDeduction::create([
            'agency_id' => $this->agency->id,
            'agent_id'  => $this->agent->id,
            'account'   => AgentDeduction::ACCOUNT_DEDUCTION,
            'amount'    => 152863.74,
            'date'      => '2026-10-01',
        ]);

        $this->actingAs($this->user);

        $controller = app(\App\Http\Controllers\AgentReportController::class);
        $method = new \ReflectionMethod($controller, 'agentLedgerData');
        $method->setAccessible(true);

        $data = $method->invoke($controller, $this->agent->fresh());

        $this->assertEqualsWithDelta(321842.00, $data['totalCommission'], 0.01,
            'Total Commission must include commission-labelled previous payments.');
        $this->assertEqualsWithDelta(45200.00, $data['totalPayment'], 0.01,
            'Only genuine payments count: 20,200 previous + 25,000 item payment.');
        $this->assertEqualsWithDelta(135463.74, $data['balance'], 0.01,
            'Agent Ledger balance must match the Agents Report table.');
        $this->assertGreaterThan(0, $data['balance'],
            'Regression: the client screenshot showed -168,413.26 on this page.');

        // The client's next complaint (Cyd 2026-12-03): the total said 321,842.00
        // but the ROWS under it only added to 17,965.00, because the previous
        // commission was folded into the total without being listed.
        $listed = $data['releasedCommission']->sum(fn ($i) => $i->netAmount())
            + $data['previousCommissionRows']->sum('amount');
        $this->assertCount(1, $data['previousCommissionRows'],
            'Previous commission rows must be listed in the Released Commission table.');
        $this->assertEqualsWithDelta($data['totalCommission'], $listed, 0.01,
            'The Released Commission ROWS must add up to the displayed Total Commission.');
    }

    #[Test]
    public function the_ledger_and_the_agents_table_report_the_same_balance(): void
    {
        $fitToWork = $this->account('Fit to work');
        $cashAdvance = $this->account('Cash advance');

        $this->releasedItem($fitToWork, 17965.00);
        $this->releasedItem($cashAdvance, 27800.00);
        $this->releasedItem($fitToWork, 25000.00, 25000.00);
        $this->previousPayment(303877.00, 'JENNYLYN ACABA PD FR. FTW COMM');
        $this->previousPayment(20200.00, 'MAE JARANGUE REPLACEMENT FOR VANESSA MALICIA');

        AgentDeduction::create([
            'agency_id' => $this->agency->id,
            'agent_id'  => $this->agent->id,
            'account'   => AgentDeduction::ACCOUNT_DEDUCTION,
            'amount'    => 152863.74,
            'date'      => '2026-10-01',
        ]);

        $this->actingAs($this->user);

        $controller = app(\App\Http\Controllers\AgentReportController::class);

        $ledgerMethod = new \ReflectionMethod($controller, 'agentLedgerData');
        $ledgerMethod->setAccessible(true);
        $ledger = $ledgerMethod->invoke($controller, $this->agent->fresh());

        $rowsMethod = new \ReflectionMethod($controller, 'buildReportRows');
        $rowsMethod->setAccessible(true);
        $rows = $rowsMethod->invoke(
            $controller,
            Agent::where('agency_id', $this->agency->id)->get(),
            new \App\Services\CurrencyConverter(),
            $this->agent->id
        );
        $table = $rows->first();

        $this->assertEqualsWithDelta($table['balance'], $ledger['balance'], 0.01,
            'The Agents Report table and the Agent Ledger drill-down must agree.');
        $this->assertEqualsWithDelta($table['commission'], $ledger['totalCommission'], 0.01,
            'Commission must agree across both screens.');
    }

    #[Test]
    public function a_com_typo_still_counts_as_commission(): void
    {
        // The client's data has "FTW COM" (one M) on agent 1220. Matching only
        // "COMM" booked that PHP 5,000 as money paid and made the balance -5,000.
        $fitToWork = $this->account('Fit to work');
        $cashAdvance = $this->account('Cash advance');

        $this->releasedItem($fitToWork, 5000.00);
        $this->previousPayment(5000.00, 'JENALYN LINDA PAYMENT FR. FTW COM');

        $this->actingAs($this->user);

        $controller = app(\App\Http\Controllers\AgentReportController::class);
        $method = new \ReflectionMethod($controller, 'agentLedgerData');
        $method->setAccessible(true);
        $data = $method->invoke($controller, $this->agent->fresh());

        $this->assertEqualsWithDelta(10000.00, $data['totalCommission'], 0.01,
            '"COM" must be read as commission, the same as "COMM".');
        $this->assertEqualsWithDelta(0.00, $data['totalPayment'], 0.01);
        $this->assertEqualsWithDelta(0.00, $data['balance'], 0.01,
            'Regression: this row used to make the balance -5,000.00.');
    }
}
