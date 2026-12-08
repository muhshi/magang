<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;

class SipetraMasterService
{
    private const CACHE_KEY = 'sipetra_master_users_all';
    private const CACHE_TTL_MINUTES = 5;

    /**
     * Cek apakah konfigurasi koneksi Master Data API SIPETRA sudah lengkap.
     */
    public function isConfigured(): bool
    {
        return filled(config('services.sipetra.base_url'))
            && filled(config('services.sipetra.api_token'));
    }

    /**
     * Ambil daftar user dari SIPETRA Master Data API (dengan cache singkat).
     *
     * @return array<int, array<string, mixed>>
     */
    public function fetchUsers(bool $fresh = false): array
    {
        if (! $this->isConfigured()) {
            throw new RuntimeException('Konfigurasi SIPETRA_BASE_URL atau SIPETRA_API_TOKEN belum diisi di .env.');
        }

        if ($fresh) {
            Cache::forget(self::CACHE_KEY);
        }

        return Cache::remember(
            self::CACHE_KEY,
            now()->addMinutes(self::CACHE_TTL_MINUTES),
            fn (): array => $this->requestAllUsers()
        );
    }

    /**
     * Cari user SIPETRA berdasarkan NIP, email, username email, atau nama.
     *
     * @return array<int, array<string, mixed>>
     */
    public function searchUsers(string $query = '', int $limit = 30): array
    {
        $users = $this->fetchUsers();
        $needle = mb_strtolower(trim($query));

        $filtered = $needle === ''
            ? array_filter($users, fn (array $user): bool => (bool) ($user['is_active'] ?? true))
            : array_filter($users, fn (array $user): bool => $this->matchesQuery($user, $needle));

        $filtered = array_values($filtered);

        usort($filtered, function (array $a, array $b) use ($needle): int {
            return $this->rankCandidate($b, $needle) <=> $this->rankCandidate($a, $needle);
        });

        return array_slice($filtered, 0, $limit);
    }

    /**
     * Ambil detail satu user dari SIPETRA secara real-time berdasarkan sipetra_id.
     *
     * @return array<string, mixed>
     */
    public function findBySipetraId(string $sipetraId): array
    {
        if (! $this->isConfigured()) {
            throw new RuntimeException('Konfigurasi SIPETRA_BASE_URL atau SIPETRA_API_TOKEN belum diisi di .env.');
        }

        try {
            $response = $this->httpClient()->get('/api/master/users/' . urlencode($sipetraId));
        } catch (ConnectionException $e) {
            throw new RuntimeException('Tidak dapat terhubung ke server SIPETRA.', 0, $e);
        }

        $this->ensureSuccess($response->status(), 'Gagal mengambil detail user dari SIPETRA.');

        $payload = $response->json('data') ?? $response->json();

        if (! is_array($payload) || empty($payload['sipetra_id'])) {
            throw new RuntimeException('Format respons data user SIPETRA tidak valid.');
        }

        return $payload;
    }

    /**
     * Cari detail user dari cache lokal hasil pencarian tanpa request tambahan (untuk preview UI).
     *
     * @return array<string, mixed>|null
     */
    public function findCachedBySipetraId(string $sipetraId): ?array
    {
        foreach ($this->fetchUsers() as $user) {
            if ((string) ($user['sipetra_id'] ?? '') === $sipetraId) {
                return $user;
            }
        }

        return null;
    }

    /**
     * Format label tampilan opsi user SIPETRA untuk dropdown Filament.
     *
     * @param  array<string, mixed>  $sipetraUser
     */
    public function formatOptionLabel(array $sipetraUser): string
    {
        $name = $sipetraUser['name'] ?? '-';
        $nip = $sipetraUser['nip_baru'] ?: ($sipetraUser['nip'] ?? null);
        $email = $sipetraUser['email'] ?? '-';

        $tags = [];
        if (($sipetraUser['identity_type'] ?? null) === 'mitra') {
            $tags[] = 'Mitra';
        }
        if (array_key_exists('is_active', $sipetraUser) && ! $sipetraUser['is_active']) {
            $tags[] = 'Nonaktif';
        }

        $suffix = $tags ? ' [' . implode(', ', $tags) . ']' : '';
        $nipLabel = $nip ?: 'Tanpa NIP';

        return "{$name} — {$nipLabel} ({$email}){$suffix}";
    }

