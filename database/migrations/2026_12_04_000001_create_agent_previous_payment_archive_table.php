<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Card 6b114705: Josh decided (option B) that the Previous Payment tab holds
 * ONLY what his CSV contains - one flat payment history, no commission and no
 * cash advance rows. The pre-go-live commission (1,836 rows) and cash advance
 * (488 rows) that the tab used to carry are not in any file he can upload, so
 * deleting them would destroy the only copy the agency has.
 *
 * They are archived here before removal, not dropped, so they can be read or
 * restored later. This table is a plain copy: same columns, no relations.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('agent_previous_payment_archive')) {
            return;
        }

        Schema::create('agent_previous_payment_archive', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('original_id')->index();
            $table->unsignedBigInteger('agency_id')->index();
            $table->unsignedBigInteger('agent_id')->nullable()->index();
            $table->unsignedBigInteger('applicant_id')->nullable();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->date('date')->nullable();
            $table->string('currency', 8)->default('PHP');
            $table->decimal('amount', 15, 2)->default(0);
            $table->string('kind', 32)->default('payment')->index();
            $table->string('source_account')->nullable();
            $table->text('particular')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();
            $table->timestamp('archived_at')->nullable();
            $table->string('archive_reason')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('agent_previous_payment_archive');
    }
};
