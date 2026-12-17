<?php

namespace RabbitDigital\Bugtify;

use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\NetworkException;
use GuzzleHttp\Exception\RequestException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Psr\Http\Message\ResponseInterface;

class Bugtify
{
    private const TRACE_FRAMES = 8;
    private const TITLE_CAP = 256;
    private const DESCRIPTION_CAP = 3500;
    private const FIELD_CAP = 1024;
    private const REDACTED = '[REDACTED]';

    private $webhookUrl;
    private $embedColor;
    private $environments;
    private $timeout;
    private $throttleSeconds;
    private $client;

    public function __construct(array $config, ?ClientInterface $client = null)
    {
        $this->webhookUrl = $config['discord']['webhook'] ?? null;
        $this->embedColor = (int) ($config['discord']['embed_color'] ?? 15548997);
        $this->environments = $config['environments'] ?? ['production', 'staging'];
        $this->timeout = (float) ($config['timeout'] ?? 1);
        $this->throttleSeconds = (int) ($config['throttle_seconds'] ?? 60);
        $this->client = $client ?? new Client();
    }

    public function handle(\Throwable $exception): void
    {
        $this->notifyException($exception);
    }

    public function notifyException($exception)
    {
        if (! app()->environment($this->environments)) {
            return;
        }

        if (empty($this->webhookUrl)) {
            Log::warning('Bugtify Discord webhook is not configured');

            return;
        }

        if (! $this->throttleAllows($exception)) {
            return;
        }

        $this->send($this->embed($exception));
    }

    private function embed(\Throwable $e): array
    {
        $fields = [
            [
                'name'   => 'Environment',
                'value'  => $this->scrub((string) app()->environment(), self::FIELD_CAP),
                'inline' => true,
            ],
            [
                'name'  => 'Location',
                'value' => $this->scrub($e->getFile() . ':' . $e->getLine(), self::FIELD_CAP),
            ],
        ];

        $request = $this->requestLabel();
        if ($request !== '') {
            $fields[] = ['name' => 'Request', 'value' => $this->scrub($request, self::FIELD_CAP)];
        }

        $trace = $this->safeTrace($e);
        if ($trace !== '') {
            $fields[] = ['name' => 'Trace', 'value' => $this->scrub($trace, self::FIELD_CAP)];
        }

        $message = $this->safeMessage($e);

        return [
            'title'       => $this->scrub(get_class($e), self::TITLE_CAP),
            'description' => $this->scrub($message === '' ? '(no message)' : $message, self::DESCRIPTION_CAP),
            'color'       => $this->embedColor,
            'fields'      => $fields,
        ];
    }

    private function send(array $embed): void
    {
        try {
            $this->client->request('POST', $this->webhookUrl, [
                'json'            => ['embeds' => [$embed]],
                'timeout'         => $this->timeout,
                'connect_timeout' => $this->timeout,
            ]);
        } catch (\Throwable $e) {
            $response = $this->responseOf($e);

            Log::warning('Bugtify failed to send Discord notification', [
                'error'  => get_class($e),
                'status' => $response ? $response->getStatusCode() : null,
            ]);
        }
    }

    private function requestLabel(): string
    {
        if (! app()->bound('request')) {
            return '';
        }

        $request = app('request');

        return trim($request->getMethod() . ' ' . $request->path());
    }

    /**
     * Guzzle messages carry the request URL and response body.
     * Query messages carry SQL with bound values.
     */
    private function safeMessage(\Throwable $e): string
    {
        if ($this->isHttpFailure($e)) {
            return $this->httpFailureSummary($e);
        }

        if ($e instanceof QueryException) {
            return $this->queryFailureSummary($e);
        }

        return trim($e->getMessage());
    }

    /**
     * Guzzle 7 keeps ConnectException outside RequestException.
     * Guzzle 8 puts connection failures under NetworkException.
     */
    private function isHttpFailure(\Throwable $e): bool
    {
        return $e instanceof RequestException
            || $e instanceof ConnectException
            || $e instanceof NetworkException;
    }

    /**
     * Guzzle 7 RequestException has a nullable getResponse().
     * Guzzle 8 only has it on ResponseException, a RequestException subclass.
     */
    private function responseOf(\Throwable $e): ?ResponseInterface
    {
        return $e instanceof RequestException && method_exists($e, 'getResponse') ? $e->getResponse() : null;
    }

    private function httpFailureSummary(\Throwable $e): string
    {
        $host = $e->getRequest()->getUri()->getHost() ?: 'unknown-host';

        $response = $this->responseOf($e);
        if ($response) {
            return 'HTTP ' . $response->getStatusCode() . ' ' . $host;
        }

        return 'HTTP connection failed ' . $host;
    }

    private function queryFailureSummary(QueryException $e): string
    {
        $sqlState = (string) ($e->errorInfo[0] ?? '');
        if ($sqlState === '') {
            $sqlState = (string) ($e->getCode() ?: 'unknown');
        }

        return 'SQLSTATE ' . $sqlState;
    }

