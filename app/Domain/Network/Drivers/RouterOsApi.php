<?php

declare(strict_types=1);

namespace App\Domain\Network\Drivers;

use App\Domain\Network\CommandRejected;
use App\Domain\Network\RouterUnreachable;

/** Minimal RouterOS API client (word protocol over a socket). Only what the MikroTik driver needs. */
final class RouterOsApi
{
    /** @var resource|null */
    private $socket = null;

    public function __construct(private readonly string $host, private readonly int $port, private readonly bool $ssl, private readonly int $timeout = 5) {}

    public static function encodeLength(int $len): string
    {
        return match (true) {
            $len < 0x80 => pack('C', $len),
            $len < 0x4000 => pack('n', $len | 0x8000),
            $len < 0x200000 => substr(pack('N', $len | 0xC00000), 1),
            $len < 0x10000000 => pack('N', $len | 0xE0000000),
            default => "\xF0".pack('N', $len),
        };
    }

    /** @param list<string> $words */
    public static function encodeSentence(array $words): string
    {
        $out = '';
        foreach ($words as $w) {
            $out .= self::encodeLength(strlen($w)).$w;
        }

        return $out."\x00";
    }

    public function connect(string $user, #[\SensitiveParameter] string $password): void
    {
        $scheme = $this->ssl ? 'ssl' : 'tcp';
        $ctx = stream_context_create(['ssl' => ['verify_peer' => false, 'verify_peer_name' => false, 'allow_self_signed' => true, 'security_level' => 0]]);
        $s = @stream_socket_client("{$scheme}://{$this->host}:{$this->port}", $errno, $err, $this->timeout, STREAM_CLIENT_CONNECT, $ctx);
        if ($s === false) {
            throw new RouterUnreachable("cannot connect to {$this->host}:{$this->port} ({$err})");
        }
        stream_set_timeout($s, $this->timeout);
        $this->socket = $s;
        try {
            $this->command('/login', ['name' => $user, 'password' => $password]);
        } catch (CommandRejected $e) {
            $this->close();
            throw new RouterUnreachable('login refused by router'); // bad credentials count as "cannot reach", they need a human
        }
    }

    /**
     * @param  array<string, string>  $attrs  sent as =key=value
     * @param  array<string, string>  $query  sent as ?key=value
     * @return list<array<string, string>> one array per !re reply
     */
    public function command(string $cmd, array $attrs = [], array $query = []): array
    {
        $words = [$cmd];
        foreach ($attrs as $k => $v) {
            $words[] = "={$k}={$v}";
        }
        foreach ($query as $k => $v) {
            $words[] = "?{$k}={$v}";
        }
        $this->write(self::encodeSentence($words));

        $rows = [];
        while (true) {
            $sentence = $this->readSentence();
            $type = array_shift($sentence);
            $data = [];
            foreach ($sentence as $w) {
                if (preg_match('/^=([^=]*)=(.*)$/s', $w, $m) === 1) {
                    $data[$m[1]] = $m[2];
                }
            }
            if ($type === '!re') {
                $rows[] = $data;
            } elseif ($type === '!done') {
                return $rows;
            } elseif ($type === '!trap') {
                throw new CommandRejected($data['message'] ?? 'router refused the command');
            } else {
                throw new RouterUnreachable('unexpected reply from router');
            }
        }
    }

    public function close(): void
    {
        if ($this->socket !== null) {
            fclose($this->socket);
            $this->socket = null;
        }
    }

    private function write(string $data): void
    {
        if ($this->socket === null || @fwrite($this->socket, $data) === false) {
            throw new RouterUnreachable('connection lost while sending');
        }
    }

    /** @return list<string> */
    private function readSentence(): array
    {
        $words = [];
        while (($w = $this->readWord()) !== '') {
            $words[] = $w;
        }

        return $words;
    }

    private function readWord(): string
    {
        $b = ord($this->read(1));
        $len = match (true) {
            $b < 0x80 => $b,
            $b < 0xC0 => (($b & 0x3F) << 8) | ord($this->read(1)),
            $b < 0xE0 => (($b & 0x1F) << 16) | (ord($this->read(1)) << 8) | ord($this->read(1)),
            $b < 0xF0 => (($b & 0x0F) << 24) | (ord($this->read(1)) << 16) | (ord($this->read(1)) << 8) | ord($this->read(1)),
            default => $this->readInt32(),
        };

        return $len === 0 ? '' : $this->read($len);
    }

    private function readInt32(): int
    {
        $v = unpack('N', $this->read(4));

        return is_array($v) ? (int) $v[1] : 0;
    }

    private function read(int $n): string
    {
        $buf = '';
        while (strlen($buf) < $n) {
            $chunk = $this->socket === null ? false : @fread($this->socket, max(1, $n - strlen($buf)));
            if ($chunk === false || $chunk === '') {
                throw new RouterUnreachable('connection lost or timed out while reading');
            }
            $buf .= $chunk;
        }

        return $buf;
    }
}
