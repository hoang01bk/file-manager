<?php

namespace App\Http\Controllers;

use App\Models\Upload;
use App\Models\UserUpload;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class StorageFileController extends Controller
{
    public function __invoke(Request $request, string $path)
    {
        abort_if(str_contains($path, '..') || str_contains($path, '\\') || str_contains($path, "\0"), 404);
        $file = Upload::where('file_path', $path)->where('view_only', false)->first() ?? UserUpload::where('file_path', $path)->first();
        abort_unless($file, 404);
        if ($file instanceof UserUpload || $file->partner_protected) {
            abort_unless($request->user() && $file->canEditOffice($request->user()->id), 403);
        }
        abort_unless(Storage::disk('public')->exists($path), 404);

        return response()->file(Storage::disk('public')->path($path), ['Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff'])->setPrivate();
    }
}
