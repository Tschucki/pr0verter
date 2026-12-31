<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * The source that a shared download link names once its file is deleted.
 *
 * A row only exists while the user allows it: the source can be a private
 * address that must not become public. It is written when the user agrees and
 * not on deletion, because new uploads and expired sessions remove conversions
 * without model events.
 */
class SourceRedirect extends Model
{
    public $incrementing = false;

    protected $primaryKey = 'conversion_id';

    protected $keyType = 'string';

    protected $guarded = [];
}
