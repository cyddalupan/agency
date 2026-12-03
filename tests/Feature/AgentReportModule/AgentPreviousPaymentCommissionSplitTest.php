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
use App\Services\CurrencyConverter;
use App\Http\Controllers\AgentReportController;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The two halves of a pre-go-live commission (client rule, Cyd 2026-12-03).
 *
 * Commission is released twice per applicant — once at FIT TO WORK, once at
 * DEPLOYED — and the amount deducted from each release to settle the agent's
 * utang is the PAYMENT. So one imported commission line produces two ledger
 * effects:
 *
 *   kind = 'commission' -> the release.  Counts toward Total Commission.
 *   kind = 'payment'    -> the deduction. Counts toward Total Payment.
 *
 * The `kind` column decides. Never the description text: matching the word
 * "COMM" missed a row spelled "COM" and mis-booked a genuine payment whose
 * description happened to mention commission.
 *
 * Live reproduction, agent 1106 (Emelyn Paggao), imported from her own file:
 *   previous rows  kind='commission'  54  869,123.00
 *   previous rows  kind='payment'     42  324,077.00
 *   released items commission              17,965.00
 *   item payments                          25,000.00
 *
 *   Total Commission = 869,123 + 17,965 = 887,088.00
 *   Total Payment    = 324,077 + 25,000 = 349,077.00  (the client's own figure)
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

    private function reportRow(): array
    {
        $this->actingAs($this->user);

        $controller = app(AgentReportController::class);
        $method = new \ReflectionMethod($controller, 'buildReportRows');
        $method->setAccessible(true);

        return $method->invoke(
            $controller,
            Agent::where('agency_id', $this->agency->id)->get(),
            new CurrencyConverter(),
            $this->agent->id
        )->first();
    }

    #[Test]
    public function a_commission_row_credits_commission_and_a_payment_row_credits_payment(): void
    {
        $fitToWork  = $this->account('Fit to work');
        $cashAdvance = $this->account('Cash advance');

        // Released in the new system.
        $this->releasedItem($fitToWork, 17965.00);

        // Imported history: 54 releases and the deductions taken from them.
        $this->previousRow(869123.00, 'FULL COMM - RELEASED', AgentPreviousPayment::KIND_COMMISSION);
        $this->previousRow(324077.00, 'JENNYLYN ACABA PD. FR. FTW COMM', AgentPreviousPayment::KIND_PAYMENT);

        // A cash advance is utang, not commission.
        $this->previousRow(27800.00, 'DV#55834 CASH ADVANCE', AgentPreviousPayment::KIND_PAYMENT);

        $row = $this->reportRow();

        $this->assertSame('EMELYN PAGGAO', $row['agent']);
        $this->assertEqualsWithDelta(887088.00, $row['commission'], 0.01,
            'Commission = 869,123 imported releases + 17,965 new-system releases.');
        $this->assertEqualsWithDelta(351877.00, $row['payments'], 0.01,
            'Payment = 324,077 imported deductions + 27,800 cash advance row.');
    }

    #[Test]
    public function the_description_text_never_decides_the_bucket(): void
    {
        // A row that mentions commission in its text but is really a payment
        // must count as a payment, because kind says so.
        $this->previousRow(5000.00, 'PAYMENT FR. FTW COM', AgentPreviousPayment::KIND_PAYMENT);
        // And a release whose text says nothing about commission still counts
        // as commission, because kind says so.
        $this->previousRow(25000.00, 'ANALYN OCMER - RELEASED', AgentPreviousPayment::KIND_COMMISSION);

        $row = $this->reportRow();

        $this->assertEqualsWithDelta(25000.00, $row['commission'], 0.01);
        $this->assertEqualsWithDelta(5000.00, $row['payments'], 0.01);
    }

    #[Test]
    public function the_com_typo_no_longer_breaks_the_bucket(): void
    {
        // Historic bug: "PAYMENT FR. FTW COM" (one M) was not matched by a
        // stripos('COMM') test, so it landed in the wrong column. The kind
        // column makes the spelling irrelevant.
        $this->previousRow(5000.00, 'JENALYN LINDA PAYMENT FR. FTW COM', AgentPreviousPayment::KIND_PAYMENT);
        $this->previousRow(10000.00, 'JENALYN LINDA PAYMENT FR. DEP COMM', AgentPreviousPayment::KIND_PAYMENT);

        $row = $this->reportRow();

        $this->assertEqualsWithDelta(15000.00, $row['payments'], 0.01,
            'Both spellings must land in Payment.');
        $this->assertEqualsWithDelta(0.00, $row['commission'], 0.01);
    }
}
