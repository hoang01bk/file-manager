<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class PartnerGrant extends Model
{
    use HasUuids;

    protected $guarded = [];

    protected $hidden = ['secret_hash', 'source_hash', 'office_key'];

    protected function casts(): array
    {
        return ['expires_at' => 'datetime', 'revoked_at' => 'datetime', 'revision' => 'integer'];
    }
}
