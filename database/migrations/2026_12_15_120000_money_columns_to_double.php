<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * Money kept in MySQL FLOAT comes back rounded to 6 significant digits: a payment of 11,604,350 toman was read as
 * 11,604,400, so the bank's verify (which compares the amount it took with the amount we ask about) failed and the
 * buyer was charged without the order going through (payments 4130, 4131). The value is stored exactly — only the
 * read rounds — so DOUBLE keeps every existing value, fractions included, and reads it back exactly.
 */
return new class extends Migration
{
    private const COLUMNS = [
        'payments' => ['price'],
        'partner' => ['wallet', 'deposit'],
        'order_profit' => ['order_price', 'buy_price', 'profit'],
        'partner_profit' => ['order_price', 'profit'],
        'users' => ['blocked_wallet'],
        'virtual__products' => ['toman_price'],
    ];

    public function up(): void
    {
        $this->change('DOUBLE');
    }

    public function down(): void
    {
        $this->change('FLOAT');
    }

    private function change(string $Type): void
    {
        foreach (self::COLUMNS as $Table => $Columns) {
            foreach ($Columns as $Column) {
                $Info = DB::selectOne(
                    'SELECT is_nullable n, column_default d FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ?',
                    [$Table, $Column]
                );
                if (!$Info) {
                    continue;
                }
                $Null = $Info->n === 'YES' ? 'NULL' : 'NOT NULL';
                $Default = $Info->d === null || strtoupper((string) $Info->d) === 'NULL' ? ($Info->n === 'YES' ? ' DEFAULT NULL' : '') : ' DEFAULT ' . DB::getPdo()->quote((string) $Info->d);
                DB::statement("ALTER TABLE `$Table` MODIFY `$Column` $Type $Null$Default");
            }
        }
    }
};
