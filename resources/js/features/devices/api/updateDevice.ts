import { useMutation, useQueryClient } from '@tanstack/react-query';
import { apiClient } from '../../../lib/apiClient';
import { deviceKeys } from './getDevices';
import type { Device, DeviceType, PollMethod } from '../../../types';

type UpdateDeviceInput = {
    id: number;
    device_type?: DeviceType;
    icon?: string | null;
    icon_color?: string | null;
    name?: string;
    alias?: string | null;
    mgmt_ip?: string | null; // null = static object (ping-only devices only)
    ping_source?: string | null; // local address to ping FROM; null = the global default
    monitored?: boolean;
    parent_device_id?: number | null;
    poll_method?: PollMethod;
    credential_id?: number | null;
    ssh_credential_id?: number | null;
    routeros_credential_id?: number | null;
    agent_id?: number | null;
    latency_good_ms?: number | null;
    latency_bad_ms?: number | null;
    latitude?: number | null;
    longitude?: number | null;
};

/** Patch a device (e.g. reclassify its type). Invalidates the device list so the map
 *  node badge + sidebar update. */
export function useUpdateDevice() {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: async ({ id, ...body }: UpdateDeviceInput): Promise<Device> => {
            const { data } = await apiClient.patch<{ data: Device }>(`/devices/${id}`, body);
            return data.data;
        },
        onSuccess: (_device, input) => {
            qc.invalidateQueries({ queryKey: deviceKeys.all });
            qc.invalidateQueries({ queryKey: ['geo', 'devices'] }); // a moved pin / new site
            if (input.parent_device_id !== undefined) qc.invalidateQueries({ queryKey: ['maps'] }); // a map names the parents that aren't on it
        },
    });
}
