<?php

declare(strict_types=1);

namespace Docuccino\Core\Packs;

use Docuccino\Core\Diagnostics\Diagnostic;
use Docuccino\Core\Diagnostics\Severity;
use Docuccino\Core\Provenance\Source;
use Docuccino\Core\Reader\DocumentDecoder;
use Docuccino\Core\Reader\ReadFailure;
use Docuccino\Core\Reader\SourceMap;
use Docuccino\Core\Reader\Syntax;
use Docuccino\Core\Reader\UnreadableDocumentException;
use Docuccino\Core\SpecValidation\Finding;
use stdClass;

/**
 * Reads one pack file. A file with anything wrong in it gives no pack and one diagnostic for each thing to
 * change, by file, line and key. Nothing it holds is run, fetched or included.
 *
 * @internal
 *
 * @phpstan-import-type PackWhen from Pack
 * @phpstan-import-type PackEntry from Pack
 */
final class PackReader
{
    /** The file extensions a pack may have, each with the media type it is read as. */
    public const array EXTENSIONS = ['yaml' => 'application/yaml', 'yml' => 'application/yaml', 'json' => 'application/json'];

    public const int MAX_BYTES = 262_144;

    /** Parts of the format this version does not read yet. */
    private const array NOT_YET = ['types'];

    /** Each lower limit with the upper one it may not pass. */
    public const array LIMITS = ['minLength' => 'maxLength', 'minItems' => 'maxItems', 'minimum' => 'maximum'];

    /** @var list<array{pointer: string, message: string}> */
    private array $problems = [];

    /**
     * @return array{0: ?Pack, 1: list<Diagnostic>}
     */
    public function read(PackFile $file): array
    {
        $mediaType = self::EXTENSIONS[strtolower(pathinfo($file->path, PATHINFO_EXTENSION))] ?? null;
        if ($mediaType === null) {
            return [null, [self::invalid($file, 'a pack is a .yaml, .yml or .json file', 'Rename the file.')]];
        }

        // One byte past the limit is enough to know it is too long, so nothing longer is ever held.
        $bytes = is_file($file->path) ? @file_get_contents($file->path, length: self::MAX_BYTES + 1) : false;
        if ($bytes === false) {
            return [null, [self::invalid($file, 'the file cannot be read', 'Check its permissions.')]];
        }
        if (strlen($bytes) > self::MAX_BYTES) {
            return [null, [self::invalid($file, sprintf('the file is over %d KB', intdiv(self::MAX_BYTES, 1024)), 'Split it into packs of their own, one for each package.')]];
        }

        try {
            [$graph, $syntax] = (new DocumentDecoder)->decode($bytes, $mediaType);
        } catch (UnreadableDocumentException $exception) {
            return [null, [self::invalid(
                $file,
                $exception->failure === ReadFailure::NotAnObject ? 'the file holds no keys' : lcfirst(rtrim($exception->reason, '.')),
                'Correct the file, or start again from the example on the packs page.',
                $exception->parsedLine,
            )]];
        }

        $this->problems = [];
        $this->check($graph);

        $lines = self::lines($bytes, $syntax, $graph, array_column($this->problems, 'pointer'));
        if ($this->problems !== []) {
            return [null, array_map(static fn (array $problem): Diagnostic => self::invalid(
                $file,
                ($problem['pointer'] === '' ? '' : self::key($problem['pointer']).': ').$problem['message'],
                'Nothing in the file is used until this is corrected.',
                $lines[$problem['pointer']] ?? null,
            ), $this->problems)];
        }

        return [self::pack($graph, $file, hash('sha256', $bytes), $lines), []];
    }

    /** A JSON pointer as a person says it: `constraints > App\Rules\Iban > schema`. */
    public static function key(string $pointer): string
    {
        return implode(' > ', array_map(self::unescape(...), explode('/', substr($pointer, 1))));
    }

    public static function pointer(string ...$segments): string
    {
        return implode('', array_map(static fn (string $segment): string => '/'.str_replace(['~', '/'], ['~0', '~1'], $segment), $segments));
    }

    /** Whether a constraint's key names a class; one without a namespace is the name of a string rule. */
    public static function namesClass(string $key): bool
    {
        return str_contains($key, '\\');
    }

    private function check(stdClass $graph): void
    {
        foreach (self::NOT_YET as $part) {
            if (property_exists($graph, $part)) {
                $this->problem([$part], sprintf('packs cannot describe %s yet; remove this part', $part));
            }
        }

        $known = clone $graph;
        foreach (self::NOT_YET as $part) {
            unset($known->{$part});
        }

        foreach (PackSchema::findings($known) as $finding) {
            $this->finding($finding);
        }

        // What no JSON Schema can state, read by the shape this one has just held the file to.
        if ($this->problems !== []) {
            return;
        }

        $seen = [];
        foreach (self::members($known->constraints ?? null) as $key => $entry) {
            $this->constraint((string) $key, self::entry($entry), $seen);
        }

        $seen = [];
        foreach (self::members($known->errors ?? null) as $key => $entry) {
            $this->once(['errors', (string) $key], strtolower(ltrim((string) $key, '\\')), $seen);
            $this->patterns(['errors', (string) $key, 'schema'], self::entry($entry)->schema ?? null);
        }

        $seen = [];
        foreach (array_keys(self::members($known->middleware ?? null)) as $key) {
            $this->once(['middleware', (string) $key], strtolower(ltrim((string) $key, '\\')), $seen);
        }
    }

