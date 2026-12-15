<?php

namespace App\Services\Payments;

/** What the gateway says about a payment now (admin › تراکنش‌ها › استعلام از بانک). */
final class InquiryResult
{
    public function __construct(
        public readonly bool $paid,              // paid and verified at the bank
        public readonly ?int $rial = null,       // the amount the bank took
        public readonly ?string $refId = null,
        public readonly ?string $card = null,    // masked card number
        public readonly ?string $paidAt = null,  // Y-m-d H:i:s, Tehran time
        public readonly string $message = '',
    ) {
    }
}
