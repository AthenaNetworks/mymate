import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { apiClient } from '../../../lib/apiClient';
import type { AlertEvent } from '../../../types';

/**
 * What the policies on trial would have sent (shadow events). Only fetched while a policy is on
 * trial; they never show in the ordinary list or the nav badge.
 */
export function useTrialAlertEvents(enabled: boolean) {
    return useQuery({
        queryKey: ['alert-events', 'trial'],
        queryFn: async (): Promise<AlertEvent[]> => {
            const { data } = await apiClient.get<{ data: AlertEvent[] }>('/alert-events', { params: { shadow: 'only' } });
            return data.data;
        },
        enabled,
        refetchInterval: 60000,
    });
}

export function useAlertEvents() {
    return useQuery({
        queryKey: ['alert-events'],
        queryFn: async (): Promise<AlertEvent[]> => {
            const { data } = await apiClient.get<{ data: AlertEvent[] }>('/alert-events');
            return data.data;
        },
        refetchInterval: 15000,
    });
}

/**
 * Alerts firing right now, for the live count on the Alerts nav item (GitHub #22). Keyed under
 * 'alert-events' so a pushed AlertStateChanged refreshes it at once; the interval covers views
 * without the live channel. Off for restricted operators - alert history isn't theirs to read.
 */
export function useFiringAlerts(enabled: boolean) {
    return useQuery({
        queryKey: ['alert-events', 'firing'],
        queryFn: async (): Promise<AlertEvent[]> => {
            const { data } = await apiClient.get<{ data: AlertEvent[] }>('/alert-events', { params: { status: 'firing' } });
            return data.data;
        },
        enabled,
        refetchInterval: 30000,
    });
}

/** Toggle acknowledgement on a fired alert. */
export function useAckAlertEvent() {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: async (id: number): Promise<AlertEvent> => {
            const { data } = await apiClient.post<{ data: AlertEvent }>(`/alert-events/${id}/ack`);
            return data.data;
        },
        onSuccess: () => qc.invalidateQueries({ queryKey: ['alert-events'] }),
    });
}

/** A device site health found slower than the rest of its site but didn't alert on. */
export interface SlowDevice {
    device_id: number;
    name: string | null;
    mgmt_ip: string | null;
    site: string;
    excess_ms: number; // how much more it has slowed than the rest of the site
    p10_ms: number;
    usual_p10_ms: number;
    reason: 'alone' | 'wan_busy'; // nothing around it slow too, or the site's WAN was full
}

/** Site health's "slow to answer" list, from the condition's last run. */
export function useSlowDevices(enabled: boolean) {
    return useQuery({
        queryKey: ['site-health', 'slow'],
        queryFn: async (): Promise<{ at: string | null; devices: SlowDevice[] }> => {
            const { data } = await apiClient.get<{ data: { at: string | null; devices: SlowDevice[] } }>('/site-health/slow');
            return data.data;
        },
        enabled,
        refetchInterval: 60000,
    });
}
