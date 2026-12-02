<?php

namespace App\Console\Commands;

use App\Models\Admin;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Hash;

class CreateAdmin extends Command
{
    protected $signature = 'admin:create {username}';

    protected $description = 'Tạo tài khoản quản trị độc lập';

    public function handle(): int
    {
        $username = $this->argument('username');
        if (! preg_match('/^[a-zA-Z0-9._@-]{3,80}$/D', $username) || Admin::where('username', $username)->exists()) {
            $this->error('Tên đăng nhập không hợp lệ hoặc đã tồn tại.');

            return self::FAILURE;
        }
        $password = $this->secret('Mật khẩu admin (tối thiểu 6 ký tự)', false);
        if (! is_string($password) || mb_strlen($password) < 6 || strlen($password) > 72 || str_contains($password, "\0")
            || $password !== $this->secret('Nhập lại mật khẩu', false)) {
            $this->error('Mật khẩu không hợp lệ hoặc xác nhận không khớp.');

            return self::FAILURE;
        }
        Admin::create(['username' => $username, 'password' => Hash::make($password)]);
        $this->info('Đã tạo tài khoản admin.');

        return self::SUCCESS;
    }
}
