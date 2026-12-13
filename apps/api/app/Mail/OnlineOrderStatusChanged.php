<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class OnlineOrderStatusChanged extends Mailable
{
    use Queueable;
    use SerializesModels;

    public function __construct(
        public readonly string $customerName,
        public readonly string $orderReference,
        public readonly string $eventTitle,
        public readonly string $eventDescription,
        public readonly string $statusLabel,
        public readonly string $trackingUrl,
        public readonly float $total,
        public readonly string $currency,
    ) {
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'Mise à jour de votre commande '.strtoupper(substr($this->orderReference, -8)),
        );
    }

    public function content(): Content
    {
        return new Content(view: 'emails.online-order-status-changed');
    }
}
