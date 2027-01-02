<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Jobs\DownloadPreviewJob;
use App\Rules\PublicUrl;
use App\Support\LinkPreview;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

final class LinkPreviewController extends Controller
{
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'url' => ['bail', 'required', 'string', 'max:2048', 'url:http,https', new PublicUrl],
        ]);

        $id = LinkPreview::start(Session::getId());

        DownloadPreviewJob::dispatch($id, Session::getId(), $validated['url']);

        return response()->json(['id' => $id, 'status' => LinkPreview::PENDING], 202);
    }

    public function show(string $id): JsonResponse
    {
        $preview = $this->findOrFail($id);

        return response()->json([
            'id' => $preview['id'],
            'status' => $preview['status'],
            'message' => $preview['message'] ?? null,
        ]);
    }

    /**
     * Answers range requests, which browsers need for seeking.
     */
    public function file(string $id): BinaryFileResponse
    {
        $preview = $this->findOrFail($id);
        $disk = Storage::disk('conversions');

        abort_unless(isset($preview['file']) && $disk->exists($preview['file']), 404);

        // The content comes from a foreign server. Whatever it looks like, the
        // browser must never treat it as a page of this site.
        $mimeType = (string) $disk->mimeType($preview['file']);

        $response = response()->file($disk->path($preview['file']), [
            'Content-Type' => preg_match('#^(video|audio)/[\w.+-]+$#', $mimeType) === 1 ? $mimeType : 'video/mp4',
        ]);
        $response->headers->set('Cache-Control', 'private, max-age=3600');

        return $response;
    }

    /**
     * Only the session's own preview, so nobody can open someone else's.
     *
     * @return array{id: string, status: string, file?: string, message?: string}
     */
    private function findOrFail(string $id): array
    {
        $preview = LinkPreview::get(Session::getId());

        abort_unless($preview !== null && $preview['id'] === $id, 404);

        return $preview;
    }
}
