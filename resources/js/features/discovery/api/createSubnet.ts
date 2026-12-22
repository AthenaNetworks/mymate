import { useMutation, useQueryClient } from '@tanstack/react-query';
import { apiClient } from '../../../lib/apiClient';
import type { Subnet, SubnetFill, SubnetPlacement } from '../../../types';
import { subnetKeys } from './getSubnets';
import { candidateKeys } from './getCandidates';
import { sitesKeys } from '../../sites/api/sites';

export interface CreateSubnetInput {
    cidr: string;
    label?: string | null;
    scan_interval_s?: number;
    agent_id?: number | null;
    map_id?: number | null;
    site_id?: number | null;
    placement?: SubnetPlacement;
    placement_fill?: SubnetFill;
}

export function useCreateSubnet() {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: async (input: CreateSubnetInput): Promise<Subnet> => {
            const { data } = await apiClient.post<{ data: Subnet }>('/subnets', input);
            return data.data;
        },
        onSuccess: () => {
            qc.invalidateQueries({ queryKey: subnetKeys.all });
            qc.invalidateQueries({ queryKey: candidateKeys.all }); // a range's map and site decide where its hosts get added
            qc.invalidateQueries({ queryKey: sitesKeys.all }); // the Sites page lists each site's ranges
        },
    });
}
