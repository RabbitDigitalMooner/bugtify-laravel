<?php

namespace RabbitDigital\Bugtify\Tests;

use Exception;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ClientException;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request as HttpRequest;
use Illuminate\Support\Facades\Log;
use Monolog\Logger;
use Orchestra\Testbench\TestCase;
use PDOException;
use RabbitDigital\Bugtify\Bugtify;
use RabbitDigital\Bugtify\BugtifyLogger;
use RabbitDigital\Bugtify\BugtifyServiceProvider;

class BugtifyTest extends TestCase
{
    private const SECRET_URL = 'https://user:super-secret-token@pay.example.test/v3/payments?access_token=super-secret-token';

    private array $history = [];

    protected function getPackageProviders($app)
    {
        return [BugtifyServiceProvider::class];
    }

    protected function defineEnvironment($app)
    {
        $app['config']->set('cache.default', 'array');
    }

    public function test_guzzle_client_error_keeps_status_and_host_only()
    {
        $body = '{"cardNo":"4111111111111111","lineUserId":"secret-line-user-id"}';
        $exception = new ClientException(
            'Client error: `POST ' . self::SECRET_URL . '` resulted in a `400 Bad Request` response:' . "\n" . $body,
            new Request('POST', self::SECRET_URL),
            new Response(400, [], $body)
        );

        $bugtify = $this->bugtify();
        $bugtify->notifyException($exception);
        $bugtify->notifyException($exception);

        $this->assertCount(1, $this->history);
        $this->assertSame('ClientException', class_basename($this->embed()['title']));
        $this->assertSame('HTTP 400 pay.example.test', $this->embed()['description']);
        $this->assertPayloadHidesSecrets();
    }

    public function test_connection_failure_omits_the_request_url()
    {
        $exception = new ConnectException(
            'cURL error 28: timeout for ' . self::SECRET_URL,
            new Request('GET', self::SECRET_URL)
        );

        $this->bugtify()->notifyException($exception);

        $this->assertSame('HTTP connection failed pay.example.test', $this->embed()['description']);
        $this->assertPayloadHidesSecrets();
    }

    public function test_query_exception_keeps_sql_state_only()
    {
        $previous = new PDOException(
            'SQLSTATE[23505]: Unique violation: Key (linepay_user_id)=(secret-line-user-id) already exists'
        );
        $previous->errorInfo = ['23505', '7', 'Key (linepay_user_id)=(secret-line-user-id) already exists'];
        $exception = new QueryException(
            'pgsql',
            'insert into "users" ("linepay_user_id", "card_no") values (?, ?)',
            ['secret-line-user-id', '4111111111111111'],
            $previous
        );

        $bugtify = $this->bugtify();
        $bugtify->notifyException($exception);
        $bugtify->notifyException($exception);

        $this->assertCount(1, $this->history);
        $this->assertSame('SQLSTATE 23505', $this->embed()['description']);
        $this->assertPayloadHidesSecrets();
        $this->assertStringNotContainsString('insert into', $this->rawBody());
    }

    public function test_trace_omits_function_arguments()
    {
        try {
            $this->failWithSecret('secret-line-user-id');
        } catch (Exception $exception) {
            $this->bugtify()->notifyException($exception);
        }

        $this->assertSame('plain failure', $this->embed()['description']);
        $this->assertStringContainsString('failWithSecret()', $this->field('Trace'));
        $this->assertLessThanOrEqual(8, substr_count($this->field('Trace'), "\n") + 1);
        $this->assertStringNotContainsString('secret-line-user-id', $this->rawBody());
    }

    public function test_password_and_pin_are_masked_in_every_sent_string()
    {
        $leaks = [
            'Hunter2!secret',
            '482913',
            'Pa55w0rd-xyz',
            '7391',
            'topsecret99',
            'n3wPass',
            '5555',
            'camel-pw-leak',
            'esc-leak',
        ];
        $exception = new Exception(
            'Login failed for {"username":"jane","password":"Hunter2!secret","card_pin":482913}'
            . ' form_params: user_password=Pa55w0rd-xyz&PIN=7391&pwd=topsecret99&userPassword=camel-pw-leak'
            . " context: ['new_password' => 'n3wPass', 'Pin' => '5555'] Shipping: express"
            . ' spinning=5 PinController.php:12'
            . ' escaped {\\"password\\":\\"esc-leak\\"}'
        );

        $this->bugtify()->notifyException($exception);

        foreach ($leaks as $leak) {
            $this->assertStringNotContainsString($leak, $this->rawBody());
        }
        $description = $this->embed()['description'];
        $this->assertStringContainsString('"password":"[REDACTED]"', $description);
        $this->assertStringContainsString('user_password=[REDACTED]', $description);
        $this->assertStringContainsString('PIN=[REDACTED]', $description);
        $this->assertStringContainsString('pwd=[REDACTED]', $description);
        $this->assertStringContainsString('userPassword=[REDACTED]', $description);
        $this->assertStringContainsString('Shipping: express', $description);
        $this->assertStringContainsString('spinning=5', $description);
        $this->assertStringContainsString('PinController.php:12', $description);
        $this->assertStringContainsString('"username":"jane"', $description);
    }

