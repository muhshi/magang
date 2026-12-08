<?php

namespace App\Filament\Resources\UserResource\Pages;

use App\Filament\Resources\UserResource;
use App\Models\User;
use App\Services\SipetraMasterService;
use Asmit\ResizedColumn\HasResizableColumn;
use Filament\Actions;
use Filament\Forms;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Utilities\Set;
use Illuminate\Database\Eloquent\Builder;
use Spatie\Permission\Models\Role;
use Throwable;


class ListUsers extends ListRecords
{
    use HasResizableColumn;
    protected static string $resource = UserResource::class;

    protected function getHeaderActions(): array
    {
        return [
            $this->makeImportFromSipetraAction(),
            Actions\CreateAction::make(),
        ];
    }

    protected function makeImportFromSipetraAction(): Actions\Action
    {
        return Actions\Action::make('importFromSipetra')
            ->label('Tambah dari SIPETRA')
            ->icon('heroicon-o-user-plus')
            ->color('info')
            ->visible(fn (): bool => auth()->user()?->can('Create:User') ?? false)
            ->modalHeading('Tambah Pegawai dari SIPETRA')
            ->modalDescription('Cari pegawai dari SIPETRA menggunakan NIP, email, username email, atau nama.')
            ->modalSubmitActionLabel('Tambahkan User')
            ->form([
                Forms\Components\Select::make('sipetra_id')
                    ->label('Cari Pegawai di SIPETRA')
                    ->placeholder('Ketik NIP, email, username, atau nama...')
                    ->searchable()
                    ->searchDebounce(300)
                    ->required()
                    ->live()
                    ->options(function (SipetraMasterService $service): array {
                        if (! $service->isConfigured()) {
                            return [];
                        }

                        try {
                            $results = [];
                            foreach ($service->searchUsers('', 20) as $user) {
                                $id = (string) ($user['sipetra_id'] ?? '');
                                if ($id !== '') {
                                    $results[$id] = $service->formatOptionLabel($user);
                                }
                            }

                            return $results;
                        } catch (Throwable) {
                            return [];
                        }
                    })
                    ->getSearchResultsUsing(function (string $search, SipetraMasterService $service): array {
                        try {
                            $results = [];
                            foreach ($service->searchUsers($search, 30) as $user) {
                                $id = (string) ($user['sipetra_id'] ?? '');
                                if ($id !== '') {
                                    $results[$id] = $service->formatOptionLabel($user);
                                }
                            }

                            return $results;
                        } catch (Throwable $e) {
                            Notification::make()
                                ->title('Gagal Mencari di SIPETRA')
                                ->body($e->getMessage())
                                ->danger()
                                ->send();

                            return [];
                        }
                    })
                    ->getOptionLabelUsing(function ($value, SipetraMasterService $service): ?string {
                        if (blank($value)) {
                            return null;
                        }

                        try {
                            $user = $service->findCachedBySipetraId((string) $value);

                            return $user ? $service->formatOptionLabel($user) : (string) $value;
                        } catch (Throwable) {
                            return (string) $value;
                        }
                    })
                    ->helperText(fn (SipetraMasterService $service): string => $service->isConfigured()
                        ? 'Mendukung pencarian NIP, email, bagian depan email (username), atau nama.'
                        : 'SIPETRA_API_TOKEN belum dikonfigurasi di .env.')
                    ->afterStateUpdated(function (?string $state, Set $set, SipetraMasterService $service): void {
                        if (blank($state)) {
                            $set('preview_name', null);
                            $set('preview_email', null);
                            $set('preview_nip', null);
                            $set('preview_jabatan', null);
                            $set('preview_status', null);

                            return;
                        }

                        try {
                            $sipetraUser = $service->findCachedBySipetraId($state);
                        } catch (Throwable) {
                            $sipetraUser = null;
                        }

                        if (! $sipetraUser) {
                            return;
                        }

                        $email = (string) ($sipetraUser['email'] ?? '');
                        $nip = ($sipetraUser['nip_baru'] ?? '') !== ''
                            ? (string) $sipetraUser['nip_baru']
                            : (string) ($sipetraUser['nip'] ?? '');

                        $existing = User::where('sipetra_id', $state)->first()
                            ?? ($email !== '' ? User::where('email', $email)->first() : null)
                            ?? ($nip !== '' ? User::where('nip', $nip)->first() : null);

                        $set('preview_name', $sipetraUser['name'] ?? '-');
                        $set('preview_email', $email !== '' ? $email : '-');
                        $set('preview_nip', $nip !== '' ? $nip : '-');
                        $set('preview_jabatan', ($sipetraUser['jabatan'] ?? '') !== '' ? $sipetraUser['jabatan'] : '-');
                        $set('preview_status', $existing
                            ? "Sudah terdaftar secara lokal ({$existing->email}) — data & role akan diperbarui."
                            : 'Belum terdaftar — akun baru akan dibuat otomatis.');
                    }),

                Grid::make(2)
                    ->schema([
                        Forms\Components\TextInput::make('preview_name')
                            ->label('Nama')
                            ->disabled()
                            ->dehydrated(false),
                        Forms\Components\TextInput::make('preview_email')
                            ->label('Email')
                            ->disabled()
                            ->dehydrated(false),
                        Forms\Components\TextInput::make('preview_nip')
                            ->label('NIP')
                            ->disabled()
                            ->dehydrated(false),
                        Forms\Components\TextInput::make('preview_jabatan')
                            ->label('Jabatan')
                            ->disabled()
                            ->dehydrated(false),
                        Forms\Components\TextInput::make('preview_status')
                            ->label('Status Akun Lokal')
                            ->disabled()
                            ->dehydrated(false)
                            ->columnSpanFull(),
                    ]),

                Forms\Components\Select::make('roles')
                    ->label('Role di Aplikasi')
                    ->options(fn (): array => Role::query()->orderBy('name')->pluck('name', 'name')->toArray())
                    ->multiple()
                    ->preload()
                    ->searchable()
                    ->default(fn (): array => Role::where('name', 'Pegawai BPS')->exists() ? ['Pegawai BPS'] : [])
                    ->required(),
            ])
            ->action(function (array $data, Actions\Action $action, SipetraMasterService $service): void {
                try {
                    $sipetraUser = $service->findBySipetraId((string) $data['sipetra_id']);
                    $result = $service->importUser($sipetraUser, $data['roles'] ?? ['Pegawai BPS']);
                    $user = $result['user'];

                    Notification::make()
                        ->title($result['created'] ? 'Pegawai Berhasil Ditambahkan' : 'Data Pegawai Diperbarui')
                        ->body("{$user->name} ({$user->email}) siap digunakan di aplikasi.")
                        ->success()
                        ->send();
                } catch (Throwable $e) {
                    Notification::make()
                        ->title('Gagal Menambahkan User dari SIPETRA')
                        ->body($e->getMessage())
                        ->danger()
                        ->send();

                    $action->halt();
                }
            });
    }

