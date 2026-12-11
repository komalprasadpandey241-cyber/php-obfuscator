<?php
declare(strict_types=1);

namespace PhpObfuscator;

final class Obfuscator
{
    private NameGenerator $vars;
    private NameGenerator $funcs;
    private NameGenerator $classes;
    private NameGenerator $methods;
    private NameGenerator $props;
    private Encoder $encoder;

    /** @var array<string, mixed> */
    private array $options;

    /** @var array<string, bool> */
    private array $runtimeNeeds = [];

    /** @var array<string, bool> */
    private array $declaredFunctions = [];

    /** @var array<string, bool> */
    private array $declaredClasses = [];

    /** @var array<string, bool> */
    private array $declaredMethods = [];

    /** @var array<string, bool> */
    private array $declaredProps = [];

    /** @var string[] */
    private array $superglobals = [
        '$GLOBALS', '$_SERVER', '$_GET', '$_POST', '$_FILES', '$_COOKIE',
        '$_SESSION', '$_REQUEST', '$_ENV', '$this', '$argv', '$argc',
        '$http_response_header',
    ];

    /** @var string[] */
    private array $magicConstants = [
        '__LINE__', '__FILE__', '__DIR__', '__FUNCTION__', '__CLASS__',
        '__TRAIT__', '__METHOD__', '__NAMESPACE__',
    ];

    private int $braceDepth = 0;
    /** @var int[] */
    private array $classBraceStack = [];
    /** @var int[] */
    private array $functionBraceStack = [];

    /**
     * @param array<string, mixed> $options
     */
    public function __construct(array $options = [])
    {
        $defaults = [
            'rename_variables' => true,
            'rename_functions' => true,
            'rename_classes' => true,
            'rename_methods' => false, // off by default: risky across files / inheritance
            'rename_properties' => false, // off by default: risky with dynamic access
            'encode_strings' => true,
            'encode_numbers' => true,
            'strip_comments' => true,
            'strip_whitespace' => true,
            'scramble' => true,
            'inject_junk' => true,
            'junk_probability' => 25, // percent, applied at safe statement boundaries
            'pack' => false,
            'name_style' => 'chaos',
            'seed' => '',
            'preserve' => [], // names to never rename (functions/classes/vars without $)
        ];
        $this->options = array_merge($defaults, $options);

        $seed = (string) $this->options['seed'];
        $style = (string) $this->options['name_style'];
        $this->vars = new NameGenerator($style, $seed . ':v');
        $this->funcs = new NameGenerator($style, $seed . ':f');
        $this->classes = new NameGenerator($style, $seed . ':c');
        $this->methods = new NameGenerator($style, $seed . ':m');
        $this->props = new NameGenerator($style, $seed . ':p');
        $this->encoder = new Encoder($seed . ':e');
    }

    public function obfuscateFile(string $sourcePath, ?string $targetPath = null): string
    {
        $code = file_get_contents($sourcePath);
        if ($code === false) {
            throw new \RuntimeException("Cannot read source file: {$sourcePath}");
        }
        $out = $this->obfuscateString($code, $sourcePath);
        if ($targetPath !== null) {
            $dir = dirname($targetPath);
            if (!is_dir($dir)) {
                if (!mkdir($dir, 0775, true) && !is_dir($dir)) {
                    throw new \RuntimeException("Cannot create output directory: {$dir}");
                }
            }
            if (file_put_contents($targetPath, $out) === false) {
                throw new \RuntimeException("Cannot write target file: {$targetPath}");
            }
        }
        return $out;
    }

