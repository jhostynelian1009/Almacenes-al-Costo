<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * Not queueable on purpose: a queued copy would store the plain code.
 */
class OrderRecoveryCodeMail extends Mailable
{
    public function __construct(
        public readonly string $code,
        public readonly string $orderReference,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Código para recuperar tu pedido | Almacenes al Costo');
    }

    public function content(): Content
    {
        return new Content(markdown: 'mail.order-recovery-code');
    }
}
