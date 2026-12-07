<?php

namespace App\Enums;

/**
 * doc 112, D-185 — the life of a prescription sent to a pharmacy.
 *
 * `pending` waits for the pharmacy, `quoted` waits for the customer; every other state is
 * final. `accepted` is the one that became an order (`order_group_id`).
 */
enum PrescriptionStatus: string
{
    case Pending = 'pending';
    case Quoted = 'quoted';
    case Accepted = 'accepted';
    case DeclinedByPharmacy = 'declined_by_pharmacy';
    case DeclinedByCustomer = 'declined_by_customer';
    case Expired = 'expired';
    case Cancelled = 'cancelled';

    /** @return list<self> */
    public static function open(): array
    {
        return [self::Pending, self::Quoted];
    }

    /** @return list<string> */
    public static function openValues(): array
    {
        return array_map(static fn (self $s) => $s->value, self::open());
    }

    public function isOpen(): bool
    {
        return in_array($this, self::open(), true);
    }
}
