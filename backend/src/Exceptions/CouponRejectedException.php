<?php

declare(strict_types=1);

namespace MedEx\Exceptions;

/** A coupon was refused at checkout. The attempt is logged in coupon_redemptions as 'failed'. */
final class CouponRejectedException extends HttpException
{
    public function __construct(string $message, public readonly ?int $couponId, public readonly string $couponCode)
    {
        parent::__construct(400, $message);
    }
}
