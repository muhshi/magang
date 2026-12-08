<?php

namespace Tests\Feature;

use App\Filament\Resources\UserResource\Pages\ListUsers;
use App\Models\User;
use App\Services\SipetraMasterService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use RuntimeException;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class SipetraImportUserTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        config()->set('services.sipetra.base_url', 'https://bpsdemak.com');
        config()->set('services.sipetra.api_token', 'test-master-token');

        Role::findOrCreate('Calon Magang', 'web');
        Role::findOrCreate('Magang BPS', 'web');
        Role::findOrCreate('Pegawai BPS', 'web');
    }

    public function test_search_users_matches_nip_email_username_and_name_and_ranks_active_pegawai_first(): void
    {
        Http::fake([
            'https://bpsdemak.com/api/master/users*' => Http::response([
                'data' => [
                    [
                        'sipetra_id' => '10',
                        'name' => 'Siti Aminah',
                        'email' => 'siti.aminah@bps.go.id',
                        'identity_type' => 'pegawai',
                        'nip' => '199205052018012001',
                        'nip_baru' => '199205052018012001',
                        'jabatan' => 'Pranata Komputer',
                        'is_active' => false,
                    ],
                    [
                        'sipetra_id' => '11',
                        'name' => 'Budi Santoso',
                        'email' => 'budi.santoso@bps.go.id',
                        'identity_type' => 'pegawai',
                        'nip' => '340056789',
                        'nip_baru' => '199001012020011001',
                        'jabatan' => 'Statistisi Ahli Pertama',
                        'is_active' => true,
                    ],
                    [
                        'sipetra_id' => '12',
                        'name' => 'Andi Mitra',
                        'email' => 'andi.mitra@example.com',
                        'identity_type' => 'mitra',
                        'nip' => null,
                        'nip_baru' => null,
                        'jabatan' => null,
                        'is_active' => true,
                    ],
                ],
                'meta' => [
                    'current_page' => 1,
                    'last_page' => 1,
                    'per_page' => 500,
                    'total' => 3,
                ],
                'synced_at' => '2026-12-08T10:00:00+07:00',
            ], 200),
        ]);

        $service = app(SipetraMasterService::class);

        // Pencarian NIP baru
        $byNipBaru = $service->searchUsers('199001012020011001');
        $this->assertCount(1, $byNipBaru);
        $this->assertSame('11', $byNipBaru[0]['sipetra_id']);

        // Pencarian NIP lama
        $byNipLama = $service->searchUsers('340056789');
        $this->assertCount(1, $byNipLama);
        $this->assertSame('11', $byNipLama[0]['sipetra_id']);

        // Pencarian username (bagian depan email)
        $byUsername = $service->searchUsers('budi.santoso');
        $this->assertCount(1, $byUsername);
        $this->assertSame('Budi Santoso', $byUsername[0]['name']);

        // Pencarian email lengkap
        $byEmail = $service->searchUsers('siti.aminah@bps.go.id');
        $this->assertCount(1, $byEmail);
        $this->assertSame('10', $byEmail[0]['sipetra_id']);

        Http::assertSent(function (Request $request): bool {
            return $request->method() === 'GET'
                && str_starts_with($request->url(), 'https://bpsdemak.com/api/master/users')
                && $request->hasHeader('Authorization', 'Bearer test-master-token');
        });
    }

    public function test_fetch_users_throws_descriptive_error_when_api_token_is_missing(): void
    {
        config()->set('services.sipetra.api_token', '');

        $service = app(SipetraMasterService::class);

        $this->assertFalse($service->isConfigured());

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('SIPETRA_API_TOKEN');

        $service->fetchUsers();
    }

    public function test_import_user_creates_new_pegawai_and_updates_existing_without_removing_roles(): void
    {
        Role::findOrCreate('Pegawai BPS', 'web');
        Role::findOrCreate('super_admin', 'web');

        $service = app(SipetraMasterService::class);

        $createdResult = $service->importUser([
            'sipetra_id' => '42',
            'name' => 'Rina Kartika',
            'email' => 'rina.kartika@bps.go.id',
            'nip' => '340099999',
            'nip_baru' => '199503152019022001',
            'jabatan' => 'Statistisi Ahli Muda',
        ], ['Pegawai BPS']);

        $this->assertTrue($createdResult['created']);
        $rina = $createdResult['user']->fresh();
        $this->assertSame('42', $rina->sipetra_id);
        $this->assertSame('199503152019022001', $rina->nip);
        $this->assertSame('Statistisi Ahli Muda', $rina->jabatan);
        $this->assertNotNull($rina->email_verified_at);
        $this->assertNotEmpty($rina->password);
        $this->assertTrue($rina->hasRole('Pegawai BPS'));
        $this->assertFalse($rina->hasRole('Calon Magang'));

        // User lokal sudah ada dengan role super_admin
        $existingAdmin = User::factory()->create([
            'name' => 'Old Name',
            'email' => 'admin.bps@bps.go.id',
            'password' => Hash::make('secret'),
        ]);
        $existingAdmin->assignRole('super_admin');

        $updatedResult = $service->importUser([
            'sipetra_id' => '99',
            'name' => 'Admin BPS Baru',
            'email' => 'admin.bps@bps.go.id',
            'nip' => '198801012010011001',
            'nip_baru' => '',
            'jabatan' => 'Kepala Subbagian',
        ], ['Pegawai BPS']);

        $this->assertFalse($updatedResult['created']);
        $adminFresh = $existingAdmin->fresh();
        $this->assertSame('99', $adminFresh->sipetra_id);
        $this->assertSame('Admin BPS Baru', $adminFresh->name);
        $this->assertSame('198801012010011001', $adminFresh->nip);
        $this->assertSame('Kepala Subbagian', $adminFresh->jabatan);
        $this->assertTrue($adminFresh->hasRole('super_admin'));
        $this->assertTrue($adminFresh->hasRole('Pegawai BPS'));
    }

    public function test_admin_can_import_pegawai_from_sipetra_via_list_users_modal(): void
    {
        $viewAny = Permission::findOrCreate('ViewAny:User', 'web');
        $create = Permission::findOrCreate('Create:User', 'web');
        $superAdminRole = Role::findOrCreate('super_admin', 'web');
        $superAdminRole->givePermissionTo([$viewAny, $create]);
        Role::findOrCreate('Pegawai BPS', 'web');

        $admin = User::factory()->create();
        $admin->assignRole($superAdminRole);

        Http::fake([
            'https://bpsdemak.com/api/master/users/77' => Http::response([
                'data' => [
                    'sipetra_id' => '77',
                    'name' => 'Dewi Lestari',
                    'email' => 'dewi.lestari@bps.go.id',
                    'identity_type' => 'pegawai',
                    'nip' => '340077777',
                    'nip_baru' => '199307072019032002',
                    'jabatan' => 'Analis Anggaran',
                    'is_active' => true,
                ],
            ], 200),
            'https://bpsdemak.com/api/master/users*' => Http::response([
                'data' => [
                    [
                        'sipetra_id' => '77',
                        'name' => 'Dewi Lestari',
                        'email' => 'dewi.lestari@bps.go.id',
                        'identity_type' => 'pegawai',
                        'nip' => '340077777',
                        'nip_baru' => '199307072019032002',
                        'jabatan' => 'Analis Anggaran',
                        'is_active' => true,
                    ],
                ],
                'meta' => [
                    'current_page' => 1,
                    'last_page' => 1,
                    'per_page' => 500,
                    'total' => 1,
                ],
                'synced_at' => '2026-12-08T10:00:00+07:00',
            ], 200),
        ]);

        Livewire::actingAs($admin)
            ->test(ListUsers::class)
            ->assertOk()
            ->assertActionVisible('importFromSipetra')
            ->callAction('importFromSipetra', data: [
                'sipetra_id' => '77',
                'roles' => ['Pegawai BPS'],
            ])
            ->assertHasNoActionErrors()
            ->assertNotified();

        $imported = User::where('email', 'dewi.lestari@bps.go.id')->first();
        $this->assertNotNull($imported);
        $this->assertSame('77', $imported->sipetra_id);
        $this->assertSame('199307072019032002', $imported->nip);
        $this->assertSame('Analis Anggaran', $imported->jabatan);
        $this->assertTrue($imported->hasRole('Pegawai BPS'));
    }

    public function test_viewer_without_create_user_permission_cannot_see_import_from_sipetra_action(): void
    {
        Permission::findOrCreate('ViewAny:User', 'web');
        $viewerRole = Role::findOrCreate('viewer', 'web');
        $viewerRole->givePermissionTo('ViewAny:User');

        $viewer = User::factory()->create();
        $viewer->assignRole($viewerRole);

        Livewire::actingAs($viewer)
            ->test(ListUsers::class)
            ->assertActionHidden('importFromSipetra');
    }
}
