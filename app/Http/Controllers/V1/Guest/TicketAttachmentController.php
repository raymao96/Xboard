<?php

namespace App\Http\Controllers\V1\Guest;

use App\Http\Controllers\Controller;
use App\Models\TicketAttachment;
use App\Services\TicketAttachmentService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\HeaderUtils;

class TicketAttachmentController extends Controller
{
    private const ALLOWED_MIME_TYPES = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
    ];

    public function show(Request $request, int $id): BinaryFileResponse
    {
        if (!$request->hasValidSignature(false)) {
            abort(403, 'Invalid or expired attachment signature.');
        }

        $attachment = TicketAttachment::find($id);
        if (!$attachment || $attachment->pruned_at !== null) {
            abort(404);
        }

        $mimeType = $attachment->mime_type;
        if (!array_key_exists($mimeType, self::ALLOWED_MIME_TYPES)) {
            abort(404);
        }

        $storagePath = (string) $attachment->storage_path;
        if (
            !str_starts_with($storagePath, TicketAttachmentService::STORAGE_PREFIX . '/')
            || str_contains($storagePath, '..')
        ) {
            abort(404);
        }

        $disk = Storage::disk(TicketAttachmentService::DISK);
        if (!$disk->exists($storagePath)) {
            abort(404);
        }

        $fullPath = $disk->path($storagePath);
        if (!is_file($fullPath)) {
            abort(404);
        }

        $defaultExt = self::ALLOWED_MIME_TYPES[$mimeType];
        $downloadName = preg_replace('/[\x00-\x1F\x7F"\\\\\/]+/u', '', (string) $attachment->original_name) ?? '';
        $downloadName = trim($downloadName);
        if ($downloadName === '' || $downloadName === '.' || $downloadName === '..') {
            $downloadName = 'attachment-' . $attachment->id . '.' . $defaultExt;
        }

        $asciiFallback = preg_replace('/[^A-Za-z0-9._-]/', '_', $downloadName) ?? '';
        $asciiFallback = trim($asciiFallback, '._');
        if ($asciiFallback === '' || preg_match('/^(jpg|jpeg|png)$/i', $asciiFallback)) {
            $asciiFallback = 'attachment-' . $attachment->id . '.' . $defaultExt;
        } elseif (!preg_match('/\.(jpg|jpeg|png)$/i', $asciiFallback)) {
            $asciiFallback .= '.' . $defaultExt;
        }

        $disposition = HeaderUtils::makeDisposition(
            HeaderUtils::DISPOSITION_INLINE,
            $downloadName,
            $asciiFallback
        );

        return response()->file($fullPath, [
            'Content-Type' => $mimeType,
            'X-Content-Type-Options' => 'nosniff',
            'Content-Disposition' => $disposition,
        ])->setPrivate()->setMaxAge(1800);
    }
}
