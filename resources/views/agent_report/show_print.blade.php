<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>Agent Ledger — {{ $agent->name }} ({{ $printedAt->format('Y-m-d') }})</title>
    <style>
        body { font-family: -apple-system, 'Segoe UI', Roboto, sans-serif; color: #111; padding: 24px; }
        .header { display: flex; justify-content: space-between; align-items: flex-end; border-bottom: 2px solid #111; padding-bottom: 10px; margin-bottom: 14px; }
        h1 { font-size: 22px; margin: 0 0 2px; }
        h2 { font-size: 14px; margin: 20px 0 6px; padding: 6px 8px; background: #111; color: #fff; border-radius: 3px; }
        .sub { color: #555; font-size: 11px; }
        .agent-meta { font-size: 13px; margin-bottom: 4px; }
        table { width: 100%; border-collapse: collapse; font-size: 11px; }
        th, td { border: 1px solid #ccc; padding: 5px 7px; text-align: left; }
        th { background: #f3f4f6; font-weight: 700; text-transform: uppercase; font-size: 10px; }
        .num, th.num { text-align: right; font-variant-numeric: tabular-nums; }
        tfoot td { font-weight: 700; background: #f3f4f6; }
        .summary { width: auto; margin-top: 6px; margin-left: auto; }
        .summary th { background: #111; color: #fff; }
        .neg { color: #b91c1c; }
        .pos { color: #15803d; }
        .note { margin-top: 12px; font-size: 9px; color: #666; border-top: 1px solid #ddd; padding-top: 6px; }
        .badge { display: inline-block; font-size: 10px; padding: 1px 6px; border-radius: 8px; }
        .page-break { page-break-before: always; }
        @media print { body { padding: 0; } }
    </style>
</head>
<body>
    <div class="header">
        <div>
            <h1>AGENT LEDGER</h1>
            <div class="agent-meta">
                <strong>{{ $agent->name }}</strong>
                @if($agent->branch)
                    · <span class="badge">{{ $agent->branch->name }}</span>
                @endif
            </div>
        </div>
        <div class="sub">Generated @phtime($printedAt, 'M d, Y H:i')<br>Currency: USD converted at {{ number_format($usdToPhp, 2) }} PHP/USD</div>
    </div>

    @php
        $hasCommission = $releasedCommission->isNotEmpty();
        $hasCashAdvance = $cashAdvance->isNotEmpty();
        $hasBackout = $backoutRepat->isNotEmpty();
        $hasReceivables = $receivables->isNotEmpty();
        $hasReturnPayments = $returnPayments->isNotEmpty();
        $hasPayments = $payments->isNotEmpty();
        $count = collect([$hasCommission, $hasCashAdvance, $hasBackout, $hasReceivables, $hasReturnPayments, $hasPayments])->filter()->count();
    @endphp

    @if($hasCommission)
    <h2>💰 Released Commission — <span style="text-transform:none">Total: {{ peso($totalCommission) }}</span></h2>
    <table>
        <thead>
            <tr>
                <th>Date</th>
                <th>Voucher # (Ref #)</th>
                <th>Applicant</th>
                <th>Account</th>
                <th>Particular / Description</th>
                <th class="num">Amount (Net)</th>
            </tr>
        </thead>
        <tbody>
            @forelse($releasedCommission as $item)
                <tr>
                    <td>{{ \App\Support\Display::recorded($item->expenseRequest?->date, $item->created_at) }}</td>
                    <td>{{ $item->expenseRequest?->reference_no ?? '—' }}</td>
                    <td>{{ $item->applicant?->full_name ?? '—' }}</td>
                    <td>{{ $item->account?->name ?? '—' }}</td>
                    <td>{{ $item->particular ?? '—' }}</td>
                    <td class="num">{{ money($item->netAmount(), $item->currency) }}</td>
                </tr>
            @empty
                <tr><td colspan="6">No released commission transactions.</td></tr>
            @endforelse
        </tbody>
        <tfoot>
            <tr><td colspan="5">Total Commission (Return excluded)</td><td class="num">{{ peso($totalCommission) }}</td></tr>
        </tfoot>
    </table>
    @endif

    @if($hasCashAdvance)
    <h2>💵 Cash Advance — <span style="text-transform:none">Total: {{ peso($totalCashAdvance) }}</span></h2>
    <table>
        <thead>
            <tr>
                <th>Date</th>
                <th>Voucher # (Ref #)</th>
                <th>Applicant</th>
                <th>Account</th>
                <th>Particular / Description</th>
                <th class="num">Amount</th>
            </tr>
        </thead>
        <tbody>
            @forelse($cashAdvance as $item)
                <tr>
                    <td>{{ \App\Support\Display::recorded($item->expenseRequest?->date, $item->created_at) }}</td>
                    <td>{{ $item->expenseRequest?->reference_no ?? '—' }}</td>
                    <td>{{ $item->applicant?->full_name ?? '—' }}</td>
                    <td>{{ $item->account?->name ?? '—' }}</td>
                    <td>{{ $item->particular ?? '—' }}</td>
                    <td class="num">{{ money($item->amount, $item->currency) }}</td>
                </tr>
            @empty
                <tr><td colspan="6">No cash advance transactions.</td></tr>
            @endforelse
        </tbody>
        <tfoot>
            <tr><td colspan="5">Total Cash Advance</td><td class="num">{{ peso($totalCashAdvance) }}</td></tr>
        </tfoot>
    </table>
    @endif

    @if($hasBackout)
    <h2>↩️ Backout and Repat — <span style="text-transform:none">Total: {{ peso($totalBackoutRepat) }}</span></h2>
    <table>
        <thead>
            <tr>
                <th>Date</th>
                <th>Account</th>
                <th>{{ agent_term() }}</th>
                <th>Applicant</th>
                <th>Particular</th>
                <th class="num">Amount</th>
            </tr>
        </thead>
        <tbody>
            @forelse($backoutRepat as $d)
                <tr>
                    <td>{{ \App\Support\Display::recorded($d->date, $d->created_at) }}</td>
                    <td>{{ $d->account ?? '—' }}</td>
                    <td>{{ $d->agent?->name ?? '—' }}</td>
                    <td>{{ $d->applicant?->full_name ?? '—' }}</td>
                    <td>{{ $d->particular ?? '—' }}</td>
                    <td class="num">{{ peso($d->amount) }}</td>
                </tr>
            @empty
                <tr><td colspan="6">No backout and repat entries.</td></tr>
            @endforelse
        </tbody>
        <tfoot>
            <tr><td colspan="5">Total Backout and Repat</td><td class="num">{{ peso($totalBackoutRepat) }}</td></tr>
        </tfoot>
    </table>
    @endif

    @if($hasReceivables)
    <h2>📄 Receivables — <span style="text-transform:none">Total: {{ peso($totalReceivables) }}</span></h2>
    <table>
        <thead>
            <tr>
                <th>Date</th>
                <th>Ref #</th>
                <th>Applicant</th>
                <th>Mode</th>
                <th>Account</th>
                <th>Particular</th>
                <th class="num">Amount</th>
            </tr>
        </thead>
        <tbody>
            @forelse($receivables as $r)
                <tr>
                    <td>{{ \App\Support\Display::recorded($r->date, $r->created_at) }}</td>
                    <td>{{ $r->reference_no ?? '—' }}</td>
                    <td>{{ $r->applicant?->full_name ?? '—' }}</td>
                    <td>{{ $r->mode ?? '—' }}</td>
                    <td>{{ $r->account ?? '—' }}</td>
                    <td>{{ $r->particular ?? '—' }}</td>
                    <td class="num">{{ peso($r->amount) }}</td>
                </tr>
            @empty
                <tr><td colspan="7">No receivable entries.</td></tr>
            @endforelse
        </tbody>
        <tfoot>
            <tr><td colspan="6">Total Receivables</td><td class="num">{{ peso($totalReceivables) }}</td></tr>
        </tfoot>
    </table>
    @endif

    @if($hasReturnPayments)
    <h2>↩️ Return Payment — <span style="text-transform:none">Total: {{ peso($totalReturnPayment) }}</span></h2>
    <table>
        <thead>
            <tr>
                <th>Date</th>
                <th>Ref #</th>
                <th>Account</th>
                <th>{{ agent_term() }}</th>
                <th>Applicant</th>
                <th>Particular</th>
                <th class="num">Amount</th>
            </tr>
        </thead>
        <tbody>
            @forelse($returnPayments as $rp)
                <tr>
                    <td>{{ \App\Support\Display::recorded($rp->expenseRequest?->date, $rp->created_at) }}</td>
                    <td>{{ $rp->expenseRequest?->reference_no ?? '—' }}</td>
                    <td>{{ $rp->account?->name ?? 'Return' }}</td>
                    <td>{{ $rp->agent?->name ?? $agent->name }}</td>
                    <td>{{ $rp->applicant?->full_name ?? '—' }}</td>
                    <td>{{ $rp->particular ?? '—' }}</td>
                    <td class="num">{{ money($rp->amount, $rp->currency) }}</td>
                </tr>
            @empty
                <tr><td colspan="7">No return payment entries.</td></tr>
            @endforelse
        </tbody>
        <tfoot>
            <tr><td colspan="6">Total Return Payment</td><td class="num">{{ peso($totalReturnPayment) }}</td></tr>
        </tfoot>
    </table>
    @endif

    @if($hasPayments)
    <h2>💳 Payment — <span style="text-transform:none">Total: {{ peso($totalPayment) }}</span></h2>
    <table>
        <thead>
            <tr>
                <th>Date</th>
                <th>Account</th>
                <th>{{ agent_term() }}</th>
                <th>Applicant</th>
                <th>Particular</th>
                <th class="num">Amount</th>
            </tr>
        </thead>
        <tbody>
            @forelse($payments as $p)
                <tr>
                    <td>{{ \App\Support\Display::recorded($p['date'] ?? null, $p['created_at'] ?? null) }}</td>
                    <td>{{ $p['account'] ?? '—' }}</td>
                    <td>{{ $p['agent'] ?? '—' }}</td>
                    <td>{{ $p['applicant'] ?? '—' }}</td>
                    <td>{{ $p['particular'] ?? '—' }}</td>
                    <td class="num">{{ peso($p['amount']) }}</td>
                </tr>
            @empty
                <tr><td colspan="6">No payment entries.</td></tr>
            @endforelse
        </tbody>
        <tfoot>
            <tr><td colspan="5">Total Payment</td><td class="num">{{ peso($totalPayment) }}</td></tr>
        </tfoot>
    </table>
    @endif

    <h2 class="page-break">📋 Summary Report</h2>
    <table class="summary">
        <tbody>
            <tr><th>Total Commission (Return excluded)</th><td class="num">{{ peso($totalCommission) }}</td></tr>
            <tr><th>Total Cash Advance</th><td class="num">{{ peso($totalCashAdvance) }}</td></tr>
            <tr><th>Total Backout and Repat</th><td class="num">{{ peso($totalBackoutRepat) }}</td></tr>
            <tr><th>Total Receivable (AR)</th><td class="num">{{ peso($totalReceivables) }}</td></tr>
            <tr><th>Total Return Payment</th><td class="num">{{ peso($totalReturnPayment) }}</td></tr>
            <tr><th>Total Payment</th><td class="num">{{ peso($totalPayment) }}</td></tr>
            @if(($previousPaymentOnlyTotal ?? 0) > 0)
                <tr><th>Total Payment (Previous Payment history)</th><td class="num">{{ peso($previousPaymentOnlyTotal) }}</td></tr>
            @endif
            <tr><th>Total Balance / Net Payable</th><td class="num {{ $balance < 0 ? 'neg' : 'pos' }}">{{ peso($balance) }}</td></tr>
        </tbody>
    </table>

    <div class="note">
        Balance / Net Payable = Total Cash Advance + Total Backout and Repat − Total Receivable (AR) − Total Return Payment − Total Payment
        @if(($previousPaymentOnlyTotal ?? 0) > 0)− Total Payment (Previous Payment history)@endif ·
        Total Commission is display only and is not part of the balance ·
        Previous Payment history is money already paid to the agent before go-live; it has no rows in the Expenses and Payment module ·
        Released Commission transactions only (Return rows are displayed on the Return Payment table and excluded from the Total Commission) ·
        Generated @phtime($printedAt, 'M d, Y H:i') · {{ $agent->name }}
    </div>
</body>
</html>
