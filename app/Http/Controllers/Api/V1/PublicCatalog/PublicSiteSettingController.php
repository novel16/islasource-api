<?php

namespace App\Http\Controllers\Api\V1\PublicCatalog;

use App\Http\Controllers\Controller;
use App\Services\SiteSettingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class PublicSiteSettingController extends Controller
{
    public function __construct(private readonly SiteSettingService $settings) {}

    public function show(): JsonResponse
    {
        return response()->json(['data' => $this->settings->publicSettings()]);
    }

    public function downloadPaymentQr(string $wallet): StreamedResponse
    {
        $manual = $this->settings->publicSettings()['manual_payments'][$wallet] ?? null;
        if (! is_array($manual) || ! ($manual['enabled'] ?? false)) {
            abort(404);
        }

        $qrPath = trim((string) ($manual['qr_image'] ?? ''));
        if (! preg_match('#^/?storage/(products/[A-Za-z0-9_-]+\.(jpe?g|png|webp))$#i', $qrPath, $matches)) {
            abort(404);
        }

        $relativePath = $matches[1];
        $rawExt = strtolower($matches[2]);
        $ext = $rawExt === 'jpeg' ? 'jpg' : $rawExt;
        $mimeType = match ($ext) {
            'jpg' => 'image/jpeg',
            'png' => 'image/png',
            'webp' => 'image/webp',
            default => 'application/octet-stream',
        };

        $disk = Storage::disk('public');
        if (! $disk->exists($relativePath)) {
            abort(404);
        }

        return $disk->download(
            $relativePath,
            "islasource-{$wallet}-qr.{$ext}",
            [
                'Content-Type' => $mimeType,
                'X-Content-Type-Options' => 'nosniff',
            ],
        );
    }
}
