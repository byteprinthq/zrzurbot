<?php

declare(strict_types=1);

namespace ZrzurBot;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** The e-mail that takes over when Zrzur cannot deliver. Already in the person's language. */
final class Letter extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(private readonly string $subject, private readonly string $text, private readonly string $button, private readonly string $url)
    {
        $this->onQueue('standard');
    }

    /** @return list<string> */
    public function via(): array
    {
        return ['mail'];
    }

    public function toMail(): MailMessage
    {
        // What people wrote is text, never markup of the letter.
        return (new MailMessage)->subject($this->subject)->greeting($this->subject)->line(new \Illuminate\Support\HtmlString(e($this->text)))->action($this->button, $this->url)->salutation(config('app.name'));
    }
}
