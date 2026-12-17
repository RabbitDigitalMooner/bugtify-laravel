# Rationale

Goal: stop Bugtify from posting secrets (URLs, bodies, SQL, trace arguments, passwords, PINs) to Discord, and stop it from stalling or flooding.

## Shape chosen: A

All logic stays in `Bugtify` as private helpers, matching `DiscordService` from rr-rabbit-line-pay-api.
The public surface grows by one optional constructor argument, `?ClientInterface $client`, used by tests to record the real HTTP request.

Every string in the embed passes through one `scrub()` step that masks password and pin values, then truncates to the Discord limit.
Masking runs after summarization and before truncation, so a cut can never split a key from its value.

## Rejected: B

B (`Alert` value object, pure `ExceptionSummarizer`, thin sender) adds two public classes to the package API.
Nothing outside `Bugtify` would use them. The summarizer is already testable through the public API with a mocked Guzzle handler, so the split only adds files.

## Other choices rejected

- Overriding a public `sendDiscordNotification()` in a test subclass, as the reference does. Injecting the Guzzle client tests the actual request body and timeout options instead.
- Blind digit or "secret-looking" regexes. Masking is keyed on `password|passwd|pwd|pin` with key-boundary rules, so `Shipping: express` or `PinController.php:12` stay readable.
- Keeping `enabled_limit_notification`, `max_limit_notification`, `limit_title`, `limit_description`. The throttle is now always on with `throttle_seconds` (0 disables), and lengths use fixed Discord limits.

## Verification

`vendor/bin/phpunit`: 13 tests pass on PHP 8.6 with Guzzle 8.8.1 and Guzzle 7.19.1.
With masking disabled, the password/pin test fails. With the HTTP/SQL summary disabled, the three secrecy tests fail.
