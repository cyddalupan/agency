<?php

namespace Tests\Feature\Agent;

use App\Models\Agency;
use App\Models\Agent;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Toybits 2026-09-23 (Gulf) — two agent changes requested by Cyd:
 *
 * 1. Email must no longer be required when creating an agent.
 * 2. The agent list shows who created the agent (Cyd / accounting)
 *    and when (date + time).
 */
class AgentCreatedByAndOptionalEmailTest extends TestCase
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
            'name'      => 'Mae',
        ]);
    }

    #[Test]
    public function create_form_does_not_mark_email_as_required(): void
    {
        $html = $this->actingAs($this->admin)
            ->get(route('agents.create'))
            ->assertOk()
            ->getContent();

        // The email input must not carry the HTML `required` attribute.
        $this->assertDoesNotMatchRegularExpression('/name="email"[^>]*\brequired\b/', $html);
    }

    #[Test]
    public function agent_can_be_created_without_an_email(): void
    {
        $response = $this->actingAs($this->admin)
            ->post(route('agents.store'), [
                'name' => 'No Email Agent',
            ]);

        $response->assertSessionHasNoErrors();
        $response->assertRedirect(route('agents.index'));

        $this->assertDatabaseHas('agents', [
            'name'  => 'No Email Agent',
            'email' => null,
        ]);
    }

    #[Test]
    public function agent_records_its_creator_on_create(): void
    {
        $this->actingAs($this->admin)
            ->post(route('agents.store'), [
                'name'  => 'Creator Tracked',
                'email' => 'tracked@test.com',
            ]);

        $this->assertDatabaseHas('agents', [
            'name'       => 'Creator Tracked',
            'created_by' => $this->admin->id,
        ]);
    }

    #[Test]
    public function index_shows_the_creator_and_created_date_time(): void
    {
        $agent = Agent::factory()->create([
            'agency_id'  => $this->agency->id,
            'name'       => 'Listed Agent',
            'created_by' => $this->admin->id,
        ]);

        $html = $this->actingAs($this->admin)
            ->get(route('agents.index'))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('Created By', $html);
        $this->assertStringContainsString('Created', $html);
        // Creator name + formatted timestamp render.
        $this->assertStringContainsString('Mae', $html);

        // The column renders through @phtime, which shows PHT (UTC+8), not the
        // stored UTC value. Formatting $agent->created_at directly asserts the
        // server clock and fails by exactly 8 hours whenever the two differ.
        $this->assertStringContainsString(
            \App\Support\Display::phTime($agent->created_at, 'M d, Y g:i A'),
            $html
        );
    }
}
