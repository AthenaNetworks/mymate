import { useQuery } from '@tanstack/react-query';
import { apiClient } from '../../../lib/apiClient';

/** A retention setting that's set by environment variable only, shown read-only. */
export interface RetentionSetting {
    key: string;
    env: string;
    label: string;
    value: number; // days; 0 = keep forever
    note: string;
    warning: string | null;
}

export function useRetentionSettings() {
    return useQuery({
        queryKey: ['settings', 'retention'],
        queryFn: async (): Promise<RetentionSetting[]> => {
            const { data } = await apiClient.get<{ data: RetentionSetting[] }>('/settings/retention');
            return data.data;
        },
    });
}