    public function obfuscateString(string $code, string $filename = '<string>'): string
    {
        $this->runtimeNeeds = [];
        $tokens = token_get_all($code, TOKEN_PARSE);
        $this->collectDeclarations($tokens);

        $out = '';
        $count = count($tokens);
        $i = 0;
        $inDeclare = false;
        $declareDepth = 0;
        $namespacePrefix = '';
        $this->braceDepth = 0;
        $this->classBraceStack = [];
        $this->functionBraceStack = [];
        $pendingClass = false;
        $pendingFunction = false;
        $lastSigToken = null; // last significant token text/type for context

        while ($i < $count) {
            $tok = $tokens[$i];
            $type = is_array($tok) ? $tok[0] : null;
            $text = is_array($tok) ? $tok[1] : $tok;
            $line = is_array($tok) ? $tok[2] : 0;

            // Strip open/close tags but remember to emit our own.
            if ($type === T_OPEN_TAG) {
                $out .= "<?php ";
                $i++;
                continue;
            }
            if ($type === T_OPEN_TAG_WITH_ECHO) {
                $out .= "<?php echo ";
                $i++;
                continue;
            }
            if ($type === T_CLOSE_TAG) {
                // Drop close tag to avoid accidental trailing output issues.
                $i++;
                continue;
            }

            // Strip comments.
            if ($type === T_COMMENT || $type === T_DOC_COMMENT) {
                if (!$this->options['strip_comments']) {
                    $out .= $text;
                } else {
                    // Preserve a newline if the comment was the only thing on the line to keep line structure sane in rare cases.
                    $out .= ' ';
                }
                $i++;
                continue;
            }

            // Whitespace normalization.
            if ($type === T_WHITESPACE) {
                $out .= $this->options['strip_whitespace'] ? $this->minimalWhitespace($out, $tokens, $i) : $text;
                $i++;
                continue;
            }

            // Track declare() blocks to avoid breaking strict_types.
            if ($type === T_DECLARE) {
                $inDeclare = true;
            }
            if ($inDeclare) {
                if ($text === '(') {
                    $declareDepth++;
                } elseif ($text === ')') {
                    $declareDepth--;
                    if ($declareDepth <= 0) {
                        // We'll flip off after the terminating ; or {
                        $declareDepth = 0;
                    }
                } elseif (($text === ';' || $text === '{') && $declareDepth === 0) {
                    $inDeclare = false;
                }
                $out .= $text;
                $i++;
                continue;
            }

            // Namespace tracking.
            if ($type === T_NAMESPACE) {
                $out .= $text;
                $i++;
                $out .= $this->options['strip_whitespace'] ? ' ' : '';
                [$ns, $i] = $this->readQualifiedName($tokens, $i, $count);
                $namespacePrefix = $ns !== '' ? $ns . '\\' : '';
                $out .= $ns;
                continue;
            }

            // Handle `use` imports (do not rename imported symbols).
            if ($type === T_USE) {
                $out .= $text;
                $i++;
                [$useChunk, $i] = $this->readUntilSemicolonOrOpenBrace($tokens, $i, $count);
                $out .= $useChunk;
                continue;
            }

            // Rename function declarations.
            if ($type === T_FUNCTION) {
                $pendingFunction = true;
                $out .= $text;
                $i++;
                $out .= $this->consumeWhitespace($tokens, $i, $count);
                // Anonymous function: next non-ws is '(' or '&' or T_USE or attribute-ish.
                $next = $this->peekToken($tokens, $i, $count);
                if (is_array($next) && $next[0] === T_STRING) {
                    $name = $next[1];
                    $replacement = $this->maybeRenameFunction($name);
                    $out .= $replacement;
                    $i++; // consume T_STRING
                }
                continue;
            }

            // Rename class/interface/trait declarations.
            if ($type === T_CLASS || $type === T_INTERFACE || $type === T_TRAIT || (defined('T_ENUM') && $type === T_ENUM)) {
                $pendingClass = true;
                $out .= $text;
                $i++;
                $out .= $this->consumeWhitespace($tokens, $i, $count);
                // Skip "anonymous class": class { / class( / class extends
                $next = $this->peekToken($tokens, $i, $count);
                if (is_array($next) && $next[0] === T_STRING) {
                    $name = $next[1];
                    $out .= $this->maybeRenameClass($name);
                    $i++;
                }
                continue;
            }

            // Rename const declarations at top-level / class const names are trickier; skip for safety except define() handled below.
            if ($type === T_CONST) {
                $out .= $text;
                $i++;
                // keep const names as-is to avoid breaking external references.
                continue;
            }

            // Variables.
            if ($type === T_VARIABLE) {
                $name = $text;
                if ($this->shouldRenameVariable($name)) {
                    $mapped = $this->vars->map($name, 'var');
                    $out .= '$' . $mapped;
                } else {
                    $out .= $name;
                }
                $i++;
                continue;
            }

            // Strings.
            if ($type === T_CONSTANT_ENCAPSED_STRING) {
                if ($this->options['encode_strings']) {
                    $raw = $this->unquote($text);
                    $encoded = $this->encoder->encodeString($raw);
                    $this->noteRuntimeNeeds($encoded);
                    $out .= $encoded;
                } else {
                    $out .= $text;
                }
                $i++;
                continue;
            }

            // Double-quoted strings with no interpolation are tokenized as T_CONSTANT_ENCAPSED_STRING in PHP 8+,
            // but interpolated strings come as '"' / T_ENCAPSED_AND_WHITESPACE / T_VARIABLE etc.
            // We leave interpolated strings alone to preserve semantics.
            if ($text === '"' || $type === T_START_HEREDOC || $type === T_END_HEREDOC) {
                $out .= $text;
                $i++;
                continue;
            }
            if ($type === T_ENCAPSED_AND_WHITESPACE) {
                $out .= $text;
                $i++;
                continue;
            }

            // Numbers.
            if ($type === T_LNUMBER) {
                if ($this->options['encode_numbers'] && !$this->isArrayKeyContext($tokens, $i)) {
                    $val = $this->parseIntToken($text);
                    $out .= $this->encoder->encodeInt($val);
                } else {
                    $out .= $text;
                }
                $i++;
                continue;
            }
            if ($type === T_DNUMBER) {
                // Leave floats alone; encoding them risks precision/format issues.
                $out .= $text;
                $i++;
                continue;
            }

            // Function calls / static calls: rename if we know the function.
            if ($type === T_STRING) {
                $name = $text;
                $lower = strtolower($name);

                // Preserve magic constants and keywords that appear as T_STRING in some positions.
                if (in_array(strtoupper($name), $this->magicConstants, true)) {
                    $out .= $text;
                    $i++;
                    continue;
                }

                // Don't touch `define('NAME', ...)` first arg or similar; handled loosely by context.
                $nextSig = $this->peekSignificant($tokens, $i + 1, $count);
                $prevSig = $this->peekSignificantBack($tokens, $i - 1);

                $isFunctionCall = $nextSig === '(';
                $isClassRef = $this->isClassReferenceContext($prevSig, $nextSig);

                if ($isClassRef && $this->options['rename_classes'] && $this->isDeclaredClass($name) && !$this->isPreserved($name)) {
                    $out .= $this->classes->map($name, 'class');
                } elseif ($isFunctionCall && $this->options['rename_functions'] && $this->isDeclaredFunction($name) && !$this->isPreserved($name)) {
                    $out .= $this->funcs->map($name, 'fn');
                } elseif ($isFunctionCall && $this->options['rename_methods'] && $this->isMethodCallContext($tokens, $i)) {
                    // Method calls on $obj->method() are risky to rename globally; skip unless declared tracking matches.
                    $out .= $text;
                } else {
                    $out .= $text;
                }
                $i++;
                continue;
            }

            // Junk injection at safe statement boundaries.
            if ($this->options['inject_junk'] && $text === ';' && $this->isSafeJunkBoundary($tokens, $i, $count)) {
                $out .= ';';
                $junk = $this->maybeJunk();
                if ($junk !== '') {
                    $out .= $junk;
                }
                $i++;
                continue;
            }

            // Default: emit token as-is.
            $out .= $text;
            $i++;
        }

        $out = $this->finalize($out);
        return $out;
    }

