@extends('layouts.app')

@section('title', 'Agent Ledger — ' . $agent->name)

@section('content')
<div class="p-4 sm:p-6 space-y-6">

    {{-- Header: agent name + branch --}}
    <div class="card bg-gradient-to-br from-primary via-primary/80 to-secondary text-primary-content shadow-lg mb-6 card-lift">
        <div class="card-body py-5 px-6 flex flex-col sm:flex-row sm:items-center justify-between gap-4">
            <div>
                <a href="{{ route('agent_report.index') }}" class="opacity-60 text-xs hover:opacity-100 transition-opacity">← Back to Agents Report</a>
                <div class="flex items-center gap-4 mt-2">
                    <div class="avatar placeholder">
                        <div class="bg-base-100 text-primary rounded-full w-14 h-14">
                            <span class="text-xl font-extrabold">{{ strtoupper(substr($agent->name, 0, 1)) }}</span>
                        </div>
                    </div>
                    <div>
                        <p class="text-xs uppercase tracking-widest opacity-70 font-bold">AGENT LEDGER</p>
                        <h1 class="text-2xl font-extrabold mt-0.5">{{ $agent->name }}</h1>
                        <div class="flex items-center gap-2 mt-1">
                            <span class="badge badge-sm badge-primary border-0">🏢 {{ $agent->branch?->name ?? '—' }}</span>
                            <span class="opacity-60 text-sm">Branch</span>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <div class="flex justify-end -mt-2 mb-2">
        <a href="{{ route('agent_report.show.print', $agent->id) }}" target="_blank"
           class="btn btn-sm btn-outline btn-primary gap-2">🖨️ Print / Save as PDF</a>
    </div>

    {{-- Summary report --}}
    <div class="card bg-base-100 border border-base-300 shadow-sm">
        <div class="card-body p-5">
            <h2 class="font-bold text-lg mb-3 flex items-center gap-2">📋 Summary Report</h2>
            <div class="grid grid-cols-2 md:grid-cols-3 xl:grid-cols-4 gap-3">
                <div class="rounded-xl bg-base-200/60 p-3">
                    <p class="text-xs uppercase tracking-wide opacity-60 font-semibold">Total Commission</p>
                    <p class="text-lg font-extrabold text-primary mt-1">{{ peso($totalCommission) }}</p>
                </div>
                <div class="rounded-xl bg-base-200/60 p-3">
                    <p class="text-xs uppercase tracking-wide opacity-60 font-semibold">Total Cash Advance</p>
                    <p class="text-lg font-extrabold mt-1">{{ peso($totalCashAdvance) }}</p>
                </div>
                <div class="rounded-xl bg-base-200/60 p-3">
                    <p class="text-xs uppercase tracking-wide opacity-60 font-semibold">Total Backout &amp; Repat</p>
                    <p class="text-lg font-extrabold text-warning mt-1">{{ peso($totalBackoutRepat) }}</p>
                </div>
                <div class="rounded-xl bg-base-200/60 p-3">
                    <p class="text-xs uppercase tracking-wide opacity-60 font-semibold">Total Receivables</p>
                    <p class="text-lg font-extrabold text-error mt-1">{{ peso($totalReceivables) }}</p>
                </div>
                <div class="rounded-xl bg-base-200/60 p-3">
                    <p class="text-xs uppercase tracking-wide opacity-60 font-semibold">Total Return Payment</p>
                    <p class="text-lg font-extrabold text-success mt-1">{{ peso($totalReturnPayment) }}</p>
                </div>
                <div class="rounded-xl bg-base-200/60 p-3">
                    <p class="text-xs uppercase tracking-wide opacity-60 font-semibold">Total Payment</p>
                    <p class="text-lg font-extrabold text-info mt-1">{{ peso($totalPayment) }}</p>
                </div>
                {{-- (Cyd 2026-12-06, Alejandra Torres) This money was already in
                     the balance formula but had no box, so the four visible
                     totals did not add up to the balance and the client read
                     that as a wrong computation. ₱87,750 sat in a footnote
                     further down the page. Shown as its own card, and only
                     when non-zero, so it can be checked against the figure
                     that is actually subtracted. --}}
                @if(($previousPaymentOnlyTotal ?? 0) > 0)
                    <div class="rounded-xl bg-base-200/60 p-3 ring-1 ring-base-300">
                        <p class="text-xs uppercase tracking-wide opacity-60 font-semibold">
                            Total Payment <span class="normal-case opacity-80">(Previous Payment history)</span>
                        </p>
                        <p class="text-lg font-extrabold text-info mt-1">{{ peso($previousPaymentOnlyTotal) }}</p>
                        <p class="text-[11px] leading-snug opacity-60 mt-1">
                            Imported before go-live. Counted in the balance, not listed in the Payment table.
                        </p>
                    </div>
                @endif
                <div class="rounded-xl bg-base-200 p-3">
                    <p class="text-xs uppercase tracking-wide opacity-60 font-semibold">Total Balance / Net Payable</p>
                    <p class="text-lg font-extrabold mt-1 {{ $balance < 0 ? 'text-error' : 'text-success' }}">{{ peso($balance) }}</p>
                </div>
            </div>
            <p class="text-xs opacity-50 mt-3">
                Balance / Net Payable = Cash Advance + Backout &amp; Repat
                − Total Receivables − Total Return Payment
                − Total Payment
                @if(($previousPaymentOnlyTotal ?? 0) > 0)
                    − Total Payment (Previous Payment history)
                @endif
                · Total Commission is display only · USD converted at {{ number_format($usdToPhp, 2) }} PHP/USD
            </p>
        </div>
    </div>

    {{-- Table 1: Released Commission --}}
    <div class="card bg-base-100 border border-base-300 shadow-sm overflow-hidden">
        <div class="card-body p-0">
            <div class="px-5 py-4 flex items-center justify-between border-b border-base-200">
                <h2 class="font-bold flex items-center gap-2">💰 Released Commission</h2>
                <span class="badge badge-primary badge-sm">Total: {{ peso($totalCommission) }}</span>
            </div>
            {{-- Card "Agent ledgers Table display", item 2. Commission here is
                 NET: netAmount() is amount minus any payment already handed to
                 the agent on the same line, so a released voucher whose partial
                 payment was recorded elsewhere does not appear to pay the agent
                 twice. The Amount column still shows the gross line amount, so
                 the footer can legitimately read less than the column adds up
                 to on the 10 agents (17 rows) that have such a payment. Say so
                 here rather than let a client add up the column and think the
                 total is wrong. --}}
            <div class="px-5 py-2 border-b border-base-200 bg-base-200/40">
                <p class="text-xs opacity-70">
                    Total is net of any payment already released to the agent on these vouchers.
                </p>
            </div>
            <div class="overflow-x-auto">
                <table class="table table-sm">
                    <thead class="bg-base-200/80 text-xs uppercase tracking-wide">
                        <tr>
                            <th class="py-3">Date</th>
                            <th>Voucher # (From Reference #)</th>
                            <th>Applicant</th>
                            <th>Mode</th>
                            <th>Account</th>
                            <th>Particular / Description</th>
                            <th class="text-right">Amount (Net)</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse($releasedCommission as $item)
                            <tr class="hover transition-colors">
                                <td class="whitespace-nowrap">{{ \App\Support\Display::recorded($item->expenseRequest?->date, $item->created_at) }}</td>
                                <td class="font-mono text-xs">{{ $item->expenseRequest?->reference_no ?? '—' }}</td>
                                <td>{{ $item->applicant?->full_name ?? '—' }}</td>
                                <td class="opacity-40">—</td>
                                <td>{{ $item->account?->name ?? '—' }}</td>
                                <td class="max-w-[26rem] whitespace-normal break-words align-top" title="{{ $item->particular }}">{{ $item->particular ?? '—' }}</td>
                                <td class="text-right font-mono align-top whitespace-nowrap">{{ money($item->netAmount(), $item->currency) }}</td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="7" class="text-center py-10 opacity-50">
                                    <span class="text-3xl block mb-1">🪙</span>
                                    No released commission transactions.
                                </td>
                            </tr>
                        @endforelse

                        {{-- Card 6b114bbf (client, 2026-12-03, sample AUBREY
                             USON): "Commission Table - Display only the data from
                             Commission Tab with Released status." Pre-go-live
                             commission imported from Previous Payment history is
                             NOT a Commission-tab transaction, so it is no longer
                             rendered here. It is still counted in Total
                             Commission and in the balance, because dropping it
                             from the formula would move every agent's balance.
                             The footer therefore states both parts rather than
                             silently exceeding the rows above it. --}}

                        {{-- Payments recorded on a commission-account line
                             (Josh 2026-12-09): "Lahat ng mga displayed
                             transaction d2 sa Payment table, idisplay dn dun s
                             commission table." Shown here so the same money is
                             visible on both tables. DISPLAY ONLY (Cyd approved
                             option A) - these are NOT in the footer total and
                             NOT in any balance; they are already subtracted on
                             the Payment table. The row is marked "Payment" so
                             nobody reads it as a new release. --}}
                        @foreach(($mirroredCommissionPayments ?? collect()) as $mp)
                            <tr class="bg-base-200/30">
                                <td class="whitespace-nowrap">{{ \App\Support\Display::recorded($mp['date'] ?? null, $mp['created_at'] ?? null) }}</td>
                                <td class="font-mono text-xs">{{ $mp['reference_no'] ?? '—' }}</td>
                                <td>{{ $mp['applicant'] ?? '—' }}</td>
                                <td><span class="badge badge-xs badge-warning badge-outline">Payment</span></td>
                                <td>{{ $mp['account'] ?? '—' }}</td>
                                <td class="max-w-[26rem] whitespace-normal break-words align-top" title="{{ $mp['particular'] }}">
                                    {{ $mp['particular'] ?? '—' }}
                                    <span class="block text-[11px] opacity-60">Partial payment on this voucher · also listed in the Payment table</span>
                                </td>
                                <td class="text-right font-mono align-top whitespace-nowrap">
                                    {{ peso($mp['amount']) }}
                                    <span class="block text-[11px] font-normal opacity-60">not in total</span>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                    <tfoot class="bg-base-200/80 font-bold">
                        <tr>
                            <td colspan="6" class="py-3">
                                Total Commission (released rows only)
                                @if(($mirroredCommissionPayments ?? collect())->count())
                                    <span class="block text-xs font-normal opacity-70">
                                        {{ $mirroredCommissionPayments->count() }} partial payment row(s) are shown above but excluded from this total —
                                        they are already counted in the Payment table.
                                    </span>
                                @endif
                                @if(($previousCommissionOnlyTotal ?? 0) > 0)
                                    <span class="block text-xs font-normal opacity-70">
                                        plus {{ peso($previousCommissionOnlyTotal) }} pre-go-live commission from Previous Payment history,
                                        counted in the balance but not listed here
                                    </span>
                                @endif
                            </td>
                            <td class="text-right font-mono">
                                {{ peso($releasedCommissionTotal ?? 0) }}
                            </td>
                        </tr>
                    </tfoot>
                </table>
            </div>
        </div>
    </div>

    {{-- Table 2: Cash Advance --}}
    <div class="card bg-base-100 border border-base-300 shadow-sm overflow-hidden">
        <div class="card-body p-0">
            <div class="px-5 py-4 flex items-center justify-between border-b border-base-200">
                <h2 class="font-bold flex items-center gap-2">💵 Cash Advance</h2>
                <span class="badge badge-primary badge-sm">Total: {{ peso($totalCashAdvance) }}</span>
            </div>
            <div class="overflow-x-auto">
                <table class="table table-sm">
                    <thead class="bg-base-200/80 text-xs uppercase tracking-wide">
                        <tr>
                            <th class="py-3">Date</th>
                            <th>Voucher # (From Reference #)</th>
                            <th>Applicant</th>
                            <th>Mode</th>
                            <th>Account</th>
                            <th>Particular / Description</th>
                            <th class="text-right">Amount</th>
                        </tr>
                    </thead>
                    <tbody>
                        @php($prevCa = $previousCashAdvanceRows ?? collect())
                        @forelse($cashAdvance as $item)
                            <tr class="hover transition-colors">
                                <td class="whitespace-nowrap">{{ \App\Support\Display::recorded($item->expenseRequest?->date, $item->created_at) }}</td>
                                <td class="font-mono text-xs">{{ $item->expenseRequest?->reference_no ?? '—' }}</td>
                                <td>{{ $item->applicant?->full_name ?? '—' }}</td>
                                <td class="opacity-40">—</td>
                                <td>{{ $item->account?->name ?? '—' }}</td>
                                <td class="max-w-[26rem] whitespace-normal break-words align-top" title="{{ $item->particular }}">{{ $item->particular ?? '—' }}</td>
                                <td class="text-right font-mono align-top whitespace-nowrap">{{ money($item->amount, $item->currency) }}</td>
                            </tr>
                        @empty
                            @if($prevCa->isEmpty())
                            <tr>
                                <td colspan="7" class="text-center py-10 opacity-50">
                                    <span class="text-3xl block mb-1">🫙</span>
                                    No cash advance transactions.
                                </td>
                            </tr>
                            @endif
                        @endforelse
                        {{-- Imported pre-go-live cash advances. Listed here so the
                             column adds up to its own Total (Cyd 2026-12-03). --}}
                        @foreach($prevCa as $prev)
                            <tr class="hover transition-colors">
                                <td class="whitespace-nowrap">{{ \App\Support\Display::recorded($prev['date'], null) }}</td>
                                <td class="font-mono text-xs">—</td>
                                <td>{{ $prev['applicant'] ?? '—' }}</td>
                                <td class="opacity-40">—</td>
                                <td>{{ $prev['account'] }}</td>
                                <td class="max-w-[26rem] whitespace-normal break-words align-top" title="{{ $prev['particular'] }}">{{ $prev['particular'] ?? '—' }}</td>
                                <td class="text-right font-mono align-top whitespace-nowrap">{{ peso($prev['amount']) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                    <tfoot class="bg-base-200/80 font-bold">
                        <tr>
                            <td colspan="6" class="py-3">Total Cash Advance</td>
                            <td class="text-right font-mono">{{ peso($totalCashAdvance) }}</td>
                        </tr>
                    </tfoot>
                </table>
            </div>
        </div>
    </div>

    {{-- Table 3: Backout and Repat --}}
    <div class="card bg-base-100 border border-base-300 shadow-sm overflow-hidden">
        <div class="card-body p-0">
            <div class="px-5 py-4 flex items-center justify-between border-b border-base-200">
                <h2 class="font-bold flex items-center gap-2">↩️ Backout and Repat</h2>
                <span class="badge badge-warning badge-sm">Total: {{ peso($totalBackoutRepat) }}</span>
            </div>
            <div class="overflow-x-auto">
                <table class="table table-sm">
                    <thead class="bg-base-200/80 text-xs uppercase tracking-wide">
                        <tr>
                            <th class="py-3">Date</th>
                            <th>Account</th>
                            <th>{{ agent_term() }}</th>
                            <th>Applicant</th>
                            <th class="text-right">Amount</th>
                            <th>Particular / Description</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse($backoutRepat as $d)
                            <tr class="hover transition-colors">
                                <td class="whitespace-nowrap">{{ \App\Support\Display::recorded($d->date, $d->created_at) }}</td>
                                <td>{{ $d->account ?? '—' }}</td>
                                <td>{{ $d->agent?->name ?? '—' }}</td>
                                <td>{{ $d->applicant?->full_name ?? '—' }}</td>
                                <td class="text-right font-mono align-top whitespace-nowrap">{{ peso($d->amount) }}</td>
                                <td class="max-w-[26rem] whitespace-normal break-words align-top" title="{{ $d->particular }}">{{ $d->particular ?? '—' }}</td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="6" class="text-center py-10 opacity-50">
                                    <span class="text-3xl block mb-1">↩️</span>
                                    No backout / repatriation transactions.
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                    <tfoot class="bg-base-200/80 font-bold">
                        <tr>
                            <td colspan="4" class="py-3">Total Backout and Repat</td>
                            <td class="text-right font-mono">{{ peso($totalBackoutRepat) }}</td>
                            <td></td>
                        </tr>
                    </tfoot>
                </table>
            </div>
        </div>
    </div>

    {{-- Table 4: Receivables --}}
    <div class="card bg-base-100 border border-base-300 shadow-sm overflow-hidden">
        <div class="card-body p-0">
            <div class="px-5 py-4 flex items-center justify-between border-b border-base-200">
                <h2 class="font-bold flex items-center gap-2">📄 Receivables</h2>
                <span class="badge badge-primary badge-sm">Total: {{ peso($totalReceivables) }}</span>
            </div>
            <div class="overflow-x-auto">
                <table class="table table-sm">
                    <thead class="bg-base-200/80 text-xs uppercase tracking-wide">
                        <tr>
                            <th class="py-3">Date</th>
                            <th>Voucher # (From Reference #)</th>
                            <th>Applicant</th>
                            <th>Mode</th>
                            <th>Account</th>
                            <th>Particular / Description</th>
                            <th class="text-right">Amount</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse($receivables as $r)
                            <tr class="hover transition-colors">
                                <td class="whitespace-nowrap">{{ \App\Support\Display::recorded($r->date, $r->created_at) }}</td>
                                <td class="font-mono text-xs">{{ $r->ref_ar ?? $r->code ?? '—' }}</td>
                                <td>{{ $r->applicant?->full_name ?? '—' }}</td>
                                <td>{{ $r->mode ?? '—' }}</td>
                                <td>{{ $r->account ?? '—' }}</td>
                                <td class="max-w-[26rem] whitespace-normal break-words align-top" title="{{ $r->particular }}">{{ $r->particular ?? '—' }}</td>
                                <td class="text-right font-mono align-top whitespace-nowrap">{{ peso($r->amount) }}</td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="7" class="text-center py-10 opacity-50">
                                    <span class="text-3xl block mb-1">📭</span>
                                    No receivables recorded.
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                    <tfoot class="bg-base-200/80 font-bold">
                        <tr>
                            <td colspan="6" class="py-3">Total Receivables</td>
                            <td class="text-right font-mono">{{ peso($totalReceivables) }}</td>
                        </tr>
                    </tfoot>
                </table>
            </div>
        </div>
    </div>

    {{-- Table 4b: Return Payment (Cyd 2026-11-04) --}}
    <div class="card bg-base-100 border border-base-300 shadow-sm overflow-hidden">
        <div class="card-body p-0">
            <div class="px-5 py-4 flex items-center justify-between border-b border-base-200">
                <h2 class="font-bold flex items-center gap-2">↩️ Return Payment</h2>
                <span class="badge badge-success badge-sm">Total: {{ peso($totalReturnPayment) }}</span>
            </div>
            <div class="overflow-x-auto">
                <table class="table table-sm">
                    <thead class="bg-base-200/80 text-xs uppercase tracking-wide">
                        <tr>
                            <th class="py-3">Date</th>
                            <th>Voucher # (From Reference #)</th>
                            <th>Account</th>
                            <th>{{ agent_term() }}</th>
                            <th>Applicant</th>
                            <th>Particular / Description</th>
                            <th class="text-right">Amount</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse($returnPayments as $rp)
                            <tr class="hover transition-colors">
                                <td class="whitespace-nowrap">{{ \App\Support\Display::recorded($rp->expenseRequest?->date, $rp->created_at) }}</td>
                                <td class="font-mono text-xs">{{ $rp->expenseRequest?->reference_no ?? '—' }}</td>
                                <td>{{ $rp->account?->name ?? 'Return' }}</td>
                                <td>{{ $rp->agent?->name ?? $agent->name }}</td>
                                <td>{{ $rp->applicant?->full_name ?? '—' }}</td>
                                <td class="max-w-[26rem] whitespace-normal break-words align-top" title="{{ $rp->particular }}">{{ $rp->particular ?? '—' }}</td>
                                <td class="text-right font-mono align-top whitespace-nowrap">{{ money($rp->amount, $rp->currency) }}</td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="7" class="text-center py-10 opacity-50">
                                    <span class="text-3xl block mb-1">↩️</span>
                                    No return payments recorded.
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                    <tfoot class="bg-base-200/80 font-bold">
                        <tr>
                            <td colspan="6" class="py-3">Total Return Payment</td>
                            <td class="text-right font-mono">{{ peso($totalReturnPayment) }}</td>
                        </tr>
                    </tfoot>
                </table>
            </div>
        </div>
    </div>

    {{-- Table 5: Payment --}}
    <div class="card bg-base-100 border border-base-300 shadow-sm overflow-hidden">
        <div class="card-body p-0">
            <div class="px-5 py-4 flex items-center justify-between border-b border-base-200">
                <h2 class="font-bold flex items-center gap-2">💳 Payment</h2>
                <span class="badge badge-success badge-sm">Total: {{ peso($totalPayment) }}</span>
            </div>
            <div class="overflow-x-auto">
                <table class="table table-sm">
                    <thead class="bg-base-200/80 text-xs uppercase tracking-wide">
                        <tr>
                            <th class="py-3">Date</th>
                            <th>Account</th>
                            <th>{{ agent_term() }}</th>
                            <th>Applicant</th>
                            <th class="text-right">Amount</th>
                            <th>Particular / Description</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse($payments as $p)
                            <tr class="hover transition-colors">
                                <td class="whitespace-nowrap">{{ \App\Support\Display::recorded($p['date'] ?? null, $p['created_at'] ?? null) }}</td>
                                <td>{{ $p['account'] ?? '—' }}</td>
                                <td>{{ $p['agent'] ?? '—' }}</td>
                                <td>{{ $p['applicant'] ?? '—' }}</td>
                                <td class="text-right font-mono align-top whitespace-nowrap">{{ peso($p['amount']) }}</td>
                                <td class="max-w-[26rem] whitespace-normal break-words align-top" title="{{ $p['particular'] }}">{{ $p['particular'] ?? '—' }}</td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="6" class="text-center py-10 opacity-50">
                                    <span class="text-3xl block mb-1">💤</span>
                                    No payments recorded.
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                    <tfoot class="bg-base-200/80 font-bold">
                        <tr>
                            <td colspan="4" class="py-3">
                                Total Paid (rows above)
                                @if(($previousPaymentOnlyTotal ?? 0) > 0)
                                    <span class="block text-xs font-normal opacity-70">
                                        plus {{ peso($previousPaymentOnlyTotal) }} pre-go-live payment from Previous Payment history,
                                        counted in the balance but not listed here
                                    </span>
                                @endif
                            </td>
                            <td class="text-right font-mono">{{ peso($totalPayment) }}</td>
                            <td></td>
                        </tr>
                    </tfoot>
                </table>
            </div>
        </div>
    </div>

</div>
@endsection