    /** @param array<string, true> $seen */
    private function constraint(string $key, stdClass $entry, array &$seen): void
    {
        $this->once(['constraints', $key], strtolower(ltrim($key, '\\')), $seen);

        $schema = $entry->schema ?? null;
        $this->patterns(['constraints', $key, 'schema'], $schema);

        $reversed = self::reversed(self::members($schema));
        if ($reversed !== null) {
            $this->problem(['constraints', $key, 'schema', $reversed], sprintf('this is above %s, so no value could pass', self::LIMITS[$reversed]));
        }
    }

    /**
     * The first lower limit standing above its upper one, or null where none does.
     *
     * @param  array<string, mixed>  $schema
     */
    public static function reversed(array $schema): ?string
    {
        foreach (self::LIMITS as $lower => $upper) {
            $low = $schema[$lower] ?? null;
            $high = $schema[$upper] ?? null;
            if ((is_int($low) || is_float($low)) && (is_int($high) || is_float($high)) && $low > $high) {
                return $lower;
            }
        }

        return null;
    }

    /**
     * @param  list<string>  $at
     * @param  array<string, true>  $seen
     */
    private function once(array $at, string $key, array &$seen): void
    {
        if (isset($seen[$key])) {
            $this->problem($at, 'this is written twice; keep one');
        }
        $seen[$key] = true;
    }

    /**
     * Every `pattern` below here, each held to the grammar JSON Schema gives it.
     *
     * @param  list<string>  $at
     */
    private function patterns(array $at, mixed $schema, bool $named = false): void
    {
        foreach (self::members($schema) as $key => $value) {
            // A property may be called `pattern`, and what it holds is then a schema.
            if ($key === 'pattern' && ! $named && is_string($value)) {
                $this->pattern([...$at, $key], $value);
            } else {
                $this->patterns([...$at, (string) $key], $value, ! $named && $key === 'properties');
            }
        }
    }

    /** @param list<string> $at */
    private function pattern(array $at, string $pattern): void
    {
        // Valid, and never what was meant: nothing stands before the start of a value or after its end.
        if (preg_match('~^/\^|(?<!\\\\)\$/[a-zA-Z]*$~D', $pattern) === 1) {
            $this->problem($at, 'write the expression without the slashes around it, which would be part of what it matches');

            return;
        }

        $advice = EcmaPattern::advice($pattern);
        if ($advice !== null) {
            $this->problem($at, 'this is no regular expression every validator reads alike; '.$advice);
        }
    }

    private function finding(Finding $finding): void
    {
        $pointer = $finding->pointer === '/' ? '' : $finding->pointer;

        $segments = array_map(self::unescape(...), explode('/', substr($pointer, 1)));
        $isClass = self::namesClass($segments[1] ?? '');

        // The unknown keys are named only in the sentence, and each is a line of its own to look at.
        if ($finding->keyword === 'additionalProperties' && preg_match('/not allowed: (.+)$/sD', $finding->message, $match) === 1) {
            foreach (explode(', ', $match[1]) as $name) {
                $this->problems[] = ['pointer' => $pointer.self::pointer($name), 'message' => match ($pointer) {
                    '/constraints' => 'this names no rule; write a class with its namespace, such as App\Rules\Iban, or the lower-case name a rule string starts with',
                    '/errors' => 'this is no class name; write the exception with its namespace, such as App\Exceptions\QuotaExceeded',
                    '/middleware' => 'this is no class name; write the middleware with its namespace, such as App\Http\Middleware\EnsureRole, not by its alias',
                    default => 'packs have no such key here',
                }];
            }

            return;
        }

        $this->problems[] = ['pointer' => $pointer, 'message' => match (true) {
            $pointer === '/pack' => 'this version reads format 1, written pack: 1',
            $pointer === '/name' => 'write lower-case letters, digits and hyphens, such as acme-iban',
            $pointer === '/when/package' => 'write a package as composer names it, such as acme/iban',
            $segments[0] === 'middleware' && end($segments) === '$arg' => 'give the position of the argument, counted from 0',
            $segments[0] === 'middleware' && (($segments[3] ?? null) === 'values' && isset($segments[4]) || end($segments) === 'realm') && $finding->keyword !== 'not' => 'write one line of text, at most 200 characters, with no space around it',
            $segments[0] === 'middleware' && end($segments) === 'values' => 'write $args for every argument, { $arg: 0 } for one of them, or a list of values',
            $segments[0] === 'middleware' && end($segments) === 'match' && $finding->keyword === 'const' => 'write any; the document can ask for all only of a tokenAbility',
            $segments[0] === 'middleware' && end($segments) === 'grant' => 'write permission, role, roleOrPermission or tokenAbility',
            $segments[0] === 'middleware' && count($segments) === 2 && $finding->keyword === 'required' => 'say what it requires, or the error it answers with as denied',
            $segments[0] === 'middleware' && in_array(end($segments), ['denied', 'guest'], true) => 'write a status from 400 to 599, or an exception by its class name with its namespace',
            $segments[0] === 'middleware' && $finding->keyword === 'not' => 'a tokenAbility has no realm; remove it',
            end($segments) === '$arg' && $isClass => 'for a class, name a constructor parameter, such as max',
            end($segments) === '$arg' => 'for a rule string, give the position of the parameter, counted from 0',
            $segments[0] === 'constraints' && ! $isClass && end($segments) === 'enum' && $finding->keyword === 'type' => 'write the values out as a list; a rule string gives one value at a position, never a list',
            $finding->keyword === 'enum' && str_contains($pointer, '/type') => 'write string, integer, number, boolean, array or object, or a list of them',
            $pointer === '/when/from', $pointer === '/when/below' => 'write a version in quotes, such as "2.0"',
            default => lcfirst($finding->message),
        }];
    }

