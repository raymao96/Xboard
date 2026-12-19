<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\URL;

/**
 * App\Models\TicketAttachment
 *
 * @property int $id
 * @property int $ticket_id
 * @property int $ticket_message_id
 * @property int $user_id
 * @property string $original_name
 * @property string $storage_path
 * @property string $mime_type
 * @property int $size
 * @property int|null $pruned_at
 * @property int $created_at
 * @property int $updated_at
 * @property-read Ticket $ticket
 * @property-read TicketMessage $ticketMessage
 */
class TicketAttachment extends Model
{
    public const SIGNED_URL_TTL_MINUTES = 60;

    protected $table = 'v2_ticket_attachment';
    protected $dateFormat = 'U';
    protected $guarded = ['id'];
    protected $hidden = ['storage_path'];
    protected $casts = [
        'ticket_id' => 'integer',
        'ticket_message_id' => 'integer',
        'user_id' => 'integer',
        'size' => 'integer',
        'pruned_at' => 'integer',
        'created_at' => 'timestamp',
        'updated_at' => 'timestamp',
    ];

    public function ticket(): BelongsTo
    {
        return $this->belongsTo(Ticket::class, 'ticket_id', 'id');
    }

    public function ticketMessage(): BelongsTo
    {
        return $this->belongsTo(TicketMessage::class, 'ticket_message_id', 'id');
    }

    /**
     * @return array{id: int, name: string, mime_type: string, size: int, expired: bool, url: string|null}
     */
    public function toAttachmentPayload(): array
    {
        $expired = $this->pruned_at !== null;

        return [
            'id' => (int) $this->id,
            'name' => $this->original_name,
            'mime_type' => $this->mime_type,
            'size' => (int) $this->size,
            'expired' => $expired,
            'url' => $expired
                ? null
                : URL::temporarySignedRoute(
                    'ticket.attachment.show',
                    now()->addMinutes(self::SIGNED_URL_TTL_MINUTES),
                    ['id' => $this->id],
                    false
                ),
        ];
    }
}
