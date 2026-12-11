<?php
declare(strict_types=1);

namespace PhpObfuscator;

final class Encoder
{
    private string $key;

    public function __construct(string $key = '')
    {
        $this->key = $key !== '' ? $key : bin2hex(random_bytes(6));
    }

    /**
     * Encode a string literal into a PHP expression that evaluates to the original string.
     * Uses one of several strategies to avoid a single recognizable pattern.
     */
    public function encodeString(string $value): string
    {
        if ($value === '') {
            return "''";
        }

        $strategy = $this->pickStrategy($value);
        return match ($strategy) {
            'hex' => $this->encodeHex($value),
            'base64' => $this->encodeBase64($value),
            'xor' => $this->encodeXor($value),
            'chunk' => $this->encodeChunked($value),
            'octal' => $this->encodeOctal($value),
            default => $this->encodeHex($value),
        };
    }

    /**
     * Encode an integer into a PHP expression.
     */
    public function encodeInt(int $value): string
    {
        if ($value >= -2 && $value <= 2) {
            return (string) $value;
        }

        $pick = abs($value + strlen($this->key)) % 4;
        return match ($pick) {
            0 => $this->intAddSub($value),
            1 => $this->intXor($value),
            2 => $this->intShift($value),
            default => $this->intMulAdd($value),
        };
    }

    /**
     * Return a bootstrap prelude that defines runtime helpers used by some encodings.
     * Only helpers that may be referenced are included.
     */
    public function runtimePrelude(array $needs): string
    {
        $parts = [];
        if (!empty($needs['__dx'])) {
            $parts[] = "if(!function_exists('__dx')){function __dx(\$s,\$k){\$r='';\$l=strlen(\$k);for(\$i=0,\$n=strlen(\$s);\$i<\$n;\$i++){\$r.=\$s[\$i]^\$k[\$i%\$l];}return \$r;}}";
        }
        if (!empty($needs['__dh'])) {
            $parts[] = "if(!function_exists('__dh')){function __dh(\$h){\$o='';foreach(str_split(\$h,2) as \$c){\$o.=chr(hexdec(\$c));}return \$o;}}";
        }
        if (!empty($needs['__do'])) {
            $parts[] = "if(!function_exists('__do')){function __do(\$s){\$o='';foreach(explode('.',\$s) as \$p){if(\$p!==''){\$o.=chr(octdec(\$p));}}return \$o;}}";
        }
        return implode("\n", $parts);
    }

    private function pickStrategy(string $value): string
    {
        $len = strlen($value);
        $printable = preg_match('/^[\x20-\x7e]*$/', $value) === 1;
        $hash = crc32($value . $this->key);

        if (!$printable) {
            // Binary / multibyte: prefer hex or base64 to avoid emitting broken bytes.
            return ($hash % 2 === 0) ? 'hex' : 'base64';
        }
        if ($len <= 3) {
            return ($hash % 2 === 0) ? 'hex' : 'octal';
        }

        $strategies = ['hex', 'base64', 'xor', 'chunk', 'octal'];
        return $strategies[$hash % count($strategies)];
    }

    private function encodeHex(string $value): string
    {
        $hex = bin2hex($value);
        // Split to avoid a single long literal in some cases.
        if (strlen($hex) > 32) {
            $chunks = str_split($hex, 32);
            $parts = array_map(static fn(string $c): string => "'{$c}'", $chunks);
            return "pack('H*'," . implode('.', $parts) . ")";
        }
        return "pack('H*','{$hex}')";
    }

    private function encodeBase64(string $value): string
    {
        $b64 = base64_encode($value);
        // Break the base64 string into pieces.
        $chunks = str_split($b64, random_int(8, 16));
        $expr = $this->concatStrings($chunks);
        return "base64_decode({$expr})";
    }

    private function encodeXor(string $value): string
    {
        $klen = max(3, min(9, strlen($value)));
        $k = substr(hash('sha256', $this->key . $value), 0, $klen);
        $payload = $value ^ str_repeat($k, (int) ceil(strlen($value) / $klen));
        $hexPayload = bin2hex($payload);
        $hexKey = bin2hex($k);
        // Uses runtime helper __dx and __dh.
        return "__dx(__dh('{$hexPayload}'),__dh('{$hexKey}'))";
    }

    private function encodeChunked(string $value): string
    {
        $parts = [];
        $i = 0;
        $len = strlen($value);
        while ($i < $len) {
            $size = min($len - $i, random_int(1, 4));
            $chunk = substr($value, $i, $size);
            $parts[] = $this->encodeHex($chunk);
            $i += $size;
        }
        if (count($parts) === 1) {
            return $parts[0];
        }
        return '(' . implode('.', $parts) . ')';
    }

    private function encodeOctal(string $value): string
    {
        $segments = [];
        $len = strlen($value);
        for ($i = 0; $i < $len; $i++) {
            $segments[] = decoct(ord($value[$i]));
        }
        $payload = implode('.', $segments);
        return "__do('{$payload}')";
    }

    private function concatStrings(array $chunks): string
    {
        $quoted = array_map(static function (string $c): string {
            return "'" . str_replace(["\\", "'"], ["\\\\", "\\'"], $c) . "'";
        }, $chunks);
        return implode('.', $quoted);
    }

    private function intAddSub(int $value): string
    {
        $a = random_int(100, 999);
        $b = $value - $a;
        if ($b >= 0) {
            return "({$a}+{$b})";
        }
        return "({$a}" . (string) $b . ")";
    }

    private function intXor(int $value): string
    {
        $mask = random_int(17, 255);
        $x = $value ^ $mask;
        return "({$x}^{$mask})";
    }

    private function intShift(int $value): string
    {
        if ($value >= 0 && $value % 2 === 0) {
            $half = intdiv($value, 2);
            return "({$half}<<1)";
        }
        $a = random_int(10, 200);
        $b = $value - $a;
        if ($b >= 0) {
            return "({$a}+{$b})";
        }
        return "({$a}" . (string) $b . ")";
    }

    private function intMulAdd(int $value): string
    {
        $factor = random_int(3, 17);
        $rem = $value % $factor;
        $base = intdiv($value - $rem, $factor);
        $expr = "({$factor}*{$base}";
        if ($rem >= 0) {
            $expr .= "+{$rem})";
        } else {
            $expr .= (string) $rem . ")";
        }
        return $expr;
    }
}
