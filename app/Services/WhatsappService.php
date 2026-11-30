<?php

namespace App\Services;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class WhatsappService
{
    /**
     * Cek status koneksi session WhatsApp pada OpenWA.
     */
    public static function isSessionConnected(): bool
    {
        try {
            $sessionId = urlencode(self::getSession());
            $response = self::client()->get(self::getBaseUrl() . "/api/sessions/{$sessionId}/status");

            if (!$response->successful()) {
                return false;
            }

            return $response->json('connected') === true
                || $response->json('status') === 'connected';
        } catch (\Throwable $e) {
            Log::warning('OpenWA isSessionConnected gagal: ' . $e->getMessage());

            return false;
        }
    }

    protected static function getBaseUrl(): string
    {
        return rtrim((string) config('services.openwa.url', 'http://openwa-api:2785'), '/');
    }

    protected static function getSession(): string
    {
        return (string) config('services.openwa.session_id', 'wa-dspot-pst');
    }

    protected static function getApiKey(): ?string
    {
        $apiKey = config('services.openwa.api_key');

        return is_string($apiKey) && $apiKey !== '' ? $apiKey : null;
    }

    protected static function client(): PendingRequest
    {
        $request = Http::timeout(10)->acceptJson();

        if ($apiKey = self::getApiKey()) {
            $request = $request->withHeaders(['X-API-Key' => $apiKey]);
        }

        return $request;
    }

    /**
     * Normalisasi nomor HP Indonesia menjadi format chatId OpenWA (628xxx@c.us).
     */
    public static function formatChatId(string $phone): ?string
    {
        $trimmed = trim($phone);
        if ($trimmed === '') {
            return null;
        }

        if (str_ends_with($trimmed, '@c.us') || str_ends_with($trimmed, '@g.us')) {
            return $trimmed;
        }

        $digits = preg_replace('/[^0-9]/', '', $trimmed);
        if ($digits === null || $digits === '') {
            return null;
        }

        if (str_starts_with($digits, '0')) {
            $digits = '62' . substr($digits, 1);
        } elseif (str_starts_with($digits, '8')) {
            $digits = '62' . $digits;
        }

        return $digits . '@c.us';
    }

    public static function sendText(string $to, string $message): bool
    {
        $chatId = self::formatChatId($to);
        if ($chatId === null) {
            Log::warning("OpenWA sendText dibatalkan: nomor tujuan tidak valid ({$to})");

            return false;
        }

        Log::info("OpenWA sendText ke {$chatId}");

        return self::postMessage('send-text', [
            'chatId' => $chatId,
            'text' => $message,
        ]);
    }

    public static function sendImage(string $to, string $caption, string $imageUrl): bool
    {
        return self::sendMedia('send-image', $to, [
            'url' => $imageUrl,
            'caption' => $caption,
        ]);
    }

    public static function sendDocument(string $to, string $caption, string $documentUrl, string $documentName): bool
    {
        return self::sendMedia('send-document', $to, [
            'url' => $documentUrl,
            'filename' => $documentName,
            'caption' => $caption,
        ]);
    }

    protected static function sendMedia(string $endpoint, string $to, array $payload): bool
    {
        $chatId = self::formatChatId($to);
        if ($chatId === null) {
            Log::warning("OpenWA {$endpoint} dibatalkan: nomor tujuan tidak valid ({$to})");

            return false;
        }

        return self::postMessage($endpoint, array_merge(['chatId' => $chatId], $payload));
    }

    protected static function postMessage(string $endpoint, array $payload): bool
    {
        $sessionId = urlencode(self::getSession());
        $url = self::getBaseUrl() . "/api/sessions/{$sessionId}/messages/{$endpoint}";

        try {
            $response = self::client()->post($url, $payload);

            if (!$response->successful()) {
                Log::error("OpenWA {$endpoint} gagal (HTTP {$response->status()}): " . $response->body());

                return false;
            }

            return true;
        } catch (\Throwable $e) {
            Log::error("OpenWA {$endpoint} exception: " . $e->getMessage());

            return false;
        }
    }

    /**
     * Kirim notifikasi WA ke admin saat ada pendaftaran magang baru.
     */
    public static function sendInternshipNotification(string $adminNumber, array $data): bool
    {
        Log::info('📨 Fungsi sendInternshipNotification() dipanggil');

        $text = "[MANGGA MUDA APP]\n"
            . "*[TIDAK PERLU DIBALAS]*\n\n"
            . "📄 *Pendaftaran Magang Baru*\n\n"
            . "*Nama:* {$data['name']}\n"
            . "*Email:* {$data['email']}\n"
            . "*Instansi:* {$data['instansi']}\n"
            . "*Durasi:* {$data['durasi']}\n"
            . "*Motivasi:* {$data['motivasi']}\n"
            . "*Keterampilan:* {$data['keterampilan']}\n"
            . "Untuk info lebih lengkap kunjungi https://magang.bpsdemak.com/admin\n"
            . "*Ini adalah pesan otomatis dari aplikasi MANGGA MUDA BPS DEMAK, tidak perlu dibalas.";

        return self::sendText($adminNumber, $text);
    }

    /**
     * Kirim notifikasi WA ke pendaftar saat status pendaftaran magang diterima.
     */
    public static function sendInternshipAcceptedNotification(string $applicantPhone, array $data): bool
    {
        Log::info('📨 Fungsi sendInternshipAcceptedNotification() dipanggil');

        $text = "[MANGGA MUDA APP]\n"
            . "*[TIDAK PERLU DIBALAS]*\n\n"
            . "Halo *{$data['name']}*,\n\n"
            . "Selamat! Pendaftaran magang Anda di *BPS Kabupaten Demak* telah *DITERIMA*.\n\n"
            . "*Asal Instansi:* {$data['instansi']}\n"
            . "*Periode Magang:* {$data['durasi']}\n";

        if (!empty($data['note'])) {
            $text .= "*Catatan Admin:* {$data['note']}\n";
        }

        $text .= "\nSilakan cek email Anda untuk mengunduh Surat Penerimaan resmi dan login ke https://magang.bpsdemak.com/admin untuk melakukan presensi serta melihat penugasan.\n"
            . "*Ini adalah pesan otomatis dari aplikasi MANGGA MUDA BPS DEMAK, tidak perlu dibalas.";

        return self::sendText($applicantPhone, $text);
    }
}
