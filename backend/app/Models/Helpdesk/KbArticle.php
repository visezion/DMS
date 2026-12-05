<?php

namespace App\Models\Helpdesk;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class KbArticle extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $table = 'kb_articles';
    protected $guarded = [];
    public $incrementing = false;
    protected $keyType = 'string';

    public function tickets(): \Illuminate\Database\Eloquent\Relations\BelongsToMany
    {
        return $this->belongsToMany(Ticket::class, 'ticket_kb_articles', 'kb_article_id', 'ticket_id');
    }

}