    /**
     * @param array<int, mixed> $tokens
     */
    private function collectDeclarations(array $tokens): void
    {
        $count = count($tokens);
        for ($i = 0; $i < $count; $i++) {
            $tok = $tokens[$i];
            $type = is_array($tok) ? $tok[0] : null;
            if ($type === T_FUNCTION) {
                $j = $i + 1;
                $this->skipWhitespace($tokens, $j, $count);
                if (isset($tokens[$j]) && is_array($tokens[$j]) && $tokens[$j][0] === T_STRING) {
                    $this->declaredFunctions[strtolower($tokens[$j][1])] = true;
                }
            } elseif ($type === T_CLASS || $type === T_INTERFACE || $type === T_TRAIT || (defined('T_ENUM') && $type === T_ENUM)) {
                $j = $i + 1;
                $this->skipWhitespace($tokens, $j, $count);
                if (isset($tokens[$j]) && is_array($tokens[$j]) && $tokens[$j][0] === T_STRING) {
                    $this->declaredClasses[strtolower($tokens[$j][1])] = true;
                }
            }
        }
    }

    private function isDeclaredFunction(string $name): bool
    {
        return isset($this->declaredFunctions[strtolower($name)]);
    }

    private function isDeclaredClass(string $name): bool
    {
        return isset($this->declaredClasses[strtolower($name)]);
    }

