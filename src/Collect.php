<?php

declare(strict_types=1);

namespace Stapleport\Tips;

use RuntimeException;

final class Collect
{
    private const NATIVE = '0x0000000000000000000000000000000000000000';
    private const TOKEN = '0x55d398326f99059ff775485246999027b3197955';
    private const MAX = '115792089237316195423570985008687907853269984665640564039457584007913129639935';

    public readonly string $token;

    public function __construct(
        public readonly bool $test,
        private readonly string $rpc,
        public readonly string $hub,
        public readonly int $chain,
    ) {
        self::ensure(self::valid_rpc($rpc) && self::valid_treasury($hub));
        self::ensure($test ? $chain > 0 && $chain <= 2147483647 && $chain !== 56 : $chain === 56);
        $this->token = $test ? self::NATIVE : self::TOKEN;
    }

    public static function valid_rpc(string $url): bool
    {
        $parts = parse_url($url);
        return is_array($parts) && isset($parts['host'])
            && !isset($parts['user']) && !isset($parts['pass']) && !isset($parts['fragment'])
            && (($parts['scheme'] ?? '') === 'https'
                || (($parts['scheme'] ?? '') === 'http' && in_array($parts['host'], ['127.0.0.1', '[::1]'], true)));
    }

    private static function ensure(bool $ok): void
    {
        if (!$ok) {
            throw new RuntimeException('Collect verification unavailable or inconsistent.');
        }
    }

    public static function valid_treasury(string $address): bool
    {
        return preg_match('/^0x[0-9a-fA-F]{40}$/D', $address) === 1
            && !in_array(strtolower($address), [self::NATIVE, self::TOKEN], true);
    }

