# Email

`Taphra\Email` builds and sends messages through PHPMailer: SMTP, sendmail, qmail or PHP's `mail()`. Bodies are plain text or HTML with `{{ name }}` placeholders, or PHP templates from `app/Views/Emails/`. This page covers configuration, composing and sending, templates, attachments, sending from a queue worker, and seeing messages in development without sending them.

## Contents

- [Configuration](#configuration)
- [Composing and sending](#composing-and-sending)
- [Placeholders](#placeholders)
- [Templates](#templates)
- [Attachments and headers](#attachments-and-headers)
- [Sending in the background](#sending-in-the-background)
- [Catching mail in development](#catching-mail-in-development)

## Configuration

The transport is the `email` key of `app/Config/app.yml`. Without one, messages go through PHP's `mail()`, which needs a working local `sendmail`; most servers and containers have none.

```yaml
prod:
  email:
    transport: smtp          # smtp | sendmail | qmail | mail
    smtp:
      host: smtp.example.com
      port: 587
      secure: tls            # tls (STARTTLS) or ssl
      username: mailer@example.com
```

For `sendmail`, give the program's path as `sendmail: /usr/sbin/sendmail`. Every `new Email()` reads this configuration; `transport('smtp', [...])` overrides it for one message. In 1.0 an array passed to the constructor (`new Email([...])`) is not applied, and such a message falls back to PHP's `mail()`: use `new Email()` and `transport()` instead.

Keep the SMTP password out of the YAML file. Read it from the server environment in `app/bootstrap.php`, which runs after the configuration is loaded. Replace the whole `app.email` array as shown: in 1.0, setting one nested key such as `app.email.smtp.password` makes later reads of `app.email` return only the keys set at run time, without the ones from `app.yml`.

```php
// app/bootstrap.php
use Taphra\Config;

$email = Config::get('app.email');
if (is_array($email) && isset($email['smtp'])) {
    $email['smtp']['password'] = (string) getenv('SMTP_PASSWORD');
    Config::set('app.email', $email);
}
```

## Composing and sending

Every setter returns the message, so calls chain. `send()` returns `true`, or PHPMailer's error message as a string:

<!-- run -->
```php
use Taphra\Email;

$vars = ['name' => 'Ada & Charles', 'order' => ['id' => 1042]];

$result = (new Email())
    ->to('ada@example.com', 'Ada Lovelace')
    ->from('shop@example.com', 'Example Shop')
    ->replyTo('support@example.com')
    ->subject('Your order has shipped')
    ->html('<p>Hello {{ name }},</p><p>Order {{ order.id }} is on its way.</p>', $vars)
    ->text("Hello {{ name }},\nOrder {{ order.id }} is on its way.", $vars)
    ->send();

if ($result !== true) {
    tphr_warning('Shipping email failed: ' . $result);
}
```

- `to()`, `cc()`, `bcc()` and `replyTo()` take an address and an optional name; call them again to add more. `clearTo()`, `clearCc()`, `clearBcc()` and `clearReplyTo()` empty a list.
- There is no default sender in the configuration: call `from()` on every message.
- With both `html()` and `text()` the message has both parts. With `html()` alone, the plain-text part is made from the HTML.
- `charSet()` (default `UTF-8`) and `encoding()` (default `8bit`) set the MIME options; `getMailer()` returns the PHPMailer instance for anything else.

## Placeholders

Bodies set with `html()` and `text()` are content, never PHP: a `<?php` tag in them is sent as text. `{{ name }}` placeholders are replaced from the array you pass:

- In an HTML body every value is HTML-escaped: `Ada & Charles` arrives as `Ada &amp; Charles`. Wrap trusted markup in `Taphra\SafeString` to insert it as it is.
- In a text body values are inserted as they are.
- Dots reach into nested arrays and object properties: `{{ order.id }}`.
- A placeholder without a value stays in the body as written, which makes a missing variable easy to spot.
- Replacement is a single pass: a value that itself contains `{{ x }}` is not expanded again.

Text you concatenate into the body yourself is not escaped. Pass user data through placeholders.

## Templates

For larger designs, write the HTML body as a PHP template in `app/Views/Emails/` and wrap it in a layout from `app/Layouts/`. Template variables work as in [views](views.md): top-level strings are HTML-escaped before the template runs, and `e()` does not escape them twice.

<!-- file: app/Views/Emails/welcome.tpl.php -->
```php
<?php // app/Views/Emails/welcome.tpl.php ?>
<h1>Welcome, <?= $name ?></h1>
<p>Your account is ready. Sign in at <a href="<?= e($signInUrl) ?>"><?= e($signInUrl) ?></a>.</p>
```

The default layout for email templates is `app/Layouts/defaultemail.lyt.php`. The skeleton does not ship one, so create it before your first template email; the rendered template is in `$this->viewContent`:

<!-- file: app/Layouts/defaultemail.lyt.php -->
```php
<?php // app/Layouts/defaultemail.lyt.php ?>
<!DOCTYPE html>
<html lang="en">
<body style="font-family: sans-serif">
    <?= $this->viewContent ?>
    <p style="color: #888">Example Shop</p>
</body>
</html>
```

<!-- run -->
```php
use Taphra\Email;

$result = (new Email())
    ->to('grace@example.com', 'Grace')
    ->from('shop@example.com', 'Example Shop')
    ->subject('Welcome to Example Shop')
    ->htmlTemplate('welcome', ['name' => 'Grace <Admin>', 'signInUrl' => 'https://example.com/login'])
    ->send();
```

`htmlLayout('name')` picks another layout from `app/Layouts/`. Template and layout names are relative paths such as `welcome` or `orders/shipped`; anything else (`..`, an absolute path) throws `TaphraException`. Never build a template name from user input.

With `htmlTemplate()` alone, the plain-text part is made from the rendered HTML. `textTemplate()` renders a separate text template, but in 1.0 its values are HTML-escaped too and it uses the same default layout as the HTML part, so a text template needs its own `textLayout()` and shows entities such as `&amp;`. A template message cannot take a `text()` or `html()` body as well: setting one switches the message back to content bodies.

## Attachments and headers

<!-- run -->
```php
use Taphra\Email;

file_put_contents(APP_TMP_PATH . '/invoice-1042.csv', "item,amount\nMug,12.00\n");

$result = (new Email())
    ->to('ada@example.com')
    ->from('billing@example.com', 'Example Shop')
    ->subject('Invoice 1042')
    ->text('Your invoice is attached.')
    ->attach(APP_TMP_PATH . '/invoice-1042.csv', 'invoice.csv')   // path, name shown to the recipient
    ->header('X-Invoice-Id', '1042')
    ->send();
```

`attach()` takes a path on the server; the file is read when the message is sent. `header()` adds a custom header. It refuses a header name with characters outside the RFC 7230 token set and a value containing a line break, so user input cannot inject extra headers.

## Sending in the background

An SMTP round trip takes long enough that you rarely want it inside a request. Send from a [queue](queues.md) job: the request pushes the job, a worker sends the message, and a failed send is retried.

<!-- file: app/Jobs/SendShippingEmail.php -->
```php
<?php
// app/Jobs/SendShippingEmail.php
namespace App\Jobs;

use Taphra\Email;
use Taphra\Queue\JobInterface;

final class SendShippingEmail implements JobInterface
{
    public static function handle(string $address, string $name, int $orderId): bool
    {
        $result = (new Email())
            ->to($address, $name)
            ->from('shop@example.com', 'Example Shop')
            ->subject("Order {$orderId} has shipped")
            ->text("Hello {{ name }},\nOrder {{ id }} is on its way.", ['name' => $name, 'id' => $orderId])
            ->send();

        return $result === true;   // false makes the worker retry the job
    }
}
```

Push it from the request:

```php
use App\Jobs\SendShippingEmail;
use Taphra\Queue\Queue;

Queue::connection('default')->push('emails', json_encode([
    'type'   => 'job',
    'name'   => 'shipping_email',
    'class'  => SendShippingEmail::class,
    'method' => 'handle',
    'params' => ['ada@example.com', 'Ada', 1042],
]));
```

The worker (`php taphra queue:work emails`) calls `SendShippingEmail::handle('ada@example.com', 'Ada', 1042)`, as this does:

<!-- run -->
```php
use App\Jobs\SendShippingEmail;

$sent = SendShippingEmail::handle('ada@example.com', 'Ada', 1042);   // true
```

`Email::queue()` does this for a whole message: it pushes the recipients, subject, bodies, template names and vars, headers and attachment paths as plain JSON to the `queue.yml` connection `app.email.queueConnection` (default `default`), on the channel `app.email.queueName` (default `default`). `php taphra queue:work` rebuilds the email with `Email::processQueue()` and sends it with the app's transport. The data is signed with the app key (`APP_SECRET_KEY` in `.env`, which `composer create-project` and `php taphra key:generate` write) and the worker refuses a job without the signature; without an app key, `queue()` and the worker refuse every email and say to set `APP_SECRET_KEY`. The worker also treats the data as untrusted: template, layout and theme names must stay inside the email folders, headers may not contain line breaks, and attachments must be files in the attachments folder. A send that fails throws, so the worker retries it.

The attachments folder is `app/tmp/attachments` unless `app.email.attachments_path` in `app.yml` names another folder inside the app (relative to `app/`, or absolute). Write the files a queued email attaches there, and keep them until the worker has sent it. A file outside that folder, a `.env` file, or a folder that is not inside the app is refused; `send()` without the queue attaches any file you give it.

```yaml
all:
  email:
    attachments_path: Storage/mail   # app/Storage/mail
```

## Catching mail in development

In development you want to see each message without sending it. Two ways:

- Run a local SMTP catcher such as Mailpit or MailHog and point the `dev` SMTP settings at it (`host: 127.0.0.1`, `port: 1025`, no `secure`, no username). Its web page shows every message.
- Use the `sendmail` transport with a script that saves each message to a file. Nothing to install:

```bash
#!/bin/sh
# bin/catch-mail: saves each message it receives as app/tmp/mail-<time>.eml
cat > "$(dirname "$0")/../app/tmp/mail-$(date +%s%N).eml"
```

```yaml
dev:
  email:
    transport: sendmail
    sendmail: /var/www/myapp/bin/catch-mail   # absolute path; make the script executable
```

Every example on this page runs with this script: the messages end up as `.eml` files in `app/tmp/`, which any mail client opens. A test can read the newest file and check the recipient, the subject and the body.
