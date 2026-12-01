<?php

namespace App\Http\Controllers;

use App\Events\OfficeFileSaved;
use App\Models\Upload;
use App\Models\UserUpload;
use App\Services\OfficeActivity;
use App\Services\OnlyOfficeToken;
use App\Services\UploadQuota;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Inertia\Inertia;
use RuntimeException;
use Throwable;

class OnlyOfficeController extends Controller
{
    public function thumbnail(Request $request, string $scope, int $id, OnlyOfficeToken $tokens)
    {
        $file = $this->file($scope, $id);
        if ($scope === 'personal') {
            abort_unless($file->canEditOffice($request->user()?->id), 403);
        }
        $this->assertAvailable($file);
        $extension = strtolower(pathinfo($file->file_name, PATHINFO_EXTENSION));
        abort_if($file->partner_protected && (!$request->user() || !$file->canEditOffice($request->user()->id)), 403);
        abort_unless(in_array($extension, ['doc', 'docx', 'odt', 'xls', 'xlsx', 'ods', 'csv', 'ppt', 'pptx', 'odp', 'pdf'], true), 415);
        $disk = Storage::disk($this->disk($file));
        abort_if($disk->size($file->file_path) > config('onlyoffice.max_file_size'), 413);
        $revision = $this->thumbnailRevision($file);
        $cacheKey = 'file-thumbnail-v1-'.$scope.'-'.$id.'-'.$revision;
        $image = Cache::get($cacheKey);
        if (! is_string($image)) {
            $parameters = ['scope' => $scope, 'id' => $id, 'revision' => $revision];
            if ($scope === 'personal') {
                $parameters['viewer'] = $request->user()->id;
            }
            $payload = [
                'async' => true,
                'filetype' => $extension,
                'key' => hash('sha256', $cacheKey),
                'outputtype' => 'jpg',
                'thumbnail' => ['aspect' => 1, 'first' => true, 'width' => 480, 'height' => 320],
                'url' => $this->storageUrl('file-thumbnail.source', $parameters, now()->addMinutes(5)),
            ];
            $payload['token'] = $tokens->encode($payload);
            $result = Http::acceptJson()->connectTimeout(3)->timeout(10)
                ->post(rtrim(config('onlyoffice.internal_url'), '/').'/converter', $payload)->throw()->json();
            abort_if(! is_array($result) || ! empty($result['error']), 502);
            if (empty($result['endConvert'])) {
                // Async conversion frees PHP workers to serve the signed source URL.
                return response('', 202, ['Retry-After' => '2', 'Cache-Control' => 'no-store']);
            }
            $converted = Http::connectTimeout(3)->timeout(10)->withOptions(['allow_redirects' => false])
                ->get($this->downloadUrl($result['fileUrl'] ?? null))->throw()->body();
            abort_if(strlen($converted) > 1024 * 1024 || (@getimagesizefromstring($converted)['mime'] ?? null) !== 'image/jpeg', 502);
            $image = base64_encode($converted);
            Cache::put($cacheKey, $image, now()->addMinutes(30));
        }

        return response(base64_decode($image), 200, ['Content-Type' => 'image/jpeg', 'Cache-Control' => 'private, no-store']);
    }

    public function thumbnailSource(Request $request, string $scope, int $id)
    {
        $file = $this->file($scope, $id);
        $this->assertAvailable($file);
        if ($scope === 'personal') {
            $viewer = (string) $request->query('viewer');
            abort_unless(ctype_digit($viewer) && (int) $viewer > 0 && $file->canEditOffice((int) $viewer), 403);
        }
        abort_unless(hash_equals($this->thumbnailRevision($file), (string) $request->query('revision')), 403);

        return response()->file(Storage::disk($this->disk($file))->path($file->file_path), ['Cache-Control' => 'no-store'])->setPrivate();
    }

    private function thumbnailRevision(Upload|UserUpload $file): string
    {
        $disk = Storage::disk($this->disk($file));

        return hash('sha256', implode('|', [$file->file_path, $file->updated_at, $file->office_key, $disk->lastModified($file->file_path), $disk->size($file->file_path)]));
    }

