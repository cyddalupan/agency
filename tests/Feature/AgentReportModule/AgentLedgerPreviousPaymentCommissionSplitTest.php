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
use App\Http\Controllers\AgentReportController;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The Agent Ledger drill-down (agents-report/ledger/{agent}) builds its totals
 * separately from the Agents Report table. Both must apply the same `kind` rule,
 * or the client sees one number in the list and another after clicking through —
 * which is exactly what happened on 2026-12-03 and cost several rounds of
 * "still not fixed".
 *
 * Every table on the ledger must also LIST the rows its total claims, so the
 * reader can add the column up themselves.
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

    private function previousRow(float $amount, string $particular, string $kind): void
    {
        AgentPreviousPayment::create([
            'agency_id'  => $this->agency->id,
            'agent_id'   => $this->agent->id,
            'date'       => '2026-10-01',
            'amount'     => $amount,
            'currency'   => 'PHP',
            'kind'       => $kind,
            'particular' => $particular,
        ]);
    }

    private function ledger(): array
    {
        $this->actingAs($this->user);

        $controller = app(AgentReportController::class);
        $method = new \ReflectionMethod($controller, 'agentLedgerData');
        $method->setAccessible(true);

        return $method->invoke($controller, $this->agent->fresh());
    }

    #[Test]
    public function the_ledger_credits_commission_releases_and_pays_only_deductions(): void
    {
        $fitToWork = $this->account('Fit to work');

        $this->releasedItem($fitToWork, 17965.00);
        $this->previousRow(869123.00, 'FULL COMM - RELEASED', AgentPreviousPayment::KIND_COMMISSION);
        $this->previousRow(324077.00, 'JENNYLYN ACABA PD. FR. FTW COMM', AgentPreviousPayment::KIND_PAYMENT);

        $data = $this->ledger();

        $this->assertEqualsWithDelta(887088.00, $data['totalCommission'], 0.01,
            'Commission must include the imported releases.');
        $this->assertEqualsWithDelta(324077.00, $data['totalPayment'], 0.01,
            'Payment must include the imported deductions.');
    }

    #[Test]
    public function the_ledger_and_the_report_table_always_agree(): void
    {
        $fitToWork = $this->account('Fit to work');
        $cashAdvance = $this->account('Cash advance');

        $this->releasedItem($fitToWork, 17965.00);
        $this->releasedItem($cashAdvance, 27800.00);

        $this->previousRow(869123.00, 'FULL COMM - RELEASED', AgentPreviousPayment::KIND_COMMISSION);
        $this->previousRow(324077.00, 'JENALYN LINDA PAYMENT FR. FTW COM', AgentPreviousPayment::KIND_PAYMENT);
        $this->previousRow(20200.00, 'MAE JARANGUE REPLACEMENT FOR VANESSA MALICIA', AgentPreviousPayment::KIND_PAYMENT);

        $this->actingAs($this->user);
        $controller = app(AgentReportController::class);

        $tableMethod = new \ReflectionMethod($controller, 'buildReportRows');
        $tableMethod->setAccessible(true);
        $table = $tableMethod->invoke(
            $controller,
            Agent::where('agency_id', $this->agency->id)->get(),
            new \App\Services\CurrencyConverter(),
            $this->agent->id
        )->first();

        $ledger = $this->ledger();

        $this->assertEqualsWithDelta($table['commission'], $ledger['totalCommission'], 0.01,
            'Table commission and ledger commission must match.');
        $this->assertEqualsWithDelta($table['payments'], $ledger['totalPayment'], 0.01,
            'Table payments and ledger payment must match.');
        $this->assertEqualsWithDelta($table['balance'], $ledger['balance'], 0.01,
            'Table balance and ledger balance must match. This is the 2026-12-03 bug.');
    }

    #[Test]
    public function every_commission_row_is_listed_so_the_total_can_be_added_up(): void
    {
        $fitToWork = $this->account('Fit to work');

        $this->releasedItem($fitToWork, 17965.00);
        // Three separate releases: all must appear as their own rows.
        $this->previousRow(25000.00, 'APPLICANT ONE - FTW', AgentPreviousPayment::KIND_COMMISSION);
        $this->previousRow(12500.00, 'APPLICANT ONE - DEP', AgentPreviousPayment::KIND_COMMISSION);
        $this->previousRow(9827.00, 'APPLICANT TWO - FTW', AgentPreviousPayment::KIND_COMMISSION);

        $data = $this->ledger();

        $listed = collect($data['previousCommissionRows'])->sum('amount');
        $this->assertEqualsWithDelta(47327.00, $listed, 0.01,
            'The previous-commission rows must add up to their own subtotal.');

        // Rendered rows (released + previous) must add up to totalCommission.
        $releasedSum = collect($data['releasedCommission'])
            ->sum(fn ($r) => (float) ($r['amount'] ?? 0));

        $this->assertEqualsWithDelta($data['totalCommission'], $releasedSum + $listed, 0.01,
            'Commission table rows must add up to the printed Total Commission.');
    }

    #[Test]
    public function imported_cash_advances_add_to_the_cash_advance_column(): void
    {
        // Pre-go-live cash advances are utang, exactly like new-system ones.
        // Her file shows 196,750 of them; the system must show 27,800 + 196,750.
        $cashAdvance = $this->account('Cash advance');
        $this->releasedItem($cashAdvance, 27800.00);

        $this->previousRow(196750.00, 'PPT - MOBILIZATION', AgentPreviousPayment::KIND_CASH_ADVANCE);

        $data = $this->ledger();

        $this->assertEqualsWithDelta(224550.00, $data['totalCashAdvance'], 0.01,
            'Cash Advance = 27,800 new-system + 196,750 imported history.');
        $this->assertEqualsWithDelta(196750.00,
            collect($data['previousCashAdvanceRows'])->sum('amount'), 0.01,
            'The imported cash advances must be listed so the column adds up.');
    }

    #[Test]
    public function a_cash_advance_row_never_counts_as_commission_or_payment(): void
    {
        $this->previousRow(196750.00, 'PPT - MOBILIZATION', AgentPreviousPayment::KIND_CASH_ADVANCE);

        $data = $this->ledger();

        $this->assertEqualsWithDelta(0.00, $data['totalCommission'], 0.01);
        $this->assertEqualsWithDelta(0.00, $data['totalPayment'], 0.01);
        $this->assertEqualsWithDelta(196750.00, $data['totalCashAdvance'], 0.01);
    }
}
