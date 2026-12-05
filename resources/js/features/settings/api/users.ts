import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { apiClient } from '../../../lib/apiClient';
import type { Operator } from '../../../types';
import { rolesKey } from './roles';

const usersKey = ['users'] as const;

/** The operator roster. The server shapes each row by the viewer's tier. */
export function useUsers() {
    return useQuery({
        queryKey: usersKey,
        queryFn: async (): Promise<Operator[]> => {
            const { data } = await apiClient.get<Operator[]>('/users');
            return data;
        },
    });
}

export interface UserInput {
    id?: number;
    name: string;
    email?: string;
    password?: string;
    sso_only?: boolean; // create only: no password, set up ahead of their first SSO sign-in
    is_admin: boolean;
    restricted?: boolean;
    map_ids?: number[];
    group_ids?: number[];
    role_ids?: number[]; // custom roles (GitHub #122)
    passkey_exempt?: boolean;
    disabled?: boolean; // switched off: can't sign in, sessions end, API keys refused
}

// An operator's roles show on the role rows too (and their level decides whether they may hold any).
function useInvalidate() {
    const qc = useQueryClient();
    return () => {
        qc.invalidateQueries({ queryKey: usersKey });
        qc.invalidateQueries({ queryKey: rolesKey });
    };
}

export function useSaveUser() {
    const invalidate = useInvalidate();
    return useMutation({
        mutationFn: async ({ id, ...input }: UserInput): Promise<Operator> => {
            const { data } = id
                ? await apiClient.put<Operator>(`/users/${id}`, input)
                : await apiClient.post<Operator>('/users', input);
            return data;
        },
        onSuccess: invalidate,
    });
}

export function useDeleteUser() {
    const invalidate = useInvalidate();
    return useMutation({
        mutationFn: async (id: number): Promise<void> => {
            await apiClient.delete(`/users/${id}`);
        },
        onSuccess: invalidate,
    });
}

/** Remove an operator's passkeys (and recovery codes) when they've lost them. Admin only. */
export function useResetPasskeys() {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: async (id: number): Promise<number> => (await apiClient.post<{ removed: number }>(`/users/${id}/passkeys/reset`)).data.removed,
        onSuccess: () => qc.invalidateQueries({ queryKey: usersKey }),
    });
}