    public function loginToEdit(Request $request, int $id)
    {
        $file = $this->file('shared', $id);
        $this->assertAvailable($file);
        abort_unless(in_array(strtolower(pathinfo($file->file_name, PATHINFO_EXTENSION)), ['docx', 'xlsx', 'pptx'], true), 415);
        if (! $request->user()) {
            // Remember this fixed local endpoint, not a user-provided redirect URL.
            $request->session()->put('url.intended', route('office.login', ['id' => $id], absolute: false));

            return redirect()->route('login');
        }

        return redirect()->route('office.show', [
            'scope' => 'shared', 'id' => $id,
            ...($file->canEditOffice($request->user()->id) ? ['edit' => 1] : []),
        ]);
    }

    public function show(Request $request, string $scope, int $id, OnlyOfficeToken $tokens)
    {
        $file = $this->file($scope, $id);
        $canEdit = $file->canEditOffice($request->user()?->id);
        if ($scope === 'personal') {
            abort_unless($canEdit, 403);
        }
        $this->assertAvailable($file);
        $editing = $request->boolean('edit');
        abort_if($file->partner_protected && (!$request->user() || !$canEdit), 403);
        abort_if($editing && ! $canEdit, 403, 'File này không cho phép bạn chỉnh sửa.');
        $extension = strtolower(pathinfo($file->file_name, PATHINFO_EXTENSION));
        abort_unless(in_array($extension, ['docx', 'xlsx', 'pptx'], true), 415, 'Chỉ hỗ trợ DOCX, XLSX và PPTX.');
        abort_if(Storage::disk($this->disk($file))->size($file->file_path) > config('onlyoffice.max_file_size'), 413, 'File vượt quá giới hạn 100 MB.');

        // A stable key shares one editing session; a final save rotates it.
        $key = DB::transaction(function () use ($scope, $id) {
            $file = $this->file($scope, $id, true);
            if (! $file->office_key) {
                $file->office_key = (string) Str::uuid();
                $file->save();
            }

            return $file->office_key;
        });
        $expires = now()->addHours(config('onlyoffice.session_hours'));
        if ($file->expired_at && $file->expired_at->lt($expires)) {
            $expires = $file->expired_at;
        }
        $parameters = ['scope' => $scope, 'id' => $id, 'key' => $key, 'partner_version' => (int) $file->partner_write_version];
        $collaboration = null;
        if ($file->partner_protected) {
            [$collaboration, $member] = app(\App\Services\OfficeCollaboration::class)->join($scope, $id, $editing, $expires, user: $request->user());
            $key = $collaboration->id;
            $parameters['key'] = $key;
            $parameters['member'] = $member->id;
        }
        $download = $canEdit || ! $file->view_only;
        $config = [
            'documentType' => match ($extension) { 'xlsx' => 'cell', 'pptx' => 'slide', default => 'word' },
            'type' => 'desktop',
            'width' => '100%',
            'height' => '100%',
            'document' => [
                'fileType' => $extension,
                'key' => $key,
                'title' => $file->file_name,
                'url' => $this->storageUrl('office.content', $parameters + ($scope === 'personal' ? ['viewer' => $request->user()?->id ?? 'guest'] : []), $expires),
                'permissions' => ['edit' => $editing, 'download' => $download, 'print' => $download, 'copy' => $download],
            ],
            'editorConfig' => [
                'mode' => $editing ? 'edit' : 'view',
                'lang' => 'vi',
                'user' => ['id' => $request->user() ? (string) $request->user()->id : 'guest-'.hash_hmac('sha256', $request->session()->getId(), config('app.key')), 'name' => $request->user()?->name ?? 'Khách'],
                'callbackUrl' => $this->storageUrl('office.callback', $parameters + ['editor' => $editing ? ($request->user()?->id ?? 'guest') : 0], $expires),
                'customization' => ['forcesave' => true, 'autosave' => true],
            ],
        ];
        if ($collaboration) {
            $config['editorConfig']['user']['id'] = 'member-'.$member->id;
            $config['editorConfig']['callbackUrl'] = app(\App\Services\OfficeCollaboration::class)->callbackUrl($collaboration);
            $config['editorConfig']['coEditing'] = ['mode' => 'fast', 'change' => false];
        }
        $config['token'] = $tokens->encode($config + ($collaboration ? ['exp' => $member->expires_at->timestamp] : []));

        return Inertia::render('OfficeEditor', [
            'fileName' => $file->file_name,
            'editorConfig' => $config,
            'scriptUrl' => rtrim(config('onlyoffice.public_url'), '/').'/web-apps/apps/api/documents/api.js',
            'backUrl' => ($scope === 'personal' && $request->user() ? '/my-files' : '/')
                .($file->folder_id && ($scope === 'shared' || (int) $file->user_id === $request->user()?->id) ? '?folder='.$file->folder_id : ''),
            'editing' => $editing,
            'editUrl' => $canEdit && ! $editing ? route('office.show', ['scope' => $scope, 'id' => $id, 'edit' => 1], absolute: false) : null,
            'loginEditUrl' => $scope === 'shared' && ! $request->user() && $file->allowsAnyAccountToEdit()
                ? route('office.login', ['id' => $id], absolute: false) : null,
            'expiresAt' => $expires->toIso8601String(),
            'activityConfig' => [
                'scope' => $scope, 'fileId' => $id,
                'cursor' => (int) app(OfficeActivity::class)->query($scope, $id)->max('id'),
                'key' => config('broadcasting.connections.reverb.key'),
            ],
        ]);
    }

