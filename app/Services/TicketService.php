<?php
namespace App\Services;


use App\Exceptions\ApiException;
use App\Jobs\SendEmailJob;
use App\Models\Ticket;
use App\Models\TicketAttachment;
use App\Models\TicketMessage;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use App\Services\Plugin\HookManager;

class TicketService
{
    private TicketAttachmentService $attachmentService;

    public function __construct(?TicketAttachmentService $attachmentService = null)
    {
        $this->attachmentService = $attachmentService ?? app(TicketAttachmentService::class);
    }

    public function reply($ticket, $message, $userId, array $attachments = [])
    {
        $validatedAttachments = $this->attachmentService->validateFiles($attachments, (int) $ticket->id);
        $storedPaths = [];

        try {
            DB::beginTransaction();
            $lockedTicket = Ticket::where('id', $ticket->id)->lockForUpdate()->first();
            if (!$lockedTicket) {
                throw new \Exception('Ticket not found');
            }
            if (!empty($validatedAttachments)) {
                $this->attachmentService->assertTicketAttachmentQuota((int) $lockedTicket->id, count($validatedAttachments));
            }
            $ticketMessage = TicketMessage::create([
                'user_id' => $userId,
                'ticket_id' => $ticket->id,
                'message' => $message
            ]);
            $isAdmin = $userId !== $ticket->user_id;
            $ticket->reply_status = $isAdmin
                ? Ticket::REPLY_STATUS_REPLIED
                : Ticket::REPLY_STATUS_WAITING;
            $ticket->last_reply_user_id = $userId;
            if (!$ticketMessage || !$ticket->save()) {
                throw new \Exception();
            }
            if (!empty($validatedAttachments)) {
                $stored = $this->attachmentService->storeValidatedFiles($validatedAttachments);
                $storedPaths = $stored['paths'];
                foreach ($stored['records'] as $record) {
                    TicketAttachment::create([
                        'ticket_id' => $ticket->id,
                        'ticket_message_id' => $ticketMessage->id,
                        'user_id' => $userId,
                        'original_name' => $record['original_name'],
                        'storage_path' => $record['storage_path'],
                        'mime_type' => $record['mime_type'],
                        'size' => $record['size'],
                    ]);
                }
            }
            DB::commit();
            return $ticketMessage;
        } catch (ApiException $e) {
            DB::rollback();
            $this->attachmentService->cleanupPaths($storedPaths);
            throw $e;
        } catch (\Throwable $e) {
            DB::rollback();
            $this->attachmentService->cleanupPaths($storedPaths);
            return false;
        }
    }

    public function replyByAdmin($ticketId, $message, $userId, array $attachments = []): void
    {
        $ticket = Ticket::where('id', $ticketId)->first();
        if (!$ticket) {
            throw new ApiException(__('Ticket does not exist'));
        }
        $isClosed = (int) $ticket->status === Ticket::STATUS_CLOSED;
        if ($isClosed && Ticket::where('status', Ticket::STATUS_OPENING)
            ->where('user_id', $ticket->user_id)
            ->where('id', '!=', $ticket->id)
            ->exists()) {
            throw new ApiException(__('There are other unresolved tickets'));
        }
        $ticketMessage = $this->reply($ticket, (string) $message, $userId, $attachments);
        if (!$ticketMessage) {
            throw new ApiException(__('Ticket reply failed'));
        }
        if ($isClosed) {
            $ticket->status = Ticket::STATUS_OPENING;
            $ticket->save();
        }
        HookManager::call('ticket.reply.admin.after', [$ticket, $ticketMessage]);
        $this->sendEmailNotify($ticket, $ticketMessage, count($attachments));
    }

    public function openByAdmin($ticketId): void
    {
        $ticket = Ticket::where('id', $ticketId)->first();
        if (!$ticket) {
            throw new ApiException(__('Ticket does not exist'));
        }
        if ((int) $ticket->status !== Ticket::STATUS_CLOSED) {
            throw new ApiException(__('Ticket is not closed'));
        }
        if (Ticket::where('status', Ticket::STATUS_OPENING)
            ->where('user_id', $ticket->user_id)
            ->where('id', '!=', $ticket->id)
            ->exists()) {
            throw new ApiException(__('There are other unresolved tickets'));
        }
        $ticket->status = Ticket::STATUS_OPENING;
        if (!$ticket->save()) {
            throw new ApiException(__('Ticket open failed'));
        }
    }

