<?php

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use InnoGE\LaravelMsGraphMail\ExchangeHeaders;
use InnoGE\LaravelMsGraphMail\Tests\Stubs\TestMail;
use InnoGE\LaravelMsGraphMail\Tests\Stubs\TestMailWithLargeAttachment;
use Psr\Log\LoggerInterface;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\Header\Headers;
use Symfony\Component\Mime\Header\UnstructuredHeader;

/**
 * @param  callable(Email): mixed  $configure
 * @return array<string, mixed>
 */
function sentMessageWith(callable $configure): array
{
    configureMicrosoftGraphMailer();
    Http::fake();

    Mail::to('caleb@livewire.com')->send((new TestMail)->withSymfonyMessage(function (Email $message) use ($configure): void {
        $configure($message);
    }));

    /** @var Request $request */
    $request = Http::recorded()->sole()[0];

    return json_decode($request->body(), true)['message'];
}

/**
 * @param  array<string, string>  $headers
 * @return array<string, mixed>
 */
function sentMessageWithHeaders(array $headers): array
{
    return sentMessageWith(function (Email $message) use ($headers): void {
        foreach ($headers as $name => $value) {
            $message->getHeaders()->addTextHeader($name, $value);
        }
    });
}

it('sends headers with a dedicated property as extended properties', function (string $name, string $value, string $id, string $expected) {
    expect(sentMessageWithHeaders([$name => $value]))
        ->toHaveKey('singleValueExtendedProperties', [['id' => $id, 'value' => $expected]])
        ->not->toHaveKey('internetMessageHeaders');
})->with([
    ['List-Help', '<mailto:help@laravel.com>', 'String 0x1043', '<mailto:help@laravel.com>'],
    ['X-List-Help', '<mailto:help@laravel.com>', 'String 0x1043', '<mailto:help@laravel.com>'],
    ['List-Subscribe', '<mailto:join@laravel.com>', 'String 0x1044', '<mailto:join@laravel.com>'],
    ['List-Unsubscribe', '<mailto:leave@laravel.com>', 'String 0x1045', '<mailto:leave@laravel.com>'],
    ['X-List-Unsubscribe', '<mailto:leave@laravel.com>', 'String 0x1045', '<mailto:leave@laravel.com>'],
    ['list-unsubscribe', '<mailto:leave@laravel.com>', 'String 0x1045', '<mailto:leave@laravel.com>'],
    ['References', '<a@laravel.com> <b@laravel.com>', 'String 0x1039', '<a@laravel.com> <b@laravel.com>'],
    ['In-Reply-To', '<b@laravel.com>', 'String 0x1042', '<b@laravel.com>'],
    ['Thread-Index', 'Aaurq6urq6urq6urq6urq6urq6urqw==', 'Binary 0x0071', 'Aaurq6urq6urq6urq6urq6urq6urqw=='],
    ['Sensitivity', 'Personal', 'Integer 0x0036', '1'],
    ['Sensitivity', 'Private', 'Integer 0x0036', '2'],
    ['Sensitivity', 'Company-Confidential', 'Integer 0x0036', '3'],
    ['X-Auto-Response-Suppress', 'OOF, AutoReply', 'Integer 0x3FDF', '48'],
    ['X-Auto-Response-Suppress', 'DR, NDR, RN, NRN', 'Integer 0x3FDF', '15'],
    ['X-Auto-Response-Suppress', 'All', 'Integer 0x3FDF', '-1'],
    ['X-Auto-Response-Suppress', 'None', 'Integer 0x3FDF', '0'],
    ['X-Message-Flag', 'Follow up', 'String {00062008-0000-0000-C000-000000000046} Id 0x8530', 'Follow up'],
    ['X-CallingTelephoneNumber', '+4940123', 'String 0x6802', '+4940123'],
    ['X-VoiceMessageDuration', '42', 'Integer 0x6801', '42'],
    ['X-VoiceMessageSenderName', 'Taylor', 'String 0x6803', 'Taylor'],
    ['X-FaxNumberOfPages', '3', 'Integer 0x6804', '3'],
    ['X-AttachmentOrder', 'a.wav;b.wav', 'String 0x6805', 'a.wav;b.wav'],
    ['X-CallID', 'call-1', 'String 0x6806', 'call-1'],
    ['X-Microsoft-Classified', 'true', 'Boolean {00062008-0000-0000-C000-000000000046} Id 0x85B5', 'true'],
    ['X-Microsoft-Classification', 'Confidential', 'String {00062008-0000-0000-C000-000000000046} Id 0x85B6', 'Confidential'],
    ['X-Microsoft-ClassDesc', 'Internal only', 'String {00062008-0000-0000-C000-000000000046} Id 0x85B7', 'Internal only'],
    ['X-Microsoft-ClassID', '03e3a6a7-0000-4000-8000-000000000001', 'String {00062008-0000-0000-C000-000000000046} Id 0x85B8', '03e3a6a7-0000-4000-8000-000000000001'],
    ['X-Microsoft-ClassKeep', 'true', 'Boolean {00062008-0000-0000-C000-000000000046} Id 0x85BA', 'true'],
    ['X-Payload-Provider-GUID', '03e3a6a7-0000-4000-8000-000000000001', 'String 0x3719', '03e3a6a7-0000-4000-8000-000000000001'],
    ['X-Payload-Class', 'Invoice', 'String 0x371A', 'Invoice'],
]);

