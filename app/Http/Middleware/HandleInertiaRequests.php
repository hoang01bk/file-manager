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
        if ($request->is('admin', 'admin/*') || $request->attributes->get('partner_portal')) {
            return [...parent::share($request), 'auth' => ['user' => null, 'display_name' => null], 'workNotificationCount' => 0];
        }

        return [
            ...parent::share($request),
            'auth' => [
                'user'         => $request->user('web'),
                'display_name' => session('display_name'),
                'canSharePartners' => fn () => $request->user('web')?->canCreatePartnerShares() ?? false,
            ],
            'workNotificationCount' => fn () => $request->user('web') ? WorkNotification::visibleTo($request->user('web')->id)->whereNull('read_at')->count() : 0,
        ];
    }
}
