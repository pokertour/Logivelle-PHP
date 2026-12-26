<?php

require __DIR__.'/../vendor/autoload.php';

function check(bool $ok, string $test): void
{
    if (! $ok) {
        throw new RuntimeException("Failed: $test");
    }
}

$dir = sys_get_temp_dir().'/lv-'.bin2hex(random_bytes(12));
mkdir($dir, 0700);
putenv("SDK_TEST_DIR=$dir");
$socket = stream_socket_server('tcp://127.0.0.1:0');
$address = stream_socket_get_name($socket, false);
fclose($socket);
$url = 'http://'.$address;
$server = proc_open([PHP_BINARY, '-S', $address, __DIR__.'/router.php'],
    [STDIN, STDOUT, ['file', "$dir/server.log", 'a']], $pipes);
register_shutdown_function(static function () use ($dir, $server) {
    proc_terminate($server);
    proc_close($server);
    foreach (glob("$dir/*") as $file) {
        unlink($file);
    }
    rmdir($dir);
});
for ($n = 0; $n < 100; $n++) {
    if ($ready = @stream_socket_client("tcp://$address", $errno, $error, 0.1)) {
        fclose($ready);
        break;
    }
    usleep(20000);
}
check($n < 100, 'start local receiver');