    public function content(Request $request, string $scope, int $id)
    {
        $file = $this->file($scope, $id);
        $this->assertAvailable($file);
        abort_unless($file->office_key && hash_equals($file->office_key, (string) $request->query('key')), 403);
        if ($file->partner_protected) {
            $member = \App\Models\OfficeMember::where('office_session_id', $file->office_key)->find((string) $request->query('member'));
            abort_unless($member && app(\App\Services\OfficeCollaboration::class)->valid($member), 403);
        }
        if ($scope === 'personal') {
            $viewer = (string) $request->query('viewer');
            $allowed = $viewer === 'guest'
                ? $file->canEditOffice(null)
                : ctype_digit($viewer) && (int) $viewer > 0 && $file->canEditOffice((int) $viewer);
            abort_unless($allowed, 403);
        }

        return response()->file(Storage::disk($this->disk($file))->path($file->file_path), ['Cache-Control' => 'no-store'])->setPrivate();
    }

    public function callback(Request $request, string $scope, int $id, OnlyOfficeToken $tokens, UploadQuota $quota, OfficeActivity $activities)
    {
        // Use only signed JWT claims, never the unauthenticated request fields.
        $claims = $tokens->decode((string) ($request->input('token') ?: $request->bearerToken()));
        $data = $claims['payload'] ?? $claims;
        abort_unless(is_array($data) && isset($data['key'], $data['status']), 403);
        abort_unless(is_string($data['key']) && hash_equals((string) $request->query('key'), $data['key']), 403);
        if (! in_array($data['status'], [2, 6], true)) {
            if (in_array($data['status'], [3, 7], true)) {
                logger()->warning('ONLYOFFICE reported a save error.', ['scope' => $scope, 'id' => $id, 'status' => $data['status']]);
            }

            return response()->json(['error' => 0]);
        }
        $file = $this->file($scope, $id);
        $this->assertAvailable($file);
        $this->assertEditor($request, $file);
        if ((int) $request->query('partner_version', 0) !== (int) $file->partner_write_version) return response()->json(['error' => 1]);
        if ($file->office_key !== $data['key']) {
            return response()->json(['error' => 0]); // A retried callback from an already finalized session.
        }

        $temporary = null;
        try {
            $url = $this->downloadUrl($data['url'] ?? '');
            $temporary = tempnam(storage_path('app'), 'office-');
            if ($temporary === false) {
                throw new RuntimeException('Cannot create temporary document.');
            }
            $response = Http::timeout(90)->connectTimeout(10)->withOptions([
                'allow_redirects' => false,
                'sink' => $temporary,
                'progress' => function ($total, $downloaded) {
                    if (max($total, $downloaded) > config('onlyoffice.max_file_size')) {
                        throw new RuntimeException('Document exceeds the configured size limit.');
                    }
                },
            ])->get($url)->throw();
            if (! $response->successful()) {
                throw new RuntimeException('Document download did not succeed.');
            }
            if (! filesize($temporary) || filesize($temporary) > config('onlyoffice.max_file_size')) {
                throw new RuntimeException('Invalid document size.');
            }

            $activity = DB::transaction(function () use ($request, $scope, $id, $data, $temporary, $quota, $file, $activities) {
                $quota->lock($file->user_id);
                $file = $this->file($scope, $id, true);
                $this->assertAvailable($file);
                $this->assertEditor($request, $file);
                if ((int) $request->query('partner_version', 0) !== (int) $file->partner_write_version) throw new RuntimeException('File đã được cập nhật từ phiên chia sẻ khác. Hãy mở lại tài liệu.');
                if ($file->office_key !== $data['key']) {
                    return;
                }
                $quota->assertFits($file->user_id, filesize($temporary), (int) ($file->file_size ?? 0));
                $path = Storage::disk($this->disk($file))->path($file->file_path);
                $hash = hash_file('sha256', $temporary);
                if ($activities->query($scope, $id)->where('event_key', $activities->eventKey($data, $hash))->exists()) {
                    return;
                }
                $activity = hash_file('sha256', $path) !== $hash
                    ? $activities->record($scope, $id, $data, $hash, filesize($temporary)) : null;
                // Filesystem::replace writes to a sibling temporary file and renames atomically.
                app('files')->replace(Storage::disk($this->disk($file))->path($file->file_path), file_get_contents($temporary));
                $file->file_size = filesize($temporary);
                if ($data['status'] === 2) {
                    $file->office_key = (string) Str::uuid();
                }
                $file->save();

                return $activity;
            });

            // Broadcasting happens after commit. A websocket outage must not turn a successful save into a failed save.
            if ($activity) {
                try {
                    event(new OfficeFileSaved($scope, $id, $activity->id));
                } catch (Throwable) {
                    logger()->warning('Office notification delivery failed; activity remains available.', ['activity_id' => $activity->id]);
                }
            }

            return response()->json(['error' => 0]);
        } catch (Throwable $exception) {
            // Do not log URLs/tokens, which grant access to document contents.
            logger()->error('ONLYOFFICE save failed.', ['scope' => $scope, 'id' => $id, 'exception' => get_class($exception), 'file' => basename($exception->getFile()), 'line' => $exception->getLine()]);

            return response()->json(['error' => 1], 500);
        } finally {
            if ($temporary && is_file($temporary)) {
                unlink($temporary);
            }
        }
    }

