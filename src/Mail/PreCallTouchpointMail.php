<?php

namespace VentureDrake\LaravelCrm\Mail;

use Closure;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;
use Symfony\Component\Mime\Email;

class PreCallTouchpointMail extends Mailable
{
    use Queueable, SerializesModels;

    /**
     * @param  array<int, string>  $threadMessageIds
     * @param  array<int, string>  $attachmentPaths
     */
    public function __construct(
        public string $emailSubject,
        public string $emailBody,
        public string $generatedMessageId,
        public bool $isReply = false,
        public array $threadMessageIds = [],
        public array $attachmentPaths = [],
        public ?string $fromAddress = null,
        public ?string $fromName = null,
        protected ?Closure $onSymfonyEmailBuilt = null,
    ) {}

    public function build(): self
    {
        $this->subject($this->emailSubject)
            ->text('laravel-crm::mail.pre-call-touchpoint', [
                'bodyText' => $this->emailBody,
            ]);

        if ($this->fromAddress) {
            $this->from($this->fromAddress, $this->fromName ?: null);
        }

        foreach ($this->attachmentPaths as $path) {
            if (is_string($path) && $path !== '' && is_file($path)) {
                $this->attach($path);
            }
        }

        $this->withSymfonyMessage(function (Email $email): void {
            $headers = $email->getHeaders();

            $cleanMessageId = trim($this->generatedMessageId, " \t\r\n<>");
            if ($cleanMessageId !== '') {
                $headers->remove('Message-ID');
                $headers->addIdHeader('Message-ID', $cleanMessageId);
            }

            if ($this->isReply && $this->threadMessageIds !== []) {
                $cleanIds = array_values(array_filter(array_map(
                    static fn (string $id): string => trim($id, " \t\r\n<>"),
                    $this->threadMessageIds
                )));

                if ($cleanIds !== []) {
                    $inReplyTo = end($cleanIds);
                    $headers->remove('In-Reply-To');
                    $headers->addIdHeader('In-Reply-To', $inReplyTo);

                    $headers->remove('References');
                    $headers->addIdHeader('References', $cleanIds);
                }
            }

            if ($this->onSymfonyEmailBuilt) {
                ($this->onSymfonyEmailBuilt)($email);
            }
        });

        return $this;
    }
}
