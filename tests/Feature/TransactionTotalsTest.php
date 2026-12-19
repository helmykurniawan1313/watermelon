<?php

namespace Tests\Feature;

use App\Models\Ledger;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class TransactionTotalsTest extends TestCase
{
    use RefreshDatabase;

    public function test_totals_split_past_income_expense_and_upcoming(): void
    {
        $user = User::factory()->create();
        $ledger = Ledger::create(['name' => 'T', 'currency' => 'IDR']);
        $ledger->users()->attach($user->id, ['role' => 'owner']);
        $acc = $ledger->accounts()->create(['name' => 'BCA', 'base_balance' => 0]);
        Sanctum::actingAs($user);

        $mk = fn ($type, $amount, $date) => $ledger->transactions()->create([
            'user_id' => $user->id, 'account_id' => $acc->id, 'amount' => $amount,
            'type' => $type, 'title' => 'x', 'date' => $date,
        ]);
        $mk('income', 100000, now()->subDay());
        $mk('expense', 30000, now()->subDays(2));
        $mk('expense', 20000, now()->subDays(3));
        $mk('expense', 50000, now()->addDays(5)); // upcoming, not yet spent
        $mk('income', 999, now()->addDay());      // future income is ignored

        $this->getJson("/api/ledgers/{$ledger->id}/transaction-totals")
            ->assertOk()
            ->assertJson([
                'income' => 100000.0, 'income_count' => 1,
                'expense' => 50000.0, 'expense_count' => 2,
                'upcoming' => 50000.0, 'upcoming_count' => 1,
            ]);
    }

    public function test_other_users_cannot_read_totals(): void
    {
        $ledger = Ledger::create(['name' => 'T', 'currency' => 'IDR']);
        Sanctum::actingAs(User::factory()->create());
        $this->getJson("/api/ledgers/{$ledger->id}/transaction-totals")->assertForbidden();
    }
}
