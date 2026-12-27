<?php

declare(strict_types=1);

namespace Logivelle\Sdk;

use Throwable;

final class Client
{
    public const PATH = '/api/v1/events';

    private const LEVELS = ['debug', 'info', 'notice', 'warning', 'error', 'critical', 'alert', 'emergency'];

    public function __construct(
        private readonly string $url,
        private readonly array $streams,
        private readonly string $environment = 'production',
        private readonly ?string $buffer = null,
        private readonly int $timeoutMs = 1500,
        private readonly array $mask = [],
    ) {}

    private function stream(string $name): array
    {
        $raw = $this->streams[$name] ?? null;

        return is_string($raw) ? ['key' => $raw] : ($raw ?? []);
    }

    public function route(string $name): string
    {
        return hash('sha256', implode("\0", [$this->url, $name, $this->stream($name)['key'] ?? '']));
    }

    private function clean(mixed $value, int $depth = 0, int &$remaining = 65536): mixed
    {
        $remaining -= is_string($value) ? strlen($value) + 1 : 8;
        if ($remaining < 0) {
            throw new \LengthException('Context too large');
        }
        if (is_string($value)) {
            $value = preg_replace('~\bBearer\s+[^\s,;]+~i', 'Bearer [redacted]', $value);

            return preg_replace('~\b(password|secret|token|api[_-]?key)\s*[:=]\s*[^\s,;]+~i', '$1=[redacted]', $value);
        }
        if (! is_array($value)) {
            return is_scalar($value) || $value === null ? $value : '[omitted]';
        }
        if ($depth >= 6) {
            return '[omitted]';
        }
        $out = [];
        foreach (array_slice($value, 0, 100, true) as $key => $item) {
            $remaining -= strlen((string) $key);
            $private = preg_match('/passw|passwd|secret|token|authorization|cookie|api[_-]?key|private[_-]?key/i', (string) $key)
                || in_array(strtolower((string) $key), array_map('strtolower', $this->mask), true);
            $out[$key] = $private ? '[redacted]' : $this->clean($item, $depth + 1, $remaining);
        }

        return $out;
    }

    public function capture(Throwable $error, string $stream = 'app', array $context = [], ?string $requestId = null): string
    {
        return $this->send($error->getMessage() ?: $error::class, 'error', $stream, ['exception' => $error] + $context, $requestId);
    }

    public function send(string $message, string $level = 'info', string $stream = 'app', array $context = [],
        ?string $requestId = null, array $tags = [], ?string $release = null, ?int $httpStatus = null): string
    {
        $event = $this->prepare($message, $level, $context, $requestId, $tags, $release, $httpStatus);

        return $event === null ? 'invalid' : $this->sendPrepared($stream, [$event]);
    }

