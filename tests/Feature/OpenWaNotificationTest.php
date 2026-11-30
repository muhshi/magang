<?php

namespace Tests\Feature;

use App\Jobs\SendInternshipAcceptedWhatsappJob;
use App\Jobs\SendInternshipNotificationJob;
use App\Models\Internship;
use App\Models\User;
use App\Services\WhatsappService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class OpenWaNotificationTest extends TestCase
{
    use RefreshDatabase;

    public function test_format_chat_id_normalizes_indonesian_phone_numbers(): void
    {
        $this->assertSame('6281234567890@c.us', WhatsappService::formatChatId('0812-3456-7890'));
        $this->assertSame('6281234567890@c.us', WhatsappService::formatChatId('+62 812 3456 7890'));
        $this->assertSame('6281234567890@c.us', WhatsappService::formatChatId('81234567890'));
        $this->assertSame('6281234567890@c.us', WhatsappService::formatChatId('6281234567890@c.us'));
        $this->assertNull(WhatsappService::formatChatId(''));
        $this->assertNull(WhatsappService::formatChatId('---'));
    }

    public function test_is_session_connected_calls_openwa_status_endpoint_with_api_key(): void
    {
        config()->set('services.openwa.url', 'http://openwa-api:2785');
        config()->set('services.openwa.session_id', 'wa-dspot-pst');
        config()->set('services.openwa.api_key', 'test-secret-key');

        Http::fake([
            'http://openwa-api:2785/api/sessions/wa-dspot-pst/status' => Http::response([
                'status' => 'connected',
                'connected' => true,
            ], 200),
        ]);

        $this->assertTrue(WhatsappService::isSessionConnected());

        Http::assertSent(function (Request $request) {
            return $request->method() === 'GET'
                && $request->url() === 'http://openwa-api:2785/api/sessions/wa-dspot-pst/status'
                && $request->hasHeader('X-API-Key', 'test-secret-key');
        });
    }

    public function test_send_internship_notification_job_posts_to_openwa_for_each_admin(): void
    {
        config()->set('services.openwa.url', 'http://openwa-api:2785');
        config()->set('services.openwa.session_id', 'wa-dspot-pst');
        config()->set('services.openwa.api_key', 'test-secret-key');
        config()->set('services.openwa.admin_numbers', '085293073430, 6285399590905');

        Http::fake([
            'http://openwa-api:2785/api/sessions/wa-dspot-pst/messages/send-text' => Http::response([
                'messageId' => 'msg-1',
            ], 201),
        ]);

        Role::firstOrCreate(['name' => 'Calon Magang', 'guard_name' => 'web']);
        $user = User::factory()->create();

        $internship = Internship::create([
            'user_id' => $user->id,
            'full_name' => 'Budi Santoso',
            'birth_place' => 'Demak',
            'birth_date' => '2004-05-01',
            'gender' => 'L',
            'address' => 'Jl. Sultan Fatah No. 1',
            'phone' => '081234567890',
            'email' => 'budi@example.com',
            'school_name' => 'Universitas Diponegoro',
            'education_level' => 'S1',
            'jurusan' => 'Statistika',
            'program_studi' => 'Statistika',
            'fakultas' => 'FSM',
            'nim' => '24050122120001',
            'start_date' => '2026-12-01',
            'end_date' => '2027-01-31',
            'letter_file' => 'magang/letter/surat.pdf',
            'photo_file' => 'magang/photo/foto.jpg',
            'motivation' => 'Belajar statistik terapan',
            'skills' => 'Python, Excel',
            'status' => 'pending',
        ]);

        (new SendInternshipNotificationJob($internship->id))->handle();

        Http::assertSentCount(2);
        Http::assertSent(fn (Request $r) =>
            $r->url() === 'http://openwa-api:2785/api/sessions/wa-dspot-pst/messages/send-text'
            && $r->hasHeader('X-API-Key', 'test-secret-key')
            && $r['chatId'] === '6285293073430@c.us'
            && str_contains($r['text'], 'Budi Santoso')
            && str_contains($r['text'], 'Universitas Diponegoro')
        );
        Http::assertSent(fn (Request $r) => $r['chatId'] === '6285399590905@c.us');
    }

    public function test_send_internship_accepted_whatsapp_job_sends_to_applicant_only_when_accepted(): void
    {
        config()->set('services.openwa.url', 'http://openwa-api:2785');
        config()->set('services.openwa.session_id', 'wa-dspot-pst');
        config()->set('services.openwa.api_key', 'test-secret-key');

        Http::fake([
            'http://openwa-api:2785/api/sessions/wa-dspot-pst/messages/send-text' => Http::response([
                'messageId' => 'msg-2',
            ], 201),
        ]);

        Role::firstOrCreate(['name' => 'Calon Magang', 'guard_name' => 'web']);
        $user = User::factory()->create();

        $internship = Internship::create([
            'user_id' => $user->id,
            'full_name' => 'Siti Aminah',
            'birth_place' => 'Demak',
            'birth_date' => '2004-06-15',
            'gender' => 'P',
            'address' => 'Jl. Pemuda No. 10',
            'phone' => '081998877665',
            'email' => 'siti@example.com',
            'school_name' => 'UNNES',
            'education_level' => 'S1',
            'jurusan' => 'Matematika',
            'program_studi' => 'Matematika',
            'fakultas' => 'FMIPA',
            'nim' => '4111422001',
            'start_date' => '2026-12-01',
            'end_date' => '2027-01-31',
            'letter_file' => 'magang/letter/surat.pdf',
            'photo_file' => 'magang/photo/foto.jpg',
            'status' => 'pending',
        ]);

        // Pending should not send accepted notification
        (new SendInternshipAcceptedWhatsappJob($internship->id))->handle();
        Http::assertNothingSent();

        // Accepted should send to normalized applicant phone
        $internship->update(['status' => 'accepted']);
        (new SendInternshipAcceptedWhatsappJob($internship->id))->handle();

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $r) =>
            $r->url() === 'http://openwa-api:2785/api/sessions/wa-dspot-pst/messages/send-text'
            && $r->hasHeader('X-API-Key', 'test-secret-key')
            && $r['chatId'] === '6281998877665@c.us'
            && str_contains($r['text'], 'Siti Aminah')
            && str_contains($r['text'], 'DITERIMA')
        );
    }
}
