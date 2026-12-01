<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class PartnerShare extends Model
{
    use HasUuids;

    protected $guarded = [];

    protected $hidden = ['password_hash'];

    protected function casts(): array
    {
        return ['can_edit' => 'boolean', 'allow_download' => 'boolean', 'expires_at' => 'datetime', 'revoked_at' => 'datetime', 'revision' => 'integer'];
    }
}
