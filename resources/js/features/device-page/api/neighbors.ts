import { keepPreviousData, useQuery } from '@tanstack/react-query';
import { apiClient } from '../../../lib/apiClient';

// One device's neighbour data for the device page's Neighbors tab: its LLDP / CDP / MNDP
// neighbours (`current` = reported by the latest read; the rest is history), the MACs its ports
// have learned and its ARP cache (both as of the latest read).

export interface NeighborInterface {
    id: number;
    name: string;
    description: string | null;
}

export interface NeighborDeviceRef {
    id: number;
    name: string;
}

export type NeighborLink = 'linked' | 'suggested' | 'ignored';

export interface NeighborRow {
    protocol: 'lldp' | 'cdp' | 'mndp';
    interface: NeighborInterface | null;
    local_port: string | null;
    remote_name: string | null;
    remote_chassis_id: string | null;
    remote_ports: string[];
    remote_ip: string | null;
    device: NeighborDeviceRef | null;
    link: NeighborLink | null;
    first_seen_at: string;
    last_seen_at: string;
    current: boolean;
}

export interface NeighborMac {
    mac: string;
    vlan: number | null;
    ip: string | null;
    device: NeighborDeviceRef | null;
}

export interface NeighborPort {
    interface: NeighborInterface | null;
    macs: NeighborMac[];
}

export interface NeighborArp {
    ip: string;
    mac: string;
    device: NeighborDeviceRef | null;
}

export interface DeviceNeighbors {
    device_id: number;
    supported: boolean;
    read_at: string | null;
    error: string | null;
    history: boolean;
    history_days: number;
    neighbors: NeighborRow[];
    mac_read_at: string | null;
    truncated: boolean;
    ports: NeighborPort[];
    arp: NeighborArp[];
}

export function useDeviceNeighbors(id: number, history: boolean) {
    return useQuery({
        queryKey: ['device-page', id, 'neighbors', history] as const,
        queryFn: async (): Promise<DeviceNeighbors> => {
            const { data } = await apiClient.get<{ data: DeviceNeighbors }>(`/devices/${id}/neighbors`, {
                params: history ? { history: 1 } : undefined,
            });
            return data.data;
        },
        placeholderData: keepPreviousData,
        // Discovery reads the tables about every 10 minutes; a couple of minutes keeps it fresh.
        refetchInterval: 120_000,
    });
}
