import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { apiClient, authUserKey, fetchCsrfCookie } from '../../../lib/apiClient';
import { clearClipboards } from '../../../lib/clipboardOwner';
import { echo } from '../../../lib/echo';
import { releaseAlertSounds } from '../../../lib/alertSound';
import type { AuthUser, Permission } from '../../../types';

export interface Credentials {
    email: string;
    password: string;
    remember?: boolean;
}

/**
 * The current operator, or null when signed out. A 401 (handled by the apiClient
 * interceptor) resolves to null rather than an error, so the app shows the login
 * screen instead of an error state.
 */
export function useCurrentUser() {
    return useQuery({
        queryKey: authUserKey,
        queryFn: async (): Promise<AuthUser | null> => {
            try {
                const { data } = await apiClient.get<AuthUser>('/user');
                return data;
            } catch (e) {
                if ((e as { response?: { status?: number } })?.response?.status === 401) return null;
                throw e;
            }
        },
        retry: false,
        staleTime: Infinity,
    });
}

/**
 * Whether the current operator may change things. Non-admins are read-only -
 * the backend enforces this on every write endpoint (`RestrictWritesToAdmins`); this hook
 * lets the UI hide the write controls so a viewer never sees a button that would 403.
 */
export function useIsAdmin(): boolean {
    const { data: user } = useCurrentUser();
    return user?.is_admin ?? false;
}

/**
 * Whether the current operator holds a permission anywhere (GitHub #122): admins hold every one,
 * operators every read, and roles add the rest. For a write, check the device's own `can` or
 * useCanOnMap too - a role can be limited to some maps.
 */
export function useHasPermission(key: Permission): boolean {
    const { data: user } = useCurrentUser();
    return user?.is_admin === true || (user?.permissions ?? []).includes(key);
}

/** Whether a write the operator holds applies on this map. With no map, only a grant without a map limit counts. */
export function useCanOnMap(key: Permission, mapId: number | null): boolean {
    const { data: user } = useCurrentUser();
    if (!user) return false;
    if (user.is_admin) return true;
    const maps = user.permission_maps?.[key];
    if (maps === undefined) return false;
    if (maps === null) return true;
    return mapId !== null && maps.includes(mapId);
}

export function useLogin() {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: async (credentials: Credentials): Promise<AuthUser> => {
            await fetchCsrfCookie(); // prime the XSRF-TOKEN cookie
            const { data } = await apiClient.post<AuthUser>('/login', credentials, { baseURL: '/' });
            return data;
        },
        onSuccess: (user) => qc.setQueryData(authUserKey, user),
    });
}

export interface UpdatePasswordInput {
    current_password: string;
    password: string;
    password_confirmation: string;
}

export function useUpdatePassword() {
    return useMutation({
        mutationFn: async (input: UpdatePasswordInput): Promise<void> => {
            await apiClient.put('/account/password', input);
        },
    });
}

export function useLogout() {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: async (): Promise<void> => {
            await apiClient.post('/logout', {}, { baseURL: '/' });
        },
        // Clear the user + all cached data so nothing leaks across a sign-out (the map's
        // clipboards included), and leave the live channels: the map and alert-sound hooks only
        // remove their own listeners (they share the subscription), so nothing else would
        // unsubscribe from the fleet-wide feed. This tab also stops being the one that plays alert
        // sounds, so another signed-in tab takes over.
        onSettled: () => {
            const me = qc.getQueryData<AuthUser | null>(authUserKey);
            echo.leave('map');
            if (me) echo.leave(`map.user.${me.id}`);
            releaseAlertSounds();
            qc.setQueryData(authUserKey, null);
            qc.clear();
            clearClipboards();
        },
    });
}
