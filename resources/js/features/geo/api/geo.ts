import { useQuery, useMutation } from '@tanstack/react-query';
import { apiClient } from '../../../lib/apiClient';

export interface MapConfig {
    enabled: boolean;
    tile_url: string;
    attribution: string;
    geocoder_enabled: boolean;
    /** The default look of the tiles for everyone (MYMATE_MAP_TILES / Settings > Geo map). Older
     *  servers don't send it; lib/mapTiles treats that as `auto`. */
    tiles?: 'auto' | 'light' | 'dark';
    /** The Geo page's backup refresh of its device feed (seconds); 0 = off. Not sent to shared wallboards. */
    geo_refresh_seconds?: number;
    /** How long a status pulse lasts on the Geo page (ms, 300-6000); 0 = pulses off for everyone. */
    geo_pulse_ms?: number;
    /** The closest the Geo page zooms by itself (search, cluster clicks, coordinates), 10-19. */
    geo_auto_zoom_max?: number;
}

/** Tile URL + attribution for the geo overlay (from server config). */
export function useMapConfig() {
    return useQuery({
        queryKey: ['map-config'],
        queryFn: async (): Promise<MapConfig> => {
            const { data } = await apiClient.get<{ data: MapConfig }>('/map-config');
            return data.data;
        },
        staleTime: Infinity,
        // Re-read now and then, so a page left open (a wallboard-mode screen) picks up an admin's
        // change to the Geo backup refresh without a reload.
        refetchInterval: 10 * 60_000,
    });
}

export interface GeocodeResult {
    lat: number;
    lng: number;
    label: string;
}

/** Geocode an address to coordinates (server-side proxy); null when nothing matched. */
export function useGeocode() {
    return useMutation({
        mutationFn: async (q: string): Promise<GeocodeResult | null> => {
            const { data } = await apiClient.get<{ data: GeocodeResult | null }>('/geocode', { params: { q } });
            return data.data;
        },
    });
}
