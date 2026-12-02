<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\Upload;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;
use Tests\TestCase;

class AdminAccessTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_and_employee_can_log_in_and_out_independently(): void
    {
        $this->withoutVite();
        $user = User::factory()->create(['employee_code' => '00123']);
        $admin = Admin::create(['username' => 'operator', 'password' => Hash::make('admin-password')]);

        $this->get('/admin')->assertRedirect('/admin/login');
        $this->post('/login', ['employee_code' => $user->employee_code, 'password' => 'password'])->assertRedirect('/');
        $this->get('/admin/api/users')->assertUnauthorized();
        $this->post('/admin/login', ['username' => 'operator', 'password' => 'wrong'])->assertSessionHasErrors('username');
        $this->post('/admin/login', ['username' => 'operator', 'password' => 'admin-password'])->assertRedirect('/admin');
        $this->assertAuthenticatedAs($user, 'web');
        $this->assertAuthenticatedAs($admin, 'admin');
        $this->getJson('/admin/api/users')->assertOk()->assertJsonPath('data.0.employee_code', '00123')->assertJsonMissingPath('data.0.password');

        $this->post('/admin/logout')->assertRedirect('/admin/login');
        $this->assertGuest('admin');
        $this->assertAuthenticatedAs($user, 'web');
        $this->post('/admin/login', ['username' => 'operator', 'password' => 'admin-password'])->assertRedirect('/admin');
        $this->post('/logout')->assertRedirect('/');
        $this->assertGuest('web');
        $this->assertAuthenticatedAs($admin, 'admin');
    }

    public function test_removing_sharing_permission_blocks_all_employee_link_management(): void
    {
        Storage::fake('public');
        $user = User::factory()->create(['employee_code' => '00123']);
        $admin = Admin::create(['username' => 'operator', 'password' => Hash::make('admin-password')]);
        $file = Upload::create(['user_id' => $user->id, 'file_name' => 'report.docx', 'file_path' => 'uploads/report.docx', 'file_size' => 8, 'expired_at' => now()->addHours(2)]);
        Storage::disk('public')->put($file->file_path, 'original');
        $path = '/partner-shares/shared/'.$file->id;
        $data = ['username' => 'partner', 'password' => 'partner-password', 'expires_at' => now()->addHour()->toIso8601String(), 'can_edit' => true, 'allow_download' => false];

        $this->actingAs($user)->postJson($path, $data)->assertForbidden();
        $this->actingAs($admin, 'admin')->patchJson('/admin/api/users/'.$user->id, ['locked' => false, 'can_share' => true])->assertNoContent();
        $share = $this->actingAs($user)->postJson($path, $data)->assertCreated()->json('id');
        $this->actingAs($admin, 'admin')->patchJson('/admin/api/users/'.$user->id, ['locked' => false, 'can_share' => false])->assertNoContent();
        $this->actingAs($user)->patchJson($path.'/'.$share, $data)->assertForbidden();
        $this->getJson($path)->assertForbidden();
        $this->postJson($path, $data)->assertForbidden();
        $this->postJson($path.'/'.$share.'/revoke')->assertForbidden();
        $this->assertDatabaseHas('partner_shares', ['id' => $share, 'revoked_at' => null]);
        $this->actingAs($admin, 'admin')->postJson('/admin/api/shares/'.$share.'/revoke')->assertNoContent();
    }

    public function test_account_lock_invalidates_existing_employee_login_only(): void
    {
        $user = User::factory()->create(['employee_code' => '00123']);
        $admin = Admin::create(['username' => 'operator', 'password' => Hash::make('admin-password')]);
        $this->post('/login', ['employee_code' => $user->employee_code, 'password' => 'password'])->assertRedirect('/');
        $this->actingAs($admin, 'admin')->patchJson('/admin/api/users/'.$user->id, ['locked' => true, 'can_share' => false])->assertNoContent();
        // Simulate a new HTTP request which loads the updated employee from the session.
        $this->app['auth']->forgetGuards();
        $this->getJson('/my-files')->assertUnauthorized();
        $this->assertGuest('web');
        $this->postJson('/auth/check', ['employee_code' => $user->employee_code, 'password' => 'password'])->assertUnprocessable();
    }

    public function test_excel_preview_hides_passwords_and_import_skips_duplicates(): void
    {
        $admin = Admin::create(['username' => 'operator', 'password' => Hash::make('admin-password')]);
        $path = tempnam(sys_get_temp_dir(), 'admin-xlsx-');
        try {
            $writer = new Writer;
            $writer->openToFile($path);
            foreach ([['UserCode', 'UserName', 'Password'], ['00123', 'New Employee', 'employee-password'], ['00123', 'Duplicate', 'employee-password']] as $row) {
                $writer->addRow(Row::fromValues($row));
            }
            $writer->close();
            $file = fn () => UploadedFile::fake()->createWithContent('employees.xlsx', file_get_contents($path));
            $url = '/admin/api/users/import';
            $this->actingAs($admin, 'admin')->postJson($url, ['file' => $file()])->assertOk()
                ->assertJsonPath('ready', 1)->assertJsonMissingPath('rows.0.password');
            $this->assertDatabaseCount('users', 0);
            $this->postJson($url, ['file' => $file(), 'commit' => true])->assertOk()->assertJson(['created' => 1, 'skipped' => 1]);
            $user = User::where('employee_code', '00123')->firstOrFail();
            $this->assertTrue(Hash::check('employee-password', $user->password));
            $this->assertFalse($user->canCreatePartnerShares());
        } finally {
            unlink($path);
        }
    }
}
