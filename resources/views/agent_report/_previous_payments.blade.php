{{-- Tab 2b: Previous Payment (Gulf only, card 6b056b38) — append-only pre-go-live history --}}
<div class="card bg-base-100 shadow-md">
    <div class="card-body">
        <div class="flex flex-wrap items-center justify-between gap-2 mb-3">
            <h3 class="font-bold">💵 Previous Payment <span class="badge badge-sm badge-ghost">{{ $previousPayments->count() }}</span>
                <span class="ml-2 text-sm font-semibold opacity-80">Total: {{ peso((float) $previousPaymentsTotal) }}</span>
            </h3>
            @if($canManagePayments ?? false)
                <a href="{{ route('agent_report.previous_payment.bulk') }}" class="btn btn-outline btn-sm">📤 Bulk Upload</a>
            @endif
        </div>
        <p class="text-xs opacity-60 mb-2">Payments made to {{ agent_terms() }} before go-live. Uploaded as history; counted in Total Payment and Balance on the {{ agent_term() }} Ledger.</p>

        {{-- #3 reconciliation: the migrated rows must match the legacy starting
             balances that describe the same history. If this ever turns red, a
             migration was interrupted or a row was added on one side only —
             the ledger on this tab is then incomplete or doubled. --}}
        @if (($previousReconcile ?? null) !== null)
            @if ($previousReconcile['ok'])
                <p class="text-xs mb-2 opacity-60" data-reconcile="ok">
                    ✓ Reconciled with legacy starting balances —
                    {{ number_format($previousReconcile['ledger_count']) }} rows,
                    {{ peso($previousReconcile['ledger_total']) }}.
                </p>
            @else
                <div class="alert alert-warning py-2 mb-2" data-reconcile="mismatch">
                    <div>
                        <p class="font-semibold text-sm">
                            {{ number_format($previousReconcile['missing']) }} opening balance(s) are missing from this ledger.
                        </p>
                        <p class="text-xs">
                            Starting balances recorded for this agency have no matching row in the pre-go-live history,
                            so the balances below understate what the {{ agent_terms() }} were already owed.
                            Opening balances: {{ number_format($previousReconcile['legacy_count']) }} rows /
                            {{ peso($previousReconcile['legacy_total']) }}.
                            Ledger: {{ number_format($previousReconcile['ledger_count']) }} rows /
                            {{ peso($previousReconcile['ledger_total']) }}.
                        </p>
                    </div>
                </div>
            @endif
        @endif
        @if($previousPayments->count())
            <div class="overflow-x-auto">
                <table class="table table-sm">
                    <thead>
                        <tr class="bg-base-200/70">
                            <th>Date</th>
                            <th>Applicant</th>
                            <th>{{ agent_term() }}</th>
                            <th>Currency</th>
                            <th>Particular / Description</th>
                            <th class="text-right">Payment</th>
                            <th></th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($previousPayments as $p)
                            <tr>
                                <td>{{ \App\Support\Display::recorded($p->date, $p->created_at) }}</td>
                                <td>
                                    @if($p->applicant)
                                        {{ $p->applicant->last_name }}, {{ $p->applicant->first_name }}
                                    @else —
                                    @endif
                                </td>
                                <td>{{ $p->agent->name ?? '—' }}</td>
                                <td>{{ $p->currency ?: 'PHP' }}</td>
                                <td class="max-w-[26rem] whitespace-normal break-words align-top" title="{{ $p->particular }}">{{ $p->particular ?? '—' }}</td>
                                <td class="text-right font-semibold align-top whitespace-nowrap">{{ money($p->amount, $p->currency) }}</td>
                                <td class="whitespace-nowrap align-top">
                                    @if($canDeleteTransactions ?? false)
                                        <button type="button" class="btn btn-xs btn-error btn-outline"
                                                onclick="openTxDelete(@js(route('agent_report.previous_payment.destroy', $p)), @js('Previous Payment · ' . ($p->date?->format('M d, Y') ?? 'no date') . ' · ' . money($p->amount, $p->currency) . ' · ' . ($p->agent->name ?? 'no agent')))">Delete</button>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @else
            <p class="opacity-50 text-sm py-6 text-center">No previous payments recorded.</p>
        @endif
    </div>
</div>

{{-- Archived pre-go-live commission + cash advance (Cyd 2026-12-09).
     Option B limited the table above to the uploaded payment history, which is
     why its total now matches the client's CSV. The rows moved out are not
     gone: they are kept in agent_previous_payment_archive and shown here,
     read-only, so the client keeps the data without it changing the balance.
     Collapsed by default so nobody mistakes this for money in the ledger. --}}
