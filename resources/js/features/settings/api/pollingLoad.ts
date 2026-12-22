import { useQuery } from '@tanstack/react-query';
import { apiClient } from '../../../lib/apiClient';

export interface PollingPool {
    queue: 'poll' | 'discover';
    env: string;
    configured: number | null;
    running: number | null; // live figures are null when Horizon can't be reached
    waiting: number | null;
    wait_seconds: number | null;
}

export interface PollingBatches {
    kind: 'interfaces' | 'metrics';
    interval_seconds: number;
    runs: number;
    typical_ms: number | null;
    worst_ms: number | null;
    skipped_last_hour: number;
}

export interface PollingLoad {
    pools: PollingPool[];
    shards: { count: number; env: string; devices: number; per_shard_avg: number; per_shard_max: number };
    batches: PollingBatches[];
    window_seconds: number;
}

/** How busy the poll workers and shards are (admin, read-only), for Settings > Engine. */
export function usePollingLoad() {
    return useQuery({
        queryKey: ['polling-load'],
        queryFn: async (): Promise<PollingLoad> => {
            const { data } = await apiClient.get<{ data: PollingLoad }>('/settings/polling-load');
            return data.data;
        },
        refetchInterval: 30_000,
    });
}