    private function http(array $body): array
    {
        $handle = curl_init($this->rpc);
        $buffer = '';
        curl_setopt_array($handle, [
            CURLOPT_CONNECTTIMEOUT => 3, CURLOPT_TIMEOUT => 8, CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_HTTPHEADER => ['Accept: application/json', 'Content-Type: application/json'],
            CURLOPT_USERAGENT => 'Grav-Stapleport/2.0',
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS | CURLPROTO_HTTP,
            CURLOPT_POSTFIELDS => json_encode($body, JSON_THROW_ON_ERROR),
            CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$buffer): int {
                if (strlen($buffer) + strlen($chunk) > 1048576) {
                    return 0;
                }
                $buffer .= $chunk;
                return strlen($chunk);
            },
        ]);
        self::ensure(curl_exec($handle) === true && curl_getinfo($handle, CURLINFO_RESPONSE_CODE) === 200);
        return json_decode($buffer, true, 32, JSON_THROW_ON_ERROR);
    }

    private function rpc(array $calls): array
    {
        $query = [];
        foreach ($calls as $id => [$method, $params]) {
            $query[] = ['id' => $id, 'method' => $method, 'params' => $params, 'jsonrpc' => '2.0'];
        }
        $items = $this->http($query);
        self::ensure(array_is_list($items) && count($items) === count($calls));
        $results = [];
        foreach ($items as $item) {
            $id = $item['id'] ?? null;
            self::ensure(is_int($id) && isset($calls[$id]) && !isset($results[$id])
                && ($item['jsonrpc'] ?? '') === '2.0' && !isset($item['error']) && isset($item['result']));
            $results[$id] = $item['result'];
        }
        ksort($results);
        return $results;
    }

    private static function compare(string $a, string $b): int
    {
        return (strlen($a) <=> strlen($b)) ?: strcmp($a, $b);
    }

    private static function integer(mixed $value): string
    {
        self::ensure(is_string($value) && preg_match('/^(0|[1-9][0-9]{0,77})$/D', $value)
            && self::compare($value, self::MAX) <= 0);
        return $value;
    }

    private static function due(string $amount): string
    {
        self::ensure(preg_match('/^(0|[1-9][0-9]{0,59})(?:\.([0-9]{1,18}))?$/D', $amount, $parts) === 1);
        return self::integer(ltrim($parts[1] . str_pad($parts[2] ?? '', 18, '0'), '0') ?: '0');
    }

    private static function add(string $a, string $b, int $factor = 1): string
    {
        $result = '';
        $carry = 0;
        for ($i = strlen($a) - 1, $j = strlen($b) - 1; $i >= 0 || $j >= 0 || $carry; $i--, $j--) {
            $carry += ($i >= 0 ? (int) $a[$i] * $factor : 0) + ($j >= 0 ? (int) $b[$j] : 0);
            $result = ($carry % 10) . $result;
            $carry = intdiv($carry, 10);
        }
        return $result;
    }

    private static function decode(string $hex): string
    {
        $number = '0';
        foreach (str_split($hex) as $digit) {
            $number = self::add($number, (string) hexdec($digit), 16);
        }
        return self::integer($number);
    }

    private static function word(string $hex): string
    {
        return str_pad($hex, 64, '0', STR_PAD_LEFT);
    }

    private function snapshot(string $treasury, string $channel, string $tag, array $saved = []): ?array
    {
        self::ensure(self::valid_treasury($treasury) && strtolower($treasury) !== $this->hub
            && preg_match('/^[0-9a-f]{32}$/D', $channel) === 1);
        $calls = [
            ['eth_chainId', []],
            ['web3_sha3', ['0x' . bin2hex($channel)]],
            ['eth_getBlockByNumber', [$tag, false]],
        ];
        if ($saved) {
            self::ensure(preg_match('/^0x[1-9a-f][0-9a-f]{0,11}$/D', $saved['block'] ?? '') === 1);
            $calls[] = ['eth_getBlockByNumber', [$saved['block'], false]];
        }
        $head = $this->rpc($calls);
        [$chain, $path, $header] = $head;
        $block = $header['number'] ?? '';
        $hash = $header['hash'] ?? '';
        self::ensure($chain === '0x' . dechex($this->chain) && preg_match('/^0x[a-f0-9]{64}$/D', $path)
            && preg_match('/^0x[1-9a-f][0-9a-f]{0,11}$/D', $block)
            && preg_match('/^0x[a-f0-9]{64}$/D', $hash)
            && preg_match('/^0x[1-9a-f][0-9a-f]{0,11}$/D', $header['timestamp'] ?? ''));
        $timestamp = hexdec(substr($header['timestamp'], 2));
        self::ensure($timestamp >= time() - ($this->test ? 1800 : 90) && $timestamp <= time() + 15);
        if ($saved) {
            self::ensure(($head[3]['number'] ?? '') === $saved['block']
                && ($head[3]['hash'] ?? '') === ($saved['hash'] ?? null)
                && $path === $saved['path']);
            if (hexdec($block) < hexdec($saved['block'])) {
                self::ensure($tag === 'finalized');
                return null;
            }
        }

        $owner = self::word(strtolower(substr($treasury, 2)));
        $asset = self::word(substr($this->token, 2));
        $key = substr($path, 2);
        $one = self::word('1');
        $offset = self::word('20');
        $pair = self::word('40');
        $input = $owner . $pair . $one . $offset . $asset . $pair . $one . $key;
        $call = static fn(string $to, string $data) => ['eth_call', [compact('to', 'data'), $block]];
        $calls = [
            ['eth_getCode', [$this->hub, $block]],
            $call($this->hub, '0xe51a9fea'),
            $call($this->hub, '0xe79bd9dd' . $owner . $key),
            $call($this->hub, '0x25b9516b' . $input),
        ];
        if (!$this->test) {
            $calls[] = ['eth_getCode', [$this->token, $block]];
            $calls[] = $call($this->token, '0x313ce567');
        }
        $results = $this->rpc($calls);
        [$hubCode, $version, $account, $output] = $results;
        if (!$this->test) {
            self::ensure($results[5] === '0x' . self::word('12'));
        }
        foreach ($this->test ? [$hubCode] : [$hubCode, $results[4]] as $code) {
            self::ensure(preg_match('/^0x[0-9a-f]+$/D', $code) && strlen($code) % 2 === 0);
        }
        self::ensure($version === '0x' . $one
            && preg_match('/^0x0{24}[0-9a-f]{40}$/D', $account)
            && preg_match('/^0x[0-9a-f]{768}$/D', $output));
        $wallet = '0x' . substr($account, -40);
        self::ensure(self::valid_treasury($wallet) && strtolower($treasury) !== $wallet && $wallet !== $this->hub
            && (!$saved || $wallet === $saved['wallet']));
        $words = str_split(substr($output, 2), 64);
        self::ensure(array_slice($words, 0, 4) === [$offset, $one, $offset, $pair]
            && array_slice($words, 5, 4) === [$one, $key, $asset, substr($account, 2)]
            && $words[4] === $words[11]);
        $received = self::decode($words[11]);
        self::ensure(self::add(self::decode($words[9]), self::decode($words[10])) === $received);
        [$after] = $this->rpc([['eth_getBlockByNumber', [$block, false]]]);
        self::ensure(($after['hash'] ?? '') === $hash && ($after['number'] ?? '') === $block);
        return compact('path', 'wallet', 'received', 'block', 'hash', 'timestamp');
    }

    public function create(string $treasury, string $channel, string $amount): array
    {
        $due = self::due($amount);
        self::ensure($due !== '0');
        $snap = $this->snapshot($treasury, $channel, 'finalized');
        $live = $this->snapshot($treasury, $channel, 'latest', $snap);
        self::ensure($live['received'] === $snap['received']);
        $baseline = $snap['received'];
        self::integer(self::add($baseline, $due));
        $id = bin2hex(random_bytes(16));
        $expires = time() + 1800;
        return compact('id', 'channel', 'treasury', 'amount', 'expires', 'baseline')
            + ['chain' => $this->chain, 'hub' => $this->hub, 'token' => $this->token,
                'wallet' => $snap['wallet'], 'path' => $snap['path'], 'block' => $snap['block'], 'hash' => $snap['hash']];
    }

    public function check(array $invoice): string
    {
        self::ensure($invoice['chain'] === $this->chain && $invoice['hub'] === $this->hub
            && $invoice['token'] === $this->token && is_int($invoice['expires']));
        $baseline = self::integer($invoice['baseline']);
        $target = self::integer(self::add($baseline, self::due($invoice['amount'])));
        $live = $this->snapshot($invoice['treasury'], $invoice['channel'], 'latest', $invoice);
        $final = $this->snapshot($invoice['treasury'], $invoice['channel'], 'finalized', $invoice);
        self::ensure(!$final || (hexdec($final['block']) <= hexdec($live['block'])
            && self::compare($final['received'], $live['received']) <= 0));
        if ($final && (self::compare($final['received'], $baseline) < 0
            || self::compare($final['received'], $target) > 0)) {
            return 'review';
        }
        if ($final && $final['received'] === $target && $final['timestamp'] < $invoice['expires']) {
            return $this->test ? 'simulated' : 'paid';
        }
        if ($final && $final['timestamp'] >= $invoice['expires']) {
            return $live['received'] === $baseline ? 'expired' : 'review';
        }
        if ($live['received'] !== $baseline || time() >= $invoice['expires']) {
            return 'confirming';
        }
        return 'pending';
    }
}
