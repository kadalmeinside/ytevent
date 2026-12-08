<?php

namespace App\Mail;

use App\Models\Payment;
use App\Models\SystemSetting;
use App\Models\Team;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class PaymentProofRejectedMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public Team $team,
        public Payment $payment,
        public string $reason
    ) {}

    public function envelope(): Envelope
    {
        $brand = SystemSetting::appName();

        return new Envelope(
            subject: "[{$brand}] Perhatian: Bukti Pembayaran Tim {$this->team->name} Perlu Revisi",
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.payment_rejected',
        );
    }
}

