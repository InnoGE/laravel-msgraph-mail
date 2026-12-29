<p align="center">
    <img src="docs/logo.png" alt="Laravel MsGraph Mail" width="900">
</p>

# Laravel Microsoft Graph Mail

[![Latest Version on Packagist](https://img.shields.io/packagist/v/innoge/laravel-msgraph-mail.svg?style=flat-square)](https://packagist.org/packages/innoge/laravel-msgraph-mail)
[![Laravel Version](https://img.shields.io/badge/laravel-12.x%7C13.x-orange)](https://packagist.org/packages/innoge/laravel-msgraph-mail)
[![GitHub Tests Action Status](https://img.shields.io/github/actions/workflow/status/innoge/laravel-msgraph-mail/run-tests.yml?branch=main&label=tests&style=flat-square)](https://github.com/innoge/laravel-msgraph-mail/actions?query=workflow%3Arun-tests+branch%3Amain)
[![Total Downloads](https://img.shields.io/packagist/dt/innoge/laravel-msgraph-mail.svg?style=flat-square)](https://packagist.org/packages/innoge/laravel-msgraph-mail)

- [Introduction](#introduction)
- [Installation](#installation)
    - [Framework Versions](#framework-versions)
    - [Registering the Entra App](#registering-the-entra-app)
    - [Configuring the Mailer](#configuring-the-mailer)
    - [Certificate Authentication](#certificate-authentication)
- [Sending Mail](#sending-mail)
    - [Saving Mail to Sent Items](#saving-mail-to-sent-items)
    - [Mail Headers](#mail-headers)
    - [Large Attachments](#large-attachments)
- [Using the Graph Client](#using-the-graph-client)
- [AI Agent Support](#ai-agent-support)
- [Upgrading](#upgrading)

<a name="introduction"></a>
## Introduction

Microsoft 365 is retiring basic authentication for SMTP, and sending through a shared Exchange mailbox with a password
was never a great idea anyway. Laravel Microsoft Graph Mail gives Laravel a `microsoft-graph` mail transport that sends
your mail through the Microsoft Graph API instead, authenticated as an Entra app with a client secret or a certificate.

Your mailables, notifications and `Mail::to(...)` calls stay exactly as they are. You only switch the mailer:

```ini
MAIL_MAILER=microsoft-graph
```

Large attachments are sent through Microsoft Graph upload sessions automatically, so a 20 MB PDF works just like a
two-line password reset.

<a name="installation"></a>
## Installation

The package requires PHP 8.3+ and Laravel 12 or 13. Install it with Composer:

```shell
composer require innoge/laravel-msgraph-mail
```

<a name="framework-versions"></a>
### Framework Versions

The package is also available for [Laravel Rust](https://github.com/InnoGE/laravel-msgraph-mail-rust) and [Laravel Go](https://github.com/InnoGE/laravel-msgraph-mail-go). Pick the package and version for your framework:

| Framework | Package | Version |
|---|---|---|
| Laravel 12, 13 (PHP 8.3+) | [`innoge/laravel-msgraph-mail`](https://github.com/InnoGE/laravel-msgraph-mail) | 3.x |
| Laravel 11 to 13 (PHP 8.2+) | [`innoge/laravel-msgraph-mail`](https://github.com/InnoGE/laravel-msgraph-mail) | 2.x |
| Laravel 9.38 to 13 (PHP 8.1+) | [`innoge/laravel-msgraph-mail`](https://github.com/InnoGE/laravel-msgraph-mail) | 1.x |
| [Laravel Rust](https://laravel.com/rust) 0.1.4 to 0.3 (Rust 1.99+) | [`innoge-laravel-msgraph-mail`](https://github.com/InnoGE/laravel-msgraph-mail-rust) | 1.x |
| [Laravel Go](https://github.com/laravel/go) 0.3 (Go 1.27+) | [`github.com/InnoGE/laravel-msgraph-mail-go`](https://github.com/InnoGE/laravel-msgraph-mail-go) | 0.1.x |

<a name="registering-the-entra-app"></a>
### Registering the Entra App

The transport authenticates as a Microsoft Entra app with an application permission:

1. In the [Entra admin center](https://entra.microsoft.com), go to **App registrations** and create a new
   registration. Note the **Application (client) ID** and the **Directory (tenant) ID**.
2. Under **Certificates & secrets**, create a client secret, or upload a certificate if you'd rather not rotate
   secrets (see [Certificate Authentication](#certificate-authentication)).
3. Under **API permissions**, add the Microsoft Graph **application** permission `Mail.Send` and grant admin consent.
   If you send [large attachments](#large-attachments), add `Mail.ReadWrite` as well.
4. Limit the app to the mailboxes it may send from. An application permission covers every mailbox in your tenant by
   default, so restrict it with [RBAC for Applications](https://learn.microsoft.com/exchange/permissions-exo/application-rbac)
   or an Application Access Policy.

Prefer a walkthrough with screenshots? There's a [blog post](https://geisi.dev/blog/getting-rid-of-deprecated-microsoft-office-365-smtp-mail-sending)
covering every step.

<a name="configuring-the-mailer"></a>
### Configuring the Mailer

Add a `microsoft-graph` mailer to the `mailers` array of your `config/mail.php` configuration file:

```php
'microsoft-graph' => [

    /*
     * The transport registered by this package. Do not change it.
     */
    'transport' => 'microsoft-graph',

    /*
     * The Directory (tenant) ID and the Application (client) ID of your Entra app registration.
     */
    'tenant_id' => env('MICROSOFT_GRAPH_TENANT_ID'),
    'client_id' => env('MICROSOFT_GRAPH_CLIENT_ID'),

    /*
     * A client secret of the app registration. Leave it out when you authenticate with a certificate
     * instead, which takes precedence once it is filled.
     */
    'client_secret' => env('MICROSOFT_GRAPH_CLIENT_SECRET'),

    /*
     * Optional. The sender of every mail sent through this mailer. Omit the whole key to use the global
     * mail.from configuration. The address must be the primary SMTP address of a real mailbox in your tenant.
     */
    'from' => [
        'address' => env('MAIL_FROM_ADDRESS'),
        'name' => env('MAIL_FROM_NAME'),
    ],

    /*
     * Optional. Whether sent mail is kept in the sender's "Sent Items" folder. Defaults to false;
     * single mailables may override it.
     */
    'save_to_sent_items' => env('MAIL_SAVE_TO_SENT_ITEMS', false),
],
```

Then add your credentials to the `.env` file and switch the default mailer:

```ini
MAIL_MAILER=microsoft-graph

MICROSOFT_GRAPH_TENANT_ID=
MICROSOFT_GRAPH_CLIENT_ID=
MICROSOFT_GRAPH_CLIENT_SECRET=
```

<a name="certificate-authentication"></a>
### Certificate Authentication

Client secrets expire, and an expired secret means mail silently stops going out. Certificates are the more robust
choice. Upload the certificate to your app registration under **Certificates & secrets**, then add a
`client_certificate` entry to the mailer:

```php
'microsoft-graph' => [
    'transport' => 'microsoft-graph',
    'tenant_id' => env('MICROSOFT_GRAPH_TENANT_ID'),
    'client_id' => env('MICROSOFT_GRAPH_CLIENT_ID'),

    /*
     * The certificate uploaded to the app registration and its private key, each as PEM content or a
     * local file path. The passphrase is only needed for an encrypted private key.
     */
    'client_certificate' => [
        'certificate' => env('MICROSOFT_GRAPH_CERTIFICATE'),
        'private_key' => env('MICROSOFT_GRAPH_PRIVATE_KEY'),
        'passphrase' => env('MICROSOFT_GRAPH_KEY_PASSPHRASE'),
    ],
],
```

Certificate authentication requires the `openssl` PHP extension. The certificate and key are read when the mailer is
created, so a broken key fails right away with an `InvalidCredentialsException` rather than on the first send. File
paths must point to local files, and no exception message ever contains your key.

<a name="sending-mail"></a>
## Sending Mail

There's nothing new to learn. Once the mailer is configured, send mail the way you always do:

```php
Mail::to($user)->send(new OrderShipped($order));
```

If `microsoft-graph` isn't your default mailer, pick it explicitly:

```php
Mail::mailer('microsoft-graph')->to($user)->send(new OrderShipped($order));
```

<a name="saving-mail-to-sent-items"></a>
### Saving Mail to Sent Items

By default, sent mail isn't kept in the sender's "Sent Items" folder. You may change the default with the
`save_to_sent_items` option, or decide per mailable through a Symfony metadata header:

```php
use Symfony\Component\Mailer\Header\MetadataHeader;
use Symfony\Component\Mime\Email;

$mailable->withSymfonyMessage(function (Email $message) {
    $message->getHeaders()->add(new MetadataHeader('save-to-sent-items', 'true'));
});
```

<a name="mail-headers"></a>
### Mail Headers

Add headers the way you always do, for example to let mail clients offer an unsubscribe button and to keep
out-of-office replies away:

```php
use Illuminate\Mail\Mailables\Headers;

public function headers(): Headers
{
    return new Headers(text: [
        'List-Unsubscribe' => '<mailto:unsubscribe@example.com>',
        'X-Auto-Response-Suppress' => 'OOF, AutoReply',
    ]);
}
```

The angle brackets around the address are part of the `List-Unsubscribe` format, mail clients ignore the header
without them ([RFC 2369](https://www.rfc-editor.org/rfc/rfc2369#section-2)).

Set every header this way. The package makes sure it is passed to the Graph API correctly, which works differently for
two kinds of headers:

- **Headers known to Exchange** are set as a property of the message. The address for `List-Unsubscribe`, for example,
  is the text property with the ID `0x1045`.
- **Custom headers** are passed with their name and value.

The difference matters: when a header known to Exchange is passed as a custom header, the Graph API doesn't report an
error, but the header doesn't arrive. Exchange [only uses the property](https://learn.microsoft.com/openspecs/exchange_server_protocols/ms-oxcmail/d296c8c5-27c8-46d4-93a9-4da1d69175cf).

#### Headers Known to Exchange

These headers have a property of their own:

| Purpose | Headers | Microsoft documentation |
| --- | --- | --- |
| Mailing lists | `List-Help`, `List-Subscribe`, `List-Unsubscribe` | [List Server Properties](https://learn.microsoft.com/openspecs/exchange_server_protocols/ms-oxcmail/5f0772df-5e6f-494f-88b9-c4d435e48651) |
| Automatic replies | `X-Auto-Response-Suppress`<br>If the mail also has a `Precedence` header, Exchange [changes the value to `All`](https://learn.microsoft.com/openspecs/exchange_server_protocols/ms-oxcmail/e489ffaf-19ed-4285-96d9-c31c42cab17f). | [Auto Response Suppress](https://learn.microsoft.com/openspecs/exchange_server_protocols/ms-oxcmail/ced68690-498a-4567-9d14-5c01f974d8b1) |
| Priority | `Importance`, `X-Priority`, `X-MSMail-Priority`, `Priority`<br>One is enough, Laravel's `priority()` sets it for you. If they contradict each other, the first one in this list wins. | [Importance](https://learn.microsoft.com/openspecs/exchange_server_protocols/ms-oxcmail/2bb19f1b-b35e-4966-b1cb-1afd044e83ab) |
| Confidentiality | `Sensitivity` | [Sensitivity](https://learn.microsoft.com/openspecs/exchange_server_protocols/ms-oxcmail/cd05d2d7-0f19-482c-9307-b1091e7cf345) |
| Categories | `Keywords`<br>By default, Exchange removes it from delivered mails, see [`ClearCategories`](https://learn.microsoft.com/powershell/module/exchangepowershell/set-transportconfig#-clearcategories). | [Categories](https://learn.microsoft.com/openspecs/exchange_server_protocols/ms-oxcmail/850ce494-8e53-4a3e-bd38-5a122ac180dc) |
| Follow-up flag | `X-Message-Flag` | [Flag Request](https://learn.microsoft.com/openspecs/exchange_server_protocols/ms-oxcmail/ea3c94fb-63f9-4507-bbe0-7f1f8292cea0) |
| Reply deadline | `Reply-By`<br>Only works together with `X-Message-Flag`. | [ReplyBy Time](https://learn.microsoft.com/openspecs/exchange_server_protocols/ms-oxcmail/da90a461-5733-488e-bd52-5e71019e896f) |
| Conversations | `References`, `In-Reply-To`, `Thread-Index` | [References](https://learn.microsoft.com/openspecs/exchange_server_protocols/ms-oxcmail/159208c9-ad2e-4a6f-b922-51ff38906b6b), [In-Reply-To](https://learn.microsoft.com/openspecs/exchange_server_protocols/ms-oxcmail/bd5ed444-acdf-4c50-b104-fd7dd07ab533), [Conversation Index](https://learn.microsoft.com/openspecs/exchange_server_protocols/ms-oxcmail/1b52b014-af7d-41f8-9dc5-4b0b20294457) |
| Classification | `X-Microsoft-Classified`, and with the value `true` also `X-Microsoft-Classification`, `X-Microsoft-ClassDesc`, `X-Microsoft-ClassID`, `X-Microsoft-ClassKeep`<br>For classifications [defined by an admin](https://learn.microsoft.com/powershell/module/exchangepowershell/new-messageclassification), independent of `Sensitivity`. In our tests, Exchange removed them from the delivered mail. | [Classification Properties](https://learn.microsoft.com/openspecs/exchange_server_protocols/ms-oxcmail/61de06b1-1ecf-4817-b453-46e2bd808ff2) |
| Voicemail and fax | `X-CallingTelephoneNumber`, `X-VoiceMessageDuration`, `X-VoiceMessageSenderName`, `X-FaxNumberOfPages`, `X-AttachmentOrder`, `X-CallID` | [Unified Messaging Properties](https://learn.microsoft.com/openspecs/exchange_server_protocols/ms-oxcmail/6fbd7870-e240-42b5-8634-98b4f1a34658) |
| Payload | `X-Payload-Provider-GUID`, `X-Payload-Class` | [Payload Properties](https://learn.microsoft.com/openspecs/exchange_server_protocols/ms-oxcmail/ae5b359d-05e6-448d-91cf-eb5905161502) |

If one of these headers has a value Exchange doesn't support, the package skips it and logs a warning.

#### Custom Headers

You can send any other header as well, with or without an `X-` prefix:

- a header of your own, such as `X-Order-Number`
- a standardized header, such as [`List-Id`](https://www.rfc-editor.org/rfc/rfc2919)
- a header of a mail provider, such as Google's [`Feedback-ID`](https://support.google.com/a/answer/6254652)

There are a few limits:

- **At most five custom headers with an `X-` prefix per mail.** The headers in the table above don't count. With more,
  the Graph API [rejects the mail](https://learn.microsoft.com/answers/questions/762243/is-there-a-way-to-bypass-the-limit-of-internetmess).
- **Only use ASCII characters in header values.** Exchange picks one charset for the whole mail, based on its subject
  and text. In our tests, `ü` arrived as `?` in a header when neither of them contained a special character. In a
  `mailto:` address, percent-encode it instead: `<mailto:unsubscribe@example.com?subject=K%C3%BCndigung>`.
- **Some headers can't be set:** `Accept-Language`, `Date`, `Message-ID`, `MIME-Version`, `Received`, `Return-Path`,
  `Thread-Topic` and all `Content-*` headers except `Content-Language`. In our tests, Exchange dropped them or
  replaced them with its own. The package leaves them out, and `DKIM-Signature` as well, because Exchange signs the
  mail itself.

<a name="large-attachments"></a>
### Large Attachments

Microsoft Graph rejects `sendMail` requests larger than about 4 MB. When your mail is bigger, the package creates a
draft, uploads the attachments in chunks through [upload sessions](https://learn.microsoft.com/graph/outlook-large-attachments)
and then sends the draft. You don't have to do anything, but this path needs the `Mail.ReadWrite` application
permission. Without it, the package throws a `MissingMailReadWritePermissionException` that tells you exactly that.

Microsoft always keeps a sent draft in "Sent Items". When `save_to_sent_items` is disabled, the package removes it
again afterwards, and a failed send cleans up its draft.

<a name="using-the-graph-client"></a>
## Using the Graph Client

The authenticated client behind the transport is available for your own Microsoft Graph calls. It caches its access
token, URL-encodes path segments, and only ever sends the token to the Microsoft Graph API:

```php
use InnoGE\LaravelMsGraphMail\Graph\ClientSecret;
use InnoGE\LaravelMsGraphMail\Graph\GraphClient;
use InnoGE\LaravelMsGraphMail\Graph\GraphCredentials;

$graph = new GraphClient(new GraphCredentials(
    tenantId: config('services.graph.tenant_id'),
    clientId: config('services.graph.client_id'),
    authentication: new ClientSecret(config('services.graph.client_secret')),
));

$messages = $graph->request()
    ->get($graph->path('users', 'support@example.com', 'messages'))
    ->throw()
    ->json('value');
```

[innoge/laravel-msgraph-mailbox](https://github.com/innoge/laravel-msgraph-mailbox) is built on this client. If you'd
like to receive mail as well, it turns Microsoft 365 mailboxes into Laravel events.

<a name="ai-agent-support"></a>
## AI Agent Support

The package ships a [Laravel Boost](https://laravel.com/docs/boost) skill covering configuration, troubleshooting and
the Entra app registration. Boost installs it through `php artisan boost:install` or `php artisan boost:update --discover`.

<a name="upgrading"></a>
## Upgrading

Upgrading from 1.x or 2.x? The [upgrade guide](UPGRADE.md) walks you through every change.

## Testing

```shell
composer test
```

## Changelog

Please see the [CHANGELOG](CHANGELOG.md) for what has changed recently.

## Contributing

Please see [CONTRIBUTING](CONTRIBUTING.md) for details.

## Security Vulnerabilities

Please review [our security policy](../../security/policy) on how to report security vulnerabilities.

## Credits

- [Tim Geisendoerfer](https://github.com/InnoGE)
- [All Contributors](../../contributors)

## License

The MIT License (MIT). Please see the [License File](LICENSE.md) for more information.
