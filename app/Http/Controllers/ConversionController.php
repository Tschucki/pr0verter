<?php

namespace App\Http\Controllers;

use App\Enums\ConversionStatus;
use App\Events\ConversionUpdated;
use App\Models\Conversion;
use App\Models\SourceRedirect;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class ConversionController extends Controller
{
    /**
     * Answers download links whose file is gone: pr0gramm keeps them as the
     * source of a post long after the cleanup.
     */
    public static function redirectToSource(string $conversionId): RedirectResponse
    {
        $redirect = SourceRedirect::find($conversionId);

        abort_if($redirect === null, 404);

        return redirect()->away($redirect->url);
    }

    public function download(Conversion $conversion, Request $request): BinaryFileResponse|RedirectResponse
    {
        $conversionWithFile = $conversion->load('file');

        $file = $conversionWithFile->file;

        if ($file === null) {
            abort(404);
        }

        $conversionSessionId = $file->session_id;
        $sessionId = Session::getId();

        if ($file->isPublic() === false) {
            abort_unless($conversionSessionId === $sessionId, 403);
        }

        abort_unless($conversionWithFile->status === ConversionStatus::FINISHED, 403);
        abort_unless($conversionWithFile->downloadable === true, 403);

        $fileExists = Storage::disk($conversionWithFile->file->disk)->exists($conversionWithFile->file->filename);

        if (! $fileExists) {
            return self::redirectToSource($conversion->id);
        }

        $fileName = $conversionWithFile->file->filename;
        $disk = $conversionWithFile->file->disk;

        return response()->download(Storage::disk($disk)->path($fileName));
    }

    public function togglePublicFlag(Conversion $conversion, Request $request): JsonResponse
    {
        abort_unless($conversion->session_id === Session::getId(), 403);

        // URL conversions have no file until the download has finished.
        abort_if($conversion->file === null, 404);

        $conversion->file->update([
            'public' => ! $conversion->file->public,
        ]);

        // Taking the link back also takes back the permission to publish its source.
        if (! $conversion->file->public) {
            $conversion->sourceRedirect()->delete();
        }

        ConversionUpdated::dispatch($conversion->id);

        return response()->json([
            'public' => $conversion->file->public,
            'redirects_to_source' => $conversion->sourceRedirect()->exists(),
        ]);
    }

    public function updateSourceRedirect(Conversion $conversion, Request $request): JsonResponse
    {
        abort_unless($conversion->session_id === Session::getId(), 403);

        // Uploads have no source, and an unfinished download may not be a video at all.
        abort_if($conversion->url === null, 404);
        abort_unless($conversion->status === ConversionStatus::FINISHED, 403);

        $request->validate(['allowed' => 'required|boolean']);

        if ($request->boolean('allowed')) {
            $conversion->sourceRedirect()->updateOrCreate([], ['url' => $conversion->url]);
        } else {
            $conversion->sourceRedirect()->delete();
        }

        ConversionUpdated::dispatch($conversion->id);

        return response()->json([
            'redirects_to_source' => $request->boolean('allowed'),
        ]);
    }

    public function cancel(Conversion $conversion, Request $request): JsonResponse
    {
        // The conversion carries the session itself: URL conversions have no
        // file while they are still downloading, which is exactly when users cancel.
        abort_unless($conversion->session_id === Session::getId(), 403);

        if ($conversion->status === ConversionStatus::FINISHED) {
            return response()->json([
                'message' => 'Conversion already finished.',
                'status' => ConversionStatus::FINISHED,
            ]);
        }

        $conversion->update([
            'status' => ConversionStatus::CANCELED,
        ]);

        return response()->json([
            'message' => 'Conversion canceled successfully.',
            'status' => ConversionStatus::CANCELED,
        ]);
    }
}