    private function isPreserved(string $name): bool
    {
        $lower = strtolower(ltrim($name, '$'));
        foreach ((array) $this->options['preserve'] as $p) {
            if (strtolower((string) $p) === $lower) {
                return true;
            }
        }
        return false;
    }

    private function shouldRenameVariable(string $name): bool
    {
        if (!$this->options['rename_variables']) {
            return false;
        }
        if (in_array($name, $this->superglobals, true)) {
            return false;
        }
        if ($this->isPreserved($name)) {
            return false;
        }
        return true;
    }

    private function maybeRenameFunction(string $name): string
    {
        if (!$this->options['rename_functions'] || $this->isPreserved($name)) {
            return $name;
        }
        // Never rename magic methods.
        if (str_starts_with($name, '__')) {
            return $name;
        }
        // Only rename functions declared in this source.
        if (!$this->isDeclaredFunction($name)) {
            return $name;
        }
        return $this->funcs->map($name, 'fn');
    }

    private function maybeRenameClass(string $name): string
    {
        if (!$this->options['rename_classes'] || $this->isPreserved($name)) {
            return $name;
        }
        if (!$this->isDeclaredClass($name)) {
            return $name;
        }
        return $this->classes->map($name, 'class');
    }

    /**
     * @param array<int, mixed> $tokens
     */
    private function minimalWhitespace(string $out, array $tokens, int $i): string
    {
        $prev = substr($out, -1);
        $next = $tokens[$i + 1] ?? null;
        $nextText = is_array($next) ? $next[1] : ($next ?? '');
        $nextType = is_array($next) ? $next[0] : null;

        if ($prev === '' || $prev === '{' || $prev === '}' || $prev === ';' || $prev === '(' || $prev === '[' || $prev === ',') {
            return '';
        }
        if ($nextText === '' || $nextText === '{' || $nextText === '}' || $nextText === ';' || $nextText === '(' || $nextText === ')' || $nextText === '[' || $nextText === ']' || $nextText === ',' ) {
            return '';
        }

        // Keep space between keyword/identifier/number and keyword/identifier/number to avoid token merge.
        $prevNeedsSpace = preg_match('/[A-Za-z0-9_\$"\']$/', $prev) === 1;
        $nextNeedsSpace = preg_match('/^[A-Za-z0-9_\$"\']/', $nextText) === 1
            || $nextType === T_VARIABLE
            || $nextType === T_STRING
            || $nextType === T_LNUMBER
            || $nextType === T_DNUMBER
            || $this->isKeywordType($nextType);

        if ($prevNeedsSpace && $nextNeedsSpace) {
            return ' ';
        }
        return '';
    }

    private function isKeywordType($type): bool
    {
        if (!is_int($type)) {
            return false;
        }
        $name = token_name($type);
        // Most PHP keywords token names start with T_ and are keywords; this is a conservative heuristic.
        $keywords = [
            'T_RETURN','T_IF','T_ELSE','T_ELSEIF','T_FOR','T_FOREACH','T_WHILE','T_DO','T_SWITCH','T_CASE',
            'T_DEFAULT','T_BREAK','T_CONTINUE','T_FUNCTION','T_CLASS','T_NEW','T_ECHO','T_PRINT','T_THROW',
            'T_TRY','T_CATCH','T_FINALLY','T_PUBLIC','T_PROTECTED','T_PRIVATE','T_STATIC','T_MATCH','T_YIELD',
            'T_INSTANCEOF','T_AS','T_INSTEADOF','T_EXTENDS','T_IMPLEMENTS','T_NAMESPACE','T_USE','T_DECLARE',
            'T_CONST','T_GLOBAL','T_REQUIRE','T_REQUIRE_ONCE','T_INCLUDE','T_INCLUDE_ONCE','T_CLONE','T_TRAIT',
            'T_INTERFACE','T_ABSTRACT','T_FINAL','T_READONLY','T_FN','T_ENUM',
        ];
        return in_array($name, $keywords, true);
    }

