import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { apiClient } from '../../../lib/apiClient';

// Where paused devices show: on the Geo page, and on shared wallboards. App-wide, admin-only.
export interface PausedDeviceSettings {
    geo_map: boolean;
    wallboards: boolean;
}

const key = ['paused-device-settings'] as const;

export function usePausedDeviceSettings() {
    return useQuery({
        queryKey: key,
        queryFn: async (): Promise<PausedDeviceSettings> => (await apiClient.get<{ data: PausedDeviceSettings }>('/settings/paused-devices')).data.data,
    });
}

export function useUpdatePausedDeviceSettings() {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: async (changes: Partial<PausedDeviceSettings>): Promise<PausedDeviceSettings> =>
            (await apiClient.put<{ data: PausedDeviceSettings }>('/settings/paused-devices', changes)).data.data,
        onSuccess: (data) => {
            qc.setQueryData(key, data);
            // The Geo page's feed is filtered on the server, so re-read it.
            void qc.invalidateQueries({ queryKey: ['geo', 'devices'] });
        },
    });
}
