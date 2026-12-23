<?php

namespace InnoGE\LaravelMsGraphMail;

use DateTimeImmutable;
use DateTimeZone;
use Exception;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use InnoGE\LaravelMsGraphMail\Exceptions\MissingMailReadWritePermissionException;
use InvalidArgumentException;
use LogicException;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Header\MetadataHeader;
use Symfony\Component\Mailer\Header\TagHeader;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\Header\HeaderInterface;
use Symfony\Component\Mime\Message;
use Symfony\Component\Mime\MessageConverter;
use Throwable;

class MicrosoftGraphTransport extends AbstractTransport
{
    public const SAVE_TO_SENT_ITEMS_METADATA = 'save-to-sent-items';

    public const DEFERRED_SEND_TIME_METADATA = 'deferred-send-time';

    protected const SIMPLE_SEND_LIMIT = 3_000_000;

    protected const LARGE_ATTACHMENT_SIZE = 3_000_000;

    public function __construct(
        protected MailApi $mailApi,
        protected bool $saveToSentItems = false,
        ?EventDispatcherInterface $dispatcher = null,
        ?LoggerInterface $logger = null
    ) {
        parent::__construct($dispatcher, $logger);
    }

    public function __toString(): string
    {
        return 'microsoft+graph+api://';
    }

    /**
     * @throws RequestException
     */
    protected function doSend(SentMessage $message): void
    {
        $originalMessage = $message->getOriginalMessage();
        if (! $originalMessage instanceof Message) {
            throw new LogicException(sprintf('Expected the original message to be an instance of %s, got %s.', Message::class, get_debug_type($originalMessage)));
        }

        $email = MessageConverter::toEmail($originalMessage);
        $envelope = $message->getEnvelope();

        $html = $this->bodyToString($email->getHtmlBody());

        $attachments = $this->prepareAttachments($email);
        $saveToSentItems = $this->shouldSaveToSentItems($email);
        $deferredSendTime = $this->deferredSendTime($email);

        $message = [
            'subject' => $email->getSubject(),
            'body' => [
                'contentType' => $html === null ? 'Text' : 'HTML',
                'content' => $html ?: $this->bodyToString($email->getTextBody()),
            ],
            'toRecipients' => $this->transformEmailAddresses($this->getRecipients($email, $envelope)),
            'ccRecipients' => $this->transformEmailAddresses(collect($email->getCc())),
            'bccRecipients' => $this->transformEmailAddresses(collect($email->getBcc())),
            'replyTo' => $this->transformEmailAddresses(collect($email->getReplyTo())),
            'sender' => $this->transformEmailAddress($envelope->getSender()),
        ];

        if ($deferredSendTime !== null) {
            $message['singleValueExtendedProperties'] = [
                ['id' => 'SystemTime 0x3FEF', 'value' => $deferredSendTime],
            ];
        }

        $from = $envelope->getSender()->getAddress();
        $headers = $this->getInternetMessageHeaders($email);

        if ($this->estimatedRequestSize($message, $attachments) > self::SIMPLE_SEND_LIMIT) {
            if (filled($headers)) {
                $message['internetMessageHeaders'] = $headers;
            }

            // A deferred message only reaches "Sent Items" once Exchange sends it, so it can't be removed here.
            $this->sendViaDraft($from, $message, $attachments, $saveToSentItems || $deferredSendTime !== null);

            return;
        }

        $message['attachments'] = array_map($this->toFileAttachment(...), $attachments);
        if (filled($headers)) {
            $message['internetMessageHeaders'] = $headers;
        }

        $this->mailApi->sendMail($from, [
            'message' => $message,
            'saveToSentItems' => $saveToSentItems,
        ]);
    }

    /**
     * @param  array<string, mixed>  $message
     * @param  list<array{name: string|null, contentType: string, body: string, contentId: string|null, isInline: bool}>  $attachments
     */
    protected function sendViaDraft(string $from, array $message, array $attachments, bool $saveToSentItems): void
    {
        try {
            ['id' => $messageId, 'internetMessageId' => $internetMessageId] = $this->mailApi->createDraftMessage($from, $message);
        } catch (RequestException $exception) {
            throw $exception->response->status() === 403 ? new MissingMailReadWritePermissionException($exception) : $exception;
        }

        try {
            foreach ($attachments as $attachment) {
                if (strlen($attachment['body']) > self::LARGE_ATTACHMENT_SIZE) {
                    $this->mailApi->uploadAttachment($from, $messageId, array_filter([
                        'attachmentType' => 'file',
                        'name' => $attachment['name'],
                        'size' => strlen($attachment['body']),
                        'contentType' => $attachment['contentType'],
                        'isInline' => $attachment['isInline'],
                        'contentId' => $attachment['contentId'],
                    ], fn (mixed $value): bool => $value !== null), $attachment['body']);
                } else {
                    $this->mailApi->addAttachment($from, $messageId, $this->toFileAttachment($attachment));
                }
            }

            $this->mailApi->sendDraftMessage($from, $messageId);
        } catch (Throwable $exception) {
            $this->deleteMessageQuietly($from, $messageId);

            throw $exception;
        }

        if (! $saveToSentItems) {
            $this->removeFromSentItems($from, $internetMessageId);
        }
    }

    protected function removeFromSentItems(string $from, string $internetMessageId): void
    {
        for ($attempt = 0; $attempt < 5; $attempt++) {
            if ($attempt > 0) {
                sleep(2);
            }

            try {
                $sentMessageId = $this->mailApi->findSentMessageId($from, $internetMessageId);
            } catch (Throwable $exception) {
                $this->getLogger()->warning('Failed to look up the sent Microsoft Graph message for deletion.', [
                    'internetMessageId' => $internetMessageId,
                    'exception' => $exception,
                ]);

                return;
            }

            if ($sentMessageId !== null) {
                $this->deleteMessageQuietly($from, $sentMessageId);

                return;
            }
        }

        $this->getLogger()->warning('Sent Microsoft Graph message did not appear in time; it remains in Sent Items.', [
            'internetMessageId' => $internetMessageId,
        ]);
    }

