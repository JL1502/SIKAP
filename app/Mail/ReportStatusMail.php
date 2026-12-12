<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class ReportStatusMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public string $status,
        public string $type,
        public string $targetId
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'Update on Your SIKAP Report',
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'mail.report_status',
        );
    }
}
