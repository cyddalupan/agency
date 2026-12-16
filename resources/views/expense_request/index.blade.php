    @php
        $statusParam = $activeStatus;
    @endphp

@push('head')
<style>
    /* Cyd 2026-11-06 (card: Expense module "Particular and Status"):
       the Status column was widened so "For Releasing" stayed on one line.

       Cyd 2026-12-16: the list table measured 1,962px inside a 1,248px
       wrapper, so a horizontal scrollbar sat on top of the table. The table
       now fits the screen: fixed layout, percentage columns that shrink,
       and wrapping cells. Nothing may set a pixel min-width again. */
    .expense-table {
        width: 100%;
    }
    .expense-table-main {
        table-layout: fixed;
    }
    .expense-table th,
    .expense-table td {
        white-space: normal;
        overflow-wrap: break-word;
        word-break: normal;
        vertical-align: top;
    }
    /* Header labels are short words; never split them mid-word. */
    .expense-table thead th {
        font-size: 0.7rem;
        line-height: 1.15;
        overflow-wrap: normal;
        word-break: normal;
    }
    /* Column budget, written as percentages so the browser scales the
       whole table to its wrapper. Every column is listed, so none gets
       squeezed to a sliver. */
    .expense-table-main th:nth-child(1),  .expense-table-main td:nth-child(1)  { width: 3%; }   /* checkbox */
    .expense-table-main th:nth-child(2),  .expense-table-main td:nth-child(2)  { width: 6%; }   /* Ref# */
    .expense-table-main th:nth-child(3),  .expense-table-main td:nth-child(3)  { width: 5%; }   /* Date */
    .expense-table-main th:nth-child(4),  .expense-table-main td:nth-child(4)  { width: 6%; }   /* User */
    .expense-table-main th:nth-child(5),  .expense-table-main td:nth-child(5)  { width: 8%; }   /* Status */
    .expense-table-main th:nth-child(6),  .expense-table-main td:nth-child(6)  { width: 8%; }   /* Offices */
    .expense-table-main th:nth-child(7),  .expense-table-main td:nth-child(7)  { width: 10%; }  /* Applicant */
    .expense-table-main th:nth-child(8),  .expense-table-main td:nth-child(8)  { width: 10%; }  /* Agent */
    .expense-table-main th:nth-child(9),  .expense-table-main td:nth-child(9)  { width: 4%; }   /* Currency */
    .expense-table-main th:nth-child(10), .expense-table-main td:nth-child(10) { width: 7%; }   /* Amount */
    .expense-table-main th:nth-child(11), .expense-table-main td:nth-child(11) { width: 10%; }  /* Account */
    .expense-table-main th:nth-child(12), .expense-table-main td:nth-child(12) { width: 5%; }   /* Country */
    .expense-table-main th:nth-child(13), .expense-table-main td:nth-child(13) { width: 12%; }  /* Particular */
    .expense-table-main th:nth-child(14), .expense-table-main td:nth-child(14) { width: 5%; }   /* Charge */
    .expense-table-main th:last-child, .expense-table-main td:last-child { width: 9%; }   /* Review */
    /* Status: percentage (not a pixel min-width) so the table can shrink
       on 1280-1366px screens without a scrollbar. */
    .expense-table th.col-status,
    .expense-table td.col-status {
        white-space: nowrap;
    }
    .expense-table-main th.col-status,
    .expense-table-main td.col-status {
        width: 8%;
    }
    .expense-table .particular-text {
        display: block;
        max-width: none;
        white-space: normal;
        overflow-wrap: anywhere;
        word-break: break-word;
    }
    .expense-table tbody td {
        overflow-wrap: anywhere;
    }
    /* The action buttons are nowrap by design; let them shrink and stack so
       the Review column cannot push the table wider than its wrapper. */
    .expense-table-main td:last-child .flex {
        flex-wrap: wrap;
        gap: 0.25rem;
    }
    .expense-table-main td:last-child .btn {
        max-width: 100%;
        height: auto;
        min-height: 0;
        padding-top: 0.15rem;
        padding-bottom: 0.15rem;
        white-space: normal;
        line-height: 1.1;
    }
</style>
@endpush

@extends('layouts.app')

@section('title', 'Expenses & Payments')

