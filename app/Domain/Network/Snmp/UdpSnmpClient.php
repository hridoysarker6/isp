<?php

declare(strict_types=1);

namespace App\Domain\Network\Snmp;

/**
 * A small SNMP v2c reader (GetBulk) written without the PHP snmp extension, which is not installed on every server.
 * It only ever sends GetBulk requests, so nothing here can change a device.
 */
final class UdpSnmpClient implements SnmpClient
{
    private const MAX_ROWS = 20_000;

    private const REPETITIONS = 25;

    public function __construct(private readonly float $timeout = 3.0, private readonly int $retries = 1) {}

    public function walk(string $host, int $port, string $community, string $baseOid): array
    {
        $base = $this->parseOid($baseOid);
        $socket = @stream_socket_client("udp://{$host}:{$port}", $errno, $errstr, $this->timeout);
        if ($socket === false) {
            throw new SnmpException('Cannot open a connection to the device.');
        }
        stream_set_timeout($socket, (int) $this->timeout, (int) (fmod($this->timeout, 1) * 1_000_000));
        $out = [];
        $cursor = $base;
        try {
            while (count($out) < self::MAX_ROWS) {
                $reqId = random_int(1, 0x7FFFFFFE);
                $reply = $this->exchange($socket, $this->bulkRequest($community, $reqId, $cursor), $reqId);
                if ($reply === []) {
                    break;
                }
                $done = false;
                foreach ($reply as [$oid, $value]) {
                    if ($value === null || ! $this->under($oid, $base)) { // end of the table or end of the MIB
                        $done = true;
                        break;
                    }
                    $out[implode('.', array_slice($oid, count($base)))] = $value;
                    $cursor = $oid;
                }
                if ($done) {
                    break;
                }
            }
        } finally {
            fclose($socket);
        }

        return $out;
    }

    /**
     * @param  resource  $socket
     * @return list<array{0: list<int>, 1: int|string|null}>
     */
    private function exchange($socket, string $packet, int $reqId): array
    {
        for ($try = 0; $try <= $this->retries; $try++) {
            fwrite($socket, $packet);
            $data = fread($socket, 65535);
            if ($data === false || $data === '') {
                continue;
            }
            $r = $this->decodeResponse($data);
            if ($r['request_id'] !== $reqId) {
                continue; // a late answer to an earlier request
            }
            if ($r['error'] !== 0) {
                throw new SnmpException('The device refused the request (error '.$r['error'].').');
            }

            return $r['varbinds'];
        }

        throw new SnmpException('The device did not answer.');
    }

    /** @param list<int> $oid */
    public function bulkRequest(string $community, int $reqId, array $oid): string
    {
        $varbind = $this->tlv(0x30, $this->encOid($oid).$this->tlv(0x05, ''));
        $pdu = $this->tlv(0xA5, $this->encInt($reqId).$this->encInt(0).$this->encInt(self::REPETITIONS).$this->tlv(0x30, $varbind));

        return $this->tlv(0x30, $this->encInt(1).$this->tlv(0x04, $community).$pdu); // version 1 = SNMP v2c
    }

    /** @return array{request_id: int, error: int, varbinds: list<array{0: list<int>, 1: int|string|null}>} */
    public function decodeResponse(string $data): array
    {
        $pos = 0;
        $msg = $this->readTlv($data, $pos);
        if ($msg['tag'] !== 0x30) {
            throw new SnmpException('Unexpected reply from the device.');
        }
        $p = 0;
        $body = $msg['value'];
        $this->readTlv($body, $p); // version
        $this->readTlv($body, $p); // community
        $pdu = $this->readTlv($body, $p);
        if ($pdu['tag'] !== 0xA2) {
            throw new SnmpException('Unexpected reply from the device.');
        }
        $q = 0;
        $reqId = $this->decInt($this->readTlv($pdu['value'], $q)['value']);
        $error = $this->decInt($this->readTlv($pdu['value'], $q)['value']);
        $this->readTlv($pdu['value'], $q); // error index
        $list = $this->readTlv($pdu['value'], $q);
        $varbinds = [];
        $r = 0;
        while ($r < strlen($list['value'])) {
            $vb = $this->readTlv($list['value'], $r);
            $s = 0;
            $oid = $this->decOid($this->readTlv($vb['value'], $s)['value']);
            $val = $this->readTlv($vb['value'], $s);
            $varbinds[] = [$oid, $this->decValue($val['tag'], $val['value'])];
        }

        return ['request_id' => $reqId, 'error' => $error, 'varbinds' => $varbinds];
    }

