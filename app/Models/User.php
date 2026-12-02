<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\DB;

#[Fillable(['name', 'employee_code', 'password'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable
{
    public const PARTNER_SHARE_PERMISSION = 'partner_share.create';

    public function canCreatePartnerShares(): bool
    {
        return ! $this->locked_at && DB::table('user_permissions')->where('user_id', $this->id)
            ->where('permission_key', self::PARTNER_SHARE_PERMISSION)->exists();
    }

    public function matchesPassword(string $password): bool
    {
        return ! $this->locked_at && (password_get_info($this->password)['algo']
            ? password_verify($password, $this->password)
            : hash_equals($this->password, $password));
    }

    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
        ];
    }
}
