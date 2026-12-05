import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { apiClient } from '../../../lib/apiClient';
import type { AuditEntry, Permission, PermissionInfo, Role } from '../../../types';

// Shared with the operator and group mutations, which change role assignments too.
export const rolesKey = ['roles'] as const;

/** Roles (GitHub #122) plus the permission catalogue. Admin-only on the server, so only fetch when `enabled`. */
export function useRoles(enabled = true) {
    return useQuery({
        queryKey: rolesKey,
        enabled,
        queryFn: async (): Promise<{ roles: Role[]; permissions: PermissionInfo[] }> => {
            const { data } = await apiClient.get<{ data: Role[]; meta: { permissions: PermissionInfo[] } }>('/roles');
            return { roles: data.data, permissions: data.meta.permissions };
        },
    });
}

export interface RoleInput {
    id?: number;
    name: string;
    description?: string | null;
    permissions: Permission[];
    map_scoped: boolean;
    // Left out on an edit when unchanged, so a stale list can't overwrite assignments made elsewhere.
    map_ids?: number[];
    user_ids?: number[];
    group_ids?: number[];
}

// Assignments show on the operator and group rows too, so refresh all three after a change.
function useInvalidate() {
    const qc = useQueryClient();
    return () => {
        qc.invalidateQueries({ queryKey: rolesKey });
        qc.invalidateQueries({ queryKey: ['users'] });
        qc.invalidateQueries({ queryKey: ['user-groups'] });
    };
}

export function useSaveRole() {
    const invalidate = useInvalidate();
    return useMutation({
        mutationFn: async ({ id, ...input }: RoleInput): Promise<Role> => {
            const { data } = id
                ? await apiClient.put<{ data: Role }>(`/roles/${id}`, input)
                : await apiClient.post<{ data: Role }>('/roles', input);
            return data.data;
        },
        onSuccess: invalidate,
    });
}

export function useDeleteRole() {
    const invalidate = useInvalidate();
    return useMutation({
        mutationFn: async (id: number): Promise<void> => {
            await apiClient.delete(`/roles/${id}`);
        },
        onSuccess: invalidate,
    });
}

/** The latest changes made through limited roles. Admin-only. */
export function useAuditLog(perPage = 25) {
    return useQuery({
        queryKey: ['audit-log', perPage],
        queryFn: async (): Promise<{ entries: AuditEntry[]; total: number }> => {
            const { data } = await apiClient.get<{ data: AuditEntry[]; meta: { total: number } }>('/audit-log', { params: { per_page: perPage } });
            return { entries: data.data, total: data.meta.total };
        },
    });
}