    /**
     * Simpan atau perbarui user lokal dari data master SIPETRA.
     *
     * @param  array<string, mixed>  $sipetraUser
     * @param  array<int, string>  $roleNames
     * @return array{user: User, created: bool}
     */
    public function importUser(array $sipetraUser, array $roleNames = ['Pegawai BPS']): array
    {
        $sipetraId = (string) ($sipetraUser['sipetra_id'] ?? '');
        $email = trim((string) ($sipetraUser['email'] ?? ''));
        $nip = $this->resolveNip($sipetraUser);

        if ($sipetraId === '' || $email === '') {
            throw new RuntimeException('Data user SIPETRA tidak lengkap (sipetra_id atau email kosong).');
        }

        return DB::transaction(function () use ($sipetraUser, $sipetraId, $email, $nip, $roleNames): array {
            $user = User::where('sipetra_id', $sipetraId)->first()
                ?? User::where('email', $email)->first()
                ?? ($nip !== null ? User::where('nip', $nip)->first() : null);

            $attributes = [
                'sipetra_id' => $sipetraId,
                'name' => (string) ($sipetraUser['name'] ?? $email),
                'email' => $email,
                'nip' => $nip,
                'jabatan' => $sipetraUser['jabatan'] ?? null,
            ];

            $created = false;

            if ($user) {
                $user->fill($attributes);
                if (! $user->email_verified_at) {
                    $user->email_verified_at = now();
                }
                $user->save();
            } else {
                $user = new User($attributes);
                $user->password = Hash::make(Str::random(32));
                $user->email_verified_at = now();
                $user->save();
                $created = true;
            }

            if ($roleNames !== [] && method_exists($user, 'syncRoles')) {
                if ($created) {
                    $user->syncRoles($roleNames);
                } else {
                    $user->assignRole($roleNames);
                }
            }

            return [
                'user' => $user,
                'created' => $created,
            ];
        });
    }

    /**
     * Ambil seluruh halaman user dari /api/master/users.
     *
     * @return array<int, array<string, mixed>>
     */
    private function requestAllUsers(): array
    {
        $allUsers = [];
        $page = 1;

        do {
            try {
                $response = $this->httpClient()->get('/api/master/users', [
                    'page' => $page,
                    'per_page' => 500,
                ]);
            } catch (ConnectionException $e) {
                throw new RuntimeException('Tidak dapat terhubung ke server SIPETRA.', 0, $e);
            }

            $this->ensureSuccess($response->status(), 'Gagal mengambil daftar user dari SIPETRA.');

            $payload = $response->json();
            $rows = $payload['data'] ?? [];
            if (is_array($rows)) {
                array_push($allUsers, ...$rows);
            }

            $lastPage = (int) ($payload['meta']['last_page'] ?? 1);
            $page++;
        } while ($page <= $lastPage);

        return $allUsers;
    }

    private function httpClient(): PendingRequest
    {
        $baseUrl = rtrim((string) config('services.sipetra.base_url'), '/');
        $token = (string) config('services.sipetra.api_token');

        return Http::baseUrl($baseUrl)
            ->withToken($token)
            ->acceptJson()
            ->timeout(10);
    }

    private function ensureSuccess(int $status, string $defaultMessage): void
    {
        if ($status >= 200 && $status < 300) {
            return;
        }

        if (in_array($status, [401, 403], true)) {
            throw new RuntimeException('Token API SIPETRA tidak valid atau tidak memiliki izin akses Master Data.');
        }

        if ($status === 404) {
            throw new RuntimeException('Data pengguna tidak ditemukan di SIPETRA.');
        }

        throw new RuntimeException("{$defaultMessage} (HTTP {$status})");
    }

    /**
     * @param  array<string, mixed>  $user
     */
    private function matchesQuery(array $user, string $needle): bool
    {
        $fields = [
            $user['nip'] ?? '',
            $user['nip_baru'] ?? '',
            $user['email'] ?? '',
            $user['name'] ?? '',
            $user['sobat_id'] ?? '',
        ];

        foreach ($fields as $value) {
            if ($value !== '' && str_contains(mb_strtolower((string) $value), $needle)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Prioritaskan pegawai aktif dan kecocokan persis NIP/email/username.
     *
     * @param  array<string, mixed>  $user
     */
    private function rankCandidate(array $user, string $needle): int
    {
        $score = 0;

        if (($user['is_active'] ?? true) === true) {
            $score += 100;
        }

        if (($user['identity_type'] ?? null) === 'pegawai') {
            $score += 50;
        }

        if ($needle !== '') {
            $email = mb_strtolower((string) ($user['email'] ?? ''));
            $emailUsername = $email !== '' ? strstr($email, '@', true) ?: $email : '';
            $nip = mb_strtolower((string) ($user['nip'] ?? ''));
            $nipBaru = mb_strtolower((string) ($user['nip_baru'] ?? ''));

            if ($needle === $nip || $needle === $nipBaru || $needle === $email || $needle === $emailUsername) {
                $score += 200;
            }
        }

        return $score;
    }

    /**
     * @param  array<string, mixed>  $sipetraUser
     */
    private function resolveNip(array $sipetraUser): ?string
    {
        $nipBaru = trim((string) ($sipetraUser['nip_baru'] ?? ''));
        $nipLama = trim((string) ($sipetraUser['nip'] ?? ''));
        $nip = $nipBaru !== '' ? $nipBaru : $nipLama;

        return $nip !== '' ? $nip : null;
    }
}
