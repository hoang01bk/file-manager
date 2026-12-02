<?php

namespace Tests\Feature;

use App\Models\PartnerGrant;
use App\Models\PartnerShare;
use App\Models\Upload;
use App\Models\User;
use App\Models\UserUpload;
use App\Services\OnlyOfficeToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class PartnerShareTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private Upload $file;

    private const HOST = 'http://share.pms-uvi.test';

    public function call($method, $uri, $parameters = [], $cookies = [], $files = [], $server = [], $content = null)
    {
        if (str_starts_with($uri, '/')) {
            $uri = 'http://localhost'.$uri;
        }

        return parent::call($method, $uri, $parameters, $cookies, $files, $server, $content);
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config(['partner_share.url' => self::HOST, 'partner_share.host' => 'share.pms-uvi.test', 'onlyoffice.jwt_secret' => str_repeat('partner-test-', 4)]);
        Storage::fake('public');
        Storage::fake('local');
        Http::preventStrayRequests();
        $this->owner = User::factory()->create(['employee_code' => uniqid('PARTNER-')]);
        \Illuminate\Support\Facades\DB::table('user_permissions')->insert([
            'user_id' => $this->owner->id, 'permission_key' => User::PARTNER_SHARE_PERMISSION,
        ]);
        $this->file = Upload::create(['user_id' => $this->owner->id, 'file_name' => 'report.docx', 'file_path' => 'uploads/report.docx', 'file_size' => 8, 'expired_at' => now()->addHours(3)]);
        Storage::disk('public')->put($this->file->file_path, 'original');
    }

    public function test_only_the_file_owner_can_manage_links_and_passwords_are_hashed(): void
    {
        $share = $this->share();
        $this->assertTrue(Hash::check('Partner-password-1', $share->password_hash));
        $this->assertTrue($this->file->fresh()->partner_protected);
        $this->getJson('/partner-shares/shared/'.$this->file->id)->assertJsonMissingPath('shares.0.password_hash')->assertJsonPath('shares.0.url', self::HOST.'/s/'.$share->id);
        $other = User::factory()->create(['employee_code' => uniqid('OTHER-')]);
        $this->actingAs($other)->getJson('/partner-shares/shared/'.$this->file->id)->assertForbidden();
        $this->postJson('/partner-shares/shared/'.$this->file->id, $this->payload())->assertForbidden();
        $this->postJson('/partner-shares/shared/'.$this->file->id.'/'.$share->id.'/revoke')->assertForbidden();
    }

    public function test_portal_blocks_internal_routes_even_with_an_internal_authenticated_user(): void
    {
        $this->actingAs($this->owner);
        foreach (['/work', '/login', '/my-files', '/files/'.$this->file->id.'/preview', '/storage/uploads/report.docx', '/partner-shares/shared/'.$this->file->id, '/work-notifications', '/office/shared/'.$this->file->id] as $path) {
            $this->get(self::HOST.$path)->assertNotFound();
        }
        $this->get(self::HOST.'/')->assertOk()->assertInertia(fn (Assert $page) => $page->component('Partner/Unavailable')->where('auth.user', null)->where('workNotificationCount', 0)->etc());
        $this->get('/')->assertInertia(fn (Assert $page) => $page->where('auth.user.id', $this->owner->id)->etc());
    }

    public function test_login_is_scoped_to_one_link_and_uses_a_separate_host_only_session_cookie(): void
    {
        $share = $this->share();
        $second = $this->share();
        $baseCookie = config('session.cookie');
        $this->get(self::HOST.'/s/'.$share->id)->assertInertia(fn (Assert $page) => $page->component('Partner/Login')->missing('fileName')->where('auth.user', null)->etc());
        $response = $this->postJson(self::HOST.'/s/'.$share->id.'/login', ['username' => 'partner', 'password' => 'Partner-password-1'])->assertOk();
        $cookies = collect($response->headers->getCookies());
        $session = $cookies->first(fn ($cookie) => $cookie->getName() === $baseCookie.'_partner');
        $this->assertNotNull($session);
        $this->assertTrue(! $session->getDomain());
        $this->get(self::HOST.'/s/'.$share->id)->assertRedirect('/s/'.$share->id.'/editor');
        $this->get(self::HOST.'/s/'.$second->id)->assertInertia(fn (Assert $page) => $page->component('Partner/Login')->etc());
        $this->get('/s/'.$share->id)->assertNotFound();
    }

    public function test_login_attempts_are_limited_and_recover_after_the_wait_period(): void
    {
        $share = $this->share();
        for ($i = 0; $i < 5; $i++) {
            $this->postJson(self::HOST.'/s/'.$share->id.'/login', ['username' => 'wrong', 'password' => 'wrong'])->assertUnprocessable();
        }
        $this->postJson(self::HOST.'/s/'.$share->id.'/login', ['username' => 'partner', 'password' => 'Partner-password-1'])->assertStatus(429);
        $this->travel(61)->seconds();
        $this->login($share);
    }

    public function test_public_source_routes_and_workspace_cannot_bypass_password_protection(): void
    {
        $this->share();
        auth()->logout();
        foreach (['/storage/uploads/report.docx', '/files/'.$this->file->id.'/preview', '/files/'.$this->file->id.'/download', '/thumbnails/shared/'.$this->file->id, '/office/shared/'.$this->file->id, '/office/shared/'.$this->file->id.'/activities'] as $path) {
            $this->get($path)->assertForbidden();
        }
        $this->get('/')->assertInertia(fn (Assert $page) => $page->where('files.total', 0)->where('stats.expiring_files', 0)->etc());
        $this->actingAs($this->owner)->get('/storage/uploads/report.docx')->assertOk();
        $this->get('/')->assertInertia(fn (Assert $page) => $page->where('files.total', 1)->etc());
    }

    public function test_revocation_and_credential_changes_invalidate_existing_sessions_and_signed_source_urls(): void
    {
        $share = $this->share();
        $this->login($share);
        $config = $this->editor($share);
        $this->get($config['document']['url'])->assertOk();
        $this->get($config['document']['url'].'&extra=1')->assertForbidden();
        $this->actingAs($this->owner)->patchJson('/partner-shares/shared/'.$this->file->id.'/'.$share->id, $this->payload(['password' => 'Changed-password-2']))->assertOk();
        $this->get(self::HOST.'/s/'.$share->id)->assertInertia(fn (Assert $page) => $page->component('Partner/Login')->etc());
        $this->get($config['document']['url'])->assertForbidden();
        $this->postJson(self::HOST.'/s/'.$share->id.'/login', ['username' => 'partner', 'password' => 'Changed-password-2'])->assertOk();
        $this->postJson('/partner-shares/shared/'.$this->file->id.'/'.$share->id.'/revoke')->assertNoContent();
        $this->get(self::HOST.'/s/'.$share->id)->assertStatus(410);
    }

    public function test_read_only_grants_cannot_download_or_save_and_grants_cannot_access_another_share(): void
    {
        $share = $this->share(['can_edit' => false]);
        $this->login($share);
        $config = $this->editor($share);
        $this->assertFalse($config['document']['permissions']['edit']);
        $this->assertFalse($config['document']['permissions']['copy']);
        $this->get(self::HOST.'/s/'.$share->id.'/download')->assertForbidden();
        $this->saveCallback($config, 'edited')->assertForbidden();
        Http::assertNothingSent();
        $other = $this->share();
        $grant = PartnerGrant::where('partner_share_id', $share->id)->firstOrFail();
        $url = URL::temporarySignedRoute('partner.office.content', now()->addHour(), ['share' => $other->id, 'grant' => $grant->id, 'key' => $grant->office_key], absolute: false);
        $this->get($url)->assertForbidden();
    }

    public function test_authenticated_save_updates_the_original_and_rejects_conflicting_sessions(): void
    {
        $share = $this->share();
        $this->login($share);
        $config = $this->editor($share);
        $this->saveCallback($config, 'partner edited contents')->assertOk()->assertJsonPath('error', 0);
        $this->assertSame('partner edited contents', Storage::disk('public')->get($this->file->file_path));
        $this->assertSame(2, $this->file->fresh()->partner_write_version);
        $this->assertDatabaseHas('file_activities', ['file_id' => $this->file->id, 'actor_name' => "\u{0110}\u{1ed1}i t\u{00e1}c: partner"]);
        $this->saveCallback($config, 'partner edited contents')->assertJsonPath('error', 0);
        $this->assertDatabaseCount('file_activities', 1);
        Storage::disk('public')->put($this->file->file_path, 'new internal contents');
        $this->saveCallback($config, 'stale edit')->assertJsonPath('error', 1);
        $this->assertSame('new internal contents', Storage::disk('public')->get($this->file->file_path));
        $fresh = $this->editor($share);
        $this->assertNotSame($config['document']['key'], $fresh['document']['key']);
        $this->saveCallback($fresh, 'new partner contents')->assertJsonPath('error', 0);
    }

    public function test_invalid_jwt_and_unsigned_source_are_rejected_and_internal_callbacks_share_the_room(): void
    {
        $share = $this->share();
        $this->login($share);
        $config = $this->editor($share);
        $this->postJson($config['editorConfig']['callbackUrl'], ['token' => 'invalid'])->assertForbidden();
        $grant = PartnerGrant::where('partner_share_id', $share->id)->firstOrFail();
        $this->get('/partner-office/'.$share->id.'/'.$grant->id.'/source?key='.$grant->office_key)->assertForbidden();
        $internalCallback = $this->actingAs($this->owner)->get('/office/shared/'.$this->file->id.'?edit=1')->assertOk()->viewData('page')['props']['editorConfig']['editorConfig']['callbackUrl'];
        $file = $this->file->fresh();
        $this->saveCallback($config, 'updated by partner')->assertJsonPath('error', 0);
        $token = app(OnlyOfficeToken::class)->encode(['key' => $file->office_key, 'status' => 6, 'url' => 'http://onlyoffice/cache/files/output.docx']);
        $this->assertSame($config['editorConfig']['callbackUrl'], $internalCallback);
        $this->postJson($internalCallback, ['token' => $token])->assertJsonPath('error', 0);
    }

    public function test_expiry_logout_and_binary_type_checks_are_enforced(): void
    {
        $share = $this->share();
        $this->login($share);
        $this->get(self::HOST.'/s/'.$share->id.'/preview')->assertStatus(415);
        $this->post(self::HOST.'/s/'.$share->id.'/logout')->assertRedirect('/s/'.$share->id);
        $this->get(self::HOST.'/s/'.$share->id.'/status')->assertForbidden();
        $this->travel(2)->hours();
        $this->get(self::HOST.'/s/'.$share->id)->assertStatus(410);
    }

    public function test_invalid_permissions_expiry_and_password_lengths_are_rejected(): void
    {
        $this->actingAs($this->owner);
        $path = '/partner-shares/shared/'.$this->file->id;
        $this->postJson($path, $this->payload(['expires_at' => now()->addDays(7)->toIso8601String()]))->assertUnprocessable();
        $this->postJson($path, $this->payload(['password' => str_repeat('å¯†', 30)]))->assertUnprocessable();
        $this->file->update(['file_name' => 'file.pdf']);
        $this->postJson($path, $this->payload())->assertUnprocessable();
        $this->assertDatabaseCount('partner_shares', 0);
    }

    public function test_personal_files_support_partner_links_without_exposing_other_files(): void
    {
        $personal = UserUpload::create(['user_id' => $this->owner->id, 'file_name' => 'personal.docx', 'file_path' => 'user-uploads/personal.docx', 'file_size' => 8]);
        Storage::disk('public')->put($personal->file_path, 'personal');
        $response = $this->actingAs($this->owner)->postJson('/partner-shares/personal/'.$personal->id, $this->payload(['allow_download' => true]))->assertCreated();
        $share = PartnerShare::findOrFail($response->json('id'));
        $this->login($share);
        $this->get(self::HOST.'/s/'.$share->id.'/download')->assertOk();
        $config = $this->editor($share);
        $this->assertSame('personal.docx', $config['document']['title']);
        $this->saveCallback($config, 'personal edited')->assertJsonPath('error', 0);
        $this->assertSame('personal edited', Storage::disk('public')->get($personal->file_path));
        $this->assertSame('original', Storage::disk('public')->get($this->file->file_path));
        auth()->logout();
        $this->get('/storage/'.$personal->file_path)->assertForbidden();
        $this->get(self::HOST.'/my-files/'.$personal->id.'/download')->assertNotFound();
        $personal->delete();
        $this->assertDatabaseMissing('partner_shares', ['id' => $share->id]);
        $this->assertDatabaseCount('partner_grants', 0);
    }

    public function test_browser_utc_expiry_is_stored_in_the_application_timezone(): void
    {
        $share = $this->share(['expires_at' => now()->addHour()->utc()->toIso8601String()]);
        $this->assertTrue($share->expires_at->isFuture());
        $this->assertEqualsWithDelta(now()->addHour()->timestamp, $share->expires_at->timestamp, 2);
        $this->login($share);
    }

    public function test_office_links_open_the_editor_directly_with_the_granted_permission(): void
    {
        foreach ([true, false] as $canEdit) {
            $share = $this->share(['can_edit' => $canEdit]);
            $this->login($share);
            $this->get(self::HOST.'/s/'.$share->id)->assertRedirect('/s/'.$share->id.'/editor');
            $this->get(self::HOST.'/s/'.$share->id.'/editor')->assertOk()->assertInertia(fn (Assert $page) => $page
                ->component('OfficeEditor')->where('editing', $canEdit)
                ->where('editorConfig.editorConfig.mode', $canEdit ? 'edit' : 'view')
                ->where('editorConfig.document.permissions.copy', $canEdit)
                ->where('editorConfig.document.permissions.download', false)
                ->where('editorConfig.document.permissions.print', false)
                ->where('partnerLogoutUrl', '/s/'.$share->id.'/logout')->where('auth.user', null)->etc());
        }
    }

    public function test_non_office_links_keep_their_preview_page(): void
    {
        $this->file->update(['file_name' => 'report.pdf']);
        $share = $this->share(['can_edit' => false]);
        $this->login($share);
        $this->get(self::HOST.'/s/'.$share->id)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Partner/File')->where('fileName', 'report.pdf')->where('office', false)->etc());
    }

    public function test_internal_and_multiple_partner_editors_share_key_and_callback_but_keep_individual_permissions(): void
    {
        $share = $this->share();
        $this->login($share);
        $partner = $this->editor($share);
        $internal = $this->actingAs($this->owner)->get('/office/shared/'.$this->file->id.'?edit=1')->assertOk()->viewData('page')['props']['editorConfig'];
        $this->assertSame($partner['document']['key'], $internal['document']['key']);
        $this->assertSame($partner['editorConfig']['callbackUrl'], $internal['editorConfig']['callbackUrl']);
        $this->assertNotSame($partner['editorConfig']['user']['id'], $internal['editorConfig']['user']['id']);
        $this->assertTrue($internal['document']['permissions']['download']);
        $this->assertFalse($partner['document']['permissions']['download']);
        $view = $this->share(['can_edit' => false]);
        $this->login($view);
        $viewer = $this->editor($view);
        $this->assertSame($partner['document']['key'], $viewer['document']['key']);
        $this->assertFalse($viewer['document']['permissions']['edit']);
        $this->saveCallback($partner, 'joint contents')->assertJsonPath('error', 0);
        $this->assertSame($partner['document']['key'], $this->file->fresh()->office_key);
        $this->assertSame($partner['document']['key'], $this->editor($share)['document']['key']);
    }

    public function test_final_save_rotates_the_key_and_retries_do_not_overwrite_a_new_generation(): void
    {
        $share = $this->share();
        $this->login($share);
        $config = $this->editor($share);
        $this->saveCallback($config, 'last contents')->assertJsonPath('error', 0);
        $token = app(OnlyOfficeToken::class)->encode(['key' => $config['document']['key'], 'status' => 2, 'url' => 'http://onlyoffice/cache/files/test/output.docx', 'users' => [$config['editorConfig']['user']['id']]]);
        $this->postJson($config['editorConfig']['callbackUrl'], ['token' => $token])->assertJsonPath('error', 0);
        $this->assertNotSame($config['document']['key'], $this->file->fresh()->office_key);
        $next = $this->editor($share);
        $this->assertNotSame($config['document']['key'], $next['document']['key']);
        $this->saveCallback($next, 'next generation')->assertJsonPath('error', 0);
        $this->postJson($config['editorConfig']['callbackUrl'], ['token' => $token])->assertJsonPath('error', 0);
        $this->assertSame('next generation', Storage::disk('public')->get($this->file->file_path));
    }

    public function test_revoking_a_partner_drops_only_that_member_and_preserves_pending_joint_saves(): void
    {
        $share = $this->share();
        $this->login($share);
        $partner = $this->editor($share);
        $internal = $this->actingAs($this->owner)->get('/office/shared/'.$this->file->id.'?edit=1')->assertOk()->viewData('page')['props']['editorConfig'];
        Http::fake(['*/coauthoring/CommandService.ashx' => Http::response(['error' => 0])]);
        $this->postJson('/partner-shares/shared/'.$this->file->id.'/'.$share->id.'/revoke')->assertNoContent();
        Http::assertSent(fn ($request) => $request['c'] === 'drop' && $request['key'] === $partner['document']['key'] && $request['users'] === [$partner['editorConfig']['user']['id']]);
        $reconnect = app(OnlyOfficeToken::class)->encode(['key' => $partner['document']['key'], 'status' => 1, 'users' => [$partner['editorConfig']['user']['id']]]);
        $this->postJson($partner['editorConfig']['callbackUrl'], ['token' => $reconnect])->assertJsonPath('error', 0);
        Http::assertSentCount(2);
        $this->assertSame($partner['document']['key'], $this->file->fresh()->office_key);
        // ONLYOFFICE can deliver an already merged save after the member logs out/expires.
        $this->saveCallback($partner, 'accepted joint changes')->assertJsonPath('error', 0);
        $this->saveCallback($internal, 'internal keeps editing')->assertJsonPath('error', 0);
        $this->get($partner['document']['url'])->assertStatus(410);
        $this->get($internal['document']['url'])->assertOk();
    }

    public function test_server_sweep_disconnects_expired_members_and_jwt_expires_with_the_grant(): void
    {
        $share = $this->share();
        $this->login($share);
        $partner = $this->editor($share);
        $claims = app(OnlyOfficeToken::class)->decode($partner['token']);
        $this->assertSame(PartnerGrant::firstOrFail()->expires_at->timestamp, $claims['exp']);
        Http::fake(['*/coauthoring/CommandService.ashx' => Http::response(['error' => 0])]);
        $this->travel(61)->minutes();
        $this->artisan('office:expire-access')->assertSuccessful();
        Http::assertSent(fn ($request) => $request['c'] === 'drop' && $request['users'] === [$partner['editorConfig']['user']['id']]);
        $this->assertDatabaseHas('office_members', ['id' => substr($partner['editorConfig']['user']['id'], 7), 'office_session_id' => $partner['document']['key']]);
    }

    private function payload(array $overrides = []): array
    {
        return array_replace(['username' => 'partner', 'password' => 'Partner-password-1', 'can_edit' => true, 'allow_download' => false, 'expires_at' => now()->addHour()->toIso8601String()], $overrides);
    }

    private function share(array $overrides = []): PartnerShare
    {
        $response = $this->actingAs($this->owner)->postJson('/partner-shares/shared/'.$this->file->id, $this->payload($overrides))->assertCreated();

        return PartnerShare::findOrFail($response->json('id'));
    }

    private function login(PartnerShare $share): void
    {
        $this->postJson(self::HOST.'/s/'.$share->id.'/login', ['username' => 'partner', 'password' => 'Partner-password-1'])->assertOk();
    }

    private function editor(PartnerShare $share): array
    {
        $response = $this->get(self::HOST.'/s/'.$share->id.'/editor')->assertOk()->assertInertia(fn (Assert $page) => $page->component('OfficeEditor')->where('auth.user', null)->etc());

        return $response->viewData('page')['props']['editorConfig'];
    }

    private function saveCallback(array $config, string $content)
    {
        Http::swap(new Factory);
        Http::fake(function ($request, $options) use ($content) {
            file_put_contents($options['sink'], $content);

            return Http::response($content);
        });
        $token = app(OnlyOfficeToken::class)->encode(['key' => $config['document']['key'], 'users' => [$config['editorConfig']['user']['id']], 'status' => 6, 'url' => 'http://onlyoffice/cache/files/test/output.docx']);

        return $this->postJson($config['editorConfig']['callbackUrl'], ['token' => $token]);
    }
}