    public function test_request_field_is_method_and_path_without_query()
    {
        $this->app->instance('request', HttpRequest::create(
            'https://app.example.test/orders/42?access_token=super-secret-token',
            'POST'
        ));

        $this->bugtify()->notifyException(new Exception('boom'));

        $this->assertSame('POST orders/42', $this->field('Request'));
        $this->assertStringNotContainsString('super-secret-token', $this->rawBody());
    }

    public function test_webhook_call_uses_short_timeouts()
    {
        $this->bugtify(['timeout' => 1])->notifyException(new Exception('boom'));

        $options = $this->history[0]['options'];
        $this->assertSame(1.0, (float) $options['timeout']);
        $this->assertSame(1.0, (float) $options['connect_timeout']);
    }

    public function test_empty_webhook_logs_warning_and_sends_nothing()
    {
        Log::spy();

        $this->bugtify(['discord' => ['webhook' => '']])->notifyException(new Exception('boom'));

        $this->assertCount(0, $this->history);
        Log::shouldHaveReceived('warning')->once();
    }

    public function test_environments_outside_the_list_send_nothing()
    {
        $this->bugtify(['environments' => ['production', 'staging']])->notifyException(new Exception('boom'));

        $this->assertCount(0, $this->history);
    }

    public function test_throttle_window_is_configurable()
    {
        $bugtify = $this->bugtify(['throttle_seconds' => 5]);
        $exception = new Exception('boom');

        $bugtify->notifyException($exception);
        $bugtify->notifyException($exception);
        $this->travel(6)->seconds();
        $bugtify->notifyException($exception);

        $this->assertCount(2, $this->history);
    }

    public function test_discord_failure_is_swallowed()
    {
        $this->bugtify([], [new Response(500)])->notifyException(new Exception('boom'));

        $this->assertCount(1, $this->history);
    }

    public function test_log_channel_handler_sends_logged_exceptions()
    {
        $logger = new Logger('bugtify', [new BugtifyLogger($this->bugtify())]);

        $logger->error('failed', ['exception' => new Exception('boom')]);

        $this->assertSame('boom', $this->embed()['description']);
    }

    public function test_provider_merges_config_under_bugtify_key()
    {
        $this->assertSame(['production', 'staging'], config('bugtify.environments'));
        $this->assertSame(60, config('bugtify.throttle_seconds'));
        $this->assertFalse(config()->has('config.discord'));
        $this->assertInstanceOf(Bugtify::class, $this->app->make('bugtify'));
    }

    private function bugtify(array $config = [], ?array $responses = null): Bugtify
    {
        $stack = HandlerStack::create(new MockHandler($responses ?? array_fill(0, 3, new Response(204))));
        $stack->push(Middleware::history($this->history));

        return new Bugtify(array_replace([
            'discord'      => ['webhook' => 'https://discord.test/api/webhooks/1/token'],
            'environments' => ['testing'],
        ], $config), new Client(['handler' => $stack]));
    }

    private function rawBody(): string
    {
        return (string) $this->history[0]['request']->getBody();
    }

    private function embed(): array
    {
        return json_decode($this->rawBody(), true)['embeds'][0];
    }

    private function field(string $name): string
    {
        foreach ($this->embed()['fields'] as $field) {
            if ($field['name'] === $name) {
                return $field['value'];
            }
        }

        $this->fail("Field {$name} was not sent");
    }

    private function assertPayloadHidesSecrets(): void
    {
        $body = $this->rawBody();

        $this->assertStringNotContainsString('super-secret-token', $body);
        $this->assertStringNotContainsString('4111111111111111', $body);
        $this->assertStringNotContainsString('secret-line-user-id', $body);
        $this->assertStringNotContainsString('/v3/payments', $body);
    }

    private function failWithSecret($secret)
    {
        throw new Exception('plain failure');
    }
}
