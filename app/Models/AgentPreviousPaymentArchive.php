<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Read-only copy of Previous Payment rows that were moved out of
 * `agent_previous_payments` when the client chose to limit that tab to the
 * uploaded payment history (card 6b114705, option B).
 *
 * The rows are NOT deleted business data: they are the pre-go-live commission
 * releases and cash advances. Option B keeps them out of the balance formula,
 * and the client still wants to read them, so this model backs a read-only
 * view of the same tab. Nothing here is counted in Total Payment or Balance,
 * and nothing here may be edited or deleted from the UI.
 *
 * Restoring them (option A) means copying these rows back into
 * agent_previous_payments with their original `kind`; the ledger controller
 * still maps KIND_COMMISSION and KIND_CASH_ADVANCE, so no code change is
 * needed to go back.
 */
class AgentPreviousPaymentArchive extends Model
{
    protected $table = 'agent_previous_payment_archive';

    /** Archived rows are immutable; the table has no updated_at of its own use. */
    public $timestamps = false;

    protected $fillable = [];

    protected $casts = [
        'date'        => 'date',
        'amount'      => 'decimal:2',
        'created_at'  => 'datetime',
        'updated_at'  => 'datetime',
        'archived_at' => 'datetime',
    ];

    public function agent(): BelongsTo
    {
        return $this->belongsTo(Agent::class);
    }

    public function applicant(): BelongsTo
    {
        return $this->belongsTo(Applicant::class);
    }

    public function encoder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
