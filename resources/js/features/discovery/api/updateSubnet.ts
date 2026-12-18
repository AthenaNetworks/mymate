import { useMutation, useQueryClient } from '@tanstack/react-query';
import { apiClient } from '../../../lib/apiClient';
import type { Subnet, SubnetFill, SubnetPlacement } from '../../../types';
import { subnetKeys } from './getSubnets';
import { candidateKeys } from './getCandidates';
import { sitesKeys } from '../../sites/api/sites';

export interface UpdateSubnetInput {
    id: number;
    enabled?: boolean;
    label?: string | null;
    scan_interval_s?: number;
    cidr?: string;
    map_id?: number | null;
    site_id?: number | null;
    placement?: SubnetPlacement;
    placement_fill?: SubnetFill;
}

export function useUpdateSubnet() {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: async ({ id, ...patch }: UpdateSubnetInput): Promise<Subnet> => {
            const { data } = await apiClient.patch<{ data: Subnet }>(`/subnets/${id}`, patch);
            return data.data;
        },
        onSuccess: () => {
            qc.invalidateQueries({ queryKey: subnetKeys.all });
            qc.invalidateQueries({ queryKey: candidateKeys.all }); // a range's map and site decide where its hosts get added
            qc.invalidateQueries({ queryKey: sitesKeys.all }); // the Sites page lists each site's ranges
        },
    });
}
