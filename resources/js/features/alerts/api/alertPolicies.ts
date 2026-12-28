import { useMutation, useQuery, useQueryClient, type QueryClient } from '@tanstack/react-query';
import { apiClient } from '../../../lib/apiClient';
import type { AlertConditionType, AlertPolicy, AlertPolicyParams, AlertScope } from '../../../types';

const policiesKey = ['alert-policies'] as const;

/** Automatic alert suppression depends on the policies too. */
function refresh(qc: QueryClient) {
    void qc.invalidateQueries({ queryKey: ['alert-suppressions'] });
    return qc.invalidateQueries({ queryKey: policiesKey });
}

export function useAlertPolicies() {
    return useQuery({
        queryKey: policiesKey,
        queryFn: async (): Promise<AlertPolicy[]> => {
            const { data } = await apiClient.get<{ data: AlertPolicy[] }>('/alert-policies');
            return data.data;
        },
    });
}

export interface AlertPolicyInput {
    id?: number;
    name: string;
    condition: AlertConditionType;
    params?: AlertPolicyParams;
    scope?: AlertScope;
    overrides_fleet_wide?: boolean | null;
    enabled?: boolean;
    transport_ids?: number[];
}

export function useSaveAlertPolicy() {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: async ({ id, ...input }: AlertPolicyInput): Promise<AlertPolicy> => {
            const { data } = id
                ? await apiClient.put<{ data: AlertPolicy }>(`/alert-policies/${id}`, input)
                : await apiClient.post<{ data: AlertPolicy }>('/alert-policies', input);
            return data.data;
        },
        onSuccess: () => refresh(qc),
    });
}

export function useDeleteAlertPolicy() {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: async (id: number): Promise<void> => {
            await apiClient.delete(`/alert-policies/${id}`);
        },
        onSuccess: () => refresh(qc),
    });
}
