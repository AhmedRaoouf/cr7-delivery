<?php

namespace App\Rules;

use App\Models\User;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * doc 111 D-182 — a customer's invite code and a promo code are typed in the same field,
 * and a promo code wins (`CheckoutPricer`). An office code equal to someone's invite code
 * would silently take that customer's code away from every friend they share it with.
 * Compared without case: the customer's keyboard types either.
 */
class NotAReferralCode implements ValidationRule
{
    public const string MESSAGE = 'هذا الكود مستخدم ككود دعوة لأحد العملاء، اختر كودًا غيره';

    /** @param  string|null  $current  the code being edited, which may keep its own text */
    public function __construct(private readonly ?string $current = null) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || trim($value) === '') {
            return;
        }

        $code = strtoupper(trim($value));

        if ($this->current !== null && strtoupper(trim($this->current)) === $code) {
            return;
        }

        if (User::query()->whereRaw('UPPER(referral_code) = ?', [$code])->exists()) {
            $fail(self::MESSAGE);
        }
    }
}
