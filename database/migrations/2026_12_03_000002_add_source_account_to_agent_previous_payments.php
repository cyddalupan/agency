<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Keep the source account name for imported history rows.
 *
 * The client (2026-12-03) objected to seeing every imported commission row
 * labelled "Previous Commission": in her bookkeeping each release is either a
 * FIT TO WORK commission or a DEPLOYED commission, and the ledger must say
 * which. The same applies to cash advances.
 *
 * This column holds the account name exactly as the client's file used it, so
 * the ledger can render it instead of a generic placeholder.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('agent_previous_payments', function (Blueprint $table) {
            $table->string('source_account', 64)->nullable()->after('kind');
        });
    }

    public function down(): void
    {
        Schema::table('agent_previous_payments', function (Blueprint $table) {
            $table->dropColumn('source_account');
        });
    }
};
