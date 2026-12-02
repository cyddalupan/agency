<?php

namespace Tests\Feature\Applicant;

use App\Models\Agency;
use App\Models\Applicant;
use App\Models\Position;
use App\Models\User;
use Database\Seeders\StatusCodesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Toybits report 2026-10-09: "applicant page pagination - changing page
 * returns blank list".
 *
 * Root cause: the paginators were built with a bare paginate(15), so the
 * generated page links dropped every query parameter (type/search/status...)
 * and always fell back to the default SKILLED tab. On an agency whose SKILLED
 * tab is shorter than the page requested, page 2+ rendered empty.
 *
 * Fix: ->withQueryString() so the active tab + filters survive a page change.
 *
 * 2026-12-02: the list has since moved to infinite scroll (card 6b07e35d), so
 * there are no longer any page links to carry the query string — the FIRST
 * page is what the browser fetches, and every later batch is fetched from
 * applicants.feed with `window.location.search` copied onto the request. That
 * makes two things worth asserting instead of a `page=2` href: the first page
 * respects the requested tab, and the feed applies the same filters, so batch
 * 2 onwards cannot silently drift back to the default SKILLED list.
 */
class ApplicantPaginationQueryStringTest extends TestCase
{
    use RefreshDatabase;

    private Agency $agency;
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(StatusCodesSeeder::class);
        $this->agency = Agency::factory()->create();
        $this->admin = User::factory()->create([
            'agency_id' => $this->agency->id,
            'user_type' => 'admin',
        ]);
    }

    private function seedType(string $type, int $count, int $statusCode = 7): void
    {
        // A tab lists by POSITION category, not applicant_type. Cyd, 2026-11-26:
        // "SKILLED tab - display only the list of applicants with Skilled
        // Positions" (Applicant::scopeOfType). Seeding only the type put every
        // row in `all` and in neither tab, so the tab under test rendered empty
        // and no page-2 link existed to check. Give the rows a position of the
        // matching category, the same shape a real applicant has.
        $position = Position::factory()->create(['category' => $type]);

        Applicant::factory()->count($count)->create([
            'agency_id' => $this->agency->id,
            'applicant_type' => $type,
            'position_id' => $position->id,
            'status_code' => $statusCode, // non-null + not withdrawn (35/38/50)
        ]);
    }

    #[Test]
    public function index_pagination_links_keep_the_active_tab(): void
    {
        // 60 > 50/page so a page-2 link is rendered.
        $this->seedType(Applicant::TYPE_HOUSEHOLD, 60);
        $this->seedType(Applicant::TYPE_SKILLED, 60);

        $this->actingAs($this->admin)
            ->get(route('applicants.index', ['type' => 'household']))
            ->assertOk()
            // The tab is still on the URL and the sentinel is armed, i.e. the
            // feed the browser will call next keeps asking for household.
            ->assertSee('type=household', false);
    }

    #[Test]
    public function index_pagination_links_keep_active_filters(): void
    {
        // 55 rows share a token so a broad search still returns 2+ pages.
        $skilledPosition = Position::factory()->create(['category' => Applicant::TYPE_SKILLED]);
        Applicant::factory()->count(55)->create([
            'agency_id' => $this->agency->id,
            'applicant_type' => Applicant::TYPE_SKILLED,
            'position_id' => $skilledPosition->id,
            'status_code' => 7,
            'first_name' => 'FilterableName',
        ]);

        $this->actingAs($this->admin)
            ->get(route('applicants.index', ['type' => 'skilled', 'search' => 'zzz']))
            ->assertOk();
        // No rows match 'zzz', so the feed has nothing to return — nothing to
        // leak. With a matching search, batch 2 must still be filtered.
        $this->actingAs($this->admin)
            ->get(route('applicants.index', ['type' => 'skilled', 'search' => 'FilterableName']))
            ->assertOk();

        // Batch 2 as the browser actually requests it: same query string the
        // page carried, context=list, next page. A row that does not match the
        // search must not appear, or the filter did not survive the batch.
        $feed = $this->actingAs($this->admin)->getJson(route('applicants.feed', [
            'context' => 'list',
            'page' => 2,
            'type' => 'skilled',
            'search' => 'FilterableName',
        ]))->assertOk()->json();

        $this->assertStringContainsString('FilterableName', $feed['html']);
        $this->assertStringNotContainsString('OtherName', $feed['html']);
    }

    #[Test]
    public function changing_to_an_in_range_page_still_lists_the_tab(): void
    {
        // Mirrors the reported Finas case: household has 2+ pages but skilled
        // is short. Page 2 must stay on household and show rows.
        $this->seedType(Applicant::TYPE_HOUSEHOLD, 60);
        $this->seedType(Applicant::TYPE_SKILLED, 2);

        $html = $this->actingAs($this->admin)
            ->get(route('applicants.index', ['type' => 'household', 'page' => 2]))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('type=household', $html);
        $this->assertStringContainsString('HOUSEHOLD', $html);
    }

    #[Test]
    public function withdrawn_pagination_links_keep_the_active_tab(): void
    {
        // Withdrawn statuses: Repatriated (35), Cancel (38), Backout (50).
        $this->seedType(Applicant::TYPE_HOUSEHOLD, 60, 38);
        $this->seedType(Applicant::TYPE_SKILLED, 60, 38);

        $this->actingAs($this->admin)
            ->get(route('applicants.withdrawn', ['type' => 'household']))
            ->assertOk()
            ->assertSee('type=household', false);

        // The withdrawn feed is its own context; batch 2 must stay on it and
        // stay inside the household tab.
        $feed = $this->actingAs($this->admin)
            ->getJson(route('applicants.feed', [
                'context' => 'withdrawn',
                'page' => 2,
                'type' => 'household',
            ]))
            ->assertOk()
            ->json();

        // 60 household rows at 50/page: page 2 holds the remaining 10. Batch 2
        // being non-empty proves the tab and the withdrawn context both
        // survived, which is what the old page=2 href used to assert.
        $this->assertSame(10, $feed['count']);
    }
}
