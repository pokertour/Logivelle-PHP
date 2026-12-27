<?php

use Logivelle\Sdk\Client;
use Logivelle\Sdk\Signer;

require __DIR__.'/server.php';

$client = new Client($url, ['app' => 'first', 'security' => 'second'], buffer: $dir, mask: ['email']);
check($client->send('hello', stream: 'missing') === 'configuration', 'unknown stream');
check((new Client('http://example.org', ['app' => 'first']))->send('hi') === 'configuration', 'https');
check($client->capture(new Exception('Bearer private-data'), 'security', ['details' => ['Email' => 'private-data', 'password' => 'private-data']], 'req-1') === 'sent', 'exception');
$first = file_get_contents("$dir/requests");
[$auth, $body] = json_decode($first, true);
check(! str_contains($first, 'private-data') && $auth === 'Bearer second' && $body['request_id'] === 'req-1' && $body['exception']['class'] === 'Exception', 'mask and route');
file_put_contents("$dir/status", '401');
check($client->send('rejected') === 'http_401', 'permanent failure');
file_put_contents("$dir/status", '503');
check($client->send('retry', context: ['access_token' => 'private-data']) === 'queued', 'queue');
check(! str_contains(file_get_contents("$dir/events.sqlite"), 'private-data'), 'redact before buffer');
unlink("$dir/status");
check((new Client($url, ['app' => 'different'], buffer: $dir))->flush()['sent'] === 0, 'no rerouting');
check($client->flush() === ['sent' => 1, 'dropped' => 0, 'pending' => 0], 'recovery');
$prepared = $client->prepare('test', context: ['password' => 'private-data']);
check(! str_contains($prepared,'private-data'), 'mask before serialization');
check($client->sendPrepared('app', [$prepared,$prepared]) === 'sent', 'batch');
check($client->sendPrepared('app', array_fill(0,51,$prepared)) === 'invalid', 'batch limit');
check($client->deployment('git-123') === 'sent', 'deployment');
if (getenv('TEST_SIGNING')) {
    foreach (['ed' => 'ED25519', 'ml' => 'ML-DSA-65'] as $name => $algorithm) {
        $p = proc_open(['openssl', 'genpkey', '-algorithm', $algorithm, '-out', "$dir/$name.pem"], [STDIN, STDOUT, STDERR], $pipes);
        check(proc_close($p) === 0, 'generation');
    }
    $public = Signer::publicKeys($dir, true);
    $headers = Signer::headers($dir, true, 'first', '{}');
    $msg = implode("\n", ['logivelle-hybrid-v1', $public['ed'], hash('sha256', base64_decode($public['ml'])),
        'logivelle-v1', 'POST', '/api/v1/events', 'application/json', hash('sha256', 'first'),
        explode(': ', $headers[0])[1], explode(': ', $headers[1])[1], hash('sha256', '{}')]);
    check(sodium_crypto_sign_verify_detached(hex2bin(explode(': ', $headers[2])[1]), $msg, hex2bin($public['ed'])), 'Ed25519');
    file_put_contents("$dir/msg", $msg);
    file_put_contents("$dir/sig", base64_decode(explode(': ', $headers[3])[1]));
    $p = proc_open(['openssl', 'pkeyutl', '-verify', '-rawin', '-inkey', "$dir/ml.pem", '-in', "$dir/msg", '-sigfile', "$dir/sig"], [STDIN, STDOUT, STDERR], $pipes);
    check(proc_close($p) === 0,'ML-DSA-65');
}
echo "PHP SDK OK\n";
