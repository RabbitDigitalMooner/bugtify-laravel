## Bug Notification for Laravel
[![Software License](https://poser.pugx.org/rabbit-digital/bugtify-laravel/license.svg)](LICENSE.md)
[![Latest Version on Packagist](https://poser.pugx.org/rabbit-digital/bugtify-laravel/v/stable.svg)](https://packagist.org/packages/rabbit-digital/bugtify-laravel)
[![Total Downloads](https://poser.pugx.org/rabbit-digital/bugtify-laravel/d/total.svg)](https://packagist.org/packages/rabbit-digital/bugtify-laravel)

## What is Bugtify?
This package allows you to send error log to Discord via webhook. Allow you to track any error from your Laravel Application

## Installation on Laravel

The Bugtify can be installed with [Composer](https://getcomposer.org/). Run this command:

```sh
composer require rabbit-digital/bugtify-laravel
```

Register our service provider in providers array in `config/app.php` before your `AppServiceProvider::class`

```php
'providers' => [
    // ...
    RabbitDigital\Bugtify\BugtifyServiceProvider::class,
    // ...
],
```

You just need to publish the config file of the package.

```sh
php artisan vendor:publish --provider="RabbitDigital\Bugtify\BugtifyServiceProvider" --tag=config
```

Configure your Discord Webhook URL in your .env file:
```dotenv
BUGTIFY_DISCORD_WEBHOOK=your-discord-webhook-here
```

Optional settings:
```dotenv
# Send the same failure at most once per window (seconds). 0 disables the throttle.
BUGTIFY_THROTTLE_SECONDS=60
# Connect and response timeout for the webhook call (seconds).
BUGTIFY_TIMEOUT=1
```

Alerts are sent only when the app environment is listed in `environments` (default `production` and `staging`).
If the webhook is empty, Bugtify logs a warning and sends nothing. The throttle uses `Cache::add`, so use a cache store shared by all workers.

## What is sent to Discord

Each alert is one embed with:

- **Title**: the exception class name.
- **Description**: a safe summary.
  - Guzzle HTTP errors: `HTTP {status} {host}` or `HTTP connection failed {host}`.
  - `QueryException`: `SQLSTATE {code}`.
  - Anything else: the exception message.
- **Environment**, **Location** (`file:line`), **Request** (`METHOD path`), and **Trace** (first 8 frames, function names only).

What is never sent:

- Request URLs with query strings or credentials, request or response bodies, and headers.
- SQL text and query bindings.
- Trace function arguments.
- Values of `password` and `pin` style keys (`password`, `passwd`, `pwd`, `pin`, `user_password`, `card_pin`, `userPassword`, any case). In JSON, form, query, `key: value` and `'key' => value` forms they are replaced with `[REDACTED]` in every string sent.

The masking is a last line of defense. Avoid putting secrets in exception messages.

## Installation on Lumen
The Bugtify can be installed with [Composer](https://getcomposer.org/). Run this command:

```sh
composer require rabbit-digital/bugtify-laravel
```

Copy the config file (bugtify.php) to lumen config directory.
```sh
php -r "file_exists('config/') || mkdir('config/'); copy('vendor/rabbit-digital/bugtify-laravel/config/bugtify.php', 'config/bugtify.php');"
```
And adjust config file (config/bugtify.php) with your desired settings.

In bootstrap/app.php you will need to:

Uncomment this line if you still not did it.
```php 
$app->withFacades();
```

Register Bugtify service provider

```php 
$app->register(RabbitDigital\Bugtify\BugtifyServiceProvider::class);
```

## Reporting unhandled exceptions

To ensure all unhandled exceptions are sent to Discord, set up a bugtify logging channel and add it to your logging stack in config/logging.php:

```php
'channels' => [
        'stack' => [
            'driver' => 'stack',
            // Add bugtify to the stack:
            'channels' => ['single', 'bugtify'],
        ],

        // ...

        // Create a bugtify logging channel:
        'bugtify' => [
            'driver' => 'bugtify',
        ],
    ],
```

## Laravel and Lumen version below 5.5
Laravel and Lumen version less than 5.5 not support Logger class. Need to manually add in `App\Exception\Handler.php`
```php
public function report(Exception $e)
{
    \RabbitDigital\Bugtify\Facades\Bugtify::notifyException($e);

    parent::report($e);
}
```

## Reporting handled exceptions

Reporting handled exceptions can be accomplished as follows:

```php
try {
    // Add some error code here
} catch (Exception $ex) {
    \RabbitDigital\Bugtify\Facades\Bugtify::notifyException($ex);
}
```

## License

The Bugtify for Laravel library is free software released under the MIT License. See [LICENSE](LICENSE) for details.
