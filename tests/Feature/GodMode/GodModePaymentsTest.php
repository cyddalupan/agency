<?php

namespace Tests\Feature\GodMode;

use App\Models\Agency;
use App\Models\Applicant;
use App\Models\AuditEvent;
use App\Models\Receivable;
use App\Models\Scopes\TenantScope;
use App\Models\User;
use App\Services\GodMode\GodReceivableService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Card 6b0342ac4cf7cfdc3e26d6a9 — the god-plane money ledger.
 *
 * What these tests are actually for:
 *
 *   - The ledger is UNSCOPED and READ-ONLY. Every request runs with
 *     `TenantScope::testingAsWebRequest()` so a scoped regression fails here
 *     instead of passing on the console fail-open branch (same trap the
 *     sibling GodModeAgenciesTest documents).
 *   - The numbers are ONE computation. `sum(perAgency) == summary()` is
 *     asserted for the same filters, because two code paths that agree today
 *     stop agreeing on the first refactor (§4.3).
 *   - Voided money is visible and excluded: a cancelled or soft-deleted row
 *     must never silently vanish (§4.4).
 *   - No operator edit. Asserted against the rendered HTML and the router,
 *     because "there is no button" is what an operator actually sees.
 */
class GodModePaymentsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        TenantScope::testingAsWebRequest();
    }

    protected function tearDown(): void
    {
        TenantScope::testingAsWebRequest(false);

        parent::tearDown();
    }

    // ── fixtures ─────────────────────────────────────────────────────

    private function god(array $attrs = []): User
    {
        return User::factory()->create(array_merge([
            'agency_id' => null,
            'username'  => 'landlord',
            'email'     => 'landlord@godmode.local',
            'user_type' => 'super_admin',
            'status'    => 'active',
        ], $attrs));
    }

    private function actAsGod(?User $user = null): self
    {
        $this->actingAs($user ?? $this->god(), 'godmode');

        return $this->withSession([
            'godmode.started_at'       => now(),
            'godmode.last_activity_at' => now(),
        ]);
    }

    private function agency(string $name, array $attrs = []): Agency
    {
        return Agency::factory()->create(array_merge([
            'name'      => $name,
            'subdomain' => strtolower(str_replace(' ', '-', $name)),
            'status'    => 'active',
        ], $attrs));
    }

    /** A receivable in $agency, encoded by a user of that agency. */
    private function receivable(Agency $agency, array $attrs = []): Receivable
    {
        $encoder = User::factory()->create(['agency_id' => $agency->id, 'user_type' => 'admin']);

        return Receivable::factory()->create(array_merge([
            'agency_id' => $agency->id,
            'user_id'   => $encoder->id,
            'date'      => now()->toDateString(),
            'status'    => 'received',
            'amount'    => 1000,
            'account'   => 'Placement Fee',
        ], $attrs));
    }

    private function filters(array $overrides = []): array
    {
        return app(GodReceivableService::class)->filters($overrides);
    }

    /** How many times a raw marker appears in the rendered HTML. */
    /**
     * A raw attribute without the base-class attribute normalisation, which
     * would otherwise match `data-rows-heading="pending-2"` for a request for
     * `data-rows-heading="pending"`.
     */
    private function rawOccurrences(\Illuminate\Testing\TestResponse $response, string $needle): int
    {
        return substr_count($response->getContent(), $needle);
    }

    private function occurrences(\Illuminate\Testing\TestResponse $response, string $needle): int
    {
        return substr_count($response->getContent(), $needle);
    }

    // ── access ───────────────────────────────────────────────────────

    #[Test]
    public function the_dashboard_payments_screen_and_drill_in_all_render_in_the_god_chrome(): void
    {
        $gulf = $this->agency('Gulf Horizon');
        $this->receivable($gulf, ['amount' => 2500]);

        $this->actAsGod();

        $dashboard = $this->get(route('godmode.dashboard'))->assertOk();
        $dashboard->assertSee('God Mode');
        // Criterion 1: nav names all three rooms, and the old standalone page
        // (Tailwind CDN) is gone.
        $dashboard->assertSeeInOrder(['Dashboard', 'Agencies', 'Payments']);
        $dashboard->assertDontSee('cdn.tailwindcss.com');
        $dashboard->assertSee(route('godmode.payments.index'), false);

        $index = $this->get(route('godmode.payments.index'))->assertOk();
        $index->assertSee('Gulf Horizon');
        $index->assertSee('₱2,500.00');

        $show = $this->get(route('godmode.payments.show', $gulf))->assertOk();
        $show->assertSee('Gulf Horizon');
        $show->assertSee('₱2,500.00');
    }

    #[Test]
    public function god_screens_are_not_cacheable(): void
    {
        $this->actAsGod();

        foreach ([route('godmode.payments.index'), route('godmode.dashboard')] as $url) {
            $response = $this->get($url)->assertOk();

            $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'), $url);
        }
    }

    #[Test]
    public function an_agency_admin_on_the_web_guard_cannot_reach_the_ledger(): void
    {
        $agency = $this->agency('Gulf Horizon');
        $admin = User::factory()->create([
            'agency_id' => $agency->id,
            'user_type' => 'admin',
            'status'    => 'active',
            'password'  => 'password',
        ]);

        $this->post('/login', ['email' => $admin->email, 'password' => 'password']);
        $this->assertTrue(auth('web')->check(), 'sanity: the web login succeeded');

        $this->get(route('godmode.payments.index'))->assertRedirect('/godmode/login');
        $this->get(route('godmode.payments.show', $agency))->assertRedirect('/godmode/login');
    }

    #[Test]
    public function a_super_admin_with_pending_status_is_refused_and_signed_out(): void
    {
        $gulf = $this->agency('Gulf Horizon');
        $pending = $this->god(['status' => 'pending']);
        $this->actAsGod($pending);

        $this->get(route('godmode.payments.index'))->assertForbidden();

        // No session survives: the second request is answered by the login
        // guard, not by the god gate, because the first one flushed the session.
        $this->assertFalse(auth('godmode')->check(), 'the suspended operator is signed out, not merely blocked');
        $this->get(route('godmode.dashboard'))->assertRedirect('/godmode/login');
        $this->get(route('godmode.payments.show', $gulf))->assertRedirect('/godmode/login');
    }

    #[Test]
    public function the_ledger_is_not_served_on_a_tenant_host(): void
    {
        $this->agency('Gulf Horizon');

        $this->assertSame(
            404,
            $this->call('GET', 'http://gulf-horizon.fixitautoservices.com/godmode/payments')->status()
        );
    }

    #[Test]
    public function an_unknown_agency_id_is_404_not_500(): void
    {
        $this->actAsGod();

        $this->get('/godmode/payments/999999')->assertNotFound();
    }

    /**
     * An out-of-range `?page=` on the drill-in is a page that does not exist,
     * not a crashed page. `paginate()` happily returns an empty set for page
     * 99, and the header's Last-payment tile read `->date` on a null
     * `first()` — a 500 where the honest answer is "no such page".
     */
    #[Test]
    public function an_out_of_range_page_on_the_drill_in_is_404_not_500(): void
    {
        $gulf = $this->agency('Gulf Horizon');
        $this->receivable($gulf, ['amount' => 1000]);

        $this->actAsGod();

        $this->get(route('godmode.payments.show', [$gulf, 'page' => 99]))->assertNotFound();
        $this->get(route('godmode.payments.show', [$gulf, 'page' => 0]))->assertOk();
        $this->get(route('godmode.payments.show', [$gulf, 'page' => 1]))->assertOk();
    }

    // ── read only ────────────────────────────────────────────────────

    #[Test]
    public function no_screen_offers_an_edit_or_approve_control_on_a_receivable(): void
    {
        $gulf = $this->agency('Gulf Horizon');
        $row = $this->receivable($gulf, ['status' => 'pending']);
        $this->receivable($gulf);

        // The branch that renders "cancelled or deleted": production has voided
        // rows, the old fixture did not, so the guard never ran against real
        // data. Both reasons, so both the index paragraph and the drill-in's
        // voided table are actually rendered when the assertions below run.
        $this->receivable($gulf)->delete();
        $this->receivable($gulf, ['status' => 'cancelled']);

        $this->actAsGod();

        $pages = [
            'the ledger'  => $this->get(route('godmode.payments.index'))->getContent(),
            'the drill-in' => $this->get(route('godmode.payments.show', $gulf))->getContent(),
            'the dashboard' => $this->get(route('godmode.dashboard'))->getContent(),
        ];

        // Case-insensitive, and applied to the whole tag INCLUDING attribute
        // values. The old pattern listed 'Delete' separately because it had no
        // /i flag, which meant `value="DELETE"` — the exact write verb in a
        // form-method spoof — was never matched, while `delete` was. A guard
        // whose coverage depends on which capitalisation an attacker picked is
        // not a guard. See card 6b06e5838608ea1aa8bce6ea.
        $verbs = 'forceDelete|destroy|delete|approve';

        foreach ($pages as $context => $html) {
            // Rendered controls, not vocabulary (same rule as GodModeAuditTest):
            // the voided paragraph legitimately says "(cancelled or deleted)" on
            // the ledger and "cancelled and deleted rows stay visible" on the
            // drill-in. That copy is operator-facing and must not be reworded to
            // dodge a test keyword. What must never exist is an actionable
            // affordance whose tag names a write — an <a>, <button>, <form> or
            // <input> carrying Delete/delete/destroy/forceDelete/Approve/approve.
            // Two passes, because a naive `[^>]*` stops at the first `>`:
            //  A) the whole tag, quote-aware — attribute values may legally
            //     contain `>` and a tag may span lines, so `[^>]*` truncates
            //     before the `>` that opens the label.
            //  B) the label text, `<a>`..`</a>` and `<button>`..`</button>`.
            //     This is what catches `<a href="#" class="btn">Delete</a>`,
            //     whose attribute list contains no verb at all: an inert anchor
            //     is still an affordance an operator can click, and the point of
            //     the screen is that no such affordance exists. Proved the hard
            //     way — pass A alone stayed green with exactly that anchor
            //     rendered on the page.
            $quoteAware = '~<(a|button|form|input)((?:[^>"\']|"[^"]*"|\'[^\']*\')*)>~i';
            preg_match_all($quoteAware, $html, $tags, PREG_SET_ORDER);
            preg_match_all('~<(a|button)\b[^>]*>([^<]*)</\1>~i', $html, $labelled, PREG_SET_ORDER);

            $verb = '/(?:^|[\s"\'\/=])'.$verbs.'/i';

            foreach ($tags as $m) {
                // Entity-decoded before matching: `&#68;ELETE` and
                // `D&#69;DETE` render as DELETE but contain no verb as source
                // text. html_entity_decode is the browser's own reading of the
                // tag, so this matches what an operator would actually see.
                $control = preg_replace('/\s+/', ' ', html_entity_decode($m[0], ENT_QUOTES | ENT_HTML5, 'UTF-8'));
                $this->assertDoesNotMatchRegularExpression($verb, $control,
                    "{$context} exposes a control naming a write verb: {$control}");
            }

            foreach ($labelled as $m) {
                $control = preg_replace('/\s+/', ' ', html_entity_decode($m[0], ENT_QUOTES | ENT_HTML5, 'UTF-8'));
                $label = trim(html_entity_decode((string) $m[2], ENT_QUOTES | ENT_HTML5, 'UTF-8'));
                $this->assertDoesNotMatchRegularExpression($verb, $label,
                    "{$context} exposes a control labelled with a write verb: {$control}");
            }

            // No write verb on a receivable: every <form> present is a GET
            // filter or the god-mode sign-out.
            preg_match_all('/<form[^>]*method="([^"]*)"/i', $html, $methods);
            foreach ($methods[1] as $method) {
                $this->assertContains(strtoupper($method), ['GET', 'POST'], "{$context}: unexpected form method {$method}");
            }

            // POST was previously allowed wholesale, "for the sign-out". That
            // allowance is exactly wide enough to admit a method spoof:
            // <form method="POST"><input name="_method" value="DELETE"> is a
            // POST as far as this test can see. Laravel honours _method during
            // parsing, so the tag is only harmless because no write route
            // exists (asserted below). Nothing on a read-only ledger has any
            // business overriding a verb.
            $this->assertDoesNotMatchRegularExpression('/name\s*=\s*["\']?_method/i', $html,
                "{$context} renders a form that overrides its HTTP verb via _method");
            $this->assertStringNotContainsString('receivables/'.$row->id, $html, "{$context} links to a receivable write path");

            // Anti-vacuity, per page: the dashboard carries no voided branch, so
            // this binds only where the guard claims to cover voided money.
            if ($context !== 'the dashboard') {
                $this->assertTrue(
                    $context === 'the ledger' ? str_contains($html, 'id="payments-voided"') : str_contains($html, 'id="payments-voided-table"'),
                    "{$context} did not render its voided listing, so the guard proved nothing about it"
                );
            }
        }

        // --- the actual guarantee -------------------------------------------
        // Everything above is a tripwire over rendered markup, and markup can
        // always be shaped in a way a regex does not anticipate. A JS-built
        // control (`onclick="this.closest('form').submit()"`) carries no
        // forbidden word at all and is indistinguishable from a benign button;
        // no amount of widening these patterns closes that. So the assertion
        // that actually holds the line is over the ROUTE TABLE: it is total
        // over the route set, not a sample of one page's HTML.
        //
        // This was proved the hard way. The form spoof above was reported as an
        // open hole; it is refused by the router because no write route exists
        // under this prefix, and refused for that reason alone.
        $mutating = ['POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'];
        foreach (app('router')->getRoutes() as $route) {
            $uri = $route->uri();
            if ($uri !== 'godmode/payments' && ! str_starts_with($uri, 'godmode/payments/')) {
                continue;
            }

            foreach ($route->methods() as $method) {
                $this->assertContains(strtoupper($method), ['GET', 'HEAD'],
                    "route '{$uri}' accepts {$method}: godmode/payments must be read-only");
            }
        }

        // Behavioural proof, the real version of the reported repro: every way
        // of asking for a write gets 405, including the _method override that
        // Laravel would honour if a handler existed.
        foreach (['PUT', 'PATCH', 'DELETE'] as $verb) {
            $this->call($verb, '/godmode/payments/'.$gulf->id)->assertStatus(405);
        }
        $this->post('/godmode/payments/'.$gulf->id)->assertStatus(405);
        $this->post('/godmode/payments')->assertStatus(405);
        $this->post('/godmode/payments/'.$gulf->id, ['_method' => 'DELETE'])->assertStatus(405);
        $this->call('POST', '/godmode/payments/'.$gulf->id, ['_method' => 'PUT'])->assertStatus(405);

        // And no data moved: 2 live rows + 1 soft-deleted + 1 cancelled = 4.
        $this->assertSame('pending', $row->fresh()->status);
        $this->assertSame(4, Receivable::withTrashed()->count());
    }

    // ── read-only stated, and an empty view explained (card 6b055e29) ─

    #[Test]
    public function both_screens_state_the_view_is_read_only_and_where_payments_are_recorded(): void
    {
        $gulf = $this->agency('Gulf Horizon');
        $this->receivable($gulf);

        $this->actAsGod();

        $this->get(route('godmode.payments.index'))
            ->assertOk()
            ->assertSee('data-readonly-note="payments-index"', false)
            ->assertSee('read-only view of money the agencies recorded', false)
            ->assertSee('inside its own app', false);

        // Drill-in re-pointed to agency_billing_payments (94244003). The view
        // keeps a read-only note but renamed the marker and now says payments
        // are recorded "from the village", next to the agreement. The old
        // contract described the receivables drill-in, which no longer exists.
        $this->get(route('godmode.payments.show', $gulf))
            ->assertOk()
            ->assertSee('data-readonly-note="payment-ledger"', false)
            ->assertSee('Read-only view.', false)
            ->assertSee('This screen only reads the ledger', false);
    }

    #[Test]
    public function the_ledger_says_how_many_agencies_have_never_recorded_a_receivable(): void
    {
        $gulf = $this->agency('Gulf Horizon');
        $this->agency('Toy-Schimmel');
        $this->receivable($gulf);

        $this->actAsGod();

        // All agencies: a true ratio, not a hardcoded string.
        $this->get(route('godmode.payments.index'))
            ->assertOk()
            ->assertSee('data-coverage-note="payments-index"', false)
            ->assertSee('1 of 2 agencies have never recorded a receivable; 1 have.', false);

        // One agency that has rows: a statement about that agency, not "1 of 1".
        $this->get(route('godmode.payments.index', ['agency' => $gulf->id]))
            ->assertOk()
            ->assertSee('This agency has recorded at least one receivable.', false)
            ->assertDontSee('1 of 1 agencies', false);

        // An id that does not exist is a sentence, not a 500 and not a ratio.
        $this->get(route('godmode.payments.index', ['agency' => 999999]))
            ->assertOk()
            ->assertDontSee('agencies have never recorded', false);
    }

    #[Test]
    public function a_zero_receivable_agency_drill_in_names_the_actual_reason_it_is_empty(): void
    {
        $empty = $this->agency('Toy-Schimmel');
        $gulf = $this->agency('Gulf Horizon');
        $this->receivable($gulf);

        $this->actAsGod();

        $this->get(route('godmode.payments.show', $empty))
            ->assertOk()
            ->assertSee('data-empty-reason="never-recorded"', false)
            ->assertSee('This agency has never recorded a receivable.', false);

        // An agency WITH rows but none in the window says so instead, and must
        // not claim it has never recorded one.
        $this->get(route('godmode.payments.show', [$gulf, 'from' => '2023-01', 'to' => '2023-05']))
            ->assertOk()
            ->assertSee('data-empty-reason="window"', false)
            ->assertDontSee('This agency has never recorded a receivable.', false);
    }

    // ── one computation ──────────────────────────────────────────────

    #[Test]
    public function per_agency_collected_sums_to_the_summary_collected_to_the_centavo(): void
    {
        $gulf = $this->agency('Gulf Horizon');
        $csdi = $this->agency('CSDI');

        $this->receivable($gulf, ['amount' => 1234.56]);
        $this->receivable($gulf, ['amount' => 0.01]);
        $this->receivable($csdi, ['amount' => 99999.99]);
        $this->receivable($csdi, ['amount' => 500, 'status' => 'pending']);
        $this->receivable($csdi, ['amount' => 700, 'status' => 'cancelled']);

        $this->actAsGod();

        $service = app(GodReceivableService::class);

        foreach ([
            [],
            ['account' => 'Placement Fee'],
            ['agency' => (string) $gulf->id],
            ['status' => 'pending'],
            ['q' => 'Gulf'],
        ] as $overrides) {
            $filters = $this->filters($overrides);
            $summary = $service->summary($filters);
            $rows = $service->perAgency($filters);

            $sum = 0;
            foreach ($rows as $row) {
                $sum += $service->toCents($row->collected);
            }

            $this->assertSame(
                $service->toCents($summary['collected']),
                $sum,
                'perAgency collected must equal summary() for filters '.json_encode($overrides)
            );
        }

        // 1,234.56 + 0.01 + 99,999.99 = 101,234.56
        $this->assertSame('101234.56', $service->summary($this->filters([]))['collected']);
    }

    #[Test]
    public function the_index_page_shows_the_same_collected_total_as_the_summary(): void
    {
        $gulf = $this->agency('Gulf Horizon');
        $this->receivable($gulf, ['amount' => 1500.25]);

        $this->actAsGod();

        $response = $this->get(route('godmode.payments.index'))->assertOk();

        $this->assertSame('1500.25', $response->viewData('summary')['collected']);
        $response->assertSee('₱1,500.25');
    }

    /**
     * B2R replaced "zero-collection agencies included": an agency with no rows
     * in the filter is not a ₱0.00 row. The same rule holds for a different
     * reason now that "zero" means "measured and zero".
     */
    #[Test]
    public function agencies_with_no_collections_are_still_listed(): void
    {
        $gulf = $this->agency('Gulf Horizon');
        $this->agency('Empty Client');

        $this->receivable($gulf, ['amount' => 100]);

        $this->actAsGod();

        $response = $this->get(route('godmode.payments.index'))->assertOk();

        // Not measured -> not a row in the table. (The filter dropdown still
        // offers every agency by name, which is how an operator reaches it.)
        $this->assertSame(0, $this->occurrences($response, 'data-agency-name="Empty Client"'));

        $rows = collect($response->viewData('perAgency'))->keyBy('name');
        $this->assertArrayNotHasKey('Empty Client', $rows->all(), 'an agency with no rows in the window is not measured');
        $this->assertSame('100.00', $rows['Gulf Horizon']->collected);
        $this->assertSame(1, $rows['Gulf Horizon']->row_count);
        $this->assertNotNull($rows['Gulf Horizon']->last_payment_date, 'the received row is this agency\'s last payment');
        $this->assertSame(1, $rows['Gulf Horizon']->received_count, 'received_count counts live received rows');
    }

    /**
     * B2R: `₱0.00` is a fact only when the filter measured the agency. An
     * agency with no rows in the status is ABSENT from the table, not a zero —
     * it used to render 15/16/13 rows of `COALESCE(NULL, 0)` that read as "this
     * agency collected nothing", when they meant "not counted in this filter".
     * The one zero allowed on screen is a measured zero: a live received row
     * whose amount is 0.00.
     */
    #[Test]
    public function agencies_with_no_rows_in_the_status_are_absent_not_zeroed(): void
    {
        $gulf = $this->agency('Gulf Horizon');
        $pendingOnly = $this->agency('Pending Only');
        $voidedOnly = $this->agency('Voided Only');
        $measuredZero = $this->agency('Measured Zero');
        $nothing = $this->agency('Nothing At All');

        $this->receivable($gulf, ['amount' => 1000]);
        $this->receivable($pendingOnly, ['amount' => 800, 'status' => 'pending']);
        $this->receivable($voidedOnly, ['amount' => 15000, 'status' => 'pending'])->delete();
        $this->receivable($measuredZero, ['amount' => 0]);
        $this->actAsGod();

        $perAgency = collect($this->get(route('godmode.payments.index'))->assertOk()->viewData('perAgency'));
        $names = $perAgency->pluck('name')->sort()->values()->all();

        // Measured agencies are listed, a real zero included; unmeasured ones
        // are not rows at all. (Default status is `received`, so Pending Only
        // is not measured in it.)
        $this->assertSame(['Gulf Horizon', 'Measured Zero'], $names);
        $this->assertSame('0.00', $perAgency->firstWhere('name', 'Measured Zero')->collected, 'a measured zero stays a zero');

        // The same on the status that used to zero everything but the leader.
        $pending = collect($this->get(route('godmode.payments.index', ['status' => 'pending']))->assertOk()->viewData('perAgency'));
        $this->assertSame(['Pending Only'], $pending->pluck('name')->all(), 'status=pending measures exactly the agencies with pending rows');
        $this->assertSame('800.00', $pending->first()->outstanding);

        // And the screen does not print a row for an agency it never measured.
        $html = $this->get(route('godmode.payments.index', ['status' => 'pending']))->assertOk()->getContent();
        $this->assertStringNotContainsString('data-agency-id="'.$voidedOnly->id.'"', $html);
        $this->assertStringNotContainsString('data-agency-id="'.$nothing->id.'"', $html);
        $this->assertStringNotContainsString('data-agency-id="'.$gulf->id.'"', $html, 'no collected-only agency on the pending list');
    }

    /**
     * B4 (reconciliation honesty): the agency table is an inner join on
     * `agencies`, so a receivable whose agency id no longer resolves would
     * drop out of the table while still counting in the KPI above it — a
     * list that silently fails to add up to its own total. Either the money
     * appears under a named bucket or the screen says it is missing. Silent
     * is not an option.
     */
    #[Test]
    public function deleting_an_agency_removes_its_receivables_so_the_table_still_matches_the_kpi(): void
    {
        $gulf = $this->agency('Gulf Horizon');
        $orphan = $this->agency('Orphan Incoming');
        $engineer = User::factory()->create(['agency_id' => $orphan->id, 'user_type' => 'admin']);

        $this->receivable($gulf, ['amount' => 1000]);
        $this->receivable($orphan, ['amount' => 4242.42]);

        // The agency row goes away underneath the money (a hard delete or a
        // cross-agency move that did not carry its receivables). The receivable
        // row survives; nothing joins to it any more.
        DB::table('agencies')->where('id', $orphan->id)->delete();
        $this->assertSame(0, DB::table('receivables')->where('agency_id', $orphan->id)->count(), 'FK cascades: the row goes too');
        $unjoined = DB::table('receivables')->whereNotIn('agency_id', DB::table('agencies')->select('id'))->count();
        $this->assertSame(0, $unjoined, 'so no receivable can be lost between the KPI and the table');

        $this->actAsGod();

        $response = $this->get(route('godmode.payments.index'))->assertOk();

        $summary = $response->viewData('summary');
        $this->assertSame('1000.00', $summary['collected'], 'the deleted agency took its money with it, consistently everywhere');

        $listed = collect($response->viewData('perAgency'))->sum(fn ($row) => app(GodReceivableService::class)->toCents($row->collected));
        $this->assertSame(app(GodReceivableService::class)->toCents($summary['collected']), $listed, 'the agency table must add up to the KPI');

        // The screen does not pretend the money exists under a nameless row.
        $response->assertDontSee('₱4,242.42');
        unset($engineer);
    }

    // ── window ───────────────────────────────────────────────────────

    #[Test]
    public function from_after_to_is_swapped_not_rejected(): void
    {
        $this->actAsGod();

        $response = $this->get(route('godmode.payments.index', ['from' => '2026-06', 'to' => '2026-01']))
            ->assertOk();

        $this->assertSame('2026-01', $response->viewData('filters')['from']);
        $this->assertSame('2026-06', $response->viewData('filters')['to']);
    }

    #[Test]
    public function an_unparseable_month_falls_back_instead_of_500(): void
    {
        $this->actAsGod();

        $response = $this->get(route('godmode.payments.index', ['from' => 'yesterday', 'to' => '2026-13']))
            ->assertOk();

        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}$/', $response->viewData('filters')['from']);
        $this->assertSame(now()->format('Y-m'), $response->viewData('filters')['to']);
    }

    #[Test]
    public function changing_the_window_moves_totals_and_series_together(): void
    {
        $gulf = $this->agency('Gulf Horizon');

        $this->receivable($gulf, ['amount' => 1000, 'date' => '2026-02-10']);
        $this->receivable($gulf, ['amount' => 4000, 'date' => '2026-08-10']);

        $this->actAsGod();

        $narrow = $this->get(route('godmode.payments.index', ['from' => '2026-01', 'to' => '2026-03']))->assertOk();
        $this->assertSame('1000.00', $narrow->viewData('summary')['collected']);
        $this->assertSame(1000, array_sum(array_map(
            fn ($v) => app(GodReceivableService::class)->toCents($v),
            $narrow->viewData('series')
        )) / 100);

        $wide = $this->get(route('godmode.payments.index', ['from' => '2026-01', 'to' => '2026-12']))->assertOk();
        $this->assertSame('5000.00', $wide->viewData('summary')['collected']);
    }

    #[Test]
    public function the_series_is_twelve_zero_filled_months_ending_at_to(): void
    {
        $gulf = $this->agency('Gulf Horizon');
        $this->receivable($gulf, ['amount' => 1234.56, 'date' => '2025-12-31']);

        $this->actAsGod();

        $response = $this->get(route('godmode.payments.index', ['from' => '2025-01', 'to' => '2026-11']))->assertOk();

        $series = $response->viewData('series');

        $this->assertCount(12, $series);
        $this->assertSame('2026-11', array_key_last($series));
        $this->assertSame('2025-12', array_key_first($series));
        $this->assertSame('1234.56', $series['2025-12']);
        $this->assertSame('0.00', $series['2026-01']);

        // One bar per month, with a label under each, no NaN in the markup.
        $html = $response->getContent();
        $this->assertSame(12, substr_count($html, 'data-month="'));
        $this->assertSame(12, substr_count($html, 'data-label="'));
        $this->assertStringNotContainsString('NaN', $html);
        $this->assertStringContainsString('data-amount="0.00"', $html);
    }

    // ── accounts ─────────────────────────────────────────────────────

    #[Test]
    public function a_single_account_filter_totals_only_its_rows(): void
    {
        $gulf = $this->agency('Gulf Horizon');
        $this->receivable($gulf, ['amount' => 700, 'account' => 'Placement Fee']);
        $this->receivable($gulf, ['amount' => 300, 'account' => 'Monthly Collection']);

        $this->actAsGod();

        $response = $this->get(route('godmode.payments.index', ['account' => 'Placement Fee']))->assertOk();

        $this->assertSame('700.00', $response->viewData('summary')['collected']);
    }

    #[Test]
    public function null_accounts_render_as_unspecified_and_are_counted_when_filtered(): void
    {
        $gulf = $this->agency('Gulf Horizon');
        $this->receivable($gulf, ['amount' => 250, 'account' => null]);
        $this->receivable($gulf, ['amount' => 750, 'account' => 'Placement Fee']);

        $this->actAsGod();

        $all = $this->get(route('godmode.payments.index'))->assertOk();
        $this->assertSame('1000.00', $all->viewData('summary')['collected']);

        $mix = collect($all->viewData('byAccount'))->firstWhere('account', '(unspecified)');
        $this->assertNotNull($mix, 'the null-account rows must not be dropped from the mix');
        $this->assertSame('250.00', $mix['collected']);
        $all->assertSee('(unspecified)');

        $only = $this->get(route('godmode.payments.index', ['account' => '(unspecified)']))->assertOk();
        $this->assertSame('250.00', $only->viewData('summary')['collected']);
    }

    // ── status / voided ──────────────────────────────────────────────

    #[Test]
    public function pending_shows_outstanding_under_an_outstanding_heading(): void
    {
        $gulf = $this->agency('Gulf Horizon');
        $this->receivable($gulf, ['amount' => 500, 'status' => 'received']);
        $this->receivable($gulf, ['amount' => 800, 'status' => 'pending']);

        $this->actAsGod();

        $response = $this->get(route('godmode.payments.show', [$gulf, 'status' => 'pending']))->assertOk();

        $this->assertSame('800.00', $response->viewData('summary')['outstanding']);
        $response->assertSee('Outstanding');

        // B2: the heading and the table agree. `status = pending` used to
        // render an "Outstanding" heading over rows that included received
        // ones — a table that contradicts its own label. The filter means
        // one thing on both screens: pending lists pending rows only.
        $rows = $response->viewData('rows');
        $this->assertSame(['pending'], array_values($rows->pluck('status')->unique()->all()));
        $this->assertSame($rows->count(), $this->occurrences($response, 'data-receivable-status="pending"'));
        $this->assertSame(0, $this->occurrences($response, 'data-receivable-status="received"'));

        // Same meaning on the ledger: `status = pending` is the outstanding
        // table, never the collected one.
        $ledger = $this->get(route('godmode.payments.index', ['status' => 'pending']))->assertOk();
        $this->assertSame('pending', $ledger->viewData('filters')['status']);
        // And the money on that screen is the outstanding money, not collected.
        $this->assertSame('0.00', $ledger->viewData('summary')['collected']);
        $this->assertSame('800.00', $ledger->viewData('summary')['outstanding']);
    }

    #[Test]
    public function a_soft_deleted_receivable_shows_with_a_badge_and_is_absent_from_collected(): void
    {
        $gulf = $this->agency('Gulf Horizon');
        $this->receivable($gulf, ['amount' => 1000]);
        $deleted = $this->receivable($gulf, ['amount' => 9000]);
        $deleted->delete();

        $this->actAsGod();

        // `status=all` is the state that sees voided rows; `received` (the
        // default) legitimately hides them, so ask for the unfiltered view.
        // F3: `status=all` is every row in the window, voided included. The
        // drill-in's own table is live money only — voided rows are listed
        // with a badge below it — so `all` must NOT count them, or the header
        // claims 6 rows above a 4-row table (234 vs 229 in QA).
        // The drill-in shows LIVE money only. On `status=all` the table it
        // lists and the count above it must be the same set: one live row.
        // (234 vs 229 in QA was the count including rows the table hides.)
        $response = $this->get(route('godmode.payments.show', [$gulf, 'status' => 'all']))->assertOk();

        $this->assertSame('1000.00', $response->viewData('summary')['collected']);
        $this->assertSame(1, $response->viewData('summary')['voided_count']);
        $this->assertSame(
            $response->viewData('rows')->total(),
            $response->viewData('summary')['row_count'],
            'status=all counts the rows the table lists, not the voided ones beside it'
        );

        $voided = $response->viewData('voided');
        $this->assertCount(1, $voided);
        $this->assertSame($deleted->id, $voided->first()->id);

        // AC11, restored: the voided row is only shown WITH the badge that says
        // it is voided, and never in the live table without one. If the live
        // table starts listing deleted rows again, this fails.
        $response->assertSee('data-badge="deleted"', false);
        $this->assertSame(0, $this->occurrences($response, 'data-receivable-page="live" data-receivable-id="'.$deleted->id.'"'),
            'a deleted row is not in the live receivables table');
        $this->assertSame(0, $this->occurrences($response, 'data-receivable-id="'.$deleted->id.'" data-receivable-page="live"'),
            'a deleted row is not in the live receivables table');
        $this->assertSame(1, $this->occurrences($response, 'data-voided-id="'.$deleted->id.'"'),
            'a deleted row appears exactly once, in the voided list');
        $response->assertSee('Voided money');

        // The ledger's own KPI strip reports the voided count too.
        // The ledger reports it on every status, including the default one:
        // the row is in the window, and the filter only narrows the money.
        $this->get(route('godmode.payments.index'))->assertOk()->assertSee('1 voided');
    }

    #[Test]
    public function a_cancelled_receivable_shows_with_a_badge_and_is_absent_from_collected(): void
    {
        $gulf = $this->agency('Gulf Horizon');
        $this->receivable($gulf, ['amount' => 1000]);
        $this->receivable($gulf, ['amount' => 450, 'status' => 'cancelled']);

        $this->actAsGod();

        $response = $this->get(route('godmode.payments.show', [$gulf, 'status' => 'all']))->assertOk();

        $this->assertSame('1000.00', $response->viewData('summary')['collected']);
        $this->assertSame(1, $response->viewData('summary')['voided_count']);

        $response->assertSee('data-badge="cancelled"', false);
        $response->assertSee('₱450.00');
    }

    /**
     * B3: the voided badge rendered a raw `ucfirst(status)` — "Cancelled" —
     * while the same row's marker said `cancelled`, so the badge an operator
     * reads and the badge a QA script reads disagreed with the rest of the
     * screen's vocabulary (which uses `deleted`, lowercase). One word,
     * lowercase, `voided`, for cancelled-and-deleted alike.
     */
    /**
     * F1: `voided_count` used to be a correlated sub-select built from a
     * SECOND builder, with that builder's bindings appended to the narrowed
     * statement's. Laravel binds positionally, so the narrowed placeholders
     * consumed the window's values and the date window silently shifted —
     * invisible on the default window, where both builders carry identical
     * bounds. The fix is a separate window-bound statement, and this test
     * asks the question the default window cannot: is the count the same as
     * an independent count over the same window, with the filter narrowed to
     * an agency AND an account?
     */
    #[Test]
    public function voided_count_is_computed_over_the_whole_window_and_never_shifts(): void
    {
        $gulf = $this->agency('Gulf Horizon');
        $csdi = $this->agency('CSDI');

        // Three voided rows across three months inside the window, one of
        // them outside the account filter, one belonging to another agency.
        $this->receivable($gulf, ['amount' => 100, 'date' => '2026-01-15'])->delete();
        $this->receivable($gulf, ['amount' => 200, 'date' => '2026-06-10', 'status' => 'cancelled']);
        $this->receivable($gulf, ['amount' => 300, 'date' => '2026-11-02', 'account' => 'Monthly Collection'])->delete();
        $this->receivable($csdi, ['amount' => 400, 'date' => '2026-03-03'])->delete();

        $this->actAsGod();

        $service = app(GodReceivableService::class);

        // Agency + account narrowed: two Gulf Placement Fee voided rows.
        $filters = $this->filters(['from' => '2026-01', 'to' => '2026-12', 'agency' => $gulf->id, 'account' => 'Placement Fee']);
        $this->assertSame(2, $service->summary($filters)['voided_count'], 'window = agency + account + date');

        // The same count, independently, with raw SQL.
        $raw = DB::table('receivables')
            ->where('agency_id', $gulf->id)
            ->where('account', 'Placement Fee')
            ->whereBetween('date', ['2026-01-01', '2026-12-31'])
            ->where(function ($q) {
                $q->where('status', 'cancelled')->orWhereNotNull('deleted_at');
            })
            ->count();
        $this->assertSame(2, $raw, 'sanity: the independent count agrees');

        // A narrower month window must move the count with the window, not
        // keep the default's. Under the old stitched statement this is where
        // the numbers silently came from the wrong bounds.
        $june = $this->filters(['agency' => $gulf->id, 'account' => 'Placement Fee', 'from' => '2026-06', 'to' => '2026-06']);
        $this->assertSame(1, $service->summary($june)['voided_count'], 'June only: the cancelled row');

        $q1 = $this->filters(['agency' => $gulf->id, 'account' => 'Placement Fee', 'from' => '2026-01', 'to' => '2026-01']);
        $this->assertSame(1, $service->summary($q1)['voided_count'], 'January only: the deleted row');

        // And it ignores `status` only: every status reports the same count.
        foreach (['received', 'pending', 'all'] as $status) {
            $f = $this->filters(['agency' => $gulf->id, 'from' => '2026-01', 'to' => '2026-12', 'status' => $status]);
            $this->assertSame(3, $service->summary($f)['voided_count'], "voided_count must ignore status={$status} but follow the window");
        }
    }

    /**
     * F3: the number on screen must be the number of rows a reader can see.
     * `status=all` used to report 234 above a 229-row table. Now the Rows
     * KPI, the header count and the table's own pagination total are one
     * number in every state, and voided rows are never part of it.
     */
    #[Test]
    public function the_rows_kpi_is_the_number_of_rows_the_table_lists_in_every_state(): void
    {
        $gulf = $this->agency('Gulf Horizon');
        $csdi = $this->agency('CSDI');

        for ($i = 0; $i < 3; $i++) {
            $this->receivable($gulf, ['amount' => 100 + $i]);
            $this->receivable($csdi, ['amount' => 50, 'status' => 'pending']);
        }
        // Two voided rows in the same window: one deleted, one cancelled.
        $this->receivable($gulf, ['amount' => 900])->delete();
        $this->receivable($csdi, ['amount' => 700, 'status' => 'cancelled']);

        $this->actAsGod();

        $service = app(GodReceivableService::class);

        foreach (['received', 'pending', 'all'] as $status) {
            $filters = $this->filters(['status' => $status]);
            $summary = $service->summary($filters);
            $page = $service->receivablePage($filters);

            $this->assertSame(
                $page->total(),
                $summary['row_count'],
                "Rows KPI and table disagree on status={$status}"
            );

            $index = $this->get(route('godmode.payments.index', ['status' => $status]))->assertOk();
            $this->assertSame(
                number_format($page->total()),
                $this->kpi($index, 'rows'),
                "rendered Rows KPI on status={$status}"
            );
            $this->assertSame(
                $page->total(),
                $service->perAgency($filters)->sum('row_count'),
                "per-agency row counts sum to the Rows KPI on status={$status}"
            );

            // The voided rows are counted, never listed.
            $this->assertSame(2, $summary['voided_count'], "voided count on status={$status}");
            foreach ($page as $row) {
                $this->assertNull($row->deleted_at, 'a voided row is never listed');
                $this->assertNotSame('cancelled', $row->status, 'a cancelled row is never listed');
            }
        }

        // Default (no rows in a status): "—", not a measured zero.
        $empty = $this->filters(['from' => '2020-01', 'to' => '2020-02']);
        $this->assertNull($service->summary($empty)['row_count'], 'an empty window is not "0 rows", it is unmeasured');
    }

    /**
     * B2R: the drill-in header and the ledger KPI print an em dash when the
     * filter measured no rows, instead of a `₱0.00` that reads as a fact.
     */
    #[Test]
    public function an_empty_window_renders_an_em_dash_not_a_zero(): void
    {
        $this->actAsGod();

        $index = $this->get(route('godmode.payments.index', ['from' => '2020-01', 'to' => '2020-02']))->assertOk();
        $this->assertSame('—', $this->kpi($index, 'rows'));

        $gulf = $this->agency('Gulf Horizon');
        $show = $this->get(route('godmode.payments.show', [$gulf, 'from' => '2020-01', 'to' => '2020-02']))->assertOk();
        $this->assertSame('—', $this->kpi($show, 'rows'));
    }

    /**
     * The drill-in's Collected tile is a fact only when the status filter
     * measured collected money. The default status is `received`, so for an
     * agency whose money is all voided the narrowed row set is empty: an
     * `₱0.00` there says "this agency collected nothing", when the truth is
     * "nothing here was collected, and ₱15,000 is voided". Same em-dash
     * treatment as the index (B2R).
     */
    #[Test]
    public function the_drill_in_collected_tile_is_an_em_dash_when_nothing_was_measured(): void
    {
        $voidedOnly = $this->agency('Voided Only', ['status' => '']);
        $this->receivable($voidedOnly, ['amount' => 15000, 'status' => 'pending'])->delete();

        $gulf = $this->agency('Gulf Horizon');
        $this->receivable($gulf, ['amount' => 0]);

        $this->actAsGod();

        $show = $this->get(route('godmode.payments.show', $voidedOnly))->assertOk();
        $this->assertSame('—', $this->kpi($show, 'collected'), 'nothing collected in this filter is not ₱0.00');

        // A measured zero stays a zero: a live received row of 0.00.
        $zero = $this->get(route('godmode.payments.show', $gulf))->assertOk();
        $this->assertSame('₱0.00', $this->kpi($zero, 'collected'), 'a measured zero is a fact');

        // And a window that measured nothing says so on the ledger too: the
        // agencies KPI is an em dash, not a fake zero, and its hint stops
        // claiming "at least one row".
        $empty = $this->get(route('godmode.payments.index', ['from' => '2020-01', 'to' => '2020-02']))->assertOk();
        $this->assertSame('—', $this->kpi($empty, 'agencies'));
        $this->assertSame('—', $this->kpi($empty, 'collected'));
        $this->assertStringContainsString('Nothing measured in this window', $empty->getContent());
    }

    #[Test]
    public function a_cancelled_row_carries_one_cancelled_badge_not_a_second_status_badge(): void
    {
        $gulf = $this->agency('Gulf Horizon');
        $this->receivable($gulf, ['amount' => 1200]);
        $this->receivable($gulf, ['amount' => 450, 'status' => 'cancelled']);

        $this->actAsGod();

        $response = $this->get(route('godmode.payments.show', [$gulf, 'status' => 'all']))->assertOk();

        // A cancelled row is voided, so it is never a live row: it appears
        // once, in the voided list, with the badge that says why (B3).
        $this->assertSame(0, $this->occurrences($response, 'data-receivable-status="cancelled"'),
            'the live table is live money only');
        $this->assertEqualsCanonicalizing(['received'], $this->rowStatuses($response->viewData('rows')), 'only the live row is listed');

        // The void list states the reason once, on the badge beside the
        // amount: "cancelled", lowercase, same vocabulary as `deleted`. The
        // second badge that used to repeat the status next to it is gone.
        $this->assertSame(1, $this->occurrences($response, 'data-badge="cancelled"'));
        $this->assertSame(0, $this->occurrences($response, 'data-badge="deleted"'));
        $this->assertSame(0, $this->occurrences($response, 'data-voided-status='));
        $this->assertSame(1, $this->occurrences($response, '>Cancelled</span>'));

        $voided = $response->viewData('voided');
        $this->assertCount(1, $voided);

        // The section says what it excludes, in words, not a cryptic heading.
        $response->assertSee('Excluded from totals');
        $response->assertSee('Voided money');
    }

    // ── search ───────────────────────────────────────────────────────

    // ── ageing (B1) ──────────────────────────────────────────────────

    /**
     * B1: `ageing()` re-converted an already-decimal accumulator with
     * `toCents()` on every bucket row, so the FIRST row in a bucket threw
     * `TypeError` (declared return `int` = "10.00" * 100 = 1000.0 float) and
     * the default 12-month window — the one every operator lands on —
     * returned 500. Passing row amounts through unchanged would have fixed
     * the 500 and left a 100x money error, so the assertion is on the
     * centavo value, not just the status code.
     */
    #[Test]
    public function ageing_renders_the_default_twelve_month_window_above_a_thousand_pesos(): void
    {
        $gulf = $this->agency('Gulf Horizon');

        // Three buckets, several rows each, whole pesos and centavos, at
        // amounts that cross ₱999.99 so a 100x shift is unmistakable.
        $fixtures = [
            [0, '1500.50'], [5, '1500.50'], [29, '999.99'],
            [31, '2500.25'], [60, '0.01'],
            [61, '1000.00'],
            [120, '4000.40'], [200, '1234.56'],
        ];

        // Amounts are asserted as written-out decimal strings below, not
        // computed through `toCents()`/`decimal()`: re-deriving the expected
        // value with the same helper the bug lived in would pass whatever
        // the helper did.
        $counts = ['0-30' => 0, '31-60' => 0, '61-90' => 0, '90+' => 0];
        $service = app(GodReceivableService::class);

        foreach ($fixtures as [$daysAgo, $amount]) {
            $this->receivable($gulf, [
                'amount'   => $amount,
                'status'   => 'pending',
                'date'     => now()->subDays($daysAgo)->toDateString(),
            ]);

            $bucket = match (true) {
                $daysAgo <= 30 => '0-30',
                $daysAgo <= 60 => '31-60',
                $daysAgo <= 90 => '61-90',
                default        => '90+',
            };
            $counts[$bucket]++;
        }

        $this->actAsGod();

        // Default filters: no from/to, i.e. the 12-month window the operator
        // gets on first load. This is the request that used to 500.
        $response = $this->get(route('godmode.payments.index'))->assertOk();

        $ageing = $response->viewData('ageing');
        $this->assertSame(GodReceivableService::AGEING_BUCKETS, array_keys($ageing));

        // Bucket by bucket: the count AND the centavo amount, written out.
        // `assertOk()` above catches the 500; these catch a 100x shift.
        // 0-30 = 1500.50 + 1500.50 + 999.99; 31-60 = 2500.25 + 0.01.
        $this->assertSame($counts['0-30'], $ageing['0-30']['count']);
        $this->assertSame('4000.99', $ageing['0-30']['amount']);
        $this->assertSame('2500.26', $ageing['31-60']['amount']);
        $this->assertSame($counts['61-90'], $ageing['61-90']['count']);
        $this->assertSame('1000.00', $ageing['61-90']['amount']);
        $this->assertSame($counts['90+'], $ageing['90+']['count']);

        // Oldest bucket: 4000.40 + 1234.56 = 5234.96 — above ₱999.99, and not
        // 100x that, and not ₱52.35 from a float round-trip.
        $this->assertSame('5234.96', $ageing['90+']['amount']);
        $response->assertSee('₱5,234.96');

        // Every pending centavo in the window is in exactly one bucket. Ageing
        // is outstanding money, so the comparison is against the pending view
        // (B2: collected/pending are two different questions).
        $bucketed = 0;
        foreach ($ageing as $row) {
            $bucketed += $service->toCents($row['amount']);
        }
        $pending = app(GodReceivableService::class)->summary(app(GodReceivableService::class)->filters(['status' => 'pending']));
        $this->assertSame($service->toCents($pending['outstanding']), $bucketed);
    }

    /**
     * The money bug behind B1, isolated: a bucket's amount must be the sum of
     * its rows, at any row count and any centavo. A 100x conversion is the
     * only way "₱10.00" becomes "1000.00".
     */
    #[Test]
    public function ageing_bucket_amounts_are_the_exact_centavo_sum_of_their_rows(): void
    {
        $gulf = $this->agency('Gulf Horizon');

        foreach (['10.00', '999.99', '0.01', '1500.05'] as $amount) {
            $this->receivable($gulf, ['amount' => $amount, 'status' => 'pending', 'date' => now()->subDays(10)->toDateString()]);
        }

        // One received row and one voided row must not appear in any bucket.
        $this->receivable($gulf, ['amount' => '5000.00', 'status' => 'received', 'date' => now()->subDays(10)->toDateString()]);
        $this->receivable($gulf, ['amount' => '7000.00', 'status' => 'pending', 'date' => now()->subDays(10)->toDateString()])->delete();

        $this->actAsGod();

        $ageing = $this->get(route('godmode.payments.index'))->assertOk()->viewData('ageing');

        // 10.00 + 999.99 + 0.01 + 1500.05 = 2510.05
        $this->assertSame('2510.05', $ageing['0-30']['amount']);
        $this->assertSame(4, $ageing['0-30']['count']);
        $this->assertSame('0.00', $ageing['90+']['amount']);
        $this->assertSame(0, $ageing['90+']['count']);
    }

    #[Test]
    public function a_percent_in_the_search_returns_zero_rows_not_the_whole_ledger(): void
    {
        $gulf = $this->agency('Gulf Horizon');
        $this->receivable($gulf, ['ref_ar' => 'AR-1234']);
        $this->receivable($gulf, ['ref_ar' => 'AR-9999']);

        $this->actAsGod();

        foreach (['%', '_', '%%', 'A%9'] as $wildcard) {
            $response = $this->get(route('godmode.payments.index', ['q' => $wildcard]))->assertOk();

            // No match in the window is "—", not a measured zero (F3) — the
            // money has no row set to measure, so the sentinel says so.
            $this->assertNull($response->viewData('summary')['row_count'], '"'.$wildcard.'" must be escaped');
            $this->assertSame(GodReceivableService::MEASURED_NOTHING, $response->viewData('summary')['collected']);
            $this->assertSame('—', $this->kpi($response, 'collected'));
            $this->assertSame(0, $response->viewData('perAgency')->count(), 'and it measures no agency');
        }
    }

    #[Test]
    public function search_matches_reference_particular_and_applicant_name_on_the_drill_in(): void
    {
        $gulf = $this->agency('Gulf Horizon');

        $applicant = Applicant::factory()->create([
            'agency_id'  => $gulf->id,
            'first_name' => 'Maria',
            'last_name'  => 'Cruz',
        ]);

        $this->receivable($gulf, ['ref_ar' => 'AR-7788', 'particular' => 'First instalment']);
        $this->receivable($gulf, ['ref_ar' => 'ZZ-0001', 'particular' => 'Second instalment', 'applicant_id' => $applicant->id]);

        $this->actAsGod();

        foreach (['7788', 'First instalment', 'Cruz'] as $term) {
            $response = $this->get(route('godmode.payments.show', [$gulf, 'q' => $term, 'status' => 'all']))->assertOk();

            $this->assertSame(1, $response->viewData('summary')['row_count'], '"'.$term.'" must match exactly one row');
        }

        $byName = $this->get(route('godmode.payments.show', [$gulf, 'q' => 'Cruz', 'status' => 'all']))->assertOk();
        $byName->assertSee('Maria Cruz');
    }

    #[Test]
    public function the_applicant_name_is_shown_on_the_drill_in_and_never_on_the_aggregates(): void
    {
        $gulf = $this->agency('Gulf Horizon');
        $applicant = Applicant::factory()->create([
            'agency_id'  => $gulf->id,
            'first_name' => 'Juan',
            'last_name'  => 'Dela Cruz',
        ]);
        $this->receivable($gulf, ['applicant_id' => $applicant->id]);

        $this->actAsGod();

        $this->get(route('godmode.payments.show', $gulf))->assertOk()->assertSee('Juan Dela Cruz');
        $this->get(route('godmode.payments.index'))->assertOk()->assertDontSee('Juan Dela Cruz');
        $this->get(route('godmode.dashboard'))->assertOk()->assertDontSee('Juan Dela Cruz');
    }

    // ── dashboard ────────────────────────────────────────────────────

    #[Test]
    public function the_dashboard_kpis_and_top_agencies_agree_with_the_ledger(): void
    {
        $gulf = $this->agency('Gulf Horizon');
        $csdi = $this->agency('CSDI');
        $quiet = $this->agency('Quiet Client');

        $this->receivable($gulf, ['amount' => 5000]);
        $this->receivable($csdi, ['amount' => 3000]);
        $this->receivable($csdi, ['amount' => 200, 'status' => 'pending']);
        $this->receivable($quiet, ['amount' => 10, 'date' => now()->subYears(2)->toDateString()]);

        $this->actAsGod();

        $dashboard = $this->get(route('godmode.dashboard'))->assertOk();
        $ledger = $this->get(route('godmode.payments.index'))->assertOk();

        $this->assertSame(
            $ledger->viewData('summary')['collected'],
            $dashboard->viewData('summaryRolling')['collected'],
            'the dashboard tile and the ledger KPI are one computation'
        );

        $top = collect($dashboard->viewData('top'));
        $this->assertSame('Gulf Horizon', $top->first()->name, 'highest collected first');
        $this->assertSame('CSDI', $top->get(1)->name);
        $this->assertLessThanOrEqual(5, $top->count());

        // Each top agency links to its drill-in.
        foreach ($top as $row) {
            $dashboard->assertSee(route('godmode.payments.show', $row->id), false);
        }

        $dashboard->assertSee('Top 5 agencies by collected');
    }

    #[Test]
    public function an_empty_database_renders_both_screens_without_a_fake_zero(): void
    {
        $this->actAsGod();

        $index = $this->get(route('godmode.payments.index'))->assertOk();
        $index->assertSee('—');
        $this->assertStringNotContainsString('NaN', $index->getContent());
        // Nothing has been measured yet: "—", not a ₱0.00 that claims a
        // measurement (B2R).
        $this->assertSame(GodReceivableService::MEASURED_NOTHING, $index->viewData('summary')['collected']);
        $this->assertSame('—', $this->kpi($index, 'collected'));

        $dashboard = $this->get(route('godmode.dashboard'))->assertOk();
        $this->assertStringNotContainsString('NaN', $dashboard->getContent());
        $this->assertSame(GodReceivableService::MEASURED_NOTHING, $dashboard->viewData('summaryThis')['collected']);
        $this->assertSame(GodReceivableService::MEASURED_NOTHING, $dashboard->viewData('summaryRolling')['collected']);
    }

    // ── query budget ─────────────────────────────────────────────────

    #[Test]
    public function the_ledger_does_not_scale_query_count_with_rows(): void
    {
        $agencies = [];

        for ($i = 1; $i <= 3; $i++) {
            $agencies[] = $this->agency('Agency '.$i);
        }

        // Fetching an existing user keeps the request a WEB request (the flag
        // stays on, so a scoped regression still fails here) while giving the
        // rows a real encoder: a factory create would need a tenant bound.
        $encoderId = DB::table('users')->where('agency_id', $agencies[0]->id)->value('id');

        foreach ($agencies as $agency) {
            $rows = [];
            for ($j = 0; $j < 60; $j++) {
                $rows[] = [
                    'agency_id' => $agency->id,
                    'user_id'   => $encoderId,
                    'code'      => str_pad((string) ($j + 1), 6, '0', STR_PAD_LEFT),
                    'date'      => now()->subMonths($j % 12)->toDateString(),
                    'status'    => $j % 3 === 0 ? 'pending' : 'received',
                    'amount'    => 100 + $j,
                    'account'   => 'Placement Fee',
                    'type'      => 'Full Payment',
                    'mode'      => 'Cash',
                    'particular' => 'Bulk row '.$j,
                    'created_at' => now(),
                    'updated_at' => now(),
                ];
            }

            DB::table('receivables')->insert($rows);
        }

        $this->actAsGod();

        // Warm the route (container, view resolution) then count only the work.
        $this->get(route('godmode.payments.index'))->assertOk();

        $count = 0;
        DB::listen(function () use (&$count) {
            $count++;
        });

        $this->get(route('godmode.payments.index'))->assertOk();

        $this->assertGreaterThan(0, $count, 'the listener must have been exercised');
        $this->assertLessThanOrEqual(12, $count, 'the ledger ran '.$count.' queries for 180 rows; it must not scale per row');

        // And the numbers are still one computation.
        $service = app(GodReceivableService::class);
        $filters = $this->filters([]);
        $sum = 0;
        foreach ($service->perAgency($filters) as $row) {
            $sum += $service->toCents($row->collected);
        }
        $this->assertSame($service->toCents($service->summary($filters)['collected']), $sum);
    }

    // ── money format ─────────────────────────────────────────────────

    #[Test]
    public function money_is_formatted_from_the_decimal_string(): void
    {
        $service = app(GodReceivableService::class);

        $this->assertSame('₱0.00', $service->formatMoney('0.00'));
        $this->assertSame('₱0.00', $service->formatMoney(null));
        $this->assertSame('₱0.05', $service->formatMoney('0.05'));
        $this->assertSame('₱1,234,567.89', $service->formatMoney('1234567.89'));
        $this->assertSame('₱-12.30', $service->formatMoney('-12.3'));

        // Integer centavos round-trip: no float ever touches this.
        $this->assertSame(123456789, $service->toCents('1234567.89'));
        $this->assertSame('1234567.89', $service->decimal('1234567.89'));
        $this->assertSame('0.00', $service->decimal(null));
    }

    /**
     * B2, taken to its end: the status filter must narrow EVERY number on the
     * screen, not only the row list. `status=pending` used to leave a
     * Collected KPI, a collected-only chart and per-agency collected totals
     * above an outstanding-only table — three answers to one question.
     *
     * States: `received` = collected, `pending` = outstanding, `all` = every
     * live row (voided rows are never summed, in any state). For each one:
     * sum(perAgency) == summary() == the rendered KPI, and the listed rows are
     * exactly the rows that were summed.
     */
    #[Test]
    public function the_status_filter_narrows_every_number_on_both_screens(): void
    {
        $gulf = $this->agency('Gulf Horizon');
        $csdi = $this->agency('CSDI');
        $this->agency('Empty Client');

        $this->receivable($gulf, ['amount' => 1234.56]);
        $this->receivable($gulf, ['amount' => 800, 'status' => 'pending']);
        $this->receivable($csdi, ['amount' => 99.99]);
        $this->receivable($csdi, ['amount' => 500.50, 'status' => 'pending']);
        // Voided: counted, never summed, never in the live tables.
        $this->receivable($csdi, ['amount' => 700, 'status' => 'cancelled']);
        $this->receivable($gulf, ['amount' => 400])->delete();

        $this->actAsGod();

        // Expected money per state, in centavos. Two live received rows
        // (1,234.56 + 99.99) and two live pending rows (800.00 + 500.50).
        $expected = [
            // `rows` is what the state sums: received rows, pending rows, or
            // every live row. Voided rows are never summed in any state.
            // `rows` is the number of rows the table lists in that state.
            // `received`/`pending` count their live rows; `all` counts every
            // row in the window, voided included (F3) — the same set
            // `receivablePage()` lists on `all`, not one number larger.
            'received' => ['collected' => 133455, 'outstanding' => 0, 'rows' => 2, 'statuses' => ['received'], 'live' => 2],
            'pending'  => ['collected' => 0, 'outstanding' => 130050, 'rows' => 2, 'statuses' => ['pending'], 'live' => 2],
            // `all` is every LIVE row in the window: one collected, one
            // pending per agency. The cancelled and the soft-deleted rows are
            // voided — counted, never listed in the table — so 234 vs 229
            // cannot recur (F3).
            'all'      => ['collected' => 133455, 'outstanding' => 130050, 'rows' => 4, 'statuses' => ['pending', 'received'], 'live' => 4],
        ];

        foreach ($expected as $status => $want) {
            $filters = app(GodReceivableService::class)->filters(['status' => $status]);
            $summary = app(GodReceivableService::class)->summary($filters);


            $this->assertSame($want['collected'], app(GodReceivableService::class)->toCents($summary['collected']), "summary collected for {$status}");
            $this->assertSame($want['outstanding'], app(GodReceivableService::class)->toCents($summary['outstanding']), "summary outstanding for {$status}");
                    $this->assertSame($want['rows'], $summary['row_count'], "summary row_count for {$status}");

            // A fresh service: nothing below may come from a warm cache.
            $this->app->forgetInstance(GodReceivableService::class);
            $service = app(GodReceivableService::class);

            $sumCollected = $sumOutstanding = 0;
            foreach ($service->perAgency($filters) as $row) {
                $sumCollected += $service->toCents($row->collected);
                $sumOutstanding += $service->toCents($row->outstanding);
            }
            $this->assertSame($want['collected'], $sumCollected, "sum(perAgency collected) for {$status}");
            $this->assertSame($want['outstanding'], $sumOutstanding, "sum(perAgency outstanding) for {$status}");

            $sumByAccount = 0;
            foreach ($service->byAccount($filters) as $row) {
                $sumByAccount += $service->toCents($row['collected']) + $service->toCents($row['outstanding']);
            }
            $this->assertSame($want['collected'] + $want['outstanding'], $sumByAccount, "byAccount total for {$status}");

            $series = 0;
            foreach ($service->monthlySeries($filters) as $amount) {
                $series += $service->toCents($amount);
            }
            $this->assertSame($want['collected'], $series, "monthlySeries collected for {$status}");

            // The ledger screen: the rendered KPI is the service's number.
            $index = $this->get(route('godmode.payments.index', ['status' => $status]))->assertOk();
            $this->assertSame($status, $index->viewData('filters')['status'], "ledger honours status={$status}");
            $this->assertSame($service->formatMoney($summary['collected']), $this->kpi($index, 'collected'), "rendered Collected KPI for {$status}");
            $this->assertSame($service->formatMoney($summary['outstanding']), $this->kpi($index, 'outstanding'), "rendered Outstanding KPI for {$status}");
            $this->assertSame(number_format($want['rows']), $this->kpi($index, 'rows'), "rendered Rows KPI for {$status}");

            // ... and the table lists exactly the rows it counted.
            $page = $service->receivablePage($filters);
            $this->assertSame($want['live'], $page->total(), "ledger table row count for {$status}");
            $this->assertSame($want['statuses'], $this->rowStatuses($page), "ledger table statuses for {$status}");

            // The drill-in agrees with the ledger, row for row.
            $show = $this->get(route('godmode.payments.show', [$gulf, 'status' => $status]))->assertOk();
            $this->assertSame($status, $show->viewData('filters')['status'], "drill-in honours status={$status}");
            $showSummary = $show->viewData('summary');
            // One agency: its own live rows, and its own voided ones on `all`.
            $gulfStatuses = match ($status) {
                'pending' => ['pending'],
                'received' => ['received'],
                default => ['pending', 'received'],
            };
            // `all` lists live rows only; the deleted row is voided.
            $this->assertSame(
                $service->formatMoney($status === 'pending' ? '0.00' : $showSummary['collected']),
                $this->kpi($show, 'collected'),
                "drill-in Collected KPI for {$status}"
            );
            $this->assertSame(
                $service->formatMoney($status === 'received' ? '0.00' : $showSummary['outstanding']),
                $this->kpi($show, 'outstanding'),
                "drill-in Outstanding KPI for {$status}"
            );
            $this->assertSame(
                $showSummary['row_count'],
                $show->viewData('rows')->total(),
                "drill-in lists every row its summary counted for {$status}"
            );
            $this->assertSame(
                $gulfStatuses,
                $this->rowStatuses($show->viewData('rows')),
                "drill-in table statuses for {$status}"
            );
        }

        // The dashboard has no status filter: it still means the whole ledger.
        $dashboard = $this->get(route('godmode.dashboard'))->assertOk();
        $this->assertSame(
            133455,
            app(GodReceivableService::class)->toCents($dashboard->viewData('summaryRolling')['collected']),
            'the dashboard still reports all live collected money'
        );
    }

    /** The distinct statuses of the rows a paginator lists, sorted. */
    private function rowStatuses($rows): array
    {
        $statuses = array_values($rows->pluck('status')->unique()->all());
        sort($statuses);

        return $statuses;
    }

    /** The text inside `<span data-kpi="key">value</span>`, tag-free. */
    private function kpi(\Illuminate\Testing\TestResponse $response, string $key): string
    {
        $pattern = '/data-kpi="'.preg_quote($key, '/').'"[^>]*>(.*?)<\/span>/s';
        $this->assertSame(1, preg_match($pattern, $response->getContent(), $m), "KPI {$key} must render exactly once");

        return trim(strip_tags($m[1]));
    }

    // ── no audit storm ───────────────────────────────────────────────

    #[Test]
    public function viewing_the_ledger_writes_no_bypass_audit_row(): void
    {
        $gulf = $this->agency('Gulf Horizon');
        $this->receivable($gulf);

        $this->actAsGod();

        $before = AuditEvent::withoutGlobalScopes()->count();

        $this->get(route('godmode.payments.index'))->assertOk();
        $this->get(route('godmode.payments.show', $gulf))->assertOk();
        $this->get(route('godmode.dashboard'))->assertOk();

        $this->assertSame($before, AuditEvent::withoutGlobalScopes()->count(), 'a page view is not an audit event');
    }
}
