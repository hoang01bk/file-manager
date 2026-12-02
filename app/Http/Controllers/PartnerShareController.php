<?php

namespace App\Http\Controllers;

use App\Models\PartnerShare;
use App\Models\Upload;
use App\Models\UserUpload;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class PartnerShareController extends Controller
{
    public function index(Request $request, string $scope, int $id)
    {
        $file = $this->owned($request, $scope, $id);

        return response()->json([
            'shares' => $file->partnerShares()->latest()->get()->map(fn ($share) => $this->present($share)),
        ]);
    }

    public function store(Request $request, string $scope, int $id)
    {
        $share = DB::transaction(function () use ($request, $scope, $id) {
            $file = $this->owned($request, $scope, $id, true);
            $data = $this->data($request, $file);
            if (! $file->partner_protected) {
                $file->partner_protected = true;
                $file->partner_write_version++;
                $file->office_key = (string) Str::uuid();
                $file->save();
            }

            return PartnerShare::create(['owner_id' => $request->user()->id, 'scope' => $scope, 'file_id' => $id,
                'username' => $data['username'], 'password_hash' => Hash::make($data['password']), 'can_edit' => $data['can_edit'],
                'allow_download' => $data['allow_download'], 'expires_at' => $data['expires_at']]);
        });

        return response()->json($this->present($share), 201);
    }

    public function update(Request $request, string $scope, int $id, string $shareId)
    {
        $share = DB::transaction(function () use ($request, $scope, $id, $shareId) {
            $file = $this->owned($request, $scope, $id, true);
            $share = $file->partnerShares()->lockForUpdate()->findOrFail($shareId);
            $data = $this->data($request, $file, true);
            $share->fill(array_intersect_key($data, array_flip(['username', 'can_edit', 'allow_download', 'expires_at'])));
            if (! empty($data['password'])) {
                $share->password_hash = Hash::make($data['password']);
            }
            $share->revision++;
            $share->save();

            return $share;
        });

        app(\App\Services\OfficeCollaboration::class)->disconnectShare($share->id);
        return response()->json($this->present($share));
    }

    public function revoke(Request $request, string $scope, int $id, string $shareId)
    {
        DB::transaction(function () use ($request, $scope, $id, $shareId) {
            $file = $this->owned($request, $scope, $id, true);
            $share = $file->partnerShares()->lockForUpdate()->findOrFail($shareId);
            $share->revoked_at = now();
            $share->revision++;
            $share->save();
        });

        app(\App\Services\OfficeCollaboration::class)->disconnectShare($shareId);
        return response()->noContent();
    }

    private function owned(Request $request, string $scope, int $id, bool $lock = false)
    {
        abort_unless($request->user()->canCreatePartnerShares(), 403, 'Bạn không có quyền quản lý link chia sẻ đối tác.');
        $model = $scope === 'personal' ? UserUpload::class : Upload::class;
        $file = ($lock ? $model::lockForUpdate() : $model::query())->findOrFail($id);
        abort_unless($file->user_id !== null && (int) $file->user_id === $request->user()->id, 403);

        return $file;
    }

    private function data(Request $request, $file, bool $updating = false): array
    {
        abort_if($file->expired_at?->isPast(), 410, 'File đã hết hạn.');
        abort_unless(Storage::disk($file instanceof Upload && $file->view_only ? 'local' : 'public')->exists($file->file_path), 404);
        $data = $request->validate([
            'username' => ['required', 'string', 'max:80', 'regex:/^[a-zA-Z0-9._@-]{3,80}$/'],
            'password' => [$updating ? 'nullable' : 'required', 'string', 'min:8', 'max:72', function ($attribute, $value, $fail) {
                if (strlen($value) > 72) {
                    $fail('Mật khẩu không được vượt quá 72 byte.');
                }
            }],
            'can_edit' => ['required', 'boolean'], 'allow_download' => ['required', 'boolean'],
            'expires_at' => ['required', 'date', 'after:now'],
        ]);
        if ($data['can_edit'] && ! preg_match('/\.(docx|xlsx|pptx)$/i', $file->file_name)) {
            throw ValidationException::withMessages(['can_edit' => 'Chỉnh sửa trực tuyến hỗ trợ DOCX, XLSX và PPTX.']);
        }
        if ($file->expired_at && Carbon::parse($data['expires_at'])->gt($file->expired_at)) {
            throw ValidationException::withMessages(['expires_at' => 'Link chia sẻ không được hết hạn muộn hơn file gốc.']);
        }

        // PostgreSQL timestamps do not retain the ISO offset sent by the browser.
        $data['expires_at'] = Carbon::parse($data['expires_at'])->setTimezone(config('app.timezone'));

        return $data;
    }

    private function present(PartnerShare $share): array
    {
        return ['id' => $share->id, 'username' => $share->username, 'can_edit' => $share->can_edit, 'allow_download' => $share->allow_download,
            'expires_at' => $share->expires_at->toIso8601String(), 'revoked_at' => $share->revoked_at?->toIso8601String(),
            'url' => config('partner_share.url').'/s/'.$share->id];
    }
}
