<?php

namespace App\Mail;

use App\Models\AuditionParticipant;
use App\Models\SystemSetting;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class AuditionScreeningResultMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public AuditionParticipant $participant,
        public string $status,
        public ?string $notes = null,
    ) {}

    public function envelope(): Envelope
    {
        $brand = SystemSetting::appName();
        $subject = $this->status === 'passed'
            ? "[{$brand}] Berkas Disahkan! Digital Pass {$this->participant->full_name} Resmi Aktif"
            : "[{$brand}] Perlu Revisi Berkas Audisi - {$this->participant->full_name}";

        return new Envelope(subject: $subject);
    }

    public function content(): Content
    {
        $this->participant->loadMissing(['event', 'eventSession']);

        return new Content(
            view: 'emails.audition_screening_result',
            with: [
                'isPassed' => $this->status === 'passed',
                'eventName' => $this->participant->event?->name ?? 'Event Audisi',
                'sessionName' => $this->participant->eventSession?->session_name,
                'portalUrl' => route('manager.dashboard', ['view' => 'participants']),
            ],
        );
    }
}
