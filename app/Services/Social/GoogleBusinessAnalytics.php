<?php

declare(strict_types=1);

namespace App\Services\Social;

use App\Enums\Analytics\CollectionError;
use App\Exceptions\Analytics\AnalyticsCollectionException;
use App\Models\SocialAccount;
use App\Services\Social\Concerns\HasSocialHttpClient;
use App\Support\Analytics\AnalyticsAccessToken;
use App\Support\GoogleBusinessResourceName;
use Carbon\CarbonInterface;
use Illuminate\Http\Client\Response;

class GoogleBusinessAnalytics
{
    use HasSocialHttpClient;

    private const METRICS = [
        'BUSINESS_IMPRESSIONS_DESKTOP_SEARCH' => 'desktop_search_impressions',
        'BUSINESS_IMPRESSIONS_MOBILE_SEARCH' => 'mobile_search_impressions',
        'BUSINESS_IMPRESSIONS_DESKTOP_MAPS' => 'desktop_map_impressions',
        'BUSINESS_IMPRESSIONS_MOBILE_MAPS' => 'mobile_map_impressions',
        'WEBSITE_CLICKS' => 'website_clicks',
        'CALL_CLICKS' => 'call_clicks',
        'BUSINESS_DIRECTION_REQUESTS' => 'direction_requests',
    ];

    /**
     * @return list<array{
     *     key: string,
     *     value: ?int,
     *     series: list<array{date: string, value: int}>
     * }>
     */
    public function getMetrics(
        SocialAccount $account,
        CarbonInterface $since,
        CarbonInterface $until,
    ): array {
        $location = $this->location($account);
        $token = AnalyticsAccessToken::for($account);
        $baseUrl = config('trypost.platforms.google_business.performance_api');
        $query = $this->buildQuery($since, $until);

        $response = $this->interactive()->socialHttp()
            ->withToken($token)
            ->get("{$baseUrl}/{$location}:fetchMultiDailyMetricsTimeSeries?{$query}");

        $payload = $this->payload($response);
        $series = [];

        foreach (data_get($payload, 'multiDailyMetricTimeSeries', []) as $group) {
            foreach (data_get($group, 'dailyMetricTimeSeries', []) as $entry) {
                $metric = data_get($entry, 'dailyMetric');

                if (! isset(self::METRICS[$metric])) {
                    continue;
                }

                foreach (data_get($entry, 'timeSeries.datedValues', []) as $point) {
                    $year = (int) data_get($point, 'date.year');
                    $month = (int) data_get($point, 'date.month');
                    $day = (int) data_get($point, 'date.day');

                    if (! checkdate($month, $day, $year)) {
                        continue;
                    }

                    $date = sprintf('%04d-%02d-%02d', $year, $month, $day);
                    $series[$metric][$date] = (int) data_get($point, 'value', 0);
                }
            }
        }

        $metrics = [];

        foreach (self::METRICS as $metric => $key) {
            $values = $series[$metric] ?? [];

            ksort($values);

            $metrics[] = [
                'key' => $key,
                'value' => $values === [] ? null : array_sum($values),
                'series' => collect($values)
                    ->map(fn (int $value, string $date): array => [
                        'date' => $date,
                        'value' => $value,
                    ])
                    ->values()
                    ->all(),
            ];
        }

        return $metrics;
    }

    /**
     * @return list<array{keyword: string, value: int, estimated: bool}>
     */
    public function getSearchKeywords(
        SocialAccount $account,
        CarbonInterface $since,
        CarbonInterface $until,
    ): array {
        $location = $this->location($account);
        $token = AnalyticsAccessToken::for($account);
        $baseUrl = config('trypost.platforms.google_business.performance_api');

        $keywords = [];
        $pageToken = null;
        $seenTokens = [];

        do {
            $response = $this->interactive()->socialHttp()
                ->withToken($token)
                ->get("{$baseUrl}/{$location}/searchkeywords/impressions/monthly", [
                    'monthlyRange.start_month.year' => (int) $since->format('Y'),
                    'monthlyRange.start_month.month' => (int) $since->format('n'),
                    'monthlyRange.end_month.year' => (int) $until->format('Y'),
                    'monthlyRange.end_month.month' => (int) $until->format('n'),
                    'pageSize' => 100,
                    ...($pageToken === null ? [] : ['pageToken' => $pageToken]),
                ]);

            $payload = $this->payload($response);

            foreach (data_get($payload, 'searchKeywordsCounts', []) as $entry) {
                $keyword = data_get($entry, 'searchKeyword');
                $value = data_get($entry, 'insightsValue.value');
                $threshold = data_get($entry, 'insightsValue.threshold');

                if (blank($keyword) || ($value === null && $threshold === null)) {
                    continue;
                }

                $keywords[] = [
                    'keyword' => (string) $keyword,
                    'value' => (int) ($value ?? $threshold),
                    'estimated' => $threshold !== null,
                ];
            }

            $pageToken = data_get($payload, 'nextPageToken');

            if (filled($pageToken)) {
                if (in_array($pageToken, $seenTokens, true)) {
                    throw new AnalyticsCollectionException(
                        CollectionError::Malformed,
                        'Google Business returned a repeated page token.',
                    );
                }

                $seenTokens[] = $pageToken;
            }
        } while (filled($pageToken));

        return $keywords;
    }

    private function location(SocialAccount $account): string
    {
        $location = GoogleBusinessResourceName::connectedLocation($account->meta);

        if ($location === null) {
            throw new AnalyticsCollectionException(
                CollectionError::Unsupported,
                'Missing Google Business location.',
            );
        }

        if (! preg_match('~\Alocations/[0-9]+\z~', $location['name'])) {
            throw new AnalyticsCollectionException(
                CollectionError::Malformed,
                'Invalid Google Business location resource name.',
            );
        }

        return $location['name'];
    }

    private function payload(Response $response): array
    {
        if (! $response->successful()) {
            $error = match ($response->status()) {
                401 => CollectionError::Authentication,
                403 => CollectionError::Permission,
                429 => CollectionError::RateLimited,
                default => CollectionError::Transient,
            };

            throw new AnalyticsCollectionException(
                $error,
                'Google Business Performance API request failed.',
            );
        }

        $payload = $response->json();

        if (! is_array($payload)) {
            throw new AnalyticsCollectionException(
                CollectionError::Malformed,
                'Invalid Google Business Performance API response.',
            );
        }

        return $payload;
    }

    private function buildQuery(
        CarbonInterface $since,
        CarbonInterface $until,
    ): string {
        $metrics = implode('&', array_map(
            fn (string $metric): string => 'dailyMetrics='.urlencode($metric),
            array_keys(self::METRICS),
        ));

        $range = http_build_query([
            'dailyRange.start_date.year' => $since->format('Y'),
            'dailyRange.start_date.month' => $since->format('n'),
            'dailyRange.start_date.day' => $since->format('j'),
            'dailyRange.end_date.year' => $until->format('Y'),
            'dailyRange.end_date.month' => $until->format('n'),
            'dailyRange.end_date.day' => $until->format('j'),
        ]);

        return "{$metrics}&{$range}";
    }
}
