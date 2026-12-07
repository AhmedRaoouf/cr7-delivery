<?php

namespace App\Support\Prescriptions;

/**
 * doc 112 D-185 — why a prescription was declined, in one catalogue both sides read, so no
 * client carries its own copy of the list. `other` from the pharmacy requires its note
 * (the D-62 rule for cancellations): a bare «سبب آخر» tells the customer nothing.
 */
final class PrescriptionReasons
{
    public const OTHER = 'other';

    /** @var array<string, array{ar: string, en: string}> */
    public const PHARMACY = [
        'unavailable' => ['ar' => 'الأدوية غير متوفرة حاليًا', 'en' => 'The medicines are not available right now'],
        'unclear' => ['ar' => 'الروشتة غير واضحة', 'en' => 'The prescription is not readable'],
        'needs_original' => ['ar' => 'يلزم تقديم الروشتة الأصلية في الصيدلية', 'en' => 'The original prescription must be shown at the pharmacy'],
        self::OTHER => ['ar' => 'سبب آخر', 'en' => 'Another reason'],
    ];

    /** @var array<string, array{ar: string, en: string}> */
    public const CUSTOMER = [
        'too_expensive' => ['ar' => 'السعر مرتفع', 'en' => 'The price is too high'],
        'found_elsewhere' => ['ar' => 'وجدتها في مكان آخر', 'en' => 'I found it elsewhere'],
        'no_longer_needed' => ['ar' => 'لم أعد بحاجة إليها', 'en' => 'I no longer need it'],
        self::OTHER => ['ar' => 'سبب آخر', 'en' => 'Another reason'],
    ];

    /** @return list<string> */
    public static function pharmacyCodes(): array
    {
        return array_keys(self::PHARMACY);
    }

    /** @return list<string> */
    public static function customerCodes(): array
    {
        return array_keys(self::CUSTOMER);
    }

    public static function label(?string $by, ?string $code, string $locale = 'ar'): ?string
    {
        if ($code === null) {
            return null;
        }

        $table = $by === 'customer' ? self::CUSTOMER : self::PHARMACY;
        $row = $table[$code] ?? null;

        return $row === null ? null : $row[str_starts_with($locale, 'en') ? 'en' : 'ar'];
    }

    /** @return array{pharmacy: list<array{code: string, label: string}>, customer: list<array{code: string, label: string}>} */
    public static function catalogue(string $locale): array
    {
        $side = str_starts_with($locale, 'en') ? 'en' : 'ar';
        $list = static fn (array $table) => array_map(
            static fn (string $code, array $row) => ['code' => $code, 'label' => $row[$side]],
            array_keys($table),
            array_values($table),
        );

        return ['pharmacy' => $list(self::PHARMACY), 'customer' => $list(self::CUSTOMER)];
    }
}
