<?php

namespace App\Http\Controllers;

use App\Models\Account;
use App\Models\Agency;
use App\Models\Agent;
use App\Models\AgentDeduction;
use App\Models\Applicant;
use App\Models\Branch;
use App\Models\Country;
use App\Models\ExpenseRequest;
use App\Models\ExpenseRequestItem;
use App\Models\ExpenseRequestStatusHistory;
use App\Models\User;
use App\Services\CurrencyConverter;
use App\Services\TransactionEditLog;
use App\Support\ModuleAccess;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Response;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class ExpenseRequestController extends Controller
{
    /** Agency id + user rows cached for the duration of one bulk import. */
    private ?int $bulkUserCacheAgency = null;
    private $bulkUserCache = null;

    /**
     * Tab 2 — Expenses & Payments: request list.
     *
     * Optional ?status= query param filters the table to one status
     * (Pending / Approved / For Releasing / Released / Cancelled).
     */
    public function index(): View
    {
        $agencyId = auth()->user()->agency_id;

        // (Toybits 2026-10-07) Encoder filter — optional ?encoder=<userId>.
        $activeEncoder = request()->query('encoder');

        // (Cyd 2026-11-04 card) Search bar — free text over the request header
        // (ref#, date, encoder) and every transaction line (agent, applicant,
        // particular, account, country, currency, amount, payment). A request
        // stays in the list when either its header or one of its lines matches,
        // so the result is every transaction related to the typed text.
        $activeSearch = trim((string) request()->query('q'));

        // Base scope = agency + row-visibility + branch rules. Both the table
        // and the encoder dropdown derive from it.
        $base = ExpenseRequest::query()
            ->where('agency_id', $agencyId)
            // (Cyd 2026-09-28 #4) Everyone except the privileged accounts
            // (Mae/Evelyn/Angel) and admins sees ONLY the requests they
            // created. Status changes still show on their own rows.
            ->when(! auth()->user()->seesAllAccountingData(),
                fn ($q) => $q->where('user_id', auth()->id()))
            // (Branch feature) Branch-locked users only see their own branch's requests.
            // (Josh 2026-11-08) Qualify the column: the totals aggregate joins
            // expense_request_items, which also has a branch_id -> 1052 ambiguous.
            ->when($this->branchLocked(), fn ($q) => $q->where('expense_requests.branch_id', auth()->user()->branch_id));

        $encoderIds = (clone $base)->whereNotNull('user_id')->distinct()->pluck('user_id')->all();
        $encoders   = User::whereIn('id', $encoderIds)->orderBy('name')->get(['id', 'name']);

        // (Toybits 2026-11-07) The Gulf ledger passed 15k requests / 15k lines.
        // Hydrating every request with all relations and rendering them on one
        // page blew the 256 MB PHP limit (PhpEngine OOM on /expense-request).
        // Tab counts + money totals are now aggregated in SQL and only one page
        // of rows is hydrated and rendered.
        $filtered = (clone $base)
            ->when($activeEncoder, fn ($q) => $q->where('user_id', $activeEncoder))
            ->when($activeSearch !== '', fn ($q) => $this->applySearch($q, $activeSearch));

        // Status tab filter (Toybits 2026-08-18). Invalid/absent status = show all.
        $status = request()->query('status');
        $activeStatus = in_array($status, ExpenseRequest::STATUSES, true) ? $status : null;

        // Per-status request counts for the tab badges (always over the full set).
        $statusCounts = array_fill_keys(ExpenseRequest::STATUSES, 0);
        $totalRequests = 0;
        foreach ((clone $filtered)->selectRaw('status, COUNT(*) as aggregate')
                     ->groupBy('status')->pluck('aggregate', 'status') as $statusKey => $count) {
            $totalRequests += (int) $count;
            if (array_key_exists($statusKey, $statusCounts)) {
                $statusCounts[$statusKey] = (int) $count;
            }
        }

        // (Josh 2026-11-11, card 6af431cc) The separate "Released · Unpaid" tab is
        // gone: every Released request belongs on the Released tab, so there is
        // no second view to keep in sync.
        $requests = (clone $filtered)
            ->with([
                'items.applicant', 'items.agent', 'items.account', 'items.country', 'items.branch',
                'user', 'branch',
            ])
            ->when($activeStatus, fn ($q) => $q->where('status', $activeStatus))
            ->orderByDesc('date')
            ->orderByDesc('id')
            ->paginate($this->indexPageSize())
            ->withQueryString();

        // (Josh 2026-11-08) Users who cannot see the money statistics do not get
        // the aggregate query at all — no wasted SUM over the ledger and no
        // chance of a totals-side SQL error taking the list down with it.
        $totals = auth()->user()->canSeeFinancialTotals()
            ? $this->currencyTotalsQuery($filtered)
            : $this->emptyCurrencyTotals();

        // Consolidated per-status dashboard totals (Toybits 2026-09-23): amount
        // split by currency + request count for every status, so the summary
        // card and the right-side status selector can render/toggle them.
        $statusTotals = [];
        foreach (ExpenseRequest::STATUSES as $statusKey) {
            $statusTotals[$statusKey] = [
                'PHP'   => $totals['status'][$statusKey]['PHP'] ?? 0.0,
                'USD'   => $totals['status'][$statusKey]['USD'] ?? 0.0,
                'count' => $statusCounts[$statusKey],
            ];
        }

        // Duplicate detection (Cyd 2026-10-23): colour ONLY the repeated entries.
        // The old amount+applicant key flagged 125 of 130 Gulf rows (every NULL
        // applicant matched every other one) and lit up whole multi-entry
        // requests. Now the key is date + charge + branch + agent + applicant +
        // account + currency + amount + payment, the first copy stays
        // clean, and the other transactions of a multi-entry request are never
        // dragged into the highlight.
        // (Toybits 2026-11-07) Same rules, but the fingerprint scan reads flat
        // rows from the DB instead of hydrating a model per line — the 15k-line
        // Gulf ledger stays well inside the memory limit.
        $fingerprintRows = (clone $filtered)
            ->join('expense_request_items as dup_items', 'dup_items.expense_request_id', '=', 'expense_requests.id')
            ->where('expense_requests.status', '!=', ExpenseRequest::STATUS_CANCELLED)
            ->toBase()
            ->select([
                'dup_items.id',
                'dup_items.expense_request_id',
                'dup_items.charge',
                'dup_items.agent_id',
                'dup_items.applicant_id',
                'dup_items.account_id',
                'dup_items.currency',
                'dup_items.amount',
                'dup_items.payment',
                'dup_items.created_at',
                'expense_requests.date',
                'expense_requests.branch_id',
            ])
            ->get();

        $itemsByFingerprint = [];
        foreach ($fingerprintRows as $row) {
            $fingerprint = $this->itemRowFingerprint($row);
            $itemsByFingerprint[$fingerprint][] = $row;
        }

        // Only lines that actually repeat need their full display data loaded.
        $duplicateIds = [];
        foreach ($itemsByFingerprint as $group) {
            if (count($group) >= 2) {
                foreach ($group as $member) {
                    $duplicateIds[] = (int) $member->id;
                }
            }
        }

        $duplicateItems = empty($duplicateIds)
            ? collect()
            : ExpenseRequestItem::with([
                'expenseRequest.user', 'expenseRequest.branch',
                'applicant', 'agent', 'account', 'country', 'branch',
            ])->whereIn('id', $duplicateIds)->get()->keyBy('id');

        $duplicateItemIds = [];
        // Josh 2026-11-02: the badge must say WHICH transaction it repeats, so
        // store the original line's reference for every flagged repeat.
        $duplicateOrigins = [];   // repeat item id => ['ref' => ..., 'same_request' => bool]
        // Josh 2026-11-04: clicking the badge opens the transactions behind the
        // duplicate, so keep each fingerprint group with its member lines.
        $duplicateGroups = [];    // group key => ['ref' => ..., 'items' => [...]]
        $duplicateGroupByItem = []; // repeat item id => group key
        $groupNo = 0;
        foreach ($itemsByFingerprint as $group) {
            if (count($group) < 2) {
                continue;
            }
            usort($group, fn ($a, $b) => [$a->created_at, $a->id] <=> [$b->created_at, $b->id]);
            $first = $duplicateItems->get((int) $group[0]->id);
            if (! $first) {
                continue;
            }
            $groupKey = 'duplicate-group-' . (++$groupNo);

            $members = [];
            foreach ($group as $index => $memberRow) {
                $member = $duplicateItems->get((int) $memberRow->id);
                if (! $member) {
                    continue;
                }
                $parent = $member->expenseRequest;
                $members[] = [
                    'id'             => (int) $member->id,
                    'ref'            => $parent?->reference_no,
                    'date'           => $parent?->date?->format('Y-m-d'),
                    'user'           => $parent?->user?->name ?? $parent?->user?->username,
                    'status_label'   => $member->statusLabel(),
                    'status_badge'   => $member->statusBadge(),
                    'branch'         => $member->branch?->name ?? $parent?->branch?->name,
                    'applicant'      => $member->applicant
                        ? $member->applicant->last_name . ', ' . $member->applicant->first_name
                        : null,
                    'agent'          => $member->agent?->name,
                    'currency'       => $member->currency,
                    'amount'         => (float) $member->amount,
                    'payment'        => (float) ($member->payment ?? 0),
                    'account'        => $member->account?->name,
                    'country'        => $member->country?->name,
                    'particular'     => $member->particular,
                    'charge'         => $member->charge,
                    'created_at'     => $member->created_at?->format('Y-m-d H:i'),
                    'is_original'    => $index === 0,
                ];
            }

            $duplicateGroups[$groupKey] = [
                'ref'   => $first->expenseRequest?->reference_no,
                'items' => $members,
            ];

            foreach (array_slice($group, 1) as $repeatRow) {
                $duplicateItemIds[] = (int) $repeatRow->id;
                $duplicateOrigins[(int) $repeatRow->id] = [
                    'ref'          => $first->expenseRequest?->reference_no,
                    'same_request' => (int) $first->expense_request_id === (int) $repeatRow->expense_request_id,
                ];
                $duplicateGroupByItem[(int) $repeatRow->id] = $groupKey;
            }
        }

        return view('expense_request.index', [
            'requests'         => $requests,
            'totalRequests'    => $totalRequests,
            'activeStatus'     => $activeStatus,
            'activeSearch'     => $activeSearch,
            'statusCounts'     => $statusCounts,
            'phpTotal'         => $totals['PHP'],
            'usdTotal'         => $totals['USD'],
            'totalAmount'      => round($totals['PHP'] + $totals['USD'] * config('expense.usd_to_php', 56), 2),
            // (Josh 2026-11-11, card 6af3ea66) The headline "PHP Total" on the
            // Expenses & Payments dashboard must show the RELEASED amount only,
            // not the sum of every status. Kept separate from $phpTotal so the
            // per-status breakdown below keeps its full-set numbers.
            'releasedPhpTotal' => $totals['status']['released']['PHP'],
            'releasedUsdTotal' => $totals['status']['released']['USD'],
            'releasedTotalAmount' => round(
                $totals['status']['released']['PHP']
                + $totals['status']['released']['USD'] * config('expense.usd_to_php', 56),
                2
            ),
            'chargeTotals'     => $totals['charge'],
            'pendingPhpTotal'       => $totals['status']['pending']['PHP'],
            'pendingUsdTotal'       => $totals['status']['pending']['USD'],
            'approvedPhpTotal'      => $totals['status']['approved']['PHP'],
            'approvedUsdTotal'      => $totals['status']['approved']['USD'],
            'forReleasingPhpTotal'  => $totals['status']['for_releasing']['PHP'],
            'forReleasingUsdTotal'  => $totals['status']['for_releasing']['USD'],
            'releasedPhpTotal'      => $totals['status']['released']['PHP'],
            'releasedUsdTotal'      => $totals['status']['released']['USD'],
            'cancelledPhpTotal'     => $totals['status']['cancelled']['PHP'],
            'cancelledUsdTotal'     => $totals['status']['cancelled']['USD'],
            'statusTotals'     => $statusTotals,
            'duplicateItemIds' => $duplicateItemIds,
            'duplicateOrigins' => $duplicateOrigins,
            'duplicateGroups'  => $duplicateGroups,
            'duplicateGroupByItem' => $duplicateGroupByItem,
            'encoders'         => $encoders,
            'activeEncoder'    => $activeEncoder,
        ]);
    }

    /**
     * (Toybits 2026-12-11) Refuse an agent-charged line that would be saved
     * without an agent.
     *
     * The agent is what routes a line to the ledger and to the Agents Report
     * (Commission / Cash Advance / Payments). A null agent_id drops the row
     * out of all three while the Expenses module still counts it, which is
     * exactly the mismatch the client reported. The applicant's own agent is
     * acceptable -- the ledger groups by the item's agent, and the applicant
     * determines it on the form anyway.
     */
    private function assertLineHasAgent(string $group, array $line, int $index): void
    {
        if ($group !== 'agent' || ! empty($line['agent_id'])) {
            return;
        }

        $applicantId = (int) ($line['applicant_id'] ?? 0);
        if ($applicantId > 0) {
            $applicantAgent = Applicant::where('agency_id', auth()->user()->agency_id)
                ->whereKey($applicantId)
                ->value('agent_id');
            if (! empty($applicantAgent)) {
                return;
            }
        }

        throw \Illuminate\Validation\ValidationException::withMessages([
            'lines.*.agent_id' => 'An agent-charged line needs an agent. Pick the agent, or an applicant that has one, then save again.',
        ]);
    }

    /**
     * Save-time duplicate check (Toybits 2026-08-16): a line is a duplicate
     * when an existing item in the same agency shares the same amount AND the
     * same applicant (null applicant matches null applicant).
     */
    public function checkDuplicates(Request $request): \Illuminate\Http\JsonResponse
    {
        $agencyId = auth()->user()->agency_id;

        $lines = $request->validate([
            'lines'                 => ['required', 'array', 'min:1'],
            'lines.*.applicant_id'  => ['nullable', 'integer'],
            'lines.*.amount'        => ['required', 'numeric'],
        ])['lines'];

        $duplicate = false;

        foreach ($lines as $line) {
            $applicantId = $line['applicant_id'] ?? null;
            $amount      = number_format((float) $line['amount'], 2);

            $query = ExpenseRequestItem::query()
                ->whereHas('expenseRequest', fn ($q) => $q->where('agency_id', $agencyId))
                ->where('amount', $amount);

            if ($applicantId === null) {
                $query->whereNull('applicant_id');
            } else {
                $query->where('applicant_id', $applicantId);
            }

            if ($query->exists()) {
                $duplicate = true;
                break;
            }
        }

        return response()->json(['duplicate' => $duplicate]);
    }

    /**
     * Duplicate key for an item: amount (2dp) + applicant id, null-aware.
     */
    private function duplicateKey(?float $amount, ?int $applicantId): string
    {
        return number_format((float) $amount, 2) . '|' . ($applicantId ?? 'null');
    }

    /**
     * Fingerprint for the list's duplicate highlight (Cyd 2026-10-23): same
     * date, charge, branch, agent, applicant, account, currency, amount and
     * payment. Description and country are deliberately NOT part of the key:
     * the re-uploaded batch in Gulf arrived with those two columns blank, so
     * matching on them hid the 62 genuine duplicate rows.
     */
    private function itemFingerprint(ExpenseRequest $requestModel, ExpenseRequestItem $item): string
    {
        $norm = fn ($v) => mb_strtolower(preg_replace('/\s+/', ' ', trim((string) $v)));

        return implode('|', [
            $requestModel->date?->format('Y-m-d') ?? '',
            $item->charge,
            $requestModel->branch_id ?? 'null',
            $item->agent_id ?? 'null',
            $item->applicant_id ?? 'null',
            $item->account_id,
            strtoupper((string) $item->currency),
            number_format((float) $item->amount, 2, '.', ''),
            number_format((float) ($item->payment ?? 0), 2, '.', ''),
        ]);
    }

    /**
     * Same fingerprint rules as itemFingerprint(), computed from a flat DB row
     * (no model hydration) so the duplicate scan stays cheap on large ledgers.
     */
    private function itemRowFingerprint($row): string
    {
        $norm = fn ($v) => mb_strtolower(preg_replace('/\s+/', ' ', trim((string) $v)));

        $date = $row->date ? \Illuminate\Support\Carbon::parse($row->date)->format('Y-m-d') : '';

        return implode('|', [
            $date,
            $row->charge,
            $row->branch_id ?? 'null',
            $row->agent_id ?? 'null',
            $row->applicant_id ?? 'null',
            $row->account_id,
            strtoupper((string) $row->currency),
            number_format((float) $row->amount, 2, '.', ''),
            number_format((float) ($row->payment ?? 0), 2, '.', ''),
        ]);
    }

    /**
     * SQL-aggregated version of currencyTotals() (Toybits 2026-11-07) — identical
     * results, but it never loads the expense lines into PHP.
     */
    private function currencyTotalsQuery($query): array
    {
        // Clone: joining must not leak into the caller's $filtered query, which
        // the duplicate-fingerprint scan joins again on the same table.
        $rows = (clone $query)
            ->join('expense_request_items as agg_items', 'agg_items.expense_request_id', '=', 'expense_requests.id')
            ->toBase()
            ->selectRaw('expense_requests.status as st, agg_items.currency as cur, agg_items.charge as ch, SUM(agg_items.amount) as total')
            ->groupBy('expense_requests.status', 'agg_items.currency', 'agg_items.charge')
            ->get();

        $php = 0.0;
        $usd = 0.0;
        $charge = ['office' => 0.0, 'agent' => 0.0];
        $status = [
            'pending'       => ['PHP' => 0.0, 'USD' => 0.0],
            'approved'      => ['PHP' => 0.0, 'USD' => 0.0],
            'for_releasing' => ['PHP' => 0.0, 'USD' => 0.0],
            'released'      => ['PHP' => 0.0, 'USD' => 0.0],
            'cancelled'     => ['PHP' => 0.0, 'USD' => 0.0],
        ];

        foreach ($rows as $row) {
            $isCancelled = $row->st === ExpenseRequest::STATUS_CANCELLED;
            $statusKey = in_array($row->st, ['approved', 'for_releasing', 'released'], true)
                ? $row->st
                : 'pending';
            $isUsd = $row->cur === 'USD';
            $amount = (float) $row->total;

            if ($isCancelled) {
                $status['cancelled'][$isUsd ? 'USD' : 'PHP'] += $amount;
                continue;
            }

            if ($isUsd) {
                $usd += $amount;
            } else {
                $php += $amount;
            }

            $status[$statusKey][$isUsd ? 'USD' : 'PHP'] += $amount;
            $charge[$row->ch] = ($charge[$row->ch] ?? 0) + $amount;
        }

        return [
            'PHP'    => round($php, 2),
            'USD'    => round($usd, 2),
            'charge' => $charge,
            'status' => [
                'pending'       => ['PHP' => round($status['pending']['PHP'], 2), 'USD' => round($status['pending']['USD'], 2)],
                'approved'      => ['PHP' => round($status['approved']['PHP'], 2), 'USD' => round($status['approved']['USD'], 2)],
                'for_releasing' => ['PHP' => round($status['for_releasing']['PHP'], 2), 'USD' => round($status['for_releasing']['USD'], 2)],
                'released'      => ['PHP' => round($status['released']['PHP'], 2), 'USD' => round($status['released']['USD'], 2)],
                'cancelled'     => ['PHP' => round($status['cancelled']['PHP'], 2), 'USD' => round($status['cancelled']['USD'], 2)],
            ],
        ];
    }

    /**
     * Zero-shaped money totals used when the caller may not see the
     * statistics at all (Josh 2026-11-08). Same keys as currencyTotalsQuery()
     * so the view/controller contract stays identical.
     */
    private function emptyCurrencyTotals(): array
    {
        $zero = ['PHP' => 0.0, 'USD' => 0.0];

        return [
            'PHP'    => 0.0,
            'USD'    => 0.0,
            'charge' => ['office' => 0.0, 'agent' => 0.0],
            'status' => [
                'pending'       => $zero,
                'approved'      => $zero,
                'for_releasing' => $zero,
                'released'      => $zero,
                'cancelled'     => $zero,
            ],
        ];
    }

    /**
     * Create form.
     */
    public function create(): View
    {
        $agencyId = auth()->user()->agency_id;
        $user = auth()->user();

        // (Branch feature) Branch accounts only file expenses for their OWN branch
        // (admins/main-office users see the full list and pick freely).
        $branches = Branch::where('agency_id', $agencyId);
        $agents = Agent::where('agency_id', $agencyId)->with('branch');
        if ($this->branchLocked($user)) {
            $branches->where('id', $user->branch_id);
            $agents->where(function ($q) use ($user) {
                $q->where('branch_id', $user->branch_id)->orWhereNull('branch_id');
            });
        }
        $branches = $branches->orderBy('name')->get();
        $agents = $agents->orderBy('name')->get();
        // Applicant dropdown order (Josh 2026-12-03): FIRST NAME alphabetical.
        // Names that do not start with a letter (e.g. a leading "," or ".")
        // are grouped at the very top, ahead of the A-Z run. Then surname and
        // id break ties so the order is stable across requests.
        $applicants = Applicant::where('agency_id', $agencyId)
            ->orderByRaw("CASE WHEN TRIM(first_name) REGEXP '^[A-Za-z\u{00D1}\u{00F1}]' THEN 1 ELSE 0 END")
            ->orderBy('first_name')
            ->orderBy('last_name')
            ->orderBy('id')
            ->get(['id', 'agent_id', 'first_name', 'middle_name', 'last_name', 'suffix']);
        $countries = Country::orderBy('name')->get();

        // Main accounts (with children) + flat selectable account list for the two-level picker.
        $mains = Account::mains()->with('children')
            ->where('agency_id', $agencyId)
            ->orderBy('name')
            ->get();

        $allAccounts = collect();
        foreach ($mains as $main) {
            foreach ($main->children as $child) {
                $allAccounts->push((object) [
                    'id'          => $child->id,
                    'parent_id'   => $main->id,
                    'name'        => $main->name . ' → ' . $child->name,
                    'charge_type' => $child->charge_type ?? 'office',
                ]);
            }
            if ($main->children->isEmpty()) {
                $allAccounts->push((object) [
                    'id'          => $main->id,
                    'parent_id'   => $main->id,
                    'name'        => $main->name,
                    'charge_type' => $main->charge_type ?? 'office',
                ]);
            }
        }

        return view('expense_request.create', compact(
            'branches', 'agents', 'applicants', 'countries', 'mains', 'allAccounts'
        ) + [
            // CYD 2026-11-04: Main Office / Main Branch users can tag each line
            // with its own branch. Branch-locked users never see the field.
            'showLineBranch' => ! $this->branchLocked($user),
        ]);
    }

    /**
     * Edit form for an existing expense request (Cyd 2026-11-01: Admin +
     * Accounting may edit Receivable and Expenses & Payments transactions).
     * Reuses the create screen — it is pre-filled with the saved lines.
     */
    public function edit(ExpenseRequest $expenseRequest): View
    {
        $this->authorizeAgency($expenseRequest);

        // Admin + Accounting edit anything; a Requestor may edit their own
        // request while it is Pending (Cyd 2026-11-09, "Upload and Edit").
        $user = auth()->user();
        if (! $user) {
            abort(403, 'You must be signed in to edit transactions.');
        }
        if (! $user->canEditTransaction($expenseRequest)) {
            abort(403, $user->transactionEditRefusal($expenseRequest));
        }
        if ($this->branchLocked($user) && $expenseRequest->branch_id !== null
            && (int) $expenseRequest->branch_id !== (int) $user->branch_id) {
            abort(403, 'You can only edit expense requests for your own branch.');
        }

        $agencyId = auth()->user()->agency_id;

        $branches = Branch::where('agency_id', $agencyId);
        $agents = Agent::where('agency_id', $agencyId)->with('branch');
        if ($this->branchLocked($user)) {
            $branches->where('id', $user->branch_id);
            $agents->where(function ($q) use ($user) {
                $q->where('branch_id', $user->branch_id)->orWhereNull('branch_id');
            });
        }
        $branches = $branches->orderBy('name')->get();
        $agents = $agents->orderBy('name')->get();
        // Same order as create(): non-alphabetic first names first, then A-Z by first name.
        $applicants = Applicant::where('agency_id', $agencyId)
            ->orderByRaw("CASE WHEN TRIM(first_name) REGEXP '^[A-Za-z\u{00D1}\u{00F1}]' THEN 1 ELSE 0 END")
            ->orderBy('first_name')
            ->orderBy('last_name')
            ->orderBy('id')
            ->get(['id', 'agent_id', 'first_name', 'middle_name', 'last_name', 'suffix']);
        $countries = Country::orderBy('name')->get();

        $mains = Account::mains()->with('children')
            ->where('agency_id', $agencyId)
            ->orderBy('name')
            ->get();

        $allAccounts = collect();
        foreach ($mains as $main) {
            foreach ($main->children as $child) {
                $allAccounts->push((object) [
                    'id'          => $child->id,
                    'parent_id'   => $main->id,
                    'name'        => $main->name . ' → ' . $child->name,
                    'charge_type' => $child->charge_type ?? 'office',
                ]);
            }
            if ($main->children->isEmpty()) {
                $allAccounts->push((object) [
                    'id'          => $main->id,
                    'parent_id'   => $main->id,
                    'name'        => $main->name,
                    'charge_type' => $main->charge_type ?? 'office',
                ]);
            }
        }

        // Card 6b05a95b: a row may hold a top-level account the option list
        // does not offer. Give the partial its label so the saved account is
        // displayed instead of silently blanked.
        $accountLabels = Account::where('agency_id', $agencyId)
            ->whereIn('id', $expenseRequest->items->pluck('account_id')->filter()->unique()->all())
            ->with('parent')
            ->get()
            ->keyBy('id');

        $existingLines = $expenseRequest->items->map(function (ExpenseRequestItem $item) use ($accountLabels) {
            $itemAccount = $accountLabels->get($item->account_id);

            return [
                'id'           => $item->id,
                'charge'       => $item->charge,
                'agent_id'     => $item->agent_id,
                'applicant_id' => $item->applicant_id,
                'country_id'   => $item->country_id,
                'currency'     => $item->currency,
                'amount'       => $item->amount,
                'payment'      => $item->payment,
                'particular'   => $item->particular,
                'account_id'   => $item->account_id,
                // Toybits 2026-11-04: the line partial reads sub_account_id, so the
                // Account Type picker (and the Payments visibility) now preselects
                // correctly when editing an existing transaction.
                'sub_account_id' => $item->account_id,
                // Label for an account the option list omits (top-level rows).
                'account_name'        => $itemAccount
                    ? ($itemAccount->parent ? $itemAccount->parent->name . ' → ' . $itemAccount->name : $itemAccount->name)
                    : null,
                'account_charge_type' => $itemAccount?->charge_type,
                'branch_id'    => $item->branch_id,
                'has_file'     => (bool) $item->file_path,
            ];
        })->all();

        return view('expense_request.create', compact(
            'branches', 'agents', 'applicants', 'countries', 'mains', 'allAccounts'
        ) + [
            'record'         => $expenseRequest,
            'isEdit'         => true,
            'existingLines'  => $existingLines,
            'showLineBranch' => ! $this->branchLocked($user),
        ]);
    }

    /**
     * Save an edited expense request: header + line items (add / update / remove).
     * The reference number, encoder and status roll-up stay untouched.
     */
    public function update(Request $request, ExpenseRequest $expenseRequest): RedirectResponse
    {
        $this->authorizeAgency($expenseRequest);

        // Admin + Accounting edit anything; a Requestor may edit their own
        // request while it is Pending (Cyd 2026-11-09, "Upload and Edit").
        $user = auth()->user();
        if (! $user) {
            abort(403, 'You must be signed in to edit transactions.');
        }
        if (! $user->canEditTransaction($expenseRequest)) {
            abort(403, $user->transactionEditRefusal($expenseRequest));
        }
        if ($this->branchLocked($user) && $expenseRequest->branch_id !== null
            && (int) $expenseRequest->branch_id !== (int) $user->branch_id) {
            abort(403, 'You can only edit expense requests for your own branch.');
        }

        $agencyId = $user->agency_id;

        $validated = $request->validate([
            'date'      => ['nullable', 'date'],
            'branch_id' => ['nullable', 'integer', 'exists:branches,id'],
            'notes'     => ['nullable', 'string'],
            'lines'     => ['required', 'array', 'min:1'],
            'lines.*.id'              => ['nullable', 'integer'],
            'lines.*.charge'          => ['required', 'in:office,agent'],
            'lines.*.branch_id'       => ['nullable', 'integer', Rule::exists('branches', 'id')->where('agency_id', $agencyId)],
            'lines.*.main_account_id' => ['nullable', 'integer', 'exists:accounts,id'],
            'lines.*.sub_account_id'  => ['nullable', 'integer', 'exists:accounts,id'],
            'lines.*.agent_id'        => ['nullable', 'integer', 'exists:agents,id'],
            'lines.*.applicant_id'    => ['nullable', 'integer', 'exists:applicants,id'],
            'lines.*.country_id'      => ['nullable', 'integer', 'exists:countries,id'],
            'lines.*.currency'        => ['required', 'in:PHP,USD'],
            'lines.*.amount'          => ['required', 'numeric', 'min:0.01'],
            'lines.*.payment'         => ['nullable', 'numeric', 'min:0'],
            'lines.*.particular'      => ['nullable', 'string'],
            'lines.*.file'            => ['nullable', 'file', 'max:5120'],
        ] + \App\Support\RequestAttachments::rules());

        $branchId = $validated['branch_id'] ?? null;

        if ($this->branchLocked($user)) {
            if (blank($branchId)) {
                $branchId = $user->branch_id;
            } elseif ((int) $branchId !== (int) $user->branch_id) {
                return back()->withErrors([
                    'branch_id' => 'You can only file expense requests for your own branch.',
                ])->withInput();
            }
        }

        // (Toybits 2026-12-03) An edit that leaves the request-level Branch on
        // "- select -" must not blank the existing branch.
        if (blank($branchId)) {
            $branchId = $expenseRequest->branch_id;
        }

        // (Toybits 2026-12-03) A Main Office user files one branch PER LINE and
        // reasonably leaves the request-level Branch on "- select -". That
        // saved a null header branch, so the request table showed no branch at
        // all even though every line named one (Ref 29116: lines on different
        // branches, header empty). Resolve the header from the lines.
        $lineBranches = collect($validated['lines'] ?? [])
            ->pluck('branch_id')
            ->filter(fn ($b) => ! blank($b))
            ->map(fn ($b) => (int) $b)
            ->unique();

        // A mixed-branch request keeps the header empty on purpose: there is no
        // single branch to print, and the table shows each line's own branch.
        if (blank($branchId) && $lineBranches->count() === 1) {
            $branchId = $lineBranches->first();
        }

        // Fall back to the editing user's own branch rather than writing null.
        if (blank($branchId) && $lineBranches->count() <= 1 && (int) $user->branch_id > 0) {
            $branchId = (int) $user->branch_id;
        }

        if ($branchId) {
            $branch = Branch::where('agency_id', $agencyId)->find($branchId);
            if (! $branch) {
                return back()->withErrors(['branch_id' => 'Invalid branch for this agency.'])->withInput();
            }
        }

        try {
            DB::transaction(function () use ($request, $validated, $agencyId, $branchId, $expenseRequest) {
                // Card 6b056e02: every edit must land in Status / Transaction
                // History. Snapshot before/after (getChanges() is gone once
                // the next save runs) and write one grouped row at the end.
                $originalHeader = $expenseRequest->getAttributes();
                $originalItems = $expenseRequest->items()->get()
                    ->mapWithKeys(fn ($i) => [$i->id => $i->getAttributes()])
                    ->all();

                $expenseRequest->update([
                    'date'      => $validated['date'] ?? $expenseRequest->date,
                    'branch_id' => $branchId,
                    'notes'     => $validated['notes'] ?? null,
                ]);

                $keptIds = [];

                // (Toybits 2026-12-11, card "NO LINE ITEMS") Lines the user
                // explicitly removed with the REMOVE button. Everything else
                // missing from `lines` is treated as removed too, because the
                // page posts the complete set on every save -- so an older
                // line silently dropping out of the payload is indistinguishable
                // from a user deleting it, and it was deleted without a word.
                // That is how a valid request ends up rendering "No line items"
                // with no error shown (reproduced 2026-12-11 on request 28798:
                // saving a partially posted form removed two lines and still
                // reported success). The floor below makes emptying a request
                // impossible, and the count check tells the user when a save
                // would drop lines they did not ask to drop.
                $removedIds = collect($request->input('removed_line_ids', []))
                    ->filter(fn ($v) => is_numeric($v))
                    ->map(fn ($v) => (int) $v)
                    ->all();

                foreach ($validated['lines'] as $index => $line) {
                    // Same account-group rules as store(): the account must match
                    // the charge (office / agent) and, for office lines, the
                    // presence of an applicant.
                    $group = $line['charge'] === 'agent'
                        ? 'agent'
                        : (! empty($line['applicant_id']) ? 'applicant' : 'office');

                    // Card 6b05a95b: one resolver for both paths so a top-level
                    // account (no parent) stays itself instead of being looked
                    // up as a child and rejected -- or silently re-booked.
                    $resolved = $this->resolveLineAccount($line, $group, $agencyId, $index);
                    $account = $resolved['account'];
                    $main = $resolved['main'];

                    // (Toybits 2026-12-11) An agent-charged line with no agent is
                    // invisible everywhere that matters: the ledger and the whole
                    // Agents Report read items through agent_id, so the amount is
                    // counted as a released expense but never reaches any agent.
                    // 2,590 released rows had drifted in that way (P23.9M). Either
                    // the agent is named, or the row's applicant supplies it.
                    $this->assertLineHasAgent($group, $line, $index);

                    if (! empty($line['agent_id'])) {
                        $agentQuery = Agent::where('agency_id', $agencyId);
                        if ($branchId) {
                            $agentQuery->where('branch_id', $branchId);
                        }
                        if (! $agentQuery->whereKey($line['agent_id'])->exists()) {
                            throw \Illuminate\Validation\ValidationException::withMessages([
                                'lines.*.agent_id' => 'Agent must belong to the selected branch.',
                            ]);
                        }
                    }

                    if (! empty($line['applicant_id'])) {
                        $applicant = Applicant::where('agency_id', $agencyId)->find($line['applicant_id']);
                        $agentId = $line['agent_id'] ?? null;
                        if (! $applicant || ($agentId && $applicant->agent_id !== (int) $agentId)) {
                            throw \Illuminate\Validation\ValidationException::withMessages([
                                'lines.*.applicant_id' => 'Applicant must belong to the selected agent.',
                            ]);
                        }
                    }

                    $payload = [
                        // Per-line branch (main office users); defaults to the request's branch.
                        'branch_id'    => $line['branch_id'] ?? $branchId,
                        'charge'       => $line['charge'],
                        'agent_id'     => $line['agent_id'] ?? null,
                        'applicant_id' => $line['applicant_id'] ?? null,
                        'country_id'   => $line['country_id'] ?? null,
                        'currency'     => $line['currency'],
                        'amount'       => $line['amount'],
                        'payment'      => $line['payment'] ?? 0,
                        'account_id'   => $account->id,
                        'particular'   => $line['particular'] ?? null,
                    ];

                    $filePath = $this->storeLineFile($request, $index);
                    if ($filePath) {
                        $payload['file_path'] = $filePath;
                    }

                    $itemId = $line['id'] ?? null;
                    $item = $itemId
                        ? $expenseRequest->items()->whereKey($itemId)->first()
                        : null;

                    if ($item) {
                        $item->update($payload);
                        $keptIds[] = $item->id;
                    } else {
                        $created = $expenseRequest->items()->create($payload + [
                            'status' => ExpenseRequest::STATUS_PENDING,
                        ]);
                        $keptIds[] = $created->id;
                    }
                }

                // Lines dropped from the form are deleted from the request.
                // Capture the amounts first: this is a HARD delete, and a
                // removed line still has to be named in the history row.
                $beforeItems = $expenseRequest->items()->get()
                    ->mapWithKeys(fn ($i) => [$i->id => $i->getAttributes()])
                    ->all();

                // (Toybits 2026-12-03, card "NO LINE ITEMS") Every request must
                // keep at least one line. This delete has no floor: if $keptIds
                // is empty -- a stale page, a line id that no longer belongs to
                // this request, a lost hidden input -- whereNotIn('id', []) is
                // TRUE for every row and the request is silently emptied. The
                // caller still gets a success message, and the list then shows
                // "No line items" on a request that was fully valid.
                // Reproduced on a live request and rolled back: one line in,
                // zero lines out. 318 agency-7 requests sit in that state today.
                if (empty($keptIds) && ! empty($beforeItems)) {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'lines' => 'This request would end up with no line items. Keep at least one line and save again.',
                    ]);
                }

                // (Toybits 2026-12-11) A save that drops lines the user never
                // asked to remove is a lost-save signal, not an edit. Refuse it
                // and say so instead of deleting rows and answering "success".
                $dropped = array_values(array_diff(array_keys($beforeItems), $removedIds, $keptIds));
                if (! empty($dropped)) {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'lines' => count($dropped).' existing line(s) were missing from the save and were not marked for removal. Please reload the page and try again.',
                    ]);
                }

                $expenseRequest->items()->whereNotIn('id', $keptIds)->delete();

                $this->writeEditHistory($expenseRequest, $originalHeader, $originalItems);
            });
        } catch (\Illuminate\Validation\ValidationException $e) {
            return back()->withErrors($e->errors())->withInput();
        }

        // Additional files while Pending are APPENDED (never replace);
        // saveAttachments enforces the 5-file cap with a clear message.
        $this->saveAttachments($request, $expenseRequest);

        return redirect()->route('expense_request.show', $expenseRequest)
            ->with('success', "Expense request {$expenseRequest->reference_no} updated.");
    }

    /**
     * Card 6b056e02: one grouped Status / Transaction History row per edit,
     * naming every changed field with its old and new value (ids as names).
     * No row when the save changed nothing.
     */
    private function writeEditHistory(
        ExpenseRequest $expenseRequest,
        array $originalHeader,
        array $originalItems
    ): void {
        $log = app(TransactionEditLog::class);

        $itemsAfter = $expenseRequest->items()->orderBy('id')->get()
            ->values()
            ->mapWithKeys(fn ($item, $index) => [
                $item->id => $item->getAttributes() + ['__position' => $index + 1],
            ])
            ->all();

        $changes = $log->expenseRequestChanges(
            (int) $expenseRequest->agency_id,
            $originalHeader,
            $expenseRequest->getAttributes(),
            $originalItems,
            $itemsAfter,
        );

        if ($changes === null) {
            return;
        }

        $actor = auth()->user();

        $log->write(ExpenseRequestStatusHistory::class, [
            'expense_request_id' => $expenseRequest->id,
            'agency_id'          => $expenseRequest->agency_id,
            'user_id'            => auth()->id(),
            // No fake transition: an edit is not a status change.
            'from_status'        => $expenseRequest->status,
            'to_status'          => $expenseRequest->status,
            'note'               => $log->editedNote(
                $actor->name ?? $actor->username ?? 'user',
                $changes,
            ),
        ]);
    }

    /**
     * Store an expense request ("Save Request") with multiple line items.
     */
    public function store(Request $request): RedirectResponse
    {
        $agencyId = auth()->user()->agency_id;

        $validated = $request->validate([
            'date'      => ['nullable', 'date'],
            'branch_id' => ['nullable', 'integer', 'exists:branches,id'],
            'notes'     => ['nullable', 'string'],
            'lines'     => ['required', 'array', 'min:1'],
            'lines.*.charge'          => ['required', 'in:office,agent'],
            'lines.*.branch_id'       => ['nullable', 'integer', Rule::exists('branches', 'id')->where('agency_id', $agencyId)],
            'lines.*.main_account_id' => ['nullable', 'integer', 'exists:accounts,id'],
            'lines.*.sub_account_id'  => ['required', 'integer', 'exists:accounts,id'],
            'lines.*.agent_id'        => ['nullable', 'integer', 'exists:agents,id'],
            'lines.*.applicant_id' => ['nullable', 'integer', 'exists:applicants,id'],
            'lines.*.country_id'   => ['nullable', 'integer', 'exists:countries,id'],
            'lines.*.currency'     => ['required', 'in:PHP,USD'],
            'lines.*.amount'       => ['required', 'numeric', 'min:0.01'],
            'lines.*.payment'      => ['nullable', 'numeric', 'min:0'],
            'lines.*.particular'   => ['nullable', 'string'],
            'lines.*.file'         => ['nullable', 'file', 'max:5120'],
        ] + \App\Support\RequestAttachments::rules());

        $branchId = $validated['branch_id'] ?? null;

        // (Branch feature) Branch accounts (any user with a branch_id, admins
        // included — rule changed in c0125113) may only file expense requests for
        // their OWN branch: omitted defaults to their branch, a different branch
        // is rejected. Only super_admin and branch-less (main office) pick freely.
        $user = auth()->user();
        if ($this->branchLocked($user)) {
            if (blank($branchId)) {
                $branchId = $user->branch_id;
            } elseif ((int) $branchId !== (int) $user->branch_id) {
                return back()->withErrors([
                    'branch_id' => 'You can only file expense requests for your own branch.',
                ])->withInput();
            }
        }

        // (Toybits 2026-12-03) A Main Office user files one branch PER LINE and
        // reasonably leaves the request-level Branch on "- select -". That saved
        // a null header branch, so the table showed no branch even though the
        // lines named one (Ref 29116). Resolve the header from the lines first.
        // Measured live: 267 lines across 72 requests carried a branch while
        // their request had none.
        $lineBranches = collect($validated['lines'] ?? [])
            ->pluck('branch_id')
            ->filter(fn ($b) => ! blank($b))
            ->map(fn ($b) => (int) $b)
            ->unique();

        if (blank($branchId) && $lineBranches->count() === 1) {
            $branchId = $lineBranches->first();
        }

        // Fall back to the filing user's own branch rather than writing null.
        // A mixed-branch request keeps the header empty on purpose: there is no
        // single branch to print, and the table shows each line's own branch.
        if (blank($branchId) && $lineBranches->count() <= 1 && (int) $user->branch_id > 0) {
            $branchId = (int) $user->branch_id;
        }

        if ($branchId) {
            $branch = Branch::where('agency_id', $agencyId)->find($branchId);
            if (! $branch) {
                return back()->withErrors(['branch_id' => 'Invalid branch for this agency.'])->withInput();
            }
        }

        // (card 6b038452, 2026-11-23) Files are stored BEFORE the transaction
        // opens: nextReference() holds the per-agency allocation lock until
        // commit, so a multi-MB upload inside it would stall every other
        // operator in the agency. Validation above has already passed, so the
        // early return below only fires when the row is too big to store.
        $lineFilePaths = [];
        foreach ($validated['lines'] as $index => $line) {
            $lineFilePaths[$index] = $this->storeLineFile($request, $index);
            if (($line['file'] ?? null) && ! $lineFilePaths[$index]) {
                return back()->withErrors([
                    'lines' => "Could not store the attachment on line ".($index + 1).".",
                ])->withInput();
            }
        }

        try {
            $requestModel = DB::transaction(function () use ($request, $validated, $agencyId, $branchId, $lineFilePaths) {
                // First statement, deliberately: the row lock for the reference
                // allocation must precede every read this transaction depends on.
                $reference = $this->nextReference($agencyId);

                $parent = ExpenseRequest::create([
                    'agency_id'    => $agencyId,
                    'user_id'      => auth()->id(),
                    'reference_no' => $reference,
                    'date'         => $validated['date'] ?? now()->toDateString(),
                    'status'       => 'pending',
                    'branch_id'    => $branchId,
                    'notes'        => $validated['notes'] ?? null,
                ]);

                // First history entry: who encoded the request (Toybits 2026-08-18).
                ExpenseRequestStatusHistory::create([
                    'expense_request_id' => $parent->id,
                    'agency_id'          => $agencyId,
                    'user_id'            => auth()->id(),
                    'from_status'        => null,
                    'to_status'          => ExpenseRequest::STATUS_PENDING,
                    'note'               => 'Request created',
                ]);

                foreach ($validated['lines'] as $index => $line) {
                    // Account group mirrors the front-end picker rule (Toybits 2026-08-16):
                    //   Charge = agent                -> agent accounts
                    //   Charge = office, no applicant -> office accounts
                    //   Charge = office + applicant   -> applicant accounts
                    $group = $line['charge'] === 'agent'
                        ? 'agent'
                        : (! empty($line['applicant_id']) ? 'applicant' : 'office');

                    // Shared with update(): a top-level account is a complete
                    // choice and keeps its own id (card 6b05a95b).
                    $resolved = $this->resolveLineAccount($line, $group, $agencyId, $index);
                    $account = $resolved['account'];
                    $main = $resolved['main'];

                    // (Toybits 2026-12-11) An agent-charged line with no agent is
                    // invisible everywhere that matters: the ledger and the whole
                    // Agents Report read items through agent_id, so the amount is
                    // counted as a released expense but never reaches any agent.
                    // 2,590 released rows had drifted in that way (P23.9M). Either
                    // the agent is named, or the row's applicant supplies it.
                    $this->assertLineHasAgent($group, $line, $index);

                    // Branch-scoped agent: agent must belong to selected branch + this agency.
                    if (! empty($line['agent_id'])) {
                        $agentQuery = Agent::where('agency_id', $agencyId);
                        if ($branchId) {
                            $agentQuery->where('branch_id', $branchId);
                        }
                        if (! $agentQuery->whereKey($line['agent_id'])->exists()) {
                            throw \Illuminate\Validation\ValidationException::withMessages([
                                'lines.*.agent_id' => 'Agent must belong to the selected branch.',
                            ]);
                        }
                    }

                    // Applicant under the selected agent.
                    if (! empty($line['applicant_id'])) {
                        $applicant = Applicant::where('agency_id', $agencyId)->find($line['applicant_id']);
                        $agentId = $line['agent_id'] ?? null;
                        if (! $applicant || ($agentId && $applicant->agent_id !== (int) $agentId)) {
                            throw \Illuminate\Validation\ValidationException::withMessages([
                                'lines.*.applicant_id' => 'Applicant must belong to the selected agent.',
                            ]);
                        }
                    }

                    ExpenseRequestItem::create([
                        'expense_request_id' => $parent->id,
                        // Per-line branch (main office users); defaults to the request's branch.
                        'branch_id'          => $line['branch_id'] ?? $branchId,
                        'charge'             => $line['charge'],
                        'agent_id'           => $line['agent_id'] ?? null,
                        'applicant_id'       => $line['applicant_id'] ?? null,
                        'country_id'         => $line['country_id'] ?? null,
                        'currency'           => $line['currency'],
                        'amount'             => $line['amount'],
                        'payment'            => $line['payment'] ?? 0,
                        'status'             => ExpenseRequest::STATUS_PENDING,
                        'account_id'         => $account->id,
                        'particular'         => $line['particular'] ?? null,
                        'file_path'          => $lineFilePaths[$index] ?? null,
                    ]);
                }

                // (Toybits 2026-12-03, card "NO LINE ITEMS") Belt and braces:
                // the loop above creates one item per validated line, and
                // validation already requires min:1, so this should be
                // unreachable. It stays as a hard stop so a future change to
                // the line handling cannot commit a parent with no children.
                if ($parent->items()->count() === 0) {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'lines' => 'An expense request needs at least one line item.',
                    ]);
                }

                return $parent;
            });
        } catch (\Illuminate\Validation\ValidationException $e) {
            return back()->withErrors($e->errors())->withInput();
        }

        $this->saveAttachments($request, $requestModel);

        return redirect()->route('expense_request.index')
            ->with('success', "Expense request {$requestModel->reference_no} saved.");
    }

    /**
     * Store the optional multi-file attachments for a request
     * (Cyd 2026-11-09, "Upload and Edit" — 2-5 files, additive while Pending).
     */
    private function saveAttachments(Request $request, ExpenseRequest $expenseRequest): void
    {
        $files = $request->file('attachments', []);
        if (! is_array($files) || $files === []) {
            return;
        }

        $files = array_values(array_filter($files));
        $existing = $expenseRequest->attachments()->count();

        if ($message = \App\Support\RequestAttachments::overflowMessage($existing, count($files))) {
            throw \Illuminate\Validation\ValidationException::withMessages(['attachments' => $message]);
        }

        foreach (\App\Support\RequestAttachments::store($files, 'expense-request-attachments', auth()->id()) as $payload) {
            $expenseRequest->attachments()->create($payload);
        }
    }

    // -------------------------------------------------------------------
    // Bulk CSV upload (mirrors the Agent/Employer bulk flows): one CSV row
    // = one expense request with a single line item, created as Pending.
    // -------------------------------------------------------------------

    public function bulkUpload(): View
    {
        $agencyId = auth()->user()->agency_id;
        $user = auth()->user();

        // Same branch scope as create(): branch-locked users may only file
        // for their own branch.
        $branches = Branch::where('agency_id', $agencyId);
        if ($this->branchLocked($user)) {
            $branches->where('id', $user->branch_id);
        }
        $branches = $branches->orderBy('name')->get();

        // Reference account lists (grouped by charge) for the upload page.
        $mains = Account::mains()->with('children')
            ->where('agency_id', $agencyId)
            ->orderBy('name')
            ->get();

        return view('expense_request.bulk', compact('branches', 'mains'));
    }

    public function bulkTemplate()
    {
        // Column set + order mirror the agency's own Expense sheet
        // (Expense Template.csv on the Trello card "LANDAS: Expense &
        // Receivable Bulk Upload - Formats").
        //  - Ref #          : auto-generated per agency, ignored on import.
        //  - User           : encoder (matched by name/email; blank = uploading user).
        //  - Office         : same as the Branch column.
        //  - Request Status : pending | approved | for_releasing | released | cancelled
        //                     (blank = Pending).
        $headers = [
            'Ref #', 'User', 'Date', 'Charge', 'Account', 'Applicant', agent_header('Agent'),
            'Country', 'Currency', 'Amount', 'Payment', 'Particular/Description',
            'Office', 'Request Status',
        ];

        $today = now()->toDateString();
        $sampleRows = [
            [
                '', '', $today, 'Office', 'Rent', '', '',
                '', 'PHP', '1000.00', '0', 'Monthly office rent', '', 'Pending',
            ],
            [
                '', '', $today, 'Agent', 'Commission', '', 'Juan Dela Cruz',
                '', 'PHP', '2500.00', '', 'Agent commission payout', '', 'Pending',
            ],
        ];

        $callback = function () use ($headers, $sampleRows) {
            $file = fopen('php://output', 'w');

            // UTF-8 BOM for Excel compatibility
            fprintf($file, chr(0xEF).chr(0xBB).chr(0xBF));
            fputcsv($file, $headers);

            foreach ($sampleRows as $row) {
                fputcsv($file, $row);
            }

            // Blank filler rows, like the agency's sheet, so there is room to
            // type without inserting rows in Excel.
            $blankRow = array_fill(0, count($headers), '');
            for ($i = 0; $i < 25; $i++) {
                fputcsv($file, $blankRow);
            }

            fclose($file);
        };

        return Response::stream($callback, 200, [
            'Content-Type' => 'text/csv; charset=utf-8',
            'Content-Disposition' => 'attachment; filename=expense_requests_bulk_template.csv',
        ]);
    }

    public function bulkImport(Request $request): RedirectResponse
    {
        $agencyId = auth()->user()->agency_id;
        $user = auth()->user();

        if (! $agencyId) {
            return back()->withErrors(['csv_file' => 'No agency context. Please log in with an agency account to import expense requests.']);
        }

        $request->validate([
            'csv_file' => ['required', 'file', 'mimes:csv,txt', 'max:20480'],
        ], [
            'csv_file.max' => 'The CSV file must be 20 MB or smaller. Split the file into smaller files if it is larger.',
        ]);

        $file = $request->file('csv_file');
        $rows = $this->parseBulkCsv($file->getRealPath());
        if (is_string($rows)) {
            return back()->withErrors(['csv_file' => $rows]);
        }

        // ---- Reference lookups (exact normalized matches, agency-scoped) ----
        $norm = fn ($v) => mb_strtolower(preg_replace('/\s+/', ' ', trim((string) $v)));

        $branchMap = [];
        foreach (Branch::where('agency_id', $agencyId)->get() as $branch) {
            $branchMap[$norm($branch->name)] = $branch->id;
        }

        // Selectable accounts, mirroring create()'s flat picker: children of
        // mains (labeled Main -> Child) + bare mains that have no children.
        $accounts = Account::where('agency_id', $agencyId)->get();
        $accountByKey = [];      // norm(key) => account id (scoped: 'main child' + bare names)
        $accountKeySource = [];  // norm(key) => display label
        // (Cyd 2026-12-06) Second index that ignores spaces and punctuation.
        // Gulf's sheet writes "PROMETRIC AND DATAFLOW"; the account here is
        // "Prometric and Data flow". Same account, one missing space, and 54
        // rows were rejected for nothing. A compact key is only used when it
        // is unambiguous, so a fuzzy hit can never pick a different account.
        $accountByCompact = [];   // compact(key) => account id
        $accountCompactAmbiguous = [];
        $compactKey = fn ($v) => mb_strtolower(preg_replace('/[^a-z0-9]+/i', '', (string) $v));
        $labelFor = function (Account $a) use ($accounts) {
            if ($a->isMain()) {
                return $a->name;
            }
            $main = $accounts->firstWhere('id', $a->parent_id);
            return $main ? $main->name.' → '.$a->name : $a->name;
        };
        foreach ($accounts as $account) {
            if ($account->isMain()) {
                if ($account->children->isEmpty()) {
                    $key = $norm($account->name);
                    if ($key !== '' && ! array_key_exists($key, $accountByKey)) {
                        $accountByKey[$key] = $account->id;
                        $accountKeySource[$key] = $account->name;
                    }
                    $ck = $compactKey($account->name);
                    if ($ck !== '') {
                        if (isset($accountByCompact[$ck]) && $accountByCompact[$ck] !== $account->id) {
                            $accountCompactAmbiguous[$ck] = true;
                        } else {
                            $accountByCompact[$ck] = $account->id;
                        }
                    }
                }
                continue;
            }
            // Child: accept both "Main → Child" and the bare child name.
            foreach ([$labelFor($account), $account->name] as $label) {
                $key = $norm($label);
                if ($key === '' || array_key_exists($key, $accountByKey)) {
                    continue;
                }
                $accountByKey[$key] = $account->id;
                $accountKeySource[$key] = $label;
            }

            // Compact index for children too (bare name and "Main -> Child").
            foreach ([$labelFor($account), $account->name] as $label) {
                $ckLabel = $compactKey($label);
                if ($ckLabel === '') {
                    continue;
                }
                if (isset($accountByCompact[$ckLabel]) && $accountByCompact[$ckLabel] !== $account->id) {
                    $accountCompactAmbiguous[$ckLabel] = true;
                } else {
                    $accountByCompact[$ckLabel] = $account->id;
                }
            }
        }
        // Preload for charge_type gating (child accounts carry their own charge_type).
        $accountById = $accounts->keyBy('id');

        $agentRows = Agent::where('agency_id', $agencyId)->get(['id', 'branch_id', 'name']);
        $agentByName = [];
        foreach ($agentRows as $agent) {
            $agentByName[$norm($agent->name)][] = $agent;
        }
        $applicantRows = Applicant::where('agency_id', $agencyId)->get(['id', 'agent_id', 'first_name', 'middle_name', 'last_name', 'suffix']);
        $applicantByName = [];
        foreach ($applicantRows as $applicant) {
            $applicantByName[$norm($applicant->full_name)][] = $applicant;
        }
        $countryRows = Country::orderBy('name')->get(['id', 'name']);
        $countryByName = [];
        foreach ($countryRows as $country) {
            $countryByName[$norm($country->name)] = $country->id;
        }

        $errors = [];
        $warnings = [];
        $validatedRows = [];
        $lockedBranchId = $this->branchLocked($user) ? (int) $user->branch_id : null;
        $lastBranchRaw = '';
        $inheritedBranchRows = 0;

        foreach ($rows as $row) {
            $line = $row['line'];
            $d = $row['data'];
            $rowErrors = [];
            $rowWarnings = [];

            // ---- Date (blank = today) ----
            $date = now()->toDateString();
            $dateRaw = trim((string) ($d['date'] ?? ''));
            if ($dateRaw !== '') {
                $ts = strtotime($dateRaw);
                if ($ts === false) {
                    $rowErrors[] = "Date '{$dateRaw}' is not a valid date. Use YYYY-MM-DD (or leave blank for today).";
                } else {
                    $date = date('Y-m-d', $ts);
                }
            }

            // ---- Charge (required: Office | Agent) ----
            $charge = trim((string) ($d['charge'] ?? ''));
            $chargeKey = mb_strtolower(preg_replace('/\s+/', '', $charge));
            if ($chargeKey === '' || ! in_array($chargeKey, ['office', 'agent'], true)) {
                $rowErrors[] = "Charge '{$charge}' not found. Use 'Office' or 'Agent'.";
                $charge = 'office';
            } else {
                $charge = $chargeKey;
            }

            // ---- Request Status (optional; blank = Pending) ----
            $status = $this->resolveBulkStatus($d['status'] ?? '', $rowErrors, $rowWarnings);

            // ---- User / encoder (optional; blank or unknown = importing user) ----
            $encoderId = $this->resolveBulkUser($d['user'] ?? '', (int) $agencyId, $rowWarnings);

            // ---- Branch (by name; optional) ----
            // Excel merged cells export the branch only on the first row of the
            // group, leaving the rest blank. Carry the last non-blank Office
            // value down so those rows keep their branch instead of silently
            // importing with none. (Cyd 2026-11-02)
            $branchId = null;
            $branchRaw = trim((string) ($d['branch'] ?? ''));
            if ($branchRaw === '' && $lastBranchRaw !== '') {
                $branchRaw = $lastBranchRaw;
                $inheritedBranchRows++;
            } elseif ($branchRaw !== '') {
                $lastBranchRaw = $branchRaw;
            }
            if ($branchRaw !== '') {
                $key = $norm($branchRaw);
                if (isset($branchMap[$key])) {
                    $branchId = $branchMap[$key];
                } else {
                    $available = collect(array_keys($branchMap))->take(6)->map(fn ($k) => ucwords($k))->implode(', ');
                    $rowErrors[] = "Branch '{$branchRaw}' not found.".($available !== '' ? " Available: {$available}" : '');
                }
            }
            if ($lockedBranchId) {
                if (! $branchId) {
                    $branchId = $lockedBranchId;
                } elseif ((int) $branchId !== $lockedBranchId) {
                    $rowErrors[] = 'You can only file expense requests for your own branch.';
                }
            }

            // ---- Agent (by name; optional) ----
            $agentId = null;
            $agentRaw = trim((string) ($d['agent'] ?? ''));
            if ($agentRaw !== '') {
                $matches = $agentByName[$norm($agentRaw)] ?? [];
                if (count($matches) === 0) {
                    $rowErrors[] = "Agent '{$agentRaw}' not found.";
                } elseif (count($matches) > 1) {
                    $rowErrors[] = "Multiple agents match '{$agentRaw}'. Use the exact full name.";
                } else {
                    $agent = $matches[0];
                    if ($branchId && $agent->branch_id && (int) $agent->branch_id !== (int) $branchId) {
                        $rowErrors[] = "Agent '{$agentRaw}' does not belong to the selected branch.";
                    } else {
                        $agentId = $agent->id;
                    }
                }
            }

            // ---- Applicant (by name; optional) ----
            $applicantId = null;
            $applicantRaw = trim((string) ($d['applicant'] ?? ''));
            if ($applicantRaw !== '') {
                $matches = $applicantByName[$norm($applicantRaw)] ?? [];
                if (count($matches) === 0) {
                    $rowErrors[] = "Applicant '{$applicantRaw}' not found.";
                } elseif (count($matches) > 1) {
                    $rowErrors[] = "Multiple applicants match '{$applicantRaw}'. Use the exact full name.";
                } else {
                    $applicant = $matches[0];
                    if ($agentId && (int) $applicant->agent_id !== $agentId) {
                        $rowErrors[] = "Applicant '{$applicantRaw}' must belong to the selected agent.";
                    } else {
                        $applicantId = $applicant->id;
                    }
                }
            }

            // ---- Country (by name; optional) ----
            $countryId = null;
            $countryRaw = trim((string) ($d['country'] ?? ''));
            if ($countryRaw !== '') {
                $key = $norm($countryRaw);
                if (isset($countryByName[$key])) {
                    $countryId = $countryByName[$key];
                } else {
                    $rowErrors[] = "Country '{$countryRaw}' not found. Leave blank if not applicable.";
                }
            }

            // ---- Account (required; resolves the group's sub-account) ----
            // Group mirrors store(): charge=agent -> agent accounts;
            // charge=office + applicant -> applicant accounts; else office.
            $group = $charge === 'agent' ? 'agent' : ($applicantId ? 'applicant' : 'office');
            $accountId = null;
            $accountRaw = trim((string) ($d['account'] ?? ''));
            if ($accountRaw === '') {
                $rowErrors[] = 'Account is required.';
            } else {
                $key = $norm($accountRaw);
                if (isset($accountByKey[$key])) {
                    $account = $accountById[$accountByKey[$key]];
                    $chargeType = $account->charge_type ?? 'office';
                    if ($chargeType !== $group) {
                        $rowErrors[] = "Account type must match the charge (office/agent). Account '{$accountRaw}' is a {$chargeType} account.";
                    } else {
                        $accountId = $account->id;
                    }
                } else {
                    // Exact spelling missed. Try ignoring spaces/punctuation before
                    // rejecting: 'PROMETRIC AND DATAFLOW' is the same account as
                    // 'Prometric and Data flow'. Never guesses when two accounts collide.
                    $ck = $compactKey($accountRaw);
                    $fuzzyId = ($ck !== '' && ! isset($accountCompactAmbiguous[$ck]))
                        ? ($accountByCompact[$ck] ?? null)
                        : null;

                    if ($fuzzyId !== null) {
                        $account = $accountById[$fuzzyId];
                        $chargeType = $account->charge_type ?? 'office';
                    
                        if ($chargeType !== $group) {
                            $rowErrors[] = "Account '{$accountRaw}' matched '{$account->name}', but that is a {$chargeType} account and this row needs a {$group} account. Change Charge, or pick a {$group} account.";
                        } else {
                            $accountId = $account->id;
                            $rowWarnings[] = "Account '{$accountRaw}' was matched to '{$account->name}' (slightly different spelling).";
                        }
                    } else {
                        $available = collect(array_keys($accountKeySource))->take(6)->map(fn ($k) => $accountKeySource[$k])->implode(', ');
                        $rowErrors[] = "Account '{$accountRaw}' not found.".($available !== '' ? " Available: {$available}..." : '');
                    }
                }
            }

            // ---- Currency (required: PHP | USD) ----
            $currency = strtoupper(trim((string) ($d['currency'] ?? '')));
            if (! in_array($currency, ['PHP', 'USD'], true)) {
                $rowErrors[] = "Currency '{$currency}' not found. Use 'PHP' or 'USD'.";
            }

            // ---- Amount (required; zero is allowed) ----
            // Cyd 2026-11-06: the "Amount must be greater than 0" rule rejected
            // whole files because some rows legitimately carry a 0 amount, and
            // thousands separators ("1,000.00") / a peso sign made an otherwise
            // good number fail to parse.
            $amountRaw = trim((string) ($d['amount'] ?? ''));
            $amountRaw = str_replace([',', '₱', ' '], '', $amountRaw);
            if ($amountRaw === '') {
                $rowErrors[] = 'Amount is required.';
            } elseif (! is_numeric($amountRaw)) {
                $rowErrors[] = "Amount '{$amountRaw}' must be a number.";
            } else {
                $amountRaw = number_format((float) $amountRaw, 2, '.', '');
            }

            // ---- Payment (optional, >= 0) ----
            $payment = null;
            $paymentRaw = trim((string) ($d['payment'] ?? ''));
            if ($paymentRaw !== '') {
                if (! is_numeric($paymentRaw)) {
                    $rowErrors[] = "Payment '{$paymentRaw}' must be a number.";
                } elseif ((float) $paymentRaw < 0) {
                    $rowErrors[] = 'Payment cannot be negative.';
                } else {
                    $payment = $paymentRaw;
                }
            }

            // ---- Particular / Notes (free text, but never unbounded) ----
            // Cyd 2026-11-01: a 300+ char particular used to hit MySQL's
            // "Data too long for column" and surface as a 500 during import.
            $particular = trim((string) ($d['particular'] ?? ''));
            $notes = trim((string) ($d['notes'] ?? ''));
            if (mb_strlen($particular) > 5000) {
                $rowErrors[] = 'Particular is too long (' . mb_strlen($particular) . ' characters) — keep it under 5,000.';
            }
            if (mb_strlen($notes) > 5000) {
                $rowErrors[] = 'Notes are too long (' . mb_strlen($notes) . ' characters) — keep them under 5,000.';
            }

            if (! empty($rowErrors)) {
                $errors[] = ['line' => $line, 'errors' => $rowErrors];
                continue;
            }

            if (! empty($rowWarnings)) {
                $warnings[] = ['line' => $line, 'messages' => $rowWarnings];
            }

            $validatedRows[] = [
                'date'         => $date,
                'status'       => $status,
                'user_id'      => $encoderId,
                'charge'       => $charge,
                'branch_id'    => $branchId,
                'agent_id'     => $agentId,
                'applicant_id' => $applicantId,
                'country_id'   => $countryId,
                'account_id'   => $accountId,
                'currency'     => $currency,
                'amount'       => $amountRaw,
                'payment'      => $payment,
                'particular'   => $particular !== '' ? $particular : null,
                'notes'        => $notes !== '' ? $notes : null,
            ];
        }

        if (count($validatedRows) > 2000) {
            return back()->withErrors(['csv_file' => 'Too many rows: the file has more than 2,000 expense request rows. Split it into smaller files.']);
        }

        // (Cyd 2026-12-06) A file used to be all-or-nothing: ONE bad row
        // rejected the other 275. Rhea's 276-row sheet sat unimported for
        // months because 10 rows said "Decline". Now the good rows import and
        // the bad ones are reported back by line number.
        if (empty($validatedRows)) {
            return back()->with('bulk_errors', $errors)->withInput();
        }

        // ---- Duplicate protection (Cyd 2026-10-23) ----
        // Re-uploading the same sheet used to create a second full copy of every
        // row (Jerry's 62-row JERRY.xlsx became 124 rows after a repeat upload).
        // Every row is fingerprinted and count-matched against what already
        // exists for the agency, so a repeat upload is a no-op instead of a
        // double entry. Count-matching (instead of a flat "already exists" test)
        // keeps genuinely repeated rows inside one file importable.
        $fingerprint = function (array $data, ?string $date = null): string {
            $norm = fn ($v) => mb_strtolower(preg_replace('/\s+/', ' ', trim((string) $v)));

            return implode('|', [
                $date ?? $data['date'],
                $data['charge'],
                $data['branch_id'] ?? 'null',
                $data['agent_id'] ?? 'null',
                $data['applicant_id'] ?? 'null',
                $data['country_id'] ?? 'null',
                $data['account_id'],
                strtoupper((string) $data['currency']),
                number_format((float) $data['amount'], 2, '.', ''),
                number_format((float) ($data['payment'] ?? 0), 2, '.', ''),
                $norm($data['particular'] ?? ''),
                $norm($data['notes'] ?? ''),
            ]);
        };

        $fileDates = array_values(array_unique(array_column($validatedRows, 'date')));
        $fileAccounts = array_values(array_unique(array_column($validatedRows, 'account_id')));

        // (card 6b038452, 2026-11-23) The whole duplicate decision AND the
        // reference allocation now happen inside ONE transaction that takes the
        // per-agency allocation lock first. Before this, the count-match read
        // happened before the transaction and nextReference() sat OUTSIDE it
        // entirely, so lockForUpdate there would have been a no-op and two
        // imports racing in the same agency still collided.
        //
        // The sweep is the expensive part (one query per fingerprint + a per-row
        // if), so it sits inside the transaction to stay under lock — the lock is
        // now held for that time. It is a bounded read (one agency, this file's
        // dates and accounts) and the rows are already capped at 2,000, so this
        // is minutes-at-worst-vs-nothing, not a new cost class. The alternative,
        // sweeping before the lock, re-opens exactly the race this card is about.
        $skipped = 0;
        $count = 0;
        try {
            DB::transaction(function () use (
                $validatedRows, $agencyId, $fingerprint, $fileDates, $fileAccounts, &$rowsToInsert, &$skipped, &$count
            ) {
                // First statement, deliberately — the allocation lock must precede
                // every read below.
                $this->lockAgencyReference($agencyId);

                // Only rows that could collide with this file (same agency, same dates,
                // same accounts) — cancelled requests never block a re-import.
                $existingCounts = [];
                $existingItems = ExpenseRequestItem::query()
                    ->whereHas('expenseRequest', fn ($q) => $q
                        ->where('agency_id', $agencyId)
                        // DATE() so this matches on MySQL datetimes and SQLite alike.
                        ->whereIn(DB::raw('DATE(date)'), $fileDates)
                        ->where('status', '!=', ExpenseRequest::STATUS_CANCELLED))
                    ->whereIn('account_id', $fileAccounts)
                    ->get(['expense_request_id', 'charge', 'agent_id', 'applicant_id', 'country_id', 'account_id', 'currency', 'amount', 'payment', 'particular']);

                if ($existingItems->isNotEmpty()) {
                    $existingRequests = ExpenseRequest::whereIn('id', $existingItems->pluck('expense_request_id'))
                        ->get(['id', 'date', 'branch_id']);

                    $itemDates = $existingRequests
                        ->pluck('date', 'id')
                        ->map(fn ($d) => $d instanceof \DateTimeInterface ? $d->format('Y-m-d') : mb_substr((string) $d, 0, 10));

                    // The branch is part of the fingerprint, so it must be read back from
                    // the request. Bulk import writes the branch on the REQUEST only
                    // (expense_request_items.branch_id stays NULL), so passing null here
                    // made every existing row unmatchable: re-uploading the same sheet
                    // duplicated it instead of being skipped. (Cyd 2026-11-09)
                    $itemBranches = $existingRequests->pluck('branch_id', 'id');

                    foreach ($existingItems as $item) {
                        $key = $fingerprint([
                            'charge'       => $item->charge,
                            'branch_id'    => $itemBranches[$item->expense_request_id] ?? null,
                            'agent_id'     => $item->agent_id,
                            'applicant_id' => $item->applicant_id,
                            'country_id'   => $item->country_id,
                            'account_id'   => $item->account_id,
                            'currency'     => $item->currency,
                            'amount'       => $item->amount,
                            'payment'      => $item->payment,
                            'particular'   => $item->particular,
                            'notes'        => null,
                        ], (string) ($itemDates[$item->expense_request_id] ?? ''));

                        $existingCounts[$key] = ($existingCounts[$key] ?? 0) + 1;
                    }
                }

                $incomingByKey = [];
                foreach ($validatedRows as $data) {
                    $incomingByKey[$fingerprint($data)][] = $data;
                }

                $rowsToInsert = [];
                $skipped = 0;
                foreach ($incomingByKey as $key => $rowsForKey) {
                    $alreadyOnFile = $existingCounts[$key] ?? 0;
                    $matched = 0;
                    foreach ($rowsForKey as $data) {
                        if ($matched < $alreadyOnFile) {
                            $matched++;
                            $skipped++;
                            continue;
                        }
                        $rowsToInsert[] = $data;
                    }
                }

                // Nothing to insert is decided AFTER the transaction (below), because
                // only the in-transaction sweep (against the locked agency) knows it.
                if (empty($rowsToInsert)) {
                    return;
                }

                    // ---- All valid, non-duplicate rows: insert in this same transaction ----
                    // Reference numbers are allocated once, up front, and then incremented
                    // in memory. nextReference() hydrates every expense request of the
                    // agency, so calling it per row (2,000 rows x 7,355 requests) blew the
                    // 120s PHP limit and killed the import. (Cyd 2026-11-06)
                    $count = count($rowsToInsert);
                    $nextReference = (int) $this->nextReference($agencyId);

                    foreach ($rowsToInsert as $data) {
                        $parent = ExpenseRequest::create([
                            'agency_id'    => $agencyId,
                            'user_id'      => $data['user_id'] ?? auth()->id(),
                            'reference_no' => (string) $nextReference++,
                            'date'         => $data['date'],
                            'status'       => $data['status'],
                            'branch_id'    => $data['branch_id'],
                            'notes'        => $data['notes'],
                        ]);

                        ExpenseRequestStatusHistory::create([
                            'expense_request_id' => $parent->id,
                            'agency_id'          => $agencyId,
                            'user_id'            => auth()->id(),
                            'from_status'        => null,
                            'to_status'          => $data['status'],
                            'note'               => $data['status'] === ExpenseRequest::STATUS_PENDING
                                ? 'Request created'
                                : 'Imported from CSV with status '.ExpenseRequest::STATUS_LABELS[$data['status']],
                        ]);

                        ExpenseRequestItem::create([
                            'expense_request_id' => $parent->id,
                            'charge'             => $data['charge'],
                            'agent_id'           => $data['agent_id'],
                            'applicant_id'       => $data['applicant_id'],
                            'country_id'         => $data['country_id'],
                            'currency'           => $data['currency'],
                            'amount'             => $data['amount'],
                            'payment'            => $data['payment'] ?? 0,
                            'status'             => $data['status'],
                            'account_id'         => $data['account_id'],
                            'particular'         => $data['particular'],
                            'file_path'          => null,
                        ]);
                    }
            });
        } catch (\Illuminate\Database\QueryException $e) {
            // Never leave the user on a bare 500: report the database reason.
            report($e);

            return back()->withErrors([
                'csv_file' => 'Nothing was imported — the database rejected a row. '
                    . 'Check for text that is too long or a missing account, then try again.',
            ])->withInput();
        }

        if ($count === 0) {
            $total = count($validatedRows);

            return redirect()->route('expense_request.index')
                ->with('error', "Nothing imported: all {$total} row(s) in this file already exist and were skipped as duplicates.");
        }

        $message = "Bulk upload complete: {$count} expense request(s) imported from CSV.";
        if ($skipped > 0) {
            $message .= " {$skipped} duplicate row(s) skipped (already on file).";
        }
        if ($inheritedBranchRows > 0) {
            $message .= " {$inheritedBranchRows} row(s) had a blank Office cell and inherited the branch from the row above.";
        }
        if (! empty($errors)) {
            $message .= ' '.count($errors).' row(s) could NOT be imported - see the list below.';
        }

        $redirect = redirect()->route('expense_request.bulk')
            ->with('success', $message);

        // Rejected rows: shown with their line number and a fixable reason.
        if (! empty($errors)) {
            $redirect->with('bulk_errors', $errors);
        }

        // Accepted rows whose value was translated (e.g. "Decline" -> Cancelled):
        // reported so the mapping is never silent.
        if (! empty($warnings)) {
            $redirect->with('bulk_warnings', $warnings);
        }

        return $redirect;
    }

    /**
     * Read + normalize a CSV upload, returning either an array of rows
     * [['line' => int, 'data' => [field => value]], ...] or an error string.
     */
    private function parseBulkCsv(string $path)
    {
        $raw = @file_get_contents($path);
        if ($raw === false) {
            return 'Could not read the uploaded file.';
        }

        // ---- Encoding normalization (Excel writes all of these) ----
        if (str_starts_with($raw, "\xFF\xFE")) {
            $raw = mb_convert_encoding(substr($raw, 2), 'UTF-8', 'UTF-16LE');
        } elseif (str_starts_with($raw, "\xFE\xFF")) {
            $raw = mb_convert_encoding(substr($raw, 2), 'UTF-8', 'UTF-16BE');
        } elseif (str_starts_with($raw, "\xEF\xBB\xBF")) {
            $raw = substr($raw, 3); // UTF-8 BOM
        }
        if ($raw !== '' && ! mb_check_encoding($raw, 'UTF-8')) {
            $raw = mb_convert_encoding($raw, 'UTF-8', 'Windows-1252');
        }
        if (trim($raw) === '') {
            return 'The file is empty.';
        }

        // Normalize line endings — Excel for Mac / some exports use a lone CR,
        // which fgetcsv would otherwise read as a single giant row (so the
        // header row is never seen). (Fixed 2026-10-07)
        $raw = str_replace(["\r\n", "\r"], "\n", $raw);

        // ---- Try each plausible delimiter; the first one that yields a valid
        // header row wins. ----
        $lastError = null;
        $headerFoundError = null;
        foreach ([',', ';', "\t"] as $delimiter) {
            $result = $this->parseBulkCsvWithDelimiter($raw, $delimiter);
            if (is_array($result)) {
                return $result;
            }

            // A delimiter that *did* recognize the header row but then failed
            // for a concrete reason (no data rows / too many rows) is far more
            // useful than the generic "no header row" from a wrong delimiter —
            // don't let the wrong delimiter's message win. (Fixed 2026-10-07)
            if (! str_starts_with($result, 'No header row found')) {
                $headerFoundError ??= $result;
            }

            $lastError = $result;
        }

        return $headerFoundError ?? $lastError;
    }

    private function parseBulkCsvWithDelimiter(string $raw, string $delimiter)
    {
        $handle = fopen('php://temp', 'r+');
        fwrite($handle, $raw);
        rewind($handle);

        $aliases = $this->bulkHeaderAliases();

        // Stream the file row by row instead of materialising every row first.
        // A 20 MB export used to build a multi-hundred-MB array here and kill
        // PHP with "Allowed memory size exhausted" (HTTP 500). (Fixed 2026-11-03)
        $headerIndex = null;
        $fieldByIndex = [];
        $rows = [];
        $rowIndex = 0;
        $dataLines = 0;
        $sawAnyRow = false;
        $firstNonBlank = null;

        while (($cells = fgetcsv($handle, 0, $delimiter)) !== false) {
            $sawAnyRow = true;
            $isBlank = empty(array_filter(array_map('trim', $cells), fn ($c) => $c !== ''));

            // ---- Find the header row: skip blank lines and stray title lines ----
            if ($headerIndex === null) {
                if ($rowIndex >= 30) {
                    break; // header must appear in the first 30 rows
                }
                if (! $isBlank) {
                    if ($firstNonBlank === null && $rowIndex < 5) {
                        $firstNonBlank = implode(' | ', array_map(fn ($c) => trim((string) $c), $cells));
                    }
                    $candidate = [];
                    foreach ($cells as $idx => $header) {
                        $field = $aliases[$this->normKey($header)] ?? null;
                        if ($field && ! in_array($field, $candidate, true)) {
                            $candidate[$idx] = $field;
                        }
                    }
                    $fields = array_values($candidate);
                    // A row only counts as the header when it names the required columns.
                    if (in_array('charge', $fields, true) && in_array('account', $fields, true)) {
                        $headerIndex = $rowIndex;
                        $fieldByIndex = $candidate;
                    }
                }
                $rowIndex++;
                continue;
            }

            // ---- Data rows = everything after the header row ----
            $rowIndex++;
            $data = [];
            foreach ($fieldByIndex as $idx => $field) {
                $data[$field] = trim((string) ($cells[$idx] ?? ''));
            }
            if (implode('', array_values($data)) === '') {
                continue; // skip blank lines
            }
            $dataLines++;
            if ($dataLines > 2000) {
                fclose($handle);

                return 'Too many rows: the file exceeds 2,000 expense request rows. Split it into smaller files.';
            }
            $rows[] = ['line' => $rowIndex, 'data' => $data];
        }
        fclose($handle);

        if (! $sawAnyRow) {
            return 'The file has no readable rows.';
        }

        if ($headerIndex === null) {
            $preview = mb_substr($firstNonBlank ?? '(empty file)', 0, 160);

            return 'No header row found. The file must have a header row containing "Charge" and "Account" columns (use the downloaded template and keep its first row unchanged). What the parser saw first: "'.$preview.'". If you added a title or blank line above the header, remove it, or just re-download the template and fill it in.';
        }

        if (empty($rows)) {
            return 'The file has no data rows below the header.';
        }

        return $rows;
    }

    /**
     * Map the template's Request Status column onto an expense request status.
     * Blank means Pending, the default for a freshly imported row.
     */
    private function resolveBulkStatus($raw, array &$rowErrors, array &$rowWarnings = []): string
    {
        $raw = trim((string) $raw);
        if ($raw === '') {
            return ExpenseRequest::STATUS_PENDING;
        }

        $key = mb_strtolower(preg_replace('/[^a-z0-9]+/i', '', $raw));
        $map = [
            'pending'      => ExpenseRequest::STATUS_PENDING,
            'open'         => ExpenseRequest::STATUS_PENDING,
            'approved'     => ExpenseRequest::STATUS_APPROVED,
            'forreleasing' => ExpenseRequest::STATUS_FOR_RELEASING,
            'releasing'    => ExpenseRequest::STATUS_FOR_RELEASING,
            'released'     => ExpenseRequest::STATUS_RELEASED,
            'paid'         => ExpenseRequest::STATUS_RELEASED,
            'cancelled'    => ExpenseRequest::STATUS_CANCELLED,
            'canceled'     => ExpenseRequest::STATUS_CANCELLED,
        ];

        if (isset($map[$key])) {
            return $map[$key];
        }

        // Legacy sheet wordings that mean one of the five real statuses.
        // Gulf's expense sheet (Rhea's export, 2026-12-06) writes "Decline"
        // for a request the office refused to pay. That is a Cancelled
        // request here - the money was never released. Without this the word
        // failed validation, and because one bad row used to abort the whole
        // file, ten "Decline" rows blocked all 276 of her rows.
        $legacy = [
            'decline'  => ExpenseRequest::STATUS_CANCELLED,
            'declined' => ExpenseRequest::STATUS_CANCELLED,
            'reject'   => ExpenseRequest::STATUS_CANCELLED,
            'rejected' => ExpenseRequest::STATUS_CANCELLED,
            'void'     => ExpenseRequest::STATUS_CANCELLED,
            'voided'   => ExpenseRequest::STATUS_CANCELLED,
        ];

        if (isset($legacy[$key])) {
            // Not an error: imported as Cancelled, and the mapping is shown to
            // the user as a warning so nothing changes silently.
            $rowWarnings[] = "Request Status '{$raw}' was imported as Cancelled (closest status - the request was not paid).";

            return $legacy[$key];
        }

        // Unknown word: offer the nearest real status instead of a bare
        // rejection, so the user knows exactly what to type.
        $closest = '';
        $best = PHP_INT_MAX;
        foreach (['Pending', 'Approved', 'For Releasing', 'Released', 'Cancelled'] as $candidate) {
            $distance = levenshtein($key, mb_strtolower(preg_replace('/[^a-z0-9]+/i', '', $candidate)));
            if ($distance < $best) {
                $best = $distance;
                $closest = $candidate;
            }
        }

        $rowErrors[] = "Request Status '{$raw}' is not recognised. Use Pending, Approved, For Releasing, Released or Cancelled (or leave blank for Pending)."
            .($best <= 4 ? " Did you mean '{$closest}'?" : '');

        return ExpenseRequest::STATUS_PENDING;
    }

    /**
     * Resolve the template's User column to an encoder id (name or email).
     * Blank / unmatched values fall back to the importing user so a migrated
     * sheet with legacy usernames still imports.
     */
    private function resolveBulkUser($raw, int $agencyId, array &$rowWarnings = []): ?int
    {
        $raw = trim((string) $raw);
        if ($raw === '') {
            return auth()->id();
        }

        $norm = fn ($v) => mb_strtolower(preg_replace('/\s+/', ' ', trim((string) $v)));

        // Cache the agency's user list for the whole import. This used to run a
        // full users query for EVERY csv row — 2,000 rows meant 2,000 identical
        // queries on top of the per-row reference lookup. (Cyd 2026-11-06)
        if ($this->bulkUserCacheAgency !== $agencyId || $this->bulkUserCache === null) {
            $this->bulkUserCache = User::where('agency_id', $agencyId)->get(['id', 'name', 'surname', 'email']);
            $this->bulkUserCacheAgency = $agencyId;
        }

        $needle = $norm($raw);
        foreach ($this->bulkUserCache as $user) {
            if ($norm($user->email) === $needle
                || $norm($user->name) === $needle
                || $norm(trim($user->name.' '.$user->surname)) === $needle
                || (string) $user->surname === $needle) {
                return $user->id;
            }
        }

        // (Cyd 2026-12-06) This used to fall back silently, so a typo in the
        // User column filed the row under whoever pressed Upload — the row
        // looked imported but sat on the wrong person's account. The fallback
        // stays (legacy sheets must still import) but it is now reported by
        // line number, so the wrong owner can be spotted and corrected.
        $who = auth()->user()?->name ?? 'the uploading account';
        $rowWarnings[] = "Encoder '{$raw}' does not match any user, so this row was filed under {$who} (the uploader). "
            .'If that is wrong, check the User column spelling and re-file it.';

        return auth()->id();
    }

    /**
     * Map normalized header labels to canonical expense request fields.
     *
     * @return array<string, string>
     */
    private function bulkHeaderAliases(): array
    {
        return [
            'date' => 'date',
            'transactiondate' => 'date',
            // Display columns from the agency's sheet: Ref # is generated by the
            // app; User / Request Status / Office are honoured when filled.
            'ref' => 'ref',
            'refno' => 'ref',
            'referenceno' => 'ref',
            'user' => 'user',
            'encoder' => 'user',
            'encodedby' => 'user',
            'status' => 'status',
            'requeststatus' => 'status',
            'office' => 'branch',
            'officename' => 'branch',
            'charge' => 'charge',
            'chargetype' => 'charge',
            'account' => 'account',
            'accountname' => 'account',
            'subaccount' => 'account',
            'applicant' => 'applicant',
            'applicantname' => 'applicant',
            'agent' => 'agent',
            'agentname' => 'agent',
            'country' => 'country',
            'countryname' => 'country',
            'currency' => 'currency',
            'cur' => 'currency',
            'amount' => 'amount',
            'payment' => 'payment',
            'paid' => 'payment',
            'particular' => 'particular',
            'particulars' => 'particular',
            'particulardescription' => 'particular',
            'particularsdescription' => 'particular',
            'description' => 'particular',
            'branch' => 'branch',
            'branchname' => 'branch',
            'notes' => 'notes',
            'note' => 'notes',
            'remarks' => 'notes',
        ];
    }

    private function normKey($value): string
    {
        return mb_strtolower(preg_replace('/[^a-z0-9]+/i', '', (string) $value));
    }

    /**
     * Next reference number, unique per agency (sequential, starts at the configured value).
     *
     * (card 6b038452, 2026-11-23) MAX+1 with no lock handed two concurrent
     * operators the same number — 303 duplicate refs in agency 7 in three
     * weeks, every one a live row plus a soft-deleted loser. The allocation is
     * now serialised per agency:
     *
     *  - The tenant row (`agencies.id = $agencyId`) is locked FOR UPDATE, so two
     *    allocators in the same agency queue *before* they read MAX. Once holder
     *    A commits, holder B sees A's row and MAX+1 is genuinely next.
     *  - Use `withTrashed()`: a soft-deleted request still historically held its
     *    reference and must not be handed out again (a restore, or an audit
     *    reading the printed number, would then clash).
     *  - Cast in SQL, not in PHP: `max(reference_no)` under MySQL's string
     *    comparison returns '999' for a set containing 2000..9999, which would
     *    allocate a used number forever. `CAST(... AS UNSIGNED)` keeps it numeric.
     *
     * The DB unique index on (agency_id, reference_no) is the last line of
     * defence; this function is what makes the collision not happen, because an
     * index alone would turn the duplicate into a failed request for a user.
     *
     * MUST be called inside an open transaction — `lockForUpdate()` is silently
     * a plain read otherwise. Both call sites (store, bulk import) call it as the
     * first statement of their DB::transaction for exactly this reason.
     */
    private function nextReference(int $agencyId): string
    {
        $start = (int) config('expense.reference_start', 2000);

        $this->lockAgencyReference($agencyId);

        $max = ExpenseRequest::withTrashed()
            ->where('agency_id', $agencyId)
            ->max(DB::raw('CAST(reference_no AS UNSIGNED)'));

        return (string) ($max ? max((int) $max + 1, $start) : $start);
    }

    /**
     * Take the per-agency allocation lock (see nextReference()). Split out so a
     * caller that has already validated its input can take the lock exactly once
     * before doing its own expensive pre-work inside the same transaction.
     */
    private function lockAgencyReference(int $agencyId): void
    {
        Agency::whereKey($agencyId)->lockForUpdate()->first();
    }

    /**
     * Store an uploaded line attachment onto the public disk.
     */
    private function storeLineFile(Request $request, int $index): ?string
    {
        $file = $request->file("lines.$index.file");
        if (! $file) {
            return null;
        }

        return $file->store('expense-request-items', 'public');
    }

    /**
     * Currency + charge + status breakdown used on the index summary.
     */
    private function currencyTotals($requests): array
    {
        $php = 0.0;
        $usd = 0.0;
        $charge = ['office' => 0.0, 'agent' => 0.0];
        $status = [
            'pending'       => ['PHP' => 0.0, 'USD' => 0.0],
            'approved'      => ['PHP' => 0.0, 'USD' => 0.0],
            'for_releasing' => ['PHP' => 0.0, 'USD' => 0.0],
            'released'      => ['PHP' => 0.0, 'USD' => 0.0],
            // Toybits 2026-09-23: cancelled now gets its own per-status total so
            // the dashboard can display it, but it never counts toward the
            // grand (PHP/USD/charge) totals.
            'cancelled'     => ['PHP' => 0.0, 'USD' => 0.0],
        ];

        foreach ($requests as $requestModel) {
            $isCancelled = $requestModel->status === ExpenseRequest::STATUS_CANCELLED;

            $statusKey = in_array($requestModel->status, ['approved', 'for_releasing', 'released'], true)
                ? $requestModel->status
                : 'pending';

            foreach ($requestModel->items as $item) {
                $isUsd = $item->currency === 'USD';
                $amount = (float) $item->amount;

                // Cancelled transactions are rejected from the grand totals but
                // still accumulate into their own status bucket.
                if ($isCancelled) {
                    $status['cancelled'][$isUsd ? 'USD' : 'PHP'] += $amount;
                    continue;
                }

                if ($isUsd) {
                    $usd += $amount;
                } else {
                    $php += $amount;
                }

                $status[$statusKey][$isUsd ? 'USD' : 'PHP'] += $amount;
                $charge[$item->charge] = ($charge[$item->charge] ?? 0) + $amount;
            }
        }

        return [
            'PHP'    => round($php, 2),
            'USD'    => round($usd, 2),
            'charge' => $charge,
            'status' => [
                'pending'       => ['PHP' => round($status['pending']['PHP'], 2), 'USD' => round($status['pending']['USD'], 2)],
                'approved'      => ['PHP' => round($status['approved']['PHP'], 2), 'USD' => round($status['approved']['USD'], 2)],
                'for_releasing' => ['PHP' => round($status['for_releasing']['PHP'], 2), 'USD' => round($status['for_releasing']['USD'], 2)],
                'released'      => ['PHP' => round($status['released']['PHP'], 2), 'USD' => round($status['released']['USD'], 2)],
                'cancelled'     => ['PHP' => round($status['cancelled']['PHP'], 2), 'USD' => round($status['cancelled']['USD'], 2)],
            ],
        ];
    }

    /**
     * Review page: admin-only status change + transaction history.
     */
    public function show(ExpenseRequest $expenseRequest): View
    {
        $this->authorizeAgency($expenseRequest);
        $this->authorizeBranch($expenseRequest);

        $expenseRequest->load(['items.account', 'items.agent', 'items.applicant', 'items.country', 'user', 'branch', 'histories.actor']);

        return view('expense_request.show', [
            'request' => $expenseRequest,
        ]);
    }

    /**
     * Admin-only status change (pending -> approved -> for_releasing -> released,
     * or cancelled) + history log.
     */
    public function updateStatus(Request $request, ExpenseRequest $expenseRequest): RedirectResponse
    {
        $this->authorizeAgency($expenseRequest);
        $this->authorizeBranch($expenseRequest);
        $this->authorizeStatusChange();

        $validated = $request->validate([
            'status' => ['required', 'in:' . implode(',', ExpenseRequest::STATUSES)],
            'note'   => ['nullable', 'string'],
        ]);

        $to = $validated['status'];

        if ($expenseRequest->status !== $to) {
            DB::transaction(function () use ($expenseRequest, $to, $validated) {
                $this->applyStatusChange($expenseRequest, $to, $validated['note'] ?? null);
            });
        }

        return redirect()->route('expense_request.show', $expenseRequest)
            ->with('success', "Status updated to {$to}.");
    }

    /**
     * Admin-only batch status change (Toybits 2026-08-31), per transaction
     * (Cyd 2026-10-23): one expense request can hold several transactions and
     * they are approved one at a time, so the list posts the selected line-item
     * ids (`item_ids[]`) instead of request ids. Request ids are still accepted
     * (and used by the "no line items" rows) and mean "every transaction of
     * that request". Each touched request gets one history entry and the
     * request status is rolled up from its transactions afterwards.
     */
    public function bulkUpdateStatus(Request $request): RedirectResponse
    {
        $this->authorizeStatusChange();

        $validated = $request->validate([
            'ids'        => ['required_without:item_ids', 'array', 'min:1'],
            'ids.*'      => ['integer'],
            'item_ids'   => ['required_without:ids', 'array', 'min:1'],
            'item_ids.*' => ['integer'],
            'status'     => ['required', 'in:' . implode(',', ExpenseRequest::STATUSES)],
            'note'       => ['nullable', 'string'],
        ]);

        $to   = $validated['status'];
        $note = $validated['note'] ?? null;

        $itemIds    = array_values(array_filter((array) ($validated['item_ids'] ?? [])));
        $requestIds = array_values(array_filter((array) ($validated['ids'] ?? [])));

        if (empty($itemIds) && empty($requestIds)) {
            return redirect()->route('expense_request.index')
                ->with('error', 'Select at least one transaction.');
        }

        // Only the caller's own agency's transactions are ever touched (plus,
        // for branch-locked users, only their own branch's).
        $items = ExpenseRequestItem::query()
            ->whereHas('expenseRequest', function ($q) {
                $q->where('agency_id', auth()->user()->agency_id)
                    ->when($this->branchLocked(), fn ($qq) => $qq->where('branch_id', auth()->user()->branch_id));
            })
            ->where(function ($q) use ($itemIds, $requestIds) {
                if (! empty($itemIds)) {
                    $q->whereIn('id', $itemIds);
                }
                if (! empty($requestIds)) {
                    // Request-level selection (rows with no line items yet) means
                    // "every transaction of this request".
                    $q->orWhereIn('expense_request_id', $requestIds);
                }
            })
            ->get();

        if ($items->isEmpty()) {
            return redirect()->route('expense_request.index')
                ->with('error', 'No matching transactions selected.');
        }

        $changed = 0;
        $wholeRequests = true;

        DB::transaction(function () use ($items, $to, $note, &$changed, &$wholeRequests) {
            foreach ($items->groupBy('expense_request_id') as $requestId => $group) {
                $expenseRequest = ExpenseRequest::find($requestId);
                if (! $expenseRequest) {
                    continue;
                }

                $from = $expenseRequest->status;

                // Request already in the target status. Previously this branch
                // repaired drifted line items and `continue`d without any history
                // or counter, so the drift was invisible: the items only moved on
                // a later attempt, and if that attempt never came the request sat
                // one status ahead of its own transactions forever (21 such items
                // measured 2026-11-26, card 6b07b9c8). A repair is a user-visible
                // event now: it updates the items, is counted, and is recorded.
                if ($from === $to) {
                    $drifted = $expenseRequest->items()->where('status', '!=', $to)->get();

                    if ($drifted->isEmpty()) {
                        continue; // genuinely nothing to do
                    }

                    foreach ($drifted as $item) {
                        $item->update(['status' => $to]);
                        $this->syncPaidEntryForItem($expenseRequest, $item, $to);
                    }

                    $changed += $drifted->count();
                    $this->rollupRequestStatus($expenseRequest);

                    ExpenseRequestStatusHistory::create([
                        'expense_request_id' => $expenseRequest->id,
                        'agency_id'          => $expenseRequest->agency_id,
                        'user_id'            => auth()->id(),
                        'from_status'        => $from,
                        'to_status'          => $expenseRequest->status,
                        'note'               => 'Repaired ' . $drifted->count()
                            . ' drifted transaction(s) set to '
                            . ExpenseRequest::STATUS_LABELS[$to],
                    ]);

                    continue;
                }

                $touched = 0;

                if ($group->count() < $expenseRequest->items()->count()) {
                    $wholeRequests = false; // only part of this request's transactions
                }

                foreach ($group as $item) {
                    if ($item->status === $to) {
                        continue;
                    }
                    $item->update(['status' => $to]);
                    $this->syncPaidEntryForItem($expenseRequest, $item, $to);
                    $touched++;
                }

                if ($touched === 0) {
                    continue;
                }

                $changed += $touched;
                $this->rollupRequestStatus($expenseRequest);

                ExpenseRequestStatusHistory::create([
                    'expense_request_id' => $expenseRequest->id,
                    'agency_id'          => $expenseRequest->agency_id,
                    'user_id'            => auth()->id(),
                    'from_status'        => $from,
                    'to_status'          => $expenseRequest->status,
                    'note'               => $note ?: ($touched === $group->count()
                        ? 'All transactions set to ' . ExpenseRequest::STATUS_LABELS[$to]
                        : $touched . ' transaction(s) set to ' . ExpenseRequest::STATUS_LABELS[$to]),
                ]);
            }
        });

        $message = $changed === 0
            ? "All selected requests were already {$to}."
            : ($wholeRequests
                ? "Updated {$changed} expense request(s) to {$to}."
                : "Updated {$changed} transaction(s) to " . (ExpenseRequest::STATUS_LABELS[$to] ?? $to) . '.');

        // Back to the same status tab the admin was viewing.
        return redirect()->back()
            ->with('success', $message);
    }

    /**
     * Roll a request's status up from its transactions (Cyd 2026-10-23).
     * Cancelled rows are ignored; if everything is cancelled the request is
     * cancelled; a mixed request shows the least-advanced remaining status so
     * it still reads as work in progress on the dashboards.
     */
    private function rollupRequestStatus(ExpenseRequest $expenseRequest): void
    {
        $statuses = $expenseRequest->items()->pluck('status')->all();

        if (empty($statuses)) {
            return;
        }

        $open = array_values(array_filter($statuses, fn ($s) => $s !== ExpenseRequest::STATUS_CANCELLED));

        if (empty($open)) {
            $rolled = ExpenseRequest::STATUS_CANCELLED;
        } else {
            $rank = array_flip([
                ExpenseRequest::STATUS_PENDING,
                ExpenseRequest::STATUS_APPROVED,
                ExpenseRequest::STATUS_FOR_RELEASING,
                ExpenseRequest::STATUS_RELEASED,
            ]);
            $rolled = $open[0];
            foreach ($open as $status) {
                if (($rank[$status] ?? 0) < ($rank[$rolled] ?? 0)) {
                    $rolled = $status;
                }
            }
        }

        if ($expenseRequest->status !== $rolled) {
            $expenseRequest->update(['status' => $rolled]);
        }
    }

    /**
     * Apply one status change to a single request + history entry + Paid-entry
     * sync. Shared by the single (updateStatus) and batch (bulkUpdateStatus) paths
     * so both stay consistent (Toybits 2026-08-31).
     */
    private function applyStatusChange(ExpenseRequest $expenseRequest, string $to, ?string $note): void
    {
        $from = $expenseRequest->status;

        $expenseRequest->update(['status' => $to]);

        // Whole-request changes (Review page) apply to every transaction, so the
        // line items never drift from the request. (Cyd 2026-10-23)
        $expenseRequest->items()->where('status', '!=', $to)->update(['status' => $to]);

        ExpenseRequestStatusHistory::create([
            'expense_request_id' => $expenseRequest->id,
            'agency_id'          => $expenseRequest->agency_id,
            'user_id'            => auth()->id(),
            'from_status'        => $from,
            'to_status'          => $to,
            'note'               => $note,
        ]);

        // Approved agent-charged items become Paid entries in the agent report
        // (Deductions & Paid tab); cancelling removes them so cancelled items
        // don't linger (Toybits 2026-08-29).
        $this->syncPaidEntriesFromApproval($expenseRequest, $to);
    }

    /**
     * Admin-only soft delete (Cyd 2026-10-24, card "Transactions: Expense and
     * Receivable 'Delete'"). The reason is kept on the status history so the
     * transaction can still be explained after it disappears from the lists.
     */
    public function destroy(Request $request, ExpenseRequest $expenseRequest): RedirectResponse
    {
        $this->authorizeAgency($expenseRequest);

        if (! in_array((string) auth()->user()->user_type, ['super_admin', 'admin'], true)) {
            abort(403, 'Only admin can delete expense transactions.');
        }

        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:1000'],
        ]);

        DB::transaction(function () use ($expenseRequest, $validated) {
            ExpenseRequestStatusHistory::create([
                'expense_request_id' => $expenseRequest->id,
                'agency_id'          => $expenseRequest->agency_id,
                'user_id'            => auth()->id(),
                'from_status'        => $expenseRequest->status,
                'to_status'          => 'deleted',
                'note'               => $validated['reason'],
            ]);

            // Line items stay in place: agent paid entries reference them, and
            // the soft-deleted request already hides them from every list.
            $expenseRequest->delete();
        });

        return redirect()->route('expense_request.index')
            ->with('success', 'Expense transaction deleted.');
    }

    /**
     * Only admin/super_admin may change expense request statuses (single or batch).
     */
    private function authorizeStatusChange(): void
    {
        if (! auth()->user()->canChangeExpenseStatus()) {
            abort(403, 'Only admin and the privileged accounts can change expense request status.');
        }
    }

    /**
     * On approval, agent-charged transactions become Paid entries in the agent
     * report's Deductions & Paid tab (net = amount − payment, converted to PHP).
     * Cancelling removes them again. Synced per transaction (Cyd 2026-10-23) so
     * approving one line item of a multi-line request only pays that one out.
     */
    private function syncPaidEntriesFromApproval(ExpenseRequest $expenseRequest, string $to): void
    {
        foreach ($expenseRequest->items as $item) {
            $this->syncPaidEntryForItem($expenseRequest, $item, $to);
        }
    }

    /**
     * Sync a single transaction to the agent report's Paid/Deductions tab.
     */
    private function syncPaidEntryForItem(ExpenseRequest $expenseRequest, ExpenseRequestItem $item, string $to): void
    {
        if ($to === ExpenseRequest::STATUS_CANCELLED) {
            // forceDelete: the row is system-generated from the approval, so
            // cancelling must really remove it (AgentDeduction is soft-deleting
            // since Cyd 2026-11-01, which is only meant for manual admin deletes).
            AgentDeduction::withTrashed()
                ->where('expense_request_item_id', $item->id)
                ->forceDelete();

            return;
        }

        if ($to !== ExpenseRequest::STATUS_APPROVED) {
            return;
        }

        if ($item->charge !== 'agent' || ! $item->agent_id) {
            return; // only agent-charged transactions flow into the agent report
        }

        $converter = new CurrencyConverter();

        $net = (float) $item->amount - (float) ($item->payment ?? 0);

        AgentDeduction::updateOrCreate(
            ['expense_request_item_id' => $item->id],
            [
                'agency_id'    => $expenseRequest->agency_id,
                'user_id'      => auth()->id(),
                'agent_id'     => $item->agent_id,
                'applicant_id' => $item->applicant_id,
                'date'         => $expenseRequest->date->toDateString(),
                'account'      => AgentDeduction::ACCOUNT_PAID,
                'amount'       => round($converter->toPhp($net, $item->currency), 2),
                'particular'   => $item->particular
                    ? 'Expense #' . $expenseRequest->reference_no . ': ' . $item->particular
                    : 'Expense #' . $expenseRequest->reference_no,
            ]
        );
    }

    /**
     * (Josh 2026-11-11, card 6af43368) Rows per page in the request list.
     *
     * "GULF only - ... Display all transactions on 1 page." Gulf holds ~22.8k
     * requests, and rendering every one in a single response exhausts PHP's
     * 256 MB limit (measured: ~0.022 MB of memory per row, so ~10k rows is the
     * hard wall). Instead Gulf pages at 1,000 — 20x the old 50 — which drops
     * the pager for any normal filtered view while staying far inside the
     * limit (~53 MB peak, ~1s to render). Every other agency keeps 50.
     */
    private function indexPageSize(): int
    {
        return $this->isGulfTenant() ? 1000 : 50;
    }

    /** True when the current request runs on the Gulf tenant. */
    private function isGulfTenant(): bool
    {
        $user = auth()->user();

        if (! $user) {
            return false;
        }

        $agency = $user->agency;

        if (! $agency && $user->user_type === 'super_admin') {
            $agency = request()->attributes->get('tenant_agency');
        }

        return $agency && strtolower((string) $agency->subdomain) === 'gulf';
    }

    /**
     * Ensure the request belongs to the caller's agency (isolation).
     */
    private function authorizeAgency(ExpenseRequest $expenseRequest): void
    {
        if ((int) $expenseRequest->agency_id !== (int) auth()->user()->agency_id) {
            abort(404);
        }
    }

    /**
     * (Cyd 2026-09-26) Whether the current user is branch-locked for Expenses.
     * Main Office (head-office) users are NOT locked — they may pick any
     * branch. Everyone else assigned to a branch stays locked to their own.
     */
    /**
     * Resolve a payload line's ledger account.
     *
     * A top-level (main) account is a complete choice by itself: the account
     * list offers childless mains, and older rows store a main with children
     * directly (e.g. expense_request_items 40822 -> APPLICANT). Such an id must
     * never be looked up as a child of the derived main -- that lookup fails
     * and, if loosened, would re-book the line to an arbitrary child.
     *
     * @return array{account: Account, main: Account}
     */
    private function resolveLineAccount(array $line, string $group, int $agencyId, int $index): array
    {
        $fail = function (string $field, string $message) use ($index) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                "lines.$index.$field" => $message,
            ]);
        };

        $sub = null;
        if (! empty($line['sub_account_id'])) {
            $sub = Account::where('agency_id', $agencyId)->find((int) $line['sub_account_id']);
            if (! $sub) {
                $fail('sub_account_id', 'Selected Sub Account is invalid.');
            }

            // The chosen account must belong to the charge the user actually
            // picked, checked here and not only below. Below, $main is derived
            // FROM the sub's own parent when no main_account_id is posted, so
            // the parent-vs-charge comparison compared the sub against a main
            // taken from itself — it could never disagree. Posting an agent
            // sub-account under `charge = office` was therefore accepted and
            // booked to the agent ledger under an office line.
            if ((string) $sub->charge_type !== (string) $group) {
                $fail('sub_account_id', 'Sub Account type must match the charge (office/agent).');
            }
        }

        $main = null;
        if (! empty($line['main_account_id'])) {
            $main = Account::where('agency_id', $agencyId)->find((int) $line['main_account_id']);
        } elseif ($sub && $sub->parent_id) {
            $main = Account::where('agency_id', $agencyId)->find($sub->parent_id);
        }

        // Top-level account: it is the main and it is the account, unchanged.
        if (! $main && $sub && $sub->isMain()) {
            $main = $sub;
        }

        if (! $main) {
            $main = Account::mains()
                ->where('agency_id', $agencyId)
                ->where('charge_type', $group)
                ->orderBy('name')
                ->first();
        }

        if (! $main || ! $main->isMain()) {
            $fail('main_account_id', 'Selected Main Account is invalid.');
        }

        if ($main->charge_type !== $group) {
            $fail('main_account_id', 'Account type must match the charge (office/agent).');
        }

        if (! $sub) {
            // Blank choice still books, to the group's main (as before).
            $sub = $main;
        } elseif ((int) $sub->id !== (int) $main->id) {
            // A chosen child must belong to the resolved main.
            if ((int) $sub->parent_id !== (int) $main->id) {
                $fail('sub_account_id', 'Selected Sub Account is invalid.');
            }
            if ($sub->charge_type !== $group) {
                $fail('sub_account_id', 'Sub Account type must match the charge (office/agent).');
            }
        }

        return ['account' => $sub, 'main' => $main];
    }

    private function branchLocked(?\App\Models\User $user = null): bool
    {
        $user = $user ?? auth()->user();
        if (! $user) {
            return false;
        }

        if ($user->isMainOffice()) {
            return false;
        }

        return $user->isBranchLocked();
    }

    /**
     * (Branch feature) Branch-locked users may only view their own branch's
     * requests. Admins/main-office users pass regardless.
     */
    private function authorizeBranch(ExpenseRequest $expenseRequest): void
    {
        $user = auth()->user();
        if (! $user || ! $this->branchLocked($user)) {
            return;
        }

        if ((int) $expenseRequest->branch_id !== (int) $user->branch_id) {
            abort(404);
        }
    }

    /**
     * (Cyd 2026-11-04 card) Expense & Payment search.
     *
     * Matches the request header (reference, date, encoder) and any transaction
     * line (agent, applicant, particular, account, country, currency, amount,
     * payment). Header-only matches keep all their lines; so the row that is
     * highlighted by the search is always a full transaction, never half of it.
     */
    private function applySearch($query, string $term)
    {
        $like = '%' . addcslashes($term, '%_\\') . '%';

        return $query->where(function ($q) use ($like, $term) {
            $q->where('reference_no', 'like', $like)
                ->orWhereHas('user', function ($u) use ($like) {
                    $u->where('name', 'like', $like)->orWhere('username', 'like', $like);
                })
                ->orWhereHas('items', function ($i) use ($like) {
                    $i->where('particular', 'like', $like)
                        ->orWhere('currency', 'like', $like)
                        ->orWhere('status', 'like', $like)
                        ->orWhere('amount', 'like', $like)
                        ->orWhere('payment', 'like', $like)
                        ->orWhereHas('agent', fn ($a) => $a->where('name', 'like', $like))
                        ->orWhereHas('applicant', function ($a) use ($like) {
                            $a->where('first_name', 'like', $like)
                                ->orWhere('last_name', 'like', $like);
                        })
                        ->orWhereHas('account', fn ($acc) => $acc->where('name', 'like', $like))
                        ->orWhereHas('country', fn ($c) => $c->where('name', 'like', $like));
                });

            // Date search stays portable (MySQL + the sqlite test DB): a full
            // date, a YYYY-MM month or a bare year each narrow the list.
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $term)) {
                $q->orWhereDate('date', $term);
            } elseif (preg_match('/^(\d{4})-(\d{2})$/', $term, $m)) {
                $q->orWhere(fn ($d) => $d->whereYear('date', (int) $m[1])->whereMonth('date', (int) $m[2]));
            } elseif (preg_match('/^\d{4}$/', $term)) {
                $q->orWhereYear('date', (int) $term);
            }
        });
    }
}
