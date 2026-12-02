<?php

use App\Http\Controllers\ProfileController;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;
use App\Http\Controllers\FileController;
use App\Http\Controllers\PostController;
use App\Http\Controllers\UserPostController;
use App\Http\Controllers\MyFileController;
use App\Http\Controllers\OnlyOfficeController;
use App\Http\Controllers\FileEditorController;
use App\Http\Controllers\PdfMergeController;
use App\Http\Controllers\PdfExtractController;
use App\Http\Controllers\OfficeActivityController;
use App\Http\Controllers\FileFolderController;
use App\Http\Controllers\CreateOfficeFileController;
use App\Http\Controllers\PartnerShareController;
use App\Http\Controllers\PartnerPortalController;
use App\Http\Controllers\PartnerOfficeController;
use App\Http\Controllers\StorageFileController;

Route::get('/storage/{path}', StorageFileController::class)->where('path', '.*');
Route::post('/office-collaboration/{session}/callback', [\App\Http\Controllers\OfficeCollaborationController::class, 'callback'])
    ->whereUuid('session')->middleware('signed:relative')->name('office.collaboration.callback');
Route::middleware('auth')->prefix('partner-shares/{scope}/{id}')->whereIn('scope', ['shared', 'personal'])->whereNumber('id')->group(function () {
    Route::get('/', [PartnerShareController::class, 'index']);
    Route::post('/', [PartnerShareController::class, 'store']);
    Route::patch('/{shareId}', [PartnerShareController::class, 'update'])->whereUuid('shareId');
    Route::post('/{shareId}/revoke', [PartnerShareController::class, 'revoke'])->whereUuid('shareId');
});
Route::prefix('/s/{share}')->whereUuid('share')->name('partner.')->group(function () {
    Route::get('/', [PartnerPortalController::class, 'show'])->name('show');
    Route::post('/login', [PartnerPortalController::class, 'login']);
    Route::post('/logout', [PartnerPortalController::class, 'logout']);
    Route::get('/status', [PartnerPortalController::class, 'status']);
    Route::get('/preview', [PartnerPortalController::class, 'preview']);
    Route::get('/download', [PartnerPortalController::class, 'download']);
    Route::get('/editor', [PartnerOfficeController::class, 'show']);
});
Route::prefix('/partner-office/{share}/{grant}')->whereUuid('share')->whereUuid('grant')->middleware('signed:relative')->name('partner.office.')->group(function () {
    Route::get('/source', [PartnerOfficeController::class, 'content'])->name('content');
    Route::post('/callback', [PartnerOfficeController::class, 'callback'])->name('callback');
});
use App\Http\Controllers\WorkController;
use App\Http\Controllers\WorkNotificationController;

Route::middleware('auth')->prefix('work-notifications')->group(function () {
    Route::get('/', [WorkNotificationController::class, 'index']);
    Route::get('/count', [WorkNotificationController::class, 'count']);
    Route::patch('/read-all', [WorkNotificationController::class, 'readAll']);
    Route::patch('/{id}/read', [WorkNotificationController::class, 'read'])->whereNumber('id');
});

Route::middleware('auth')->prefix('work')->name('work.')->group(function () {
    Route::get('/', [WorkController::class, 'index'])->name('index');
    Route::get('/people', [WorkController::class, 'people']);
    Route::post('/projects', [WorkController::class, 'storeProject']);
    Route::patch('/projects/{id}', [WorkController::class, 'updateProject'])->whereNumber('id');
    Route::post('/projects/{projectId}/items', [WorkController::class, 'storeItem'])->whereNumber('projectId');
    Route::get('/items/{id}', [WorkController::class, 'showItem'])->whereNumber('id');
    Route::patch('/items/{id}', [WorkController::class, 'updateItem'])->whereNumber('id');
    Route::delete('/items/{id}', [WorkController::class, 'destroyItem'])->whereNumber('id');
    Route::post('/items/{id}/comments', [WorkController::class, 'comment'])->whereNumber('id');
});


// Route::get('/', function () {
//     return Inertia::render('Welcome', [
//         'canLogin' => Route::has('login'),
//         'canRegister' => Route::has('register'),
//         'laravelVersion' => Application::VERSION,
//         'phpVersion' => PHP_VERSION,
//     ]);
// });

// Route::get('/dashboard', function () {
//     return Inertia::render('Dashboard');
// })->middleware(['auth', 'verified'])->name('dashboard');

// Route::middleware('auth')->group(function () {
//     Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
//     Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
//     Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');
// });

// Trang chủ mặc định - trỏ thẳng vào giao diện quản lý file luôn
Route::get('/', [FileController::class , 'index'])->name('dashboard');

// Route Dashboard cũ cũng trỏ về FileController
Route::get('/dashboard', [FileController::class , 'index']);

