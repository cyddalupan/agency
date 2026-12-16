<?php

namespace Tests\Feature\AgentReportModule;

use App\Models\Account;
use App\Models\Agency;
use App\Models\Agent;
use App\Models\Branch;
use App\Models\ExpenseRequest;
use App\Models\ExpenseRequestItem;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Cyd 2026-12-16: the client asked for the "partial payment row(s)" explanation
 * to be removed from the ledger and the Commission tab. It read like a set of
 * instructions under the footer and confused users.
 *
 * The mirrored payment rows themselves stay on the Commission table (tagged
 * Payment, display only, excluded from the total). Only the long text goes:
 * - the per-row "Partial payment on this voucher · also listed in the Payment
 *   table" subtitle
 * - the per-row "not in total"
 * - the footer note "N partial payment row(s) are shown above but excluded..."
 * - the paragraph and footer on the "Payments on Commission Accounts" card
 */
class AgentLedgerNoPartialPaymentNoteTest extends TestCase
{
    use RefreshDatabase;

    private Agency $agency;
    private User $user;
    private Branch $branch;
    private Agent $agent;
    private Account $account;

    protected function setUp(): void
    {
        parent::setUp();

        $this->agency = Agency::factory()->create(['subdomain' => 'gulf']);
        $this->branch = Branch::factory()->create(['agency_id' => $this->agency->id, 'name' => 'Manila']);
        $this->user = User::factory()->create([
            'agency_id' => $this->agency->id,
            'user_type' => 'admin',
        ]);
        $this->agent = Agent::factory()->create([
            'agency_id' => $this->agency->id,
            'branch_id' => $this->branch->id,
            'name'      => 'NOTE TRIM AGENT',
        ]);
        $this->account = Account::factory()->create([
            'agency_id' => $this->agency->id,
            'name'      => 'Fit to work',
        ]);
    }

    private function makeCommissionPayment(float $payment, string $particular = 'fit to work payment'): ExpenseRequestItem
    {
        $request = ExpenseRequest::create([
            'agency_id'    => $this->agency->id,
            'user_id'      => $this->user->id,
            'reference_no' => (string) random_int(100000, 999999),
            'date'         => '2026-10-01',
            'status'       => ExpenseRequest::STATUS_RELEASED,
            'branch_id'    => $this->branch->id,
        ]);

        return ExpenseRequestItem::create([
            'expense_request_id' => $request->id,
            'branch_id'          => $this->branch->id,
            'charge'             => 'agent',
            'agent_id'           => $this->agent->id,
            'account_id'         => $this->account->id,
            'currency'           => 'PHP',
            'amount'             => 25000,
            'payment'            => $payment,
            'status'             => ExpenseRequest::STATUS_RELEASED,
            'particular'         => $particular,
        ]);
    }

    #[Test]
    public function the_ledger_does_not_print_the_partial_payment_explanation(): void
    {
        $this->makeCommissionPayment(5000);

        $response = $this->actingAs($this->user)->get(route('agent_report.show', $this->agent->id));

        $response->assertOk();
        $response->assertDontSee('partial payment row', false);
        $response->assertDontSee('Partial payment on this voucher', false);
        $response->assertDontSee('not in total', false);
        $response->assertDontSee('already counted in the Payment table', false);
    }

    #[Test]
    public function the_ledger_still_lists_the_payment_row_and_its_amount(): void
    {
        $this->makeCommissionPayment(5000, 'fit to work payment line');

        $response = $this->actingAs($this->user)->get(route('agent_report.show', $this->agent->id));

        $response->assertOk();
        $response->assertSee('fit to work payment line');
        $response->assertSee('5,000.00');
        $response->assertSee('Payment');
    }

    #[Test]
    public function the_commission_tab_card_has_no_explanation_paragraph(): void
    {
        $this->makeCommissionPayment(5000);

        $response = $this->actingAs($this->user)->get(route('agent_report.index', ['tab' => 'commission']));

        $response->assertOk();
        $response->assertDontSee('Payment amounts recorded on vouchers whose account is a commission account', false);
        $response->assertDontSee('excluded from the Commission total', false);
        $response->assertDontSee('payment row(s)', false);
    }

    #[Test]
    public function the_commission_tab_still_shows_the_payments_card_heading(): void
    {
        $this->makeCommissionPayment(5000);

        $response = $this->actingAs($this->user)->get(route('agent_report.index', ['tab' => 'commission']));

        $response->assertOk();
        $response->assertSee('Payments on Commission Accounts');
    }

    #[Test]
    public function the_total_commission_footer_heading_is_kept(): void
    {
        $this->makeCommissionPayment(5000);

        $response = $this->actingAs($this->user)->get(route('agent_report.show', $this->agent->id));

        $response->assertOk();
        $response->assertSee('Total Commission (released rows only)');
    }

    #[Test]
    public function the_pre_go_live_commission_note_is_still_shown(): void
    {
        $this->makeCommissionPayment(5000);
        // The note only renders when there is imported pre-go-live commission.
        \App\Models\AgentPreviousPayment::create([
            'agency_id'  => $this->agency->id,
            'agent_id'   => $this->agent->id,
            'date'       => '2026-10-01',
            'amount'     => 869123.00,
            'currency'   => 'PHP',
            'kind'       => \App\Models\AgentPreviousPayment::KIND_COMMISSION,
            'particular' => 'FULL COMM - RELEASED',
        ]);

        $response = $this->actingAs($this->user)->get(route('agent_report.show', $this->agent->id));

        $response->assertOk();
        // This note belongs to a different gap (pre-go-live commission) and was
        // not part of the removal request.
        $response->assertSee('pre-go-live commission', false);
    }
}
