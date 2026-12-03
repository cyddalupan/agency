<?php

namespace Tests\Feature\ExpenseRequestModule;

use App\Models\Account;
use App\Models\Agency;
use App\Models\ExpenseRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Toybits 2026-09-23 — Gulf expense-request dashboard.
 *
 * Request: show the total of *every* status (pending, approved, for
 * releasing, released and cancelled) in the summary card; add a per-status
 * selector on the right that decides which status totals are shown; and
 * auto-compute the totals per status for the transactions ticked in the
 * table (so selecting Pending + Released + ticking a few rows shows the
 * Pending total and the Released total of just those rows).
 *
 * This test locks the server-rendered contract; the selector/compute
 * behaviour itself is wired in JS (data attributes + [data-status-summary]).
 */
class ExpenseRequestStatusTotalsDashboardTest extends TestCase
{
    use RefreshDatabase;

    private Agency $agency;
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->agency = Agency::factory()->create();
        $this->admin = User::factory()->create([
            'agency_id' => $this->agency->id,
            'user_type' => 'admin',
        ]);
    }

    private function makeRequest(string $status, float $amount, string $currency = 'PHP'): ExpenseRequest
    {
        $account = Account::factory()->create(['agency_id' => $this->agency->id]);

        $request = ExpenseRequest::create([
            'agency_id'    => $this->agency->id,
            'user_id'      => $this->admin->id,
            'reference_no' => 'ER-' . fake()->unique()->numberBetween(10000, 99999),
            'date'         => now()->toDateString(),
            'status'       => $status,
        ]);

        $request->items()->create([
            'account_id' => $account->id,
            'charge'     => 'office',
            'currency'   => $currency,
            'amount'     => $amount,
            'particular' => 'Test item',
        ]);

        return $request;
    }

    #[Test]
    public function summary_card_shows_a_toggleable_total_for_every_status(): void
    {
        $this->makeRequest(ExpenseRequest::STATUS_PENDING, 100.00);
        $this->makeRequest(ExpenseRequest::STATUS_APPROVED, 200.00);
        $this->makeRequest(ExpenseRequest::STATUS_FOR_RELEASING, 300.00);
        $this->makeRequest(ExpenseRequest::STATUS_RELEASED, 400.00);
        $this->makeRequest(ExpenseRequest::STATUS_CANCELLED, 500.00);

        $html = $this->actingAs($this->admin)
            ->get(route('expense_request.index'))
            ->assertOk()
            ->getContent();

        // One toggleable summary line per status (now incl. cancelled).
        foreach (ExpenseRequest::STATUSES as $status) {
            $this->assertStringContainsString('data-status-summary="' . $status . '"', $html);
        }

        // ...and each carries its own total.
        $this->assertStringContainsString('₱100.00', $html); // pending
        $this->assertStringContainsString('₱200.00', $html); // approved
        $this->assertStringContainsString('₱300.00', $html); // for releasing
        $this->assertStringContainsString('₱400.00', $html); // released
        $this->assertStringContainsString('₱500.00', $html); // cancelled
    }

    #[Test]
    public function cancelled_total_is_shown_but_excluded_from_the_grand_total(): void
    {
        $this->makeRequest(ExpenseRequest::STATUS_RELEASED, 1000.00);
        $this->makeRequest(ExpenseRequest::STATUS_CANCELLED, 5000.00);

        $html = $this->actingAs($this->admin)
            ->get(route('expense_request.index'))
            ->assertOk()
            ->getContent();

        // Grand PHP total stays ₱1,000.00 (the cancelled ₱5,000.00 is not added).
        $this->assertStringContainsString('₱1,000.00', $html);
        // The cancelled bucket still renders its own ₱5,000.00 below.
        $this->assertStringContainsString('data-status-summary="cancelled"', $html);
        $this->assertMatchesRegularExpression('/data-status-summary="cancelled".*?₱5,000\.00/s', $html);
    }

    #[Test]
    public function right_side_selector_has_one_checkbox_per_status(): void
    {
        $this->makeRequest(ExpenseRequest::STATUS_PENDING, 100.00);

        $html = $this->actingAs($this->admin)
            ->get(route('expense_request.index'))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('Dashboard totals', $html);

        foreach (ExpenseRequest::STATUSES as $status) {
            $this->assertStringContainsString(
                'class="checkbox checkbox-xs checkbox-primary status-filter" data-status="' . $status . '" checked',
                $html
            );
        }
    }

    #[Test]
    public function request_checkboxes_carry_status_and_amount_data_for_auto_compute(): void
    {
        $request = $this->makeRequest(ExpenseRequest::STATUS_PENDING, 1234.50);

        $html = $this->actingAs($this->admin)
            ->get(route('expense_request.index'))
            ->assertOk()
            ->getContent();

        // The row checkbox exposes its status + PHP/USD amounts so the JS can
        // total the ticked rows per status.
        $this->assertStringContainsString('data-status="pending"', $html);
        $this->assertStringContainsString('data-php="1234.5"', $html);
        $this->assertStringContainsString('data-usd="0"', $html);

        // The panel that displays the live per-status totals exists.
        $this->assertStringContainsString('id="selected-status-totals"', $html);
        $this->assertStringContainsString('data-sel-status="pending"', $html);
        $this->assertStringContainsString('data-sel-status="released"', $html);

        // Sanity: the request is actually on the page.
        $this->assertStringContainsString($request->reference_no, $html);
    }
}
