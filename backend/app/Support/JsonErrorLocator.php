<?php

namespace App\Support;

/**
 * Finds where a JSON text first goes wrong. json_decode() only says "Syntax error"; an administrator who pasted a long
 * workflow needs the line and the column. A small strict parser (RFC 8259) walks the text and reports the first offset it cannot
 * accept, as line and column (both counted from 1).
 */
final class JsonErrorLocator
{
    private string $s;

    private int $i = 0;

    private int $n = 0;

    /** @return array{line:int,column:int}|null null when the text is valid JSON */
    public static function locate(string $text): ?array
    {
        $p = new self;
        $p->s = $text;
        $p->n = strlen($text);
        $at = $p->parse();
        if ($at === null) {
            return null;
        }
        $before = substr($text, 0, $at);
        $line = substr_count($before, "\n") + 1;
        $lastBreak = strrpos($before, "\n");
        $column = $at - ($lastBreak === false ? -1 : $lastBreak);

        return ['line' => $line, 'column' => max(1, $column)];
    }

    /** @return int|null the offset of the first error */
    private function parse(): ?int
    {
        $this->ws();
        if ($this->i >= $this->n) {
            return $this->i;
        }
        $e = $this->value(0);
        if ($e !== null) {
            return $e;
        }
        $this->ws();

        return $this->i < $this->n ? $this->i : null;
    }

    private function ws(): void
    {
        while ($this->i < $this->n && strpos(" \t\r\n", $this->s[$this->i]) !== false) {
            $this->i++;
        }
    }

    private function value(int $depth): ?int
    {
        if ($depth > 200 || $this->i >= $this->n) {
            return $this->i;
        }
        $c = $this->s[$this->i];
        if ($c === '{') {
            return $this->object($depth);
        }
        if ($c === '[') {
            return $this->array($depth);
        }
        if ($c === '"') {
            return $this->string();
        }
        foreach (['true', 'false', 'null'] as $word) {
            if (substr($this->s, $this->i, strlen($word)) === $word) {
                $this->i += strlen($word);

                return null;
            }
        }
        if (preg_match('/\G-?(?:0|[1-9]\d*)(?:\.\d+)?(?:[eE][+-]?\d+)?/', $this->s, $m, 0, $this->i) === 1 && $m[0] !== '') {
            $this->i += strlen($m[0]);

            return null;
        }

        return $this->i;
    }

    private function object(int $depth): ?int
    {
        $this->i++;
        $this->ws();
        if ($this->i < $this->n && $this->s[$this->i] === '}') {
            $this->i++;

            return null;
        }
        while (true) {
            $this->ws();
            if ($this->i >= $this->n || $this->s[$this->i] !== '"') {
                return $this->i;
            }
            if (($e = $this->string()) !== null) {
                return $e;
            }
            $this->ws();
            if ($this->i >= $this->n || $this->s[$this->i] !== ':') {
                return $this->i;
            }
            $this->i++;
            $this->ws();
            if (($e = $this->value($depth + 1)) !== null) {
                return $e;
            }
            $this->ws();
            if ($this->i >= $this->n) {
                return $this->i;
            }
            if ($this->s[$this->i] === ',') {
                $this->i++;

                continue;
            }
            if ($this->s[$this->i] === '}') {
                $this->i++;

                return null;
            }

            return $this->i;
        }
    }

    private function array(int $depth): ?int
    {
        $this->i++;
        $this->ws();
        if ($this->i < $this->n && $this->s[$this->i] === ']') {
            $this->i++;

            return null;
        }
        while (true) {
            $this->ws();
            if (($e = $this->value($depth + 1)) !== null) {
                return $e;
            }
            $this->ws();
            if ($this->i >= $this->n) {
                return $this->i;
            }
            if ($this->s[$this->i] === ',') {
                $this->i++;

                continue;
            }
            if ($this->s[$this->i] === ']') {
                $this->i++;

                return null;
            }

            return $this->i;
        }
    }

    private function string(): ?int
    {
        $this->i++;
        while ($this->i < $this->n) {
            $c = $this->s[$this->i];
            if ($c === '"') {
                $this->i++;

                return null;
            }
            if (ord($c) < 0x20) {
                return $this->i;
            }
            if ($c === '\\') {
                $next = $this->s[$this->i + 1] ?? '';
                if ($next === 'u') {
                    if (preg_match('/\G\\\\u[0-9a-fA-F]{4}/', $this->s, $m, 0, $this->i) !== 1) {
                        return $this->i;
                    }
                    $this->i += 6;

                    continue;
                }
                if ($next === '' || strpos('"\\/bfnrt', $next) === false) {
                    return $this->i;
                }
                $this->i += 2;

                continue;
            }
            $this->i++;
        }

        return $this->i;
    }
}