@section('content')
<div class="w-full">

    {{-- (Josh, 2026-11-08) Only Admin + Accounting see the money totals;
         everyone else keeps the module but gets the two count cards only. --}}
    @php
        $showFinancialTotals = auth()->user()->canSeeFinancialTotals();
    @endphp

    {{-- Header --}}
    <div class="card bg-gradient-to-br from-primary via-primary/80 to-secondary text-primary-content shadow-lg mb-6 card-lift">
        <div class="card-body p-6 flex flex-row items-center justify-between">
            <div>
                <h1 class="text-3xl font-bold">💸 Expenses &amp; Payments</h1>
                <p class="opacity-80 mt-1">Track and manage expenses</p>
            </div>
            <div class="flex items-center gap-2">
                <a href="{{ route('expense_request.bulk') }}" class="btn btn-outline btn-sm shadow-md" title="Bulk upload expense requests from CSV">
                    <span>📥</span> Bulk Upload
                </a>
                <a href="{{ route('expense_request.create') }}" class="btn btn-secondary btn-sm shadow-md">+ New Expense Request</a>
            </div>
        </div>
    </div>

    {{-- Status tabs (Toybits 2026-08-18): filter the table by payment status.
         Cyd 2026-11-01 (card 125): the tabs are the priority — they now sit directly
         under the header, and the statistics / encoder filters live in a row below. --}}
    <div class="status-tabs mb-4">
        <div class="card bg-base-100 shadow-md border border-base-200">
            <div class="card-body p-2.5">
                <div class="flex flex-nowrap items-center gap-1.5 overflow-x-auto pb-0.5" role="tablist">
                    {{-- All --}}
                    <a href="{{ route('expense_request.index', array_filter(['encoder' => $activeEncoder])) }}"
                       class="inline-flex items-center gap-1.5 px-3.5 py-2 rounded-full text-sm font-semibold whitespace-nowrap shrink-0 transition-all duration-200 {{ $activeStatus === null ? 'bg-[#0f1724] text-white shadow-md ring-2 ring-primary/60' : 'bg-base-200/70 text-base-content/70 hover:bg-base-200 hover:text-base-content' }}">
                        <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M4 6h16M4 12h16M4 18h16"/></svg>
                        All
                        <span class="badge badge-sm {{ $activeStatus === null ? 'badge-primary' : 'badge-ghost' }}">{{ $totalRequests }}</span>
                    </a>

                    @php
                        $tabStyles = [
                            'pending'       => ['active' => 'bg-amber-500 text-white shadow-md shadow-amber-500/40 ring-2 ring-amber-300/70',          'badge' => 'badge-warning'],
                            'approved'      => ['active' => 'bg-sky-500 text-white shadow-md shadow-sky-500/40 ring-2 ring-sky-300/70',             'badge' => 'badge-info'],
                            'for_releasing' => ['active' => 'bg-violet-500 text-white shadow-md shadow-violet-500/40 ring-2 ring-violet-300/70',    'badge' => 'badge-primary'],
                            'released'      => ['active' => 'bg-emerald-500 text-white shadow-md shadow-emerald-500/40 ring-2 ring-emerald-300/70', 'badge' => 'badge-success'],
                            'cancelled'     => ['active' => 'bg-rose-500 text-white shadow-md shadow-rose-500/40 ring-2 ring-rose-300/70',          'badge' => 'badge-error'],
                        ];
                        $tabIcons = [
                            'pending'       => '<path stroke-linecap="round" stroke-linejoin="round" d="M12 6v6l4 2"/><circle cx="12" cy="12" r="9"/>',
                            'approved'      => '<path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7"/>',
                            'for_releasing' => '<path stroke-linecap="round" stroke-linejoin="round" d="M13 7l5 5-5 5M6 12h12"/>',
                            'released'      => '<path stroke-linecap="round" stroke-linejoin="round" d="M3 6h18M3 10h18M3 14h18M3 18h18"/><path stroke-linecap="round" stroke-linejoin="round" d="M7 2l2 2M17 2l2 2"/>',
                            'cancelled'     => '<path stroke-linecap="round" stroke-linejoin="round" d="M6 6l12 12M18 6L6 18"/>',
                        ];
                    @endphp

                    @foreach(\App\Models\ExpenseRequest::STATUSES as $statusKey)
                        @php
                            $isActive = $activeStatus === $statusKey;
                        @endphp
                        <a href="{{ route('expense_request.index', array_filter(['status' => $statusKey, 'encoder' => $activeEncoder])) }}"
                           class="inline-flex items-center gap-1.5 px-3.5 py-2 rounded-full text-sm font-semibold whitespace-nowrap shrink-0 transition-all duration-200 {{ $isActive ? $tabStyles[$statusKey]['active'] : 'bg-base-200/70 text-base-content/70 hover:bg-base-200 hover:text-base-content' }}">
                            <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">{!! $tabIcons[$statusKey] !!}</svg>
                            {{ \App\Models\ExpenseRequest::STATUS_LABELS[$statusKey] }}
                            <span class="badge badge-sm {{ $isActive ? 'bg-white/20 text-white border border-white/30' : $tabStyles[$statusKey]['badge'] }}">{{ $statusCounts[$statusKey] }}</span>
                        </a>
                    @endforeach

                                    </div>

                {{-- Statistics / encoder filters (Cyd 2026-11-01, card 125): the tabs are the
                     priority, so these move to their own row underneath them. --}}
                <div class="mt-2.5 pt-2.5 border-t border-base-200 flex flex-wrap items-center gap-x-4 gap-y-2">
                    {{-- Dashboard status selector (Toybits 2026-09-23): tick which statuses show in the summary card above.
                         (Josh, 2026-11-08) Only shown to users who can see the money totals card. --}}
                    @if($showFinancialTotals)
                    <div class="flex flex-wrap items-center gap-x-3 gap-y-2">
                        <span class="text-xs font-semibold opacity-60 whitespace-nowrap">📊 Dashboard totals:</span>
                        @foreach(\App\Models\ExpenseRequest::STATUSES as $statusKey)
                            <label class="inline-flex items-center gap-2 text-xs font-medium cursor-pointer whitespace-nowrap rounded-full border border-base-300 bg-base-100 px-3 py-1 hover:bg-base-200 transition-colors" title="Show {{ \App\Models\ExpenseRequest::STATUS_LABELS[$statusKey] }} in the summary">
                                <input type="checkbox" class="checkbox checkbox-xs checkbox-primary status-filter" data-status="{{ $statusKey }}" checked>
                                {{ \App\Models\ExpenseRequest::STATUS_LABELS[$statusKey] }}
                            </label>
                        @endforeach
                    </div>
                    @endif

                    {{-- Encoder filter (Toybits 2026-10-07): narrow to one encoder, keeps the active status tab. --}}
                    @if($encoders->count())
                        <div class="flex flex-wrap items-center gap-2">
                            <form method="GET" action="{{ route('expense_request.index') }}" class="flex items-center gap-2">
                                @if($statusParam)
                                    <input type="hidden" name="status" value="{{ $statusParam }}">
                                @endif
                                <label for="encoder-filter" class="text-xs font-semibold opacity-60 whitespace-nowrap">🔎 Encoder:</label>
                                <select name="encoder" id="encoder-filter" class="select select-xs select-bordered" onchange="this.form.submit()">
                                    <option value="">All</option>
                                    @foreach($encoders as $encoder)
                                        <option value="{{ $encoder->id }}" @selected((string) $activeEncoder === (string) $encoder->id)>{{ $encoder->name }}</option>
                                    @endforeach
                                </select>
                                @if($activeEncoder)
                                    <a href="{{ route('expense_request.index', array_filter(['status' => $statusParam])) }}" class="btn btn-ghost btn-xs" title="Clear encoder filter">✕</a>
                                @endif
                            </form>
                        </div>
                    @endif
                </div>
            </div>
        </div>
    </div>

    {{-- Summary --}}
    <div class="grid grid-cols-1 {{ $showFinancialTotals ? 'md:grid-cols-3' : 'md:grid-cols-2' }} gap-4 mb-6">
        <div class="card bg-base-100 shadow-md">
            <div class="card-body">
                <p class="text-sm opacity-60">🧾 Requests</p>
                <p class="text-2xl font-bold">{{ $totalRequests }}</p>
            </div>
        </div>
        @if($showFinancialTotals)
        <div class="card bg-base-100 shadow-md">
            <div class="card-body">
                {{-- (Josh 2026-11-11, card 6af3ea66) Headline shows RELEASED only.
                     The per-status lines below still break down the full set. --}}
                <p class="text-sm opacity-60">💰 PHP Total <span class="opacity-60">(Released)</span></p>
                <p class="text-2xl font-bold">{{ peso($releasedPhpTotal) }}</p>
                <p class="text-xs opacity-60">USD: ${{ number_format($releasedUsdTotal, 2) }} ≈ {{ peso($releasedTotalAmount) }}</p>
                @php
                    $statusIcons = [
                        'pending'       => '⏳',
                        'approved'      => '🟡',
                        'for_releasing' => '🟣',
                        'released'      => '✅',
                        'cancelled'     => '❌',
                    ];
                @endphp
                <div class="mt-2 pt-2 border-t border-base-200 text-xs opacity-70 space-y-0.5">
                    {{-- Toybits 2026-09-23: one line per status (now incl. Cancelled);
                         the right-side selector shows/hides each by data-status-summary. --}}
                    @foreach($statusTotals as $statusKey => $st)
                        <p class="status-summary" data-status-summary="{{ $statusKey }}">
                            {{ $statusIcons[$statusKey] }} {{ \App\Models\ExpenseRequest::STATUS_LABELS[$statusKey] }}:
                            {{ peso($st['PHP']) }}
                            <span class="opacity-50">(USD ${{ number_format($st['USD'], 2) }})</span>
                            <span class="badge badge-xs badge-ghost">{{ $st['count'] }}</span>
                        </p>
                    @endforeach
                    <p class="pt-1">🏢 Office: {{ peso($chargeTotals['office'] ?? 0) }} · 🧑 Agent: {{ peso($chargeTotals['agent'] ?? 0) }}</p>
                </div>
            </div>
        </div>
        @endif
        <div class="card bg-base-100 shadow-md">
            <div class="card-body">
                <p class="text-sm opacity-60">✅ Released</p>
                <p class="text-2xl font-bold text-success">{{ $statusCounts['released'] ?? 0 }}</p>
            </div>
        </div>
    </div>

    {{-- Success flash --}}
    @if(session('success'))
        <div class="alert alert-success shadow-md mb-4">
            <span>✅ {{ session('success') }}</span>
        </div>
    @endif

    {{-- Requests table --}}
    <div class="card bg-base-100 shadow-md">
        <div class="card-body">
            <h3 class="font-bold mb-3">Expense Requests</h3>
            @if($requests->count())
                {{-- Toolbar row (Cyd 2026-11-04): the search bar sits in line with Bulk Update. --}}
                <div class="flex flex-wrap items-center gap-2 mb-3">
                    @if(auth()->user()->canChangeExpenseStatus())
                    {{-- Batch status update toolbar (Toybits 2026-08-31) --}}
                    <form method="POST" action="{{ route('expense_request.bulk_status') }}" id="bulk-status-form" class="flex-1 min-w-[360px]">
                        @csrf
                        <div class="flex flex-wrap items-center gap-2 bg-base-200/60 rounded-lg px-3 py-2">
                            <span class="text-sm font-semibold">⚡ Bulk update:</span>
                            <select name="status" class="select select-sm select-bordered" required>
                                <option value="" disabled selected>Change status to…</option>
                                @foreach(\App\Models\ExpenseRequest::STATUSES as $statusKey)
                                    <option value="{{ $statusKey }}">{{ \App\Models\ExpenseRequest::STATUS_LABELS[$statusKey] }}</option>
                                @endforeach
                            </select>
                            <button type="submit" class="btn btn-sm btn-primary" id="bulk-apply-btn" disabled>Apply to selected</button>
                            <span id="bulk-selected-count" class="text-sm opacity-60 ml-auto">0 selected</span>
                        </div>
                        {{-- Live per-status totals for the ticked transactions (Toybits 2026-09-23). --}}
                        <div id="selected-status-totals" class="hidden mt-2 flex flex-wrap items-center gap-x-4 gap-y-1 bg-emerald-50 border border-emerald-200 rounded-lg px-3 py-2 text-sm">
                            <span class="font-semibold text-emerald-700">🧮 Selected totals:</span>
                            @foreach(\App\Models\ExpenseRequest::STATUSES as $statusKey)
                                <span class="sel-status-total hidden" data-sel-status="{{ $statusKey }}" data-label="{{ \App\Models\ExpenseRequest::STATUS_LABELS[$statusKey] }}">{{ \App\Models\ExpenseRequest::STATUS_LABELS[$statusKey] }}: ₱0.00</span>
                            @endforeach
                        </div>
                    </form>
                    @endif

                    {{-- Search (Cyd 2026-11-04): inline with the Bulk Update toolbar. --}}
                    <form method="GET" action="{{ route('expense_request.index') }}" class="flex flex-wrap items-center gap-2">
                        @if($statusParam)
                            <input type="hidden" name="status" value="{{ $statusParam }}">
                        @endif
                        @if($activeEncoder)
                            <input type="hidden" name="encoder" value="{{ $activeEncoder }}">
                        @endif
                        <div class="join">
                            <input type="search" name="q" value="{{ $activeSearch }}" class="input input-sm input-bordered join-item w-64"
                                   placeholder="🔎 Search ref#, agent, applicant, particular…" autocomplete="off">
                            <button type="submit" class="btn btn-sm btn-primary join-item">Search</button>
                        </div>
                        @if($activeSearch !== '')
                            <a href="{{ route('expense_request.index', array_filter(['status' => $statusParam, 'encoder' => $activeEncoder])) }}" class="btn btn-ghost btn-sm">✕ Clear</a>
                            <span class="text-xs opacity-60">{{ $requests->count() }} request(s) match “{{ $activeSearch }}”</span>
                        @endif
                    </form>
                </div>
                <div class="overflow-x-auto">
                    <table class="table table-sm expense-table expense-table-main">
                        <thead>
                            <tr class="bg-base-200/70">
                                @if(auth()->user()->canChangeExpenseStatus())
                                    <th class="w-8"><input type="checkbox" id="select-all" class="checkbox checkbox-sm checkbox-primary" title="Select all"></th>
                                @endif
                                <th>Ref#</th>
                                <th>Date</th>
                                <th>User</th>
                                {{-- Cyd 2026-11-06 (card: Particular and Status): widen so "For Releasing" fits on one line --}}
                                <th class="col-status">Status</th>
                                {{-- Card "GULF: Expense and Payment > Remove header Branch"
                                     (Cyd 2026-12-04). The client's wording was "remove the
                                     header Branch" because "Branch and Office are the same"
                                     and the column should read Offices. Taken literally the
                                     column would vanish and drop the branch names: Branch
                                     carries real data on 1,029 items while Offices has no
                                     source in this system and is empty on 26,527 of 27,561.
                                     So the single populated column is renamed and the empty
                                     duplicate is gone - one header, Offices, same values. --}}
                                <th>Offices</th>
                                <th>Applicant</th>
                                <th>{{ agent_term() }}</th>
                                <th>Currency</th>
                                <th class="text-right">Amount</th>
                                <th>Account</th>
                                <th>Country</th>
                                {{-- Cyd 2026-11-06 (card: Particular and Status): shorten the column; the rest wraps --}}
                                <th class="col-particular">Particular / Description</th>
                                <th>Charge</th>
                                @if(in_array(auth()->user()->user_type, ['super_admin', 'admin', 'billing']))
                                    <th>Review</th>
                                @endif
                            </tr>
                        </thead>
                        <tbody>
                            @foreach($requests as $request)
                                @foreach($request->items as $item)
                                    @php
                                        // Duplicate = same fingerprint as an earlier entry (Cyd 2026-10-23);
                                        // only the repeat is coloured, the original stays clean.
                                        $isDup = in_array((int) $item->id, $duplicateItemIds, true);
                                    @endphp
                                    <tr class="{{ $isDup ? 'duplicate-row bg-warning/25' : '' }}">
                                        {{-- One checkbox per transaction (Cyd 2026-10-23): a request can hold
                                             several transactions and they are approved one at a time. --}}
                                        @if(auth()->user()->canChangeExpenseStatus())
                                            <td>
                                                <input type="checkbox" name="item_ids[]" value="{{ $item->id }}" form="bulk-status-form" class="checkbox checkbox-sm checkbox-primary request-checkbox"
                                                       data-status="{{ $item->status }}"
                                                       data-php="{{ $item->currency === 'PHP' ? (float) ($item->amount - ($item->payment ?? 0)) : 0 }}"
                                                       data-usd="{{ $item->currency === 'USD' ? (float) ($item->amount - ($item->payment ?? 0)) : 0 }}"
                                                       title="Select transaction of {{ $request->reference_no }}">
                                            </td>
                                        @endif
                                        @if($loop->first)
                                            @php
                                                // Josh 2026-11-02: the badge names the transaction it repeats
                                                // and sits next to the Ref# instead of the Applicant cell.
                                                $dupInfo = null;
                                                foreach ($request->items as $reqItem) {
                                                    $dupInfo = $duplicateOrigins[(int) $reqItem->id] ?? null;
                                                    if ($dupInfo) {
                                                        break;
                                                    }
                                                }
                                            @endphp
                                            <td class="font-mono" rowspan="{{ $request->items->count() }}">
                                                {{ $request->reference_no }}
                                                @if($dupInfo)
                                                    @php
                                                        $dupGroupKey = null;
                                                        foreach ($request->items as $reqItem) {
                                                            if (isset($duplicateGroupByItem[(int) $reqItem->id])) {
                                                                $dupGroupKey = $duplicateGroupByItem[(int) $reqItem->id];
                                                                break;
                                                            }
                                                        }
                                                    @endphp
                                                    <button type="button"
                                                            class="duplicate-badge badge badge-sm badge-warning ml-1 whitespace-nowrap align-middle cursor-pointer hover:brightness-95 focus:outline-none focus:ring-2 focus:ring-warning/60"
                                                            title="{{ ($dupInfo['same_request'] ? 'This line repeats another line on the same request (date, account, amount, particular)' : 'Same entry as the earlier transaction ' . $dupInfo['ref']) . '. Click to see the duplicate transactions.' }}"
                                                            @if($dupGroupKey) onclick="document.getElementById('{{ $dupGroupKey }}').showModal()" @endif>
                                                        Duplicate{{ (! $dupInfo['same_request'] && $dupInfo['ref']) ? ' of ' . $dupInfo['ref'] : ' line' }}
                                                    </button>
                                                @endif
                                            </td>
                                            <td rowspan="{{ $request->items->count() }}" title="{{ \App\Support\Display::recordedCompactTitle($request->date, $request->created_at) }}">{{ \App\Support\Display::recordedCompact($request->date, $request->created_at) }}</td>
                                            <td rowspan="{{ $request->items->count() }}">{{ $request->user?->name ?? $request->user?->username ?? '—' }}</td>
                                        @endif
                                        <td class="col-status">
                                            {{-- Per-transaction status (Cyd 2026-10-23) --}}
                                            <span class="badge badge-sm {{ $item->statusBadge() }}">{{ $item->statusLabel() }}</span>
                                        </td>
                                        {{-- Card 6b1146a3 (feedback 2026-12-03): a Main Office
                                             request can hold lines on DIFFERENT branches
                                             (Ref 29116). The column used to print the
                                             request header's branch, which is null for those,
                                             so the whole request looked branch-less. Show the
                                             line's own branch; fall back to the header. --}}
                                        <td>{{ $item->branch?->name ?? $request->branch?->name ?? '—' }}</td>
                                        <td>{{-- Card 6af82fef: full name (First Middle Last Suffix). --}}{{ $item->applicant ? $item->applicant->full_name : '—' }}</td>
                                        <td>{{ $item->agent?->name ?? '—' }}</td>
                                        <td>{{ $item->currency }}</td>
                                        <td class="text-right font-semibold">
                                            {{-- Card 6b06ddc2: a zero-amount line is NOT a blank cell and
                                                 NOT the same thing as a real 0.00 currency amount.
                                                 Measured live: 109 items carry amount 0.00. 78 are
                                                 explicit REPLACEMENT / Repat entries where nothing was
                                                 disbursed; 31 are "OFFSET" lines that state a peso amount
                                                 in their particular while the column is zero. Rendering
                                                 "P0.00" for those reads as a zero expense; the dash says
                                                 "no value recorded here" and points at the Particular. --}}
                                            @if((float) $item->amount === 0.0 && (float) ($item->payment ?? 0) === 0.0)
                                                <span class="opacity-50" title="No amount recorded on this line. See Particular.">—</span>
                                            @else
                                                {{ money((float) ($item->amount - ($item->payment ?? 0)), $item->currency) }}
                                            @endif
                                            @if((float) ($item->payment ?? 0) > 0)
                                                <span class="block text-xs font-normal opacity-60" title="Original {{ number_format((float) $item->amount, 2) }} less payment {{ number_format((float) $item->payment, 2) }}">
                                                    gross {{ number_format((float) $item->amount, 2) }} − pay {{ number_format((float) $item->payment, 2) }}
                                                </span>
                                            @endif
                                        </td>
                                        <td>{{ $item->account?->name ?? '—' }}</td>
                                        <td>{{ $item->country?->name ?? '—' }}</td>
                                        <td class="col-particular">
                                            <span class="particular-text">{{ $item->particular ?? '—' }}</span>
                                        </td>
                                        <td>
                                            <span class="badge badge-sm {{ $item->charge === 'office' ? 'badge-ghost' : 'badge-info' }}">
                                                {{ $item->charge }}
                                            </span>
                                        </td>
                                        @if(in_array(auth()->user()->user_type, ['super_admin', 'admin', 'billing']) && $loop->first)
                                            <td rowspan="{{ $request->items->count() }}">
                                                <div class="flex items-center gap-2">
                                                    <a href="{{ route('expense_request.show', $request) }}" class="btn btn-xs btn-ghost whitespace-nowrap inline-flex items-center gap-1">Review →</a>
                                                    {{-- Admin + Accounting may edit (Cyd 2026-11-01) --}}
                                                    @if(auth()->user()->canEditTransaction($request))
                                                        <a href="{{ route('expense_request.edit', $request) }}" class="btn btn-xs btn-outline whitespace-nowrap">✏️ Edit</a>
                                                    @endif
                                                    {{-- Admin-only delete (Cyd 2026-10-24) --}}
                                                    @if(in_array(auth()->user()->user_type, ['super_admin', 'admin'], true))
                                                        <button type="button" class="btn btn-xs btn-error btn-outline"
                                                                onclick="document.getElementById('delete-request-{{ $request->id }}').showModal()">Delete</button>
                                                    @endif
                                                </div>
                                            </td>
                                        @endif
                                    </tr>
                                @endforeach
                                @if($request->items->isEmpty())
                                    <tr>
                                        @if(auth()->user()->canChangeExpenseStatus())
                                            <td>
                                                <input type="checkbox" name="ids[]" value="{{ $request->id }}" form="bulk-status-form" class="checkbox checkbox-sm checkbox-primary request-checkbox"
                                                       data-status="{{ $request->status }}" data-php="0" data-usd="0"
                                                       title="Select {{ $request->reference_no }}">
                                            </td>
                                        @endif
                                        <td class="font-mono">{{ $request->reference_no }}</td>
                                        <td title="{{ \App\Support\Display::recordedCompactTitle($request->date, $request->created_at) }}">{{ \App\Support\Display::recordedCompact($request->date, $request->created_at) }}</td>
                                        <td>{{ $request->user?->name ?? $request->user?->username ?? '—' }}</td>
                                        @php $showReview = in_array(auth()->user()->user_type, ['super_admin', 'admin', 'billing'], true); @endphp
                                        <td colspan="{{ $showReview ? 10 : 10 }}" class="opacity-50">No line items</td>
                                        @if($showReview)
                                            <td>
                                                <div class="flex items-center gap-2">
                                                    <a href="{{ route('expense_request.show', $request) }}" class="btn btn-xs btn-ghost whitespace-nowrap inline-flex items-center gap-1">Review →</a>
                                                    @if(in_array(auth()->user()->user_type, ['super_admin', 'admin'], true))
                                                        <button type="button" class="btn btn-xs btn-error btn-outline"
                                                                onclick="document.getElementById('delete-request-{{ $request->id }}').showModal()">Delete</button>
                                                    @endif
                                                </div>
                                            </td>
                                        @endif
                                    </tr>
                                @endif

                            @endforeach
                        </tbody>
                    </table>
                </div>

                @if($requests->hasPages())
                    <div class="mt-4">{{ $requests->links() }}</div>
                @endif
            @else
                @if($activeSearch !== '')
                    <p class="opacity-60">No transactions match “{{ $activeSearch }}”.
                        <a href="{{ route('expense_request.index', array_filter(['status' => $statusParam, 'encoder' => $activeEncoder])) }}" class="link link-primary">Clear search</a>.</p>
                @else
                    <p class="opacity-60">No expense requests yet. <a href="{{ route('expense_request.create') }}" class="link link-primary">Create one</a>.</p>
                @endif
            @endif

            {{-- Duplicate detail dialogs (Josh 2026-11-04): clicking the badge lists
                 every transaction that shares the same fingerprint. --}}
            @foreach($duplicateGroups as $groupKey => $group)
                <dialog id="{{ $groupKey }}" class="modal">
                    <div class="modal-box w-11/12 max-w-5xl">
                        <h3 class="font-bold text-lg">Duplicate transactions</h3>
                        <p class="text-sm opacity-70 mt-1">
                            {{ count($group['items']) }} entries share the same date, branch, applicant, account, currency and amount.
                            The highlighted row is the repeat.
                        </p>
                        <div class="overflow-x-auto mt-3">
                            <table class="table table-sm expense-table">
                                <thead>
                                    <tr class="bg-base-200/70">
                                        <th>Ref#</th>
                                        <th>Date</th>
                                        <th class="col-status">Status</th>
                                        <th>Applicant</th>
                                        <th>{{ agent_term() }}</th>
                                        <th class="text-right">Amount</th>
                                        <th>Account</th>
                                        <th class="col-particular">Particular / Description</th>
                                        <th>Encoded</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach($group['items'] as $member)
                                        <tr class="{{ $member['is_original'] ? '' : 'bg-warning/25' }}">
                                            <td class="font-mono whitespace-nowrap">
                                                {{ $member['ref'] ?? '—' }}
                                                <span class="badge badge-xs ml-1 {{ $member['is_original'] ? 'badge-ghost' : 'badge-warning' }}">
                                                    {{ $member['is_original'] ? 'Original' : 'Duplicate' }}
                                                </span>
                                            </td>
                                            <td class="whitespace-nowrap">{{ $member['date'] ?? '—' }}</td>
                                            <td class="col-status"><span class="badge badge-sm {{ $member['status_badge'] }}">{{ $member['status_label'] }}</span></td>
                                            <td>{{ $member['applicant'] ?? '—' }}</td>
                                            <td>{{ $member['agent'] ?? '—' }}</td>
                                            <td class="text-right font-semibold whitespace-nowrap">
                                                {{ money($member['amount'] - $member['payment'], $member['currency']) }}
                                            </td>
                                            <td>{{ $member['account'] ?? '—' }}</td>
                                            <td class="col-particular"><span class="particular-text">{{ $member['particular'] ?? '—' }}</span></td>
                                            <td class="whitespace-nowrap opacity-70">{{ $member['created_at'] ?? '—' }}</td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                        <div class="modal-action">
                            <button type="button" class="btn btn-ghost" onclick="this.closest('dialog').close()">Close</button>
                        </div>
                    </div>
                    <form method="dialog" class="modal-backdrop"><button>close</button></form>
                </dialog>
            @endforeach

            {{-- Admin-only delete dialogs (Cyd 2026-10-24): the reason is stored on the status history. --}}
            @if(in_array(auth()->user()->user_type, ['super_admin', 'admin'], true))
                @foreach($requests as $request)
                    <dialog id="delete-request-{{ $request->id }}" class="modal">
                        <div class="modal-box">
                            <h3 class="font-bold text-lg">Delete {{ $request->reference_no }}?</h3>
                            <p class="text-sm opacity-70 mt-1">The transaction is hidden from every list (soft delete). Tell us why.</p>
                            <form method="POST" action="{{ route('expense_request.destroy', $request) }}" class="mt-4 space-y-3">
                                @csrf
                                @method('DELETE')
                                <textarea name="reason" class="textarea textarea-bordered w-full" rows="3" required placeholder="Reason for deleting this transaction"></textarea>
                                <div class="modal-action">
                                    <button type="button" class="btn btn-ghost" onclick="this.closest('dialog').close()">Cancel</button>
                                    <button type="submit" class="btn btn-error">Delete</button>
                                </div>
                            </form>
                        </div>
                    </dialog>
                @endforeach
            @endif
        </div>
    </div>
</div>
@endsection

@push('scripts')
{{-- Dashboard status selector (all users): tick which statuses show in the summary above. --}}
<script>
document.addEventListener('DOMContentLoaded', function () {
    const statusFilters = document.querySelectorAll('.status-filter');

    window.__enabledStatuses = function () {
        const set = {};
        statusFilters.forEach(function (f) { set[f.dataset.status] = f.checked; });
        return set;
    };
    window.__applyStatusFilter = function () {
        const enabled = window.__enabledStatuses();
        document.querySelectorAll('[data-status-summary]').forEach(function (el) {
            el.classList.toggle('hidden', !enabled[el.dataset.statusSummary]);
        });
        if (window.__updateSelectedTotals) window.__updateSelectedTotals();
    };
    statusFilters.forEach(function (f) { f.addEventListener('change', window.__applyStatusFilter); });
    window.__applyStatusFilter();
});
</script>
@if(auth()->user()->canChangeExpenseStatus())
<script>
// Live per-status totals for the ticked transactions (Toybits 2026-09-23).
// Batch status update select-all + live count (Toybits 2026-08-31).
document.addEventListener('DOMContentLoaded', function () {
    const boxes = document.querySelectorAll('.request-checkbox');

    function fmtPeso(n) {
        return '\u20b1' + (n || 0).toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    }
    function fmtUsd(n) {
        return 'USD $' + (n || 0).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    }

    // Totals of the ticked transactions, grouped by status. Respects the
    // dashboard status selector (only enabled statuses are shown).
    window.__updateSelectedTotals = function () {
        const enabled = window.__enabledStatuses ? window.__enabledStatuses() : {};
        const php = {}, usd = {};
        document.querySelectorAll('.request-checkbox:checked').forEach(function (b) {
            const s = b.dataset.status;
            php[s] = (php[s] || 0) + parseFloat(b.dataset.php || '0');
            usd[s] = (usd[s] || 0) + parseFloat(b.dataset.usd || '0');
        });
        let any = false;
        document.querySelectorAll('.sel-status-total').forEach(function (el) {
            const s = el.dataset.selStatus;
            if (enabled[s]) {
                const p = php[s] || 0, u = usd[s] || 0;
                el.textContent = el.dataset.label + ': ' + fmtPeso(p) + (u ? ' (' + fmtUsd(u) + ')' : '');
                el.classList.remove('hidden');
                if (p > 0 || u > 0) any = true;
            } else {
                el.classList.add('hidden');
            }
        });
        const panel = document.getElementById('selected-status-totals');
        if (panel) panel.classList.toggle('hidden', !any);
    };

    const selectAll = document.getElementById('select-all');
    function updateBulk() {
        const checked = document.querySelectorAll('.request-checkbox:checked').length;
        const countEl = document.getElementById('bulk-selected-count');
        const applyBtn = document.getElementById('bulk-apply-btn');
        if (countEl) countEl.textContent = checked + ' selected';
        if (applyBtn) applyBtn.disabled = checked === 0;
        if (selectAll) {
            selectAll.checked = checked === boxes.length && boxes.length > 0;
            selectAll.indeterminate = checked > 0 && checked < boxes.length;
        }
    }
    if (selectAll) {
        selectAll.addEventListener('change', function () {
            boxes.forEach(function (b) { b.checked = selectAll.checked; });
            updateBulk();
            window.__updateSelectedTotals();
        });
    }
    boxes.forEach(function (b) {
        b.addEventListener('change', function () { updateBulk(); window.__updateSelectedTotals(); });
    });

    updateBulk();
    window.__updateSelectedTotals();
});
</script>
@endif
@endpush
