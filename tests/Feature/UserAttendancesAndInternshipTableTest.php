<?php

namespace Tests\Feature;

use App\Filament\Resources\InternshipResource\Pages\ListInternships;
use App\Filament\Widgets\UserStatisticsTable;
use App\Models\Attendance;
use App\Models\Internship;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class UserAttendancesAndInternshipTableTest extends TestCase
{
    use RefreshDatabase;

    public function test_user_has_attendances_relationship_and_supports_with_count(): void
    {
        Role::findOrCreate('Calon Magang', 'web');
        $superAdminRole = Role::findOrCreate('super_admin', 'web');
        $user = User::factory()->create();
        $user->assignRole($superAdminRole);

        Attendance::create([
            'user_id' => $user->id,
            'schedule_latitude' => -6.89,
            'schedule_longitude' => 110.63,
            'schedule_start_time' => '07:30:00',
            'schedule_end_time' => '16:00:00',
            'start_latitude' => -6.89,
            'start_longitude' => 110.63,
            'start_time' => '07:25:00',
            'end_time' => '16:05:00',
        ]);

        $this->assertCount(1, $user->attendances);

        $userWithCounts = User::query()
            ->whereKey($user->id)
            ->withCount([
                'assignedTickets as total_assigned_tickets',
                'attendances as total_attendances',
            ])
            ->firstOrFail();

        $this->assertSame(1, $userWithCounts->total_attendances);
        $this->assertSame(0, $userWithCounts->total_assigned_tickets);

        Livewire::actingAs($user)
            ->test(UserStatisticsTable::class)
            ->assertOk();
    }

    public function test_internship_table_merges_school_jurusan_gender_and_shortens_duration(): void
    {
        Role::findOrCreate('Calon Magang', 'web');
        $superAdminRole = Role::findOrCreate('super_admin', 'web');
        $admin = User::factory()->create();
        $admin->assignRole($superAdminRole);
        Gate::before(fn () => true);

        $record = Internship::create([
            'user_id' => $admin->id,
            'full_name' => 'Budi Santoso',
            'birth_place' => 'Semarang',
            'birth_date' => '2003-05-10',
            'gender' => 'L',
            'address' => 'Jl. Merdeka No. 1',
            'phone' => '081234567890',
            'email' => 'budi@example.com',
            'school_name' => 'Universitas Diponegoro',
            'education_level' => 'S1',
            'jurusan' => 'Statistika',
            'program_studi' => 'S1 Statistika',
            'fakultas' => 'FSM',
            'nim' => '24050121120001',
            'start_date' => '2026-12-01',
            'end_date' => '2027-03-31',
            'letter_file' => 'magang/letter/surat.pdf',
            'photo_file' => 'magang/photo/foto.jpg',
            'status' => 'pending',
        ]);

        $component = Livewire::actingAs($admin)
            ->test(ListInternships::class)
            ->assertOk()
            ->assertSee('Budi Santoso')
            ->assertSee('Laki-laki')
            ->assertSee('Universitas Diponegoro')
            ->assertSee('Statistika')
            ->assertSee(\Carbon\Carbon::parse('2026-12-01')->translatedFormat('d M y'))
            ->assertSee('s.d. ' . \Carbon\Carbon::parse('2027-03-31')->translatedFormat('d M y'));

        $columns = collect($component->instance()->getTable()->getColumns());

        $this->assertNull($columns->first(fn ($col) => $col->getName() === 'gender'));

        $nameCol = $columns->first(fn ($col) => $col->getName() === 'full_name');
        $this->assertNotNull($nameCol);
        $this->assertSame('Laki-laki', $nameCol->record($record)->getDescriptionBelow());

        $schoolCol = $columns->first(fn ($col) => $col->getName() === 'school_name');
        $this->assertNotNull($schoolCol);
        $this->assertSame('Asal Instansi & Jurusan', $schoolCol->getLabel());
        $this->assertSame('Statistika', $schoolCol->record($record)->getDescriptionBelow());
        $this->assertEqualsCanonicalizing(['school_name', 'jurusan', 'program_studi'], $schoolCol->getSearchColumns($record));

        $recordFallback = new Internship([
            'school_name' => 'Universitas Negeri Semarang',
            'jurusan' => null,
            'program_studi' => 'Ilmu Komputer',
        ]);
        $this->assertSame('Ilmu Komputer', $schoolCol->record($recordFallback)->getDescriptionBelow());

        $bpsSchoolCol = $columns->first(fn ($col) => $col->getName() === 'bps_school_name');
        $this->assertNotNull($bpsSchoolCol);

        $durasiCol = $columns->first(fn ($col) => $col->getName() === 'durasi');
        $this->assertNotNull($durasiCol);
        $durasiCol->record($record);
        $this->assertSame(
            \Carbon\Carbon::parse('2026-12-01')->translatedFormat('d M y'),
            $durasiCol->getState()
        );
        $this->assertSame(
            's.d. ' . \Carbon\Carbon::parse('2027-03-31')->translatedFormat('d M y'),
            $durasiCol->getDescriptionBelow()
        );
    }
}
