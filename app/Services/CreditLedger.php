<?php

namespace App\Services;

use App\Models\CreditTransaction;
use App\Models\Generation;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Every change to a user's balance goes through here as an append-only
 * transaction, and users.balance_nano is kept equal to their sum.
 *
 * A generation reserves its worst-case cost when submitted (hold). Once it is
 * final the hold is given back (release) and the actual cost is taken
 * (charge). A unique index on (generation_id, type) means each of those can
 * only ever be recorded once.
 */
class CreditLedger
{
    public function purchase(User $user, int $amountNano): CreditTransaction
    {
        return DB::transaction(fn () => $this->post($user->id, CreditTransaction::PURCHASE, $amountNano, null, 'Bought credits'));
    }

    /** Call inside a transaction that has locked the user's row and checked their balance. */
    public function hold(Generation $generation): void
    {
        $this->post($generation->user_id, CreditTransaction::HOLD, -$generation->max_cost_nano, $generation->id, 'Reserved for generation');
    }

    /** Give the hold back and take the actual cost. Call inside the transaction that finalises the generation. */
    public function settle(Generation $generation, int $chargeNano): void
    {
        $this->release($generation);

        if ($chargeNano > 0) {
            $this->post($generation->user_id, CreditTransaction::CHARGE, -$chargeNano, $generation->id, 'Generation cost');
        }
    }

    public function release(Generation $generation): void
    {
        $held = CreditTransaction::query()
            ->where('generation_id', $generation->id)
            ->where('type', CreditTransaction::HOLD)
            ->value('amount_nano');

        if ($held !== null) {
            $this->post($generation->user_id, CreditTransaction::RELEASE, -$held, $generation->id, 'Reservation returned');
        }
    }

    private function post(int $userId, string $type, int $amountNano, ?int $generationId, string $description): CreditTransaction
    {
        $transaction = CreditTransaction::create([
            'user_id' => $userId,
            'generation_id' => $generationId,
            'type' => $type,
            'amount_nano' => $amountNano,
            'description' => $description,
        ]);

        User::whereKey($userId)->increment('balance_nano', $amountNano);

        return $transaction;
    }
}
