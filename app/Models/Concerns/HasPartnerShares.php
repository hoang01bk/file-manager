<?php

namespace App\Models\Concerns;

use App\Models\PartnerShare;
use App\Models\Upload;

trait HasPartnerShares
{
    public function partnerShares()
    {
        return $this->hasMany(PartnerShare::class, 'file_id')->where('scope', $this instanceof Upload ? 'shared' : 'personal');
    }

    protected static function bootHasPartnerShares(): void
    {
        static::deleted(function ($file) {
            $file->partnerShares()->delete();
            \App\Models\OfficeSession::where('scope', $file instanceof Upload ? 'shared' : 'personal')->where('file_id', $file->id)->delete();
        });
    }

    public function scopeVisibleInternally($query, ?int $userId)
    {
        return $query->where(function ($query) use ($userId) {
            $query->where('partner_protected', false);
            if ($userId !== null) {
                $query->orWhere(fn ($query) => $query->where('user_id', $userId)->orWhere('all_users_can_edit', true)->orWhereHas('editors', fn ($editors) => $editors->where('users.id', $userId)));
            }
        });
    }
}
