<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

class AdminSessionController extends Controller
{
    public function show()
    {
        return Auth::guard('admin')->check() ? redirect('/admin') : Inertia::render('Admin/Login');
    }

    public function store(Request $request)
    {
        $credentials = $request->validate(['username' => ['required', 'string', 'max:80'], 'password' => ['required', 'string', 'max:72']]);
        $key = 'admin-login:'.$request->ip();
        abort_if(RateLimiter::tooManyAttempts($key, 10), 429, 'Vui lòng chờ một phút rồi thử lại.');
        if (strlen($credentials['password']) > 72 || ! Auth::guard('admin')->attempt($credentials)) {
            RateLimiter::hit($key, 60);
            throw ValidationException::withMessages(['username' => 'Tên đăng nhập hoặc mật khẩu không đúng.']);
        }

        RateLimiter::clear($key);
        $request->session()->regenerate(true);

        return redirect('/admin');
    }

    public function destroy(Request $request)
    {
        Auth::guard('admin')->logout();
        $request->session()->regenerate(true);

        return redirect('/admin/login');
    }
}
