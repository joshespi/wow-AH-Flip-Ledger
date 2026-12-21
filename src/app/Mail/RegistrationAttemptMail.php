<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** Sign-up with an address that already has an account: tell the owner instead of the visitor. */
class RegistrationAttemptMail extends Mailable
{
    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Sign-up attempt with your address · '.config('app.name'));
    }

    public function content(): Content
    {
        return new Content(text: 'mail.registration-attempt', with: [
            'login' => route('login'),
            'reset' => route('password.request'),
        ]);
    }
}
