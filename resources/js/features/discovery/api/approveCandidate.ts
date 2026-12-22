import { useMutation, useQueryClient } from '@tanstack/react-query';
import { apiClient } from '../../../lib/apiClient';
import type { Device, SubnetFill, SubnetPlacement } from '../../../types';
import { deviceKeys } from '../../devices/api/getDevices';
import { candidateKeys } from './getCandidates';

/** Where to put the new device; anything left out comes from the candidate's scan range. */
export interface ApprovePlacement {
    map_id?: number;
    placement?: SubnetPlacement;
    placement_fill?: SubnetFill;
    /** A site picked in the dialog (null = no site); left out = the scan range's site. */
    site_id?: number | null;
}

/** Approve a candidate -> the API creates the device and starts polling it. */
export function useApproveCandidate() {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: async ({ id, ...placement }: { id: number } & ApprovePlacement): Promise<Device> => {
            const { data } = await apiClient.post<{ data: Device }>(`/discovery-candidates/${id}/approve`, placement);
            return data.data;
        },
        onSuccess: () => {
            qc.invalidateQueries({ queryKey: candidateKeys.all });
            qc.invalidateQueries({ queryKey: deviceKeys.all }); // the new device appears on the map
        },
    });
}
