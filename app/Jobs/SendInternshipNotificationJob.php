<?php

namespace App\Jobs;

use App\Models\Internship;
use App\Services\WhatsappService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class SendInternshipNotificationJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    protected int $internshipId;

    /**
     * Terima ID pendaftar.
     */
    public function __construct(int $internshipId)
    {
        $this->internshipId = $internshipId;
    }

    /**
     * Execute the job.
     */
    public function handle(): void
    {
        $internship = Internship::find($this->internshipId);

        if (!$internship) {
            return;
        }

        $rawNumbers = (string) config('services.openwa.admin_numbers', '');
        $adminNumbers = array_filter(array_map('trim', explode(',', $rawNumbers)));

        if (empty($adminNumbers)) {
            return;
        }

        $notificationData = [
            'name' => $internship->full_name,
            'email' => $internship->email,
            'instansi' => $internship->school_name,
            'durasi' => $internship->formattedPeriod(),
            'motivasi' => $internship->motivation ?: '-',
            'keterampilan' => $internship->skills ?: '-',
        ];

        foreach ($adminNumbers as $number) {
            WhatsappService::sendInternshipNotification($number, $notificationData);
        }
    }
}
