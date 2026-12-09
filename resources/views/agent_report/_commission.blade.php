{{-- Tab 1: Commission — data source: ExpenseRequest items charged to agent --}}
<div class="card bg-base-100 shadow-md">
    <div class="card-body">
        <h3 class="font-bold mb-3">💼 Commission <span class="badge badge-sm badge-ghost">{{ $commissionItems->count() }}</span></h3>
        @if($commissionItems->count())
            {{-- Card 6b056f91: tab total under the title, above the headers. --}}
            <x-agent-report-total :amount="$tabTotals['commission']" />
            <div class="overflow-x-auto">
                <table class="table table-sm">
                    <thead>
                        <tr class="bg-base-200/70">
                            <th>Ref#</th>
                            <th>Date</th>
                            <th>User</th>
                            <th>Status</th>
                            <th>Offices</th>
                            <th>Applicant</th>
                            <th>{{ agent_term() }}</th>
                            <th>Currency</th>
                            <th class="text-right">Amount</th>
                            <th class="text-right">Convert</th>
                            <th>Account</th>
                            <th>Country</th>
                            <th>Particular / Description</th>
                            <th>Charge</th>
                            @if(in_array(auth()->user()->user_type, ['super_admin', 'admin', 'billing']))
                                <th>Review</th>
                            @endif
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($commissionItems as $item)
                            @php
                                $req = $item->expenseRequest;
                                $phpEquivalent = $converter->toPhp((float) $item->amount, $item->currency);
                            @endphp
                            <tr>
                                <td class="font-mono">{{ $req->reference_no }}</td>
                                <td>{{ \App\Support\Display::recorded($req->date, $req->created_at) }}</td>
                                <td>{{ $req->user?->name ?? $req->user?->username ?? '—' }}</td>
                                <td>
                                    <span class="badge badge-sm {{ $req->statusBadge() }}">{{ $req->statusLabel() }}</span>
                                </td>
                                <td>{{ $req->branch?->name ?? '—' }}</td>
                                <td>{{ $item->applicant ? $item->applicant->last_name . ', ' . $item->applicant->first_name : '—' }}</td>
                                <td>{{ $item->agent?->name ?? '—' }}</td>
                                <td>{{ $item->currency }}</td>
                                <td class="text-right font-semibold align-top whitespace-nowrap">
                                    {{ money($item->amount, $item->currency) }}
                                </td>
                                <td class="text-right opacity-70 align-top whitespace-nowrap">
                                    @if($item->currency === 'USD')
                                        ≈ {{ peso($phpEquivalent) }}
                                    @else
                                        —
                                    @endif
                                </td>
                                <td>{{ $item->account?->name ?? '—' }}</td>
                                <td>{{ $item->country?->name ?? '—' }}</td>
                                <td class="max-w-[26rem] whitespace-normal break-words align-top" title="{{ $item->particular }}">{{ $item->particular ?? '—' }}</td>
                                <td class="align-top">
                                    <span class="badge badge-sm {{ $item->charge === 'office' ? 'badge-ghost' : 'badge-info' }}">{{ $item->charge }}</span>
                                </td>
                                @if(in_array(auth()->user()->user_type, ['super_admin', 'admin', 'billing']))
                                    <td class="align-top">
                                        <a href="{{ route('expense_request.show', $req) }}" class="btn btn-xs btn-ghost whitespace-nowrap inline-flex items-center gap-1">Review →</a>
                                    </td>
                                @endif
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @else
            <p class="opacity-50 text-sm py-6 text-center">No commission transactions yet.</p>
        @endif
    </div>
</div>

{{-- Payments that appear on the Payments tab and sit on a commission account
     (Josh 2026-12-09): "Lahat ng mga displayed transaction d2 sa Payment table,
     idisplay dn dun s commission table."
     Own card, outside the pending table, so it still shows when there are no
     pending rows at all — which is the normal state for Gulf.
     DISPLAY ONLY (option A, Cyd 2026-12-09): not in any tab total and not in the
     balance; the same amount is already counted as a payment. --}}
@if(($commissionPaymentsForTab ?? collect())->count())
<div class="card bg-base-100 shadow-md mt-4 border border-warning/40">
    <div class="card-body">
        <h3 class="font-bold mb-1">💳 Payments on Commission Accounts
            <span class="badge badge-sm badge-warning badge-outline">{{ $commissionPaymentsForTab->count() }}</span>
        </h3>
        <p class="text-xs opacity-60 mb-3">
            Payment amounts recorded on vouchers whose account is a commission account (Fit to work, Deployed, Full, etc.).
            These also appear on the <strong>Payments</strong> tab. Shown here for reference — <strong>not</strong> added to any total,
            because the same amount is already counted as a payment.
        </p>
        <div class="overflow-x-auto">
            <table class="table table-sm">
                <thead>
                    <tr class="bg-base-200/70">
                        <th>Ref#</th>
                        <th>Date</th>
                        <th>User</th>
                        <th>Status</th>
                        <th>Offices</th>
                        <th>Applicant</th>
                        <th>{{ agent_term() }}</th>
                        <th>Currency</th>
                        <th class="text-right">Payment</th>
                        <th class="text-right">Convert</th>
                        <th>Account</th>
                        <th>Country</th>
                        <th>Particular / Description</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($commissionPaymentsForTab as $cp)
                        @php $creq = $cp->expenseRequest; @endphp
                        <tr>
                            <td class="font-mono">{{ $creq?->reference_no ?? '—' }}</td>
                            <td class="whitespace-nowrap">{{ \App\Support\Display::recorded($creq?->date, $creq?->created_at) }}</td>
                            <td>{{ $creq?->user?->name ?? '—' }}</td>
                            <td><span class="badge badge-sm {{ $creq?->statusBadge() }}">{{ $creq?->statusLabel() }}</span></td>
                            <td>{{ $creq?->branch?->name ?? '—' }}</td>
                            <td>{{ $cp->applicant ? $cp->applicant->last_name . ', ' . $cp->applicant->first_name : '—' }}</td>
                            <td>{{ $cp->agent?->name ?? '—' }}</td>
                            <td>{{ $cp->currency }}</td>
                            <td class="text-right font-semibold align-top whitespace-nowrap">{{ money($cp->payment, $cp->currency) }}</td>
                            <td class="text-right opacity-70 align-top whitespace-nowrap">
                                @if($cp->currency === 'USD') ≈ {{ peso($converter->toPhp((float) $cp->payment, $cp->currency)) }} @else — @endif
                            </td>
                            <td>{{ $cp->account?->name ?? '—' }}</td>
                            <td>{{ $cp->country?->name ?? '—' }}</td>
                            <td class="max-w-[26rem] whitespace-normal break-words align-top" title="{{ $cp->particular }}">{{ $cp->particular ?? '—' }}</td>
                        </tr>
                    @endforeach
                </tbody>
                <tfoot class="bg-base-200/70">
                    <tr>
                        <td colspan="12" class="text-xs font-semibold opacity-70">
                            {{ $commissionPaymentsForTab->count() }} payment row(s) — excluded from the Commission total
                        </td>
                    </tr>
                </tfoot>
            </table>
        </div>
    </div>
