<?php

namespace App\Http\Controllers;

use App\DocumentService;
use App\Models\Etp;
use App\Models\Lot;
use App\Models\UserSetting;
use App\NspdService;
use App\TorgiService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class LotController extends Controller
{
    public function __construct(
        private readonly TorgiService $torgiService,
        private readonly NspdService $nspdService,
        private readonly DocumentService $documentService,
    ) {}

    public function index(Request $request): View
    {
        $etps = Etp::orderBy('order')->get();
        $yandexApiKey = config('services.yandex.maps_api_key', '');

        $nspdBaseLayers = [];
        foreach (NspdService::BASE_LAYERS as $key => $layer) {
            $nspdBaseLayers[] = [
                'id' => $key,
                'name' => $layer['name'],
                'maxzoom' => $layer['maxzoom'],
            ];
        }

        $libreOfficeAvailable = $this->documentService->isLibreOfficeAvailable();

        return view('lots.index', compact('etps', 'yandexApiKey', 'nspdBaseLayers', 'libreOfficeAvailable'));
    }

    public function fetchLots(Request $request): JsonResponse
    {
        $page = (int) $request->input('page', 1);

        $filters = [
            'price_min_from' => $request->input('price_min_from', 1),
            'price_min_to' => $request->input('price_min_to', 2300000),
            'pub_from' => $request->input('pub_from', now()->format('Y-m-d')),
            'pub_to' => $request->input('pub_to', now()->format('Y-m-d')),
        ];

        $result = $this->torgiService->fetchLots($filters, $page);

        if (! empty($result['lots'])) {
            $this->torgiService->syncLots($result['lots']);
        }

        foreach ($result['lots'] as &$lot) {
            $existingLot = Lot::find($lot['id']);
            if ($existingLot) {
                $lot['is_viewed'] = $existingLot->is_viewed;
                $lot['is_not_interested'] = $existingLot->is_not_interested;
                $lot['on_board'] = $existingLot->on_board;
                $lot['comment'] = $existingLot->comment;
                $lot['custom_address'] = $existingLot->custom_address;
                $lot['market_price'] = $existingLot->market_price;
            }
            $lot['permitted_use_name'] = $existingLot?->permittedUseRelation?->name;
        }

        $result['etps'] = Etp::orderBy('order')->pluck('short_name', 'code')->toArray();

        return response()->json($result);
    }

    public function showLotDetail(string $id): JsonResponse
    {
        $lot = Lot::find($id);

        if (! $lot) {
            $detail = $this->torgiService->getLotDetail($id);
            if (! $detail) {
                return response()->json(['error' => 'Лот не найден'], 404);
            }
            $parsed = $this->torgiService->parseLot($detail);
            $lot = Lot::create($parsed);
        }

        if (! $lot->is_viewed) {
            $lot->update(['is_viewed' => true]);
        }

        $detail = $this->torgiService->getLotDetail($id);

        $polygon = null;
        if ($lot->cadastral_number) {
            $polygon = $this->nspdService->getPolygonByCadastralNumber($lot->cadastral_number);
        }

        $etp = Etp::where('code', $lot->etp_code)->first();

        $lotArray = $lot->toArray();
        $lotArray['permitted_use_name'] = $lot->permittedUseRelation?->name;

        return response()->json([
            'lot' => $lotArray,
            'detail' => $detail,
            'polygon' => $polygon,
            'etp' => $etp,
        ]);
    }

    public function markNotInterested(Request $request): JsonResponse
    {
        $request->validate(['id' => 'required|string']);

        $lot = Lot::find($request->input('id'));
        if (! $lot) {
            return response()->json(['error' => 'Лот не найден'], 404);
        }

        $lot->update(['is_not_interested' => true]);

        return response()->json(['success' => true]);
    }

    public function restoreInterested(Request $request): JsonResponse
    {
        $request->validate(['id' => 'required|string']);

        $lot = Lot::find($request->input('id'));
        if (! $lot) {
            return response()->json(['error' => 'Лот не найден'], 404);
        }

        $lot->update(['is_not_interested' => false]);

        return response()->json(['success' => true]);
    }

    public function markViewed(Request $request): JsonResponse
    {
        $request->validate(['id' => 'required|string']);

        $lot = Lot::find($request->input('id'));
        if (! $lot) {
            return response()->json(['error' => 'Лот не найден'], 404);
        }

        $lot->update(['is_viewed' => true]);

        return response()->json(['success' => true]);
    }

    public function fetchLotDetail(Request $request): JsonResponse
    {
        $request->validate(['id' => 'required|string']);

        $detail = $this->torgiService->getLotDetail($request->input('id'));

        if (! $detail) {
            return response()->json(['error' => 'Детали лота не найдены'], 404);
        }

        return response()->json($detail);
    }

    public function fetchPolygon(Request $request): JsonResponse
    {
        $request->validate(['cadastral_number' => 'required|string']);

        $polygon = $this->nspdService->getPolygonByCadastralNumber(
            $request->input('cadastral_number')
        );

        return response()->json($polygon);
    }

    public function settings(): View
    {
        $setting = UserSetting::firstOrCreate(['user_id' => auth()->id() ?? 1]);

        return view('lots.settings', compact('setting'));
    }

    public function saveSettings(Request $request): JsonResponse
    {
        $request->validate([
            'yg_company_id' => 'nullable|string',
            'yg_api_token' => 'nullable|string',
            'yg_board_id' => 'nullable|string',
            'yg_column_id' => 'nullable|string',
            'days_to_keep_lots' => 'nullable|integer|min:1|max:365',
        ]);

        $data = $request->only(['yg_company_id', 'yg_api_token', 'yg_board_id', 'yg_column_id', 'days_to_keep_lots']);

        $setting = UserSetting::firstOrCreate(
            ['user_id' => auth()->id() ?? 1],
            $data
        );

        $setting->update($data);

        return response()->json(['success' => true]);
    }

    public function addToYougile(Request $request): JsonResponse
    {
        $request->validate([
            'id' => 'required|string',
            'center_lat' => 'nullable|numeric',
            'center_lon' => 'nullable|numeric',
            'mercator_x' => 'nullable|numeric',
            'mercator_y' => 'nullable|numeric',
        ]);

        $setting = UserSetting::where('user_id', auth()->id() ?? 1)->first();

        if (! $setting || ! $setting->yg_api_token || ! $setting->yg_column_id) {
            return response()->json(['error' => 'Настройки YouGile не заполнены (токен и Column ID обязательны)'], 400);
        }

        $lot = Lot::find($request->input('id'));
        if (! $lot) {
            return response()->json(['error' => 'Лот не найден'], 404);
        }

        $torgiUrl = 'https://torgi.gov.ru/new/public/lots/lot/'.urlencode($lot->id);
        $address = $lot->custom_address ?: ($lot->estate_address ?? '');
        $title = ($lot->cadastral_number ?? 'Без номера').($address ? ' | '.$address : '').' | '.$torgiUrl;
        $idPrefix = 'GADEL_'.$lot->id;

        $deadlineTimestamp = null;
        if ($lot->bidd_end_time) {
            $deadlineTimestamp = $lot->bidd_end_time->timestamp * 1000;
        }
        $centerLat = $request->input('center_lat');
        $centerLon = $request->input('center_lon');
        $mercatorX = $request->input('mercator_x');
        $mercatorY = $request->input('mercator_y');

        $description = '';

        // Row 1: ЦИАН, ДомКлик
        $links = [];
        if ($centerLat !== null && $centerLon !== null) {
            $url = 'https://cian.ru/map/?center='.urlencode($centerLat.','.$centerLon).'&deal_type=sale&engine_version=2&object_type[0]=3&offer_type=suburban&zoom=15';
            $links[] = '<a href="'.$url.'" target="_blank">ЦИАН</a>';
            $swLat = $centerLat - 0.005;
            $swLon = $centerLon - 0.015;
            $neLat = $centerLat + 0.005;
            $neLon = $centerLon + 0.015;
            $url = 'https://domclick.ru/search/on-map?deal_type=sale&category=living&offer_type=lot&sw='.urlencode($swLat.','.$swLon).'&ne='.urlencode($neLat.','.$neLon);
            $links[] = '<a href="'.$url.'" target="_blank">ДомКлик</a>';
        }
        if ($links) {
            $description .= implode(' | ', $links);
        }

        // Row 2: Google Maps, Яндекс.Карты, НСПД
        $links2 = [];
        if ($centerLat !== null && $centerLon !== null) {
            $links2[] = '<a href="https://www.google.com/maps?q='.$centerLat.','.$centerLon.'" target="_blank">Google Maps</a>';
            $links2[] = '<a href="https://yandex.ru/maps/?ll='.$centerLon.'%2C'.$centerLat.'&z=17&l=sat%2Cskl" target="_blank">Яндекс.Карты</a>';
        }
        if ($mercatorX !== null && $mercatorY !== null) {
            $url = 'https://nspd.gov.ru/cadastral-price/search?zoom=18&coordinate_x='.$mercatorX.'&coordinate_y='.$mercatorY.'&baseLayerId=36344';
            $links2[] = '<a href="'.$url.'" target="_blank">НСПД</a>';
        }
        if ($links2) {
            $description .= '<br>'.implode(' | ', $links2);
        }

        if ($lot->comment) {
            $description .= '<br><br><strong>Комментарий:</strong><br>'.e($lot->comment);
        }

        $payload = [
            'title' => $title,
            'description' => $description,
            'columnId' => $setting->yg_column_id,
            'idTaskCommon' => $idPrefix,
            'idTaskProject' => $idPrefix,
        ];

        if ($deadlineTimestamp) {
            $payload['deadline'] = [
                'deadline' => $deadlineTimestamp,
                'withTime' => true,
            ];
        }

        $stickers = [];

        // Площадка
        $etp = Etp::where('code', $lot->etp_code)->first();
        if ($etp && $etp->yg_sticker_id) {
            $stickers['0bf1e77e-694e-4135-a0df-0183155d4dbb'] = $etp->yg_sticker_id;
        }

        // Начальная цена
        $stickers['7c0874ef-adea-4df6-8088-cebf6070e032'] = self::formatPrice($lot->price_min).' ₽';

        // Шаг торгов
        if ($lot->price_step) {
            $stickers['d1023454-cde7-42d1-a095-ab350ff390f1'] = self::formatPrice($lot->price_step).' ₽';
        }

        // Задаток
        if ($lot->deposit) {
            $stickers['a0bbcf48-a930-498a-895c-4cdf868e6eb0'] = self::formatPrice($lot->deposit).' ₽';
        }

        // Площадь
        if ($lot->area) {
            $stickers['f8003c33-0e55-49a5-80ba-140e811b305d'] = number_format($lot->area, 0, '', ' ').' м²';
        }

        // ВРИ (по коду permitted_use)
        $vriStickerId = self::resolveVriStickerId($lot->permitted_use);
        if ($vriStickerId) {
            $stickers['7a610416-adb7-45b1-bc6e-93245eadc664'] = $vriStickerId;
        }

        // Рыночная цена — только если заполнена
        if ($lot->market_price) {
            $stickers['80cf0261-750a-4256-9060-fefa746da57e'] = self::formatPrice($lot->market_price).' ₽';
        }

        // Коммуникации (жёсткое значение)
        $stickers['64839fb2-092a-42c7-b4c3-561a6cd10c3d'] = 'empty';

        // Дорога (жёсткое значение)
        $stickers['a09052a3-ed31-427f-ae3a-ad2503a76b55'] = 'empty';

        $payload['stickers'] = $stickers;

        $ygResponse = Http::withHeaders([
            'Authorization' => 'Bearer '.$setting->yg_api_token,
            'Content-Type' => 'application/json',
        ])->post('https://ru.yougile.com/api-v2/tasks', $payload);

        if ($ygResponse->successful()) {
            $ygData = $ygResponse->json();
            $lot->update([
                'on_board' => true,
                'yg_task_id' => $ygData['id'] ?? null,
            ]);

            return response()->json(['success' => true]);
        }

        Log::error('YouGile API error', [
            'lot_id' => $lot->id,
            'status' => $ygResponse->status(),
            'response' => $ygResponse->body(),
        ]);

        return response()->json([
            'error' => 'Ошибка создания карточки в YouGile',
            'details' => $ygResponse->json('message', $ygResponse->body()),
        ], 500);
    }

    public function removeFromYougile(Request $request): JsonResponse
    {
        $request->validate(['id' => 'required|string']);

        $setting = UserSetting::where('user_id', auth()->id() ?? 1)->first();

        if (! $setting || ! $setting->yg_api_token) {
            return response()->json(['error' => 'Настройки YouGile не заполнены (токен обязателен)'], 400);
        }

        $lot = Lot::find($request->input('id'));
        if (! $lot) {
            return response()->json(['error' => 'Лот не найден'], 404);
        }

        if (! $lot->on_board || ! $lot->yg_task_id) {
            return response()->json(['error' => 'Лот не находится на доске'], 422);
        }

        $ygResponse = Http::withHeaders([
            'Authorization' => 'Bearer '.$setting->yg_api_token,
            'Content-Type' => 'application/json',
        ])->put('https://ru.yougile.com/api-v2/tasks/'.$lot->yg_task_id, [
            'deleted' => true,
        ]);

        if ($ygResponse->successful()) {
            $lot->update([
                'on_board' => false,
                'yg_task_id' => null,
            ]);

            return response()->json(['success' => true]);
        }

        Log::error('YouGile API error', [
            'lot_id' => $lot->id,
            'yg_task_id' => $lot->yg_task_id,
            'status' => $ygResponse->status(),
            'response' => $ygResponse->body(),
        ]);

        return response()->json([
            'error' => 'Ошибка удаления карточки в YouGile',
            'details' => $ygResponse->json('message', $ygResponse->body()),
        ], 500);
    }

    public function saveMarketPrice(Request $request, string $id): JsonResponse
    {
        $request->validate([
            'market_price' => 'nullable|numeric|min:0',
        ]);

        $lot = Lot::find($id);
        if (! $lot) {
            return response()->json(['error' => 'Лот не найден'], 404);
        }

        $value = $request->input('market_price');
        $lot->update(['market_price' => $value !== null && $value !== '' ? $value : null]);

        return response()->json(['success' => true]);
    }

    public function saveCustomAddress(Request $request, string $id): JsonResponse
    {
        $request->validate([
            'custom_address' => 'nullable|string|max:500',
        ]);

        $lot = Lot::find($id);
        if (! $lot) {
            return response()->json(['error' => 'Лот не найден'], 404);
        }

        $value = $request->input('custom_address');
        $lot->update(['custom_address' => $value !== null && trim($value) !== '' ? trim($value) : null]);

        return response()->json(['success' => true]);
    }

    /**
     * Proxy a lot image from torgi.gov.ru with local caching.
     */
    public function image(Request $request, string $id): StreamedResponse
    {
        $resize = $request->query('resize');
        $imagePath = $this->documentService->getImageForPreview($id, is_string($resize) ? $resize : null);

        if (! $imagePath || ! file_exists($imagePath)) {
            abort(404, 'Изображение не найдено');
        }

        $mimeType = $this->documentService->getMimeType($imagePath);

        return response()->stream(function () use ($imagePath) {
            readfile($imagePath);
        }, 200, [
            'Content-Type' => $mimeType,
            'Cache-Control' => 'public, max-age=86400',
        ]);
    }

    /**
     * Proxy a base map tile from the NSPD tile service.
     */
    public function nspdBaseTile(Request $request, string $layer, int $zoom, int $x, int $y): Response
    {
        $tile = $this->nspdService->getBaseTile($layer, $zoom, $x, $y);

        if (! $tile) {
            abort(404, 'Тайл НСПД недоступен');
        }

        return response($tile['body'], 200, [
            'Content-Type' => $tile['content_type'],
            'Cache-Control' => 'public, max-age=86400',
        ]);
    }

    /**
     * Proxy cadastral map tiles from the NSPD WMS service.
     */
    public function nspdWms(Request $request): Response
    {
        $validated = $request->validate([
            'bbox' => ['required', 'string', 'regex:/^-?\d+(\.\d+)?(,-?\d+(\.\d+)?){3}$/'],
            'width' => 'nullable|integer|min:1|max:2048',
            'height' => 'nullable|integer|min:1|max:2048',
        ]);

        $tile = $this->nspdService->getWmsTile(
            $validated['bbox'],
            (int) ($validated['width'] ?? 256),
            (int) ($validated['height'] ?? 256),
        );

        if (! $tile) {
            abort(502, 'Слой НСПД недоступен');
        }

        return response($tile['body'], 200, [
            'Content-Type' => $tile['content_type'],
            'Cache-Control' => 'public, max-age=86400',
        ]);
    }

    /**
     * Preview a document — serves PDF directly (converted if needed).
     * Used in iframe for inline PDF viewing.
     */
    public function previewFile(Request $request): StreamedResponse
    {
        $request->validate([
            'file_id' => 'required|string',
            'file_name' => 'required|string',
        ]);

        $fileId = $request->input('file_id');
        $fileName = $request->input('file_name');

        if ($this->documentService->isOfficeDocument($fileName) && ! $this->documentService->isLibreOfficeAvailable()) {
            abort(409, 'Для просмотра документа нужен LibreOffice');
        }

        $filePath = $this->documentService->getFileForPreview($fileId, $fileName);

        if (! $filePath || ! file_exists($filePath)) {
            abort(404, 'Файл не найден');
        }

        $mimeType = $this->documentService->getMimeType($filePath);

        return response()->stream(function () use ($filePath) {
            readfile($filePath);
        }, 200, [
            'Content-Type' => $mimeType,
            'Content-Disposition' => 'inline',
            'Cache-Control' => 'public, max-age=86400',
        ]);
    }

    /**
     * Download the original file — proxied from torgi.gov.ru with caching.
     */
    public function downloadFile(Request $request): StreamedResponse
    {
        $request->validate([
            'file_id' => 'required|string',
            'file_name' => 'nullable|string',
        ]);

        $fileId = $request->input('file_id');
        $fileName = $request->input('file_name') ?? 'document';

        $source = $this->documentService->getOriginalFileSource($fileId, $fileName);

        if (! $source) {
            abort(404, 'Файл не найден');
        }

        if ($source['path'] !== null) {
            $filePath = $source['path'];
            $headers = ['Content-Type' => $source['mime']];
            if ($source['size'] !== null) {
                $headers['Content-Length'] = (string) $source['size'];
            }

            return response()->streamDownload(function () use ($filePath) {
                readfile($filePath);
            }, $fileName, $headers);
        }

        $headers = ['Content-Type' => $source['mime']];
        if ($source['size'] !== null) {
            $headers['Content-Length'] = (string) $source['size'];
        }

        return response()->streamDownload(function () use ($source) {
            $stream = $source['stream'];
            $cachePath = $source['cache_path'];
            $tmpPath = $cachePath.'.part';
            $out = null;

            if ($cachePath !== null) {
                File::makeDirectory(dirname($cachePath), 0755, true, true);
                $out = @fopen($tmpPath, 'wb');
            }

            try {
                while (! $stream->eof()) {
                    $chunk = $stream->read(65536);
                    if ($chunk === '') {
                        continue;
                    }
                    if (is_resource($out)) {
                        fwrite($out, $chunk);
                    }
                    echo $chunk;
                    if (ob_get_level() > 0) {
                        @ob_flush();
                    }
                    @flush();
                }
            } finally {
                if (is_resource($out)) {
                    fclose($out);
                }
                $stream->close();
                if ($cachePath !== null && is_file($tmpPath)) {
                    if (filesize($tmpPath) > 0) {
                        @rename($tmpPath, $cachePath);
                    } else {
                        @unlink($tmpPath);
                    }
                }
            }
        }, $fileName, $headers);
    }

    /**
     * Save or update a comment for a lot.
     */
    public function saveComment(Request $request, string $id): JsonResponse
    {
        $request->validate([
            'comment' => 'nullable|string|max:5000',
        ]);

        $lot = Lot::find($id);

        if (! $lot) {
            return response()->json(['error' => 'Лот не найден'], 404);
        }

        $lot->update(['comment' => $request->input('comment')]);

        return response()->json(['success' => true, 'comment' => $lot->comment]);
    }

    private static function resolveVriStickerId(?string $permittedUseCode): ?string
    {
        if (! $permittedUseCode) {
            return null;
        }

        $mapping = [[
            'id' => '6688ee107fb1', 'name' => 'ЛПХ', 'code' => ['2.2'],
        ], [
            'id' => '02d939539770', 'name' => 'ИЖС', 'code' => ['2.1'],
        ], [
            'id' => '8c08be160fad', 'name' => 'С/Х', 'code' => ['1.0'],
        ], [
            'id' => '558880a5028d', 'name' => 'САДОВОДСТВО', 'code' => ['1.5', '13.2'],
        ], [
            'id' => '827c8bd4e087', 'name' => 'КОММЕРЦИЯ', 'code' => ['4.x', '6.x'],
        ], [
            'id' => '1c1485cafc1c', 'name' => 'БЕЗ ПОСТРОЙКИ ОГОРОД', 'code' => ['13.1'],
        ]];

        foreach ($mapping as $entry) {
            foreach ($entry['code'] as $pattern) {
                if (str_ends_with($pattern, '.x')) {
                    $prefix = substr($pattern, 0, -2);
                    if (str_starts_with($permittedUseCode, $prefix.'.')) {
                        return $entry['id'];
                    }
                } elseif ($permittedUseCode === $pattern) {
                    return $entry['id'];
                }
            }
        }

        return null;
    }

    private static function formatPrice(float $value): string
    {
        if ($value == (int) $value) {
            return number_format($value, 0, '', ' ');
        }

        return number_format($value, 2, '.', ' ');
    }
}
