<?php
declare(strict_types=1);

namespace PhpObfuscator;

final class NameGenerator
{
    /** @var array<string, string> */
    private array $map = [];

    private int $counter = 0;

    /** @var string[] */
    private array $reserved;

    private string $style;

    private string $seed;

    /** @var string[] */
    private array $pool;

    public function __construct(string $style = 'chaos', string $seed = '')
    {
        $this->style = $style;
        $this->seed = $seed !== '' ? $seed : bin2hex(random_bytes(8));
        $this->reserved = $this->defaultReserved();
        $this->pool = $this->buildPool();
    }

    public function map(string $original, string $prefix = ''): string
    {
        $key = $prefix . "\0" . $original;
        if (isset($this->map[$key])) {
            return $this->map[$key];
        }

        do {
            $name = $this->generate($this->counter++, $prefix);
        } while (in_array(strtolower($name), $this->reserved, true) || $this->nameTaken($name));

        $this->map[$key] = $name;
        return $name;
    }

    public function has(string $original, string $prefix = ''): bool
    {
        return isset($this->map[$prefix . "\0" . $original]);
    }

    public function get(string $original, string $prefix = ''): ?string
    {
        return $this->map[$prefix . "\0" . $original] ?? null;
    }

    /** @return array<string, string> */
    public function exportMap(): array
    {
        return $this->map;
    }

    private function nameTaken(string $name): bool
    {
        return in_array($name, $this->map, true);
    }

    private function generate(int $n, string $prefix): string
    {
        return match ($this->style) {
            'underscore' => $this->styleUnderscore($n),
            'hex' => $this->styleHex($n),
            'minified' => $this->styleMinified($n),
            default => $this->styleChaos($n),
        };
    }

    private function styleUnderscore(int $n): string
    {
        $chars = ['_', '__', '___'];
        $base = $chars[$n % 3];
        $tail = $this->encodeBase($n, 'O0l1I_');
        $noise = substr(hash('crc32b', $this->seed . ':' . $n), 0, 2);
        return $base . $tail . $noise;
    }

    private function styleHex(int $n): string
    {
        $h = substr(hash('sha1', $this->seed . '|' . $n), 0, 8);
        // PHP identifiers can't start with a digit; prefix with underscore/letter.
        return '_x' . $h . dechex($n % 16);
    }

    private function styleMinified(int $n): string
    {
        // Short, valid PHP variable-name chars after first: [a-zA-Z_\x80-\xff][a-zA-Z0-9_\x80-\xff]*
        $first = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ_';
        $rest = $first . '0123456789';
        $out = $first[$n % strlen($first)];
        $n = intdiv($n, strlen($first));
        while ($n > 0) {
            $n--;
            $out .= $rest[$n % strlen($rest)];
            $n = intdiv($n, strlen($rest));
        }
        // Avoid colliding with common short names by adding a deterministic suffix for small n.
        if (strlen($out) < 3) {
            $out .= substr($this->encodeBase($this->counter + $n + 17, 'abcdefghijklmnopqrstuvwxyz'), 0, 2);
        }
        return $out;
    }

    private function styleChaos(int $n): string
    {
        // Mixes lookalike chars and underscores; always starts with a valid letter/_.
        $head = $this->pool[$n % count($this->pool)];
        $mid = $this->encodeBase($n + 7, 'O0Il1_');
        $hash = substr(hash('fnv1a32', $this->seed . '#' . $n . '#' . $head), 0, 4);
        // Ensure it doesn't start with a digit.
        $name = '_' . $head . $mid . '_' . $hash;
        // Occasionally inject extra underscores for noise.
        if ($n % 5 === 0) {
            $name = '__' . $head . '_' . $mid . $hash;
        }
        return $name;
    }

    private function encodeBase(int $n, string $alphabet): string
    {
        $base = strlen($alphabet);
        if ($base < 2) {
            return (string) $n;
        }
        if ($n === 0) {
            return $alphabet[0];
        }
        $out = '';
        while ($n > 0) {
            $out = $alphabet[$n % $base] . $out;
            $n = intdiv($n, $base);
        }
        return $out;
    }

    /** @return string[] */
    private function buildPool(): array
    {
        return ['O', 'l', 'I', '_O', '_l', 'I_', 'lI', 'O_', 'Il', 'll', 'II', 'O0', 'l0', 'IO'];
    }

    /** @return string[] */
    private function defaultReserved(): array
    {
        // Lowercased names that must not be used as generated identifiers.
        return [
            // magic methods
            '__construct', '__destruct', '__call', '__callstatic', '__get', '__set',
            '__isset', '__unset', '__sleep', '__wakeup', '__serialize', '__unserialize',
            '__tostring', '__invoke', '__set_state', '__clone', '__debuginfo',
            '__halt_compiler',
            // special
            'this', 'self', 'parent', 'static',
            // compile-time constants / literals
            'true', 'false', 'null',
            // type names
            'int', 'float', 'bool', 'string', 'array', 'object',
            'void', 'never', 'mixed', 'iterable', 'callable', 'resource', 'numeric',
            // keywords (PHP 8.x)
            'abstract', 'and', 'as', 'break', 'callable', 'case', 'catch', 'class',
            'clone', 'const', 'continue', 'declare', 'default', 'die', 'do', 'echo',
            'else', 'elseif', 'empty', 'enddeclare', 'endfor', 'endforeach', 'endif',
            'endswitch', 'endwhile', 'enum', 'eval', 'exit', 'extends', 'final',
            'finally', 'fn', 'for', 'foreach', 'function', 'global', 'goto', 'if',
            'implements', 'include', 'include_once', 'instanceof', 'insteadof',
            'interface', 'isset', 'list', 'match', 'namespace', 'new', 'or', 'print',
            'private', 'protected', 'public', 'readonly', 'require', 'require_once',
            'return', 'switch', 'throw', 'trait', 'try', 'unset', 'use', 'var',
            'while', 'xor', 'yield', 'from',
        ];
    }
}
