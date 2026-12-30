<script setup lang="ts">
import { trans } from 'laravel-vue-i18n';
import { computed, ref } from 'vue';

import dayjs from '@/dayjs';
import type {
    GoogleBusinessInsightsData,
    GoogleBusinessKeyword,
    GoogleBusinessMetric,
} from '@/types/app/google-business-insights';

const props = defineProps<{
    insights: GoogleBusinessInsightsData;
}>();

const selectedKey = ref<string | null>(null);

const selectedMetric = computed(() => {
    const metrics = props.insights.metrics ?? [];

    return (
        metrics.find((metric) => metric.key === selectedKey.value) ??
        metrics.find((metric) => metric.series.length > 0) ??
        metrics[0]
    );
});

const dailySeries = computed(() => selectedMetric.value?.series ?? []);

const maximum = computed(() =>
    dailySeries.value.reduce(
        (maximum, point) => Math.max(maximum, point.value),
        1,
    ),
);

const keywordPeriod = computed(() => {
    const start = dayjs(props.insights.start).format('MMM YYYY');
    const end = dayjs(props.insights.end).format('MMM YYYY');

    return start === end ? start : `${start} – ${end}`;
});

const selectMetric = (key: string): void => {
    selectedKey.value = key;
};

const metricLabel = (key: string): string =>
    trans(`google_business_insights.${key}`);

const numberLabel = (value: number): string =>
    value.toLocaleString(dayjs.locale());

const metricValue = (metric: GoogleBusinessMetric): string => {
    if (metric.value === null) {
        return '—';
    }

    return numberLabel(metric.value);
};

const keywordValue = (keyword: GoogleBusinessKeyword): string => {
    const value = numberLabel(keyword.value);

    return keyword.estimated ? `<${value}` : value;
};

const keywordTooltip = (keyword: GoogleBusinessKeyword): string | undefined =>
    keyword.estimated
        ? trans('google_business_insights.estimated')
        : undefined;

const dateLabel = (date: string): string =>
    dayjs(date).format('DD MMM YYYY');

const barWidth = (value: number): string =>
    `${(value / maximum.value) * 100}%`;

const isSelected = (key: string): boolean =>
    selectedMetric.value?.key === key;
</script>

<template>
    <div class="space-y-6" data-testid="google-business-insights">
        <p
            v-if="insights.metrics === null"
            class="rounded-lg border border-border p-4 text-sm text-muted-foreground"
        >
            {{ $t('google_business_insights.metrics_unavailable') }}
        </p>

        <template v-else>
            <div class="grid grid-cols-2 gap-3 lg:grid-cols-4">
                <button
                    v-for="metric in insights.metrics"
                    :key="metric.key"
                    type="button"
                    class="min-w-0 rounded-lg border p-4 text-start transition-colors hover:bg-accent"
                    :class="
                        isSelected(metric.key)
                            ? 'border-primary'
                            : 'border-border'
                    "
                    :aria-pressed="isSelected(metric.key)"
                    :data-testid="`gbp-metric-${metric.key}`"
                    @click="selectMetric(metric.key)"
                >
                    <span class="block text-sm text-muted-foreground">
                        {{ metricLabel(metric.key) }}
                    </span>
                    <span class="mt-2 block text-2xl font-semibold tabular-nums">
                        {{ metricValue(metric) }}
                    </span>
                </button>
            </div>

            <section
                v-if="selectedMetric"
                class="rounded-lg border border-border p-4"
                data-testid="gbp-daily-performance"
            >
                <h3 class="font-medium">
                    {{ $t('google_business_insights.daily_performance') }}
                </h3>
                <p class="mb-4 text-sm text-muted-foreground">
                    {{ metricLabel(selectedMetric.key) }}
                </p>

                <div
                    v-if="dailySeries.length"
                    class="max-h-96 space-y-3 overflow-y-auto"
                >
                    <div
                        v-for="point in dailySeries"
                        :key="point.date"
                        class="flex items-center gap-3 text-sm"
                    >
                        <span class="w-28 shrink-0 text-muted-foreground">
                            {{ dateLabel(point.date) }}
                        </span>
                        <div class="h-3 min-w-0 flex-1 rounded bg-muted">
                            <div
                                class="h-3 rounded bg-primary"
                                :style="{ width: barWidth(point.value) }"
                            />
                        </div>
                        <span class="w-16 shrink-0 text-end tabular-nums">
                            {{ numberLabel(point.value) }}
                        </span>
                    </div>
                </div>

                <p v-else class="text-sm text-muted-foreground">
                    {{ $t('google_business_insights.no_daily_data') }}
                </p>
            </section>
        </template>

        <section
            class="rounded-lg border border-border p-4"
            data-testid="gbp-search-keywords"
        >
            <header class="mb-4 flex flex-wrap items-baseline justify-between gap-2">
                <h3 class="font-medium">
                    {{ $t('google_business_insights.search_keywords') }}
                </h3>
                <span class="text-sm text-muted-foreground">
                    {{ keywordPeriod }}
                </span>
            </header>

            <p v-if="insights.keywords === null" class="text-sm text-muted-foreground">
                {{ $t('google_business_insights.keywords_unavailable') }}
            </p>

            <p v-else-if="!insights.keywords.length" class="text-sm text-muted-foreground">
                {{ $t('google_business_insights.no_keywords') }}
            </p>

            <ul v-else class="max-h-96 divide-y divide-border overflow-y-auto">
                <li
                    v-for="keyword in insights.keywords"
                    :key="keyword.keyword"
                    class="flex items-center justify-between gap-4 py-2.5 text-sm"
                >
                    <span class="break-words">{{ keyword.keyword }}</span>
                    <span
                        class="shrink-0 font-medium tabular-nums"
                        :title="keywordTooltip(keyword)"
                    >
                        {{ keywordValue(keyword) }}
                    </span>
                </li>
            </ul>
        </section>
    </div>
</template>
