<?php

declare(strict_types=1);

namespace App\Actions\Analytics;

use App\Exceptions\Analytics\AnalyticsCollectionException;
use App\Models\SocialAccount;
use App\Models\User;
use App\Services\Social\GoogleBusinessAnalytics;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;

class BuildGoogleBusinessInsights
{
    public function __construct(
        private readonly GoogleBusinessAnalytics $analytics,
        private readonly ResolveAnalyticsRangePreset $presets,
    ) {}

    public function handle(SocialAccount $account, User $user, array $validated): array
    {
        ['range' => $range, 'selection' => $selection] = $this->presets->selection(
            $validated,
            $user->timezone,
        );

        $today = CarbonImmutable::today($user->timezone);

        $end = CarbonImmutable::parse(
            data_get($selection, 'end', $today->toDateString()),
            $user->timezone,
        )->min($today);

        $start = CarbonImmutable::parse(
            data_get($selection, 'start', $end->subDays(29)->toDateString()),
            $user->timezone,
        )->min($end);

        $metrics = null;
        $keywords = null;

        try {
            $metrics = $this->analytics->getMetrics($account, $start, $end);
        } catch (AnalyticsCollectionException|ConnectionException) {
            // An unavailable API must not be reported as zero activity.
        }

        try {
            $keywords = $this->analytics->getSearchKeywords($account, $start, $end);
        } catch (AnalyticsCollectionException|ConnectionException) {
            // Search keyword availability is independent of daily metrics.
        }

        return [
            'range' => $range,
            'today' => $today->toDateString(),
            'start' => $start->toDateString(),
            'end' => $end->toDateString(),
            'metrics' => $metrics,
            'keywords' => $keywords,
        ];
    }
}
