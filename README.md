# php-obfuscator

A custom PHP source obfuscator built on PHP's tokenizer (`token_get_all`). It rewrites source into a functionally equivalent but hard-to-read form.

## Features

- **Variable renaming** — renames `$variables` consistently (superglobals like `$_POST`, `$this`, `$argv` are preserved).
- **Function/class renaming** — renames user-defined functions, classes, interfaces, and traits declared in the source, and rewrites their in-file references.
- **String encoding** — replaces string literals with runtime-decoded expressions (hex/pack, base64, XOR+hex, octal, chunked). A small runtime prelude is injected only when needed.
- **Integer encoding** — rewrites integer literals into equivalent arithmetic/bit expressions (skips case labels and other sensitive contexts).
- **Junk injection** — inserts dead, side-effect-free statements at safe statement boundaries.
- **Comment/whitespace stripping** — removes comments and collapses whitespace.
- **Optional packing** — wraps the final payload in a `gzinflate(base64_decode(...))` bootstrap.
- **Deterministic mode** — `--seed` produces reproducible name mapping for the same input/options.
- **Configurable name styles** — `chaos` (default), `minified`, `underscore`, `hex`.
- **Preserve list** — `--preserve` keeps specific names untouched.

## Requirements

- PHP 8.1+ (tested on PHP 8.4), CLI
- No external dependencies

## Usage

```bash
php obfuscate.php <input.php> [output.php] [options]
cat input.php | php obfuscate.php --stdin [options] > out.php
```

### Options

| Option | Description |
|---|---|
| `--in <file>` | Input PHP file |
| `--out <file>` | Output file (default: `<input>.obf.php`, or STDOUT with `--stdin`) |
| `--stdin` | Read source from STDIN |
| `--stdout` | Write result to STDOUT |
| `--no-rename-vars` | Do not rename variables |
| `--no-rename-functions` | Do not rename user-defined functions |
| `--no-rename-classes` | Do not rename user-defined classes/interfaces/traits |
| `--no-encode-strings` | Do not encode string literals |
| `--no-encode-numbers` | Do not encode integer literals |
| `--no-strip-comments` | Keep comments |
| `--no-strip-whitespace` | Keep original whitespace |
| `--no-junk` | Do not inject junk statements |
| `--junk <0-100>` | Junk injection probability at safe boundaries (default: 25) |
| `--pack` | Wrap output in a gzdeflate+base64 eval bootstrap |
| `--style <name>` | Name style: `chaos` \| `minified` \| `underscore` \| `hex` |
| `--seed <string>` | Deterministic seed for reproducible naming |
| `--preserve <a,b,c>` | Comma-separated names to never rename |
| `--map <file>` | Write run metadata/option record as JSON |
| `--quiet` | Suppress stats on STDERR |
| `-h, --help` | Show help |

### Examples

```bash
# Basic obfuscation (writes app.obf.php)
php obfuscate.php app.php

# Explicit output + packed bootstrap
php obfuscate.php app.php --pack --style minified --out dist/app.php

# Deterministic build
php obfuscate.php app.php --seed release-2026 --out build/app.php

# Keep function names (e.g. framework entry points) but rename everything else
php obfuscate.php app.php --preserve handle,boot --out app.obf.php

# STDIN/STDOUT
cat app.php | php obfuscate.php --stdin --no-encode-numbers > app.obf.php
```

## Project layout

```
obfuscate.php          # CLI entry point
src/
  Obfuscator.php       # Tokenizer-driven rewrite engine
  Encoder.php          # String/number encoding + runtime helpers
  NameGenerator.php    # Deterministic identifier mangling
```

## Notes / limits

- **Scope is single-file.** Function/class renaming is applied to symbols declared in the same source and their in-file references. For multi-file projects, obfuscate with a consistent `--seed` and a shared preserve list, or bundle first.
- **Dynamic symbol access is not rewritten.** `$obj->$name`, `call_user_func('foo')`, variable variables beyond direct `$var` tokens, and reflection-by-string will not be remapped. Use `--preserve` for names that must remain callable by external/dynamic code.
- **Method/property renaming is intentionally conservative.** These are off by default and not globally safe across inheritance, interfaces, magic methods, or dynamic access.
- **`eval`-based packing** is a transport/obfuscation layer, not a security boundary. Anyone with the file can reverse it.
- **Interpolated double-quoted strings / heredocs** are left intact to preserve semantics.
- Always run the obfuscated output against your own tests: `php -l out.php` and functional smoke tests.

## License

Use/modify freely for your own projects.
