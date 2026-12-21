<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class () extends Migration {
    /**
     * @throws Throwable
     * @return void
     */
    public function up(): void
    {
        DB::transaction(static function () {
            $ambiguous = DB::table('voucher_tokens')
                ->select('address')
                ->groupBy('address')
                ->havingRaw('COUNT(DISTINCT voucher_id) > 1')
                ->exists();

            if ($ambiguous) {
                throw new RuntimeException('A voucher address belongs to multiple vouchers.');
            }

            DB::update('
                UPDATE vouchers v
                JOIN voucher_tokens plain ON plain.voucher_id = v.id AND plain.need_confirmation = 0
                JOIN voucher_tokens confirmed ON confirmed.voucher_id = v.id AND confirmed.need_confirmation = 1
                SET v.address = COALESCE(v.address, plain.address),
                    v.address_with_confirmation = COALESCE(v.address_with_confirmation, confirmed.address)
                WHERE v.address IS NULL OR v.address_with_confirmation IS NULL
            ');

            $invalid = DB::selectOne('
                SELECT v.id
                FROM vouchers v
                LEFT JOIN voucher_tokens plain ON plain.voucher_id = v.id AND plain.need_confirmation = 0
                LEFT JOIN voucher_tokens confirmed ON confirmed.voucher_id = v.id AND confirmed.need_confirmation = 1
                WHERE plain.id IS NULL OR confirmed.id IS NULL
                    OR NOT (BINARY v.address <=> BINARY plain.address)
                    OR NOT (BINARY v.address_with_confirmation <=> BINARY confirmed.address)
                    OR EXISTS (
                        SELECT 1 FROM voucher_tokens t WHERE t.voucher_id = v.id AND t.need_confirmation NOT IN (0, 1)
                    )
                LIMIT 1
            ');

            if ($invalid) {
                throw new RuntimeException("Voucher $invalid->id has missing or conflicting addresses.");
            }
        });
    }

    /**
     * @return void
     */
    public function down(): void
    {
    }
};