it('sends a property only once when two headers share it', function () {
    expect(sentMessageWithHeaders(['X-List-Unsubscribe' => '<mailto:old@laravel.com>', 'List-Unsubscribe' => '<mailto:new@laravel.com>']))
        ->toHaveKey('singleValueExtendedProperties', [['id' => 'String 0x1045', 'value' => '<mailto:new@laravel.com>']]);
});

it('sends other headers without the x- prefix as named properties', function (string $name, string $value) {
    expect(sentMessageWithHeaders([$name => $value]))
        ->toHaveKey('singleValueExtendedProperties', [
            ['id' => 'String {00020386-0000-0000-C000-000000000046} Name '.$name, 'value' => $value],
        ])
        ->not->toHaveKey('internetMessageHeaders');
})->with([
    ['List-Id', 'News <news.laravel.com>'],
    ['Content-Language', 'fr-FR'],
]);

it('keeps sending custom headers as internet message headers', function () {
    expect(sentMessageWithHeaders(['X-Custom-Header' => 'Custom Header']))
        ->toHaveKey('internetMessageHeaders', [['name' => 'X-Custom-Header', 'value' => 'Custom Header']])
        ->not->toHaveKey('singleValueExtendedProperties');
});

it('maps the priority headers to the importance of the message', function (array $headers, string $importance) {
    expect(sentMessageWithHeaders($headers))
        ->toHaveKey('importance', $importance)
        ->not->toHaveKey('internetMessageHeaders');
})->with([
    [['Importance' => 'High'], 'high'],
    [['Priority' => 'non-urgent'], 'low'],
    [['X-MSMail-Priority' => 'Low'], 'low'],
    [['X-Priority' => '5'], 'low'],
    'importance wins' => [['X-Priority' => '1', 'Importance' => 'low'], 'low'],
    'x-priority wins over priority' => [['Priority' => 'urgent', 'X-Priority' => '5'], 'low'],
    'an invalid value is passed over' => [['Importance' => 'extreme', 'X-Priority' => '1'], 'high'],
]);

it('honors the priority of a mailable', function () {
    configureMicrosoftGraphMailer();
    Http::fake();

    Mail::to('caleb@livewire.com')->send((new TestMail)->priority(1));

    Http::assertSent(fn (Request $request): bool => $request['message']['importance'] === 'high');
});

it('sends keywords as categories', function () {
    expect(sentMessageWithHeaders(['Keywords' => 'Newsletter, Grüße,']))
        ->toHaveKey('categories', ['Newsletter', 'Grüße']);
});

it('encodes special characters', function (string $name) {
    expect(sentMessageWithHeaders([$name => 'Grüße'])['singleValueExtendedProperties'][0]['value'])
        ->toBe('=?utf-8?Q?Gr=C3=BC=C3=9Fe?=');
})->with(['List-Unsubscribe', 'X-Message-Flag', 'Comments']);

it('does not let a line break in a value add another header', function (string $name) {
    expect(sentMessageWithHeaders([$name => "a\r\nX-Injected: 1"])['singleValueExtendedProperties'][0]['value'])
        ->not->toMatch('/\R(?! )/');
})->with(['List-Unsubscribe', 'Comments']);

