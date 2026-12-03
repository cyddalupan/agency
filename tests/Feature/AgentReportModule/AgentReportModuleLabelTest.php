<?php

namespace Tests\Feature\AgentReportModule;

use App\Models\Agency;
use App\Models\Agent;
use App\Models\Branch;
use App\Models\User;
use App\Support\AgentTerm;
use App\Support\ModuleAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Card 6b00a6ec — module visibility and LABEL.
 *
 * Cyd: "Gulf: show the Agents Report module to Branch user access. CSDI and
 * FINAS: show the Marketing Staff module to Branch user access."
 *
 * One module, three agencies, two labels. The gate is `agent_report` for all
 * three (ModuleAccess::AGENT_REPORT_AGENCIES); what changes is the printed
 * name — "Agents Report" on Gulf, "Marketing Staff Report" on CSDI and FINAS —
 * read off the same per-agency rename that already powers agent_terms()
 * (App\Support\AgentTerm::RENAME_AGENCIES). No second module, no second gate.
 */
class AgentReportModuleLabelTest extends TestCase
{
    use RefreshDatabase;

    private function agency(string $subdomain): Agency
    {
        return Agency::factory()->create(['subdomain' => $subdomain]);
    }

    private function branchUser(Agency $agency, string $name = 'BRANCH USER'): User
    {
        $branch = Branch::factory()->create([
            'agency_id' => $agency->id,
            'name'      => 'BACOLOD',
        ]);

        Agent::factory()->create([
            'agency_id' => $agency->id,
            'branch_id' => $branch->id,
            'name'      => 'SCOPE AGENT',
        ]);

        return User::factory()->create([
            'agency_id' => $agency->id,
            'branch_id' => $branch->id,
            'user_type' => 'branch',
            'name'      => $name,
        ]);
    }

    /**
     * The <a> the sidebar renders for the module, whitespace-collapsed.
     *
     * Scoped to the anchor on purpose: "Marketing Staff Report" also appears
     * inside the page <title> on CSDI/FINAS (the page is titled from
     * agent_terms()), so an unscoped assertSee would pass even with the
     * sidebar label left as "Agents Report".
     */
    private function sidebarModuleLink(string $html): ?string
    {
        $pos = strpos($html, route('agent_report.index'));
        if ($pos === false) {
            return null;
        }
        $end = strpos($html, '</a>', $pos);
        $anchor = substr($html, $pos, ($end === false ? $pos + 600 : $end) - $pos);

        return (string) preg_replace('/\s+/', ' ', strip_tags('<x>' . $anchor));
    }

    #[Test]
    public function gulf_branch_user_sees_agents_report_and_reaches_it(): void
    {
        $gulf = $this->agency('gulf');
        $user = $this->branchUser($gulf);

        $this->assertTrue($user->canAccessModule('agent_report'));

        $this->actingAs($user)
            ->get(route('agent_report.index'))
            ->assertOk()
            ->assertSee('Agents Report')
            ->assertDontSee('Marketing Staff Report');
    }

    #[Test]
    public function csdi_and_finas_branch_users_see_marketing_staff_and_reach_it(): void
    {
        foreach (['csdi', 'finas'] as $subdomain) {
            $agency = $this->agency($subdomain);
            $user = $this->branchUser($agency);

            $this->assertTrue(
                $user->canAccessModule('agent_report'),
                "{$subdomain} branch users must reach the module (same gate as Gulf)"
            );

            $this->actingAs($user)
                ->get(route('agent_report.index'))
                ->assertOk()
                ->assertSee('Marketing Staff')
                ->assertDontSee('Agents Report');
        }
    }

    #[Test]
    public function an_agency_outside_the_allow_list_sees_neither_label(): void
    {
        $omnis = $this->agency('omnis');
        $user = $this->branchUser($omnis);

        $this->assertFalse($user->canAccessModule('agent_report'));
        $this->assertFalse(AgentTerm::reportModuleEnabled());

        $this->actingAs($user)
            ->get(route('agent_report.index'))
            ->assertForbidden();
    }

    #[Test]
    public function the_label_is_one_module_not_two(): void
    {
        $gulf = $this->agency('gulf');
        $csdi = $this->agency('csdi');
        $finas = $this->agency('finas');

        // One gate key everywhere: `agent_report`. There is no
        // `marketing_staff_report` module to fall out of sync — and no route
        // that maps to one, which is the property that matters: both labels
        // have exactly one route set behind them.
        $this->assertSame('agent_report', ModuleAccess::moduleFor('agent_report.index', '/agents-report'));

        // Both names resolve to the same route, and both agencies enable it.
        $this->assertSame('Agents Report', AgentTerm::reportModuleName($gulf->id));
        $this->assertSame('Marketing Staff Report', AgentTerm::reportModuleName($csdi->id));
        $this->assertSame('Marketing Staff Report', AgentTerm::reportModuleName($finas->id));

        $this->assertTrue(AgentTerm::reportModuleEnabled($gulf->id));
        $this->assertTrue(AgentTerm::reportModuleEnabled($csdi->id));
        $this->assertTrue(AgentTerm::reportModuleEnabled($finas->id));
        $omnis = $this->agency('omnis');
        $this->assertFalse(AgentTerm::reportModuleEnabled($omnis->id));
        $this->assertFalse(ModuleAccess::agentReportEnabled($omnis->id));

        // The label is driven off ModuleAccess::AGENT_REPORT_AGENCIES and
        // AgentTerm::RENAME_AGENCIES — not a third list.
        $this->assertSame(['gulf', 'finas', 'csdi'], ModuleAccess::AGENT_REPORT_AGENCIES);
        $this->assertSame(['finas', 'csdi'], AgentTerm::RENAME_AGENCIES);
    }

    #[Test]
    public function the_sidebar_renders_the_link_with_the_agency_label(): void
    {
        $gulf = $this->agency('gulf');
        $csdi = $this->agency('csdi');

        $gulfHtml = $this->actingAs($this->branchUser($gulf))
            ->get(route('applicants.index'))
            ->assertOk()
            ->getContent();

        $gulfLink = $this->sidebarModuleLink($gulfHtml);
        $this->assertNotNull($gulfLink, 'Gulf branch user must see the link');
        $this->assertStringContainsString('Agents Report', $gulfLink);
        $this->assertStringNotContainsString('Marketing Staff', $gulfLink);

        $csdiHtml = $this->actingAs($this->branchUser($csdi))
            ->get(route('applicants.index'))
            ->assertOk()
            ->getContent();

        $csdiLink = $this->sidebarModuleLink($csdiHtml);
        $this->assertNotNull($csdiLink, 'CSDI branch user must see the link');
        $this->assertStringContainsString('Marketing Staff Report', $csdiLink);
        $this->assertStringNotContainsString('Agents Report', $csdiLink);
    }
}
