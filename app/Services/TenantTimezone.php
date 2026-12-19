<?php

namespace App\Services;

use DateTimeZone;

class TenantTimezone
{
    public function resolve(?string $timezone, ?string $fallbackTimezone = null): string
    {
        foreach ([$timezone, $fallbackTimezone, 'America/Mexico_City'] as $candidate) {
            if ($candidate === null || $candidate === '') {
                continue;
            }

            try {
                new DateTimeZone($candidate);

                return $candidate;
            } catch (\Exception) {
                continue;
            }
        }

        return 'America/Mexico_City';
    }
}
