import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { apiClient } from '../../../lib/apiClient';
import { deviceKeys } from '../../devices/api/getDevices';
import type { AlertConditionType, AlertEvent, AlertSuppression, DeviceStatus } from '../../../types';

const all = ['alert-suppressions'] as const;

export interface SuppressionSummary {
    total: number;
    // Suppressing flapping devices by themselves: switched on, and whether a policy can trigger it.
    automatic: { enabled: boolean; working: boolean; quiet_minutes: number };
    devices: {
        id: number;
        device_id: number;
        device_name: string;
        device_ip: string | null;
        device_status: DeviceStatus;
        source: AlertSuppression['source'];
        held_24h: number;
        last_held_at: string | null;
        expires_at: string;
    }[];
}

export interface SuppressionDefaults {
    conditions: AlertConditionType[];
    outage_minutes: number;
    flapping_enabled: boolean; // add flapping devices by themselves
    flapping_quiet_minutes: number;
    flapping_max_hours: number;
    choices: AlertConditionType[]; // every type that can be held
}

export interface SuppressInput {
    device_ids: number[];
    minutes: number;
    reason: string;
    conditions: AlertConditionType[] | null;
    outage_alert: boolean;
}

export function useSuppressions(state: 'active' | 'ended', enabled = true) {
    return useQuery({
        queryKey: [...all, state],
        queryFn: async (): Promise<AlertSuppression[]> => {
            const { data } = await apiClient.get<{ data: AlertSuppression[] }>('/alert-suppressions', { params: { state } });
            return data.data;
        },
        enabled,
        refetchInterval: 30_000,
    });
}

export function useSuppressionSummary() {
    return useQuery({
        queryKey: [...all, 'summary'],
        queryFn: async (): Promise<SuppressionSummary> => {
            const { data } = await apiClient.get<{ data: SuppressionSummary }>('/alert-suppressions/summary');
            return data.data;
        },
        refetchInterval: 30_000,
    });
}

/** The alerts one entry held, newest first (up to 100). */
export function useHeldAlerts(id: number) {
    return useQuery({
        queryKey: [...all, 'events', id],
        queryFn: async (): Promise<AlertEvent[]> => {
            const { data } = await apiClient.get<{ data: AlertEvent[] }>(`/alert-suppressions/${id}/events`);
            return data.data;
        },
        refetchInterval: 30_000,
    });
}

export function useSuppressionDefaults() {
    return useQuery({
        queryKey: [...all, 'settings'],
        queryFn: async (): Promise<SuppressionDefaults> => {
            const { data } = await apiClient.get<{ data: SuppressionDefaults }>('/alert-suppressions/settings');
            return data.data;
        },
    });
}

/** Everything that shows whether a device is alert suppressed: the lists, the maps and its page. */
function useRefresh() {
    const qc = useQueryClient();
    return () => {
        void qc.invalidateQueries({ queryKey: all });
        void qc.invalidateQueries({ queryKey: ['alert-events'] });
        void qc.invalidateQueries({ queryKey: deviceKeys.all });
    };
}

export function useSuppressDevices() {
    const refresh = useRefresh();
    return useMutation({
        mutationFn: async (input: SuppressInput): Promise<{ added: number; skipped: { id: number; name: string }[] }> => {
            const { data } = await apiClient.post<{ data: { added: number; skipped: { id: number; name: string }[] } }>('/alert-suppressions', input);
            return data.data;
        },
        onSuccess: refresh,
    });
}

/** A new duration, counted from now, for one or several entries. */
export function useExtendSuppressions() {
    const refresh = useRefresh();
    return useMutation({
        mutationFn: async (input: { ids: number[]; minutes: number }): Promise<void> => {
            await apiClient.patch('/alert-suppressions', input);
        },
        onSuccess: refresh,
    });
}

export function useStopSuppressions() {
    const refresh = useRefresh();
    return useMutation({
        mutationFn: async (ids: number[]): Promise<void> => {
            await apiClient.post('/alert-suppressions/stop', { ids });
        },
        onSuccess: refresh,
    });
}

export function useSaveSuppressionDefaults() {
    const refresh = useRefresh();
    return useMutation({
        mutationFn: async (input: Omit<SuppressionDefaults, 'choices'>): Promise<void> => {
            await apiClient.put('/alert-suppressions/settings', input);
        },
        onSuccess: refresh,
    });
}