    /** @param list<string> $at */
    private function problem(array $at, string $message): void
    {
        $this->problems[] = ['pointer' => self::pointer(...$at), 'message' => $message];
    }

    /**
     * @param  array<string, int>  $lines
     */
    private static function pack(stdClass $graph, PackFile $file, string $digest, array $lines): Pack
    {
        /** @var array{name: string, when?: array{package: string, from?: string, below?: string}, constraints?: array<string, PackEntry>, errors?: array<string, PackEntry>, middleware?: array<string, PackEntry>} $data */
        $data = self::plain($graph);
        $when = $data['when'] ?? null;

        return new Pack(
            $data['name'],
            $file,
            $digest,
            $when === null ? null : ['package' => $when['package'], 'from' => $when['from'] ?? null, 'below' => $when['below'] ?? null],
            self::named($data['constraints'] ?? []),
            self::named($data['errors'] ?? []),
            $lines,
            self::named($data['middleware'] ?? []),
        );
    }

    /**
     * Class names without the leading backslash some write them with.
     *
     * @param  array<string, PackEntry>  $entries
     * @return array<string, PackEntry>
     */
    private static function named(array $entries): array
    {
        $out = [];
        foreach ($entries as $key => $entry) {
            $out[ltrim((string) $key, '\\')] = $entry;
        }

        return $out;
    }

    private static function plain(mixed $value): mixed
    {
        return match (true) {
            $value instanceof stdClass => array_map(self::plain(...), get_object_vars($value)),
            is_array($value) => array_map(self::plain(...), $value),
            default => $value,
        };
    }

    /**
     * The line of each entry, and of each place something is wrong; the nearest written parent answers for a
     * key that is not there.
     *
     * @param  list<string>  $wanted
     * @return array<string, int>
     */
    private static function lines(string $bytes, Syntax $syntax, stdClass $graph, array $wanted): array
    {
        foreach (['constraints', 'errors', 'middleware'] as $slot) {
            foreach (array_map(self::entry(...), self::members($graph->{$slot} ?? null)) as $key => $entry) {
                $key = (string) $key;
                $wanted[] = self::pointer($slot, $key);
                foreach (self::members($entry->schema ?? null) as $keyword => $value) {
                    if ($value instanceof stdClass && property_exists($value, '$arg')) {
                        $wanted[] = self::pointer($slot, $key, 'schema', (string) $keyword, '$arg');
                    }
                }
            }
        }

        $lines = [];
        foreach ((new SourceMap($bytes))->positions($syntax, array_values(array_unique($wanted))) as $pointer => $position) {
            if ($position !== null) {
                $lines[$pointer] = $position->line;
            }
        }

        return $lines;
    }

    private static function entry(mixed $entry): stdClass
    {
        return $entry instanceof stdClass ? $entry : new stdClass;
    }

    /** @return array<string, mixed> */
    private static function members(mixed $value): array
    {
        $members = [];
        foreach ($value instanceof stdClass ? get_object_vars($value) : [] as $key => $member) {
            $members[(string) $key] = $member;
        }

        return $members;
    }

    private static function unescape(string $segment): string
    {
        return str_replace(['~1', '~0'], ['/', '~'], $segment);
    }

    private static function invalid(PackFile $file, string $problem, string $help, ?int $line = null): Diagnostic
    {
        return new Diagnostic(
            severity: Severity::Warning,
            code: 'pack.invalid',
            message: sprintf('Skipped pack %s: %s.', $file->label, $problem),
            source: new Source($file->label, $line),
            help: $help,
        );
    }
}
