<?php

namespace App\Console\Commands;

use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use PDO;

/**
 * Imports the history of a Cashew backup (.sql file = SQLite DB) that predates Watermelon.
 *
 *   php artisan cashew:import path/to/backup.sql --ledger=1 --user=1          (dry run, rolled back)
 *   php artisan cashew:import path/to/backup.sql --ledger=1 --user=1 --commit (writes)
 *
 * Current account balances are preserved: each account's base_balance is lowered by the net
 * effect of the rows imported for it, so balance = base_balance + transactions stays identical.
 */
class ImportCashew extends Command
{
    protected $signature = 'cashew:import
        {file : Path to the Cashew backup}
        {--ledger=1 : Target ledger id}
        {--user=1 : User id the imported transactions are attributed to}
        {--cutoff= : Import only rows before this date (default: the ledger\'s first transaction)}
        {--commit : Write the changes (without it everything is rolled back)}';

    protected $description = 'Import pre-Watermelon history from a Cashew backup without changing current balances';

    /** Cashew wallet name => Watermelon account (existing name, or [new name, type]). */
    private const WALLETS = [
        'Cash' => 'Cash Helmy', 'Bank BCA' => 'BCA', 'Bank Neo' => 'NEO Helmy', 'Bank Mandiri' => 'Mandiri',
        'BRI' => 'BRI', 'Bank Neo Ibu' => 'NEO Ibu', 'Superbank + Ovo' => 'Superbank', 'Gopay + Bank Jago' => 'Jago',
        'Seabank' => 'Seabank Helmy', 'Shopee Pay' => 'Shopeepay Helmy', 'Tokopedia Card' => 'Toped card Helmy',
        'Blibli Card' => 'BCA x Blibli Card', 'Dana' => 'Dana', 'Gopay Coin' => 'Gopay Coin', 'Neo Rika' => 'Krom Rika',
        'SPaylater Rika' => 'SpayLater', 'Shopee Pay Later' => 'SpayLater', 'Gopay Later' => ['Gopay Later', 'paylater'],
        'Saldo Tokopedia' => 'Dana', 'Shopee Coin' => 'Shopeepay Helmy', 'Indodax' => 'Indodax', 'Bibit' => 'Bibit',
        'Cash Khusus' => 'Cash Khusus', 'Pluang' => 'Pluang', 'Blipay' => ['Blipay', 'e_wallet'], 'E-Money' => 'E-Money',
        'Tokocrypto' => 'Toko Crypto', 'Krom Bank' => 'Krom Helmy',
    ];

    /** Cashew category => Watermelon category (existing, or created when missing). */
    private const CATEGORIES = [
        'Makanan & Minuman' => 'Makanan & Minuman', 'Belanja' => 'Belanja', 'Lainnya' => 'Others',
        'Kendaraan' => 'Service Kendaraan', 'Parkir' => 'Parkir', 'Pendapatan' => 'Gaji', 'Tagihan Bulanan' => 'Tagihan Bulanan',
        'Cashback + Bunga' => 'Cashback', 'Bepergian' => 'Traveling', 'Ibu Bapak' => 'Orang tua', 'SDS Food' => 'SDS',
        'Entertainment' => 'Entertainment', 'Kirim Saldo' => 'Others', 'Terima Saldo' => 'Others', 'Transaksi Titip' => 'Others',
        'Balance Correction' => 'Corrections', 'Saldo Awal' => 'Corrections', 'Audio' => 'Entertainment',
        // No equivalent yet: created as-is.
        'Uang Rika Keluar' => null, 'Uang Rika Masuk' => null, 'Rika' => null, 'Wedding' => null, 'Bisnis' => null,
        'Hutang' => null, 'Kesehatan' => null, 'Game' => null, 'Self Development' => null, 'Bowoan' => null,
    ];

    public function handle(): int
    {
        $file = $this->argument('file');
        if (!is_file($file)) {
            $this->error("File not found: $file");
            return self::FAILURE;
        }
        $ledgerId = (int) $this->option('ledger');
        $userId = (int) $this->option('user');

        $cashew = new PDO('sqlite:' . $file, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $cashew->exec('PRAGMA query_only = 1');

        $cutoff = $this->option('cutoff')
            ? Carbon::parse($this->option('cutoff'))
            : Carbon::parse(DB::table('transactions')->where('ledger_id', $ledgerId)->min('date'));
        $this->info('Cutoff (rows must be before): ' . $cutoff->toDateTimeString());

        if (DB::table('transactions')->where('ledger_id', $ledgerId)->where('date', '<', $cutoff)->exists()) {
            $this->error('The ledger already has transactions before the cutoff — looks like an earlier import. Aborting.');
            return self::FAILURE;
        }

        $tz = config('app.timezone');
        $commit = (bool) $this->option('commit');
        $stats = [];

        DB::beginTransaction();
        try {
            // ---- accounts & categories ------------------------------------------------
            $accounts = DB::table('accounts')->where('ledger_id', $ledgerId)->pluck('id', 'name')->all();
            $before = $this->balances($ledgerId);
            $walletName = $cashew->query('select wallet_pk, name from wallets')->fetchAll(PDO::FETCH_KEY_PAIR);
            $walletAcc = [];
            foreach ($walletName as $pk => $name) {
                $map = self::WALLETS[$name] ?? null;
                if ($map === null) {
                    continue; // e.g. the empty "Test" wallet
                }
                [$accName, $type] = is_array($map) ? $map : [$map, null];
                if (!isset($accounts[$accName])) {
                    if (!$type) {
                        throw new \RuntimeException("Account \"$accName\" does not exist (needed for wallet \"$name\").");
                    }
                    $accounts[$accName] = DB::table('accounts')->insertGetId([
                        'ledger_id' => $ledgerId, 'user_id' => $userId, 'name' => $accName, 'type' => $type,
                        'balance' => 0, 'base_balance' => 0, 'sort_order' => 999, 'color' => '#3b82f6',
                        'created_at' => now(), 'updated_at' => now(),
                    ]);
                    $stats['created accounts'][] = $accName;
                }
                $walletAcc[$pk] = $accounts[$accName];
            }

            $cats = DB::table('categories')->where('ledger_id', $ledgerId)->pluck('id', 'name')->all();
            $cashewCat = [];
            foreach ($cashew->query('select category_pk, name, main_category_pk from categories') as $row) {
                $cashewCat[$row['category_pk']] = $row;
            }
            $catFor = function (string $pk) use (&$cats, $cashewCat, $ledgerId, &$stats) {
                $row = $cashewCat[$pk];
                $name = $row['main_category_pk'] ? $cashewCat[$row['main_category_pk']]['name'] : $row['name'];
                if (!array_key_exists($name, self::CATEGORIES)) {
                    throw new \RuntimeException("No mapping for Cashew category \"$name\".");
                }
                $target = self::CATEGORIES[$name] ?? $name;
                if (!isset($cats[$target])) {
                    $cats[$target] = DB::table('categories')->insertGetId([
                        'ledger_id' => $ledgerId, 'name' => $target, 'type' => 'both', 'icon' => '🏷️', 'color' => '#94a3b8',
                        'created_at' => now(), 'updated_at' => now(),
                    ]);
                    $stats['created categories'][] = $target;
                }
                return $cats[$target];
            };
            $cicilanCat = $cats['Cicilan'] ?? throw new \RuntimeException('Category "Cicilan" is missing.');
            $correctionCat = $cats['Corrections'] ?? throw new \RuntimeException('Category "Corrections" is missing.');

            // ---- rows -----------------------------------------------------------------
            $rows = $cashew->prepare('select * from transactions where paid = 1 and date_created < ? order by date_created');
            $rows->execute([$cutoff->copy()->setTimezone($tz)->timestamp]);
            $rows = $rows->fetchAll(PDO::FETCH_ASSOC);
            $byPk = array_column($rows, null, 'transaction_pk');
            $skipUnpaid = (int) $cashew->query('select count(*) from transactions where paid = 0 and date_created < ' . $cutoff->timestamp)->fetchColumn();

            $date = fn($ts) => Carbon::createFromTimestamp($ts, $tz)->format('Y-m-d H:i:s');
            $ins = [];       // plain rows to insert
            $net = [];       // account id => net effect on its balance
            $series = [];    // type-2 (installment) rows grouped by series name
            $used = [];

            foreach ($rows as $r) {
                if (isset($used[$r['transaction_pk']]) || !isset($walletAcc[$r['wallet_fk']])) {
                    continue;
                }
                $title = trim($r['name']) !== '' ? trim($r['name']) : ($cashewCat[$r['category_fk']]['name'] ?? 'Transaction');
                $notes = trim((string) $r['note']) !== '' ? trim($r['note']) : null;

                // Transfer: the leg carrying paired_transaction_fk is the "out" leg.
                if ($r['paired_transaction_fk']) {
                    $other = $byPk[$r['paired_transaction_fk']] ?? null;
                    if ($other && abs($r['amount'] + $other['amount']) < 0.5 && isset($walletAcc[$other['wallet_fk']])) {
                        $out = $r['amount'] < 0 ? $r : $other;
                        $in = $r['amount'] < 0 ? $other : $r;
                        $used[$out['transaction_pk']] = $used[$in['transaction_pk']] = true;
                        $from = $walletAcc[$out['wallet_fk']];
                        $to = $walletAcc[$in['wallet_fk']];
                        $amt = abs($out['amount']);
                        if ($from === $to) {
                            continue; // two Cashew wallets that map to one account (e.g. both paylaters)
                        }
                        $nt = trim((string) $out['note']);
                        $ins[] = ['account_id' => $from, 'to_account_id' => $to, 'category_id' => null, 'amount' => $amt,
                            'date' => $date($out['date_created']), 'title' => 'Transfer', 'notes' => $nt !== '' ? $nt : null, 'type' => 'transfer'];
                        $net[$from] = ($net[$from] ?? 0) - $amt;
                        $net[$to] = ($net[$to] ?? 0) + $amt;
                        $stats['transfers'] = ($stats['transfers'] ?? 0) + 1;
                        continue;
                    }
                    // Broken pair: keep the money movement as a correction on its own account.
                    $stats['broken transfer legs → corrections'] = ($stats['broken transfer legs → corrections'] ?? 0) + 1;
                    $r['category_fk'] = null;
                }

                $acc = $walletAcc[$r['wallet_fk']];
                $amt = abs((float) $r['amount']);
                if ($amt < 0.01) {
                    continue;
                }
                $isIncome = $r['amount'] > 0;
                $cat = $r['category_fk'] ? $catFor($r['category_fk']) : $correctionCat;
                $row = ['account_id' => $acc, 'to_account_id' => null, 'category_id' => $cat, 'amount' => $amt,
                    'date' => $date($r['date_created']), 'title' => mb_substr($title, 0, 255), 'notes' => $notes,
                    'type' => $isIncome ? 'income' : 'expense', 'installment_id' => null];
                $net[$acc] = ($net[$acc] ?? 0) + ($isIncome ? $amt : -$amt);

                if ((int) $r['type'] === 2 && !$isIncome) {
                    $row['category_id'] = $cicilanCat;
                    $key = trim($r['name']) === '' ? 'Beelink Mini S' : trim(preg_replace('/^cicilan\s+/i', '', $title));
                    $series[$key][] = $row;
                    continue;
                }
                $ins[] = $row;
            }

            // Installment series: finished ones become paid Installments; ones still running in
            // Watermelon stay plain history so the existing plans are not touched.
            $running = $cashew->query("select distinct name from transactions where type = 2 and date_created >= {$cutoff->timestamp}")->fetchAll(PDO::FETCH_COLUMN);
            $runningKeys = array_map(fn($n) => trim(preg_replace('/^cicilan\s+/i', '', $n)), $running);
            $runningKeys[] = 'Beelink Mini S';
            $runningKeys[] = 'Mikrotik'; // "Tokopedia - Mikrotik Cicilan"
            foreach ($series as $key => $payments) {
                $isRunning = false;
                foreach ($runningKeys as $rk) {
                    if ($rk !== '' && (stripos($key, $rk) !== false || stripos($rk, $key) !== false)) {
                        $isRunning = true;
                    }
                }
                $total = array_sum(array_column($payments, 'amount'));
                if (!$isRunning && count($payments) >= 2) {
                    $first = $payments[0];
                    $iid = DB::table('installments')->insertGetId([
                        'ledger_id' => $ledgerId, 'title' => mb_substr($key, 0, 255), 'base_price' => $total, 'duration_months' => count($payments),
                        'interest_rate' => 0, 'monthly_amount' => round($total / count($payments), 2), 'total_amount' => $total,
                        'paid_amount' => $total, 'start_date' => substr($first['date'], 0, 10), 'account_id' => $first['account_id'],
                        'category_id' => $cicilanCat, 'created_at' => $first['date'], 'updated_at' => now(),
                    ]);
                    foreach ($payments as $p) {
                        $p['installment_id'] = $iid;
                        $ins[] = $p;
                    }
                    $stats['finished installments'][] = "$key ×" . count($payments);
                } else {
                    foreach ($payments as $p) {
                        $ins[] = $p;
                    }
                    $stats['installment payments kept as history'][] = "$key ×" . count($payments);
                }
            }

            foreach ($ins as &$t) {
                $t += ['installment_id' => null, 'ledger_id' => $ledgerId, 'user_id' => $userId, 'created_at' => $t['date'], 'updated_at' => now()];
                unset($t);
            }
            foreach (array_chunk($ins, 500) as $chunk) {
                DB::table('transactions')->insert($chunk);
            }
            $stats['transactions inserted'] = count($ins);
            $stats['unpaid rows skipped'] = $skipUnpaid;

            // ---- keep today's balances identical --------------------------------------
            foreach ($net as $accId => $n) {
                DB::table('accounts')->where('id', $accId)->update(['base_balance' => DB::raw('base_balance - ' . round($n, 2))]);
            }

            $after = $this->balances($ledgerId);
            $bad = [];
            foreach ($after as $id => $b) {
                if (abs($b - ($before[$id] ?? 0)) > 0.5) {
                    $bad[] = "#$id before=" . ($before[$id] ?? 0) . " after=$b";
                }
            }
            $this->report($ledgerId, $stats, $bad);

            if ($bad) {
                throw new \RuntimeException('Balances changed — rolled back.');
            }
            if ($commit) {
                DB::commit();
                $this->info('COMMITTED.');
            } else {
                DB::rollBack();
                $this->warn('Dry run: rolled back, nothing written. Re-run with --commit to apply.');
            }
        } catch (\Throwable $e) {
            DB::rollBack();
            $this->error($e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')');
            return self::FAILURE;
        }
        return self::SUCCESS;
    }

    private function balances(int $ledgerId): array
    {
        $out = [];
        foreach (\App\Models\Account::where('ledger_id', $ledgerId)->get() as $a) {
            $out[$a->id] = (float) $a->balance;
        }
        return $out;
    }

    private function report(int $ledgerId, array $stats, array $bad): void
    {
        foreach ($stats as $k => $v) {
            $this->line(str_pad($k, 40) . (is_array($v) ? count($v) . ': ' . implode(', ', $v) : $v));
        }
        $this->line($bad ? 'BALANCE MISMATCH: ' . implode('; ', $bad) : 'All account balances unchanged: OK');
        $this->newLine();
        $this->line('Per year (income / expense / transfers):');
        $q = DB::table('transactions')->where('ledger_id', $ledgerId)->where('date', '<', '2026-04-13')
            ->selectRaw("YEAR(date) y, SUM(type='income') ni, SUM(CASE WHEN type='income' THEN amount ELSE 0 END) i, SUM(type='expense') ne, SUM(CASE WHEN type='expense' THEN amount ELSE 0 END) e, SUM(type='transfer') nt")
            ->groupBy('y')->orderBy('y')->get();
        foreach ($q as $r) {
            $this->line(sprintf('  %d  income %s (%d)  expense %s (%d)  transfers %d', $r->y, number_format($r->i), $r->ni, number_format($r->e), $r->ne, $r->nt));
        }
        $this->newLine();
        $this->line('Account opening balances (base_balance) after import:');
        foreach (DB::table('accounts')->where('ledger_id', $ledgerId)->orderBy('id')->get() as $a) {
            $this->line(sprintf('  %-22s %16s', $a->name, number_format($a->base_balance)));
        }
    }
}
