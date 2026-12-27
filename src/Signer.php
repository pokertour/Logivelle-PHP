<?php

declare(strict_types=1);

namespace Logivelle\Sdk;

use RuntimeException;

final class Signer
{
    private static function run(array $arguments, ?string $input = null): string
    {
        $file = tmpfile();
        if (! $file || ($input !== null && fwrite($file, $input) !== strlen($input))) {
            throw new RuntimeException('Cannot prepare signing input');
        }
        rewind($file);
        if ($input !== null) {
            $arguments = [...$arguments, '-in', stream_get_meta_data($file)['uri']];
        }
        $proc = proc_open(['openssl', ...$arguments], [$file, ['pipe', 'w'], ['file', '/dev/null', 'w']], $pipes);
        if (! is_resource($proc)) {
            throw new RuntimeException('OpenSSL unavailable');
        }
        $bytes = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        fclose($file);
        if (proc_close($proc) !== 0 || ! $bytes) {
            throw new RuntimeException('Signing failed');
        }

        return $bytes;
    }

    private static function publicBytes(string $file, int $size, int $length): string
    {
        $der = self::run(['pkey', '-in', $file, '-passin', 'pass:', '-pubout', '-outform', 'DER']);
        if (strlen($der) !== $size) {
            throw new RuntimeException('Unexpected key type');
        }

        return substr($der, -$length);
    }

    public static function publicKeys(string $dir, bool $hybrid): array
    {
        $keys = ['ed' => bin2hex(self::publicBytes("$dir/ed.pem", 44, 32))];
        if ($hybrid) {
            $keys['ml'] = base64_encode(self::publicBytes("$dir/ml.pem", 1974, 1952));
        }

        return $keys;
    }

    public static function headers(string $dir, bool $hybrid, string $token, string $body, string $path = Client::PATH): array
    {
        $time = time();
        $nonce = bin2hex(random_bytes(16));
        $parts = [];
        if ($hybrid) {
            $keys = self::publicKeys($dir, true);
            $parts = ['logivelle-hybrid-v1', $keys['ed'], hash('sha256', base64_decode($keys['ml']))];
        }
        $message = implode("\n", [...$parts, 'logivelle-v1', 'POST', $path, 'application/json',
            hash('sha256', $token), $time, $nonce, hash('sha256', $body)]);
        $sign = fn (string $file) => self::run(['pkeyutl', '-sign', '-rawin', '-inkey', $file, '-passin', 'pass:'], $message);
        $headers = [
            "X-Logivelle-Time: $time",
            "X-Logivelle-Nonce: $nonce",
            'X-Logivelle-Signature: '.bin2hex($sign("$dir/ed.pem")),
        ];
        if ($hybrid) {
            $headers[] = 'X-Logivelle-MLDSA65: '.base64_encode($sign("$dir/ml.pem"));
        }

        return $headers;
    }
}
