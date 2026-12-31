<?php

namespace App\Services\Sales;

use Illuminate\Database\Eloquent\Model;

/**
 * A gateway transaction the sales ledger can read. The ledger entry is keyed
 * by the row ID, so this is for Eloquent models only.
 *
 * @mixin \Illuminate\Database\Eloquent\Model
 */
interface LedgerTransaction
{
    /** Value of the entry's source column (RevenueEvent::SOURCE_*). */
    public function ledgerSource(): string;

    public function ledgerFacts(): LedgerFacts;

    /** What was sold, when the gateway knows it. */
    public function ledgerProduct(): ?Model;
}
