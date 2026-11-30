<?php

namespace App\Jobs;

use App\Models\Internship;
use App\Services\WhatsappService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class SendInternshipAcceptedWhatsappJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    protected int $internshipId;

    /**
     * Terima ID pendaftar yang diterima.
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

        if (!$internship || $internship->status !== 'accepted' || empty($internship->phone)) {
            return;
        }

        WhatsappService::sendInternshipAcceptedNotification($internship->phone, [
            'name' => $internship->full_name,
            'instansi' => $internship->school_name,
            'durasi' => $internship->formattedPeriod(),
            'note' => $internship->note ?? null,
        ]);
    }
}
