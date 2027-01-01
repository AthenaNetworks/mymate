import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { apiClient } from '../../../lib/apiClient';
import { deviceKeys } from '../../devices/api/getDevices';
import { sitesKeys } from '../../sites/api/sites';
import { subnetKeys } from './getSubnets';

/**
 * The devices already in a scan range that its site would take. would_move: at no site, so they'd
 * go there. elsewhere: at another site; by_hand: taken off a site by hand. Those two stay put.
 */
export interface SubnetSiteDevices {
    site_id: number | null;
    would_move: number;
    moved: number;
    elsewhere: number;
    by_hand: number;
}

const key = (id: number, siteId: number | null) => [...subnetKeys.all, 'site-devices', id, siteId] as const;

/** Count them (admin only). Keyed on the site too, so changing it counts again. */
export function useSubnetSiteDevices(id: number, siteId: number | null, enabled: boolean) {
    return useQuery({
        queryKey: key(id, siteId),
        queryFn: async (): Promise<SubnetSiteDevices> =>
            (await apiClient.get<{ data: SubnetSiteDevices }>(`/subnets/${id}/site-devices`)).data.data,
        enabled: enabled && siteId !== null,
    });
}

/** Put them at the range's site. */
export function useApplySubnetSite() {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: async (id: number): Promise<SubnetSiteDevices> =>
            (await apiClient.post<{ data: SubnetSiteDevices }>(`/subnets/${id}/site-devices`)).data.data,
        onSuccess: () => {
            qc.invalidateQueries({ queryKey: subnetKeys.all });
            qc.invalidateQueries({ queryKey: sitesKeys.all });
            qc.invalidateQueries({ queryKey: deviceKeys.all });
        },
    });
}
