import type { AnalyticsRangePreset } from '@/types/analytics';

export interface GoogleBusinessMetric {
    key: string;
    value: number | null;
    series: {
        date: string;
        value: number;
    }[];
}

export interface GoogleBusinessKeyword {
    keyword: string;
    value: number;
    estimated: boolean;
}

export interface GoogleBusinessInsightsData {
    range: AnalyticsRangePreset;
    start: string;
    end: string;
    today: string;
    metrics: GoogleBusinessMetric[] | null;
    keywords: GoogleBusinessKeyword[] | null;
}
