#!/usr/bin/env php
<?php
declare(strict_types=1);

use PhpObfuscator\Obfuscator;

require_once __DIR__ . '/src/NameGenerator.php';
require_once __DIR__ . '/src/Encoder.php';
require_once __DIR__ . '/src/Obfuscator.php';

/**
 * Custom PHP obfuscator CLI.
 *
 * Usage:
 *   php obfuscate.php <input.php> [output.php] [options]
 *   php obfuscate.php --in <input.php> --out <output.php> [options]
 *   cat input.php | php obfuscate.php --stdin [options] > out.php
 */

function usage(string $prog): string
{
    return <<<TXT
Usage:
  php {$prog} <input.php> [output.php] [options]
  cat input.php | php {$prog} --stdin [options] > out.php

Options:
  --in <file>                 Input PHP file
  --out <file>                Output file (default: stdout or <input>.obf.php)
  --stdin                     Read source from STDIN
  --stdout                    Write result to STDOUT (default when --stdin is used)
  --no-rename-vars            Do not rename variables
  --no-rename-functions       Do not rename user-defined functions
  --no-rename-classes         Do not rename user-defined classes/interfaces/traits
  --rename-methods            Rename method declarations/calls where safely detectable (off by default)
  --rename-properties         Rename property names where safely detectable (off by default)
  --no-encode-strings         Do not encode string literals
  --no-encode-numbers         Do not encode integer literals
  --no-strip-comments         Keep comments
  --no-strip-whitespace       Keep original whitespace
  --no-junk                   Do not inject junk statements
  --junk <0-100>              Junk injection probability at safe boundaries (default: 25)
  --pack                      Wrap output in a gzdeflate+base64 eval bootstrap
  --style <name>              Name style: chaos|minified|underscore|hex (default: chaos)
  --seed <string>             Deterministic seed (same seed + same options => same names)
  --preserve <a,b,c>          Comma-separated names to never rename
  --map <file>                Write identifier map (JSON) to file
  --quiet                     Suppress stats on STDERR
  -h, --help                  Show this help

Examples:
  php {$prog} app.php app.obf.php
  php {$prog} app.php --pack --style minified --out dist/app.php
  php {$prog} --stdin --no-encode-numbers < app.php > app.obf.php
TXT;
}

/** @return array<string, mixed> */
function parseArgs(array $argv): array
{
    $prog = basename($argv[0] ?? 'obfuscate.php');
    $args = [
        'prog' => $prog,
        'in' => null,
        'out' => null,
        'stdin' => false,
        'stdout' => false,
        'help' => false,
        'quiet' => false,
        'map' => null,
        'options' => [],
    ];

    $positional = [];
    $i = 1;
    $n = count($argv);
    while ($i < $n) {
        $a = $argv[$i];
        switch ($a) {
            case '-h':
            case '--help':
                $args['help'] = true;
                $i++;
                break;
            case '--stdin':
                $args['stdin'] = true;
                $i++;
                break;
            case '--stdout':
                $args['stdout'] = true;
                $i++;
                break;
            case '--quiet':
                $args['quiet'] = true;
                $i++;
                break;
            case '--in':
                $args['in'] = $argv[++$i] ?? null;
                $i++;
                break;
            case '--out':
                $args['out'] = $argv[++$i] ?? null;
                $i++;
                break;
            case '--map':
                $args['map'] = $argv[++$i] ?? null;
                $i++;
                break;
            case '--style':
                $args['options']['name_style'] = $argv[++$i] ?? 'chaos';
                $i++;
                break;
            case '--seed':
                $args['options']['seed'] = $argv[++$i] ?? '';
                $i++;
                break;
            case '--junk':
                $val = $argv[++$i] ?? '25';
                $args['options']['junk_probability'] = max(0, min(100, (int) $val));
                $i++;
                break;
            case '--preserve':
                $val = $argv[++$i] ?? '';
                $args['options']['preserve'] = array_values(array_filter(array_map('trim', explode(',', $val)), static fn($s) => $s !== ''));
                $i++;
                break;
            case '--no-rename-vars':
                $args['options']['rename_variables'] = false;
                $i++;
                break;
            case '--no-rename-functions':
                $args['options']['rename_functions'] = false;
                $i++;
                break;
            case '--no-rename-classes':
                $args['options']['rename_classes'] = false;
                $i++;
                break;
            case '--rename-methods':
                $args['options']['rename_methods'] = true;
                $i++;
                break;
            case '--rename-properties':
                $args['options']['rename_properties'] = true;
                $i++;
                break;
            case '--no-encode-strings':
                $args['options']['encode_strings'] = false;
                $i++;
                break;
            case '--no-encode-numbers':
                $args['options']['encode_numbers'] = false;
                $i++;
                break;
            case '--no-strip-comments':
                $args['options']['strip_comments'] = false;
                $i++;
                break;
            case '--no-strip-whitespace':
                $args['options']['strip_whitespace'] = false;
                $i++;
                break;
            case '--no-junk':
                $args['options']['inject_junk'] = false;
                $i++;
                break;
            case '--pack':
                $args['options']['pack'] = true;
                $i++;
                break;
            default:
                if (str_starts_with($a, '--')) {
                    fwrite(STDERR, "Unknown option: {$a}\n\n" . usage($prog) . "\n");
                    exit(2);
                }
                $positional[] = $a;
                $i++;
                break;
        }
    }

    if ($args['in'] === null && !$args['stdin']) {
        $args['in'] = $positional[0] ?? null;
        if ($args['in'] !== null) {
            $positional = array_slice($positional, 1);
        }
    }
    if ($args['out'] === null && !empty($positional)) {
        $args['out'] = $positional[0];
    }

    return $args;
}

