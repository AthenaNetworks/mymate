import { useMutation, useQueryClient } from '@tanstack/react-query';
import { apiClient } from '../../../lib/apiClient';
import { deviceKeys } from './getDevices';
import { pushToast } from '../../../lib/toast';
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
        onSuccess: () => {
            qc.invalidateQueries({ queryKey: deviceKeys.all });
            qc.invalidateQueries({ queryKey: ['geo', 'devices'] }); // a moved pin / new site
        },
    });
}

/**
 * Pin a device at a point on the geo map (GitHub #122) - the drag. Its own endpoint, so an operator
 * whose role grants `devices.location` can do this and nothing else to the device.
 */
export function useSetDeviceLocation() {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: async ({ id, latitude, longitude }: { id: number; latitude: number; longitude: number }): Promise<Device> => {
            const { data } = await apiClient.patch<{ data: Device }>(`/devices/${id}/location`, { latitude, longitude });
            return data.data;
        },
        onSuccess: () => {
            qc.invalidateQueries({ queryKey: deviceKeys.all });
            qc.invalidateQueries({ queryKey: ['geo', 'devices'] });
        },
        // Put the pin back where the server has it (it stays put on the map until the feed reloads).
        onError: () => {
            qc.invalidateQueries({ queryKey: ['geo', 'devices'] });
            pushToast({ title: 'Couldn\'t move the device', detail: 'You may not have access to move this one.', tone: 'down' });
        },
    });
}

/** Set or clear a device's note (GitHub #122), allowed by the `devices.note` permission. */
export function useSetDeviceNote() {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: async ({ id, note }: { id: number; note: string | null }): Promise<Device> => {
            const { data } = await apiClient.put<{ data: Device }>(`/devices/${id}/note`, { note });
            return data.data;
        },
        onSuccess: (device) => {
            qc.setQueryData(deviceKeys.detail(device.id), device);
            qc.invalidateQueries({ queryKey: deviceKeys.lists() });
        },
    });
}
