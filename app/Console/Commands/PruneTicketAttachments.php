<?php

namespace App\Console\Commands;

use App\Models\Ticket;
use App\Models\TicketAttachment;
use App\Services\TicketAttachmentService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

class PruneTicketAttachments extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'ticket:prune-attachments {--days=90 : 保留已結案工單附件的天數}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = '清理已結案且超過指定天數的工單圖片附件實體檔案';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $rawDays = $this->option('days');
        if (!is_numeric($rawDays) || (int) $rawDays < 0) {
            $this->error('參數 --days 必須為大於或等於 0 的整數。');
            return self::INVALID;
        }

        $days = (int) $rawDays;
        $cutoff = time() - ($days * 86400);
        $disk = Storage::disk(TicketAttachmentService::DISK);

        $prunedCount = 0;
        $failedCount = 0;

        TicketAttachment::query()
            ->whereNull('pruned_at')
            ->whereHas('ticket', function ($query) use ($cutoff) {
                $query->where('status', Ticket::STATUS_CLOSED)
                    ->where('updated_at', '<=', $cutoff);
            })
            ->lazyById(200)
            ->each(function (TicketAttachment $attachment) use ($disk, &$prunedCount, &$failedCount) {
                $path = (string) $attachment->storage_path;
                if (
                    $path === ''
                    || !str_starts_with($path, TicketAttachmentService::STORAGE_PREFIX . '/')
                    || str_contains($path, '..')
                ) {
                    $failedCount++;
                    Log::warning('Skipped pruning ticket attachment with unexpected storage path', [
                        'attachment_id' => $attachment->id,
                        'path' => $path,
                    ]);
                    return;
                }

                try {
                    if ($disk->exists($path) && !$disk->delete($path)) {
                        $failedCount++;
                        Log::warning('Failed to delete expired ticket attachment file', [
                            'attachment_id' => $attachment->id,
                            'path' => $path,
                        ]);
                        return;
                    }

                    $attachment->pruned_at = time();
                    $attachment->save();
                    $prunedCount++;
                } catch (\Throwable $e) {
                    $failedCount++;
                    Log::warning('Error pruning expired ticket attachment', [
                        'attachment_id' => $attachment->id,
                        'path' => $path,
                        'error' => $e->getMessage(),
                    ]);
                }
            });

        $this->info("已清理 {$prunedCount} 個過期工單附件" . ($failedCount > 0 ? "（失敗 {$failedCount} 個）" : '') . '。');

        return $failedCount > 0 ? self::FAILURE : self::SUCCESS;
    }
}
