<?php

namespace Phattarachai\WorktreePrompt;

/**
 * A `.env` file edited line by line: comments, order and every key lwt doesn't touch stay as they were.
 */
final class EnvFile
{
    /**
     * @param  list<string>  $lines
     */
    private function __construct(public readonly string $path, private array $lines) {}

    public static function read(string $path): self
    {
        $contents = is_file($path) ? (string) file_get_contents($path) : '';

        return new self($path, $contents === '' ? [] : explode("\n", rtrim($contents, "\n")));
    }

    public function get(string $key): ?string
    {
        return $this->all()[$key] ?? null;
    }

    /**
     * @return array<string, string>
     */
    public function all(): array
    {
        $values = [];

        foreach ($this->entries() as ['key' => $key, 'value' => $value]) {
            $values[$key] = self::unquote($value);
        }

        return $values;
    }

    /**
     * On the last line that sets it: that is the one Laravel (and get()) reads when a key is there twice.
     */
    public function set(string $key, string $value): self
    {
        $lines = explode("\n", $key.'='.self::quote($value));

        foreach (array_reverse($this->entries()) as $entry) {
            if ($entry['key'] === $key) {
                array_splice($this->lines, $entry['line'], $entry['length'], $lines);

                return $this;
            }
        }

        array_push($this->lines, ...$lines);

        return $this;
    }

    public function remove(string $key): self
    {
        foreach (array_reverse($this->entries()) as $entry) {
            if ($entry['key'] === $key) {
                array_splice($this->lines, $entry['line'], $entry['length']);
            }
        }

        return $this;
    }

    /**
     * Every `KEY=value`, in order. A double-quoted value (a private key) may run over several lines.
     *
     * @return list<array{key: string, value: string, line: int, length: int}>
     */
    private function entries(): array
    {
        $entries = [];
        $count = count($this->lines);

        for ($index = 0; $index < $count; $index++) {
            if (preg_match('/^\s*(?:export\s+)?([A-Za-z_][A-Za-z0-9_]*)\s*=(.*)$/', $this->lines[$index], $match) !== 1) {
                continue;
            }

            $value = trim($match[2]);
            $length = 1;

            if (str_starts_with($value, '"') && ! self::isClosed($value)) {
                $whole = $value;

                for ($next = $index + 1; $next < $count; $next++) {
                    $whole .= "\n".$this->lines[$next];

                    if (self::isClosed($whole)) {
                        [$value, $length] = [$whole, $next - $index + 1];

                        break;
                    }
                }
            }

            $entries[] = ['key' => $match[1], 'value' => $value, 'line' => $index, 'length' => $length];
            $index += $length - 1;
        }

        return $entries;
    }

    private static function isClosed(string $value): bool
    {
        return preg_match('/^"(?:[^"\\\\]++|\\\\.)*+"/s', $value) === 1;
    }

    /**
     * Never through a symlink: a symlinked `.env` is the main checkout's file.
     */
    public function save(): void
    {
        if (is_link($this->path)) {
            throw new UserError("{$this->path} is a symlink — lwt won't edit the main checkout's .env through it.");
        }

        file_put_contents($this->path, implode("\n", $this->lines)."\n");
    }

    private static function unquote(string $value): string
    {
        if (preg_match('/^"((?:[^"\\\\]++|\\\\.)*+)"/s', $value, $match) === 1) {
            return stripcslashes($match[1]);
        }

        if (preg_match("/^'([^']*)'/", $value, $match) === 1) {
            return $match[1];
        }

        return trim((string) preg_replace('/\s+#.*$/', '', $value));
    }

    private static function quote(string $value): string
    {
        // An app key too: `php artisan key:generate` finds its line only without quotes.
        if (preg_match('/^(?:[\w.\/:@,+-]*|base64:[A-Za-z0-9+\/]+=*)$/', $value) === 1) {
            return $value;
        }

        return '"'.addcslashes($value, '"\\').'"';
    }
}