    protected function deleteMessageQuietly(string $from, string $messageId): void
    {
        try {
            $this->mailApi->permanentlyDeleteMessage($from, $messageId);
        } catch (Throwable $exception) {
            $this->getLogger()->warning('Failed to delete Microsoft Graph message.', [
                'messageId' => $messageId,
                'exception' => $exception,
            ]);
        }
    }

    /**
     * @return list<array{name: string|null, contentType: string, body: string, contentId: string|null, isInline: bool}>
     */
    protected function prepareAttachments(Email $email): array
    {
        $attachments = [];
        foreach ($email->getAttachments() as $attachment) {
            $headers = $attachment->getPreparedHeaders();
            $fileName = $headers->getHeaderParameter('Content-Disposition', 'filename');
            $contentIdHeaderBody = $headers->has('Content-ID') ? $headers->get('Content-ID')?->getBody() : null;
            $contentId = is_array($contentIdHeaderBody) ? ($contentIdHeaderBody[0] ?? null) : null;
            $contentId = is_string($contentId) && filled($contentId) ? $contentId : null;

            $attachments[] = [
                'name' => $fileName ?? $contentId,
                'contentType' => implode('/', [$attachment->getMediaType(), $attachment->getMediaSubtype()]),
                'body' => $attachment->getBody(),
                'contentId' => $contentId ?? $fileName,
                'isInline' => $headers->getHeaderBody('Content-Disposition') === 'inline',
            ];
        }

        return $attachments;
    }

    /**
     * @param  array{name: string|null, contentType: string, body: string, contentId: string|null, isInline: bool}  $attachment
     * @return array{'@odata.type': string, name: string|null, contentType: string, contentBytes: string, contentId: string|null, isInline: bool}
     */
    protected function toFileAttachment(array $attachment): array
    {
        return [
            '@odata.type' => '#microsoft.graph.fileAttachment',
            'name' => $attachment['name'],
            'contentType' => $attachment['contentType'],
            'contentBytes' => base64_encode($attachment['body']),
            'contentId' => $attachment['contentId'],
            'isInline' => $attachment['isInline'],
        ];
    }

    /**
     * @param  array<string, mixed>  $message
     * @param  list<array{name: string|null, contentType: string, body: string, contentId: string|null, isInline: bool}>  $attachments
     */
    protected function estimatedRequestSize(array $message, array $attachments): int
    {
        $attachmentBytes = 0;
        foreach ($attachments as $attachment) {
            $attachmentBytes += (int) ceil(strlen($attachment['body']) / 3) * 4 + 200;
        }

        return strlen((string) json_encode($message)) + $attachmentBytes;
    }

    protected function shouldSaveToSentItems(Email $email): bool
    {
        $header = $email->getHeaders()->get('X-Metadata-'.self::SAVE_TO_SENT_ITEMS_METADATA);

        if ($header instanceof MetadataHeader) {
            return filter_var($header->getValue(), FILTER_VALIDATE_BOOLEAN);
        }

        return $this->saveToSentItems;
    }

    /**
     * The PidTagDeferredSendTime value Exchange holds the message until, in UTC.
     *
     * @throws InvalidArgumentException
     */
    protected function deferredSendTime(Email $email): ?string
    {
        $header = $email->getHeaders()->get('X-Metadata-'.self::DEFERRED_SEND_TIME_METADATA);

        if (! $header instanceof MetadataHeader || blank($header->getValue())) {
            return null;
        }

        try {
            $time = new DateTimeImmutable($header->getValue());
        } catch (Exception $exception) {
            throw new InvalidArgumentException('Expected the '.self::DEFERRED_SEND_TIME_METADATA.' metadata to be a valid date and time.', previous: $exception);
        }

        return $time->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
    }

    /**
     * @param  resource|string|null  $body
     */
    protected function bodyToString(mixed $body): ?string
    {
        if (is_string($body) || $body === null) {
            return $body;
        }

        return stream_get_contents($body) ?: null;
    }

    /**
     * @param  Collection<array-key, Address>  $recipients
     * @return array<array-key, array{emailAddress: array{address: string}}>
     */
    protected function transformEmailAddresses(Collection $recipients): array
    {
        return $recipients
            ->map(fn (Address $recipient) => $this->transformEmailAddress($recipient))
            ->all();
    }

    /**
     * @return array{emailAddress: array{address: string}}
     */
    protected function transformEmailAddress(Address $address): array
    {
        return [
            'emailAddress' => [
                'address' => $address->getAddress(),
            ],
        ];
    }

    /**
     * @return Collection<array-key, Address>
     */
    protected function getRecipients(Email $email, Envelope $envelope): Collection
    {
        return collect($envelope->getRecipients())
            ->filter(fn (Address $address) => ! in_array($address, array_merge($email->getCc(), $email->getBcc()), true));
    }

    /**
     * @return list<array{name: string, value: string}>|null
     */
    protected function getInternetMessageHeaders(Email $email): ?array
    {
        $headers = [];
        foreach ($email->getHeaders()->all() as $header) {
            if ($header instanceof MetadataHeader || $header instanceof TagHeader) {
                continue;
            }

            if ($header instanceof HeaderInterface && Str::startsWith($header->getName(), 'X-')) {
                $headers[] = ['name' => $header->getName(), 'value' => $header->getBodyAsString()];
            }
        }

        return $headers ?: null;
    }
}