</div>
@endif

{{-- Released expenses on the Fit to work / Deployed accounts (Cyd 2026-11-01).
     These never appeared on any tab: Receivables only lists PENDING rows and the
     Report tab only aggregates them into the Commission column. --}}
<div class="card bg-base-100 shadow-md mt-4">
    <div class="card-body">
        <h3 class="font-bold mb-1">✅ Released Expenses — Fit to work &amp; Deployed
            <span class="badge badge-sm badge-ghost">{{ $releasedCommissionItems->count() }}</span>
        </h3>
        <p class="text-xs opacity-60 mb-3">All released agent expenses charged to the <strong>Fit to work</strong> and <strong>Deployed</strong> accounts.</p>
        @if($releasedCommissionItems->count())
            <div class="overflow-x-auto">
                <table class="table table-sm">
                    <thead>
                        <tr class="bg-base-200/70">
                            <th>Ref#</th>
                            <th>Date</th>
                            <th>User</th>
                            <th>Status</th>
                            <th>Offices</th>
                            <th>Applicant</th>
                            <th>{{ agent_term() }}</th>
                            <th>Currency</th>
                            <th class="text-right">Amount</th>
                            <th class="text-right">Convert</th>
                            <th>Account</th>
                            <th>Country</th>
                            <th>Particular / Description</th>
                            <th>Charge</th>
                            @if(in_array(auth()->user()->user_type, ['super_admin', 'admin', 'billing']))
                                <th>Review</th>
                            @endif
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($releasedCommissionItems as $item)
                            @php
                                $req = $item->expenseRequest;
                                $phpEquivalent = $converter->toPhp((float) $item->amount, $item->currency);
                            @endphp
                            <tr>
                                <td class="font-mono">{{ $req->reference_no }}</td>
                                <td>{{ \App\Support\Display::recorded($req->date, $req->created_at) }}</td>
                                <td>{{ $req->user?->name ?? $req->user?->username ?? '—' }}</td>
                                <td>
                                    <span class="badge badge-sm {{ $req->statusBadge() }}">{{ $req->statusLabel() }}</span>
                                </td>
                                <td>{{ $req->branch?->name ?? '—' }}</td>
                                <td>{{ $item->applicant ? $item->applicant->last_name . ', ' . $item->applicant->first_name : '—' }}</td>
                                <td>{{ $item->agent?->name ?? '—' }}</td>
                                <td>{{ $item->currency }}</td>
                                <td class="text-right font-semibold align-top whitespace-nowrap">
                                    {{ money($item->amount, $item->currency) }}
                                </td>
                                <td class="text-right opacity-70 align-top whitespace-nowrap">
                                    @if($item->currency === 'USD')
                                        ≈ {{ peso($phpEquivalent) }}
                                    @else
                                        —
                                    @endif
                                </td>
                                <td>{{ $item->account?->name ?? '—' }}</td>
                                <td>{{ $item->country?->name ?? '—' }}</td>
                                <td class="max-w-[26rem] whitespace-normal break-words align-top" title="{{ $item->particular }}">{{ $item->particular ?? '—' }}</td>
                                <td class="align-top">
                                    <span class="badge badge-sm {{ $item->charge === 'office' ? 'badge-ghost' : 'badge-info' }}">{{ $item->charge }}</span>
                                </td>
                                @if(in_array(auth()->user()->user_type, ['super_admin', 'admin', 'billing']))
                                    <td class="align-top">
                                        <a href="{{ route('expense_request.show', $req) }}" class="btn btn-xs btn-ghost whitespace-nowrap inline-flex items-center gap-1">Review →</a>
                                    </td>
                                @endif
                            </tr>
                        @endforeach
                    </tbody>
                    <tfoot>
                        <tr class="bg-base-200/70 font-semibold">
                            <td colspan="8">Total ({{ $releasedCommissionItems->count() }} released)</td>
                            <td class="text-right">—</td>
                            <td class="text-right">{{ peso($releasedCommissionTotal) }}</td>
                            <td colspan="{{ in_array(auth()->user()->user_type, ['super_admin', 'admin', 'billing']) ? 5 : 4 }}"></td>
                        </tr>
                    </tfoot>
                </table>
            </div>
        @else
            <p class="opacity-50 text-sm py-6 text-center">No released expenses on the Fit to work / Deployed accounts yet.</p>
        @endif
    </div>
</div>
