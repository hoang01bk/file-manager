<?php

namespace App\Services;

use App\Models\OfficeMember;
use App\Models\OfficeSession;
use App\Models\PartnerGrant;
use App\Models\PartnerShare;
use App\Models\Upload;
use App\Models\User;
use App\Models\UserUpload;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use RuntimeException;
use Throwable;

class OfficeCollaboration
{
    public function file(OfficeSession $session, bool $lock = false): Upload|UserUpload
    {
        $model = $session->scope === 'personal' ? UserUpload::class : Upload::class;

        return ($lock ? $model::lockForUpdate() : $model::query())->findOrFail($session->file_id);
    }

    public function disk(Upload|UserUpload $file): string
    {
        return $file instanceof Upload && $file->view_only ? 'local' : 'public';
    }

    public function available(OfficeSession $session): Upload|UserUpload
    {
        $file = $this->file($session);
        abort_if($session->closed_at || $file->office_key !== $session->id, 410);
        abort_if($file->expired_at?->isPast(), 410);
        abort_unless(Storage::disk($this->disk($file))->exists($file->file_path), 404);

        return $file;
    }

    public function join(string $scope, int $id, bool $editing, $expires, ?User $user = null, ?PartnerGrant $grant = null): array
    {
        return DB::transaction(function () use ($scope, $id, $editing, $expires, $user, $grant) {
            $model = $scope === 'personal' ? UserUpload::class : Upload::class;
            $file = $model::lockForUpdate()->findOrFail($id);
            abort_if($file->expired_at?->isPast(), 410);
            if ($grant) {
                $share = PartnerShare::lockForUpdate()->findOrFail($grant->partner_share_id);
                $grant = PartnerGrant::lockForUpdate()->findOrFail($grant->id);
                app(PartnerAccess::class)->grant($share, $grant);
                abort_unless($share->scope === $scope && (int) $share->file_id === $id && (! $editing || $share->can_edit), 403);
            } else {
                abort_unless($user && $file->canEditOffice($user->id), 403);
            }
            $hash = hash_file('sha256', Storage::disk($this->disk($file))->path($file->file_path));
            $session = $file->office_key ? OfficeSession::lockForUpdate()->find($file->office_key) : null;
            if ($session && ! $session->closed_at && $session->source_hash !== $hash) {
                $session->closed_at = now();
                $session->save();
                $session = null;
            }
            if (! $session || $session->closed_at) {
                $session = OfficeSession::create(['scope' => $scope, 'file_id' => $id, 'source_hash' => $hash]);
                $file->office_key = $session->id;
                $file->partner_write_version++;
                $file->save();
            }
            if ($editing && ! $session->has_editors) {
                $session->has_editors = true;
                $session->save();
            }
            $member = $grant ? OfficeMember::where('office_session_id', $session->id)->where('partner_grant_id', $grant->id)->whereNull('revoked_at')->first() : null;
            $member ??= OfficeMember::create(['office_session_id' => $session->id, 'user_id' => $user?->id, 'partner_grant_id' => $grant?->id,
                'actor_name' => $user?->name ?? 'Đối tác: '.$share->username, 'can_edit' => $editing, 'expires_at' => $expires]);
            if ($grant) {
                $grant->office_key = $session->id;
                $grant->save();
            }

            return [$session, $member];
        });
    }

    public function callbackUrl(OfficeSession $session): string
    {
        // A session capability plus the document server's JWT, independent of browser expiry.
        return rtrim(config('onlyoffice.storage_url'), '/').URL::signedRoute('office.collaboration.callback', ['session' => $session->id], absolute: false);
    }

    public function valid(OfficeMember $member): bool
    {
        if ($member->revoked_at || $member->expires_at->isPast()) {
            return false;
        }
        $session = OfficeSession::find($member->office_session_id);
        if (! $session || $session->closed_at) {
            return false;
        }
        $file = ($session->scope === 'personal' ? UserUpload::query() : Upload::query())->find($session->file_id);
        if (! $file || $file->office_key !== $session->id || $file->expired_at?->isPast()) {
            return false;
        }
        if ($member->partner_grant_id) {
            $grant = PartnerGrant::find($member->partner_grant_id);
            $share = $grant ? PartnerShare::find($grant->partner_share_id) : null;

            return $share && ! $share->revoked_at && $share->expires_at->isFuture() && ! $grant->revoked_at && $grant->expires_at->isFuture()
                && $grant->revision === $share->revision && (! $member->can_edit || $share->can_edit);
        }

        return $member->user_id && $file->canEditOffice($member->user_id);
    }

    public function disconnect(OfficeMember $member, bool $recheck = false): void
    {
        if (! $member->revoked_at) {
            $member->revoked_at = now();
            $member->save();
        }
        if ($member->disconnected_at && ! $recheck) {
            return;
        }
        $payload = ['c' => 'drop', 'key' => $member->office_session_id, 'users' => ['member-'.$member->id]];
        $payload['token'] = app(OnlyOfficeToken::class)->encode($payload);
        try {
            $result = Http::timeout(5)->connectTimeout(2)->post(rtrim(config('onlyoffice.internal_url'), '/').'/coauthoring/CommandService.ashx', $payload)->throw()->json();
            if (! is_array($result) || ! in_array($result['error'] ?? null, [0, 1], true)) {
                throw new RuntimeException('ONLYOFFICE did not confirm disconnect.');
            }
            $member->disconnected_at = now();
            $member->save();
        } catch (Throwable $error) {
            // A scheduled sweep retries failed disconnects. Never log bearer tokens or URLs.
            logger()->warning('ONLYOFFICE disconnect will be retried.', ['member' => $member->id, 'exception' => get_class($error)]);
        }
    }

    public function disconnectGrant(string $grantId): void
    {
        OfficeMember::where('partner_grant_id', $grantId)->whereNull('disconnected_at')->each(fn ($member) => $this->disconnect($member));
    }

    public function disconnectShare(string $shareId): void
    {
        PartnerGrant::where('partner_share_id', $shareId)->each(fn ($grant) => $this->disconnectGrant($grant->id));
    }

    public function sweep(): void
    {
        OfficeMember::whereNull('disconnected_at')->chunkById(100, function ($members) {
            foreach ($members as $member) {
                if (! $this->valid($member)) {
                    $this->disconnect($member);
                }
            }
        });
    }
}
