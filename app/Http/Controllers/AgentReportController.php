<?php

namespace App\Http\Controllers;

use App\Models\Account;
use App\Models\Agent;
use App\Models\AgentDeduction;
use App\Models\AgentPreviousPayment;
use App\Models\AgentPreviousPaymentArchive;
use App\Models\Applicant;
use App\Models\ExpenseRequest;
use App\Models\ExpenseRequestStatusHistory;
use App\Models\ExpenseRequestItem;
use App\Models\Receivable;
use App\Models\StartingBalance;
use App\Services\CurrencyConverter;
use App\Services\TransactionEditLog;
use App\Support\ModuleAccess;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class AgentReportController extends Controller
{
    /** Withdrawn/Repat statuses: 35 Repatriated, 38 Cancel, 50 Backout. */
    private const BACKOUT_STATUSES = [35, 38, 50];

    /** Agent Report tabs (Return Payment tab added per Cyd 2026-11-04, card 129). */
    private const TABS = ['commission', 'cash-advance', 'receivables', 'return-payment', 'payments', 'previous-payments', 'deductions', 'starting-balances', 'report'];

    /**
     * The tab this screen opens on.
     *
     * The Commission tab was removed by aa87fe4b (card 6afae127) and restored by
     * Josh's decision of 2026-11-20 on the same card — but only the TAB comes
     * back. The default stays the Agent Ledger: that is what this screen is, and
     * landing on Commission would open an empty "No commission transactions
     * yet." page for agencies with no commission data.
     */
    private const DEFAULT_TAB = 'report';

    /** Account names that route to the Receivables tab (moved out of Commission). */
    private const RECEIVABLE_ACCOUNT_NAMES = ['Partial', 'Full', 'Fit to work', 'Contract', 'Deployed', 'Return'];

    /**
     * The one Receivable-module account the Receivables tab shows (card
     * 6afb09e9). Note this is a `receivables.account` value, not an
     * `accounts.name` — the two vocabularies have nothing in common, which is
     * why RECEIVABLE_ACCOUNT_NAMES above cannot be reused here.
     */
    private const RECEIVABLE_AR_ACCOUNT = 'Agents & Applicant Payment';

    /** Released expenses shown as their own block on the Commission tab (Cyd 2026-11-01). */
    private const RELEASED_COMMISSION_ACCOUNT_NAMES = ['Fit to work', 'Deployed'];

    /**
     * Account names that route to the Cash Advance tab (moved out of Commission).
     *
     * `Buy out` added by card 6b114b0f: the client's spec names CASH ADVANCE and
     * BUY OUT, and a Buy out charge is borrowed money like a cash advance, so it
     * was falling off the ledger entirely. Note the case - the stored
     * `accounts.name` is "Buy out" with a lowercase o, not "BUY OUT".
     */
    private const CASH_ADVANCE_ACCOUNT_NAMES = ['Cash advance', 'Buy out', 'Agent Advances'];



    /**
     * 5-tab Agents Report page.
     *
     * Tabs (card 6afae127: the Commission tab was removed by aa87fe4b and
     * restored on Josh's 2026-11-20 decision; DEFAULT_TAB stays 'report'):
     *  1. commission        — ExpenseRequest items charged to agents
     *     ("Agent Commission Pending Transaction")
     *  2. payments          — Receivable module rows
     *  3. deductions        — new AgentDeduction entries (Paid | Deduction)
     *  4. starting-balances — new StartingBalance entries (one per agent)
     *  5. report            — per-agent ledger, downloadable/printable
     *
     * Ledger format (Agent Ledger): Total Commission · Total Cash Advance ·
     * Total Backout and Repat · Total Receivable (AR) · Total Payments ·
     * Agent's Balance (Balance = Cash Advance + Backout & Repat
     * − Receivable (AR) − Payments).
     */
    public function index(Request $request): View
    {
        $agencyId = auth()->user()->agency_id;

        // A stale ?tab=commission bookmark falls back to DEFAULT_TAB, not to
        // TABS[0] — landing on 'cash-advance' would look like a different bug.
        $tab = $request->input('tab', self::DEFAULT_TAB);
        if (! in_array($tab, self::TABS, true)) {
            $tab = self::DEFAULT_TAB;
        }
        // Gulf only (card 6b056b38): a typed ?tab=previous-payments on FINAS/
        // CSDI falls back to the default tab exactly like an unknown one.
        if ($tab === 'previous-payments' && ! ModuleAccess::gulfOnly($agencyId)) {
            $tab = self::DEFAULT_TAB;
        }
        $agentId = $request->input('agent_id');
        $this->authorizeAgentFilter($agentId);

        $agents = $this->scopeAgentsByBranch(Agent::where('agency_id', $agencyId))
            ->with('branch')
            ->orderBy('name')
            ->get();

        $converter = new CurrencyConverter();

        // Account IDs for tab-specific routing (by name, scoped to the agency)
        $receivableAccountIds = Account::where('agency_id', $agencyId)
            ->whereIn('name', self::RECEIVABLE_ACCOUNT_NAMES)
            ->pluck('id');

        $cashAdvanceAccountIds = Account::where('agency_id', $agencyId)
            ->whereIn('name', self::CASH_ADVANCE_ACCOUNT_NAMES)
            ->pluck('id');

        $excludedAccountIds = $receivableAccountIds->merge($cashAdvanceAccountIds)->unique();

        // ---- Tab 1: Commission (pending agent-charged items, excluding Receivables & Cash Advance) ----
        // Restored by Josh's 2026-11-20 decision on card 6afae127 (revert of the
        // aa87fe4b removal). Identical to the pre-removal query: only PENDING
        // requests show here; approved items become Paid entries in the
        // Deductions & Paid tab (Toybits 2026-08-29).
        $commissionItems = ExpenseRequestItem::query()
            ->where('charge', 'agent')
            ->whereNotNull('agent_id')
            ->whereHas('expenseRequest', fn ($er) => $er->where('agency_id', $agencyId)->where('status', ExpenseRequest::STATUS_PENDING))
            ->when($this->ledgerBranchLocked(), fn ($q) => $q->whereHas('agent', fn ($a) => $this->branchLockedAgentCondition($a)))
            ->when($excludedAccountIds->isNotEmpty(), fn ($q) => $q->whereNotIn('account_id', $excludedAccountIds))
            ->with(['expenseRequest.user', 'expenseRequest.branch', 'applicant', 'agent', 'account', 'country'])
            ->when($agentId, fn ($q) => $q->where('agent_id', $agentId))
            ->join('expense_requests as cc_er', 'cc_er.id', '=', 'expense_request_items.expense_request_id')
            ->orderByDesc('cc_er.date')
            ->orderByDesc('expense_request_items.id')
            ->select('expense_request_items.*')
            ->get();

        // ---- Tab 1b: Released commission expenses (Cyd 2026-11-01) ----
        // Also restored with the tab. "Display all released Expenses with
        // Account: Fit to work, Deployed" — those rows never showed anywhere:
        // the Receivables tab lists the Receivable module, and the Report tab
        // only aggregates them.
        $releasedCommissionAccountIds = Account::where('agency_id', $agencyId)
            ->whereIn('name', self::RELEASED_COMMISSION_ACCOUNT_NAMES)
            ->pluck('id');

        $releasedCommissionItems = ExpenseRequestItem::query()
            ->where('charge', 'agent')
            ->whereNotNull('agent_id')
            ->whereIn('account_id', $releasedCommissionAccountIds)
            ->whereHas('expenseRequest', fn ($er) => $er->where('agency_id', $agencyId)->where('status', ExpenseRequest::STATUS_RELEASED))
            ->when($this->ledgerBranchLocked(), fn ($q) => $q->whereHas('agent', fn ($a) => $this->branchLockedAgentCondition($a)))
            ->with(['expenseRequest.user', 'expenseRequest.branch', 'applicant', 'agent', 'account', 'country'])
            ->when($agentId, fn ($q) => $q->where('agent_id', $agentId))
            ->join('expense_requests as rc_er', 'rc_er.id', '=', 'expense_request_items.expense_request_id')
            ->orderByDesc('rc_er.date')
            ->orderByDesc('expense_request_items.id')
            ->select('expense_request_items.*')
            ->get();

        $releasedCommissionTotal = $releasedCommissionItems
            ->sum(fn ($item) => $converter->toPhp((float) $item->amount, $item->currency));

        // Mirrored rows for the Commission TAB (Josh 2026-12-09).
        //
        // The tab above lists PENDING requests only. The Payments tab lists
        // every expense line carrying a payment amount, whatever the status -
        // including RELEASED and FOR_RELEASING lines on commission accounts.
        // Those never appear on the Commission tab, so Josh sees a payment on
        // one tab and no matching row on the other.
        //
        // "Lahat ng mga displayed transaction d2 sa Payment table, idisplay dn
        // dun s commission table." These are ADDED to the Commission tab, below
        // the pending rows, tagged Payment. DISPLAY ONLY (option A, Cyd
        // 2026-12-09): not in the tab total, not in any balance - the same
        // amount is already counted as a payment.
        $commissionPaymentsForTab = collect();
        if ($receivableAccountIds->isNotEmpty()) {
            $commissionPaymentsForTab = ExpenseRequestItem::query()
                ->where('payment', '>', 0)
                ->whereNotNull('agent_id')
                ->whereIn('account_id', $receivableAccountIds)
                ->whereHas('expenseRequest', fn ($er) => $er->where('agency_id', $agencyId))
                ->when($this->ledgerBranchLocked(), fn ($q) => $q->whereHas('agent', fn ($a) => $this->branchLockedAgentCondition($a)))
                ->with(['expenseRequest.user', 'expenseRequest.branch', 'applicant', 'agent', 'account', 'country'])
                ->when($agentId, fn ($q) => $q->where('agent_id', $agentId))
                ->join('expense_requests as cp_er', 'cp_er.id', '=', 'expense_request_items.expense_request_id')
                ->orderByDesc('cp_er.date')
                ->orderByDesc('expense_request_items.id')
                ->select('expense_request_items.*')
                ->get()
                ->reject(fn ($i) => $i->expenseRequest?->status === ExpenseRequest::STATUS_PENDING)
                ->values();
        }

        // ---- Tab 1c: Cash Advance (agent-charged items on Cash Advance accounts) ----
        // Card "GULF - Agents Report Tabs display" (Cyd 2026-12-04): "Only
        // transactions with RELEASED status will be displayed here."
        //
        // This tab used to list PENDING rows too (44 items across 24 requests).
        // Josh's 2026-11-09 note added RELEASED but left PENDING in, on the
        // reasoning that the ledger already counted released rows. That is true
        // of the ledger and still is - the balance in agentLedgerData() has
        // never counted pending rows and does not change here. But the tab is
        // what the client reads to see what has actually been advanced, and a
        // pending request is not. Approved and for_releasing are excluded for
        // the same reason. Cancelled stays out as before.
        $cashAdvanceItems = ExpenseRequestItem::query()
            ->where('charge', 'agent')
            ->whereNotNull('agent_id')
            ->whereHas('expenseRequest', fn ($er) => $er
                ->where('agency_id', $agencyId)
                ->where('status', ExpenseRequest::STATUS_RELEASED))
            ->when($cashAdvanceAccountIds->isNotEmpty(), fn ($q) => $q->whereIn('account_id', $cashAdvanceAccountIds))
            ->when($this->ledgerBranchLocked(), fn ($q) => $q->whereHas('agent', fn ($a) => $this->branchLockedAgentCondition($a)))
            ->with(['expenseRequest.user', 'expenseRequest.branch', 'applicant', 'agent', 'account', 'country'])
            ->when($agentId, fn ($q) => $q->where('agent_id', $agentId))
            // Released only now, so the old "pending first" ordering has
            // nothing left to sort - newest first throughout.
            ->join('expense_requests as ca_er', 'ca_er.id', '=', 'expense_request_items.expense_request_id')
            ->orderByDesc('ca_er.date')
            ->orderByDesc('expense_request_items.id')
            ->select('expense_request_items.*')
            ->get();

        // ---- Tab 1c: Receivables (Receivable module, Agents & Applicant Payment, RECEIVED) ----
        //
        // (Card 6afb09e9, Cyd 2026-11-16) This tab used to list PENDING
        // agent-charged rows from the Expenses & Payments module. That was the
        // wrong table: those rows are expense requests, and displaying them here
        // put the same transaction on two screens while showing nothing that the
        // Receivable module actually owns. The tab is now a read-only view of
        // the Receivable module's own rows, on the one account the card names,
        // in the one status that means money was collected.
        //
        // It also makes the tab agree with the Agent Ledger: buildReportRows()
        // and agentLedgerData() have always computed the receivable (AR) figure
        // from exactly this query, so the summary and the detail finally read
        // the same records.
        //
        // Read-only by design — no expense request is written, migrated or
        // backfilled. An expense request is not a receivable and inventing one
        // would put a number in the books with no source document behind it.
        $receivableItems = Receivable::query()
            ->where('agency_id', $agencyId)
            ->whereNotNull('agent_id')
            ->where('account', self::RECEIVABLE_AR_ACCOUNT)
            ->where('status', Receivable::STATUS_RECEIVED)
            ->when($this->ledgerBranchLocked(), fn ($q) => $q->whereHas('agent', fn ($a) => $this->branchLockedAgentCondition($a)))
            ->with(['applicant', 'agent', 'encoder'])
            ->when($agentId, fn ($q) => $q->where('agent_id', $agentId))
            ->orderByDesc('date')
            ->orderByDesc('id')
            ->get();

        // ---- Tab 1d: Return Payment (Cyd 2026-11-04) ----
        // Expenses charged to the agent on the "Return" account: money handed
        // back to the agent. Listed on its own tab and added to the agent's
        // balance. RELEASED only, matching the Agent Ledger totals below.
        $returnAccountIds = Account::where('agency_id', $agencyId)
            ->where('name', 'Return')
            ->pluck('id');

        $returnPaymentItems = ExpenseRequestItem::query()
            ->where('charge', 'agent')
            ->whereNotNull('agent_id')
            ->whereIn('account_id', $returnAccountIds)
            ->whereHas('expenseRequest', fn ($er) => $er->where('agency_id', $agencyId)->where('status', ExpenseRequest::STATUS_RELEASED))
            ->when($this->ledgerBranchLocked(), fn ($q) => $q->whereHas('agent', fn ($a) => $this->branchLockedAgentCondition($a)))
            ->with(['expenseRequest.user', 'expenseRequest.branch', 'applicant', 'agent', 'account'])
            ->when($agentId, fn ($q) => $q->where('agent_id', $agentId))
            ->join('expense_requests as rp_er', 'rp_er.id', '=', 'expense_request_items.expense_request_id')
            ->orderByDesc('rp_er.date')
            ->orderByDesc('expense_request_items.id')
            ->select('expense_request_items.*')
            ->get();

        $returnPaymentTotal = $returnPaymentItems
            ->sum(fn ($item) => $converter->toPhp((float) $item->amount, $item->currency));

        // ---- Tab 3: Deductions (AgentDeduction rows, account = Deduction) ----
        // Cyd 2026-10-23: Payments and Deductions are separate tabs, so this one
        // no longer mixes the approval-generated "Paid" rows in with deductions.
        $deductions = AgentDeduction::query()
            ->where('agency_id', $agencyId)
            ->where('account', AgentDeduction::ACCOUNT_DEDUCTION)
            ->with(['agent', 'applicant', 'encoder'])
            ->when($agentId, fn ($q) => $q->where('agent_id', $agentId))
            ->when($this->ledgerBranchLocked(), fn ($q) => $q->whereHas('agent', fn ($a) => $this->branchLockedAgentCondition($a)))
            ->orderByDesc('date')
            ->orderByDesc('id')
            ->get();

        // ---- Tab 2: Payments (Expenses & Payments module only) ----
        // Payments = the "Payment / already paid" amounts recorded on expense
        // transactions in the Expenses & Payments module. Receivable-module rows
        // used to be listed here, so batch-uploaded receivables showed up as
        // payments (Cyd 2026-10-23).
        // Released only (Josh 2026-12-10) - cancelled/pending/for-releasing
        // payment rows were listed here too.
        $payments = ExpenseRequestItem::query()
            ->where('payment', '>', 0)
            ->whereHas('expenseRequest', fn ($er) => $er->where('agency_id', $agencyId)
                ->where('status', ExpenseRequest::STATUS_RELEASED))
            ->with(['expenseRequest.user', 'expenseRequest.branch', 'applicant', 'agent', 'account'])
            ->when($agentId, fn ($q) => $q->where('agent_id', $agentId))
            ->when($this->ledgerBranchLocked(), fn ($q) => $q->whereHas('agent', fn ($a) => $this->branchLockedAgentCondition($a)))
            ->join('expense_requests as pay_er', 'pay_er.id', '=', 'expense_request_items.expense_request_id')
            ->orderByDesc('pay_er.date')
            ->orderByDesc('expense_request_items.id')
            ->select('expense_request_items.*')
            ->get();

        // ---- Tab 2b: Previous Payment (Gulf only, card 6b056b38) ----
        // Payments made before go-live, uploaded as history. Reads ONLY the new
        // table — never loops over expense items. No `payment > 0` filter: an
        // amount of 0 is a valid imported row and must stay visible.
        $previousPayments = collect();
        $previousPaymentsTotal = 0.0;
        if (ModuleAccess::gulfOnly($agencyId)) {
            $previousPayments = AgentPreviousPayment::query()
                ->where('agency_id', $agencyId)
                ->with(['agent', 'applicant', 'encoder'])
                ->when($agentId, fn ($q) => $q->where('agent_id', $agentId))
                ->when($this->ledgerBranchLocked(), fn ($q) => $q->whereHas('agent', fn ($a) => $this->branchLockedAgentCondition($a)))
                ->orderByDesc('date')
                ->orderByDesc('id')
                ->get();

            $previousPaymentsTotal = $previousPayments
                ->sum(fn ($p) => $converter->toPhp((float) $p->amount, $p->currency));
        }

        // ---- Archived pre-go-live commission + cash advance ----
        // Card 6b114705, option B: the tab above holds only the uploaded
        // payment history, so it adds up against the client's CSV. That move
        // took the pre-go-live commission releases (1,836) and cash advances
        // (488) out of the balance formula — they were NOT deleted, they were
        // copied to agent_previous_payment_archive.
        //
        // The client asked to keep the current tab AND still read this data,
        // so it is shown here, read-only and clearly labelled. It is
        // deliberately NOT added to $previousPaymentsTotal and NOT part of any
        // balance: restoring it to the formula is option A and is a separate
        // decision.
        $previousPaymentArchive = collect();
        $previousPaymentArchiveTotal = 0.0;
        $previousPaymentArchiveKinds = ['commission' => 0.0, 'cash_advance' => 0.0];
        if (ModuleAccess::gulfOnly($agencyId)) {
            $previousPaymentArchive = AgentPreviousPaymentArchive::query()
                ->where('agency_id', $agencyId)
                ->with(['agent', 'applicant'])
                ->when($agentId, fn ($q) => $q->where('agent_id', $agentId))
                ->when($this->ledgerBranchLocked(), fn ($q) => $q->whereHas('agent', fn ($a) => $this->branchLockedAgentCondition($a)))
                ->orderByDesc('date')
                ->orderByDesc('id')
                ->get();

            $previousPaymentArchiveTotal = $previousPaymentArchive
                ->sum(fn ($p) => $converter->toPhp((float) $p->amount, $p->currency));

            foreach ($previousPaymentArchive as $p) {
                $kind = in_array($p->kind, ['commission', 'cash_advance'], true) ? $p->kind : 'cash_advance';
                $previousPaymentArchiveKinds[$kind] += $converter->toPhp((float) $p->amount, $p->currency);
            }
        }

        // ---- Tab 4: Starting Balance (new table) ----
        // #1 legacy marker: Gulf's pre-go-live history now lives in
        // `agent_previous_payments` (migrated 2026-11-29, 69 rows, reconciles
        // to the same 45,381,500.00). These starting_balances rows are the
        // ORIGINAL copy, kept only for traceability — read-only, and NOT
        // counted in Balance (only agent_previous_payments is). Do not record
        // new pre-go-live history here; the Previous Payment tab is the one
        // place for it, or the money will be counted twice.
        $startingBalances = StartingBalance::query()
            ->where('agency_id', $agencyId)
            ->with(['agent', 'applicant', 'encoder'])
            ->when($agentId, fn ($q) => $q->where('agent_id', $agentId))
            ->when($this->ledgerBranchLocked(), fn ($q) => $q->whereHas('agent', fn ($a) => $this->branchLockedAgentCondition($a)))
            ->orderByDesc('date')
            ->orderByDesc('id')
            ->get();

        // ---- #3 reconciliation guard ----
        // The tab and the legacy starting balances both describe the same
        // real-world history. If their totals ever diverge, a migration was
        // interrupted or a row was added on one side only — surface it on the
        // screen instead of waiting for the client to notice a blank or
        // doubled ledger.
        $previousReconcile = null;
        if (ModuleAccess::gulfOnly($agencyId)) {
            $legacyRows = StartingBalance::query()
                ->where('agency_id', $agencyId)
                ->select('agent_id', 'date', 'amount')
                ->get();

            $ledgerRows = AgentPreviousPayment::query()
                ->where('agency_id', $agencyId)
                ->select('agent_id', 'date', 'amount')
                ->get();

            if ($legacyRows->isNotEmpty() || $ledgerRows->isNotEmpty()) {
                $key = fn ($r) => ((int) $r->agent_id).'|'
                    .\Illuminate\Support\Carbon::parse((string) $r->date)->toDateString().'|'
                    .number_format((float) $r->amount, 2, '.', '');

                $legacySet = $legacyRows->mapWithKeys(fn ($r) => [$key($r) => true])->all();
                $ledgerSet = $ledgerRows->mapWithKeys(fn ($r) => [$key($r) => true])->all();

                $previousReconcile = [
                    'legacy_count'  => $legacyRows->count(),
                    'ledger_count'  => $ledgerRows->count(),
                    'legacy_total'  => (float) $legacyRows->sum('amount'),
                    'ledger_total'  => (float) $ledgerRows->sum('amount'),
                    'missing'       => count(array_diff_key($legacySet, $ledgerSet)),
                    'orphaned'      => count(array_diff_key($ledgerSet, $legacySet)),
                ];
                // Card 6b114705: `orphaned` is NOT a fault condition and must
                // not gate this. starting_balances is a hand-typed opening
                // position covering 2024-05-10..2024-10-25 for 69 agents; the
                // ledger is the full transaction history. Every ledger row the
                // opening position never described counts as "orphaned", so
                // including it here made the banner fire forever.
                //
                // `missing` IS a fault condition: a legacy opening balance with
                // no counterpart in the live ledger means money that was
                // recorded once and is now not on the books. That is the only
                // thing worth waking anyone up for.
                //
                // Totals are deliberately not compared either: the two sides
                // describe different periods, so unequal totals are expected.
                $previousReconcile['ok'] = $previousReconcile['missing'] === 0;
            }
        }

        // ---- Tab 5: Report (per-agent ledger, new formula) ----
        $reportRows = $this->buildReportRows($agents, $converter, $agentId);

        $totals = [
            'commission'     => $reportRows->sum('commission'),
            'cash_advance'   => $reportRows->sum('cash_advance'),
            'backout_repat'  => $reportRows->sum('backout_repat'),
            'receivable'     => $reportRows->sum('receivable'),
            'return_payment' => $reportRows->sum('return_payment'),
            'payments'       => $reportRows->sum('payments'),
            'balance'        => $reportRows->sum('balance'),
        ];

        // ---- Tab totals (card 6b056f91, Cyd 2026-11-24) ----
        // Cyd wants the total amount visible on each data tab without scrolling
        // to the footer of a long table. One source of truth: every tab total is
        // the sum of the rows that tab actually shows, converted to PHP with the
        // same CurrencyConverter the rows use. No view may sum money — the two
        // sums that used to live in blades (_deductions tfoot, and the Return
        // Payment badge/footer which already read a controller variable) read
        // from here now.
        //
        // The totals follow the Agent filter because they sum the already-filtered
        // collections. Commission/released/return/payments sums mirror exactly
        // what the existing footers did (gross `amount`, not netAmount()).
        $phpTotal = fn ($collection, string $column = 'amount') => $collection->sum(
            fn ($row) => $converter->toPhp((float) $row->{$column}, (string) ($row->currency ?: 'PHP'))
        );

        $tabTotals = [
            'commission'          => $phpTotal($commissionItems),
            'released_commission' => $releasedCommissionTotal,
            'cash_advance'        => $phpTotal($cashAdvanceItems),
            // Receivable module amounts are PHP only (no currency column).
            'receivables'         => (float) $receivableItems->sum(fn ($r) => (float) $r->amount),
            'return_payment'      => $returnPaymentTotal,
            // AgentDeduction amounts are PHP only.
            'deductions'          => (float) $deductions->sum(fn ($d) => (float) $d->amount),
            'payments'            => $phpTotal($payments, 'payment'),
            'previous_payments'   => $previousPaymentsTotal,
        ];

        return view('agent_report.index', compact(
            'tab',
            'agents',
            'agentId',
            'commissionItems',
            'releasedCommissionItems',
            'releasedCommissionTotal',
            'commissionPaymentsForTab',
            'cashAdvanceItems',
            'receivableItems',
            'returnPaymentItems',
            'returnPaymentTotal',
            'payments',
            'previousPayments',
            'previousPaymentsTotal',
            'previousPaymentArchive',
            'previousPaymentArchiveTotal',
            'previousPaymentArchiveKinds',
            'deductions',
            'startingBalances',
            'previousReconcile',
            'reportRows',
            'totals',
            'converter'
        ) + [
            // Card 6b056b38: the Previous Payment tab is gulf-gated IN THE VIEW,
            // so the view needs the id. Passing it explicitly rather than reading
            // auth() inside the template (Bitoy fix, 2026-11-24 12:32 — the first
            // attempt used a variable index() never passed, which 500'd
            // /agents-report for a logged-in Gulf admin).
            'agencyId' => $agencyId,
            // Card 6b056f91: per-tab totals for the sticky summary lines.
            'tabTotals' => $tabTotals,
            'canManageDeductions' => $this->canManageDeductions(),
            'canManagePayments'   => $this->canManagePayments(),
            // Cyd 2026-11-01 (card 124): only Admin may delete Deduction/Payment rows.
            'canDeleteTransactions' => in_array((string) auth()->user()->user_type, ['super_admin', 'admin'], true),
            // Card 6afb09e9: the Receivables tab links out to receivable.show.
            // That route has its own agency + branch guards and would 404 on a
            // row this user cannot see, so the link is offered only to the
            // roles that already see every row on this screen.
            'canViewReceivable' => auth()->user()->seesAllAccountingData(),
        ]);
    }

    /**
     * (Cyd 2026-09-26) Admin (super_admin/admin) and Accounting (billing) may
     * create Deduction transactions; everyone else gets the tab without the
     * create/bulk buttons and a 403 on the create/store/bulk routes.
     *
     * (Josh @ LANDAS 2026-10-23) "wala xa sa admin side, meron sa accounting" —
     * the buttons were hidden for plain Admin accounts. Admin is now included
     * on purpose, alongside the privileged accounts (Mae, Evelyn, Angel) that
     * Cyd listed on 2026-09-28.
     */
    private function canManageDeductions(): bool
    {
        $user = auth()->user();

        if (! $user) {
            return false;
        }

        return $user->isPrivileged()
            || in_array((string) $user->user_type, ['super_admin', 'admin', 'billing'], true);
    }

    // ------------------------------------------------------------------
    // Tab 3: Deductions & Paid
    // ------------------------------------------------------------------

    public function deductionCreate(): View
    {
        abort_unless($this->canManageDeductions(), 403, 'Only Admin and Accounting can create deduction transactions.');

        [$agents, $applicants] = $this->agentApplicantLists();

        return view('agent_report.deduction_create', [
            'agents'     => $agents,
            'applicants' => $applicants,
        ]);
    }

    public function deductionStore(Request $request): RedirectResponse
    {
        abort_unless($this->canManageDeductions(), 403, 'Only Admin and Accounting can create deduction transactions.');

        $agencyId = auth()->user()->agency_id;

        $validated = $request->validate([
            'date'         => ['required', 'date'],
            'agent_id'     => ['required', 'integer', 'exists:agents,id'],
            'applicant_id' => ['nullable', 'integer', 'exists:applicants,id'],
            // Cyd 2026-12-18: a deduction may be encoded with amount 0.
            'amount'       => ['required', 'numeric', 'min:0'],
            'particular'   => ['nullable', 'string'],
        ]);

        $agent = Agent::where('agency_id', $agencyId)->findOrFail($validated['agent_id']);
        $this->authorizeAgentBranch($agent);

        if (! empty($validated['applicant_id'])) {
            $applicant = Applicant::where('agency_id', $agencyId)->find($validated['applicant_id']);
            if (! $applicant || $applicant->agent_id !== $agent->id) {
                return back()->withErrors(['applicant_id' => 'Applicant must belong to the selected agent.'])->withInput();
            }
        }

        $validated['agency_id'] = $agencyId;
        $validated['user_id']   = auth()->id();
        $validated['account']   = AgentDeduction::ACCOUNT_DEDUCTION; // deductions only (Paid no longer available)

        AgentDeduction::create($validated);

        return redirect()->route('agent_report.index', ['tab' => 'deductions'])
            ->with('success', "{$validated['account']} entry saved.");
    }

    /**
     * Edit an existing deduction transaction (card 6af170f5, Josh 2026-11-11:
     * "place review on the transaction for Admin and Accounting Access only so
     * they can edit").
     *
     * Reuses canManageDeductions() — the same Admin / Accounting / privileged
     * gate that already governs creating a deduction, so the person fixing a
     * bad particular is the same class of user who could have encoded it.
     * Branch users still cannot cross their branch boundary.
     */
    public function deductionEdit(AgentDeduction $agentDeduction): View
    {
        abort_unless($this->canManageDeductions(), 403, 'Only Admin and Accounting can edit deduction transactions.');

        $this->authorizeAgency((int) $agentDeduction->agency_id);
        $this->authorizeAgentBranch($agentDeduction->agent);

        [$agents, $applicants] = $this->agentApplicantLists();

        return view('agent_report.deduction_edit', [
            'deduction'  => $agentDeduction->load(['agent', 'applicant', 'encoder']),
            'agents'     => $agents,
            'applicants' => $applicants,
        ]);
    }

    /**
     * Persist an edit to a deduction transaction (card 6af170f5).
     */
    public function deductionUpdate(Request $request, AgentDeduction $agentDeduction): RedirectResponse
    {
        abort_unless($this->canManageDeductions(), 403, 'Only Admin and Accounting can edit deduction transactions.');

        $this->authorizeAgency((int) $agentDeduction->agency_id);
        $this->authorizeAgentBranch($agentDeduction->agent);

        $agencyId = auth()->user()->agency_id;

        $validated = $request->validate([
            'date'       => ['required', 'date'],
            // Cyd 2026-12-18: a deduction may be encoded with amount 0.
            'amount'     => ['required', 'numeric', 'min:0'],
            'particular' => ['nullable', 'string', 'max:2000'],
        ]);

        // Only the fields Accounting/Admin are expected to correct. The agent,
        // applicant and account stay as encoded — changing ownership of a
        // posted transaction is a different, riskier operation.
        $agentDeduction->fill([
            'date'       => $validated['date'],
            'amount'     => $validated['amount'],
            'particular' => $validated['particular'] ?? null,
        ]);
        $agentDeduction->save();

        return redirect()->route('agent_report.index', ['tab' => 'deductions'])
            ->with('success', 'Deduction transaction updated.');
    }

    /**
     * Bulk upload page for Deductions (Cyd 2026-10-23): one CSV row = one
     * deduction transaction (Date, Agent, Applicant, Amount, Particular).
     */
    public function deductionBulkUpload(): View
    {
        abort_unless($this->canManageDeductions(), 403, 'Only Admin and Accounting can create deduction transactions.');

        return view('agent_report.deduction_bulk');
    }

    /**
     * CSV template for the deduction bulk upload.
     */
    public function deductionBulkTemplate()
    {
        $headers = ['Date', agent_header('Agent'), 'Applicant', 'Amount', 'Particular/Description'];
        $today = now()->toDateString();
        $sample = [
            [$today, 'Juan Dela Cruz', 'Maria Dela Cruz', '1500.00', 'Cash advance balance deduction'],
            [$today, 'Juan Dela Cruz', '', '250.00', 'Uniform deduction'],
        ];

        return response()->streamDownload(function () use ($headers, $sample) {
            $out = fopen('php://output', 'w');
            fputcsv($out, $headers);
            foreach ($sample as $row) {
                fputcsv($out, $row);
            }
            fclose($out);
        }, 'deductions-template.csv', ['Content-Type' => 'text/csv']);
    }

    /**
     * Import the deduction CSV. All-or-nothing: every row is validated first and
     * nothing is saved when any row has a problem (same contract as the expense
     * bulk upload, so a half-imported sheet can never happen).
     */
    public function deductionBulkImport(Request $request): RedirectResponse
    {
        abort_unless($this->canManageDeductions(), 403, 'Only Admin and Accounting can create deduction transactions.');

        $agencyId = auth()->user()->agency_id;

        $request->validate([
            'csv_file' => ['required', 'file', 'mimes:csv,txt', 'max:5120'],
        ]);

        $rows = $this->parseDeductionCsv($request->file('csv_file')->getRealPath());
        if (is_string($rows)) {
            return back()->withErrors(['csv_file' => $rows]);
        }

        $norm = fn ($v) => mb_strtolower(preg_replace('/\s+/', ' ', trim((string) $v)));

        $agentByName = [];
        $allAgentNames = [];
        foreach ($this->scopeAgentsByBranch(Agent::where('agency_id', $agencyId))->get(['id', 'branch_id', 'name']) as $agent) {
            $agentByName[$norm($agent->name)][] = $agent;
            // Display spellings, for the "closest matches" hint on an unknown
            // name. Deduped because one agent can own several aliases.
            $allAgentNames[$agent->name] = $agent->name;
        }

        $applicantByAgent = [];
        foreach (Applicant::where('agency_id', $agencyId)->get(['id', 'agent_id', 'first_name', 'middle_name', 'last_name', 'suffix']) as $applicant) {
            $applicantByAgent[(int) $applicant->agent_id][$norm($applicant->full_name)] = $applicant;
            $applicantByAgent[(int) $applicant->agent_id][$norm($applicant->last_name . ', ' . $applicant->first_name)] = $applicant;
        }

        $errors = [];
        $validatedRows = [];

        foreach ($rows as $row) {
            $line = $row['line'];
            $d = $row['data'];
            $rowErrors = [];

            // A malformed row (too many cells) is explained by the parser and
            // reported on its own: the per-column messages below would all be
            // pointing at values that merely shifted by one (card 6b0ee711).
            if (! empty($d['__width_error'])) {
                $errors[$line] = [$d['__width_error']];

                continue;
            }

            // ---- Date (blank = today) ----
            $date = now()->toDateString();
            $dateRaw = trim((string) ($d['date'] ?? ''));
            if ($dateRaw !== '') {
                $ts = strtotime($dateRaw);
                if ($ts === false) {
                    $rowErrors[] = "Date \"{$dateRaw}\" could not be read. Use YYYY-MM-DD (2026-11-17) or DD/MM/YYYY (17/11/2026).";
                } else {
                    $date = date('Y-m-d', $ts);
                }
            }

            // ---- Agent (required, must belong to the agency/branch) ----
            $agent = null;
            $agentRaw = trim((string) ($d['agent'] ?? ''));
            if ($agentRaw === '') {
                $rowErrors[] = 'Agent is empty. Put the agent name in the Agent column, exactly as it appears in Settings → Agents.';
            } else {
                $matches = $agentByName[$norm($agentRaw)] ?? [];
                if (count($matches) === 0) {
                    $nearest = $this->nearestAgentNames($agentRaw, array_values($allAgentNames));
                    $hint = $nearest
                        ? ' Closest matches: "' . implode('", "', $nearest) . '".'
                        : '';
                    $rowErrors[] = "No agent named \"{$agentRaw}\" in this agency.{$hint} Use the exact name from Settings → Agents.";
                } elseif (count($matches) > 1) {
                    $names = array_map(fn ($a) => $a->name, $matches);
                    $rowErrors[] = "Agent \"{$agentRaw}\" matches " . count($matches)
                        . ' agents: "' . implode('", "', array_slice($names, 0, 3))
                        . '". Use the full name so only one matches.';
                } else {
                    $agent = $matches[0];
                }
            }

            // ---- Applicant (optional, must belong to the chosen agent) ----
            $applicant = null;
            $applicantRaw = trim((string) ($d['applicant'] ?? ''));
            if ($applicantRaw !== '' && $agent) {
                $applicant = $applicantByAgent[(int) $agent->id][$norm($applicantRaw)] ?? null;
                if (! $applicant) {
                    $rowErrors[] = "Applicant \"{$applicantRaw}\" is not registered under agent \"{$agent->name}\". Check the spelling, or confirm the applicant belongs to this agent.";
                }
            } elseif ($applicantRaw !== '' && ! $agent) {
                $rowErrors[] = 'Applicant is filled in but Agent is not valid, so the applicant cannot be checked. Fix the Agent column first.';
            }

            // ---- Amount (required, > 0) ----
            $amountRaw = trim((string) ($d['amount'] ?? ''));
            $amountClean = str_replace([',', '₱', ' '], '', $amountRaw);
            $amount = null;
            if ($amountClean === '') {
                $rowErrors[] = 'Amount is empty. Enter the deduction amount, for example 50000 or 50,000.00.';
            } elseif (! is_numeric($amountClean)) {
                $rowErrors[] = "Amount \"{$amountRaw}\" is not a number. Enter digits only, e.g. 50000 or 50,000.00. Remove any currency word or stray comma.";
            } elseif ((float) $amountClean <= 0) {
                $rowErrors[] = "Amount \"{$amountRaw}\" must be greater than zero. Use 0 only where this uploader accepts zero.";
            } else {
                $amount = round((float) $amountClean, 2);
            }

            $particular = trim((string) ($d['particular'] ?? '')) ?: null;

            // No duplicate gate on deduction uploads (Cyd 2026-11-06): rows that
            // merely look alike — same agent, date, amount and description — are
            // legitimate entries and must import.

            if ($rowErrors) {
                $errors[$line] = $rowErrors;
                continue;
            }

            $validatedRows[] = [
                'agency_id'    => $agencyId,
                'user_id'      => auth()->id(),
                'agent_id'     => $agent->id,
                'applicant_id' => $applicant?->id,
                'date'         => $date,
                'account'      => AgentDeduction::ACCOUNT_DEDUCTION,
                'amount'       => $amount,
                'particular'   => $particular,
            ];
        }

        if (! empty($errors)) {
            return back()->withErrors(['csv_file' => 'No rows were imported — ' . count($errors) . ' row(s) need fixing.'])
                ->with('bulk_errors', $errors)
                ->withInput();
        }

        $saved = 0;
        DB::transaction(function () use ($validatedRows, &$saved) {
            foreach ($validatedRows as $row) {
                AgentDeduction::create($row);
                $saved++;
            }
        });

        // Saving fewer rows than were validated would be a silent partial
        // import; report it instead of a green success (card 6b0ee711).
        if ($saved < count($validatedRows)) {
            return back()->withErrors(['csv_file' => "Only {$saved} of " . count($validatedRows)
                . ' deduction rows were saved. Report this before uploading again.'])
                ->withInput();
        }

        return redirect()->route('agent_report.index', ['tab' => 'deductions'])
            ->with('success', 'Imported ' . count($validatedRows) . ' deduction transaction(s).');
    }

    /**
     * Parse the deduction CSV into [{line, data}] with normalized header keys.
     * Accepts comma/semicolon/tab separators, BOM/UTF-16 (Excel), and any column
     * order — the header row is matched by name.
     */
    /**
     * Normalises a CSV header cell for alias lookup.
     *
     * Lowercases, collapses whitespace, and — the reason this exists (card
     * 6af170f5) — strips the spaces people put around separators, so
     * "PARTICULAR / DESCRIPTION" (the client's own template header) reduces to
     * "particular/description" and matches the alias instead of being read as
     * an unknown column and losing every row's text.
     */
    private function normaliseHeaderKey(string $header): string
    {
        $key = mb_strtolower(preg_replace('/\s+/', ' ', trim($header)));

        // "particular / description" -> "particular/description"
        $key = preg_replace('/\s*([\/\\|])\s*/', '$1', $key);

        return (string) $key;
    }

    /**
     * Up to three real names closest to what the user typed, for the
     * "no such agent" message. Card 6b0ee711: a rejection that names no
     * candidate leaves the user guessing at a spelling.
     *
     * Ranking: a name containing the typed text (or vice versa) first, then
     * ascending Levenshtein, then alphabetical so the output is stable.
     *
     * @param  array<string, mixed>  $byName  keys are already normalised names
     * @return list<string>  the display spellings, not the normalised keys
     */
    private function nearestAgentNames(string $needle, array $canonicalNames, int $limit = 3): array
    {
        $needle = mb_strtolower(trim($needle));
        if ($needle === '' || empty($canonicalNames)) {
            return [];
        }

        $scored = [];
        foreach ($canonicalNames as $name) {
            $lower = mb_strtolower($name);
            $contains = (str_contains($lower, $needle) || str_contains($needle, $lower)) ? 0 : 1;
            $scored[] = [$contains, levenshtein($needle, $lower), $lower, $name];
        }

        usort($scored, fn ($a, $b) => [$a[0], $a[1], $a[2]] <=> [$b[0], $b[1], $b[2]]);

        $out = [];
        foreach ($scored as $row) {
            if (count($out) >= $limit) {
                break;
            }
            $out[] = $row[3];
        }

        return $out;
    }

    private function parseDeductionCsv(string $path)
    {
        $raw = @file_get_contents($path);
        if ($raw === false) {
            return 'Could not read the uploaded file.';
        }

        if (str_starts_with($raw, "\xFF\xFE")) {
            $raw = mb_convert_encoding(substr($raw, 2), 'UTF-8', 'UTF-16LE');
        } elseif (str_starts_with($raw, "\xFE\xFF")) {
            $raw = mb_convert_encoding(substr($raw, 2), 'UTF-8', 'UTF-16BE');
        } elseif (str_starts_with($raw, "\xEF\xBB\xBF")) {
            $raw = substr($raw, 3);
        }
        if ($raw !== '' && ! mb_check_encoding($raw, 'UTF-8')) {
            $raw = mb_convert_encoding($raw, 'UTF-8', 'Windows-1252');
        }
        if (trim($raw) === '') {
            return 'The file is empty.';
        }

        $raw = str_replace(["\r\n", "\r"], "\n", $raw);

        $aliases = [
            'date'         => 'date',
            'transaction date' => 'date',
            'agent'        => 'agent',
            'agent name'   => 'agent',
            'applicant'    => 'applicant',
            'applicant name' => 'applicant',
            'amount'       => 'amount',
            'particular'   => 'particular',
            'particular/description' => 'particular',
            'description'  => 'particular',
            'particulars'  => 'particular',
            'remarks'      => 'particular',
            'remark'       => 'particular',
            'notes'        => 'particular',
            'note'         => 'particular',
            'reason'       => 'particular',
            'narration'    => 'particular',
            'details'      => 'particular',
            'detail'       => 'particular',
            'purpose'      => 'particular',
        ];

        $parse = function (string $delimiter) use ($raw, $aliases) {
            $handle = fopen('php://temp', 'r+');
            fwrite($handle, $raw);
            rewind($handle);

            $parsed = [];
            while (($cells = fgetcsv($handle, 0, $delimiter)) !== false) {
                $parsed[] = $cells;
            }
            fclose($handle);

            if (empty($parsed)) {
                return 'The file has no readable rows.';
            }

            $headerIndex = null;
            $fieldByIndex = [];
            $unmapped = [];
            foreach (array_slice($parsed, 0, 30, true) as $i => $cells) {
                if (empty(array_filter(array_map('trim', $cells), fn ($c) => $c !== ''))) {
                    continue;
                }
                $candidate = [];
                foreach ($cells as $idx => $header) {
                    $key = $this->normaliseHeaderKey((string) $header);
                    $field = $aliases[$key] ?? null;
                    if ($field && ! in_array($field, $candidate, true)) {
                        $candidate[$idx] = $field;
                    }
                }
                if (in_array('agent', $candidate, true) && in_array('amount', $candidate, true)) {
                    $headerIndex = $i;
                    $fieldByIndex = $candidate;
                    // Columns that look like the description but are not mapped:
                    // importing them would silently store every row with a blank
                    // particular (the 2026-11-07 data loss).
                    foreach ($cells as $idx => $header) {
                        if (isset($candidate[$idx])) {
                            continue;
                        }
                        $key = $this->normaliseHeaderKey((string) $header);
                        // A blank header cell is NOT an unrecognised column.
                        // Excel adds a trailing comma freely, and reporting it
                        // told users their correct header was wrong — the
                        // "recognise:  ." message with nothing named
                        // (card 6b0ee711).
                        if ($key === '') {
                            continue;
                        }
                        if (preg_match('/particular|descri|remark|note|reason|narrat|deta?il|purpose|comment|memo|explanation|justificat|salary/', $key)) {
                            $unmapped[] = trim((string) $header);
                            continue;
                        }
                        // A free-text column sitting where the description usually
                        // lives (4th/5th) is almost certainly meant to be one.
                        if ($idx >= 3 && ! preg_match('/^(branch|country|position|currency|status|ref|reference|date|agent|applicant|amount|#)/', $key)) {
                            $unmapped[] = trim((string) $header);
                        }
                    }
                    break;
                }
            }

            if (! empty($unmapped)) {
                return 'The file has a column this uploader does not recognise: '
                    . implode(', ', array_unique($unmapped))
                    . '. Rename it to Particular/Description so the text is not lost.';
            }

            if ($headerIndex === null) {
                return 'No header row found. The first row must name the columns: Date, Agent, Applicant, Amount, Particular/Description.';
            }

            $rows = [];
            $lineNo = $headerIndex + 1;
            foreach (array_slice($parsed, $headerIndex + 1, null, true) as $i => $cells) {
                $lineNo = $i + 1;
                if (empty(array_filter(array_map('trim', $cells), fn ($c) => $c !== ''))) {
                    continue;
                }
                $data = [];
                foreach ($fieldByIndex as $idx => $field) {
                    $data[$field] = $cells[$idx] ?? '';
                }

                // A row with more cells than the header almost always means an
                // unquoted comma inside a name, which shifts every value one
                // column right and makes the amount read as a person's surname.
                // Say that, instead of letting the shifted value fail below
                // with a message about the wrong column (card 6b0ee711).
                $headerWidth = count($parsed[$headerIndex]);
                if (count($cells) > $headerWidth) {
                    $data['__width_error'] = 'Row has ' . count($cells)
                        . ' columns but the header has ' . $headerWidth
                        . '. This usually means a name contains an unquoted comma, '
                        . 'for example "BENOLIRAO, ROSEMARIE". Put the whole name in quotes.';
                }

                $rows[] = ['line' => $lineNo, 'data' => $data];
            }

            if (empty($rows)) {
                return 'The file has no data rows — add at least one deduction below the header.';
            }

            if (count($rows) > 2000) {
                return 'The file has too many rows (' . count($rows) . '). Split it into batches of 2000 or fewer.';
            }

            return $rows;
        };

        $lastError = null;
        foreach ([',', ';', "\t"] as $delimiter) {
            $result = $parse($delimiter);
            if (is_array($result)) {
                return $result;
            }
            // A recognised header with an unrecognised description column is a
            // real, actionable error — do not let a later delimiter pass
            // overwrite it with a vaguer message.
            if (str_contains((string) $result, 'does not recognise')) {
                return $result;
            }
            $lastError = $result;
        }

        return $lastError ?? 'Could not read the file.';
    }

    // ------------------------------------------------------------------
    // Tab 2: Payments — bulk upload (Cyd 2026-11-01)
    // ------------------------------------------------------------------

    /**
     * Bulk upload page for Payments: one CSV row = the payment amount recorded
     * on an existing Expenses & Payments line (matched by Ref# + Applicant /
     * Particular). Payments are only ever applied to transactions that already
     * exist — this does not create expense requests.
     */
    public function paymentBulkUpload(): View
    {
        abort_unless($this->canManagePayments(), 403, 'Only Admin and Accounting can record payments.');

        return view('agent_report.payment_bulk');
    }

    /**
     * CSV template for the payment bulk upload.
     */
    public function paymentBulkTemplate()
    {
        // Josh 2026-11-02 (card 124): the Ref# column is gone — a row is
        // identified by the transaction *Date* instead.
        $headers = ['Date', 'Applicant', agent_header('Agent'), 'Currency', 'Payment', 'Particular'];
        $sample = [
            [now()->toDateString(), 'Dela Cruz, Maria', 'Juan Dela Cruz', 'PHP', '1500.00', 'FTW Commission'],
            [now()->toDateString(), '', '', 'PHP', '250.00', ''],
        ];

        return response()->streamDownload(function () use ($headers, $sample) {
            $out = fopen('php://output', 'w');
            fputcsv($out, $headers);
            foreach ($sample as $row) {
                fputcsv($out, $row);
            }
            fclose($out);
        }, 'payments-template.csv', ['Content-Type' => 'text/csv']);
    }

    /**
     * Apply the payment CSV. All-or-nothing: every row is validated first, and a
     * single bad row leaves every transaction untouched.
     */
    public function paymentBulkImport(Request $request): RedirectResponse
    {
        abort_unless($this->canManagePayments(), 403, 'Only Admin and Accounting can record payments.');

        $agencyId = (int) auth()->user()->agency_id;

        $request->validate([
            'csv_file' => ['required', 'file', 'mimes:csv,txt', 'max:5120'],
        ]);

        $rows = $this->parsePaymentCsv($request->file('csv_file')->getRealPath());
        if (is_string($rows)) {
            return back()->withErrors(['csv_file' => $rows]);
        }

        $norm = fn ($v) => mb_strtolower(preg_replace('/\s+/', ' ', trim((string) $v)));

        // Transactions indexed by Ref# and by Date (agency scoped). Date is the
        // primary key of the template; Ref# is still accepted for old files.
        $requestsByRef = [];
        $requestsByDate = [];
        foreach (ExpenseRequest::where('agency_id', $agencyId)
                     ->with(['items.applicant', 'items.agent', 'items.account'])
                     ->get() as $expenseRequest) {
            $ref = $norm($expenseRequest->reference_no);
            if ($ref !== '') {
                $requestsByRef[$ref][] = $expenseRequest;
            }
            $day = optional($expenseRequest->date)->toDateString();
            if ($day) {
                $requestsByDate[$day][] = $expenseRequest;
            }
        }

        $errors = [];
        $updates = [];   // item_id => ['payment' => x, 'label' => '...']
        $touched = [];   // item_id => csv line (duplicate-row guard)

        foreach ($rows as $row) {
            $line = $row['line'];
            $d = $row['data'];
            $rowErrors = [];

            // Too many cells: the parser explained why; do not let the shifted
            // values below produce misleading per-column messages.
            if (! empty($d['__width_error'])) {
                $errors[$line] = [$d['__width_error']];

                continue;
            }

            $dateMatchesNothing = false;

            $refRaw = trim((string) ($d['ref'] ?? ''));
            $dateRaw = trim((string) ($d['date'] ?? ''));
            $expenseRequest = null;
            $candidateRequests = [];
            $dateKey = null;

            if ($dateRaw !== '') {
                $dateKey = $this->parsePaymentCsvDate($dateRaw);
                if (! $dateKey) {
                    $rowErrors[] = "Date \"{$dateRaw}\" could not be read. Use YYYY-MM-DD (2026-11-17) or DD/MM/YYYY (17/11/2026).";
                } else {
                    $candidateRequests = $requestsByDate[$dateKey] ?? [];
                    // Cyd 2026-11-14: the payment date on the sheet does not have
                    // to exist as a transaction date. Instead of rejecting the row,
                    // fall back to matching on Applicant / Agent / Particular /
                    // Currency alone when exactly one line in the agency fits.
                    if (count($candidateRequests) === 0) {
                        $dateMatchesNothing = true;
                    }
                }
            } elseif ($refRaw !== '') {
                // Legacy template (Ref# column) — still accepted.
                $candidateRequests = $requestsByRef[$norm($refRaw)] ?? [];
                if (count($candidateRequests) === 0) {
                    $rowErrors[] = "No expense request with Ref# '{$refRaw}' was found.";
                }
            } else {
                $rowErrors[] = 'Date is empty. Enter the transaction date, e.g. 2026-11-17 or 17/11/2026.';
            }

            if (count($candidateRequests) === 1) {
                $expenseRequest = $candidateRequests[0];
            }

            // ---- Payment amount (required, >= 0) ----
            $paymentRaw = str_replace([',', '₱', '$', ' '], '', trim((string) ($d['payment'] ?? '')));
            $payment = null;
            if ($paymentRaw === '') {
                $rowErrors[] = 'Payment is empty. Enter the amount, e.g. 5000 or 5,000.00 (use 0 if the amount is zero).';
            } elseif (! is_numeric($paymentRaw)) {
                $rowErrors[] = "Payment \"{$paymentRaw}\" is not a number. Enter digits only, e.g. 5000 or 5,000.00. Remove any currency word or stray comma.";
            } elseif ((float) $paymentRaw < 0) {
                $rowErrors[] = 'Payment cannot be negative.';
            } else {
                $payment = round((float) $paymentRaw, 2);
            }

            $currency = strtoupper(trim((string) ($d['currency'] ?? '')));
            $applicantRaw = trim((string) ($d['applicant'] ?? ''));
            $agentRaw = trim((string) ($d['agent'] ?? ''));
            $particularRaw = trim((string) ($d['particular'] ?? ''));

            $item = null;
            if (! $candidateRequests && $dateMatchesNothing) {
                // The sheet's date has no transaction. Match on the named columns
                // across the agency instead — the encoder is recording a payment
                // that landed on a different day than the transaction.
                //
                // This is filtered in SQL, not in PHP: Gulf has 23k+ lines, and
                // hydrating all of them per row blew the request up with a 500.
                $q = ExpenseRequestItem::query()
                    ->whereHas('expenseRequest', fn ($er) => $er->where('agency_id', $agencyId))
                    ->with(['expenseRequest', 'applicant', 'agent', 'account']);

                if ($agentRaw !== '') {
                    $q->whereHas('agent', fn ($a) => $a->whereRaw('LOWER(TRIM(name)) = ?', [$norm($agentRaw)]));
                }
                if ($particularRaw !== '') {
                    $q->whereRaw('LOWER(TRIM(COALESCE(particular, \'\'))) = ?', [$norm($particularRaw)]);
                }
                if ($currency !== '') {
                    $q->whereRaw('UPPER(TRIM(COALESCE(currency, \'\'))) = ?', [$currency]);
                }
                if ($applicantRaw !== '') {
                    $q->whereHas('applicant', function ($ap) use ($norm, $applicantRaw) {
                        $ap->whereRaw("LOWER(TRIM(CONCAT(COALESCE(first_name,''), ' ', COALESCE(middle_name,''), ' ', COALESCE(last_name,''), ' ', COALESCE(suffix,'')))) = ?", [$norm($applicantRaw)])
                           ->orWhereRaw("LOWER(TRIM(CONCAT(COALESCE(first_name,''), ' ', COALESCE(last_name,'')))) = ?", [$norm($applicantRaw)])
                           ->orWhereRaw("LOWER(TRIM(CONCAT(COALESCE(last_name,''), ', ', COALESCE(first_name,'')))) = ?", [$norm($applicantRaw)]);
                    });
                }

                // Cap the work: enough to prove ambiguity, never the whole agency.
                $hits = $q->limit(50)->get();

                if ($hits->count() === 1) {
                    $item = $hits->first();
                    $expenseRequest = $item->expenseRequest;
                    $candidateRequests = [$expenseRequest];
                } elseif ($hits->count() === 0) {
                    $rowErrors[] = 'No transaction dated ' . Carbon::parse($dateKey)->format('M d, Y')
                        . ' was found, and no line anywhere in the agency matches the given Applicant / Agent / Particular / Currency.';
                } else {
                    $label = function ($it) {
                        $who = $it->applicant ? ($it->applicant->full_name ?? '') : 'no applicant';

                        return ($it->expenseRequest->reference_no ?? '#' . $it->id)
                            . ' · ' . ($it->expenseRequest->date ? Carbon::parse($it->expenseRequest->date)->format('M d, Y') : 'no date')
                            . ' · ' . $who
                            . ' · ' . ($it->agent->name ?? 'no agent')
                            . ' · ' . ($it->currency ?: 'PHP') . ' ' . number_format((float) $it->amount, 2);
                    };
                    $rowErrors[] = $hits->count() . ' line(s) elsewhere in the agency match the given columns, but the payment date is on none of them — add the Particular to pick one. Lines: '
                        . $hits->take(5)->map($label)->implode(' | ');
                }
            }

            // $item is already resolved when the date fallback above matched an
            // exact line; re-scoring that transaction's other lines could reject a
            // row we already proved correct.
            if ($candidateRequests && ! $item) {
                $candidates = collect($candidateRequests)
                    ->flatMap(fn ($er) => $er->items)
                    ->values();

                // Josh 2026-11-02: a hard AND-filter rejected a row the moment one
                // column differed (blank Applicant on office-charged lines, a
                // Particular typed slightly differently) and never said which lines
                // the date actually had. Every line is now scored on the columns the
                // sheet fills in, and the clear best score wins.
                $applicantMatches = function ($it) use ($norm, $applicantRaw) {
                    if ($applicantRaw === '' || ! $it->applicant) {
                        return false;
                    }
                    $lastFirst = ($it->applicant->last_name ?? '') . ', ' . ($it->applicant->first_name ?? '');

                    return $norm($it->applicant->full_name ?? '') === $norm($applicantRaw)
                        || $norm($lastFirst) === $norm($applicantRaw);
                };

                $scored = $candidates->map(function ($it) use (
                    $norm,
                    $agentRaw,
                    $particularRaw,
                    $currency,
                    $payment,
                    $applicantMatches
                ) {
                    $score = 0;
                    if ($applicantMatches($it)) {
                        $score += 100;
                    }
                    if ($agentRaw !== '' && $it->agent
                        && $norm($it->agent->name ?? '') === $norm($agentRaw)) {
                        $score += 50;
                    }
                    if ($particularRaw !== '' && $norm($it->particular ?? '') === $norm($particularRaw)) {
                        $score += 50;
                    }
                    if ($currency !== '' && strtoupper((string) $it->currency) === $currency) {
                        $score += 10;
                    }
                    if ($payment !== null && abs($payment - (float) $it->amount) < 0.01) {
                        $score += 25;
                    }

                    return ['item' => $it, 'score' => $score];
                });

                $bestScore = (int) $scored->max('score');
                $best = $scored->filter(fn ($s) => $s['score'] === $bestScore)->values();

                // A bare Currency hit (10) is not evidence — two PHP lines must never
                // be picked at random. One line on the date is always unambiguous.
                if ($candidates->count() === 1 || ($bestScore > 10 && $best->count() === 1)) {
                    $item = $best->first()['item'];
                    $expenseRequest = $item->expenseRequest ?? $expenseRequest;
                } else {
                    $given = array_values(array_filter([
                        $applicantRaw !== '' ? "Applicant '{$applicantRaw}'" : null,
                        $agentRaw !== '' ? "Agent '{$agentRaw}'" : null,
                        $particularRaw !== '' ? "Particular '{$particularRaw}'" : null,
                        $currency !== '' ? "Currency '{$currency}'" : null,
                    ]));
                    $givenText = $given ? ' (' . implode(' / ', $given) . ')' : '';

                    $label = function ($it) {
                        $who = $it->applicant
                            ? trim(($it->applicant->last_name ?? '') . ', ' . ($it->applicant->first_name ?? ''), ', ')
                            : 'no applicant';
                        $particular = trim((string) ($it->particular ?? ''));

                        return ($it->expenseRequest->reference_no ?? '#' . $it->id)
                            . ' · ' . $who
                            . ' · ' . ($it->agent->name ?? 'no agent')
                            . ' · ' . ($particular === '' ? 'no particular' : $particular)
                            . ' · ' . ($it->currency ?: 'PHP') . ' ' . number_format((float) $it->amount, 2);
                    };

                    $preview = $candidates->take(5)->map($label)->implode(' | ');
                    $more = $candidates->count() > 5 ? ' | … and ' . ($candidates->count() - 5) . ' more' : '';
                    $dateText = $dateKey
                        ? Carbon::parse($dateKey)->format('M d, Y')
                        : Carbon::parse($expenseRequest->date ?? now())->format('M d, Y');

                    if ($bestScore <= 10) {
                        // Tell the user *which* criteria failed instead of only
                        // dumping the date's lines (Josh 2026-11-08, "for fix").
                        // A wall of 20 rows does not show why the row missed.
                        $near = [];
                        if ($applicantRaw !== '') {
                            $hit = $candidates->first(fn ($it) => $it->applicant
                                && $norm(trim(($it->applicant->last_name ?? '') . ', ' . ($it->applicant->first_name ?? ''), ', ')) === $norm($applicantRaw));
                            if (! $hit) {
                                $near[] = "no line on {$dateText} has applicant '{$applicantRaw}'";
                            }
                        }
                        if ($agentRaw !== '') {
                            $hit = $candidates->first(fn ($it) => $it->agent && $norm($it->agent->name ?? '') === $norm($agentRaw));
                            if (! $hit) {
                                $near[] = "no line on {$dateText} has agent '{$agentRaw}'";
                            }
                        }
                        if ($particularRaw !== '') {
                            $hit = $candidates->first(fn ($it) => $norm($it->particular ?? '') === $norm($particularRaw));
                            if (! $hit) {
                                $near[] = "no line on {$dateText} has particular '{$particularRaw}'";
                            }
                        }
                        if ($payment !== null && ! $candidates->first(fn ($it) => abs($payment - (float) $it->amount) < 0.01)) {
                            $near[] = 'no line on ' . $dateText . ' is exactly ' . number_format($payment, 2);
                        }

                        $diagnosis = $near
                            ? ' Likely cause' . (count($near) === 1 ? '' : 's') . ': ' . implode('; ', $near) . '.'
                            : '';

                        $rowErrors[] = 'No line on the ' . $dateText . ' transaction matches' . $givenText . '.' . $diagnosis
                            . ' That date has ' . $candidates->count() . ' line(s): ' . $preview . $more;
                    } else {
                        $rowErrors[] = $best->count() . ' line(s) match' . $givenText
                            . ' equally — add the Applicant or Particular to pick one. Lines: ' . $preview . $more;
                    }
                }
            }

            if ($item && $this->ledgerBranchLocked()) {
                $agentBranch = $item->agent?->branch_id;
                if ($agentBranch !== null && (int) $agentBranch !== (int) auth()->user()->branch_id) {
                    $rowErrors[] = 'You can only record payments for agents in your own branch.';
                }
            }

            if ($item && $payment !== null) {
                // Cyd 2026-11-14: a payment larger than the line amount is allowed.
                // Encoders overpay lines (advances, corrected amounts) and the old
                // hard block forced them to fix the system instead of recording the
                // payment. The overpayment is surfaced as a warning, not an error.
                if (isset($touched[$item->id])) {
                    $rowErrors[] = 'Line ' . $touched[$item->id] . ' already sets a payment for this same line.';
                }
            }

            if ($rowErrors) {
                $errors[$line] = $rowErrors;
                continue;
            }

            $touched[$item->id] = $line;
            $updates[$item->id] = [
                'payment' => $payment,
                'label'   => ($expenseRequest->reference_no ?? '') . ' · ' . ($item->particular ?: ($item->account?->name ?? 'line')),
            ];
        }

        if (! empty($errors)) {
            return back()->withErrors(['csv_file' => 'No payments were saved — ' . count($errors) . ' row(s) need fixing.'])
                ->with('bulk_errors', $errors)
                ->withInput();
        }

        $changed = 0;
        DB::transaction(function () use ($updates, &$changed) {
            // Card 6b056e02 AC12: an uploaded payment must appear in the
            // request's Status / Transaction History. Grouped per request.
            $log = app(TransactionEditLog::class);
            $history = [];
            $actorName = auth()->user()->name ?? auth()->user()->username ?? 'user';

            foreach ($updates as $itemId => $payload) {
                $item = ExpenseRequestItem::whereKey($itemId)->first();
                if (! $item) {
                    continue;
                }
                $old = (float) $item->payment;
                $new = (float) $payload['payment'];

                if ((string) $item->payment !== (string) $payload['payment']) {
                    $changed++;
                }

                if (abs($old - $new) >= 0.005) {
                    $request = $item->expenseRequest;
                    if ($request) {
                        $history[$request->id] ??= ['model' => $request, 'segments' => []];
                        $lineItem = $item->particular ?: ($item->applicant?->last_name
                            ? trim(($item->applicant->last_name ?? '') . ', ' . ($item->applicant->first_name ?? ''), ', ')
                            : ($item->agent?->name ?: ('#' . $item->id)));

                        $history[$request->id]['segments'][] = 'Line "' . $lineItem . '" Payment: '
                            . number_format($old, 2) . ' -> ' . number_format($new, 2);
                    }
                }

                $item->update(['payment' => $payload['payment']]);
            }

            $log->writePaymentHistory($history, $actorName);
        });

        return redirect()->route('agent_report.index', ['tab' => 'payments'])
            ->with('success', 'Payment recorded on ' . count($updates) . ' transaction line(s).'
                . ($changed !== count($updates) ? ' (' . (count($updates) - $changed) . ' already had that amount.)' : ''));
    }

    /**
     * Admin + Accounting may record payments (same gate as deductions).
     */
    private function canManagePayments(): bool
    {
        return $this->canManageDeductions();
    }

    // ------------------------------------------------------------------
    // Tab 2b: Previous Payment — Gulf only (card 6b056b38)
    // ------------------------------------------------------------------

    /**
     * Bulk upload page for Previous Payments. Gulf only, at all four gates.
     */
    public function previousPaymentBulkUpload(): View
    {
        abort_unless(ModuleAccess::gulfOnly((int) auth()->user()->agency_id), 403);
        abort_unless($this->canManagePayments(), 403, 'Only Admin and Accounting can record payments.');

        return view('agent_report.previous_payment_bulk');
    }

    /**
     * CSV template for the previous-payment upload. The first line is exactly
     * `Date,Applicant,Agent,Currency,Payment,Particular` (accepted as-is).
     */
    public function previousPaymentBulkTemplate()
    {
        abort_unless(ModuleAccess::gulfOnly((int) auth()->user()->agency_id), 403);
        abort_unless($this->canManagePayments(), 403, 'Only Admin and Accounting can record payments.');

        $headers = ['Date', 'Applicant', 'Agent', 'Currency', 'Payment', 'Particular'];
        $sample = [
            [now()->toDateString(), 'Dela Cruz, Maria', 'Juan Dela Cruz', 'PHP', '1250.00', 'Commission before go-live'],
            [now()->toDateString(), '', 'Juan Dela Cruz', 'PHP', '0.00', ''],
        ];

        return response()->streamDownload(function () use ($headers, $sample) {
            $out = fopen('php://output', 'w');
            fputcsv($out, $headers);
            foreach ($sample as $row) {
                fputcsv($out, $row);
            }
            fclose($out);
        }, 'previous-payments-template.csv', ['Content-Type' => 'text/csv']);
    }

    /**
     * Import a previous-payment CSV. All-or-nothing: every row is validated
     * first; one bad row and nothing is inserted. Rows are INSERTED, never
     * matched to an expense line. Amount 0 is valid; negative is rejected.
     */
    public function previousPaymentBulkImport(Request $request): RedirectResponse
    {
        $agencyId = (int) auth()->user()->agency_id;
        abort_unless(ModuleAccess::gulfOnly($agencyId), 403);
        abort_unless($this->canManagePayments(), 403, 'Only Admin and Accounting can record payments.');

        $request->validate([
            'csv_file' => ['required', 'file', 'mimes:csv,txt', 'max:5120'],
        ]);

        $rows = $this->parsePaymentCsv($request->file('csv_file')->getRealPath());
        if (is_string($rows)) {
            return back()->withErrors(['csv_file' => $rows]);
        }

        $norm = fn ($v) => mb_strtolower(preg_replace('/\s+/', ' ', trim((string) $v)));

        // Agents in this agency, indexed by normalised name. Names are NOT unique
        // (agency 7 has three "EMELYN PAGGAO" and two "Tristan Capulong"), so each
        // key holds every agent with that name and a duplicate is reported as
        // ambiguous instead of quietly resolving to the last one read.
        $agentsByName = [];
        $agentsById = [];
        $agentsByNameDisplay = [];
        foreach (Agent::where('agency_id', $agencyId)
                     ->when($this->ledgerBranchLocked(), fn ($q) => $this->branchLockedAgentCondition($q))
                     ->get() as $agent) {
            $agentsByName[$norm($agent->name)][] = $agent;
            $agentsById[(int) $agent->id] = $agent;
            // Display spellings for the "closest matches" hint on an unknown name.
            $agentsByNameDisplay[$agent->name] = $agent->name;
        }

        // Applicants in this agency: "First Middle Last Suffix" and "Last, First".
        $applicantsByName = [];
        foreach (Applicant::where('agency_id', $agencyId)->get() as $applicant) {
            $applicantsByName[$norm($applicant->full_name)][] = $applicant;
            $lastFirst = trim(($applicant->last_name ?? '') . ', ' . ($applicant->first_name ?? ''), ', ');
            if ($lastFirst !== '') {
                $applicantsByName[$norm($lastFirst)][] = $applicant;
            }
        }

        $errors = [];
        $inserts = [];

        foreach ($rows as $row) {
            $line = $row['line'];
            $d = $row['data'];
            $rowErrors = [];

            // ---- Date (required) ----
            $dateRaw = trim((string) ($d['date'] ?? ''));
            $date = null;
            if ($dateRaw === '') {
                $rowErrors[] = 'Date is empty. Enter the transaction date, e.g. 2026-11-17 or 17/11/2026.';
            } else {
                $date = $this->parsePaymentCsvDate($dateRaw);
                if (! $date) {
                    $rowErrors[] = "Date \"{$dateRaw}\" could not be read. Use YYYY-MM-DD (2026-11-17) or DD/MM/YYYY (17/11/2026).";
                }
            }

            // ---- Amount: required, >= 0 (0 is valid; negative is not) ----
            $paymentRaw = str_replace([',', '₱', '$', ' '], '', trim((string) ($d['payment'] ?? '')));
            $amount = null;
            if ($paymentRaw === '') {
                $rowErrors[] = 'Payment is required (use 0 if the amount is zero).';
            } elseif (! is_numeric($paymentRaw)) {
                $rowErrors[] = "Payment \"{$paymentRaw}\" is not a number. Enter digits only, e.g. 5000 or 5,000.00. Remove any currency word or stray comma.";
            } elseif ((float) $paymentRaw < 0) {
                $rowErrors[] = "Payment '{$paymentRaw}' cannot be negative.";
            } else {
                $amount = round((float) $paymentRaw, 2);
            }

            // ---- Currency: PHP or USD, default PHP ----
            $currency = strtoupper(trim((string) ($d['currency'] ?? '')));
            if ($currency === '') {
                $currency = 'PHP';
            } elseif (! in_array($currency, ['PHP', 'USD'], true)) {
                $rowErrors[] = "Currency '{$currency}' must be PHP or USD.";
            }

            // ---- Agent: exact name in this agency; blank is allowed ----
            // An Agent ID column, when present, wins over the name. Names are not
            // unique: agency 7 has three agents called "EMELYN PAGGAO" and two
            // called "Tristan Capulong". A name-keyed lookup silently resolves a
            // duplicate to whichever row was read last, which puts one person's
            // payment history on another person's ledger. An id cannot be ambiguous.
            $agentRaw = trim((string) ($d['agent'] ?? ''));
            $agentIdRaw = trim((string) ($d['agent_id'] ?? ''));
            $agentId = null;
            if ($agentIdRaw !== '') {
                if (! ctype_digit($agentIdRaw)) {
                    $rowErrors[] = "Agent ID \"{$agentIdRaw}\" is not a number. Use the numeric agent id, or leave the column blank and name the agent instead.";
                } elseif (! isset($agentsById[(int) $agentIdRaw])) {
                    $rowErrors[] = "Agent ID {$agentIdRaw} is not an agent in this agency. Check Settings → Agents, or leave the column blank.";
                } else {
                    $agentId = (int) $agentIdRaw;
                }
            } elseif ($agentRaw !== '') {
                $matches = $agentsByName[$norm($agentRaw)] ?? [];
                if (count($matches) === 1) {
                    $agentId = $matches[0]->id;
                } elseif (count($matches) > 1) {
                    $ids = implode(', ', array_map(fn ($a) => $a->id, $matches));
                    $rowErrors[] = "Agent name \"{$agentRaw}\" matches " . count($matches)
                        . " agents ({$ids}), so it is ambiguous. Add an Agent ID column to the file and put the correct id in this row.";
                } else {
                    $nearest = $this->nearestAgentNames($agentRaw, array_keys($agentsByNameDisplay));
                    $hint = $nearest
                        ? ' Closest matches: "' . implode('", "', $nearest) . '".'
                        : '';
                    $rowErrors[] = "No agent named \"{$agentRaw}\" in this agency.{$hint} Use the exact name from Settings → Agents.";
                }
            }

            // ---- Applicant: existing applicant; blank is allowed ----
            $applicantRaw = trim((string) ($d['applicant'] ?? ''));
            $applicantId = null;
            if ($applicantRaw !== '') {
                $hits = $applicantsByName[$norm($applicantRaw)] ?? [];
                $hits = collect($hits)->unique('id')->values();
                if ($hits->isEmpty()) {
                    $rowErrors[] = "Applicant \"{$applicantRaw}\" is not registered under any agent in this agency. Check the spelling, or leave the Applicant column blank.";
                } elseif ($hits->count() > 1) {
                    $rowErrors[] = "Applicant \"{$applicantRaw}\" matches " . $hits->count()
                        . ' records in this agency, so it is ambiguous. Add the middle name or the agent name to identify one.';
                } else {
                    $applicantId = $hits->first()->id;
                }
            }

            // ---- Particular: optional, max 1000 ----
            $particularRaw = trim((string) ($d['particular'] ?? ''));
            if (mb_strlen($particularRaw) > 1000) {
                $rowErrors[] = 'Particular is longer than 1000 characters.';
            }

            if ($rowErrors) {
                $errors[$line] = $rowErrors;
                continue;
            }

            $inserts[] = [
                'agency_id'    => $agencyId,
                'user_id'      => auth()->id(),
                'agent_id'     => $agentId,
                'applicant_id' => $applicantId,
                'date'         => $date,
                'currency'     => $currency,
                'amount'       => $amount,
                'particular'   => $particularRaw === '' ? null : $particularRaw,
                'created_at'   => now(),
                'updated_at'   => now(),
            ];
        }

        if (! empty($errors)) {
            return back()->withErrors(['csv_file' => 'No previous payments were saved — ' . count($errors) . ' row(s) need fixing.'])
                ->with('bulk_errors', $errors)
                ->withInput();
        }

        if (empty($inserts)) {
            return redirect()->route('agent_report.index', ['tab' => 'previous-payments'])
                ->with('error', 'The file had no data rows to upload.');
        }

        $parsed = count($rows);
        $stored = 0;
        $removed = 0;
        DB::transaction(function () use ($inserts, &$stored, &$removed, $agencyId) {
            // The upload REPLACES this agency's plain payment rows instead of
            // appending to them. Appending was the complaint (card 6b114705):
            // read the same file twice and every row appears twice, so the Tab
            // shows content that was never in the file. What the file holds is
            // now what the Tab holds.
            //
            // Scoped to kind = payment on purpose. The file carries no Kind or
            // Account column, so commission (1,836 rows) and cash_advance (488)
            // rows can never be reproduced from it. Deleting them here would
            // wipe money the upload cannot put back.
            $removed = AgentPreviousPayment::where('agency_id', $agencyId)
                ->where('kind', AgentPreviousPayment::KIND_PAYMENT)
                ->forceDelete();

            foreach (array_chunk($inserts, 200) as $chunk) {
                $stored += AgentPreviousPayment::insert($chunk) ? count($chunk) : 0;
            }
        });

        // A file of 1,931 rows that stored 69 reported success and cost the
        // client 1,862 rows of payment history. Storing fewer rows than were
        // read is never a success, whatever the cause (card 6b0ee711).
        if ($stored < $parsed) {
            return redirect()->route('agent_report.index', ['tab' => 'previous-payments'])
                ->with('error', "Only {$stored} of {$parsed} rows were saved. "
                    . ($parsed - $stored) . ' row(s) did not make it into the database. '
                    . 'Report this before uploading again — some history may already be stored.');
        }

        return redirect()->route('agent_report.index', ['tab' => 'previous-payments'])
            ->with('success', sprintf(
                'Previous payments replaced: %d old row(s) removed, %d row(s) stored from the file.',
                $removed,
                count($inserts)
            ));
    }

    /**
     * Admin-only delete with a reason. These rows exist nowhere else, so the
     * row is removed outright (the delete reason is written to the audit trail
     * by AuditsChanges).
     */
    public function previousPaymentDestroy(Request $request, AgentPreviousPayment $previousPayment): RedirectResponse
    {
        $this->authorizeAgency((int) $previousPayment->agency_id);
        abort_unless(ModuleAccess::gulfOnly((int) $previousPayment->agency_id), 403);
        $this->authorizeTransactionDelete();
        $this->authorizeAgentBranch($previousPayment->agent);

        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:1000'],
        ]);

        DB::transaction(function () use ($previousPayment, $validated) {
            $previousPayment->forceFill([
                'deleted_by'    => auth()->id(),
                'delete_reason' => $validated['reason'],
            ]);
            $previousPayment->delete();
        });

        return redirect()->route('agent_report.index', ['tab' => 'previous-payments'])
            ->with('success', 'Previous payment deleted.');
    }

    /**
     * Normalise the Date cell of the payment CSV to Y-m-d (null when invalid).
     * Accepts Excel serials, ISO, MM/DD/YYYY, DD-MM-YYYY and "M d, Y".
     */
    private function parsePaymentCsvDate(string $raw): ?string
    {
        $raw = trim($raw);
        if ($raw === '') {
            return null;
        }

        // Excel serial date = days since 1899-12-30.
        if (preg_match('/^\d{5}(\.\d+)?$/', $raw)) {
            return Carbon::create(1899, 12, 30)->addDays((int) $raw)->toDateString();
        }

        foreach (['Y-m-d', 'm/d/Y', 'n/j/Y', 'd/m/Y', 'm-d-Y', 'd-M-Y', 'M d, Y', 'M j, Y', 'F j, Y'] as $format) {
            $parsed = \DateTime::createFromFormat('!'.$format, $raw);
            if ($parsed && $parsed->format($format) === $raw) {
                return $parsed->format('Y-m-d');
            }
        }

        try {
            return Carbon::parse($raw)->toDateString();
        } catch (\Exception $e) {
            return null;
        }
    }

    /**
     * Parse the payment CSV into ['line' => n, 'data' => [...]] rows.
     */
    private function parsePaymentCsv(string $path)
    {
        $raw = @file_get_contents($path);
        if ($raw === false) {
            return 'Could not read the uploaded file.';
        }

        if (str_starts_with($raw, "\xFF\xFE")) {
            $raw = mb_convert_encoding(substr($raw, 2), 'UTF-8', 'UTF-16LE');
        } elseif (str_starts_with($raw, "\xFE\xFF")) {
            $raw = mb_convert_encoding(substr($raw, 2), 'UTF-8', 'UTF-16BE');
        } elseif (str_starts_with($raw, "\xEF\xBB\xBF")) {
            $raw = substr($raw, 3);
        }
        if ($raw !== '' && ! mb_check_encoding($raw, 'UTF-8')) {
            $raw = mb_convert_encoding($raw, 'UTF-8', 'Windows-1252');
        }
        if (trim($raw) === '') {
            return 'The file is empty.';
        }

        $raw = str_replace(["\r\n", "\r"], "\n", $raw);

        $aliases = [
            'date'                => 'date',
            'payment date'        => 'date',
            'transaction date'    => 'date',
            'date paid'           => 'date',
            'ref'                 => 'ref',
            'ref#'                => 'ref',
            'ref #'               => 'ref',
            'ref no'              => 'ref',
            'ref. no'             => 'ref',
            'refno'               => 'ref',
            'reference'           => 'ref',
            'reference no'        => 'ref',
            'reference number'    => 'ref',
            'ref#/ar#'            => 'ref',
            'applicant'           => 'applicant',
            'applicant name'      => 'applicant',
            'agent'               => 'agent',
            'agent name'          => 'agent',
            'agent id'            => 'agent_id',
            'agent_id'            => 'agent_id',
            'currency'            => 'currency',
            'payment'             => 'payment',
            'payment amount'      => 'payment',
            'amount'              => 'payment',
            'amount paid'         => 'payment',
            'particular'          => 'particular',
            'particular/description' => 'particular',
            'description'         => 'particular',
        ];

        $parse = function (string $delimiter) use ($raw, $aliases) {
            $handle = fopen('php://temp', 'r+');
            fwrite($handle, $raw);
            rewind($handle);

            $parsed = [];
            while (($cells = fgetcsv($handle, 0, $delimiter)) !== false) {
                $parsed[] = $cells;
            }
            fclose($handle);

            if (empty($parsed)) {
                return 'The file has no readable rows.';
            }

            $headerIndex = null;
            $fieldByIndex = [];
            foreach (array_slice($parsed, 0, 30, true) as $i => $cells) {
                if (empty(array_filter(array_map('trim', $cells), fn ($c) => $c !== ''))) {
                    continue;
                }
                $candidate = [];
                foreach ($cells as $idx => $header) {
                    $key = $this->normaliseHeaderKey((string) $header);
                    $field = $aliases[$key] ?? null;
                    if ($field && ! in_array($field, $candidate, true)) {
                        $candidate[$idx] = $field;
                    }
                }
                if ((in_array('date', $candidate, true) || in_array('ref', $candidate, true)) && in_array('payment', $candidate, true)) {
                    $headerIndex = $i;
                    $fieldByIndex = $candidate;
                    break;
                }
            }

            if ($headerIndex === null) {
                return 'No header row found. The first row must name the columns: Date, Applicant, Agent, Currency, Payment, Particular.';
            }

            $rows = [];
            foreach (array_slice($parsed, $headerIndex + 1, null, true) as $i => $cells) {
                $lineNo = $i + 1;
                if (empty(array_filter(array_map('trim', $cells), fn ($c) => $c !== ''))) {
                    continue;
                }
                $data = [];
                foreach ($fieldByIndex as $idx => $field) {
                    $data[$field] = $cells[$idx] ?? '';
                }

                // A row with more cells than the header almost always means an
                // unquoted comma inside a name, which shifts every value one
                // column right and makes the amount read as a person's surname.
                // Say that, instead of letting the shifted value fail below
                // with a message about the wrong column (card 6b0ee711).
                $headerWidth = count($parsed[$headerIndex]);
                if (count($cells) > $headerWidth) {
                    $data['__width_error'] = 'Row has ' . count($cells)
                        . ' columns but the header has ' . $headerWidth
                        . '. This usually means a name contains an unquoted comma, '
                        . 'for example "BENOLIRAO, ROSEMARIE". Put the whole name in quotes.';
                }

                $rows[] = ['line' => $lineNo, 'data' => $data];
            }

            if (empty($rows)) {
                return 'The file has no data rows — add at least one payment below the header.';
            }

            if (count($rows) > 2000) {
                return 'The file has too many rows (' . count($rows) . '). Split it into batches of 2000 or fewer.';
            }

            return $rows;
        };

        $lastError = null;
        foreach ([',', ';', "\t"] as $delimiter) {
            $result = $parse($delimiter);
            if (is_array($result)) {
                return $result;
            }
            $lastError = $result;
        }

        return $lastError ?? 'Could not read the file.';
    }

    /**
     * Review — admin-only status/history behavior mirrors Receivable review,
     * but AgentDeduction has no status field: this is a read-only review page.
     */
    /**
     * Cyd 2026-11-01 (card 124) — "Admin: able to delete transaction on both
     * Deduction and Payment tabs."
     *
     * Deletes never destroy the row outright: the deduction is soft-deleted and
     * stamped with the admin + reason, and a payment delete only zeroes the
     * payment amount on the expense item (the expense transaction itself stays
     * intact for the ledger). Both routes are Admin-only, mirroring the
     * Expenses module delete gate.
     */
    public function deductionDestroy(Request $request, AgentDeduction $agentDeduction): RedirectResponse
    {
        $this->authorizeAgency((int) $agentDeduction->agency_id);
        $this->authorizeTransactionDelete();
        $this->authorizeAgentBranch($agentDeduction->agent);

        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:1000'],
        ]);

        DB::transaction(function () use ($agentDeduction, $validated) {
            $agentDeduction->forceFill([
                'deleted_by'    => auth()->id(),
                'delete_reason' => $validated['reason'],
            ])->save();

            $agentDeduction->delete();
        });

        return redirect()->route('agent_report.index', ['tab' => 'deductions'])
            ->with('success', 'Deduction transaction deleted.');
    }

    /**
     * Payments tab delete: the listed row is the payment amount recorded on an
     * expense item, so deleting it clears the payment (back to 0) and writes an
     * audit note on the expense — the expense request and its amount stay put.
     */
    public function paymentDestroy(Request $request, ExpenseRequestItem $expenseRequestItem): RedirectResponse
    {
        $expenseRequest = $expenseRequestItem->expenseRequest;
        if (! $expenseRequest) {
            abort(404);
        }
        $this->authorizeAgency((int) $expenseRequest->agency_id);
        $this->authorizeTransactionDelete();
        $this->authorizeAgentBranch($expenseRequestItem->agent);

        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:1000'],
        ]);

        $payment = (float) $expenseRequestItem->payment;
        if ($payment <= 0) {
            return redirect()->route('agent_report.index', ['tab' => 'payments'])
                ->with('error', 'That transaction has no payment to delete.');
        }

        DB::transaction(function () use ($expenseRequestItem, $expenseRequest, $payment, $validated) {
            $expenseRequestItem->forceFill(['payment' => 0])->save();

            ExpenseRequestStatusHistory::create([
                'expense_request_id' => $expenseRequest->id,
                'agency_id'          => $expenseRequest->agency_id,
                'user_id'            => auth()->id(),
                'from_status'        => $expenseRequest->status,
                'to_status'          => $expenseRequest->status,
                'note'               => 'Payment of ' . number_format($payment, 2) . ' deleted by '
                    . (auth()->user()->name ?? auth()->user()->username)
                    . ': ' . $validated['reason'],
            ]);
        });

        return redirect()->route('agent_report.index', ['tab' => 'payments'])
            ->with('success', 'Payment transaction deleted.');
    }

    /** Only Admin (super_admin/admin) may delete Deduction / Payment transactions. */
    private function authorizeTransactionDelete(): void
    {
        if (! in_array((string) auth()->user()->user_type, ['super_admin', 'admin'], true)) {
            abort(403, 'Only Admin can delete transactions.');
        }
    }

    public function deductionShow(AgentDeduction $agentDeduction): View
    {
        $this->authorizeAgency($agentDeduction->agency_id);
        $this->authorizeAgentBranch($agentDeduction->agent);

        return view('agent_report.deduction_show', [
            'deduction' => $agentDeduction->load(['agent', 'applicant', 'encoder']),
            'canEdit'   => $this->canManageDeductions(),
        ]);
    }

    // ------------------------------------------------------------------
    // Tab 4: Starting Balance
    // ------------------------------------------------------------------

    public function startingBalanceCreate(): View
    {
        [$agents, $applicants] = $this->agentApplicantLists();

        return view('agent_report.starting_balance_create', [
            'agents'     => $agents,
            'applicants' => $applicants,
            'account'    => StartingBalance::ACCOUNT,
        ]);
    }

    public function startingBalanceStore(Request $request): RedirectResponse
    {
        $agencyId = auth()->user()->agency_id;

        $validated = $request->validate([
            'date'         => ['required', 'date'],
            'agent_id'     => ['required', 'integer', 'exists:agents,id'],
            'applicant_id' => ['nullable', 'integer', 'exists:applicants,id'],
            'amount'       => ['required', 'numeric', 'min:0.01'],
            'particular'   => ['nullable', 'string'],
        ]);

        $agent = Agent::where('agency_id', $agencyId)->findOrFail($validated['agent_id']);
        $this->authorizeAgentBranch($agent);

        // One starting balance per agent (unique agency_id + agent_id)
        if (StartingBalance::where('agency_id', $agencyId)->where('agent_id', $agent->id)->exists()) {
            return back()->withErrors(['agent_id' => 'This agent already has a starting balance.'])->withInput();
        }

        if (! empty($validated['applicant_id'])) {
            $applicant = Applicant::where('agency_id', $agencyId)->find($validated['applicant_id']);
            if (! $applicant || $applicant->agent_id !== $agent->id) {
                return back()->withErrors(['applicant_id' => 'Applicant must belong to the selected agent.'])->withInput();
            }
        }

        StartingBalance::create([
            'agency_id'    => $agencyId,
            'user_id'      => auth()->id(),
            'agent_id'     => $agent->id,
            'applicant_id' => $validated['applicant_id'] ?? null,
            'date'         => $validated['date'],
            'account'      => StartingBalance::ACCOUNT,
            'amount'       => $validated['amount'],
            'particular'   => $validated['particular'] ?? null,
        ]);

        return redirect()->route('agent_report.index', ['tab' => 'starting-balances'])
            ->with('success', 'Starting balance saved.');
    }

    // ------------------------------------------------------------------
    // Tab 4: Starting Balance — bulk upload (card 6af174a1, Cyd 2026-11-09)
    // Header per the card: Date, Account, Agent, Amount, Particular
    // ------------------------------------------------------------------

    public function startingBalanceBulkUpload(): View
    {
        abort_unless($this->canManageDeductions(), 403, 'Only Admin and Accounting can create starting balances.');

        return view('agent_report.starting_balance_bulk');
    }

    /**
     * CSV template for the starting-balance bulk upload. The card fixes the
     * header as: Date, Account, Agent, Amount, Particular.
     */
    public function startingBalanceBulkTemplate()
    {
        $headers = ['Date', 'Account', agent_header('Agent'), 'Amount', 'Particular'];
        $today = now()->toDateString();
        $sample = [
            [$today, StartingBalance::ACCOUNT, 'Juan Dela Cruz', '5000.00', 'Opening balance carried forward'],
            [$today, StartingBalance::ACCOUNT, 'Maria Santos', '2500.00', ''],
        ];

        return response()->streamDownload(function () use ($headers, $sample) {
            $out = fopen('php://output', 'w');
            fputcsv($out, $headers);
            foreach ($sample as $row) {
                fputcsv($out, $row);
            }
            fclose($out);
        }, 'starting-balances-template.csv', ['Content-Type' => 'text/csv; charset=utf-8']);
    }

    public function startingBalanceBulkImport(Request $request): RedirectResponse
    {
        abort_unless($this->canManageDeductions(), 403, 'Only Admin and Accounting can create starting balances.');

        $agencyId = auth()->user()->agency_id;

        $request->validate([
            'csv_file' => ['required', 'file', 'mimes:csv,txt', 'max:5120'],
        ]);

        $rows = $this->parseStartingBalanceCsv($request->file('csv_file')->getRealPath());
        if (is_string($rows)) {
            return back()->withErrors(['csv_file' => $rows]);
        }

        $norm = fn ($v) => mb_strtolower(preg_replace('/\s+/', ' ', trim((string) $v)));

        $agentByName = [];
        $sbAgentNames = [];
        foreach ($this->scopeAgentsByBranch(Agent::where('agency_id', $agencyId))->get(['id', 'branch_id', 'name']) as $agent) {
            $agentByName[$norm($agent->name)][] = $agent;
            $sbAgentNames[$agent->name] = $agent->name;
        }

        // One starting balance per agent (same rule as the single-entry form).
        $already = StartingBalance::where('agency_id', $agencyId)->pluck('agent_id')->flip();

        $errors = [];
        $validatedRows = [];
        $seenAgentIds = [];

        foreach ($rows as $row) {
            $d = $row['data'];
            $line = $row['line'];
            $rowErrors = [];

            // ---- Date (blank = today) ----
            $dateRaw = trim((string) ($d['date'] ?? ''));
            $date = null;
            if ($dateRaw === '') {
                $date = now()->toDateString();
            } elseif (($ts = strtotime($dateRaw)) !== false) {
                $date = date('Y-m-d', $ts);
            } else {
                $rowErrors[] = "Date '{$dateRaw}' is not a valid date.";
            }

            // ---- Account (optional; fixed to Starting Balance) ----
            $accountRaw = trim((string) ($d['account'] ?? ''));
            if ($accountRaw !== '' && $norm($accountRaw) !== $norm(StartingBalance::ACCOUNT)) {
                $rowErrors[] = "Account '{$accountRaw}' is not allowed here — this upload only creates "
                    . StartingBalance::ACCOUNT . ' entries. Leave the column blank or type "'
                    . StartingBalance::ACCOUNT . '".';
            }

            // ---- Agent (required, must exist in this agency/branch) ----
            $agentRaw = trim((string) ($d['agent'] ?? ''));
            $agent = null;
            if ($agentRaw === '') {
                $rowErrors[] = 'Agent is empty. Put the agent name in the Agent column, exactly as it appears in Settings → Agents.';
            } else {
                $matches = $agentByName[$norm($agentRaw)] ?? [];
                if (count($matches) === 0) {
                    $nearest = $this->nearestAgentNames($agentRaw, array_values($sbAgentNames));
                    $hint = $nearest
                        ? ' Closest matches: "' . implode('", "', $nearest) . '".'
                        : '';
                    $rowErrors[] = "No agent named \"{$agentRaw}\" in this agency.{$hint} Use the exact name from Settings → Agents.";
                } elseif (count($matches) > 1) {
                    $names = array_map(fn ($a) => $a->name, $matches);
                    $rowErrors[] = "Agent \"{$agentRaw}\" matches " . count($matches)
                        . ' agents: "' . implode('", "', array_slice($names, 0, 3))
                        . '". Use the full name so only one matches.';
                } else {
                    $agent = $matches[0];
                }
            }

            // ---- Amount (required, > 0) ----
            $amountRaw = trim((string) ($d['amount'] ?? ''));
            $amountRaw = str_replace([',', '₱', ' '], '', $amountRaw);
            $amount = null;
            if ($amountRaw === '') {
                $rowErrors[] = 'Amount is required.';
            } elseif (! is_numeric($amountRaw)) {
                $rowErrors[] = "Amount '{$amountRaw}' must be a number.";
            } elseif ((float) $amountRaw <= 0) {
                $rowErrors[] = 'Amount must be greater than zero.';
            } else {
                $amount = round((float) $amountRaw, 2);
            }

            $particular = trim((string) ($d['particular'] ?? '')) ?: null;

            if ($agent) {
                // Duplicate against the database and within the file — a second
                // starting balance for the same agent is never valid.
                if ($already->has($agent->id)) {
                    $rowErrors[] = "'{$agent->name}' already has a starting balance. Delete the existing one first, or edit it.";
                } elseif (isset($seenAgentIds[$agent->id])) {
                    $rowErrors[] = "'{$agent->name}' appears more than once in this file (also on line {$seenAgentIds[$agent->id]}).";
                }
                $seenAgentIds[$agent->id] ??= $line;
            }

            if ($rowErrors) {
                $errors[$line] = $rowErrors;
                continue;
            }

            $validatedRows[] = [
                'agency_id'    => $agencyId,
                'user_id'      => auth()->id(),
                'agent_id'     => $agent->id,
                'applicant_id' => null,
                'date'         => $date,
                'account'      => StartingBalance::ACCOUNT,
                'amount'       => $amount,
                'particular'   => $particular,
            ];
        }

        if (! empty($errors)) {
            return back()->withErrors(['csv_file' => 'No rows were imported — ' . count($errors) . ' row(s) need fixing.'])
                ->with('bulk_errors', $errors)
                ->withInput();
        }

        DB::transaction(function () use ($validatedRows) {
            foreach ($validatedRows as $row) {
                StartingBalance::create($row);
            }
        });

        return redirect()->route('agent_report.index', ['tab' => 'starting-balances'])
            ->with('success', 'Imported ' . count($validatedRows) . ' starting balance(s).');
    }

    /**
     * Parse the starting-balance CSV into [{line, data}]. Accepts comma /
     * semicolon / tab, BOM and UTF-16 (Excel), and any column order — columns
     * are matched by name, with the card's header as the canonical set:
     * Date, Account, Agent, Amount, Particular.
     */
    private function parseStartingBalanceCsv(string $path)
    {
        $raw = @file_get_contents($path);
        if ($raw === false) {
            return 'Could not read the uploaded file.';
        }

        if (str_starts_with($raw, "\xFF\xFE")) {
            $raw = mb_convert_encoding(substr($raw, 2), 'UTF-8', 'UTF-16LE');
        } elseif (str_starts_with($raw, "\xFE\xFF")) {
            $raw = mb_convert_encoding(substr($raw, 2), 'UTF-8', 'UTF-16BE');
        } elseif (str_starts_with($raw, "\xEF\xBB\xBF")) {
            $raw = substr($raw, 3);
        }
        if ($raw !== '' && ! mb_check_encoding($raw, 'UTF-8')) {
            $raw = mb_convert_encoding($raw, 'UTF-8', 'Windows-1252');
        }
        if (trim($raw) === '') {
            return 'The file is empty.';
        }

        $raw = str_replace(["\r\n", "\r"], "\n", $raw);

        $aliases = [
            'date'            => 'date',
            'transaction date' => 'date',
            'account'         => 'account',
            'agent'           => 'agent',
            'agent name'      => 'agent',
            'amount'          => 'amount',
            'particular'      => 'particular',
            'particular/description' => 'particular',
            'particulars'     => 'particular',
            'description'     => 'particular',
            'remarks'         => 'particular',
            'remarks/description' => 'particular',
            'note'            => 'particular',
            'notes'           => 'particular',
        ];

        $parse = function (string $delimiter) use ($raw, $aliases) {
            $handle = fopen('php://temp', 'r+');
            fwrite($handle, $raw);
            rewind($handle);

            $parsed = [];
            while (($cells = fgetcsv($handle, 0, $delimiter)) !== false) {
                $parsed[] = $cells;
            }
            fclose($handle);

            if (empty($parsed)) {
                return 'The file has no readable rows.';
            }

            $headerIndex = null;
            $fieldByIndex = [];
            $unmapped = [];

            foreach (array_slice($parsed, 0, 30, true) as $i => $cells) {
                if (empty(array_filter(array_map('trim', $cells), fn ($c) => $c !== ''))) {
                    continue;
                }
                $candidate = [];
                foreach ($cells as $idx => $header) {
                    $key = $this->normaliseHeaderKey((string) $header);
                    $field = $aliases[$key] ?? null;
                    if ($field && ! in_array($field, $candidate, true)) {
                        $candidate[$idx] = $field;
                    }
                }
                if (in_array('agent', $candidate, true) && in_array('amount', $candidate, true)) {
                    $headerIndex = $i;
                    $fieldByIndex = $candidate;
                    // A description-looking column we do not map would silently
                    // drop the text — refuse instead (same lesson as the
                    // deductions upload, card 6af170f5).
                    foreach ($cells as $idx => $header) {
                        if (isset($candidate[$idx])) {
                            continue;
                        }
                        $key = $this->normaliseHeaderKey((string) $header);
                        // A blank header cell is not an unrecognised column
                        // (card 6b0ee711 — Excel's trailing comma).
                        if ($key === '') {
                            continue;
                        }
                        if (preg_match('/particular|descri|remark|note|reason|narrat|deta?il|purpose|comment|memo/', $key)) {
                            $unmapped[] = trim((string) $header);
                        }
                    }
                    break;
                }
            }

            if (! empty($unmapped)) {
                return 'The file has a column this uploader does not recognise: '
                    . implode(', ', array_unique($unmapped))
                    . '. Rename it to Particular so the text is not lost.';
            }

            if ($headerIndex === null) {
                return 'No header row found. The first row must name the columns: Date, Account, Agent, Amount, Particular.';
            }

            $rows = [];
            foreach (array_slice($parsed, $headerIndex + 1, null, true) as $i => $cells) {
                $lineNo = $i + 1;
                if (empty(array_filter(array_map('trim', $cells), fn ($c) => $c !== ''))) {
                    continue;
                }
                $data = [];
                foreach ($fieldByIndex as $idx => $field) {
                    $data[$field] = $cells[$idx] ?? '';
                }

                // A row with more cells than the header almost always means an
                // unquoted comma inside a name, which shifts every value one
                // column right and makes the amount read as a person's surname.
                // Say that, instead of letting the shifted value fail below
                // with a message about the wrong column (card 6b0ee711).
                $headerWidth = count($parsed[$headerIndex]);
                if (count($cells) > $headerWidth) {
                    $data['__width_error'] = 'Row has ' . count($cells)
                        . ' columns but the header has ' . $headerWidth
                        . '. This usually means a name contains an unquoted comma, '
                        . 'for example "BENOLIRAO, ROSEMARIE". Put the whole name in quotes.';
                }

                $rows[] = ['line' => $lineNo, 'data' => $data];
            }

            if (empty($rows)) {
                return 'The file has no data rows — add at least one starting balance below the header.';
            }

            if (count($rows) > 2000) {
                return 'The file has too many rows (' . count($rows) . '). Split it into batches of 2000 or fewer.';
            }

            return $rows;
        };

        $lastError = null;
        foreach ([',', ';', "\t"] as $delimiter) {
            $result = $parse($delimiter);
            if (is_array($result)) {
                return $result;
            }
            if (str_contains((string) $result, 'does not recognise')) {
                return $result;
            }
            $lastError = $result;
        }

        return $lastError ?? 'Could not read the file.';
    }

    public function startingBalanceShow(StartingBalance $startingBalance): View
    {
        $this->authorizeAgency($startingBalance->agency_id);
        $this->authorizeAgentBranch($startingBalance->agent);

        return view('agent_report.starting_balance_show', [
            'startingBalance' => $startingBalance->load(['agent', 'applicant', 'encoder']),
        ]);
    }

    // ------------------------------------------------------------------
    // Tab 5: Report — print / CSV export
    // ------------------------------------------------------------------

    public function print(Request $request): View
    {
        $agencyId = auth()->user()->agency_id;
        $agentId  = $request->input('agent_id');
        $this->authorizeAgentFilter($agentId);

        $agents = $this->scopeAgentsByBranch(Agent::where('agency_id', $agencyId))->with('branch')->orderBy('name')->get();
        $converter = new CurrencyConverter();

        $rows = $this->buildReportRows($agents, $converter, $agentId);

        return view('agent_report.print', [
            'agents'    => $agents,
            'agentId'   => $agentId,
            'reportRows' => $rows,
            'totals'    => [
                'commission'     => $rows->sum('commission'),
                'cash_advance'   => $rows->sum('cash_advance'),
                'backout_repat'  => $rows->sum('backout_repat'),
                'receivable'     => $rows->sum('receivable'),
                // print.blade.php renders this column; leaving it out of the
                // array 500'd the whole route (card 6b02fb4e).
                'return_payment' => $rows->sum('return_payment'),
                'payments'       => $rows->sum('payments'),
                'prev_payments'  => $rows->sum('prev_payments'),
                'balance'        => $rows->sum('balance'),
            ],
            'printedAt' => now(),
        ]);
    }

    public function export(Request $request)
    {
        $agencyId = auth()->user()->agency_id;
        $agentId  = $request->input('agent_id');
        $this->authorizeAgentFilter($agentId);

        $agents = $this->scopeAgentsByBranch(Agent::where('agency_id', $agencyId))->with('branch')->orderBy('name')->get();
        $converter = new CurrencyConverter();

        $rows = $this->buildReportRows($agents, $converter, $agentId);

        $csv = fopen('php://temp', 'r+');
        fputcsv($csv, [
            agent_header('Agent'), 'Branch', 'Total Commission', 'Total Cash Advance',
            'Total Backout and Repat', 'Total Receivable (AR)',
            // Return Payment sits between Receivable and Payments on screen
            // and in the print view; the CSV skipped it, so a downloaded
            // ledger's columns did not line up with either.
            'Total Return Payment',
            'Total Payments',
            // (Cyd 2026-12-06) Same split as the print sheet: the balance
            // column subtracts this too, so a downloaded ledger that hides it
            // cannot be added up. Must ship together with the print change.
            'Total Payments (Previous Payment history)',
            "Agent's Balance",
        ]);
        foreach ($rows as $row) {
            fputcsv($csv, [
                $row['agent'],
                $row['branch'],
                number_format($row['commission'], 2),
                number_format($row['cash_advance'], 2),
                number_format($row['backout_repat'], 2),
                number_format($row['receivable'], 2),
                number_format($row['return_payment'], 2),
                number_format($row['payments'], 2),
                number_format($row['prev_payments'], 2),
                number_format($row['balance'], 2),
            ]);
        }
        rewind($csv);
        $contents = stream_get_contents($csv);
        fclose($csv);

        return response($contents, 200, [
            'Content-Type'        => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="agent-ledger-' . now()->format('Y-m-d') . '.csv"',
        ]);
    }

    // ------------------------------------------------------------------
    // Agent Ledger — single-agent detail view (clickable Name) + PDF
    // ------------------------------------------------------------------

    /** Single-agent ledger view: five detail tables + summary. */
    public function show(Agent $agent): View
    {
        $this->authorizeAgency($agent->agency_id);
        $this->authorizeAgentBranch($agent);

        return view('agent_report.show', $this->agentLedgerData($agent));
    }

    /** Print/PDF version of the single-agent ledger. */
    public function showPrint(Agent $agent): View
    {
        $this->authorizeAgency($agent->agency_id);
        $this->authorizeAgentBranch($agent);

        $data = $this->agentLedgerData($agent);
        $data['printedAt'] = now();

        return view('agent_report.show_print', $data);
    }

    /**
     * Gathers every table + total for the single-agent ledger view.
     *  - releasedCommission : RELEASED expense items on commission accounts
     *    (Partial/Full/Fit to work/Contract/Deployed/Return); Return rows are
     *    shown but excluded from the Total Commission.
     *  - cashAdvance        : RELEASED expense items on cash-advance accounts
     *  - backoutRepat       : AgentDeduction rows (account = Deduction)
     *  - receivables        : Receivable module rows (account = Agents &
     *    Applicant Payment, status = received)
     *  - payments           : AgentDeduction Paid rows + payment amounts
     *    recorded on expense transactions (card 130)
     *  - balance            = cashAdvance + backoutRepat - receivables + returnPayment - payments
     */
    private function agentLedgerData(Agent $agent): array
    {
        $agencyId = $agent->agency_id;
        $converter = new CurrencyConverter();

        $commissionAccountIds = Account::where('agency_id', $agencyId)
            ->whereIn('name', self::RECEIVABLE_ACCOUNT_NAMES)
            ->pluck('id');
        $returnAccountIds = Account::where('agency_id', $agencyId)
            ->where('name', 'Return')
            ->pluck('id');
        $cashAdvanceAccountIds = Account::where('agency_id', $agencyId)
            ->whereIn('name', self::CASH_ADVANCE_ACCOUNT_NAMES)
            ->pluck('id');

        // Released agent-charged expense items for this agent.
        $items = ExpenseRequestItem::query()
            ->where('charge', 'agent')
            ->where('agent_id', $agent->id)
            ->whereHas('expenseRequest', fn ($er) => $er
                ->where('agency_id', $agencyId)
                ->where('status', ExpenseRequest::STATUS_RELEASED))
            ->with(['expenseRequest', 'applicant', 'account'])
            ->join('expense_requests as lg_er', 'lg_er.id', '=', 'expense_request_items.expense_request_id')
            ->orderByDesc('lg_er.date')
            ->orderByDesc('expense_request_items.id')
            ->select('expense_request_items.*')
            ->get();

        $releasedCommission = $items->whereIn('account_id', $commissionAccountIds)
            ->reject(fn ($i) => $returnAccountIds->contains($i->account_id))
            ->values();
        $cashAdvance        = $items->whereIn('account_id', $cashAdvanceAccountIds)->values();

        // Return Payment (Cyd 2026-11-04): released items on the "Return"
        // account — money handed back to the agent. Own table on the ledger
        // and added to the balance.
        $returnPayments = $items->whereIn('account_id', $returnAccountIds)->values();
        $totalReturnPayment = $returnPayments
            ->sum(fn ($i) => $converter->toPhp((float) $i->amount, $i->currency));

        // Total Commission = all commission accounts MINUS Return, NET of the
        // payment already handed to the agent (Cyd 2026-11-04, card 131).
        $totalCommission = $releasedCommission
            ->sum(fn ($i) => $converter->toPhp($i->netAmount(), $i->currency));
        $totalCashAdvance = $cashAdvance->sum(fn ($i) => $converter->toPhp((float) $i->amount, $i->currency));

        // Backout & Repat (Deduction) and Payment (Paid) from the Deduction & Paid module.
        $deductions = AgentDeduction::query()
            ->where('agent_id', $agent->id)
            ->with(['agent', 'applicant'])
            ->orderByDesc('date')
            ->orderByDesc('id')
            ->get();
        $backoutRepat = $deductions->where('account', AgentDeduction::ACCOUNT_DEDUCTION)->values();
        $paidEntries  = $deductions->where('account', AgentDeduction::ACCOUNT_PAID);

        // Payments (Cyd 2026-11-04, card 130): two complementary sources so a
        // payment recorded on an expense transaction actually shows up here.
        //  1. AgentDeduction "Paid" rows — approval-generated net amount
        //     (amount − payment) plus manual/bulk Paid entries.
        //  2. the Payment amount recorded on Expense & Payment lines.
        // No double count: an approval row already nets out the payment.
        // Josh 2026-12-10: "Lahat ng mga nkadisplay s ledger is mga released n
        // status. Meron p rn kc nkkpasok n cancelled." He was right - this
        // query had no status filter, so cancelled/pending/for-releasing
        // payment amounts were subtracted from the balance (10 rows, 76,660
        // across 9 agents). Released only, matching every other ledger table.
        $expensePayments = ExpenseRequestItem::query()
            ->where('agent_id', $agent->id)
            ->where('payment', '>', 0)
            ->whereHas('expenseRequest', fn ($er) => $er->where('agency_id', $agencyId)
                ->where('status', ExpenseRequest::STATUS_RELEASED))
            ->with(['expenseRequest', 'applicant', 'account'])
            ->join('expense_requests as ep_er', 'ep_er.id', '=', 'expense_request_items.expense_request_id')
            ->orderByDesc('ep_er.date')
            ->orderByDesc('expense_request_items.id')
            ->select('expense_request_items.*')
            ->get();

        $payments = $paidEntries
            ->map(fn (AgentDeduction $d) => [
                'date'       => $d->date,
                'created_at' => $d->created_at,
                'account'    => $d->account,
                'agent'      => $d->agent?->name ?? $agent->name,
                'applicant'  => $d->applicant?->full_name,
                'amount'     => (float) $d->amount,
                'particular' => $d->particular,
                'source'     => 'paid_entry',
            ])
            ->concat($expensePayments->map(fn (ExpenseRequestItem $i) => [
                'date'       => $i->expenseRequest?->date,
                'created_at' => $i->created_at,
                'account'    => $i->account?->name ?? '—',
                // Carried so the Commission table can mirror this row when the
                // payment sat on a commission account (see below).
                'commission_account_id' => $i->account_id,
                'reference_no' => $i->expenseRequest?->reference_no,
                'agent'      => $agent->name,
                'applicant'  => $i->applicant?->full_name,
                'amount'     => $converter->toPhp((float) $i->payment, $i->currency),
                'particular' => 'Expense #' . ($i->expenseRequest?->reference_no ?? '—')
                    . ($i->particular ? ': ' . $i->particular : ''),
                'source'     => 'expense_payment',
            ]));

        // Previous Payment (Gulf only, card 6b056b38): pre-go-live history rows,
        // listed in the same Payment table and counted in Total Payment, so this
        // page matches the Agents table (buildReportRows()).
        //
        // (Cyd 2026-12-03) Most of these rows are commission the agent had
        // already earned before go-live ("... PD FR. DEP COMM"), not money paid
        // out. Booking them all as `payment` subtracted the agent's own
        // commission and drove the ledger negative - agent 1106 read -168,413.26
        // here while the Agents table (buildReportRows()) had already been fixed
        // and showed +135,463.74. The two screens must agree, so the same split
        // is applied here: commission-labelled rows feed Total Commission,
        // everything else stays a payment.
        $previousCommissionTotal = 0.0;
        $previousCommissionRows = collect();
        $previousCashAdvanceTotal = 0.0;
        $previousCashAdvanceRows = collect();
        // Previous-payment rows are not shown on the Payment table any more, but
        // they still settle debt, so their sum feeds the balance formula only.
        $totalPreviousPaymentForBalance = 0.0;
        if (ModuleAccess::gulfOnly($agencyId)) {
            $previousRows = AgentPreviousPayment::query()
                ->where('agency_id', $agencyId)
                ->where('agent_id', $agent->id)
                ->with(['applicant'])
                ->get();

            // Previous-payment history carries BOTH halves of a pre-go-live
            // commission (client rule, Cyd 2026-12-03): the release itself
            // (kind='commission') and the amount deducted from it to settle the
            // agent's utang (kind='payment'). The `kind` column decides, never
            // the free text — guessing from substrings like "COMM" broke on a
            // row that spelled it "COM" and on rows with no label at all.
            //
            // Card 6b114705, Josh chose option B on 2026-12-04: the Previous
            // Payment tab now holds ONLY the payment history his CSV carries.
            // The commission (1,836 rows) and cash advance (488 rows) rows were
            // archived to agent_previous_payment_archive and removed, because no
            // file he can upload contains them, and counting them here made the
            // same money appear as both commission and payment. The two branches
            // below are kept on purpose: if archived rows are ever restored they
            // must fall into their own column, never into Payment.
            $previousPaymentsForTable = $previousRows->map(function (AgentPreviousPayment $p) use ($agent, $converter, &$previousCommissionTotal, &$previousCommissionRows, &$previousCashAdvanceRows, &$previousCashAdvanceTotal, &$totalPreviousPaymentForBalance) {
                $php = $converter->toPhp((float) $p->amount, $p->currency);

                if ($p->kind === AgentPreviousPayment::KIND_CASH_ADVANCE) {
                    // Pre-go-live cash advance: utang, belongs with Cash Advance
                    // and must be listed there for the same reason.
                    $previousCashAdvanceTotal += $php;
                    $previousCashAdvanceRows->push([
                        'date'       => $p->date,
                        'reference'  => null,
                        'applicant'  => $p->applicant?->full_name,
                        'account'    => $p->source_account ?: 'Previous Cash Advance',
                        'particular' => $p->particular,
                        'amount'     => $php,
                        'currency'   => 'PHP',
                    ]);

                    return null;
                }

                if ($p->kind === AgentPreviousPayment::KIND_COMMISSION) {
                    // A release, not money paid. It must also be LISTED, or the
                    // commission table total claims more than its rows add up to.
                    $previousCommissionTotal += $php;

                    $previousCommissionRows->push([
                        'date'       => $p->date,
                        'reference'  => null,
                        'applicant'  => $p->applicant?->full_name,
                        // Name the account the way the client's own file does:
                        // "Fit to Work Commission" / "Deployed Commission", never
                        // a generic "Previous Commission" (client, 2026-12-03).
                        'account'    => $p->source_account ?: 'Previous Commission',
                        'particular' => $p->particular,
                        'amount'     => $php,
                        'currency'   => 'PHP',
                    ]);

                    return null;
                }

                // A real payment from the imported history. Counted in the
                // balance, and (Josh 2026-12-16) ALSO listed on the Payment
                // table: "Pareho nasa ledger table at previous payment tab."
                // The 2026-12-03 removal (card 6b114bbf) was about commission
                // rows that had no business being called a payment; those are
                // archived now, so what is left here is payment only.
                $totalPreviousPaymentForBalance += $php;

                return [
                    'date'       => $p->date,
                    'created_at' => $p->created_at,
                    'account'    => $p->source_account ?: 'Previous Payment',
                    'agent'      => $agent->name,
                    'applicant'  => $p->applicant?->full_name,
                    'amount'     => $php,
                    'particular' => $p->particular,
                    'source'     => 'previous_payment',
                ];
            })->filter()->values();

            // Card 6b114bbf (client, 2026-12-03, sample AUBREY USON): the
            // ledger's Payment table was rendering previous-payment rows whose
            // source account is a COMMISSION account ("Fit to Work Commission"),
            // which are not payments at all. The Payments TAB is documented in
            // _payments.blade.php as "Expenses & Payments module only" - it never
            // lists previous-payment rows. The ledger table was the odd one out.
            //
            // So the ledger's Payment table now mirrors the tab: expense payment
            // amounts only. The imported history is still counted in the balance
            // (that is what keeps the ledger reconciling with the Agents table)
            // but it is no longer displayed as if it were a payment transaction.
            // (Toybits 2026-12-16) Reversed: Josh now wants them listed.
            // "Pareho nasa ledger table at previous payment tab." The
            // commission rows that caused 6b114bbf are archived, so every
            // row left here is a genuine payment. They are ADDED to the
            // displayed list only -- the total used by the balance formula
            // is untouched (see $totalPaymentForBalance below).
            $displayPreviousPayments = $previousPaymentsForTable->values();
        } else {
            $displayPreviousPayments = collect();
        }

        $paymentsDisplayed = $payments
            ->concat($displayPreviousPayments)
            ->sortByDesc(fn (array $p) => $p['date']?->timestamp
                ?? optional($p['date'] ?? null)->timestamp
                ?? 0)
            ->values();

        $payments = $payments
            ->sortByDesc(fn (array $p) => $p['date']?->timestamp ?? 0)
            ->values();

        $totalBackoutRepat = (float) $backoutRepat->sum('amount');
        // Two different numbers, kept apart on purpose (card 6b114bbf):
        //   totalPayment        -> what the Payment table DISPLAYS. Footers must
        //                          equal the rows above them, so this is the sum
        //                          of the rendered rows only.
        //   totalPaymentForBalance -> what the balance FORMULA consumes. It has
        //                          to keep counting the imported previous-payment
        //                          history, or every agent's balance would move
        //                          by their whole pre-go-live payment history and
        //                          stop matching the Agents table.
        // totalPayment stays the EXPENSE-payment figure: it is part of the
        // balance formula below, and the summary card reads it. The rows
        // rendered in the Payment table now also carry the pre-go-live
        // history, so the table footer gets its own total.
        $totalPayment            = (float) $payments->sum('amount');
        $totalPaymentForBalance  = $totalPayment + $totalPreviousPaymentForBalance;
        $totalPaymentDisplayed   = (float) $paymentsDisplayed->sum('amount');

        // Commission released before go-live counts toward Total Commission,
        // matching the Agents table (buildReportRows()).
        $totalCommission += $previousCommissionTotal;

        // Imported pre-go-live cash advances are utang like any other.
        $totalCashAdvance += $previousCashAdvanceTotal;

        // Receivables: Receivable module, account 'Agents & Applicant Payment', status RECEIVED.
        $receivables = Receivable::query()
            ->where('agent_id', $agent->id)
            ->where('account', 'Agents & Applicant Payment')
            ->where('status', Receivable::STATUS_RECEIVED)
            ->with(['applicant', 'agent'])
            ->orderByDesc('date')
            ->orderByDesc('id')
            ->get();
        $totalReceivables = (float) $receivables->sum('amount');

        // Mirrored Payment rows for the Commission table (Josh 2026-12-09).
        //
        // "Lahat ng mga displayed transaction d2 sa Payment table, idisplay dn
        // dun s commission table." -- Josh, 2026-12-09. A payment recorded on a
        // commission-account line (Fit to work / Deployed / Full) shows up in
        // the Payment table but NOT in the Commission table, so someone
        // reconciling an agent sees money on one screen and nothing on the
        // other.
        //
        // DISPLAY ONLY (Cyd approved option A, 2026-12-09): these rows are
        // listed on the Commission table and are NOT added to
        // $releasedCommissionTotal, not to $totalCommission, and not to any
        // balance. The same amount is already in the Payment table and already
        // subtracted from the balance there; counting it again here would
        // double-count it. Only payments sitting on a commission account are
        // mirrored, because those are the ones the client goes looking for on
        // this table.
        $commissionAccountIdsForMirror = Account::where('agency_id', $agencyId)
            ->whereIn('name', self::RECEIVABLE_ACCOUNT_NAMES)
            ->pluck('id')
            ->all();

        $mirroredCommissionPayments = collect();
        foreach ($payments as $p) {
            if (($p['source'] ?? null) !== 'expense_payment') {
                continue;
            }
            if (! in_array($p['commission_account_id'] ?? null, $commissionAccountIdsForMirror, true)) {
                continue;
            }
            $mirroredCommissionPayments->push($p);
        }

        // Josh 2026-12-09: "psama nlng dn sir ung date ng mga data s mga
        // tables nkaayos. Ngaun kc meron nauna ung nov sa oct trans."
        // The commission table renders released rows first and the mirrored
        // PAYMENT rows after them, so a mirrored row carrying an older voucher
        // date appeared BELOW newer releases - and when the mirror sat on a
        // 2017/2018 voucher it pushed the whole list out of order. Merge both
        // into one sequence sorted by voucher date, newest first, and let the
        // view render from it. Amounts and totals are untouched.
        $commissionRowsSorted = $releasedCommission
            ->map(fn ($i) => [
                'kind'      => 'released',
                'date'      => optional($i->expenseRequest)->date,
                'created_at'=> $i->created_at,
                'item'      => $i,
            ])
            ->concat($mirroredCommissionPayments->map(fn ($p) => [
                'kind'      => 'mirror',
                'date'      => $p['date'] ?? null,
                'created_at'=> $p['created_at'] ?? null,
                'item'      => $p,
            ]))
            ->sortByDesc(fn ($r) => optional($r['date'])->timestamp
                ?? optional($r['created_at'])->timestamp
                ?? 0)
            ->values();

        return [
            'commissionRowsSorted' => $commissionRowsSorted,
            'agent'              => $agent->load('branch'),
            'releasedCommission' => $releasedCommission,
            'previousCommissionRows'  => $previousCommissionRows,
            'previousCashAdvanceRows' => $previousCashAdvanceRows,
            'cashAdvance'        => $cashAdvance,
            'backoutRepat'       => $backoutRepat,
            'receivables'        => $receivables,
            'returnPayments'     => $returnPayments,
            'payments'           => $payments,
            'paymentsDisplayed'  => $paymentsDisplayed,
            'totalPaymentDisplayed' => $totalPaymentDisplayed,
            'totalCommission'    => $totalCommission,
            // Rows actually rendered in the Commission table (released tab
            // transactions only). Kept separate from totalCommission, which also
            // carries pre-go-live commission that is no longer listed there.
            'releasedCommissionTotal' => $releasedCommission
                ->sum(fn ($i) => $converter->toPhp($i->netAmount(), $i->currency)),
            'previousCommissionOnlyTotal' => $previousCommissionTotal,
            'mirroredCommissionPayments'  => $mirroredCommissionPayments,
            'previousPaymentOnlyTotal'    => $totalPreviousPaymentForBalance,
            'totalCashAdvance'   => $totalCashAdvance,
            'totalBackoutRepat'  => $totalBackoutRepat,
            'totalReceivables'   => $totalReceivables,
            'totalReturnPayment' => $totalReturnPayment,
            'totalPayment'       => $totalPayment,
            // THE CLIENT'S FINAL FORMULA (Josh, 2026-12-09 7:13 PM), verbatim:
            //   Total Balance = CA + BO - Receivable - Return - Payment - Previous Payment
            //
            //   Balance = Cash Advance + Backout & Repat
            //             - Receivables - Return Payment
            //             - Payment - Previous Payment
            //
            // Return Payment is SUBTRACTED here. It has been added (+) since
            // 2026-11-04 because this codebase read "Return" literally, as
            // money handed back to the agent. The client's own vocabulary
            // means something else, which is why every attempt to reason from
            // the account names produced the wrong sign.
            //
            // Josh, 2026-12-09: "Malilito si Bitoy talaga sir, kasi ung term
            // nya hindi yan ang tama. Basta sundin lang nya ung computation.
            // Iba kasi ung meaning ni Bitoy. Literal talaga."
            //
            // Do NOT flip this sign back based on the word "Return" or on the
            // particular text of the Return rows ("RETURN TO AGENT", "over
            // deduction", "reimbursement"). Those descriptions describe money
            // moving to the agent; the client still subtracts the account.
            // The formula above is the specification.
            //
            // Total Commission is DISPLAY ONLY and is never part of balance.
            'balance'            => $totalCashAdvance + $totalBackoutRepat
                                     - $totalReceivables - $totalReturnPayment
                                     - $totalPaymentForBalance,
            'usdToPhp'           => $converter->usdToPhpRate(),
        ];
    }

    /**
     * Per-agent ledger rows — Agent Ledger spec. Mirrors agentLedgerData()
     * (the single-agent view you land on when clicking an agent name) so the
     * summary table and the agent's own ledger always agree (Cyd 2026-09-26):
     *  - commission    : RELEASED agent-charged items on commission accounts
     *                    (Partial/Full/Fit to work/Contract/Deployed/Return);
     *                    Return rows are shown on the agent ledger but excluded
     *                    from Total Commission.
     *  - cash_advance  : RELEASED agent-charged items on cash-advance accounts
     *  - backout_repat : AgentDeduction rows (account = Deduction)
     *  - receivable    : received Receivable rows (account = Agents & Applicant Payment)
     *  - payments      : AgentDeduction Paid rows + payment amounts recorded
     *                    on expense transactions (card 130)
     *  - balance       = cash_advance + backout_repat − receivable + return_payment − payments
     *
     * NOTE: previously this counted PENDING expense items only, so any entry
     * that had already been Released showed as ₱0 here even though it appeared
     * in the agent's own ledger. Now both paths read the same RELEASED data.
     */
    private function buildReportRows($agents, CurrencyConverter $converter, ?int $agentId = null)
    {
        $agencyId = auth()->user()->agency_id;

        $commissionAccountIds = Account::where('agency_id', $agencyId)
            ->whereIn('name', self::RECEIVABLE_ACCOUNT_NAMES)
            ->pluck('id');
        $returnAccountIds = Account::where('agency_id', $agencyId)
            ->where('name', 'Return')
            ->pluck('id');
        $cashAdvanceAccountIds = Account::where('agency_id', $agencyId)
            ->whereIn('name', self::CASH_ADVANCE_ACCOUNT_NAMES)
            ->pluck('id');

        // Commission + Cash Advance: RELEASED agent-charged expense items.
        $items = $this->scopeQueryAgentsByBranch(ExpenseRequestItem::query())
            ->where('charge', 'agent')
            ->whereNotNull('agent_id')
            ->whereHas('expenseRequest', fn ($er) => $er->where('agency_id', $agencyId)->where('status', ExpenseRequest::STATUS_RELEASED))
            ->get(['id', 'agent_id', 'account_id', 'currency', 'amount', 'payment']);

        $commission = [];
        $cashAdvance = [];
        $returnPayment = [];
        foreach ($items as $item) {
            $agentKey = (int) $item->agent_id;
            $amount = $converter->toPhp((float) $item->amount, $item->currency);

            if ($cashAdvanceAccountIds->contains($item->account_id)) {
                $cashAdvance[$agentKey] = ($cashAdvance[$agentKey] ?? 0.0) + $amount;
            } elseif ($returnAccountIds->contains($item->account_id)) {
                // Return Payment (Cyd 2026-11-04): money returned to the agent.
                $returnPayment[$agentKey] = ($returnPayment[$agentKey] ?? 0.0) + $amount;
            } elseif ($commissionAccountIds->contains($item->account_id)) {
                // Net of payment, so the summary agrees with the agent ledger.
                $commission[$agentKey] = ($commission[$agentKey] ?? 0.0)
                    + $converter->toPhp($item->netAmount(), $item->currency);
            }
        }

        // Backout & Repat (Deduction) + Payments (Paid): AgentDeduction rows.
        $dedAgg = $this->scopeQueryAgentsByBranch(AgentDeduction::query())
            ->where('agency_id', $agencyId)
            ->whereNotNull('agent_id')
            ->select('agent_id', 'account')
            ->selectRaw('COALESCE(SUM(amount),0) as total')
            ->groupBy('agent_id', 'account')
            ->get();

        $backoutByAgent = [];
        $paidByAgent = [];
        foreach ($dedAgg as $d) {
            $key = (int) $d->agent_id;
            if ($d->account === AgentDeduction::ACCOUNT_DEDUCTION) {
                $backoutByAgent[$key] = (float) $d->total;
            } elseif ($d->account === AgentDeduction::ACCOUNT_PAID) {
                $paidByAgent[$key] = (float) $d->total;
            }
        }

        // Expense & Payment lines (Cyd 2026-11-04, card 130): a payment recorded
        // on a transaction counts as a payment on the ledger too. Complementary
        // to the approval-generated Paid rows (those already net out payment).
        // Released only (Josh 2026-12-16, card 6b220a58): "Released lng ang
        // bilangin." This query had no status filter, so payment amounts on
        // cancelled / pending / for_releasing requests were subtracted in the
        // summary row while the ledger (agentLedgerData) counts released only.
        // 4 agents, 6 rows, P73,200.00: 1054 P25,000 for_releasing; 1106 P12,500
        // cancelled + P12,500 pending; 1108 P5,000 cancelled + P10,000
        // for_releasing; 1114 P8,200 cancelled. Summary now matches the ledger.
        $expensePayments = $this->scopeQueryAgentsByBranch(ExpenseRequestItem::query())
            ->whereNotNull('agent_id')
            ->where('payment', '>', 0)
            ->whereHas('expenseRequest', fn ($er) => $er->where('agency_id', $agencyId)
                ->where('status', ExpenseRequest::STATUS_RELEASED))
            ->get(['agent_id', 'currency', 'payment']);

        foreach ($expensePayments as $p) {
            $key = (int) $p->agent_id;
            $paidByAgent[$key] = ($paidByAgent[$key] ?? 0.0)
                + $converter->toPhp((float) $p->payment, $p->currency);
        }

        // Receivables: received Receivable rows on the agents-payment account.
        $recAgg = $this->scopeQueryAgentsByBranch(Receivable::query())
            ->where('agency_id', $agencyId)
            ->whereNotNull('agent_id')
            ->where('account', 'Agents & Applicant Payment')
            ->where('status', Receivable::STATUS_RECEIVED)
            ->select('agent_id')
            ->selectRaw('COALESCE(SUM(amount),0) as total')
            ->groupBy('agent_id')
            ->get()
            ->keyBy('agent_id');

        // Previous Payment (Gulf only, card 6b056b38).
        //
        // Every previous-payment row counts as money PAID to the agent.
        //
        // The client's accounting rule (Cyd, 2026-12-03): commission is released
        // twice per applicant — once at FIT TO WORK, once at DEPLOYED — and the
        // amount deducted from each release to settle the agent's utang is the
        // PAYMENT. A row reading "<APPLICANT> PD FR. DEP COMM" is therefore a
        // payment, not a commission credit: the commission itself is the release
        // line in the Expenses module.
        //
        // An earlier change split these rows on the word COMM and credited
        // 1,527 of them (₱13.47M) to commission instead. That contradicted the
        // client's rule and moved agent 1106's payment from ₱349,912 to ₱45,200.
        // Reverted — do not reintroduce the split without the client restating
        // the rule.
        $previousPaymentsByAgent = [];
        $previousCommissionByAgent = [];
        $previousCashAdvanceByAgent = [];
        if (ModuleAccess::gulfOnly($agencyId)) {
            $prevRows = $this->scopeQueryAgentsByBranch(AgentPreviousPayment::query())
                ->where('agency_id', $agencyId)
                ->whereNotNull('agent_id')
                ->get(['agent_id', 'currency', 'amount', 'kind']);

            foreach ($prevRows as $p) {
                $key = (int) $p->agent_id;
                $php = $converter->toPhp((float) $p->amount, (string) $p->currency);

                // Split on the `kind` column, never on the description text.
                // See the note in buildReportRows().
                switch ($p->kind ?? AgentPreviousPayment::KIND_PAYMENT) {
                    case AgentPreviousPayment::KIND_COMMISSION:
                        $previousCommissionByAgent[$key] = ($previousCommissionByAgent[$key] ?? 0.0) + $php;
                        break;
                    case AgentPreviousPayment::KIND_CASH_ADVANCE:
                        $previousCashAdvanceByAgent[$key] = ($previousCashAdvanceByAgent[$key] ?? 0.0) + $php;
                        break;
                    default:
                        $previousPaymentsByAgent[$key] = ($previousPaymentsByAgent[$key] ?? 0.0) + $php;
                }
            }
        }

        return $agents
            ->filter(fn (Agent $a) => $agentId === null || (int) $a->id === (int) $agentId)
            ->map(function (Agent $agent) use ($commission, $cashAdvance, $returnPayment, $backoutByAgent, $paidByAgent, $recAgg, $previousPaymentsByAgent, $previousCommissionByAgent, $previousCashAdvanceByAgent) {
                $key = (int) $agent->id;
                // Commission released before go-live counts as commission.
                $comm    = (float) ($commission[$key] ?? 0)
                    + (float) ($previousCommissionByAgent[$key] ?? 0);
                // Imported pre-go-live cash advances are utang like any other.
                $ca      = (float) ($cashAdvance[$key] ?? 0)
                    + (float) ($previousCashAdvanceByAgent[$key] ?? 0);
                $ret     = (float) ($returnPayment[$key] ?? 0);
                $backout = (float) ($backoutByAgent[$key] ?? 0);
                $paid    = (float) ($paidByAgent[$key] ?? 0) + (float) ($previousPaymentsByAgent[$key] ?? 0);
                $recv    = (float) ($recAgg->get($agent->id)->total ?? 0);

                return [
                    'id'             => $agent->id,
                    'agent'          => $agent->name,
                    'branch'         => $agent->branch?->name ?? '-',
                    'commission'     => $comm,
                    'cash_advance'   => $ca,
                    'backout_repat'  => $backout,
                    'receivable'     => $recv,
                    'return_payment' => $ret,
                    // (Cyd 2026-12-06, Alejandra Torres) Previous Payment
                    // history is money paid, but it has no rows anywhere on a
                    // printed sheet, so folding it into `payments` made the
                    // column impossible to add up against the module. Split so
                    // the printed ledger shows the figure it actually
                    // subtracts. Balance is unchanged: same $paid either way.
                    'payments'       => $paid - (float) ($previousPaymentsByAgent[$key] ?? 0),
                    'prev_payments'  => (float) ($previousPaymentsByAgent[$key] ?? 0),
                    // CLIENT FINAL FORMULA (Josh 2026-12-09 7:13 PM):
                    // CA + BO - Receivable - Return - Payment - Previous Payment.
                    // Return is SUBTRACTED, not added. Commission is display
                    // only. See agentLedgerData() for the full explanation.
                    'balance'        => $ca + $backout - $recv - $ret - $paid,
                ];
            })
            ->sortBy('agent')
            ->values();
    }

    /**
     * Shared agent/applicant dropdown lists for the new-entry forms.
     */
    private function agentApplicantLists(): array
    {
        $agencyId = auth()->user()->agency_id;

        $agents = $this->scopeAgentsByBranch(Agent::where('agency_id', $agencyId))
            ->with('branch')
            ->orderBy('name')
            ->get();

        // (Cyd 2026-10-23) Applicants follow the Agent list: a branch account
        // only sees applicants whose agent is in its own branch (or a
        // shared/main-office agent), so an applicant only shows under its agent.
        // Cyd 2026-12-18: the dropdown shows full_name (First Middle Last), so
        // sort by the same order; sorting by last_name made it look unsorted.
        $applicants = $this->scopeApplicantsByBranch(Applicant::where('agency_id', $agencyId))
            ->orderBy('first_name')
            ->orderBy('last_name')
            ->orderBy('id')
            ->get(['id', 'agent_id', 'first_name', 'last_name']);

        return [$agents, $applicants];
    }

    /**
     * Agency isolation guard (404 on mismatch), matching Receivable pattern.
     */
    private function authorizeAgency(int $recordAgencyId): void
    {
        if ((int) $recordAgencyId !== (int) auth()->user()->agency_id) {
            abort(404);
        }
    }

    /**
     * Sum expense items, converting USD amounts to PHP via the converter.
     */
    private function sumItems($items, CurrencyConverter $converter): float
    {
        return (float) $items->sum(fn ($item) => $converter->toPhp((float) $item->amount, $item->currency));
    }
    /**
     * (Cyd 2026-09-28 #3) Main Office accounts must see ALL agents — they are
     * head-office users, not branch-scoped. Only non-main-office branch
     * accounts stay scoped to their own branch (+ shared/main-office agents).
     */
    private function ledgerBranchLocked(): bool
    {
        $user = auth()->user();

        // isBranchLocked() deliberately returns false for head-office accounts,
        // so a Main Office user is not "branch locked" by the app-wide rule.
        // isAgentLedgerMainOfficeOnly() names the two head-office accounts that
        // must still be scoped to their own (head-office) agent pool in this
        // module. Both cases reduce to "only my own branch's agents" below.
        return $user && ($user->isAgentLedgerMainOfficeOnly()
            || ($user->isBranchLocked() && ! $user->isMainOffice()));
    }

    /**
     * (Branch feature) Branch-locked users may only work with agents of their
     * own branch.
     *
     * (Cyd 2026-10-23, "Agents Report Module") Branch = *only* the agents
     * registered under their branch — unassigned (branch_id null) agents are
     * no longer pulled in here. Main Office accounts stay unlocked and see
     * every agent.
     */
    private function branchLockedAgentCondition($query): void
    {
        $user = auth()->user();
        $query->where('branch_id', $user->branch_id);
    }

    /** Applicants follow the Agent branch scope (branch users only). */
    private function scopeApplicantsByBranch($query)
    {
        return $query->when($this->ledgerBranchLocked(), fn ($q) => $q->whereHas('agent', fn ($a) => $this->branchLockedAgentCondition($a)));
    }

    private function scopeAgentsByBranch($query)
    {
        // Branch accounts: only the agents registered under their branch.
        return $query->when($this->ledgerBranchLocked(), fn ($q) => $q->where('branch_id', auth()->user()->branch_id));
    }

    /** For models that relate to agents via an agent_id column. */
    private function scopeQueryAgentsByBranch($query)
    {
        return $query->when($this->ledgerBranchLocked(), fn ($q) => $q->whereHas('agent', fn ($a) => $this->branchLockedAgentCondition($a)));
    }

    /** 404 when a branch-locked user touches an agent outside their scope. */
    private function authorizeAgentBranch(?Agent $agent): void
    {
        $user = auth()->user();
        if (! $user || ! $this->ledgerBranchLocked()) {
            return;
        }
        if (! $agent || (int) $agent->branch_id !== (int) $user->branch_id) {
            abort(404);
        }
    }

    /**
     * ?agent_id= from the URL is unvalidated input: a branch user could paste
     * another branch's id and have every tab filter on it. Resolve it inside
     * the caller's branch scope and 404 if it is not there.
     */
    private function authorizeAgentFilter(?string $agentId): void
    {
        if ($agentId === null || $agentId === '') {
            return;
        }

        $agent = $this->scopeAgentsByBranch(
            Agent::where('agency_id', auth()->user()->agency_id)
        )->find($agentId);

        $this->authorizeAgentBranch($agent);
    }

}
