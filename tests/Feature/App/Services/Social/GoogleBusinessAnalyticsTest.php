<?php

declare(strict_types=1);

use App\Enums\SocialAccount\Status;
use App\Exceptions\Analytics\AnalyticsCollectionException;
use App\Models\SocialAccount;
use App\Services\Social\GoogleBusinessAnalytics;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    $this->account = SocialAccount::factory()->googleBusiness()->create([
        'status' => Status::Connected,
        'access_token' => 'test-access-token',
        'token_expires_at' => now()->addHour(),
        'meta' => [
            'location_id' => 'accounts/1/locations/2',
            'location_name' => 'locations/2',
        ],
    ]);

    $this->analytics = app(GoogleBusinessAnalytics::class);
    $this->start = CarbonImmutable::parse('2026-06-01');
    $this->end = CarbonImmutable::parse('2026-06-30');
    $this->baseUrl = config('trypost.platforms.google_business.performance_api');
});

test('google business returns daily series and totals from every response group', function () {
    Http::fake([
        $this->baseUrl.'/*' => Http::response([
            'multiDailyMetricTimeSeries' => [
                [
                    'dailyMetricTimeSeries' => [
                        [
                            'dailyMetric' => 'WEBSITE_CLICKS',
                            'timeSeries' => [
                                'datedValues' => [
                                    [
                                        'date' => ['year' => 2026, 'month' => 6, 'day' => 2],
                                        'value' => '5',
                                    ],
                                    [
                                        'date' => ['year' => 2026, 'month' => 6, 'day' => 1],
                                        'value' => '10',
                                    ],
                                    [
                                        'date' => ['year' => 2026, 'month' => 6, 'day' => 3],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
                [
                    'dailyMetricTimeSeries' => [
                        [
                            'dailyMetric' => 'CALL_CLICKS',
                            'timeSeries' => [
                                'datedValues' => [
                                    [
                                        'date' => ['year' => 2026, 'month' => 6, 'day' => 1],
                                        'value' => '3',
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ]),
    ]);

    $metrics = collect(
        $this->analytics->getMetrics($this->account, $this->start, $this->end),
    )->keyBy('key');

    expect($metrics)->toHaveCount(7)
        ->and($metrics['website_clicks']['value'])->toBe(15)
        ->and($metrics['website_clicks']['series'])->toBe([
            ['date' => '2026-06-01', 'value' => 10],
            ['date' => '2026-06-02', 'value' => 5],
            ['date' => '2026-06-03', 'value' => 0],
        ])
        ->and($metrics['call_clicks']['value'])->toBe(3)
        ->and($metrics['direction_requests']['value'])->toBeNull()
        ->and($metrics['direction_requests']['series'])->toBe([]);
});

test('google business requests the short location name and repeated metric parameters', function () {
    Http::fake([
        $this->baseUrl.'/*' => Http::response([
            'multiDailyMetricTimeSeries' => [],
        ]),
    ]);

    $this->analytics->getMetrics($this->account, $this->start, $this->end);

    Http::assertSent(function (Request $request): bool {
        $url = $request->url();

        return str_starts_with(
            $url,
            $this->baseUrl.'/locations/2:fetchMultiDailyMetricsTimeSeries?',
        )
            && substr_count($url, 'dailyMetrics=') === 7
            && str_contains($url, 'dailyMetrics=WEBSITE_CLICKS')
            && str_contains($url, 'dailyMetrics=CALL_CLICKS')
            && ! str_contains($url, 'dailyMetrics%5B')
            && ! str_contains($url, 'BUSINESS_CONVERSATIONS')
            && $request->hasHeader('Authorization', 'Bearer test-access-token');
    });
});

test('google business does not persist or cache the analytics results', function () {
    Http::fake([
        $this->baseUrl.'/*' => Http::response([
            'multiDailyMetricTimeSeries' => [],
        ]),
    ]);

    $this->analytics->getMetrics($this->account, $this->start, $this->end);
    $this->analytics->getMetrics($this->account, $this->start, $this->end);

    Http::assertSentCount(2);
});

test('google business retrieves monthly keyword pages and retains privacy thresholds', function () {
    Http::fakeSequence()
        ->push([
            'searchKeywordsCounts' => [
                [
                    'searchKeyword' => 'software company',
                    'insightsValue' => ['value' => '320'],
                ],
            ],
            'nextPageToken' => 'page-2',
        ])
        ->push([
            'searchKeywordsCounts' => [
                [
                    'searchKeyword' => 'local software development',
                    'insightsValue' => ['threshold' => '15'],
                ],
            ],
        ]);

    $keywords = $this->analytics->getSearchKeywords(
        $this->account,
        $this->start,
        $this->end,
    );

    expect($keywords)->toBe([
        [
            'keyword' => 'software company',
            'value' => 320,
            'estimated' => false,
        ],
        [
            'keyword' => 'local software development',
            'value' => 15,
            'estimated' => true,
        ],
    ]);

    Http::assertSentCount(2);

    Http::assertSent(function (Request $request): bool {
        $url = urldecode($request->url());

        return str_contains($url, '/locations/2/searchkeywords/impressions/monthly')
            && str_contains($url, 'monthlyRange.start_month.year=2026')
            && str_contains($url, 'monthlyRange.start_month.month=6')
            && str_contains($url, 'monthlyRange.end_month.month=6');
    });

    Http::assertSent(fn (Request $request): bool => str_contains($request->url(), 'pageToken=page-2'));
});

test('google business rejects a missing location without contacting the api', function () {
    Http::fake();

    $this->account->update(['meta' => []]);

    expect(fn () => $this->analytics->getMetrics(
        $this->account->fresh(),
        $this->start,
        $this->end,
    ))->toThrow(AnalyticsCollectionException::class);

    Http::assertNothingSent();
});

test('google business does not turn an api failure into zero metrics', function (int $status) {
    Http::fake([
        $this->baseUrl.'/*' => Http::response([], $status),
    ]);

    expect(fn () => $this->analytics->getMetrics(
        $this->account,
        $this->start,
        $this->end,
    ))->toThrow(AnalyticsCollectionException::class);
})->with([401, 403, 429, 500]);
