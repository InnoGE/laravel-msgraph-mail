<?php

namespace InnoGE\LaravelMsGraphMail;

use Illuminate\Support\Str;
use InnoGE\LaravelMsGraphMail\ExchangePropertyType as Type;
use Psr\Log\LoggerInterface;
use Symfony\Component\Mime\Header\HeaderInterface;
use Symfony\Component\Mime\Header\Headers;

/**
 * Puts mail headers into the fields of the Graph API that Exchange reads them from.
 *
 * The Graph API has a list for custom headers, `internetMessageHeaders`. Exchange ignores a header in this list without an
 * error if it has a message property for it, such as List-Unsubscribe. Such a header must be sent as that property.
 *
 * Most properties are set through `singleValueExtendedProperties`. The Graph API has separate fields for the importance
 * and the categories.
 *
 * @see https://learn.microsoft.com/openspecs/exchange_server_protocols/ms-oxcmail/d296c8c5-27c8-46d4-93a9-4da1d69175cf
 */
final readonly class ExchangeHeaders
{
    /**
     * Property set of Outlook features such as flags. Its properties are addressed by set and ID (PSETID_Common).
     */
    private const string COMMON = '{00062008-0000-0000-C000-000000000046}';

    /**
     * Property set for headers with a free name. Its properties are addressed by set and name (PS_INTERNET_HEADERS).
     */
    private const string CUSTOM_HEADERS = '{00020386-0000-0000-C000-000000000046}';

    /**
     * The headers for the `importance` field, with the level of each value. When they contradict each other, the first one
     * listed here wins.
     */
    private const array IMPORTANCE = [
        'importance' => ['low' => 'low', 'normal' => 'normal', 'high' => 'high'],
        'x-priority' => ['1' => 'high', '2' => 'high', '3' => 'normal', '4' => 'low', '5' => 'low'],
        'x-msmail-priority' => ['low' => 'low', 'normal' => 'normal', 'high' => 'high'],
        'priority' => ['non-urgent' => 'low', 'normal' => 'normal', 'urgent' => 'high'],
    ];

    /**
     * The headers for the `singleValueExtendedProperties` field, with the type and the ID of their property.
     */
    private const array PROPERTIES = [
        // Mailing lists
        'list-help' => [Type::Text, '0x1043'], // PidTagListHelp
        'list-subscribe' => [Type::Text, '0x1044'], // PidTagListSubscribe
        'list-unsubscribe' => [Type::Text, '0x1045'], // PidTagListUnsubscribe
        'x-list-help' => [Type::Text, '0x1043'], // PidTagListHelp
        'x-list-subscribe' => [Type::Text, '0x1044'], // PidTagListSubscribe
        'x-list-unsubscribe' => [Type::Text, '0x1045'], // PidTagListUnsubscribe

        // Automatic replies
        'x-auto-response-suppress' => [Type::Integer, '0x3FDF'], // PidTagAutoResponseSuppress

        // Confidentiality
        'sensitivity' => [Type::Integer, '0x0036'], // PidTagSensitivity

        // Follow-up flag and reply deadline
        'x-message-flag' => [Type::Text, self::COMMON.' Id 0x8530'], // PidLidFlagRequest
        'reply-by' => [Type::Time, '0x0030'], // PidTagReplyTime

        // Conversations
        'references' => [Type::Text, '0x1039'], // PidTagInternetReferences
        'in-reply-to' => [Type::Text, '0x1042'], // PidTagInReplyToId
        'thread-index' => [Type::Binary, '0x0071'], // PidTagConversationIndex

        // Classification
        'x-microsoft-classified' => [Type::Boolean, self::COMMON.' Id 0x85B5'], // PidLidClassified
        'x-microsoft-classification' => [Type::Text, self::COMMON.' Id 0x85B6'], // PidLidClassification
        'x-microsoft-classdesc' => [Type::Text, self::COMMON.' Id 0x85B7'], // PidLidClassificationDescription
        'x-microsoft-classid' => [Type::Text, self::COMMON.' Id 0x85B8'], // PidLidClassificationGuid
        'x-microsoft-classkeep' => [Type::Boolean, self::COMMON.' Id 0x85BA'], // PidLidClassificationKeep

        // Voicemail and fax
        'x-voicemessageduration' => [Type::Integer, '0x6801'], // PidTagVoiceMessageDuration
        'x-callingtelephonenumber' => [Type::Text, '0x6802'], // PidTagSenderTelephoneNumber
        'x-voicemessagesendername' => [Type::Text, '0x6803'], // PidTagVoiceMessageSenderName
        'x-faxnumberofpages' => [Type::Integer, '0x6804'], // PidTagFaxNumberOfPages
        'x-attachmentorder' => [Type::Text, '0x6805'], // PidTagVoiceMessageAttachmentOrder
        'x-callid' => [Type::Text, '0x6806'], // PidTagCallId

        // Payload
        'x-payload-provider-guid' => [Type::Text, '0x3719'], // PidTagAttachPayloadProviderGuidString
        'x-payload-class' => [Type::Text, '0x371A'], // PidTagAttachPayloadClass
    ];

    private const array SENSITIVITY = ['normal' => '0', 'personal' => '1', 'private' => '2', 'company-confidential' => '3'];

    /**
     * Each reply type is one bit of the number, so several of them can be combined.
     */
    private const array AUTO_RESPONSE_SUPPRESS = [
        'none' => 0, 'dr' => 1, 'ndr' => 2, 'rn' => 4, 'nrn' => 8, 'oof' => 16, 'autoreply' => 32, 'all' => -1,
    ];

    private const array IGNORED = [
        // The transport sends them in other fields
        'from', 'sender', 'reply-to', 'to', 'cc', 'bcc', 'subject',

        // Exchange replaces them with its own
        'date', 'message-id', 'return-path', 'received', 'mime-version', 'accept-language', 'thread-topic',

        // Exchange signs the mail itself, a second signature would be invalid
        'dkim-signature',
    ];

    public function __construct(private Headers $headers, private LoggerInterface $logger) {}

    /**
     * Whether the header has a property of its own, so it must not be sent in `internetMessageHeaders`.
     */
    public static function hasProperty(string $name): bool
    {
        $name = Str::lower($name);

        return isset(self::IMPORTANCE[$name]) || isset(self::PROPERTIES[$name]) || $name === 'keywords';
    }

    public function importance(): ?string
    {
        foreach (self::IMPORTANCE as $name => $levels) {
            $header = $this->headers->get($name);
            if ($header === null) {
                continue;
            }

            // Symfony writes the priority as "1 (Highest)".
            $level = Str::lower(Str::before($this->value($header), ' '));
            if (isset($levels[$level])) {
                return $levels[$level];
            }

            $this->warnAboutInvalidValue($header);
        }

        return null;
    }

    /**
     * @return list<string>
     */
    public function categories(): array
    {
        $keywords = $this->headers->get('keywords');

        // The Graph API expects the plain text here, not the encoding for mail headers.
        $value = $keywords?->getBody();

        return is_string($value) ? $this->commaSeparated($value) : [];
    }

    /**
     * @return list<array{id: string, value: string}>
     */
    public function extendedProperties(): array
    {
        $properties = [];

        foreach ($this->headers->all() as $header) {
            if (! $header instanceof HeaderInterface) {
                continue;
            }

            $property = $this->knownProperty($header) ?? $this->customProperty($header);
            if ($property !== null) {
                $properties[$property['id']] = $property;
            }
        }

        return array_values($properties);
    }

    /**
     * @return array{id: string, value: string}|null
     */
    private function knownProperty(HeaderInterface $header): ?array
    {
        $name = Str::lower($header->getName());
        if (! isset(self::PROPERTIES[$name])) {
            return null;
        }

        [$type, $id] = self::PROPERTIES[$name];
        $value = match ($name) {
            'sensitivity' => self::SENSITIVITY[Str::lower($this->value($header))] ?? null,
            'x-auto-response-suppress' => $this->autoResponseSuppress($header),
            default => $type->convert($this->value($header)),
        };

        if ($value === null) {
            $this->warnAboutInvalidValue($header);

            return null;
        }

        return ['id' => $type->value.' '.$id, 'value' => $value];
    }

    /**
     * Graph rejects custom headers without the "X-" prefix, but accepts them as a property named like the header.
     *
     * @return array{id: string, value: string}|null
     */
    private function customProperty(HeaderInterface $header): ?array
    {
        $name = Str::lower($header->getName());
        if (self::hasProperty($name) || in_array($name, self::IGNORED, true) || Str::startsWith($name, 'x-')) {
            return null;
        }

        // Content-* headers describe the format of the mail, which is up to Exchange. Only the language can be set.
        if (Str::startsWith($name, 'content-') && $name !== 'content-language') {
            return null;
        }

        return ['id' => 'String '.self::CUSTOM_HEADERS.' Name '.$header->getName(), 'value' => $this->value($header)];
    }

    /**
     * The combined number of all listed reply types, or null when one of them is unknown.
     */
    private function autoResponseSuppress(HeaderInterface $header): ?string
    {
        $replyTypes = $this->commaSeparated(Str::lower($this->value($header)));
        if ($replyTypes === []) {
            return null;
        }

        $combined = 0;
        foreach ($replyTypes as $replyType) {
            if (! isset(self::AUTO_RESPONSE_SUPPRESS[$replyType])) {
                return null;
            }

            $combined |= self::AUTO_RESPONSE_SUPPRESS[$replyType];
        }

        return (string) $combined;
    }

    /**
     * The value with special characters and line breaks encoded, so a value can't add further headers to the mail.
     */
    private function value(HeaderInterface $header): string
    {
        return trim($header->getBodyAsString());
    }

    /**
     * @return list<string>
     */
    private function commaSeparated(string $value): array
    {
        return array_values(array_filter(array_map(trim(...), explode(',', $value)), filled(...)));
    }

    private function warnAboutInvalidValue(HeaderInterface $header): void
    {
        $this->logger->warning('Skipped a mail header with a value Exchange does not support.', [
            'header' => $header->getName(),
        ]);
    }
}
