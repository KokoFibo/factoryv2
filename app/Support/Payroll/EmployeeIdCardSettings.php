<?php

namespace App\Support\Payroll;

use App\Models\Setting;
use Illuminate\Support\Facades\Cache;

class EmployeeIdCardSettings
{
    public const GROUP = 'employee_id_card';

    public const KEY = 'employee_id_card_enabled';

    public const CACHE_KEY = 'employee_id_card.enabled';

    public function enabled(): bool
    {
        return Cache::remember(
            self::CACHE_KEY,
            now()->addMinutes(10),
            fn (): bool => (bool) (
                Setting::values(self::GROUP)[self::KEY]
                ?? false
            ),
        );
    }

    public function updateEnabled(bool $enabled): void
    {
        Setting::putMany(self::GROUP, [
            self::KEY => $enabled,
        ]);
        Cache::forget(self::CACHE_KEY);
    }
}
