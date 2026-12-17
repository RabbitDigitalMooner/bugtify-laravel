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
                'value'  => $this->scrub((string) app()->environment(), 1024),
                'inline' => true,
            ],
            [
                'name'  => 'Location',
                'value' => $this->scrub($e->getFile() . ':' . $e->getLine(), 1024),
            ],
        ];

        $request = $this->requestLabel();
        if ($request !== '') {
            $fields[] = ['name' => 'Request', 'value' => $this->scrub($request, 1024)];
        }

        $trace = $this->safeTrace($e);
        if ($trace !== '') {
            $fields[] = ['name' => 'Trace', 'value' => $this->scrub($trace, 1024)];
        }

        $message = $this->safeMessage($e);

        return [
            'title'       => $this->scrub(get_class($e), 256),
            'description' => $this->scrub($message === '' ? '(no message)' : $message, 2000),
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

    /**
     * Frames without arguments. Argument values can carry tokens and bound SQL.
     */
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

    /**
     * Collapses repeats of the same failure to one Discord post per window.
     */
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

    /**
     * Defense in depth for secrets the summaries above did not remove,
     * such as form params embedded in a generic exception message.
     */
    private function mask(string $value): string
    {
        $key = '[\w.\-\[\]]*?(?:password|passwd|pwd|pin)(?:[_\-]\w*)?\]?';
        $assign = '\\\\?["\']?\s*(?:=>|:|=)\s*';

        $value = preg_replace(
            '/(' . $key . $assign . '\\\\?(["\']))(.*?)(\\\\?\2)/i',
            '$1' . self::REDACTED . '$4',
            $value
        );

        return preg_replace(
            '/(' . $key . $assign . ')(?![\\\\"\'])[^\s&,;"\'}\]<>]+/i',
            '$1' . self::REDACTED,
            $value
        );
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
