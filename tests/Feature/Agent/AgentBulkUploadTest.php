<?php

namespace Tests\Feature\Agent;

use App\Models\Agency;
use App\Models\Agent;
use App\Models\Branch;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class AgentBulkUploadTest extends TestCase
{
    use RefreshDatabase;

    private Agency $agency;
    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->agency = Agency::factory()->create();
        $this->user = User::factory()->create([
            'agency_id' => $this->agency->id,
            'user_type' => 'admin',
        ]);
    }

    private function uploadCsv(string $content): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($this->user)
            ->post(route('agents.bulk.import'), [
                'csv_file' => UploadedFile::fake()->createWithContent('agents.csv', $content),
            ]);
    }

    #[Test]
    public function bulk_upload_page_renders(): void
    {
        $response = $this->actingAs($this->user)->get(route('agents.bulk'));
        $response->assertOk();
        $response->assertSee('Bulk Upload Agents');
        $response->assertSee('Download CSV Template');
    }

    #[Test]
    public function template_download_contains_headers_and_sample_rows(): void
    {
        $response = $this->actingAs($this->user)->get(route('agents.bulk.template'));
        $response->assertOk();
        $response->assertHeader('Content-Type', 'text/csv; charset=utf-8');

        $body = $response->streamedContent();
        // UTF-8 BOM
        $this->assertStringStartsWith(chr(0xEF).chr(0xBB).chr(0xBF), $body);
        $this->assertStringContainsString('Name', $body);
        $this->assertStringContainsString('Email', $body);
        $this->assertStringContainsString('Commission Rate', $body);
        $this->assertStringContainsString('Active', $body);
        $this->assertStringContainsString('Inactive', $body);
    }

    #[Test]
    public function import_creates_agents_from_valid_csv(): void
    {
        $csv = "Name,Email,Contact,Commission Rate,Status\n"
            ."Juan Dela Cruz,juan@example.com,09171234567,10,Active\n"
            ."Maria Santos,maria@example.com,09179876543,,Inactive\n";

        $response = $this->uploadCsv($csv);

        $response->assertRedirect(route('agents.index'));
        $response->assertSessionHas('success');

        $this->assertDatabaseHas('agents', [
            'agency_id'       => $this->agency->id,
            'name'            => 'Juan Dela Cruz',
            'email'           => 'juan@example.com',
            'commission_rate' => 10.00,
            'status'          => 'active',
        ]);
        $this->assertDatabaseHas('agents', [
            'agency_id' => $this->agency->id,
            'name'      => 'Maria Santos',
            'email'     => 'maria@example.com',
            'status'    => 'inactive',
        ]);
    }

    #[Test]
    public function import_is_case_and_space_insensitive(): void
    {
        $csv = "Name,Email,Status\n"
            ."Alpha Agent,alpha@example.com,  ACTIVE  \n"
            ."Beta Agent,beta@example.com,In Active\n";

        $response = $this->uploadCsv($csv);

        $response->assertRedirect(route('agents.index'));

        $this->assertDatabaseHas('agents', [
            'email'  => 'alpha@example.com',
            'status' => 'active',
        ]);
        $this->assertDatabaseHas('agents', [
            'email'  => 'beta@example.com',
            'status' => 'inactive',
        ]);
    }

    #[Test]
    public function import_rejects_duplicate_email_within_file(): void
    {
        $csv = "Name,Email\n"
            ."Alpha Agent,dup@example.com\n"
            ."Beta Agent,dup@example.com\n";

        $response = $this->uploadCsv($csv);

        $response->assertSessionHas('bulk_errors');
        $this->assertDatabaseCount('agents', 0);
    }

    #[Test]
    public function import_rejects_email_already_in_use(): void
    {
        Agent::factory()->create([
            'agency_id' => $this->agency->id,
            'email'     => 'taken@example.com',
        ]);

        $csv = "Name,Email\n"
            ."New Agent,taken@example.com\n";

        $response = $this->uploadCsv($csv);

        $response->assertSessionHas('bulk_errors');
        $this->assertDatabaseCount('agents', 1); // only the pre-existing one
    }

    #[Test]
    public function import_rejects_row_missing_name(): void
    {
        $csv = "Name,Email\n"
            .",missing@example.com\n";

        $response = $this->uploadCsv($csv);

        $response->assertSessionHas('bulk_errors');
        $this->assertDatabaseCount('agents', 0);
    }

    #[Test]
    public function import_allows_agent_without_email(): void
    {
        // Email is optional (Toybits 2026-10-06 — mirrors the Add Agent form).
        $csv = "Name,Email,Contact,Status\n"
            ."No Email Agent,,09171234567,Active\n";

        $response = $this->uploadCsv($csv);

        $response->assertRedirect(route('agents.index'));
        $response->assertSessionHas('success');
        $this->assertDatabaseHas('agents', [
            'agency_id' => $this->agency->id,
            'name'      => 'No Email Agent',
            'email'     => null,
            'status'    => 'active',
        ]);
    }

    #[Test]
    public function import_accepts_file_without_email_column(): void
    {
        // No "Email" header at all — only Name is required.
        $csv = "Name,Contact\n"
            ."Headerless Email Agent,09170001111\n";

        $response = $this->uploadCsv($csv);

        $response->assertRedirect(route('agents.index'));
        $this->assertDatabaseHas('agents', [
            'agency_id' => $this->agency->id,
            'name'      => 'Headerless Email Agent',
            'email'     => null,
        ]);
    }

    #[Test]
    public function import_rejects_invalid_status_with_row_errors(): void
    {
        $csv = "Name,Email,Status\n"
            ."Alpha Agent,alpha@example.com,Pending\n";

        $response = $this->uploadCsv($csv);

        $response->assertSessionHas('bulk_errors');
        $this->assertDatabaseCount('agents', 0);
    }

    #[Test]
    public function import_assigns_branch_by_name(): void
    {
        $branch = Branch::factory()->create([
            'agency_id' => $this->agency->id,
            'name'      => 'Makati Branch',
        ]);

        $csv = "Name,Email,Branch\n"
            ."Juan Dela Cruz,juan@example.com,Makati Branch\n";

        $response = $this->uploadCsv($csv);

        $response->assertRedirect(route('agents.index'));

        $this->assertDatabaseHas('agents', [
            'email'     => 'juan@example.com',
            'branch_id' => $branch->id,
        ]);
    }

    #[Test]
    public function import_rejects_unknown_branch(): void
    {
        $csv = "Name,Email,Branch\n"
            ."Juan Dela Cruz,juan@example.com,Quezon City Branch\n";

        $response = $this->uploadCsv($csv);

        $response->assertSessionHas('bulk_errors');
        $this->assertDatabaseCount('agents', 0);
    }

    #[Test]
    public function missing_header_row_returns_parse_error(): void
    {
        $csv = "Just some data\nwithout a proper header\n";

        $response = $this->uploadCsv($csv);

        $response->assertSessionHasErrors('csv_file');
        $this->assertDatabaseCount('agents', 0);
    }

    #[Test]
    public function template_round_trip_imports(): void
    {
        // Download the actual template, then upload it unchanged -> the two
        // sample rows import cleanly (their emails are not in the DB yet).
        $template = $this->actingAs($this->user)->get(route('agents.bulk.template'));
        $body = $template->streamedContent();
        // strip BOM
        $body = substr($body, 3);

        $response = $this->uploadCsv($body);
        $response->assertRedirect(route('agents.index'));
        $this->assertSame(2, Agent::where('agency_id', $this->agency->id)->count());
    }
}
