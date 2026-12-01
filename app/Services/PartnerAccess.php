<?php

namespace App\Services;

use App\Models\PartnerGrant;
use App\Models\PartnerShare;
use App\Models\Upload;
use App\Models\UserUpload;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class PartnerAccess
{
    public function file(PartnerShare $share, bool $lock = false): Upload|UserUpload
    {
        $model = $share->scope === 'personal' ? UserUpload::class : Upload::class;

        return ($lock ? $model::lockForUpdate() : $model::query())->findOrFail($share->file_id);
    }

    public function disk(Upload|UserUpload $file): string
    {
        return $file instanceof Upload && $file->view_only ? 'local' : 'public';
    }

    public function available(PartnerShare $share): Upload|UserUpload
    {
        abort_if($share->revoked_at || $share->expires_at->isPast(), 410, 'Link chia sẻ đã hết hạn hoặc bị thu hồi.');
        $file = $this->file($share);
        abort_if($file->expired_at?->isPast(), 410, 'File đã hết hạn lưu trữ.');
        abort_unless(Storage::disk($this->disk($file))->exists($file->file_path), 404);

        return $file;
    }

    public function grant(PartnerShare $share, PartnerGrant $grant): Upload|UserUpload
    {
        $file = $this->available($share);
        abort_unless($grant->partner_share_id === $share->id && $grant->revision === $share->revision && ! $grant->revoked_at && $grant->expires_at->isFuture(), 403, 'Quyền truy cập đã hết hiệu lực.');

        return $file;
    }

    public function session(Request $request, PartnerShare $share): ?PartnerGrant
    {
        $saved = $request->session()->get('partner_grants.'.$share->id);
        if (! is_array($saved) || ! isset($saved['id'], $saved['secret'])) {
            return null;
        }
        $grant = PartnerGrant::find($saved['id']);
        if (! $grant || $grant->partner_share_id !== $share->id || ! hash_equals($grant->secret_hash, hash('sha256', $saved['secret'])) || $grant->revision !== $share->revision || $grant->revoked_at || $grant->expires_at->isPast()) {
            return null;
        }

        return $grant;
    }

    public function requireSession(Request $request, PartnerShare $share): PartnerGrant
    {
        $this->available($share);
        $grant = $this->session($request, $share);
        abort_unless($grant, 403, 'Vui lòng đăng nhập lại bằng thông tin của link chia sẻ.');

        return $grant;
    }
}
