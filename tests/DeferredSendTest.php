<?php

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use InnoGE\LaravelMsGraphMail\Tests\Stubs\TestMail;
use InnoGE\LaravelMsGraphMail\Tests\Stubs\TestMailWithLargeAttachment;
use Symfony\Component\Mailer\Header\MetadataHeader;
use Symfony\Component\Mime\Email;

function withDeferredSendTime(TestMail|TestMailWithLargeAttachment $mail, string $time): TestMail|TestMailWithLargeAttachment
{
    return $mail->withSymfonyMessage(function (Email $message) use ($time) {
        $message->getHeaders()->add(new MetadataHeader('deferred-send-time', $time));
    });
}

it('defers sending via the PidTagDeferredSendTime property in UTC', function () {
    configureMicrosoftGraphMailer();

    Http::fake();

    Mail::to('caleb@livewire.com')->send(withDeferredSendTime(new TestMail, '2026-12-24T09:30:00-05:00'));

    Http::assertSent(function (Request $value) {
        $message = json_decode($value->body(), true)['message'];

        expect($message['singleValueExtendedProperties'])->toBe([
            ['id' => 'SystemTime 0x3FEF', 'value' => '2026-12-24T14:30:00Z'],
        ])->and($message)->not->toHaveKey('internetMessageHeaders');

        return true;
    });
});

it('does not defer sending without the metadata', function () {
    configureMicrosoftGraphMailer();

    Http::fake();

    Mail::to('caleb@livewire.com')->send(new TestMail);

    Http::assertSent(function (Request $value) {
        expect(json_decode($value->body(), true)['message'])->not->toHaveKey('singleValueExtendedProperties');

        return true;
    });
});

it('rejects an invalid deferred send time', function () {
    configureMicrosoftGraphMailer();

    Http::fake();

    Mail::to('caleb@livewire.com')->send(withDeferredSendTime(new TestMail, 'not a date'));
})->throws(InvalidArgumentException::class, 'Expected the deferred-send-time metadata to be a valid date and time.');

it('defers large mails on the draft and leaves them in sent items', function () {
    configureMicrosoftGraphMailer();
    Http::fake([
        'https://graph.microsoft.com/v1.0/users/taylor@laravel.com/messages/draft-id/attachments/createUploadSession' => Http::response(['uploadUrl' => 'https://upload.example.com/session-1']),
        'https://graph.microsoft.com/v1.0/users/taylor@laravel.com/messages/draft-id/attachments' => Http::response(['id' => 'attachment-id'], 201),
        'https://graph.microsoft.com/v1.0/users/taylor@laravel.com/messages/draft-id/send' => Http::response(null, 202),
        'https://graph.microsoft.com/v1.0/users/taylor@laravel.com/messages' => Http::response(['id' => 'draft-id', 'internetMessageId' => '<message-id@innoge.de>'], 201),
        'https://upload.example.com/*' => Http::response(['id' => 'attachment-id'], 201),
    ]);

    $mail = new TestMailWithLargeAttachment(Str::repeat('L', 4_000_000), Str::repeat('S', 1_000_000));

    Mail::to('caleb@livewire.com')->send(withDeferredSendTime($mail, '2026-12-24T14:30:00Z'));

    $urls = Http::recorded()->map(fn (array $pair) => "{$pair[0]->method()} {$pair[0]->url()}")->all();

    expect($urls)->toContain('POST https://graph.microsoft.com/v1.0/users/taylor@laravel.com/messages/draft-id/send')
        ->and(collect($urls)->filter(fn (string $url) => Str::contains($url, ['sentitems', 'permanentDelete'])))->toBeEmpty();

    Http::assertSent(function (Request $request) {
        if (! Str::endsWith($request->url(), '/messages') || $request->method() !== 'POST') {
            return false;
        }

        expect(json_decode($request->body(), true)['singleValueExtendedProperties'])->toBe([
            ['id' => 'SystemTime 0x3FEF', 'value' => '2026-12-24T14:30:00Z'],
        ]);

        return true;
    });
});
