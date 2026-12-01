<?php

namespace App\Http\Controllers;

use App\Events\OfficeFileSaved;
use App\Models\OfficeMember;
use App\Models\OfficeSession;
use App\Services\OfficeActivity;
use App\Services\OfficeCollaboration;
use App\Services\OnlyOfficeToken;
use App\Services\UploadQuota;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class OfficeCollaborationController extends Controller
{
    public function callback(Request $request, OfficeSession $session, OnlyOfficeToken $tokens, OfficeCollaboration $office, UploadQuota $quota, OfficeActivity $activities)
    {
        $claims = $tokens->decode((string) ($request->input('token') ?: $request->bearerToken()));
        $data = $claims['payload'] ?? $claims;
        abort_unless(is_array($data) && is_string($data['key'] ?? null) && hash_equals($session->id, $data['key']) && is_int($data['status'] ?? null), 403);
        if ($session->closed_at) {
            return response()->json(['error' => 0]);
        }
        $file = $office->available($session);
        if ($data['status'] === 1) {
            // A replayed editor config must not reconnect a revoked/expired member.
            foreach ($data['users'] ?? [] as $actor) {
                if (! is_string($actor) || ! str_starts_with($actor, 'member-')) {
                    continue;
                }
                $member = OfficeMember::where('office_session_id', $session->id)->find(substr($actor, 7));
                if ($member && ! $office->valid($member)) {
                    $office->disconnect($member, true);
                }
            }
        }
        if (! in_array($data['status'], [2, 6], true)) {
            return response()->json(['error' => 0]);
        }
        abort_unless($session->has_editors, 403);
        $parts = is_string($data['url'] ?? null) ? parse_url($data['url']) : false;
        $path = $parts['path'] ?? '';
        $prefix = rtrim(parse_url(config('onlyoffice.public_url'), PHP_URL_PATH) ?: '', '/');
        if ($prefix && str_starts_with($path, $prefix.'/')) {
            $path = substr($path, strlen($prefix));
        }
        abort_unless(str_starts_with($path, '/cache/files/') && ! preg_match('/[\\\\]|\.\.|%2e|%2f|%5c/i', $path), 403);
        $url = rtrim(config('onlyoffice.internal_url'), '/').$path.(isset($parts['query']) ? '?'.$parts['query'] : '');
        $temporary = tempnam(storage_path('app'), 'office-collab-');
        if ($temporary === false) {
            throw new RuntimeException('Không tạo được file tạm.');
        }
        $backup = null;
        $replacement = null;
        $canonical = null;
        $savedHash = null;
        $committed = false;
        try {
            Http::timeout(90)->connectTimeout(10)->withOptions(['sink' => $temporary, 'allow_redirects' => false,
                'progress' => function ($total, $downloaded) {
                    if (max($total, $downloaded) > config('onlyoffice.max_file_size')) {
                        throw new RuntimeException('File vượt giới hạn kích thước.');
                    }
                },
            ])->get($url)->throw();
            $size = filesize($temporary);
            if (! $size || $size > config('onlyoffice.max_file_size')) {
                throw new RuntimeException('Kích thước file không hợp lệ.');
            }
            $activity = DB::transaction(function () use ($session, $file, $office, $quota, $activities, $temporary, $size, $data, &$backup, &$replacement, &$canonical, &$savedHash) {
                $quota->lock($file->user_id);
                $file = $office->file($session, true);
                $current = OfficeSession::lockForUpdate()->findOrFail($session->id);
                if ($current->closed_at || $file->office_key !== $current->id) {
                    return null;
                }
                $office->available($current);
                $filePath = Storage::disk($office->disk($file))->path($file->file_path);
                $hash = hash_file('sha256', $temporary);
                $eventKey = $activities->eventKey($data, $hash);
                if ($activities->query($session->scope, $session->file_id)->where('event_key', $eventKey)->exists()) {
                    return null;
                }
                if (! hash_equals($current->source_hash, hash_file('sha256', $filePath))) {
                    throw new RuntimeException('File đã thay đổi bên ngoài phiên cộng tác.');
                }
                $quota->assertFits($file->user_id, $size, (int) $file->file_size);
                $activity = null;
                if ($hash !== $current->source_hash) {
                    $canonical = $filePath;
                    $savedHash = $hash;
                    $backup = $filePath.'.office-backup-'.Str::uuid();
                    $replacement = $filePath.'.office-new-'.Str::uuid();
                    if (! copy($filePath, $backup) || ! copy($temporary, $replacement)) {
                        throw new RuntimeException('Không chuẩn bị được bản lưu tài liệu.');
                    }
                    $activity = $activities->record($session->scope, $session->file_id, $data, $hash, $size);
                }
                $current->source_hash = $hash;
                $file->file_size = $size;
                // Force-save keeps the room intact. Only a final save ends the generation.
                if ($data['status'] === 2) {
                    $current->closed_at = now();
                    $file->office_key = (string) Str::uuid();
                }
                $current->save();
                $file->save();
                if ($replacement && ! rename($replacement, $filePath)) {
                    throw new RuntimeException('Không lưu được tài liệu.');
                }

                return $activity;
            });
            $committed = true;
            if ($activity) {
                try {
                    event(new OfficeFileSaved($session->scope, $session->file_id, $activity->id));
                } catch (Throwable $error) {
                    logger()->warning('Office notification delivery failed.', ['activity_id' => $activity->id]);
                }
            }

            return response()->json(['error' => 0]);
        } catch (Throwable $error) {
            logger()->error('Office collaboration save failed.', ['session' => $session->id, 'exception' => get_class($error), 'file' => basename($error->getFile()), 'line' => $error->getLine()]);

            return response()->json(['error' => 1]);
        } finally {
            if (! $committed && $backup && is_file($backup) && $canonical && is_file($canonical) && hash_file('sha256', $canonical) === $savedHash && ! rename($backup, $canonical)) {
                logger()->error('Original document retained in backup.', ['backup' => basename($backup)]);
                $backup = null;
            }
            foreach ([$temporary, $backup, $replacement] as $path) {
                if ($path && is_file($path)) {
                    unlink($path);
                }
            }
        }
    }
}
