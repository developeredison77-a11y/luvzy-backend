<?php

declare(strict_types=1);

namespace App\Services\Admin;

/** Masks member phone numbers on finance and call pages; full numbers need `users.contact.view` on the user page. */
final class PhoneMask
{
    public static function mask(?string $phone): ?string
    {
        $phone = trim((string) $phone);
        if ($phone === '') {
            return null;
        }

        $digits = preg_replace('/\D+/', '', $phone) ?? '';
        if (strlen($digits) <= 4) {
            return str_repeat('•', strlen($digits));
        }

        return str_repeat('•', strlen($digits) - 4).substr($digits, -4);
    }
}
