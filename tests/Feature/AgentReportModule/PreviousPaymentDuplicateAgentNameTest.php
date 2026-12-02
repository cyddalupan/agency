<?php

namespace Tests\Feature\AgentReportModule;

use App\Models\Agency;
use App\Models\Agent;
use App\Models\Branch;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Agency 7 has three agents called "EMELYN PAGGAO" and two called
 * "Tristan Capulong". The previous-payment importer used to key agents by name
 * in an assoc array, so a duplicate silently resolved to whichever row was read
 * last — putting one person's payment history on another person's ledger.
 *
 * These tests pin the two behaviours that replaced it: a duplicated name is an
 * error unless the row supplies an Agent ID, and an Agent ID always wins.
 */
class PreviousPaymentDuplicateAgentNameTest extends TestCase
{
    use RefreshDatabase;

    private Agency $agency;
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        // The module is gated on the agency's subdomain, not its id.
        $this->agency = Agency::factory()->create(['subdomain' => 'gulf']);
        $this->admin = User::factory()->create([
            'agency_id' => $this->agency->id,
            'user_type' => 'admin',
        ]);
    }

    private function duplicateAgents(): array
    {
        $branchA = Branch::where('agency_id', $this->agency->id)->first()
            ?? Branch::factory()->create(['agency_id' => $this->agency->id]);
        $branchB = Branch::where('agency_id', $this->agency->id)->where('id', '!=', $branchA->id)->first()
            ?? Branch::factory()->create(['agency_id' => $this->agency->id]);

        $first = Agent::create([
            'agency_id' => $this->agency->id, 'branch_id' => $branchA->id, 'name' => 'EMELYN PAGGAO',
            'status' => 'active',
        ]);
        $second = Agent::create([
            'agency_id' => $this->agency->id, 'branch_id' => $branchB->id, 'name' => 'EMELYN PAGGAO',
            'status' => 'active',
        ]);

        return [$first, $second];
    }

    private function csv(string $contents): \Illuminate\Http\UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'pp') . '.csv';
        file_put_contents($path, $contents);

        return new \Illuminate\Http\UploadedFile($path, 'payments.csv', 'text/csv', null, true);
    }

    public function test_a_duplicated_agent_name_is_rejected_and_nothing_is_saved(): void
    {
        [$a, $b] = $this->duplicateAgents();

        $csv = $this->csv(
            "Date,applicant,agent,Currency,Amount,PARTICULAR\n"
            . "2026-11-05,,EMELYN PAGGAO,PHP,5000,PD FR. FTW COMM\n"
        );

        $response = $this->actingAs($this->admin)
            ->post(route('agent_report.previous_payment.bulk.import'), ['csv_file' => $csv]);

        $response->assertSessionHasErrors('csv_file');
        $this->assertDatabaseCount('agent_previous_payments', 0);

        $errors = session('bulk_errors');
        $message = strtoupper(implode(' ', $errors[2] ?? []));
        $this->assertStringContainsString('AMBIGUOUS', $message);
        // The message must name the candidates, or it is not actionable.
        $this->assertStringContainsString((string) $a->id, $message);
        $this->assertStringContainsString((string) $b->id, $message);
    }

    public function test_an_agent_id_resolves_a_duplicated_name(): void
    {
        [$a, $b] = $this->duplicateAgents();

        $csv = $this->csv(
            "Date,applicant,agent_id,agent,Currency,Amount,PARTICULAR\n"
            . "2026-11-05,,{$b->id},EMELYN PAGGAO,PHP,5000,PD FR. FTW COMM\n"
        );

        $response = $this->actingAs($this->admin)
            ->post(route('agent_report.previous_payment.bulk.import'), ['csv_file' => $csv]);

        $response->assertSessionHasNoErrors();
        $this->assertDatabaseCount('agent_previous_payments', 1);
        // The id wins over the name: the row lands on $b, not whichever was read last.
        $this->assertDatabaseHas('agent_previous_payments', [
            'agent_id' => $b->id,
            'amount'   => 5000,
        ]);
    }

    public function test_an_unknown_agent_id_is_rejected(): void
    {
        $this->duplicateAgents();

        $csv = $this->csv(
            "Date,applicant,agent_id,agent,Currency,Amount,PARTICULAR\n"
            . "2026-11-05,,999999,EMELYN PAGGAO,PHP,5000,PD FR. FTW COMM\n"
        );

        $response = $this->actingAs($this->admin)
            ->post(route('agent_report.previous_payment.bulk.import'), ['csv_file' => $csv]);

        $response->assertSessionHasErrors('csv_file');
        $this->assertDatabaseCount('agent_previous_payments', 0);
    }

    public function test_a_non_numeric_agent_id_is_rejected(): void
    {
        $this->duplicateAgents();

        $csv = $this->csv(
            "Date,applicant,agent_id,agent,Currency,Amount,PARTICULAR\n"
            . "2026-11-05,,EMELYN,PHP,5000,PD FR. FTW COMM\n"
        );

        $response = $this->actingAs($this->admin)
            ->post(route('agent_report.previous_payment.bulk.import'), ['csv_file' => $csv]);

        $response->assertSessionHasErrors('csv_file');
        $this->assertDatabaseCount('agent_previous_payments', 0);
    }

    public function test_a_unique_name_still_resolves_without_an_id(): void
    {
        $branch = Branch::where('agency_id', $this->agency->id)->first()
            ?? Branch::factory()->create(['agency_id' => $this->agency->id]);

        $agent = Agent::create([
            'agency_id' => $this->agency->id, 'branch_id' => $branch->id, 'name' => 'QA UNIQUE AGENT',
            'status' => 'active',
        ]);

        $csv = $this->csv(
            "Date,applicant,agent,Currency,Amount,PARTICULAR\n"
            . "2026-11-05,,QA UNIQUE AGENT,PHP,5000,PD FR. FTW COMM\n"
        );

        $response = $this->actingAs($this->admin)
            ->post(route('agent_report.previous_payment.bulk.import'), ['csv_file' => $csv]);

        $response->assertSessionHasNoErrors();
        $this->assertDatabaseHas('agent_previous_payments', [
            'agent_id' => $agent->id,
            'amount'   => 5000,
        ]);
    }
}
