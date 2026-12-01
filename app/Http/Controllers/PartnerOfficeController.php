<?php

namespace App\Http\Controllers;

use App\Models\PartnerGrant;
use App\Models\PartnerShare;
use App\Services\OfficeCollaboration;
use App\Services\OnlyOfficeToken;
use App\Services\PartnerAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Inertia\Inertia;

class PartnerOfficeController extends Controller
{
    public function show(Request $request, PartnerShare $share, PartnerAccess $access, OnlyOfficeToken $tokens)
    {
        $grant = $access->requireSession($request, $share);
        $file = $access->available($share);
        $extension = strtolower(pathinfo($file->file_name, PATHINFO_EXTENSION));
        abort_unless(in_array($extension, ['docx', 'xlsx', 'pptx'], true), 415);
        abort_if(Storage::disk($access->disk($file))->size($file->file_path) > config('onlyoffice.max_file_size'), 413);
        [$session, $member] = app(OfficeCollaboration::class)->join($share->scope, $file->id, $share->can_edit, $grant->expires_at, grant: $grant);
        $grant->refresh();
        $params = ['share' => $share->id, 'grant' => $grant->id, 'key' => $session->id];
        $url = fn ($route) => rtrim(config('onlyoffice.storage_url'), '/').URL::temporarySignedRoute($route, $grant->expires_at, $params, absolute: false);
        $editing = $share->can_edit;
        $config = [
            'documentType' => match ($extension) {
                'xlsx' => 'cell', 'pptx' => 'slide', default => 'word'
            },
            'type' => 'desktop', 'width' => '100%', 'height' => '100%',
            'document' => ['fileType' => $extension, 'key' => $grant->office_key, 'title' => $file->file_name, 'url' => $url('partner.office.content'),
                'permissions' => ['edit' => $editing, 'download' => $share->allow_download, 'print' => $share->allow_download, 'copy' => $editing || $share->allow_download]],
            'editorConfig' => ['mode' => $editing ? 'edit' : 'view', 'lang' => 'vi', 'user' => ['id' => 'member-'.$member->id, 'name' => $share->username],
                'callbackUrl' => app(OfficeCollaboration::class)->callbackUrl($session), 'coEditing' => ['mode' => 'fast', 'change' => false], 'customization' => ['forcesave' => true, 'autosave' => true]],
        ];
        $config['token'] = $tokens->encode($config + ['exp' => $member->expires_at->timestamp]);

        return Inertia::render('OfficeEditor', ['fileName' => $file->file_name, 'editorConfig' => $config, 'scriptUrl' => '/onlyoffice/web-apps/apps/api/documents/api.js',
            'backUrl' => '/s/'.$share->id, 'partnerLogoutUrl' => '/s/'.$share->id.'/logout', 'editing' => $editing, 'editUrl' => null, 'loginEditUrl' => null, 'activityConfig' => null,
            'expiresAt' => $grant->expires_at->toIso8601String(), 'accessCheckUrl' => '/s/'.$share->id.'/status']);
    }

    public function content(Request $request, PartnerShare $share, PartnerGrant $grant, PartnerAccess $access)
    {
        $file = $access->grant($share, $grant);
        abort_unless($grant->office_key && hash_equals($grant->office_key, (string) $request->query('key')) && $file->office_key === $grant->office_key, 403);

        return response()->file(Storage::disk($access->disk($file))->path($file->file_path), ['Cache-Control' => 'private, no-store'])->setPrivate();
    }

    public function callback()
    {
        // Retired isolated sessions must be reopened into the common document room.
        abort(410);
    }
}
