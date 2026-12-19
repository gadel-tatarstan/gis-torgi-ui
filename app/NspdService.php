<?php

namespace App;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class NspdService
{
    private const SEARCH_URL = 'https://nspd.gov.ru/api/geoportal/v2/search/cadastralPrice';

    private const WMS_URL = 'https://nspd.gov.ru/api/aeggis/v3/%d/wms';

    private const CADASTRAL_PARCELS_LAYER = 36048;

    private const WMS_REFERER = 'https://nspd.gov.ru/map?theme_id=1&is_copy_url=true&active_layers=36048&baseLayerId=36344';

    /**
     * Available NSPD base map layers.
     *
     * @var array<string, array{name: string, url: string, base_layer_id: int, maxzoom: int}>
     */
    public const BASE_LAYERS = [
        'ortho2000' => [
            'name' => 'Ортофотопланы 2000',
            'url' => 'https://nspd.gov.ru/api/aeggis/v4/36344/wmts/{z}/{x}/{y}.png',
            'base_layer_id' => 36344,
            'maxzoom' => 18,
        ],
        'ortho10000' => [
            'name' => 'Ортофотопланы 10000',
            'url' => 'https://nspd.gov.ru/api/aeggis/v4/36345/wmts/{z}/{x}/{y}.png',
            'base_layer_id' => 36345,
            'maxzoom' => 18,
        ],
        'eeko-ortho' => [
            'name' => 'ЕЭКО (ортофото)',
            'url' => 'https://nspd.gov.ru/cgk/map/39/tms/{z}/{x}/{y}.png',
            'base_layer_id' => 36346,
            'maxzoom' => 17,
        ],
        'eeko' => [
            'name' => 'ЕЭКО (основной слой)',
            'url' => 'https://nspd.gov.ru/cgk/map/38/tms/{z}/{x}/{y}.png',
            'base_layer_id' => 36347,
            'maxzoom' => 15,
        ],
        'dzz' => [
            'name' => 'ДЗЗ. Российская Федерация',
            'url' => 'https://nspd.gov.ru/ntsomz/RUS_GPMSS_012020050120221031_12700/PDN/mcr/RGB/{z}/{x}/{y}',
            'base_layer_id' => 36067,
            'maxzoom' => 18,
        ],
        'cos' => [
            'name' => 'Цифровая объектовая схема',
            'url' => 'https://nspd.gov.ru/api/aeggis/v4/235/wmts/{z}/{x}/{y}.png',
            'base_layer_id' => 235,
            'maxzoom' => 18,
        ],
    ];

    private const TRANSPARENT_TILE = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=';

