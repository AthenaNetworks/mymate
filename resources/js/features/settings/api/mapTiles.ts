import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { apiClient } from '../../../lib/apiClient';
import type { MapTilesMode } from '../../../lib/mapTiles';

// The default look of the map tiles for everyone (Settings > Geo map). Admin-only both ways.
export interface MapTilesSetting {
    tiles: MapTilesMode;
    /** MYMATE_MAP_TILES. */
    environment_default: MapTilesMode;
    /** True when an admin's choice replaces the environment default. */
    overridden: boolean;
}

const mapTilesKey = ['map-tiles-setting'] as const;

export function useMapTilesSetting() {
    return useQuery({
        queryKey: mapTilesKey,
        queryFn: async (): Promise<MapTilesSetting> => (await apiClient.get<{ data: MapTilesSetting }>('/settings/map-tiles')).data.data,
    });
}

export function useUpdateMapTilesSetting() {
    const qc = useQueryClient();
    return useMutation({
        /** null goes back to the environment default. */
        mutationFn: async (tiles: MapTilesMode | null): Promise<MapTilesSetting> =>
            (await apiClient.put<{ data: MapTilesSetting }>('/settings/map-tiles', { tiles })).data.data,
        onSuccess: (data) => {
            qc.setQueryData(mapTilesKey, data);
            // The map config carries the default to every map in this browser.
            void qc.invalidateQueries({ queryKey: ['map-config'] });
        },
    });
}