    /** @return int|string|null null = no value (end of MIB, missing object) */
    private function decValue(int $tag, string $v): int|string|null
    {
        return match (true) {
            $tag === 0x02 => $this->decInt($v),
            in_array($tag, [0x41, 0x42, 0x43, 0x46], true) => $this->decUnsigned($v), // counter, gauge, time ticks, counter64
            $tag === 0x04 => $this->text($v),
            $tag === 0x40 && strlen($v) === 4 => implode('.', array_map('ord', str_split($v))),
            $tag === 0x06 => implode('.', $this->decOid($v)),
            default => null, // 0x05 null, 0x80 noSuchObject, 0x81 noSuchInstance, 0x82 endOfMibView
        };
    }

    /** Printable text stays text; anything else (a binary serial) becomes upper-case hex. */
    private function text(string $v): string
    {
        return preg_match('/^[\x20-\x7E]*$/', $v) === 1 ? trim($v) : strtoupper(bin2hex($v));
    }

    /** @return list<int> */
    private function parseOid(string $oid): array
    {
        $oid = ltrim($oid, '.');
        if (preg_match('/^\d+(\.\d+){2,}$/', $oid) !== 1) {
            throw new SnmpException('That is not a valid OID.');
        }

        return array_map('intval', explode('.', $oid));
    }

    /**
     * @param  list<int>  $oid
     * @param  list<int>  $base
     */
    private function under(array $oid, array $base): bool
    {
        return count($oid) > count($base) && array_slice($oid, 0, count($base)) === $base;
    }

    private function tlv(int $tag, string $value): string
    {
        $len = strlen($value);
        $l = $len < 128 ? chr($len & 0x7F) : ($len < 256 ? "\x81".chr($len & 0xFF) : "\x82".chr(($len >> 8) & 0xFF).chr($len & 0xFF));

        return chr($tag & 0xFF).$l.$value;
    }

    private function encInt(int $n): string
    {
        $bytes = '';
        do {
            $bytes = chr($n & 0xFF).$bytes;
            $n >>= 8;
        } while ($n > 0);
        if (ord($bytes[0]) & 0x80) {
            $bytes = "\x00".$bytes; // keep it positive
        }

        return $this->tlv(0x02, $bytes);
    }

    /** @param list<int> $oid */
    private function encOid(array $oid): string
    {
        $bytes = chr(($oid[0] * 40 + $oid[1]) & 0xFF);
        foreach (array_slice($oid, 2) as $part) {
            $chunk = chr($part & 0x7F);
            for ($part >>= 7; $part > 0; $part >>= 7) {
                $chunk = chr(0x80 | ($part & 0x7F)).$chunk;
            }
            $bytes .= $chunk;
        }

        return $this->tlv(0x06, $bytes);
    }

    /** @return array{tag: int, value: string} */
    private function readTlv(string $data, int &$pos): array
    {
        if ($pos + 2 > strlen($data)) {
            throw new SnmpException('The reply is cut short.');
        }
        $tag = ord($data[$pos++]);
        $len = ord($data[$pos++]);
        if ($len & 0x80) {
            $n = $len & 0x7F;
            if ($n < 1 || $n > 3 || $pos + $n > strlen($data)) {
                throw new SnmpException('The reply is malformed.');
            }
            $len = 0;
            for ($i = 0; $i < $n; $i++) {
                $len = ($len << 8) | ord($data[$pos++]);
            }
        }
        if ($pos + $len > strlen($data)) {
            throw new SnmpException('The reply is cut short.');
        }
        $value = substr($data, $pos, $len);
        $pos += $len;

        return ['tag' => $tag, 'value' => $value];
    }

    private function decInt(string $v): int
    {
        if ($v === '') {
            return 0;
        }
        $n = (ord($v[0]) & 0x80) ? -1 : 0;
        for ($i = 0, $c = min(strlen($v), 8); $i < $c; $i++) {
            $n = ($n << 8) | ord($v[$i]);
        }

        return $n;
    }

    private function decUnsigned(string $v): int
    {
        $n = 0;
        for ($i = 0, $c = min(strlen($v), 8); $i < $c; $i++) {
            $n = ($n << 8) | ord($v[$i]);
        }

        return $n;
    }

    /** @return list<int> */
    private function decOid(string $v): array
    {
        if ($v === '') {
            return [];
        }
        $first = ord($v[0]);
        $out = [intdiv($first, 40), $first % 40];
        $acc = 0;
        for ($i = 1, $c = strlen($v); $i < $c; $i++) {
            $b = ord($v[$i]);
            $acc = ($acc << 7) | ($b & 0x7F);
            if (! ($b & 0x80)) {
                $out[] = $acc;
                $acc = 0;
            }
        }

        return $out;
    }
}
