<?php

namespace App\Http\Controllers;

use App\Models\PartnerGrant;
use App\Models\PartnerShare;
use App\Services\PartnerAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

class PartnerPortalController extends Controller
{
    public function home()
    {
        return Inertia::render('Partner/Unavailable', ['message' => 'Hãy mở đường dẫn chia sẻ được gửi cho bạn để truy cập tài liệu.']);
    }

    public function show(Request $request, PartnerShare $share, PartnerAccess $access)
    {
        $file = $access->available($share);
        $grant = $access->session($request, $share);
        if (! $grant) {
            return Inertia::render('Partner/Login', ['shareId' => $share->id]);
        }
        if (preg_match('/\.(docx|xlsx|pptx)$/i', $file->file_name)) {
            return redirect('/s/'.$share->id.'/editor');
        }

        return Inertia::render('Partner/File', ['shareId' => $share->id, 'fileName' => $file->file_name,
            'canEdit' => $share->can_edit, 'allowDownload' => $share->allow_download, 'expiresAt' => $share->expires_at->toIso8601String(),
            'office' => (bool) preg_match('/\.(docx|xlsx|pptx)$/i', $file->file_name)]);
    }

    public function login(Request $request, PartnerShare $share, PartnerAccess $access)
    {
        $access->available($share);
        $data = $request->validate(['username' => ['required', 'string', 'max:80'], 'password' => ['required', 'string', 'max:128']]);
        $key = 'partner-login:'.$share->id.':'.$request->ip();
        abort_if(RateLimiter::tooManyAttempts($key, 5), 429, 'Có quá nhiều lần thử. Vui lòng chờ một phút rồi thử lại.');
        $passwordValid = strlen($data['password']) <= 72 && Hash::check($data['password'], $share->password_hash);
        if (! hash_equals($share->username, $data['username']) || ! $passwordValid) {
            RateLimiter::hit($key, 60);
            throw ValidationException::withMessages(['credentials' => 'Username hoặc mật khẩu không đúng.']);
        }
        RateLimiter::clear($key);
        if ($old = $access->session($request, $share)) {
            $old->revoked_at = now();
            $old->save();
            app(\App\Services\OfficeCollaboration::class)->disconnectGrant($old->id);
        }
        $request->session()->regenerate();
        $secret = Str::random(64);
        $grant = PartnerGrant::create(['partner_share_id' => $share->id, 'secret_hash' => hash('sha256', $secret), 'revision' => $share->revision,
            'expires_at' => now()->addMinutes(config('partner_share.session_minutes'))->min($share->expires_at)]);
        $request->session()->put('partner_grants.'.$share->id, ['id' => $grant->id, 'secret' => $secret]);

        return response()->json(['authenticated' => true]);
    }

    public function logout(Request $request, PartnerShare $share, PartnerAccess $access)
    {
        if ($grant = $access->session($request, $share)) {
            $grant->revoked_at = now();
            $grant->save();
            app(\App\Services\OfficeCollaboration::class)->disconnectGrant($grant->id);
        }
        $request->session()->forget('partner_grants.'.$share->id);
        $request->session()->regenerate();

        return redirect('/s/'.$share->id);
    }

    public function status(Request $request, PartnerShare $share, PartnerAccess $access)
    {
        $access->requireSession($request, $share);

        return response()->noContent();
    }

    public function preview(Request $request, PartnerShare $share, PartnerAccess $access)
    {
        $access->requireSession($request, $share);
        $file = $access->available($share);
        $disk = Storage::disk($access->disk($file));
        $mime = $disk->mimeType($file->file_path);
        abort_unless(in_array($mime, ['application/pdf', 'image/jpeg', 'image/png', 'image/gif', 'image/webp', 'image/avif', 'image/bmp', 'image/x-icon', 'video/mp4', 'video/webm', 'video/quicktime', 'audio/mpeg', 'audio/ogg', 'audio/wav'], true), 415, 'Định dạng này chưa hỗ trợ xem trực tiếp.');

        return response()->file($disk->path($file->file_path), ['Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff', 'Content-Security-Policy' => 'sandbox'])->setPrivate();
    }

    public function download(Request $request, PartnerShare $share, PartnerAccess $access)
    {
        $access->requireSession($request, $share);
        abort_unless($share->allow_download, 403);
        $file = $access->available($share);

        return Storage::disk($access->disk($file))->download($file->file_path, $file->file_name, ['Cache-Control' => 'private, no-store']);
    }
}
