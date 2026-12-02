<?php

namespace Tests\Feature\Agent;

use App\Models\Agency;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Card 6b0fad8b0eea2037faa4dccb — reject junk in the agent name cell.
 *
 * Two defects shipped through this importer and had to be repaired by hand:
 *   - 118 names carried a `" | <date>"` or `" | STAFF"` suffix (6b0ee702).
 *   - 10 more carried a bare date with no bar — "JONATHAN ALBERCA - 15-04-25",
 *     "CARLA SAPA 09/09/2026", "Mr. Hussam (Mr Hashim) 3-13-2026".
 *
 * Both broke the Previous Payment importer, which matches agent names by exact
 * string: a stored "JONATHAN ALBERCA - 15-04-25" can never match a CSV row
 * naming "JONATHAN ALBERCA". The repair fixed the rows; these tests stop the
 * next one at the door.
 *
 * Tracked on purpose: the older bulk-upload file next to this one is not in
 * git, so CI never ran it. The guard needs a test CI actually sees.
 */
class AgentNameCellGuardTest extends TestCase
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

    private static function csv(string $name): string
    {
        return "Name,Email,Contact,Commission Rate,Status\n"
            . $name . ",,09171234567,10,Active\n";
    }

    /** Row-level rejections land in `bulk_errors`, keyed by CSV line. */
    private function rowErrors(): string
    {
        $errors = session('bulk_errors') ?? [];

        return collect($errors)->map(fn ($e) => implode(' ', $e['errors'] ?? []))->implode(' ');
    }

    #[Test]
    public function a_name_ending_in_a_bare_date_is_rejected_with_the_fix_named(): void
    {
        // The exact shapes found in production on 2026-12-02.
        $bad = [
            'JONATHAN ALBERCA - 15-04-25',
            'CARLA SAPA 09/09/2026',
            'Rose Maylyn Bielza (5/28/2026)',
            'Mr. Hussam (Mr Hashim) 3-13-2026',
            'TITA TORTOR 09-07-2025',
        ];

        foreach ($bad as $name) {
            $this->uploadCsv(self::csv($name));

            $message = $this->rowErrors();

            $this->assertStringContainsString("Name '{$name}' ends with a date", $message,
                "the message must name the offending value for {$name}");
            $this->assertStringContainsString('remove the date', $message,
                "the message must name the fix for {$name}");
            $this->assertStringContainsString('becomes', $message,
                'the message must show a worked example');

            $this->assertDatabaseMissing('agents', ['name' => $name]);
        }
    }

    #[Test]
    public function a_name_with_a_pipe_suffix_keeps_its_own_clearer_message(): void
    {
        // The older guard must still win, so the operator sees the bar advice
        // rather than the vaguer "ends with a date".
        $this->uploadCsv(self::csv('ANA MARIA ARSENIO | 10/13/2026'));

        $message = $this->rowErrors();

        $this->assertStringContainsString("contains ' | '", $message);
        $this->assertStringNotContainsString('ends with a date', $message);
    }

    #[Test]
    public function legitimate_names_are_still_accepted(): void
    {
        // The guard must not become a wall. These all pass the date check:
        // a plain two-digit suffix, a city after a dash, a parenthetical
        // nickname, and a repaired name.
        foreach ([
            'TEST AGENT 01',
            'An An Agrava - MANILA',
            'MARFE SEMOLAVA - CDO',
            'Mr. Hussam',
            'JONATHAN ALBERCA',
            'Rhea Lozada',
        ] as $i => $name) {
            // Distinct contact per row so the importer's duplicate check does
            // not reject a name we are specifically asserting is legitimate.
            $csv = "Name,Email,Contact,Commission Rate,Status\n"
                . $name . ",,0917000" . str_pad((string) $i, 4, '0', STR_PAD_LEFT) . ",10,Active\n";

            $this->uploadCsv($csv);

            $this->assertSame('', $this->rowErrors(),
                "'{$name}' is a legitimate name and must import");

            $this->assertDatabaseHas('agents', [
                'agency_id' => $this->agency->id,
                'name'      => $name,
            ]);
        }
    }
}
