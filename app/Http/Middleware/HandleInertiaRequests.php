<?php

namespace App\Http\Middleware;

use App\Models\WorkNotification;
use Illuminate\Http\Request;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that is loaded on the first page visit.
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determine the current asset version.
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        return [
            ...parent::share($request),
            'auth' => [
                'user'         => $request->attributes->get('partner_portal') ? null : $request->user(),
                'display_name' => $request->attributes->get('partner_portal') ? null : session('display_name'),
            ],
            'workNotificationCount' => fn () => !$request->attributes->get('partner_portal') && $request->user() ? WorkNotification::visibleTo($request->user()->id)->whereNull('read_at')->count() : 0,
        ];
    }
}
