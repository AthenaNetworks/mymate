import { useQuery } from '@tanstack/react-query';
import { apiClient } from '../../../lib/apiClient';

export interface PollingPool {
    queue: 'ping' | 'poll' | 'discover' | 'agent'; // agent: only when there are agents
    env: string | null; // null: fixed, nothing to set
    configured: number | null;
    running: number | null; // live figures are null when Horizon can't be reached
    waiting: number | null;
    wait_seconds: number | null;
    behind: boolean; // more waiting than a normal burst
    memory: { average_bytes: number; total_bytes: number } | null; // the workers' own, without what they share; null: can't be read
}

export interface PollingBatches {
    kind: 'ping' | 'interfaces' | 'metrics';
    shards: number;
    interval_seconds: number;
    runs: number;
    typical_ms: number | null;
    worst_ms: number | null;
    skipped_last_hour: number;
}

/** Whether the env settings need raising and to what, worked out by the server from the measured load. */
export interface PollingRecommendation {
    status: 'ok' | 'change' | 'measuring' | 'no_data';
    ready_in_seconds: number | null; // while measuring
    busy_percent: number | null; // the poll workers' time in use
    slowest_percent: number | null; // the slowest shard's typical batch, as a share of its interval
    changes: { env: string; current: number; suggested: number; reason: string; memory_bytes: number | null }[];
    notes: string[];
}

export interface PollingLoad {
    pools: PollingPool[];
    shards: { count: number; env: string; devices: number; per_shard_avg: number; per_shard_max: number };
    batches: PollingBatches[];
    window_seconds: number;
    memory: { workers: number; total_bytes: number; available_bytes: number | null } | null; // every queue's workers, listed here or not
    recommendation: PollingRecommendation;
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