// Các route xử lý file (Đã bỏ middleware auth)
Route::post('/upload', [FileController::class , 'store'])->name('files.store');
Route::post('/folders/{scope}', [FileFolderController::class, 'store'])->whereIn('scope', ['shared', 'personal'])->name('folders.store');
Route::get('/folders/{scope}/{id}/files', [FileFolderController::class, 'availableFiles'])->whereIn('scope', ['shared', 'personal'])->whereNumber('id')->name('folders.available-files');
Route::post('/folders/{scope}/{id}/files', [FileFolderController::class, 'addFiles'])->whereIn('scope', ['shared', 'personal'])->whereNumber('id')->name('folders.add-files');
Route::delete('/folders/{scope}/{id}', [FileFolderController::class, 'destroy'])->whereIn('scope', ['shared', 'personal'])->whereNumber('id')->name('folders.destroy');
Route::get('/files/{id}/download', [FileController::class , 'download'])->name('files.download');
Route::post('/pdf/{scope}/{id}/merge', PdfMergeController::class)
    ->whereIn('scope', ['shared', 'personal'])->whereNumber('id')->name('pdf.merge');
Route::prefix('/pdf/{scope}')->whereIn('scope', ['shared', 'personal'])->group(function () {
    Route::get('/sources', [PdfExtractController::class, 'sources'])->name('pdf.sources');
    Route::post('/inspect', [PdfExtractController::class, 'inspect'])->name('pdf.inspect');
    Route::get('/{id}/info', [PdfExtractController::class, 'info'])->whereNumber('id')->name('pdf.info');
    Route::get('/{id}/preview', [PdfExtractController::class, 'preview'])->whereNumber('id')->name('pdf.preview');
    Route::post('/extract', [PdfExtractController::class, 'store'])->name('pdf.extract');
});
Route::get('/files/{id}/preview', [FileController::class , 'preview'])->name('files.preview');
Route::delete('/files/{id}', [FileController::class , 'destroy'])->name('files.destroy');

// Giữ lại các route profile (có thể vẫn cần auth nếu bạn muốn quay lại sau này)
Route::middleware('auth')->group(function () {
    Route::get('/profile', [ProfileController::class , 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class , 'update'])->name('profile.update');
    Route::delete('/profile', [ProfileController::class , 'destroy'])->name('profile.destroy');
});

// Routes for posts
Route::post('/posts', [PostController::class, 'store']);

// Routes for personal files (requires auth)
Route::middleware('auth')->group(function () {
    Route::get('/my-files', [MyFileController::class, 'index'])->name('my-files.index');
    Route::post('/my-files/upload', [MyFileController::class, 'store'])->name('my-files.store');
    Route::delete('/my-files/{id}', [MyFileController::class, 'destroy'])->name('my-files.destroy');
    Route::get('/my-files/{id}/download', [MyFileController::class, 'download'])->name('my-files.download');
    Route::get('/my-files/{id}/preview', [MyFileController::class, 'preview'])->name('my-files.preview');

    Route::post('/user-posts', [UserPostController::class, 'store'])->name('user-posts.store');
    Route::delete('/user-posts/{id}', [UserPostController::class, 'destroy'])->name('user-posts.destroy');
});

require __DIR__ . '/auth.php';
require __DIR__.'/admin.php';

Route::get('/file-editors', [FileEditorController::class, 'index'])
    ->middleware(['auth', 'throttle:60,1'])->name('file-editors.index');

Route::get('/office/{scope}/{id}/permissions', [FileEditorController::class, 'show'])
    ->middleware('auth')->whereIn('scope', ['shared', 'personal'])->whereNumber('id')->name('file-permissions.show');
Route::patch('/office/{scope}/{id}/permissions', [FileEditorController::class, 'update'])
    ->middleware('auth')->whereIn('scope', ['shared', 'personal'])->whereNumber('id')->name('file-permissions.update');

Route::get('/office/{scope}/{id}', [OnlyOfficeController::class, 'show'])
    ->whereIn('scope', ['shared', 'personal'])->whereNumber('id')->name('office.show');
Route::post('/office/{scope}/create', CreateOfficeFileController::class)
    ->middleware('auth')->whereIn('scope', ['shared', 'personal'])->name('office.create');
Route::get('/thumbnails/{scope}/{id}', [OnlyOfficeController::class, 'thumbnail'])
    ->whereIn('scope', ['shared', 'personal'])->whereNumber('id')->name('file-thumbnail.show');
Route::get('/thumbnails/{scope}/{id}/source', [OnlyOfficeController::class, 'thumbnailSource'])
    ->middleware('signed:relative')->whereIn('scope', ['shared', 'personal'])->whereNumber('id')->name('file-thumbnail.source');
Route::get('/office/shared/{id}/login', [OnlyOfficeController::class, 'loginToEdit'])
    ->whereNumber('id')->name('office.login');
Route::get('/office/{scope}/{id}/activities', [OfficeActivityController::class, 'index'])
    ->whereIn('scope', ['shared', 'personal'])->whereNumber('id')->middleware('throttle:120,1')->name('office.activities');
Route::post('/office/broadcast/auth', [OfficeActivityController::class, 'authorizeChannel'])
    ->middleware('throttle:60,1')->name('office.broadcast.auth');
// ONLYOFFICE accesses these URLs without a browser session. Both require a signed URL;
// the callback additionally validates the server's JWT and the authorized editor.
Route::get('/office/{scope}/{id}/content', [OnlyOfficeController::class, 'content'])
    ->middleware('signed:relative')->whereIn('scope', ['shared', 'personal'])->whereNumber('id')->name('office.content');
Route::post('/office/{scope}/{id}/callback', [OnlyOfficeController::class, 'callback'])
    ->middleware('signed:relative')->whereIn('scope', ['shared', 'personal'])->whereNumber('id')->name('office.callback');
