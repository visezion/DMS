<?php

namespace App\Models\Helpdesk;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class Ticket extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $table = 'tickets';
    protected $guarded = [];
    public $incrementing = false;
    protected $keyType = 'string';

    public const TYPES = ['incident' => 'Incident', 'request' => 'Service request', 'change' => 'Change', 'maintenance' => 'Maintenance'];
    public const PRIORITIES = ['low' => 'Low', 'medium' => 'Medium', 'high' => 'High', 'critical' => 'Critical'];
    public const STATUSES = ['new' => 'New', 'open' => 'Open', 'pending' => 'Waiting for requester', 'resolved' => 'Resolved', 'closed' => 'Closed', 'cancelled' => 'Cancelled'];
    public const ACTIVE = ['new', 'open', 'pending'];
    /** Where a ticket came from, as words for a page. */
    public const SOURCES = ['admin' => 'Opened by staff', 'self_service' => 'Request form', 'event' => 'Automatic event'];

    /** The source of a ticket as words ("admin" is not a word a reader knows). */
    public static function sourceLabel(?string $source): string
    {
        return self::SOURCES[(string) $source] ?? ucfirst(str_replace('_', ' ', (string) $source));
    }

    /**
     * A status as a word for a page. "Open" is also the button that opens something (Turkish "Aç", a verb), so in another language the
     * status uses its own phrase ("Açık").
     */
    public static function statusLabel(?string $status): string
    {
        $label = self::STATUSES[(string) $status] ?? (string) $status;
        $locale = app()->getLocale();
        if ($locale === 'en') {
            return $label;
        }
        $word = (new \App\Support\UiTextLocalizer)->translatePlain($status === 'open' ? 'Open (ticket status)' : $label, $locale);

        return $word['untranslated'] === '' ? $word['text'] : $label;
    }

    protected $attributes = ['response_breached' => false, 'resolve_breached' => false, 'occurrences' => 1];

    protected function casts(): array
    {
        return [
            'response_due_at' => 'datetime', 'resolve_due_at' => 'datetime', 'first_response_at' => 'datetime',
            'resolved_at' => 'datetime', 'closed_at' => 'datetime', 'response_breached' => 'boolean', 'resolve_breached' => 'boolean',
        ];
    }

    public function reference(): string
    {
        return 'TKT-'.str_pad((string) $this->number, 5, '0', STR_PAD_LEFT);
    }

    public function isActive(): bool
    {
        return in_array($this->status, self::ACTIVE, true);
    }

    public function comments(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(TicketComment::class, 'ticket_id')->orderBy('created_at');
    }

    public function events(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(TicketEvent::class, 'ticket_id')->orderByDesc('created_at');
    }

    public function attachments(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(TicketAttachment::class, 'ticket_id');
    }

    public function articles(): \Illuminate\Database\Eloquent\Relations\BelongsToMany
    {
        return $this->belongsToMany(KbArticle::class, 'ticket_kb_articles', 'ticket_id', 'kb_article_id');
    }

    public function assignee(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\User::class, 'assignee_user_id');
    }

    public function device(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\Device::class, 'device_id');
    }

    public function asset(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\Assets\Asset::class, 'asset_id');
    }

    /** @return array<string,class-string> */
    public function tenantParents(): array
    {
        return [
            'device_id' => \App\Models\Device::class,
            'asset_id' => \App\Models\Assets\Asset::class,
        ];
    }
}