@if(($previousPaymentArchive ?? collect())->count())
<div class="card bg-base-100 shadow-md mt-4 border border-base-300">
    <div class="card-body">
        <div class="collapse collapse-arrow bg-base-200/40">
            <input type="checkbox" />
            <div class="collapse-title font-bold flex flex-wrap items-center gap-2">
                <span>🗄️ Archived: Pre-go-live Commission &amp; Cash Advance</span>
                <span class="badge badge-sm badge-ghost">{{ $previousPaymentArchive->count() }}</span>
                <span class="text-sm font-semibold opacity-80">Total: {{ peso((float) $previousPaymentArchiveTotal) }}</span>
            </div>
            <div class="collapse-content">
                <p class="text-xs opacity-70 mb-3">
                    These rows were moved out of the Previous Payment table so that table matches the uploaded
                    payment history exactly. <strong>They are NOT counted in Total Payment or Balance</strong> —
                    they are here so the data is not lost. Rows cannot be edited or deleted from this view.
                </p>
                <div class="flex flex-wrap gap-2 mb-3 text-xs">
                    <span class="badge badge-outline">Commission: {{ peso((float) ($previousPaymentArchiveKinds['commission'] ?? 0)) }}</span>
                    <span class="badge badge-outline">Cash Advance: {{ peso((float) ($previousPaymentArchiveKinds['cash_advance'] ?? 0)) }}</span>
                    <span class="badge badge-outline">{{ $previousPaymentArchive->count() }} rows</span>
                </div>
                <div class="overflow-x-auto">
                    <table class="table table-sm">
                        <thead>
                            <tr class="bg-base-200/70">
                                <th>Date</th>
                                <th>Applicant</th>
                                <th>{{ agent_term() }}</th>
                                <th>Type</th>
                                <th>Particular / Description</th>
                                <th class="text-right">Amount</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach($previousPaymentArchive as $p)
                                <tr>
                                    <td class="whitespace-nowrap">{{ \App\Support\Display::recorded($p->date, $p->created_at) }}</td>
                                    <td>
                                        @if($p->applicant)
                                            {{ $p->applicant->last_name }}, {{ $p->applicant->first_name }}
                                        @else —
                                        @endif
                                    </td>
                                    <td>{{ $p->agent->name ?? '—' }}</td>
                                    <td>
                                        @if($p->kind === 'commission')
                                            <span class="badge badge-sm badge-primary badge-outline">Commission</span>
                                        @else
                                            <span class="badge badge-sm badge-warning badge-outline">Cash Advance</span>
                                        @endif
                                    </td>
                                    <td class="max-w-[26rem] whitespace-normal break-words align-top" title="{{ $p->particular }}">{{ $p->particular ?? '—' }}</td>
                                    <td class="text-right font-mono align-top whitespace-nowrap">{{ money($p->amount, $p->currency) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                        <tfoot class="bg-base-200/70 font-bold">
                            <tr>
                                <td colspan="5">Total (not in balance)</td>
                                <td class="text-right">{{ peso((float) $previousPaymentArchiveTotal) }}</td>
                            </tr>
                        </tfoot>
                    </table>
                </div>
            </div>
        </div>
    </div>
</div>
@endif

@if($canDeleteTransactions ?? false)
<dialog id="txDeleteModal" class="modal">
    <div class="modal-box">
        <h3 class="font-bold text-lg">Delete previous payment</h3>
        <p class="text-sm opacity-70 mt-1" id="txDeleteSummary"></p>
        <p class="text-xs opacity-60 mt-1">The row is removed from this tab and from the {{ agent_term() }} Ledger. Nothing else is changed.</p>
        <form method="POST" id="txDeleteForm" class="mt-3">
            @csrf
            @method('DELETE')
            <label class="label" for="txDeleteReason"><span class="label-text">Reason (required)</span></label>
            <textarea id="txDeleteReason" name="reason" class="textarea textarea-bordered w-full" rows="3" maxlength="1000" required></textarea>
            <div class="modal-action">
                <button type="button" class="btn btn-ghost" onclick="document.getElementById('txDeleteModal').close()">Cancel</button>
                <button type="submit" class="btn btn-error">Delete</button>
            </div>
        </form>
    </div>
</dialog>
<script>
function openTxDelete(url, label) {
    document.getElementById('txDeleteForm').action = url;
    document.getElementById('txDeleteSummary').textContent = label;
    document.getElementById('txDeleteModal').showModal();
}
</script>
@endif