    private function file(string $scope, int $id, bool $lock = false): Upload|UserUpload
    {
        abort_unless(in_array($scope, ['shared', 'personal'], true), 404);
        $query = $scope === 'shared' ? Upload::query() : UserUpload::query();

        return ($lock ? $query->lockForUpdate() : $query)->findOrFail($id);
    }

    private function assertAvailable(Upload|UserUpload $file): void
    {
        abort_if($file->expired_at && $file->expired_at->isPast(), 410, 'File đã hết hạn.');
        abort_unless(Storage::disk($this->disk($file))->exists($file->file_path), 404);
    }

    private function assertEditor(Request $request, Upload|UserUpload $file): void
    {
        // The signed callback URL carries the permission granted when the editor opened.
        $editor = (string) $request->query('editor');
        $allowed = $editor === 'guest'
            ? $file->canEditOffice(null)
            : ctype_digit($editor) && (int) $editor > 0 && $file->canEditOffice((int) $editor);
        abort_unless($allowed, 403);
    }

    private function disk(Upload|UserUpload $file): string
    {
        return $file instanceof Upload && $file->view_only ? 'local' : 'public';
    }

    private function storageUrl(string $route, array $parameters, $expires): string
    {
        return rtrim(config('onlyoffice.storage_url'), '/').URL::temporarySignedRoute($route, $expires, $parameters, absolute: false);
    }

    private function downloadUrl(mixed $url): string
    {
        abort_unless(is_string($url) && filter_var($url, FILTER_VALIDATE_URL), 403);
        $parts = parse_url($url);
        $path = $parts['path'] ?? '';
        $publicPath = parse_url(config('onlyoffice.public_url'), PHP_URL_PATH) ?: '';
        if ($publicPath && str_starts_with($path, rtrim($publicPath, '/').'/')) {
            $path = substr($path, strlen(rtrim($publicPath, '/')));
        }
        // Fetch from the configured server only. Never follow callback URLs to arbitrary hosts.
        abort_unless(str_starts_with($path, '/cache/files/') && ! preg_match('/[\\\\]|\.\.|%2e|%2f|%5c/i', $path), 403);

        return rtrim(config('onlyoffice.internal_url'), '/').$path.(isset($parts['query']) ? '?'.$parts['query'] : '');
    }
}
