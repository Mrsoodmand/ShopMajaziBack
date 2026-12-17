<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** External gateway: one payment a partner site opened (App\Http\Controllers\Gateway\ApiController). Amount in Rial. */
class GatewayPayment extends Model
{
    /** Verified with the gateway: 1 = not reported to the site yet, 2 = reported. */
    public const PAID = [1, 2];

    protected $guarded = ['id'];

    protected $casts = ['amount' => 'integer', 'status' => 'integer', 'verified_at' => 'datetime'];

    public function site()
    {
        return $this->belongsTo(GatewaySite::class, 'gateway_site_id');
    }

    public function isPaid(): bool
    {
        return in_array($this->status, self::PAID, true);
    }

    public function toman(): int
    {
        return intdiv($this->amount, 10);
    }

    /** Record a successful verification, unless another request already did. */
    public function markPaid(array $result): void
    {
        static::whereKey($this->id)->whereNotIn('status', self::PAID)->update([
            'status' => 1,
            'ref' => $result['ref'],
            'card' => $result['card'],
            'verified_at' => now(),
        ]);

        $this->refresh();
    }

    /** True for exactly one caller, however many ask at the same moment. */
    public function claim(): bool
    {
        return static::whereKey($this->id)->where('status', 1)->update(['status' => 2]) === 1;
    }
}