it('sends all kinds of headers together', function () {
    expect(sentMessageWithHeaders([
        'Importance' => 'high',
        'Keywords' => 'Newsletter',
        'List-Unsubscribe' => '<mailto:leave@laravel.com>',
        'List-Id' => '<news.laravel.com>',
        'X-Custom-Header' => 'Custom Header',
    ]))->toMatchArray([
        'importance' => 'high',
        'categories' => ['Newsletter'],
        'singleValueExtendedProperties' => [
            ['id' => 'String 0x1045', 'value' => '<mailto:leave@laravel.com>'],
            ['id' => 'String {00020386-0000-0000-C000-000000000046} Name List-Id', 'value' => '<news.laravel.com>'],
        ],
        'internetMessageHeaders' => [['name' => 'X-Custom-Header', 'value' => 'Custom Header']],
    ]);
});

it('sends the reply-by time in UTC', function () {
    $message = sentMessageWith(fn (Email $message) => $message->getHeaders()->addDateHeader('Reply-By', new DateTimeImmutable('2027-01-15T10:00:00+01:00')));

    expect($message['singleValueExtendedProperties'])->toBe([
        ['id' => 'SystemTime 0x0030', 'value' => '2027-01-15T09:00:00Z'],
    ]);
});

it('skips a header with an unsupported value and logs a warning', function (string $name, string $value) {
    $logger = Mockery::spy(LoggerInterface::class);
    $headers = new ExchangeHeaders((new Headers)->addTextHeader($name, $value), $logger);

    expect($headers->importance())->toBeNull()
        ->and($headers->extendedProperties())->toBe([]);

    $logger->shouldHaveReceived('warning')->once()->with('Skipped a mail header with a value Exchange does not support.', ['header' => $name]);
})->with([
    ['Importance', 'extreme'],
    ['Sensitivity', 'secret'],
    ['X-Auto-Response-Suppress', ''],
    ['X-Auto-Response-Suppress', 'OOF, Nonsense'],
    ['X-VoiceMessageDuration', 'long'],
    ['X-VoiceMessageDuration', '-5'],
    ['X-VoiceMessageDuration', '2147483648'],
    ['X-Microsoft-Classified', 'maybe'],
    ['Thread-Index', 'not base64!'],
    ['Reply-By', 'someday'],
]);

it('leaves out headers that cannot be set', function (string $name) {
    $headers = new ExchangeHeaders((new Headers)->add(new UnstructuredHeader($name, 'value')), Mockery::mock(LoggerInterface::class));

    expect($headers->extendedProperties())->toBe([]);
})->with([
    'Accept-Language', 'Content-Type', 'Thread-Topic', 'Received', 'DKIM-Signature', 'MIME-Version',
]);

it('does not repeat the addresses and the subject of the mail as custom headers', function () {
    $email = (new Email)->from('a@laravel.com')->sender('b@laravel.com')->replyTo('c@laravel.com')->to('d@laravel.com')
        ->cc('e@laravel.com')->bcc('f@laravel.com')->subject('Subject')->returnPath('g@laravel.com')->date(new DateTimeImmutable);
    $email->getHeaders()->addIdHeader('Message-ID', 'id@laravel.com');

    $headers = new ExchangeHeaders($email->getHeaders(), Mockery::mock(LoggerInterface::class));

    expect($headers->extendedProperties())->toBe([]);
});

it('sends the headers of large mails with the draft', function () {
    configureMicrosoftGraphMailer();
    Http::fake([
        '*/attachments/createUploadSession' => Http::response(['uploadUrl' => 'https://upload.example.com/session-1']),
        '*/attachments' => Http::response(['id' => 'attachment-id'], 201),
        '*/send' => Http::response(null, 202),
        'https://upload.example.com/*' => Http::response(['id' => 'attachment-id'], 201),
        '*/users/taylor@laravel.com/messages' => Http::response(['id' => 'draft-id', 'internetMessageId' => '<message-id@innoge.de>'], 201),
        '*' => Http::response(['value' => [['id' => 'sent-id', 'isDraft' => false]]]),
    ]);

    Mail::to('caleb@livewire.com')->send((new TestMailWithLargeAttachment(str_repeat('L', 4_000_000)))->withSymfonyMessage(
        fn (Email $message) => $message->getHeaders()->addTextHeader('List-Unsubscribe', '<mailto:leave@laravel.com>')
    ));

    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/messages')
        && $request['singleValueExtendedProperties'] === [['id' => 'String 0x1045', 'value' => '<mailto:leave@laravel.com>']]);
});