    public function prepare(string $message, string $level = 'info', array $context = [],
        ?string $requestId = null, array $tags = [], ?string $release = null, ?int $httpStatus = null): ?string
    {
        try {
            if (! in_array($level, self::LEVELS, true) || trim($message) === '') {
                return null;
            }
            $error = $context['exception'] ?? null;
            $event = ['message' => mb_substr($this->clean($message), 0, 4000), 'level' => $level,
                'environment' => $this->environment];
            if ($error instanceof Throwable) {
                unset($context['exception']);
                $event['exception'] = ['class' => $error::class, 'file' => basename($error->getFile()), 'line' => $error->getLine()];
            }
            if ($requestId !== null && preg_match('/^[a-zA-Z0-9._:-]{1,128}$/D', $requestId)) {
                $event['request_id'] = $requestId;
            }
            if ($context) {
                $event['context'] = $this->clean($context);
            }
            if ($tags) {
                $event['tags'] = $this->clean($tags);
            }
            if ($release) {
                $event['release'] = mb_substr($release, 0, 150);
            }
            if ($httpStatus !== null) {
                $event['http_status'] = $httpStatus;
            }
            $body = json_encode($event, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
            if (strlen($body) > 65536) {
                return null;
            }
            return $body;
        } catch (Throwable) {
            return null;
        }
    }

    /** @param list<string> $events JSON strings returned by prepare(), already masked. */
    public function sendPrepared(string $stream, array $events, bool $buffer = true): string
    {
        if (! $events || count($events) > 50 || ! array_is_list($events)) {
            return 'invalid';
        }
        try {
            foreach ($events as $event) {
                if (! is_string($event) || strlen($event) > 65536 || ! isset(json_decode($event, true)['message'])) {
                    return 'invalid';
                }
            }
            $body = count($events) === 1 ? $events[0] : '{"events":['.implode(',', $events).']}';
            if (strlen($body) > 524288) {
                return 'invalid';
            }
            $result = $this->deliver($stream, $body);
            if ($result !== 'retry' || ! $buffer || ! $this->buffer) {
                return $result;
            }
            $queue = new Buffer($this->buffer);
            foreach ($events as $event) {
                if (! $queue->push($this->route($stream), $event)) {
                    return 'full';
                }
            }

            return 'queued';
        } catch (Throwable) {
            return 'failed';
        }
    }

    public function deployment(string $release, string $stream = 'app'): string
    {
        if (! preg_match('/^[a-zA-Z0-9._:+\/-]{1,150}$/D', $release)) {
            return 'invalid';
        }

        return $this->deliver($stream, json_encode(['release' => $release, 'environment' => $this->environment], JSON_INVALID_UTF8_SUBSTITUTE), '/api/v1/deployments');
    }

    public function flush(int $limit = 20): array
    {
        if (! $this->buffer) {
            return ['sent' => 0, 'dropped' => 0, 'pending' => 0];
        }
        $routes = [];
        foreach (array_keys($this->streams) as $name) {
            $routes[$this->route($name)] = $name;
        }

        return (new Buffer($this->buffer))->flush($routes, $this->deliver(...), $limit);
    }

    private function deliver(string $name, string $body, ?string $path = null): string
    {
        $path ??= self::PATH.(str_starts_with($body, '{"events":[') ? '/batch' : '');
        try {
            $stream = $this->stream($name);
            $key = $stream['key'] ?? '';
            $mode = $stream['mode'] ?? 'standard';
            $dir = $stream['dir'] ?? '';
            if (! preg_match('~^(?:https://[a-zA-Z0-9.-]+|http://127\.0\.0\.1)(?::[0-9]{1,5})?/?$~D', $this->url)
                || ! preg_match('/^[a-zA-Z0-9_-]+$/D', $key)
                || ! in_array($mode, ['standard', 'signed', 'strict', 'hybrid', 'hybrid_strict'], true)
                || ($mode !== 'standard' && ! str_starts_with($dir, '/'))) {
                return 'configuration';
            }
            $headers = ['Authorization: Bearer '.$key, 'Content-Type: application/json'];
            if (in_array($mode, ['strict', 'hybrid_strict'], true) && (! str_starts_with($this->url, 'https://') || ! is_readable("$dir/client.crt") || ! is_readable("$dir/client.key"))) {
                return 'configuration';
            }
            $ch = curl_init(rtrim($this->url, '/').$path);
            if ($mode !== 'standard') {
                $headers = array_merge($headers, Signer::headers($dir, str_starts_with($mode, 'hybrid'), $key, $body, $path));
            }
            if (in_array($mode, ['strict', 'hybrid_strict'], true)) {
                curl_setopt_array($ch, [CURLOPT_SSLCERT => "$dir/client.crt", CURLOPT_SSLKEY => "$dir/client.key"]);
            }
            curl_setopt_array($ch, [CURLOPT_POSTFIELDS => $body, CURLOPT_HTTPHEADER => $headers,
                CURLOPT_TIMEOUT_MS => max(100, min(10000, $this->timeoutMs)), CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_WRITEFUNCTION => static fn ($handle, $data) => strlen($data)]);
            if (curl_exec($ch) === false) {
                return 'retry';
            }
            $code = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            if ($code === 201) {
                return 'sent';
            }

            return ($code >= 500 || in_array($code, [408, 429], true)) ? 'retry' : 'http_'.$code;
        } catch (Throwable) {
            return 'configuration';
        }
    }
}
