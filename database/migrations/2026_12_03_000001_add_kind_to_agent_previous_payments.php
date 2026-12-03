<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Distinguish the two halves of a previous-payment record.
 *
 * The client's accounting rule (Cyd, 2026-12-03): commission is released twice
 * per applicant, once at FIT TO WORK and once at DEPLOYED, and the amount
 * deducted from each release to settle the agent's utang is the PAYMENT.
 *
 * So one imported commission line produces two ledger effects — a commission
 * credit (the release) and a payment (the deduction). Until now both lived in
 * the free-text `particular`, so the ledger had to guess from substrings like
 * "COMM", which broke as soon as a row spelled it "COM" or omitted the word.
 *
 *   kind = 'payment'    -> money deducted/paid; counted in Total Payment
 *   kind = 'commission' -> commission released pre-go-live; counted in Total Commission
 *
 * Existing rows default to 'payment', which matches how the ledger already
 * treats them (every previous-payment row counts as money paid).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('agent_previous_payments', function (Blueprint $table) {
            $table->string('kind', 20)->default('payment')->after('currency');
            $table->index(['agency_id', 'kind']);
        });
    }

    public function down(): void
    {
        Schema::table('agent_previous_payments', function (Blueprint $table) {
            $table->dropIndex(['agency_id', 'kind']);
            $table->dropColumn('kind');
        });
    }
};