    /**
     * @param array<int, mixed> $tokens
     */
    private function consumeWhitespace(array $tokens, int &$i, int $count): string
    {
        $out = '';
        while ($i < $count && is_array($tokens[$i]) && $tokens[$i][0] === T_WHITESPACE) {
            $out .= $this->options['strip_whitespace'] ? ' ' : $tokens[$i][1];
            $i++;
        }
        if ($this->options['strip_whitespace']) {
            // Collapse to single space if present.
            $out = $out !== '' ? ' ' : '';
        }
        return $out;
    }

    /**
     * @param array<int, mixed> $tokens
     * @return mixed
     */
    private function peekToken(array $tokens, int $i, int $count)
    {
        while ($i < $count) {
            $tok = $tokens[$i];
            if (is_array($tok) && ($tok[0] === T_WHITESPACE || $tok[0] === T_COMMENT || $tok[0] === T_DOC_COMMENT)) {
                $i++;
                continue;
            }
            return $tok;
        }
        return null;
    }

    /**
     * @param array<int, mixed> $tokens
     */
    private function peekSignificant(array $tokens, int $i, int $count): mixed
    {
        while ($i < $count) {
            $tok = $tokens[$i];
            if (is_array($tok) && in_array($tok[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                $i++;
                continue;
            }
            return is_array($tok) ? $tok[1] : $tok;
        }
        return null;
    }

    /**
     * @param array<int, mixed> $tokens
     */
    private function peekSignificantBack(array $tokens, int $i): mixed
    {
        while ($i >= 0) {
            $tok = $tokens[$i];
            if (is_array($tok) && in_array($tok[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                $i--;
                continue;
            }
            return is_array($tok) ? $tok[1] : $tok;
        }
        return null;
    }

    /**
     * @param array<int, mixed> $tokens
     * @param int $i
     * @return array{0:string,1:int}
     */
    private function readQualifiedName(array $tokens, int &$i, int $count): array
    {
        $name = '';
        while ($i < $count) {
            $tok = $tokens[$i];
            $type = is_array($tok) ? $tok[0] : null;
            $text = is_array($tok) ? $tok[1] : $tok;
            if ($type === T_WHITESPACE || $type === T_COMMENT || $type === T_DOC_COMMENT) {
                $name .= $this->options['strip_whitespace'] ? '' : $text;
                $i++;
                continue;
            }
            if ($type === T_STRING || $type === T_NS_SEPARATOR || $type === T_NAME_QUALIFIED || $type === T_NAME_FULLY_QUALIFIED) {
                $name .= $text;
                $i++;
                continue;
            }
            break;
        }
        return [$name, $i];
    }

    /**
     * @param array<int, mixed> $tokens
     * @return array{0:string,1:int}
     */
    private function readUntilSemicolonOrOpenBrace(array $tokens, int $i, int $count): array
    {
        $out = '';
        $depth = 0;
        while ($i < $count) {
            $tok = $tokens[$i];
            $text = is_array($tok) ? $tok[1] : $tok;
            $type = is_array($tok) ? $tok[0] : null;
            if ($type === T_WHITESPACE) {
                $out .= $this->options['strip_whitespace'] ? ' ' : $text;
                $i++;
                continue;
            }
            if ($type === T_COMMENT || $type === T_DOC_COMMENT) {
                $out .= $this->options['strip_comments'] ? ' ' : $text;
                $i++;
                continue;
            }
            $out .= $text;
            $i++;
            if ($text === '{' || $text === '(' || $text === '[') {
                $depth++;
            } elseif ($text === '}' || $text === ')' || $text === ']') {
                $depth--;
            }
            if ($depth <= 0 && ($text === ';' || $text === '{')) {
                break;
            }
        }
        return [$out, $i];
    }

    /**
     * @param array<int, mixed> $tokens
     */
    private function skipWhitespace(array $tokens, int &$i, int $count): void
    {
        while ($i < $count && is_array($tokens[$i]) && in_array($tokens[$i][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
            $i++;
        }
    }

    private function unquote(string $tokenText): string
    {
        $quote = $tokenText[0] ?? "'";
        $inner = substr($tokenText, 1, -1);
        if ($quote === "'") {
            return str_replace(["\\\\", "\\'"], ["\\", "'"], $inner);
        }
        // Double-quoted string literal that reached here has no interpolation (tokenized as constant encapsed).
        return stripcslashes($inner);
    }

    private function parseIntToken(string $text): int
    {
        $t = str_replace('_', '', $text);
        $sign = 1;
        if (str_starts_with($t, '-')) {
            $sign = -1;
            $t = substr($t, 1);
        }
        if (str_starts_with(strtolower($t), '0x')) {
            return $sign * (int) hexdec(substr($t, 2));
        }
        if (str_starts_with(strtolower($t), '0b')) {
            return $sign * (int) bindec(substr($t, 2));
        }
        if (str_starts_with(strtolower($t), '0o')) {
            return $sign * (int) octdec(substr($t, 2));
        }
        if (strlen($t) > 1 && $t[0] === '0' && ctype_digit($t)) {
            // Legacy octal literal (e.g. 0777). PHP 8 still tokenizes these in some forms.
            return $sign * (int) octdec($t);
        }
        return (int) $t;
    }

    private function isArrayKeyContext(array $tokens, int $i): bool
    {
        // Avoid encoding ints in contexts where it can break syntax or semantics in subtle ways (e.g. declare(strict_types=1) is handled,
        // but also case labels/array keys are better left readable/simple).
        $prev = $this->peekSignificantBack($tokens, $i - 1);
        $next = $this->peekSignificant($tokens, $i + 1, count($tokens));
        if ($prev === 'case' || $next === ':') {
            return true;
        }
        return false;
    }

    private function isClassReferenceContext(mixed $prevSig, mixed $nextSig): bool
    {
        // new Foo, instanceof Foo, extends Foo, implements Foo, catch (Foo $e), Foo::, Foo $param (type hints handled as T_STRING too)
        $prev = is_string($prevSig) ? strtolower($prevSig) : '';
        $next = is_string($nextSig) ? $nextSig : '';
        if (in_array($prev, ['new', 'instanceof', 'extends', 'implements', 'use', 'namespace', 'catch', 'class', 'interface', 'trait', 'enum', '?', ':', '|', '&'], true)) {
            return true;
        }
        if ($next === '::') {
            return true;
        }
        // Type-hint position: preceded by '(' , ',' or ':' in return/param type; best-effort.
        if (in_array($prev, ['(', ',', '|', '&', ':'], true) && in_array($next, ['$', '&', '|', ')', '{', '::'], true)) {
            return true;
        }
        return false;
    }

    /**
     * @param array<int, mixed> $tokens
     */
    private function isMethodCallContext(array $tokens, int $i): bool
    {
        $prev = $this->peekSignificantBack($tokens, $i - 1);
        return $prev === '->' || $prev === '?->';
    }

    /**
     * @param array<int, mixed> $tokens
     */
    private function isSafeJunkBoundary(array $tokens, int $i, int $count): bool
    {
        // Inject only after semicolons that end simple statements, not inside for(;;), declare(), or case labels.
        $next = $this->peekToken($tokens, $i + 1, $count);
        $nextText = is_array($next) ? $next[1] : ($next ?? '');
        $nextType = is_array($next) ? $next[0] : null;

        // Don't inject before closing braces or else/elseif/catch/finally to avoid syntax issues.
        if ($nextText === '}' || $nextText === '' || $nextText === ')' ) {
            return false;
        }
        $badNext = [T_ELSE, T_ELSEIF, T_CATCH, T_FINALLY, T_WHILE, T_CASE, T_DEFAULT, T_ENDIF, T_ENDFOR, T_ENDFOREACH, T_ENDWHILE, T_ENDSWITCH, T_EXTENDS, T_IMPLEMENTS];
        if (is_int($nextType) && in_array($nextType, $badNext, true)) {
            return false;
        }

        // Don't inject inside for() headers: heuristic - look back for '(' without matching ')' recent.
        $depthParen = 0;
        for ($j = $i; $j >= 0 && $j > $i - 120; $j--) {
            $t = $tokens[$j];
            $tx = is_array($t) ? $t[1] : $t;
            $tt = is_array($t) ? $t[0] : null;
            if ($tx === ')') $depthParen++;
            if ($tx === '(') {
                $depthParen--;
                if ($depthParen < 0) {
                    // We're inside (...) ; check if it's a for/foreach control header.
                    $k = $j - 1;
                    while ($k >= 0 && is_array($tokens[$k]) && in_array($tokens[$k][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                        $k--;
                    }
                    if ($k >= 0 && is_array($tokens[$k]) && in_array($tokens[$k][0], [T_FOR, T_FOREACH], true)) {
                        return false;
                    }
                    break;
                }
            }
            if ($tx === '{' || $tx === '}' || $tx === ';') {
                // crossed a statement boundary
                break;
            }
        }

        // Don't inject inside class/interface/trait body unless inside a function/method.
        if ($this->isInsideClassNonMethod($tokens, $i)) {
            return false;
        }

        // Don't inject at top level immediately after declare(strict_types=...); line in a way that breaks? (it's fine)
        // but avoid injecting between attribute and declaration.
        if (is_int($nextType) && $nextType === T_ATTRIBUTE) {
            return false;
        }

        // Probability gate.
        return (random_int(1, 100) <= (int) $this->options['junk_probability']);
    }

    /**
     * Determine if position $i is inside a class-like body but not inside a function/method.
     * @param array<int, mixed> $tokens
     */
    private function isInsideClassNonMethod(array $tokens, int $i): bool
    {
        $braceDepth = 0;
        $stack = []; // 'class' | 'function' | 'other'
        for ($j = 0; $j <= $i; $j++) {
            $tok = $tokens[$j];
            $type = is_array($tok) ? $tok[0] : null;
            $text = is_array($tok) ? $tok[1] : $tok;

            // Detect class-like keywords (not anonymous class detection is imperfect but good enough).
            if ($type === T_CLASS || $type === T_INTERFACE || $type === T_TRAIT || (defined('T_ENUM') && $type === T_ENUM)) {
                // Look ahead to see if this is "new class" (anonymous) or a declaration.
                $k = $j - 1;
                while ($k >= 0 && is_array($tokens[$k]) && in_array($tokens[$k][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                    $k--;
                }
                $prevText = $k >= 0 ? (is_array($tokens[$k]) ? $tokens[$k][1] : $tokens[$k]) : '';
                $prevType = $k >= 0 && is_array($tokens[$k]) ? $tokens[$k][0] : null;
                $isAnonymous = (is_string($prevText) && strtolower($prevText) === 'new') || $prevType === T_NEW;
                // Mark pending class for next '{'
                $stack[] = ['kind' => $isAnonymous ? 'anonclass' : 'class', 'pending' => true, 'depth' => $braceDepth];
            } elseif ($type === T_FUNCTION) {
                $stack[] = ['kind' => 'function', 'pending' => true, 'depth' => $braceDepth];
            } elseif ($type === T_FN) {
                // arrow function - uses => not { in most cases, but can have {} body
                $stack[] = ['kind' => 'function', 'pending' => true, 'depth' => $braceDepth];
            }

            if ($text === '{' || $type === T_CURLY_OPEN || $type === T_DOLLAR_OPEN_CURLY_BRACES) {
                $braceDepth++;
                // Assign this brace to the most recent pending item.
                for ($s = count($stack) - 1; $s >= 0; $s--) {
                    if (!empty($stack[$s]['pending'])) {
                        $stack[$s]['pending'] = false;
                        $stack[$s]['brace'] = $braceDepth;
                        break;
                    }
                }
            } elseif ($text === '}') {
                // Pop any stack items that close at this depth.
                for ($s = count($stack) - 1; $s >= 0; $s--) {
                    if (empty($stack[$s]['pending']) && isset($stack[$s]['brace']) && $stack[$s]['brace'] === $braceDepth) {
                        array_splice($stack, $s, 1);
                    }
                }
                $braceDepth--;
            }
        }

        // Now determine context at position $i: are we inside a class (not anonclass counted same) but not inside a function?
        $insideClass = false;
        $insideFunction = false;
        foreach ($stack as $frame) {
            if (!empty($frame['pending'])) {
                continue;
            }
            if ($frame['kind'] === 'class' || $frame['kind'] === 'anonclass') {
                $insideClass = true;
            }
            if ($frame['kind'] === 'function') {
                $insideFunction = true;
            }
        }
        return $insideClass && !$insideFunction;
    }

    private function maybeJunk(): string
    {
        $junk = $this->junkStatements();
        return $junk[array_rand($junk)];
    }

    /** @return string[] */
    private function junkStatements(): array
    {
        $v = '$__' . substr(hash('crc32b', (string) microtime(true) . random_int(0, 99999)), 0, 5);
        $n = random_int(2, 99);
        $m = random_int(2, 99);
        return [
            "if(false){echo " . $this->encoder->encodeString('') . ";}",
            "{$v}={$n};{$v}={$v}+{$m};unset({$v});",
            "if(!1){\$_x=__LINE__;}",
            "{$v}=strrev('');unset({$v});",
        ];
    }

    private function noteRuntimeNeeds(string $expr): void
    {
        if (str_contains($expr, '__dx(')) {
            $this->runtimeNeeds['__dx'] = true;
            $this->runtimeNeeds['__dh'] = true; // __dx is emitted together with __dh
        }
        if (str_contains($expr, '__dh(')) {
            $this->runtimeNeeds['__dh'] = true;
        }
        if (str_contains($expr, '__do(')) {
            $this->runtimeNeeds['__do'] = true;
        }
    }

    private function finalize(string $code): string
    {
        // Normalize repeated spaces left by stripping.
        $code = preg_replace("/[ \t]+/", ' ', $code) ?? $code;
        $code = preg_replace("/\n\s*/", "\n", $code) ?? $code;
        $code = trim($code);

        // Ensure it starts with <?php
        if (!str_starts_with($code, '<?php')) {
            $code = "<?php " . $code;
        }

        // Inject runtime prelude if needed (right after <?php ... declare if present)
        $prelude = $this->encoder->runtimePrelude($this->runtimeNeeds);
        if ($prelude !== '') {
            $code = $this->injectPrelude($code, $prelude);
        }

        // Optional packer layer.
        if ($this->options['pack']) {
            $code = $this->pack($code);
        }

        return $code . "\n";
    }

    private function injectPrelude(string $code, string $prelude): string
    {
        // If a namespace declaration exists, inject after it (namespace must be the first statement).
        // Handle: namespace Foo\Bar;  or  namespace Foo\Bar {  or  namespace { (rare)
        if (preg_match('/^((?:<\?php\s+)(?:declare\s*\([^;]*\)\s*;\s*)?namespace\b[^;{]*[;{])/s', $code, $m)) {
            $pos = strlen($m[0]);
            return substr($code, 0, $pos) . ' ' . $prelude . ' ' . substr($code, $pos);
        }

        // Insert after opening <?php (and after declare(...) ; if present at top).
        if (preg_match('/^<\?php\s+declare\s*\([^;]*\)\s*;/s', $code, $m)) {
            $pos = strlen($m[0]);
            return substr($code, 0, $pos) . ' ' . $prelude . ' ' . substr($code, $pos);
        }
        if (str_starts_with($code, '<?php ')) {
            return '<?php ' . $prelude . ' ' . substr($code, 6);
        }
        if (str_starts_with($code, '<?php')) {
            return '<?php ' . $prelude . ' ' . substr($code, 5);
        }
        return $code;
    }

    private function pack(string $code): string
    {
        // Strip the leading <?php for packing; we'll emit a new bootstrap.
        $payload = preg_replace('/^\s*<\?php\s*/', '', $code, 1) ?? $code;
        $compressed = gzdeflate($payload, 9);
        if ($compressed === false) {
            return $code;
        }
        $b64 = base64_encode($compressed);
        // Split the payload to avoid one giant literal.
        $chunks = str_split($b64, 76);
        $joined = implode("' . '", $chunks);
        $bootstrap = "<?php \$__= '{$joined}';eval(gzinflate(base64_decode(\$__)));";
        return $bootstrap;
    }
}
