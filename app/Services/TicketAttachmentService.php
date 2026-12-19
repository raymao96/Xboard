<?php

namespace App\Services;

use App\Exceptions\ApiException;
use App\Models\TicketAttachment;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class TicketAttachmentService
{
    public const DISK = 'local';
    public const STORAGE_PREFIX = 'ticket_attachments';
    public const MAX_FILES_PER_REQUEST = 3;
    public const MAX_TOTAL_BYTES = 10 * 1024 * 1024;
    public const MAX_FILES_PER_TICKET = 15;
    public const MAX_ORIGINAL_NAME_LENGTH = 120;

    private const ALLOWED_EXTENSION_MIME_MAP = [
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'png' => 'image/png',
    ];

    private const ALLOWED_IMAGE_TYPES = [
        IMAGETYPE_JPEG,
        IMAGETYPE_PNG,
    ];

    /**
     * Extract uploaded attachment files from attachments[] or legacy single attachment field.
     *
     * @return array<int, mixed>
     */
    public function extractFiles(Request $request): array
    {
        $files = [];

        if ($request->hasFile('attachments')) {
            $batch = $request->file('attachments');
            $files = is_array($batch) ? array_values($batch) : [$batch];
        }

        if ($request->hasFile('attachment')) {
            $single = $request->file('attachment');
            $files = array_merge($files, is_array($single) ? array_values($single) : [$single]);
        }

        foreach ($files as $file) {
            if (!$file instanceof UploadedFile) {
                throw new ApiException(__('Invalid attachment format'), 422);
            }
        }

        return $files;
    }

    /**
     * Validate uploaded files and return normalized file descriptors.
     *
     * @param array<int, mixed> $files
     * @return array<int, array{file: UploadedFile, extension: string, mime_type: string, size: int, original_name: string}>
     */
    public function validateFiles(array $files, ?int $ticketId = null): array
    {
        if (empty($files)) {
            return [];
        }

        $files = array_values($files);

        if (count($files) > self::MAX_FILES_PER_REQUEST) {
            throw new ApiException('單次最多只能上傳 3 張圖片', 422);
        }

        if ($ticketId !== null) {
            $this->assertTicketAttachmentQuota($ticketId, count($files));
        }

        $totalSize = 0;
        $validated = [];

        foreach ($files as $file) {
            if (!$file instanceof UploadedFile || !$file->isValid()) {
                throw new ApiException('圖片上傳失敗，請確認檔案未損毀且未超過大小上限', 422);
            }

            $size = $file->getSize();
            if ($size === false || $size <= 0) {
                throw new ApiException('無法讀取圖片大小或檔案為空', 422);
            }

            if ($size > self::MAX_TOTAL_BYTES) {
                throw new ApiException('單張圖片大小不可超過 10 MB', 422);
            }

            $totalSize += $size;
            if ($totalSize > self::MAX_TOTAL_BYTES) {
                throw new ApiException('單次上傳圖片合計大小不可超過 10 MB', 422);
            }

            $extension = strtolower($file->getClientOriginalExtension());
            if (!array_key_exists($extension, self::ALLOWED_EXTENSION_MIME_MAP)) {
                throw new ApiException('僅支援 JPG、JPEG、PNG 圖片格式', 422);
            }

            $expectedMime = self::ALLOWED_EXTENSION_MIME_MAP[$extension];
            $realPath = $file->getRealPath();
            if ($realPath === false || !is_file($realPath)) {
                throw new ApiException('無法驗證上傳的圖片檔案', 422);
            }

            $detectedMime = $file->getMimeType();
            if ($detectedMime !== $expectedMime) {
                throw new ApiException('僅支援 JPG、JPEG、PNG 圖片格式，檔案內容與副檔名不符', 422);
            }

            $imageInfo = @getimagesize($realPath);
            if (
                $imageInfo === false
                || ($imageInfo[0] ?? 0) <= 0
                || ($imageInfo[1] ?? 0) <= 0
                || !in_array($imageInfo[2] ?? null, self::ALLOWED_IMAGE_TYPES, true)
                || ($imageInfo['mime'] ?? null) !== $expectedMime
            ) {
                throw new ApiException('檔案不是有效的 JPG 或 PNG 圖片', 422);
            }

            $validated[] = [
                'file' => $file,
                'extension' => $extension,
                'mime_type' => $expectedMime,
                'size' => (int) $size,
                'original_name' => $this->sanitizeOriginalName($file->getClientOriginalName(), $extension),
            ];
        }

        return $validated;
    }

    public function assertTicketAttachmentQuota(int $ticketId, int $incomingCount): void
    {
        $existingCount = TicketAttachment::where('ticket_id', $ticketId)->count();
        if (($existingCount + $incomingCount) > self::MAX_FILES_PER_TICKET) {
            throw new ApiException('單張工單累計圖片上限為 15 張', 422);
        }
    }

    /**
     * Store validated files on the private local disk and return metadata + stored paths for rollback.
     *
     * @param array<int, array{file: UploadedFile, extension: string, mime_type: string, size: int, original_name: string}> $validated
     * @return array{records: array<int, array{original_name: string, storage_path: string, mime_type: string, size: int}>, paths: array<int, string>}
     */
    public function storeValidatedFiles(array $validated): array
    {
        if (empty($validated)) {
            return ['records' => [], 'paths' => []];
        }

        $disk = Storage::disk(self::DISK);
        $directory = self::STORAGE_PREFIX . '/' . date('Y/m');
        $storedPaths = [];
        $records = [];

        try {
            foreach ($validated as $item) {
                $filename = Str::uuid()->toString() . '.' . $item['extension'];
                $storedPath = $disk->putFileAs($directory, $item['file'], $filename);
                if (!is_string($storedPath) || $storedPath === '') {
                    throw new ApiException('圖片儲存失敗，請稍後再試', 500);
                }

                $storedPaths[] = $storedPath;
                $records[] = [
                    'original_name' => $item['original_name'],
                    'storage_path' => $storedPath,
                    'mime_type' => $item['mime_type'],
                    'size' => $item['size'],
                ];
            }
        } catch (\Throwable $e) {
            $this->cleanupPaths($storedPaths);
            throw $e;
        }

        return [
            'records' => $records,
            'paths' => $storedPaths,
        ];
    }

    /**
     * Remove previously written files when a DB transaction rolls back.
     *
     * @param array<int, string> $paths
     */
    public function cleanupPaths(array $paths): void
    {
        if (empty($paths)) {
            return;
        }

        $disk = Storage::disk(self::DISK);
        foreach ($paths as $path) {
            if (!is_string($path) || $path === '') {
                continue;
            }
            try {
                if ($disk->exists($path)) {
                    $disk->delete($path);
                }
            } catch (\Throwable $e) {
                Log::warning('Failed to clean up ticket attachment file during rollback', [
                    'path' => $path,
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }

    public function sanitizeOriginalName(?string $rawName, string $extension): string
    {
        $name = (string) $rawName;
        $name = preg_replace('/[\x00-\x1F\x7F]+/u', '', $name) ?? '';
        $name = str_replace('\\', '/', $name);
        $name = preg_replace('#^.*/#u', '', $name) ?? '';
        $name = str_replace(['/', '\\'], '', $name);
        $name = trim($name);

        if ($name === '' || $name === '.' || $name === '..') {
            return 'image.' . $extension;
        }

        if (mb_strlen($name, 'UTF-8') > self::MAX_ORIGINAL_NAME_LENGTH) {
            $dotExtension = '.' . $extension;
            $extLength = mb_strlen($dotExtension, 'UTF-8');
            if (str_ends_with(strtolower($name), $dotExtension)) {
                $base = mb_substr($name, 0, mb_strlen($name, 'UTF-8') - $extLength, 'UTF-8');
                $allowedBaseLength = self::MAX_ORIGINAL_NAME_LENGTH - $extLength;
                $name = mb_substr($base, 0, max(1, $allowedBaseLength), 'UTF-8') . $dotExtension;
            } else {
                $name = mb_substr($name, 0, self::MAX_ORIGINAL_NAME_LENGTH, 'UTF-8');
            }
        }

        return $name;
    }
}
