<?php

namespace App\Http\Controllers;

use App\Models\PartnerShare;
use App\Models\User;
use App\Services\AdminUserImport;
use App\Services\OfficeCollaboration;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;

class AdminController extends Controller
{
    public function show(Request $request)
    {
        return Inertia::render('Admin/Dashboard', ['adminName' => $request->user('admin')->username]);
    }

    public function users(Request $request)
    {
        $query = $request->validate(['q' => 'nullable|string|max:80'])['q'] ?? '';
        $permission = DB::table('user_permissions')->selectRaw('1')->whereColumn('user_id', 'users.id')
            ->where('permission_key', User::PARTNER_SHARE_PERMISSION);

        return User::query()->select(['id', 'employee_code', 'name', 'locked_at'])
            ->selectRaw('exists ('.$permission->toSql().') as can_share', $permission->getBindings())
            ->withCasts(['can_share' => 'boolean'])
            ->when($query !== '', fn ($users) => $users->where(fn ($users) => $users
                ->whereLike('employee_code', '%'.$query.'%')->orWhereLike('name', '%'.$query.'%')))
            ->orderBy('employee_code')->paginate(20);
    }

    public function createUser(Request $request)
    {
        $data = $request->validate([
            'employee_code' => 'required|string|max:80|unique:users,employee_code',
            'name' => 'required|string|max:255',
            'password' => 'required|string',
        ]);
        $this->validatePassword($data['password']);
        DB::transaction(function () use ($request, $data) {
            $data['password'] = Hash::make($data['password']);
            $user = User::create($data);
            $this->record($request, 'user.created', ['employee_code' => $user->employee_code]);
        });

        return response()->noContent(201);
    }

    public function updateUser(Request $request, User $user)
    {
        $data = $request->validate([
            'name' => 'sometimes|required|string|max:255',
            'password' => 'nullable|string',
            'locked' => 'required|boolean',
            'can_share' => 'required|boolean',
        ]);
        if (isset($data['password'])) {
            $this->validatePassword($data['password']);
        }
        DB::transaction(function () use ($request, $user, $data) {
            $user = User::lockForUpdate()->findOrFail($user->id);
            $locked = (bool) $data['locked'];
            if ($locked !== (bool) $user->locked_at || isset($data['password'])) {
                $user->auth_version++;
                $user->remember_token = null;
            }
            $user->locked_at = $locked ? ($user->locked_at ?? now()) : null;
            $user->name = $data['name'] ?? $user->name;
            if (isset($data['password'])) {
                $user->password = Hash::make($data['password']);
            }
            $user->save();
            $permission = ['user_id' => $user->id, 'permission_key' => User::PARTNER_SHARE_PERMISSION];
            if ($data['can_share']) {
                DB::table('user_permissions')->insertOrIgnore($permission);
            } else {
                DB::table('user_permissions')->where($permission)->delete();
            }
            $this->record($request, 'user.updated', [
                'employee_code' => $user->employee_code,
                'name' => $user->name,
                'locked' => $locked,
                'can_share' => (bool) $data['can_share'],
                'password_reset' => isset($data['password']),
            ]);
        });

        return response()->noContent();
    }

    public function import(Request $request, AdminUserImport $import)
    {
        $request->validate(['file' => 'required|file|extensions:xlsx|max:5120', 'commit' => 'sometimes|boolean']);
        $rows = $import->read($request->file('file')->getPathname());
        $ready = array_values(array_filter($rows, fn ($row) => $row['status'] === 'ready'));

        if (! $request->boolean('commit')) {
            return response()->json(['rows' => array_map(function ($row) {
                unset($row['password']);

                return $row;
            }, $rows), 'ready' => count($ready)]);
        }

        $entries = array_map(fn ($row) => [
            'employee_code' => $row['employee_code'], 'name' => $row['name'],
            'password' => Hash::make($row['password']), 'created_at' => now(), 'updated_at' => now(),
        ], $ready);
        $created = DB::transaction(function () use ($request, $entries, $rows) {
            $created = DB::table('users')->insertOrIgnore($entries);
            $this->record($request, 'user.imported', ['created' => $created, 'skipped' => count($rows) - $created]);

            return $created;
        });

        return response()->json(['created' => $created, 'skipped' => count($rows) - $created]);
    }

    public function template()
    {
        return response()->streamDownload(function () {
            $writer = new Writer;
            $writer->openToFile('php://output');
            $writer->addRow(Row::fromValues(['UserCode', 'UserName', 'Password']));
            $writer->close();
        }, 'mau-import-nhan-vien.xlsx', ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']);
    }

    public function shares()
    {
        return PartnerShare::query()->join('users', 'users.id', '=', 'partner_shares.owner_id')
            ->leftJoin('uploads', fn ($join) => $join->on('uploads.id', '=', 'partner_shares.file_id')->where('partner_shares.scope', 'shared'))
            ->leftJoin('user_uploads', fn ($join) => $join->on('user_uploads.id', '=', 'partner_shares.file_id')->where('partner_shares.scope', 'personal'))
            ->select(['partner_shares.id', 'partner_shares.username', 'partner_shares.can_edit', 'partner_shares.expires_at', 'users.employee_code', 'users.name'])
            ->selectRaw('coalesce(uploads.file_name, user_uploads.file_name) as file_name')
            ->whereNull('partner_shares.revoked_at')->where('partner_shares.expires_at', '>', now())
            ->latest('partner_shares.created_at')->paginate(20);
    }

    public function revoke(Request $request, PartnerShare $share, OfficeCollaboration $office)
    {
        DB::transaction(function () use ($request, $share) {
            $share = PartnerShare::lockForUpdate()->findOrFail($share->id);
            if (! $share->revoked_at) {
                $share->revoked_at = now();
                $share->revision++;
                $share->save();
                $this->record($request, 'share.revoked', ['share_id' => $share->id, 'owner_id' => $share->owner_id]);
            }
        });
        $office->disconnectShare($share->id);

        return response()->noContent();
    }

    public function activities()
    {
        return DB::table('admin_activities')->join('admins', 'admins.id', '=', 'admin_activities.admin_id')
            ->select(['admin_activities.id', 'action', 'details', 'admin_activities.created_at', 'admins.username'])
            ->orderByDesc('admin_activities.id')->paginate(20);
    }

    private function validatePassword(string $password): void
    {
        if (! AdminUserImport::validPassword($password)) {
            throw ValidationException::withMessages(['password' => 'Mật khẩu cần từ 8 ký tự và tối đa 72 byte.']);
        }
    }

    private function record(Request $request, string $action, array $details): void
    {
        DB::table('admin_activities')->insert([
            'admin_id' => $request->user('admin')->id, 'action' => $action,
            'details' => json_encode($details, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), 'created_at' => now(),
        ]);
    }
}
