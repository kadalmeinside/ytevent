<?php

namespace App\Mail;

use App\Models\Event;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class EventAnnouncementMail extends Mailable
{
    use Queueable, SerializesModels;

    /**
     * @param  array<int, string>  $checklistItems
     * @param  array<int, string>  $participantNames
     */
    public function __construct(
        public Event $event,
        public string $emailSubject,
        public ?string $additionalInfo = null,
        public array $checklistItems = [],
        public bool $includeRegulationLink = true,
        public ?string $recipientName = null,
        public array $participantNames = [],
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: $this->emailSubject,
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.event_announcement',
            with: [
                'regulationUrl' => $this->includeRegulationLink ? $this->event->regulation_pdf_url : null,
                'portalUrl' => $this->event->isIndividual()
                    ? route('manager.dashboard', ['view' => 'participants'])
                    : route('manager.dashboard'),
                'eventDetailUrl' => route('events.show', ['event' => $this->event->slug]),
            ],
        );
    }
}
