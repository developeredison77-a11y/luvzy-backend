<?php

declare(strict_types=1);

namespace App\Services\Referrals;

use BaconQrCode\Common\ErrorCorrectionLevel;
use BaconQrCode\Encoder\Encoder;

/** QR modules for a share link. Clients draw '1' as dark and add their own quiet zone (4 modules). */
final class ReferralQrMatrix
{
    /** @return array{size: int, rows: list<string>} */
    public function rows(string $content): array
    {
        $level = match (strtoupper((string) config('referrals.qr_error_correction', 'M'))) {
            'L' => ErrorCorrectionLevel::L(),
            'Q' => ErrorCorrectionLevel::Q(),
            'H' => ErrorCorrectionLevel::H(),
            default => ErrorCorrectionLevel::M(),
        };
        $matrix = Encoder::encode($content, $level, 'UTF-8')->getMatrix();
        $size = $matrix->getWidth();
        $rows = [];
        for ($y = 0; $y < $size; $y++) {
            $row = '';
            for ($x = 0; $x < $size; $x++) {
                $row .= $matrix->get($x, $y) === 1 ? '1' : '0';
            }
            $rows[] = $row;
        }

        return ['size' => $size, 'rows' => $rows];
    }
}