    private function safeTrace(\Throwable $e): string
    {
        $lines = [];

        foreach (array_slice($e->getTrace(), 0, self::TRACE_FRAMES) as $index => $frame) {
            $location = isset($frame['file']) ? $frame['file'] . '(' . $frame['line'] . ')' : '[internal]';
            $call = isset($frame['class'])
                ? $frame['class'] . ($frame['type'] ?? '->') . $frame['function']
                : $frame['function'];

            $lines[] = '#' . $index . ' ' . $location . ': ' . $call . '()';
        }

        return implode("\n", $lines);
    }

    private function throttleAllows(\Throwable $e): bool
    {
        if ($this->throttleSeconds <= 0) {
            return true;
        }

        try {
            return Cache::add($this->throttleKey($e), 1, $this->throttleSeconds);
        } catch (\Throwable $cacheException) {
            Log::warning('Bugtify throttle cache unavailable');

            return true;
        }
    }

    private function throttleKey(\Throwable $e): string
    {
        $parts = [get_class($e)];

        if ($this->isHttpFailure($e)) {
            $parts[] = $this->httpFailureSummary($e);
        } elseif ($e instanceof QueryException) {
            $parts[] = $this->queryFailureSummary($e);
            $parts[] = md5($e->getSql());
        } else {
            $parts[] = $e->getFile();
            $parts[] = $e->getLine();
        }

        return 'bugtify:exception:' . md5(implode('|', $parts));
    }

    private function mask(string $value): string
    {
        $value = $this->maskJsonStringPairs($value);
        $value = $this->maskJsonNumericPairs($value);
        $value = $this->maskPhpArrayPairs($value);
        $value = $this->maskFormOrQueryPairs($value);
        $value = $this->maskBareColonPairsWithoutDots($value);

        return $value;
    }

    private function maskJsonStringPairs(string $value): string
    {
        return $this->replace(
            '/(\\\\?["\'])([^"\'\\\\]+)\1\s*:\s*(\\\\?["\'])(.*?)(\\\\?\3)/',
            $value,
            function (array $m): string {
                if (! $this->isSecretKey($m[2])) {
                    return $m[0];
                }

                return $m[1] . $m[2] . $m[1] . ':' . $m[3] . self::REDACTED . $m[5];
            }
        );
    }

    private function maskJsonNumericPairs(string $value): string
    {
        return $this->replace(
            '/(\\\\?["\'])([^"\'\\\\]+)\1\s*:\s*(-?\d+)/',
            $value,
            function (array $m): string {
                if (! $this->isSecretKey($m[2])) {
                    return $m[0];
                }

                return $m[1] . $m[2] . $m[1] . ':"' . self::REDACTED . '"';
            }
        );
    }

    private function maskPhpArrayPairs(string $value): string
    {
        return $this->replace(
            "/'([^']+)'\\s*=>\\s*'([^']*)'/",
            $value,
            function (array $m): string {
                if (! $this->isSecretKey($m[1])) {
                    return $m[0];
                }

                return "'" . $m[1] . "' => '" . self::REDACTED . "'";
            }
        );
    }

    private function maskFormOrQueryPairs(string $value): string
    {
        return $this->replace(
            '/(^|[&?\s.,])([A-Za-z0-9_.\-\[\]]+)\s*=\s*([^&\s#]*)/',
            $value,
            function (array $m): string {
                if (! $this->isSecretKey($m[2])) {
                    return $m[0];
                }

                return $m[1] . $m[2] . '=' . self::REDACTED;
            }
        );
    }

    private function maskBareColonPairsWithoutDots(string $value): string
    {
        return $this->replace(
            '/(^|[\s,{])([A-Za-z0-9_\-\[\]]+)\s*:\s*([^\s,}&]+)/',
            $value,
            function (array $m): string {
                if (! $this->isSecretKey($m[2])) {
                    return $m[0];
                }

                return $m[1] . $m[2] . ': ' . self::REDACTED;
            }
        );
    }

    private function replace(string $pattern, string $value, callable $callback): string
    {
        $masked = preg_replace_callback($pattern, $callback, $value);

        return is_string($masked) ? $masked : $value;
    }

    private function isSecretKey(string $key): bool
    {
        $key = trim($key, "[]\"'");
        $parts = preg_split('/[_.\-\[\]]+|(?<=[a-z])(?=[A-Z])/', $key) ?: [];

        foreach ($parts as $part) {
            if ($part !== '' && in_array(strtolower($part), ['password', 'passwd', 'pwd', 'pin'], true)) {
                return true;
            }
        }

        return false;
    }

    private function scrub(string $value, int $limit): string
    {
        $value = $this->mask($value);

        if (mb_strlen($value) <= $limit) {
            return $value;
        }

        return rtrim(mb_substr($value, 0, $limit - 3)) . '...';
    }
}