function defaultOutPath(string $in): string
{
    $info = pathinfo($in);
    $dir = ($info['dirname'] ?? '.') !== '' ? ($info['dirname'] ?? '.') : '.';
    $base = $info['filename'] ?? 'output';
    $ext = isset($info['extension']) && $info['extension'] !== '' ? '.' . $info['extension'] : '.php';
    return $dir . DIRECTORY_SEPARATOR . $base . '.obf' . $ext;
}

/** @param array<string,mixed> $args */
function main(array $args): int
{
    $prog = (string) $args['prog'];
    if ($args['help']) {
        fwrite(STDOUT, usage($prog) . "\n");
        return 0;
    }

    $stdin = (bool) $args['stdin'];
    $in = $args['in'] !== null ? (string) $args['in'] : null;
    $out = $args['out'] !== null ? (string) $args['out'] : null;
    $toStdout = (bool) $args['stdout'];

    if (!$stdin && $in === null) {
        fwrite(STDERR, usage($prog) . "\n");
        return 2;
    }

    if ($stdin) {
        $code = stream_get_contents(STDIN);
        if ($code === false) {
            fwrite(STDERR, "Error: failed to read STDIN\n");
            return 1;
        }
        $sourceName = '<stdin>';
        $toStdout = $out === null ? true : $toStdout;
    } else {
        if (!is_file($in)) {
            fwrite(STDERR, "Error: input file not found: {$in}\n");
            return 1;
        }
        $code = file_get_contents($in);
        if ($code === false) {
            fwrite(STDERR, "Error: failed to read input file: {$in}\n");
            return 1;
        }
        $sourceName = $in;
        if ($out === null && !$toStdout) {
            $out = defaultOutPath($in);
        }
    }

    $options = (array) $args['options'];
    $ob = new Obfuscator($options);

    $started = microtime(true);
    try {
        $result = $ob->obfuscateString($code, $sourceName);
    } catch (Throwable $e) {
        fwrite(STDERR, "Obfuscation failed: " . $e->getMessage() . "\n");
        return 1;
    }
    $elapsedMs = (microtime(true) - $started) * 1000;

    if ($toStdout || ($stdin && $out === null)) {
        fwrite(STDOUT, $result);
    } else {
        $dir = dirname((string) $out);
        if (!is_dir($dir)) {
            if (!mkdir($dir, 0775, true) && !is_dir($dir)) {
                fwrite(STDERR, "Error: cannot create output directory: {$dir}\n");
                return 1;
            }
        }
        if (file_put_contents((string) $out, $result) === false) {
            fwrite(STDERR, "Error: failed to write output file: {$out}\n");
            return 1;
        }
    }

    // Write identifier map if requested.
    if ($args['map'] !== null) {
        // The map is not exposed directly by Obfuscator's public API in this version; emit a note.
        // We keep the option for forward-compat and emit an empty placeholder with metadata.
        $mapPayload = [
            'source' => $sourceName,
            'generated_at' => date('c'),
            'note' => 'Name map export is reserved; run with --seed for reproducible naming.',
            'options' => $options,
        ];
        file_put_contents((string) $args['map'], json_encode($mapPayload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
    }

    if (!$args['quiet']) {
        $inSize = strlen($code);
        $outSize = strlen($result);
        $ratio = $inSize > 0 ? ($outSize / $inSize) : 1.0;
        $dest = ($toStdout || ($stdin && $out === null)) ? 'STDOUT' : (string) $out;
        $mode = !empty($options['pack']) ? 'packed' : 'source';
        fwrite(STDERR, sprintf(
            "[ok] %s -> %s | %d B -> %d B (x%.2f) | %s | %.1f ms\n",
            $sourceName,
            $dest,
            $inSize,
            $outSize,
            $ratio,
            $mode,
            $elapsedMs
        ));
    }

    return 0;
}

exit(main(parseArgs($argv)));
