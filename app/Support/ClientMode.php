<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Client type, chosen by an administrator in the Windows app:
 *
 *  - "qr"      (default): employees generate and print QR labels from the
 *              mobile app, then scan them to count.
 *  - "barcode": the client's products already carry a barcode, imported
 *              from the CSV into products.prd_barcode. QR generation is
 *              hidden on the phones and refused by the API for employees;
 *              the phones scan the barcode to find the product.
 *
 * Stored in app_settings (key client_mode). Before the migration ran, or
 * with an unknown stored value, the mode is "qr", the historical behaviour.
 */
class ClientMode
{
    public const KEY = 'client_mode';
    public const QR = 'qr';
    public const BARCODE = 'barcode';
    public const MODES = [self::QR, self::BARCODE];

    public static function current(): string
    {
        if (!Schema::hasTable('app_settings')) {
            return self::QR;
        }
        $value = DB::table('app_settings')->where('setting_key', self::KEY)->value('setting_value');
        return in_array($value, self::MODES, true) ? $value : self::QR;
    }

    public static function set(string $mode): void
    {
        if (!in_array($mode, self::MODES, true)) {
            throw new \InvalidArgumentException("Unknown client mode: {$mode}");
        }
        DB::table('app_settings')->updateOrInsert(
            ['setting_key' => self::KEY],
            ['setting_value' => $mode, 'updated_at' => now()]
        );
    }

    public static function qrGenerationEnabled(): bool
    {
        return self::current() === self::QR;
    }

    /** What GET /api/settings returns. */
    public static function present(): array
    {
        $mode = self::current();
        return [
            'client_mode' => $mode,
            'qr_generation' => $mode === self::QR,
        ];
    }
}
