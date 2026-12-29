import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { apiClient } from '../../../lib/apiClient';

export interface UnitTrunk {
    id: number;
    name: string;
    device_id: number;
    device_name: string | null;
    up: number;
    total: number;
}

export interface DeviceUnit {
    id: number;
    name: string;
    serial: string | null;
    model: string | null;
    role: 'active' | 'standby' | 'member' | null;
    state: 'up' | 'starting' | 'down' | 'missing' | 'unknown';
    ready: boolean;
    text: string; // "Up", "Not answering", "Lost port15 (WAN2)"
    synced: boolean | null;
    uptime_seconds: number | null;
    seen_at: string | null;
    down_since: string | null;
    trunks: UnitTrunk[]; // at the far end of its cables
}

export interface UnitCable {
    port: string;
    label: string | null;
    to: string | null; // the device a map link takes it to
    units: { unit_id: number; state: 'up' | 'down' | 'unused' | 'unknown'; far: { port: string; port_id: number; device_id: number; device_name: string | null } | null }[];
}

export interface DeviceUnits {
    kind: 'ha' | 'chassis';
    mode: string | null;
    read_at: string | null;
    status: { level: 'ok' | 'warning' | 'critical'; title: string; text: string };
    units: DeviceUnit[];
    cables: UnitCable[];
    chassis: {
        trunks: number;
        units: { unit_id: number; here: number; keep: number; lost: { id: number; name: string; description: string | null; ports: string[] }[]; link_ports: { name: string; up: boolean }[] }[];
    } | null;
    failover: { from: string; to: string; at: string } | null;
}

const key = (deviceId: number) => ['device-page', deviceId, 'units'] as const;

export function useDeviceUnits(deviceId: number) {
    return useQuery({
        queryKey: key(deviceId),
        queryFn: async (): Promise<DeviceUnits | null> => {
            const { data } = await apiClient.get<{ data: DeviceUnits | null }>(`/devices/${deviceId}/units`);
            return data.data;
        },
        refetchInterval: 30_000,
    });
}

/** Forget a unit that was taken out or replaced. */
export function useForgetUnit(deviceId: number) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: async (unitId: number) => apiClient.delete(`/devices/${deviceId}/units/${unitId}`),
        onSuccess: () => qc.invalidateQueries({ queryKey: key(deviceId) }),
    });
}
