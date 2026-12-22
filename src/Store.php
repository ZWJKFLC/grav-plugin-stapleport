<?php
declare(strict_types=1);

namespace Stapleport\Tips;

use PDO;
use RuntimeException;

final class Store
{
    private PDO $db;

    public function __construct(string $database, private string $treasury, private Collect $collect)
    {
        if (!Collect::valid_treasury($treasury) || !str_starts_with($database, '/') || !is_file($database)) {
            throw new RuntimeException('Pre-create a private SQLite file and set a valid treasury');
        }
        $this->db = new PDO('sqlite:'.$database, null, null, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
        $this->db->exec('PRAGMA busy_timeout = 3000');
        $this->db->exec('CREATE TABLE IF NOT EXISTS sp_orders (
            txn TEXT PRIMARY KEY NOT NULL, secret TEXT UNIQUE NOT NULL, ref TEXT UNIQUE NOT NULL,
            payload TEXT NOT NULL, state TEXT NOT NULL, checked INTEGER NOT NULL DEFAULT 0)');
        $this->db->exec('CREATE TABLE IF NOT EXISTS sp_rate (
            bucket INTEGER NOT NULL, visitor TEXT NOT NULL, hits INTEGER NOT NULL,
            PRIMARY KEY (bucket, visitor)) WITHOUT ROWID');
        $this->db->exec("CREATE INDEX IF NOT EXISTS sp_checkout_expired ON sp_orders(checked) WHERE state='expired' AND substr(secret, 1, 8) <> 'expired:'");
    }

    private function lookup(string $field, string $value): ?array
    {
        $query = $this->db->prepare("SELECT * FROM sp_orders WHERE $field=?");
        $query->execute([$value]);
        $row = $query->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return null;
        }
        $data = json_decode($row['payload'], true, 32, JSON_THROW_ON_ERROR);
        $i = $data['invoice'];
        if ($i['chain'] !== $this->collect->chain || $i['treasury'] !== $this->treasury
            || $i['amount'] !== $data['quote']['amount']
            || ($this->collect->test && $row['state'] === 'paid')
            || (isset($i['hub']) && ($i['hub'] !== $this->collect->hub || $i['token'] !== $this->collect->token))
            || $i['id'] !== $row['ref'] || $data['terms']['transactionId'] !== $row['txn']) {
            throw new RuntimeException('Order configuration changed');
        }
        return $data + ['state'=>$row['state'], 'key'=>$row['secret'], 'checked'=>(int)$row['checked']];
    }

    public function allow_creation(string $address): bool
    {
        $bucket = intdiv(time(), 60);
        $this->db->exec('BEGIN IMMEDIATE');
        try {
            $this->db->prepare('DELETE FROM sp_rate WHERE bucket < ?')->execute([$bucket - 1]);
            $limit = $this->db->prepare('INSERT INTO sp_rate (bucket, visitor, hits) VALUES (?, ?, 1)
                ON CONFLICT (bucket, visitor) DO UPDATE SET hits = hits + 1 WHERE hits < ?');
            $visitor = hash('sha256', $address);
            $limit->execute([$bucket, $visitor, 3]);
            $allowed = $limit->rowCount() === 1;
            if ($allowed) {
                $limit->execute([$bucket, '', 30]);
                $allowed = $limit->rowCount() === 1;
            }
            $this->db->exec($allowed ? 'COMMIT' : 'ROLLBACK');
            return $allowed;
        } catch (\Throwable $error) {
            $this->db->exec('ROLLBACK');
            throw $error;
        }
    }

    public function expire_cached_links(): void
    {
        $archive = $this->db->prepare("UPDATE sp_orders
            SET secret = 'expired:' || txn
            WHERE txn IN (SELECT txn FROM sp_orders WHERE state='expired' AND checked < ?
                AND substr(secret, 1, 8) <> 'expired:' ORDER BY checked LIMIT 100)");
        $archive->execute([time() - 30 * 86400]);
    }

    public function order(array $terms, ?string $ref): array
    {
        $txn = $terms['transactionId'];
        $order = $this->lookup('txn', $txn);
        if ($order !== null) {
            if ($order['terms'] !== $terms || ($ref !== null && $order['invoice']['id'] !== $ref)) {
                throw new RuntimeException('Order mismatch');
            }
            return $order;
        }
        if ($ref !== null) {
            throw new RuntimeException('Unknown order');
        }
        $quote = Quote::fetch($terms['currency'], $terms['total']);
        $invoice = $this->collect->create($this->treasury, bin2hex(random_bytes(16)), $quote['amount']);
        $key = bin2hex(random_bytes(24));
        $payload = json_encode(compact('terms','quote','invoice'), JSON_THROW_ON_ERROR);
        $insert = $this->db->prepare("INSERT INTO sp_orders(txn,secret,ref,payload,state) VALUES (?,?,?,?,'pending') ON CONFLICT(txn) DO NOTHING");
        $insert->execute([$txn,$key,$invoice['id'],$payload]);
        $saved = $this->lookup('txn', $txn);
        if ($saved['terms'] !== $terms) {
            throw new RuntimeException('Order mismatch');
        }
        return $saved;
    }

    public function status(array $order): string
    {
        if (!in_array($order['state'], ['pending','confirming'], true)) {
            return $order['state'];
        }
        $state = isset($order['invoice']['hub']) ? $this->collect->check($order['invoice']) : 'review';
        if (!in_array($state, ['pending','confirming','expired','review',$this->collect->test ? 'simulated':'paid'], true)) {
            throw new RuntimeException('Inconsistent state');
        }
        $update = $this->db->prepare("UPDATE sp_orders SET state=?, checked=? WHERE secret=? AND state IN ('pending','confirming')");
        $update->execute([$state,time(),$order['key']]);
        return $this->lookup('secret', $order['key'])['state'];
    }

    public function view(string $key): array
    {
        $order = $this->lookup('secret', $key);
        if (!$order) {
            throw new RuntimeException('Unknown order');
        }
        $state = isset($order['invoice']['hub']) && $order['checked'] > time()-4 ? $order['state'] : $this->status($order);
        $i = $order['invoice'];
        return [
            'invoice'=>['id'=>$i['id'],'amount'=>$i['amount'],'address'=>$i['wallet'],'chainId'=>$i['chain'],
                'expiresAt'=>$i['expires']*1000, 'test'=>$this->collect->test,
                'symbol'=>$this->collect->test ? ($i['chain'] === 78756 ? 'USDSP' : 'TEST') : 'USDT',
                'token'=>$this->collect->token],
            'state'=>$state === 'simulated'?'test_paid':$state, 'rate'=>$order['quote']['label'],
        ];
    }
}