    /**
     * Method untuk membuat Tabs berdasarkan Role.
     */
    public function getTabs(): array
    {
        // PERBAIKAN: Tentukan peran mana saja yang ingin ditampilkan
        $rolesToDisplay = ['Calon Magang', 'Magang BPS', 'Pegawai BPS'];

        $tabs = [
            // Tab 'Semua' sekarang juga tidak akan menampilkan super_admin
            'all' => Tab::make('Semua Pengguna')
                ->modifyQueryUsing(fn(Builder $query) => $query->whereHas('roles', fn(Builder $query) => $query->whereIn('name', $rolesToDisplay)))
                ->badge(User::role($rolesToDisplay)->count()),
        ];

        // Buat satu tab untuk setiap role yang sudah ditentukan
        foreach ($rolesToDisplay as $roleName) {
            $tabs[$roleName] = Tab::make($roleName)
                ->modifyQueryUsing(function (Builder $query) use ($roleName) {
                    // Filter pengguna yang memiliki role ini
                    $query->whereHas('roles', function ($query) use ($roleName) {
                        $query->where('name', $roleName);
                    });
                })
                ->badge(User::role($roleName)->count())
                ->badgeColor('primary');
        }

        // Tab khusus untuk pengguna tanpa role
        $tabs['no_role'] = Tab::make('Tanpa Role')
            ->modifyQueryUsing(function (Builder $query) {
                $query->doesntHave('roles');
            })
            ->badge(User::doesntHave('roles')->count())
            ->badgeColor('danger');

        return $tabs;
    }
}
