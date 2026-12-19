<?php

namespace App\Http\Resources;

use App\Models\TicketAttachment;
use App\Models\TicketMessage;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class MessageResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $attachments = [];
        if ($this->resource instanceof TicketMessage && $this->resource->relationLoaded('attachments')) {
            $attachments = $this->resource->attachments
                ->map(fn (TicketAttachment $attachment) => $attachment->toAttachmentPayload())
                ->values()
                ->all();
        }

        return [
            "id" => $this['id'],
            "ticket_id" => $this['ticket_id'],
            "is_me" => $this['is_from_user'],
            "message"  => $this["message"],
            "attachments" => $attachments,
            "created_at" => $this['created_at'],
            "updated_at" => $this['updated_at']
        ];
    }
}
