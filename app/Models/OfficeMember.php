<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class OfficeMember extends Model
{
    use HasUuids;

    protected $guarded = [];

    public function session()
    {
        return $this->belongsTo(OfficeSession::class, 'office_session_id');
    }

    protected function casts(): array
    {
        return ['can_edit' => 'boolean', 'expires_at' => 'datetime', 'revoked_at' => 'datetime', 'disconnected_at' => 'datetime'];
    }
}
