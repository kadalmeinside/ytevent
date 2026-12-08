<?php

namespace App\Mail;

use App\Models\AuditionParticipant;
use App\Models\Event;
use App\Services\AuditionBibPdfService;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class EventAnnouncementMail extends Mailable
{
    use Queueable, SerializesModels;

    /**
     * @param  array<int, string>  $checklistItems
     * @param  array<int, string>  $participantNames
     * @param  array<int, int>  $participantIds
     */
    public function __construct(
        public Event $event,
        public string $emailSubject,
        public ?string $additionalInfo = null,
        public array $checklistItems = [],
        public bool $includeRegulationLink = true,
        public ?string $recipientName = null,
        public array $participantNames = [],
        public bool $attachDigitalPass = false,
        public array $participantIds = [],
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

    /**
     * @return array<int, Attachment>
     */
    public function attachments(): array
    {
        if (! $this->attachDigitalPass || ! $this->event->isIndividual() || empty($this->participantIds)) {
            return [];
        }

        $pdfService = app(AuditionBibPdfService::class);
        $participants = AuditionParticipant::query()
            ->with(['event', 'eventSession', 'latestPayment'])
            ->where('event_id', $this->event->id)
            ->whereIn('id', $this->participantIds)
            ->get();

        $attachments = [];
        foreach ($participants as $participant) {
            if (! $participant->canDownloadBib()) {
                continue;
            }

            $cleanName = preg_replace('/[^A-Za-z0-9_-]/', '_', $participant->full_name);
            $ticketId = $participant->registration_number ?: ('PASS-' . $participant->id);
            $fileName = sprintf('DIGITAL-PASS-%s-%s.pdf', $ticketId, $cleanName);

            $attachments[] = Attachment::fromData(
                fn () => $pdfService->generateBibPdf($participant)->output(),
                $fileName
            )->withMime('application/pdf');
        }

        return $attachments;
    }
}
