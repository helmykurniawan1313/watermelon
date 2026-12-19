<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Category;
use App\Models\Installment;
use App\Models\Ledger;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class BulkTransactionTest extends TestCase
{
    use RefreshDatabase;

    private User $user;
    private Ledger $ledger;
    private Account $bca;
    private Category $food;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $this->ledger = Ledger::create(['name' => 'Test', 'currency' => 'IDR']);
        $this->ledger->users()->attach($this->user->id, ['role' => 'owner']);
        $this->bca = $this->ledger->accounts()->create(['name' => 'BCA', 'base_balance' => 1000000]);
        $this->food = $this->ledger->categories()->create(['name' => 'Food', 'icon' => '🍜', 'color' => '#F0782D', 'type' => 'expense']);

        Sanctum::actingAs($this->user);
    }

    private function makeTx(array $overrides = []): Transaction
    {
        return $this->ledger->transactions()->create(array_merge([
            'user_id' => $this->user->id,
            'account_id' => $this->bca->id,
            'category_id' => $this->food->id,
            'amount' => 25000,
            'type' => 'expense',
            'title' => 'Lunch',
            'date' => now()->subDays(3),
        ], $overrides));
    }

    public function test_bulk_delete_removes_only_the_selected_transactions(): void
    {
        $a = $this->makeTx(['title' => 'A']);
        $b = $this->makeTx(['title' => 'B']);
        $keep = $this->makeTx(['title' => 'Keep']);

        $this->postJson("/api/ledgers/{$this->ledger->id}/transactions/bulk-delete", ['ids' => [$a->id, $b->id]])
            ->assertOk()->assertJson(['deleted' => 2]);

        $this->assertDatabaseMissing('transactions', ['id' => $a->id]);
        $this->assertDatabaseMissing('transactions', ['id' => $b->id]);
        $this->assertDatabaseHas('transactions', ['id' => $keep->id]);
    }

    public function test_bulk_delete_rolls_back_installment_progress(): void
    {
        $installment = Installment::create([
            'title' => 'iPhone', 'base_price' => 1200000, 'duration_months' => 12, 'monthly_amount' => 100000,
            'total_amount' => 1200000, 'paid_amount' => 200000, 'interest_rate' => 0, 'start_date' => now(),
            'account_id' => $this->bca->id, 'category_id' => $this->food->id, 'ledger_id' => $this->ledger->id,
        ]);
        $p1 = $this->makeTx(['amount' => 100000, 'installment_id' => $installment->id]);
        $p2 = $this->makeTx(['amount' => 100000, 'installment_id' => $installment->id]);

        $this->postJson("/api/ledgers/{$this->ledger->id}/transactions/bulk-delete", ['ids' => [$p1->id, $p2->id]])->assertOk();

        $this->assertEquals(0, (float) $installment->fresh()->paid_amount);
    }

    public function test_bulk_delete_ignores_transactions_from_another_ledger(): void
    {
        $otherLedger = Ledger::create(['name' => 'Other', 'currency' => 'IDR']);
        $otherAccount = $otherLedger->accounts()->create(['name' => 'X', 'base_balance' => 0]);
        $foreign = $otherLedger->transactions()->create([
            'user_id' => User::factory()->create()->id, 'account_id' => $otherAccount->id,
            'amount' => 1000, 'type' => 'expense', 'title' => 'Not yours', 'date' => now(),
        ]);

        $this->postJson("/api/ledgers/{$this->ledger->id}/transactions/bulk-delete", ['ids' => [$foreign->id]])
            ->assertOk()->assertJson(['deleted' => 0]);

        $this->assertDatabaseHas('transactions', ['id' => $foreign->id]);
    }

    public function test_bulk_duplicate_copies_fields_dated_now_and_owned_by_the_caller(): void
    {
        $original = $this->makeTx(['title' => 'Coffee', 'amount' => 30000, 'notes' => 'with Rika']);

        $this->postJson("/api/ledgers/{$this->ledger->id}/transactions/bulk-duplicate", ['ids' => [$original->id]])
            ->assertCreated()->assertJson(['duplicated' => 1]);

        $copies = Transaction::where('title', 'Coffee')->where('id', '!=', $original->id)->get();
        $this->assertCount(1, $copies);
        $copy = $copies->first();
        $this->assertEquals(30000, (float) $copy->amount);
        $this->assertSame('with Rika', $copy->notes);
        $this->assertSame($this->bca->id, $copy->account_id);
        $this->assertSame($this->food->id, $copy->category_id);
        $this->assertTrue($copy->date->isToday());
        $this->assertCount(2, Transaction::where('title', 'Coffee')->get());
    }

    public function test_duplicating_an_installment_payment_does_not_count_as_another_payment(): void
    {
        $installment = Installment::create([
            'title' => 'iPhone', 'base_price' => 1200000, 'duration_months' => 12, 'monthly_amount' => 100000,
            'total_amount' => 1200000, 'paid_amount' => 100000, 'interest_rate' => 0, 'start_date' => now(),
            'account_id' => $this->bca->id, 'category_id' => $this->food->id, 'ledger_id' => $this->ledger->id,
        ]);
        $payment = $this->makeTx(['amount' => 100000, 'installment_id' => $installment->id]);

        $this->postJson("/api/ledgers/{$this->ledger->id}/transactions/bulk-duplicate", ['ids' => [$payment->id]])->assertCreated();

        $this->assertEquals(100000, (float) $installment->fresh()->paid_amount);
        $this->assertSame(1, Transaction::where('installment_id', $installment->id)->count());
    }

    public function test_bulk_endpoints_require_ids_and_ledger_membership(): void
    {
        $this->postJson("/api/ledgers/{$this->ledger->id}/transactions/bulk-delete", ['ids' => []])->assertStatus(422);
        $this->postJson("/api/ledgers/{$this->ledger->id}/transactions/bulk-duplicate", [])->assertStatus(422);

        $stranger = Ledger::create(['name' => 'Stranger', 'currency' => 'IDR']);
        $this->postJson("/api/ledgers/{$stranger->id}/transactions/bulk-delete", ['ids' => [1]])->assertForbidden();
    }
}