    public function createTicket($userId, $subject, $level, $message, array $attachments = [])
    {
        $validatedAttachments = $this->attachmentService->validateFiles($attachments);
        $storedPaths = [];

        try {
            DB::beginTransaction();
            if (Ticket::where('status', 0)->where('user_id', $userId)->lockForUpdate()->first()) {
                DB::rollBack();
                throw new ApiException(__('There are other unresolved tickets'));
            }
            $ticket = Ticket::create([
                'user_id' => $userId,
                'subject' => $subject,
                'level' => $level,
                'reply_status' => Ticket::REPLY_STATUS_WAITING,
                'last_reply_user_id' => $userId,
            ]);
            if (!$ticket) {
                throw new ApiException(__('Failed to open ticket'));
            }
            $ticketMessage = TicketMessage::create([
                'user_id' => $userId,
                'ticket_id' => $ticket->id,
                'message' => $message
            ]);
            if (!$ticketMessage) {
                DB::rollBack();
                throw new ApiException(__('Failed to create ticket message'));
            }
            if (!empty($validatedAttachments)) {
                $stored = $this->attachmentService->storeValidatedFiles($validatedAttachments);
                $storedPaths = $stored['paths'];
                foreach ($stored['records'] as $record) {
                    TicketAttachment::create([
                        'ticket_id' => $ticket->id,
                        'ticket_message_id' => $ticketMessage->id,
                        'user_id' => $userId,
                        'original_name' => $record['original_name'],
                        'storage_path' => $record['storage_path'],
                        'mime_type' => $record['mime_type'],
                        'size' => $record['size'],
                    ]);
                }
            }
            DB::commit();
            return $ticket;
        } catch (\Throwable $e) {
            DB::rollBack();
            $this->attachmentService->cleanupPaths($storedPaths);
            throw $e;
        }
    }

    // 半小时内不再重复通知
    private function sendEmailNotify(Ticket $ticket, TicketMessage $ticketMessage, int $attachmentCount = 0)
    {
	$user = User::find($ticket->user_id);
	
	// --- 1. 直接根據備註判定語系 ---
        $isTw = PlanService::isTWUser($user);

        $cacheKey = 'ticket_sendEmailNotify_' . $ticket->user_id;
        if (!Cache::get($cacheKey)) {
            Cache::put($cacheKey, 1, 1800);

	    // --- 2. 準備語系文字 ---
            $subject = $isTw ? '您的問題有新回覆' : '您的工单得到了回复';
            $labelSubject = $isTw ? '主題' : '主题';
            $labelReply = $isTw ? '回覆內容' : '回复内容';
            $rawMessage = (string) $ticketMessage->message;
            $attachments = $ticketMessage->attachments()
                ->whereNull('pruned_at')
                ->orderBy('id')
                ->get();

            $imageTags = [];
            $inlineImages = [];
            foreach ($attachments as $attachment) {
                $ext = $attachment->mime_type === 'image/png' ? 'png' : 'jpg';
                $cid = 'ticket-attachment-' . $attachment->id . '.' . $ext;
                $escapedCid = e($cid);
                $escapedName = e($attachment->original_name);
                $imageTags[] = '<div style="margin-top:12px;"><img src="cid:' . $escapedCid . '" alt="' . $escapedName . '" style="max-width:100%;height:auto;border-radius:8px;border:1px solid #e4e4e7;display:block;" /></div>';
                $inlineImages[] = [
                    'disk' => TicketAttachmentService::DISK,
                    'path' => (string) $attachment->storage_path,
                    'cid' => $cid,
                    'mime_type' => (string) $attachment->mime_type,
                ];
            }

            $templateValue = [
                'name' => admin_setting('app_name', 'XBoard'),
                'url' => admin_setting('app_url'),
            ];

            $jobParams = [
                'email' => $user->email,
                'subject' => $subject,
                'template_name' => 'notify',
            ];

            if (!empty($imageTags)) {
                $escapedSubject = e((string) $ticket->subject);
                $escapedMessage = str_replace(["\r\n", "\r", "\n"], '<br>', e($rawMessage));
                $replyLine = trim($rawMessage) === ''
                    ? "{$labelReply}："
                    : "{$labelReply}：{$escapedMessage}";
                $templateValue['content_mode'] = 'html';
                $templateValue['content'] = "{$labelSubject}：{$escapedSubject}<br>{$replyLine}" . implode('', $imageTags);
                $jobParams['inline_images'] = $inlineImages;
            } else {
                $contentMessage = $rawMessage;
                if ($attachmentCount > 0) {
                    if (trim($contentMessage) === '') {
                        $contentMessage = $isTw ? '[圖片附件]' : '[图片附件]';
                    } else {
                        $contentMessage .= $isTw ? ' [附圖片]' : ' [附图片]';
                    }
                }
                $templateValue['content'] = "{$labelSubject}：{$ticket->subject}\r\n{$labelReply}：{$contentMessage}";
            }

            $jobParams['template_value'] = $templateValue;
            SendEmailJob::dispatch($jobParams);
        }
    }
}
