<?php

declare(strict_types=1);

namespace Logivelle\Sdk;

use PDO;
use RuntimeException;

final class Buffer
{
    private PDO $db;

    public function __construct(string $directory)
    {
        if (! is_dir($directory) && ! @mkdir($directory, 0700, true) && ! is_dir($directory)) {
            throw new RuntimeException('Cannot create queue directory');
        }
        if (fileperms($directory) & 0077) {
            throw new RuntimeException('Queue directory must be private');
        }
        $this->db = new PDO("sqlite:$directory/events.sqlite", null, null, [PDO::ATTR_TIMEOUT => 1]);
        $this->db->exec('CREATE TABLE IF NOT EXISTS pending (
            id INTEGER PRIMARY KEY AUTOINCREMENT, route TEXT, body TEXT, created INTEGER, due INTEGER, attempts INTEGER DEFAULT 0
        )');
    }

    public function push(string $route, string $body): bool
    {
        $now = time();
        $this->db->exec('DELETE FROM pending WHERE created <= '.($now - 86400));
        $insert = $this->db->prepare('INSERT INTO pending (route,body,created,due)
            SELECT ?,?,?,? WHERE (SELECT COUNT(*) FROM pending) < 1000');
        $insert->execute([$route, $body, $now, $now]);

        return $insert->rowCount() === 1;
    }

    public function flush(array $routes, callable $deliver, int $limit): array
    {
        $now = time();
        $expired = $this->db->exec('DELETE FROM pending WHERE created <= '.($now - 86400));
        $report = ['sent' => 0, 'dropped' => $expired, 'pending' => 0];
        $rows = $this->db->query("SELECT id,route,attempts,due FROM pending WHERE due <= $now ORDER BY due,id")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $row) {
            if ($limit <= 0) {
                break;
            }
            if (! isset($routes[$row['route']])) {
                continue;
            }
            $claim = $this->db->prepare('UPDATE pending SET due=? WHERE id=? AND due=?');
            $claim->execute([time() + 60, $row['id'], $row['due']]);
            if (! $claim->rowCount()) {
                continue;
            }
            $limit--;
            $body = $this->db->query('SELECT body FROM pending WHERE id='.(int) $row['id'])->fetchColumn();
            $result = $deliver($routes[$row['route']], $body);
            if ($result === 'retry') {
                $delay = min(3600, 30 * (2 ** min(7, $row['attempts'])));
                $this->db->prepare('UPDATE pending SET due=?, attempts=attempts+1 WHERE id=?')
                    ->execute([time() + $delay, $row['id']]);
            } else {
                $this->db->prepare('DELETE FROM pending WHERE id=?')->execute([$row['id']]);
                $report[$result === 'sent' ? 'sent' : 'dropped']++;
            }
        }
        $report['pending'] = (int) $this->db->query('SELECT COUNT(*) FROM pending')->fetchColumn();

        return $report;
    }
}
