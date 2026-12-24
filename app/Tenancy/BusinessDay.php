<?php

namespace App\Tenancy;

use App\Models\Tenant;
use Carbon\CarbonImmutable;

/**
 * Today's date where the business is. The app runs in UTC, where an evening
 * in Ontario is already tomorrow, so anything that writes or compares a
 * calendar date (prices in effect, invoices, credits, quotes) asks here.
 */
final class BusinessDay
{
    public static function timezone(?Tenant $tenant = null): string
    {
        return ($tenant ?? CurrentTenant::get())->timezone ?? 'America/Toronto';
    }

    /**
     * The local calendar date at midnight in the app's zone, the way date
     * columns are cast, so the two compare as dates.
     */
    public static function today(?Tenant $tenant = null): CarbonImmutable
    {
        return CarbonImmutable::parse(CarbonImmutable::now(self::timezone($tenant))->toDateString());
    }

    /** When today began, in UTC, for comparing with timestamps. */
    public static function startedAt(?Tenant $tenant = null): CarbonImmutable
    {
        return CarbonImmutable::now(self::timezone($tenant))->startOfDay()->utc();
    }
}
