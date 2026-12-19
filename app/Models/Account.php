<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Carbon\Carbon;

class Account extends Model
{
    public const TYPES = ['bank', 'cash', 'e_wallet', 'investment', 'credit_card', 'paylater'];
    public const LIABILITY_TYPES = ['credit_card', 'paylater'];

    // These MUST be listed here or Laravel will ignore them during a 'create' call
    protected $fillable = [
        'ledger_id',
        'user_id',
        'name',
        'type',
        'balance',
        'base_balance',
        'billing_cycle_day',
        'payment_due_day',
        'icon',
        'color'
    ];

    // Loaded internally for authorization checks; never serialize the parent ledger (and its user list) back to clients.
    protected $hidden = ['ledger'];
    protected $appends = ['next_statement', 'installment_owed'];

    public function ledger()
    {
        return $this->belongsTo(Ledger::class);
    }

    public function owner()
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function transactions()
    {
        return $this->hasMany(Transaction::class);
    }

    public function isLiability(): bool
    {
        return in_array($this->type, self::LIABILITY_TYPES, true);
    }

    /**
     * For credit_card/paylater accounts: given a transaction date, work out which
     * statement period it falls into and when that statement is due, based on
     * billing_cycle_day (the cutoff) and payment_due_day. A purchase made the day
     * after the cutoff belongs to the NEXT statement, not the one that just closed.
     *
     * Returns null if this account has no billing cycle configured.
     */
    public function statementPeriodFor(Carbon $date): ?array
    {
        if (!$this->billing_cycle_day) {
            return null;
        }

        $cutoff = min(max((int) $this->billing_cycle_day, 1), 28);
        $dueDay = $this->payment_due_day ? min(max((int) $this->payment_due_day, 1), 28) : $cutoff;

        // The statement closes on the cutoff day of the month the transaction falls
        // in, unless the transaction is on/before the cutoff, in which case this
        // transaction belongs to the period that closes THIS cutoff.
        $closeDate = $date->copy()->day(min($cutoff, $date->daysInMonth));
        if ($date->day > $cutoff) {
            $closeDate->addMonthNoOverflow();
            $closeDate->day(min($cutoff, $closeDate->daysInMonth));
        }

        $periodStart = $closeDate->copy()->subMonthNoOverflow()->addDay();

        // Due date is on/after the close date — if payment_due_day falls before the
        // cutoff within the same month, the due date must roll into the next month.
        $dueDate = $closeDate->copy()->day(min($dueDay, $closeDate->daysInMonth));
        if ($dueDate->lessThan($closeDate)) {
            $dueDate->addMonthNoOverflow();
            $dueDate->day(min($dueDay, $dueDate->daysInMonth));
        }

        return [
            'period_start' => $periodStart->toDateString(),
            'period_end' => $closeDate->toDateString(),
            'due_date' => $dueDate->toDateString(),
        ];
    }

    /**
     * The statement period/due date the account's billing cycle is currently in
     * (based on today's date), for liability accounts with a cutoff configured.
     * null for asset accounts or cards with no billing_cycle_day set.
     */
    public function getNextStatementAttribute(): ?array
    {
        if (!$this->isLiability()) {
            return null;
        }

        return $this->statementPeriodFor(now());
    }

    /**
     * Unpaid part of every installment (cicilan) charged to this account. It is future
     * money owed that no transaction has recorded yet, so it is NOT part of `balance`.
     */
    public function getInstallmentOwedAttribute(): float
    {
        if (array_key_exists('_installment_owed', $this->attributes)) {
            return $this->attributes['_installment_owed'];
        }

        return (float) Installment::where('account_id', $this->id)
            ->selectRaw('COALESCE(SUM(CASE WHEN total_amount > paid_amount THEN total_amount - paid_amount ELSE 0 END), 0) as owed')
            ->value('owed');
    }

    /**
     * Effective balance = base_balance + net effect of every transaction dated now or earlier.
     * Future-dated transactions are excluded so they don't move the balance before their date arrives.
     */
    public function getBalanceAttribute()
    {
        if (array_key_exists('_computed_balance', $this->attributes)) {
            return $this->attributes['_computed_balance'];
        }

        $now = now();

        $net = $this->transactions()
            ->where('date', '<=', $now)
            ->selectRaw("SUM(CASE
                WHEN type = 'income' THEN amount
                WHEN type = 'expense' THEN -amount
                WHEN type = 'transfer' THEN -amount
                ELSE 0
            END) as net")
            ->value('net') ?? 0;

        $incomingTransfers = Transaction::where('to_account_id', $this->id)
            ->where('type', 'transfer')
            ->where('date', '<=', $now)
            ->sum('amount');

        return (float) $this->base_balance + (float) $net + (float) $incomingTransfers;
    }

    /**
     * Attach computed balances to a collection of accounts using 2 grouped
     * queries total instead of 2 queries per account (avoids N+1 when
     * listing/summing many accounts at once, e.g. dashboard/reports).
     */
    public static function withComputedBalances($accounts)
    {
        $accounts = $accounts instanceof \Illuminate\Support\Collection ? $accounts : collect($accounts);
        if ($accounts->isEmpty()) {
            return $accounts;
        }

        $now = now();
        $ids = $accounts->pluck('id');

        $netByAccount = Transaction::whereIn('account_id', $ids)
            ->where('date', '<=', $now)
            ->selectRaw("account_id, SUM(CASE
                WHEN type = 'income' THEN amount
                WHEN type = 'expense' THEN -amount
                WHEN type = 'transfer' THEN -amount
                ELSE 0
            END) as net")
            ->groupBy('account_id')
            ->pluck('net', 'account_id');

        $incomingByAccount = Transaction::whereIn('to_account_id', $ids)
            ->where('type', 'transfer')
            ->where('date', '<=', $now)
            ->selectRaw('to_account_id, SUM(amount) as total')
            ->groupBy('to_account_id')
            ->pluck('total', 'to_account_id');

        $installmentOwed = Installment::whereIn('account_id', $ids)
            ->selectRaw('account_id, SUM(CASE WHEN total_amount > paid_amount THEN total_amount - paid_amount ELSE 0 END) as owed')
            ->groupBy('account_id')
            ->pluck('owed', 'account_id');

        foreach ($accounts as $account) {
            $net = (float) ($netByAccount[$account->id] ?? 0);
            $incoming = (float) ($incomingByAccount[$account->id] ?? 0);
            $account->attributes['_computed_balance'] = (float) $account->base_balance + $net + $incoming;
            $account->attributes['_installment_owed'] = (float) ($installmentOwed[$account->id] ?? 0);
        }

        return $accounts;
    }
}