    public function getPolygonByCadastralNumber(string $cadastralNumber): ?array
    {
        try {
            $response = Http::timeout(30)->withOptions(['verify' => false])->get(self::SEARCH_URL, [
                'query' => $cadastralNumber,
            ]);

            if ($response->failed()) {
                Log::warning('NSPD API request failed', [
                    'cadastral_number' => $cadastralNumber,
                    'status' => $response->status(),
                ]);

                return null;
            }

            $data = $response->json();

            $features = $data['data']['features'] ?? [];
            if (empty($features)) {
                return null;
            }

            $feature = $features[0];
            $rawCoordinates = $feature['geometry']['coordinates'][0] ?? [];
            $properties = $feature['properties'] ?? [];
            $options = $properties['options'] ?? [];

            if (empty($rawCoordinates)) {
                return null;
            }

            // Handle both simple polygon [[x,y],...] and multi-polygon [[[x,y],...],...]
            $flatCoordinates = $this->flattenCoordinates($rawCoordinates);

            if (empty($flatCoordinates)) {
                return null;
            }

            try {
                $mercatorCenter = $this->calculatePolygonCenter($flatCoordinates);
                $coordinates = $this->convertFromEpsg3857ToWgs84($flatCoordinates);
                $center = $this->calculatePolygonCenter($coordinates);
                $mercatorX = $mercatorCenter['lon'];
                $mercatorY = $mercatorCenter['lat'];
                $centerLat = $center['lat'];
                $centerLon = $center['lon'];
            } catch (\Throwable $e) {
                Log::warning('Failed to calculate polygon center, using first vertex', [
                    'cadastral_number' => $cadastralNumber,
                    'message' => $e->getMessage(),
                ]);
                $first = $flatCoordinates[0];
                $convertedFirst = $this->convertFromEpsg3857ToWgs84([$first])[0];
                $coordinates = [];
                $centerLat = $convertedFirst[1];
                $centerLon = $convertedFirst[0];
                $mercatorX = $first[0];
                $mercatorY = $first[1];
            }

            return [
                'coordinates' => $coordinates,
                'center_lat' => $centerLat,
                'center_lon' => $centerLon,
                'mercator_x' => $mercatorX,
                'mercator_y' => $mercatorY,
                'address' => $options['readable_address'] ?? null,
                'area' => $options['specified_area'] ?? null,
                'cad_cost' => $options['cost_value'] ?? null,
                'land_category' => $options['land_record_category_type'] ?? null,
                'permitted_use' => $options['permitted_use_established_by_document'] ?? null,
            ];
        } catch (\Exception $e) {
            Log::error('NSPD polygon fetch failed', [
                'cadastral_number' => $cadastralNumber,
                'message' => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * Convert array of EPSG:3857 coordinates to WGS84 (lat/lng).
     * Input:  [[easting, northing], ...]
     * Output: [[lng, lat], ...]
     */
    /**
     * Convert EPSG:3857 (Web Mercator) → WGS84 (lat/lng).
     * Uses WGS84 ellipsoid semi-major axis for precise conversion.
     *
     * @param  array  $coordinates  [[easting, northing], ...]
     * @return array [[lng, lat], ...]
     */
    /**
     * Fetch a base map tile from the NSPD tile service.
     *
     * @return array{body: string, content_type: string}|null
     */
    public function getBaseTile(string $layer, int $zoom, int $x, int $y): ?array
    {
        $config = self::BASE_LAYERS[$layer] ?? null;
        if (! $config) {
            return null;
        }

        $url = str_replace(['{z}', '{x}', '{y}'], [$zoom, $x, $y], $config['url']);

        try {
            $response = Http::timeout(20)
                ->withOptions(['verify' => false])
                ->withHeaders(['Referer' => 'https://nspd.gov.ru/map?baseLayerId='.$config['base_layer_id']])
                ->get($url);

            if ($response->failed()) {
                Log::warning('NSPD base tile request failed', [
                    'layer' => $layer,
                    'status' => $response->status(),
                    'z' => $zoom,
                    'x' => $x,
                    'y' => $y,
                ]);

                return null;
            }

            $contentType = (string) $response->header('Content-Type');
            if (! str_starts_with($contentType, 'image/')) {
                return null;
            }

            $body = $response->body();
            if ($body === '') {
                $body = base64_decode(self::TRANSPARENT_TILE);
                $contentType = 'image/png';
            }

            return [
                'body' => $body,
                'content_type' => $contentType,
            ];
        } catch (\Exception $e) {
            Log::error('NSPD base tile fetch failed', [
                'layer' => $layer,
                'z' => $zoom,
                'x' => $x,
                'y' => $y,
                'message' => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * Fetch a cadastral map image tile from the NSPD WMS service.
     * Done on the server to avoid browser certificate errors on nspd.gov.ru.
     *
     * @return array{body: string, content_type: string}|null
     */
    public function getWmsTile(string $bbox, int $width, int $height): ?array
    {
        try {
            $response = Http::timeout(20)
                ->withOptions(['verify' => false])
                ->withHeaders(['Referer' => self::WMS_REFERER])
                ->get(sprintf(self::WMS_URL, self::CADASTRAL_PARCELS_LAYER), [
                    'SERVICE' => 'WMS',
                    'VERSION' => '1.3.0',
                    'REQUEST' => 'GetMap',
                    'FORMAT' => 'image/png',
                    'TRANSPARENT' => 'true',
                    'LAYERS' => self::CADASTRAL_PARCELS_LAYER,
                    'STYLES' => '',
                    'CRS' => 'EPSG:3857',
                    'BBOX' => $bbox,
                    'WIDTH' => $width,
                    'HEIGHT' => $height,
                ]);

            if ($response->failed()) {
                Log::warning('NSPD WMS request failed', [
                    'status' => $response->status(),
                    'bbox' => $bbox,
                ]);

                return null;
            }

            $contentType = (string) $response->header('Content-Type');
            if (! str_starts_with($contentType, 'image/')) {
                Log::warning('NSPD WMS returned non-image response', [
                    'content_type' => $contentType,
                    'bbox' => $bbox,
                ]);

                return null;
            }

            return [
                'body' => $response->body(),
                'content_type' => $contentType,
            ];
        } catch (\Exception $e) {
            Log::error('NSPD WMS fetch failed', [
                'bbox' => $bbox,
                'message' => $e->getMessage(),
            ]);

            return null;
        }
    }

    private function convertFromEpsg3857ToWgs84(array $coordinates): array
    {
        $a = 6378137.0; // WGS84 semi-major axis in meters

        $result = [];
        foreach ($coordinates as $coord) {
            $lng = ($coord[0] / $a) * 180 / M_PI;
            $t = exp(-$coord[1] / $a);
            $lat = (M_PI / 2 - 2 * atan($t)) * 180 / M_PI;
            $result[] = [$lng, $lat];
        }

        return $result;
    }

    /**
     * Flatten coordinate arrays. Handles:
     * - Simple polygon: [[x,y], [x,y], ...]
     * - Multi-polygon: [[[x,y],...], [[x,y],...]]
     */
    private function flattenCoordinates(array $coordinates): array
    {
        if (empty($coordinates)) {
            return [];
        }

        // Check if first element is an array of arrays (multi-polygon)
        if (is_array($coordinates[0]) && isset($coordinates[0][0]) && is_array($coordinates[0][0])) {
            $flat = [];
            foreach ($coordinates as $part) {
                foreach ($part as $coord) {
                    $flat[] = $coord;
                }
            }

            return $flat;
        }

        return $coordinates;
    }

    private function calculatePolygonCenter(array $coordinates): array
    {
        if (empty($coordinates)) {
            return ['lat' => 0, 'lon' => 0];
        }

        $sumLat = 0;
        $sumLon = 0;
        $count = count($coordinates);

        foreach ($coordinates as $coord) {
            $sumLon += $coord[0];
            $sumLat += $coord[1];
        }

        return [
            'lat' => $sumLat / $count,
            'lon' => $sumLon / $count,
        ];
    }
}
