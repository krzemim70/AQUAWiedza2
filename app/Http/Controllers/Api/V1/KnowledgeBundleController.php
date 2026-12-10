<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Advisor\MobileCatalogBundle;
use App\Domain\IdentityAccess\Actions\ResolveAccess;
use App\Domain\IdentityAccess\Models\Feature;
use App\Http\Api\ApiError;
use App\Http\Api\MobileApiContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** Udostępnia manifest i wersjonowaną paczkę bazy wiedzy offline z obsługą ETag/304 oraz podziałem Free/Pro. */
class KnowledgeBundleController
{
    public function manifest(
        Request $request,
        MobileCatalogBundle $bundle,
        ResolveAccess $access,
    ): JsonResponse {
        $user = MobileApiContext::optionalUser($request);
        $full = $access->handle($user, Feature::MobileFullBundle)->allowed;
        $data = $bundle->get($full);

        return new JsonResponse([
            'data' => $data->manifest(
                route('api.v1.kb.bundle.show', ['version' => $data->version], false),
            ),
        ]);
    }

    public function show(
        Request $request,
        string $version,
        MobileCatalogBundle $bundle,
        ResolveAccess $access,
    ): Response|JsonResponse {
        $user = MobileApiContext::optionalUser($request);
        $decision = $access->handle($user, Feature::MobileFullBundle);
        $fullAllowed = $decision->allowed;
        $current = $bundle->get($fullAllowed);

        if ($version !== $current->version) {
            if (! $fullAllowed && $version === $bundle->get(true)->version) {
                return ApiError::response(
                    $request,
                    403,
                    $decision->reason,
                    $decision->message ?? 'Pełna paczka bazy wiedzy z opisami jest dostępna w planie Fishroom.',
                );
            }

            return ApiError::response(
                $request,
                404,
                'resource_not_found',
                'Nie znaleziono wskazanej wersji paczki bazy wiedzy.',
                details: ['current_version' => $current->version],
            );
        }

        $etag = '"'.$current->version.'"';
        $ifNoneMatch = $request->header('If-None-Match');
        if ($this->matchesIfNoneMatch(is_string($ifNoneMatch) ? $ifNoneMatch : null, $current->version, $current->sha256)) {
            return new Response('', 304, [
                'ETag' => $etag,
                'Cache-Control' => 'private, must-revalidate',
            ]);
        }

        return new Response($current->json, 200, [
            'Content-Type' => 'application/json; charset=UTF-8',
            'ETag' => $etag,
            'Cache-Control' => 'private, must-revalidate',
        ]);
    }

    private function matchesIfNoneMatch(?string $header, string $version, string $sha256): bool
    {
        if ($header === null || trim($header) === '') {
            return false;
        }

        foreach (explode(',', $header) as $rawTag) {
            $tag = trim($rawTag);
            if ($tag === '*') {
                return true;
            }
            if (str_starts_with($tag, 'W/')) {
                $tag = trim(substr($tag, 2));
            }
            $tag = trim($tag, '"');
            if ($tag === $version || $tag === $sha256) {
                return true;
            }
        }

        return false;
    }
}
