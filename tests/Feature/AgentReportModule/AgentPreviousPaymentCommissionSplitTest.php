<?php

namespace Tests\Feature\AgentReportModule;

use App\Models\Account;
use App\Models\Agency;
use App\Models\Agent;
use App\Models\AgentPreviousPayment;
use App\Models\Branch;
use App\Models\ExpenseRequest;
use App\Models\ExpenseRequestItem;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Cyd 2026-12-03: Agent 1106 (Emelyn Paggao) showed a NEGATIVE balance because
 * her pre-go-live history was uploaded to agent_previous_payments and every row
 * was booked as money PAID to her. Most of those rows are commission she had
 * already earned ("... PD FR. FTW COMM"), so counting them as paid subtracted
 * her own earnings a second time.
 *
 * Reproduction of the live figures:
 *   commission (released)      17,965.00
 *   commission (prev, COMM)   303,877.00
 *   cash advance               27,800.00
 *   backout/repat             152,863.74
 *   item payments              25,000.00
 *   prev payments (non-COMM)   20,200.00
 *
 *   OLD (all prev as paid)   = -168,413.26   <- the reported bug
 *   NEW (COMM as commission) = +135,463.74
 *
 * The report page must render the NEW number, and the commission tab must show
 * the combined commission.
 */
class AgentPreviousPaymentCommissionSplitTest extends TestCase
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

    private function releasedItem(Account $account, float $amount, float $payment = 0): ExpenseRequestItem
    {
        $request = ExpenseRequest::create([
            'agency_id'    => $this->agency->id,
            'user_id'      => $this->user->id,
            'reference_no' => (string) random_int(10000, 99999),
            'date'         => '2026-10-01',
            'status'       => ExpenseRequest::STATUS_RELEASED,
            'branch_id'    => $this->branch->id,
        ]);

        return ExpenseRequestItem::create([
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
    public function commission_labelled_previous_payments_raise_the_balance_instead_of_lowering_it(): void
    {
        $fitToWork = $this->account('Fit to work');
        $cashAdvance = $this->account('Cash advance');

        $this->releasedItem($fitToWork, 17965.00);
        $this->releasedItem($cashAdvance, 27800.00);
        // ₱25,000 of the released lines were already paid out (live: item payments).
        $this->releasedItem($fitToWork, 25000.00, 25000.00);

        // Commission already earned pre-go-live: must ADD to the balance.
        $this->previousPayment(303877.00, 'JENNYLYN ACABA PD FR. FTW COMM');
        // A genuine payment to the agent: must SUBTRACT.
        $this->previousPayment(20200.00, 'MAE JARANGUE REPLACEMENT FOR VANESSA MALICIA');

        \App\Models\AgentDeduction::create([
            'agency_id' => $this->agency->id,
            'agent_id'  => $this->agent->id,
            'account'   => \App\Models\AgentDeduction::ACCOUNT_DEDUCTION,
            'amount'    => 152863.74,
            'date'      => '2026-10-01',
        ]);

        $this->actingAs($this->user);

        $controller = app(\App\Http\Controllers\AgentReportController::class);
        $method = new \ReflectionMethod($controller, 'buildReportRows');
        $method->setAccessible(true);

        $rows = $method->invoke(
            $controller,
            \App\Models\Agent::where('agency_id', $this->agency->id)->get(),
            new \App\Services\CurrencyConverter(),
            $this->agent->id
        );

        $row = $rows->first();

        $this->assertSame('EMELYN PAGGAO', $row['agent']);
        $this->assertEqualsWithDelta(321842.00, $row['commission'], 0.01,
            'Commission must include the commission-labelled previous payments.');
        // ₱20,200 previous non-COMM payment + ₱25,000 item payment.
        // The ₱303,877 COMM row must NOT be here.
        $this->assertEqualsWithDelta(45200.00, $row['payments'], 0.01,
            'Only genuine payments count as paid; commission is excluded.');
        $this->assertEqualsWithDelta(135463.74, $row['balance'], 0.01,
            'Balance must be positive: CA + backout - paid, with commission credited.');
        $this->assertGreaterThan(0, $row['balance'],
            'Regression: agent 1106 was reported at -168,413.26 before this fix.');
    }
}
