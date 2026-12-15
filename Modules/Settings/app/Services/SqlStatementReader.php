<?php

namespace Modules\Settings\Services;

/**
 * Streams the statements of a .sql / .sql.gz dump one at a time, without loading the file into memory.
 * It knows quotes ('...' with \ escapes and '' doubling, "...", `...`) and comments (-- line, # line, block comments), so a ';'
 * or a newline inside a value never ends a statement. Comments are dropped; empty statements are skipped.
 */
final class SqlStatementReader
{
    private const CHUNK = 65536;

    /** Statements of the file. @return \Generator<int,string> */
    public static function statements(string $path): \Generator
    {
        $gz = str_ends_with(strtolower($path), '.gz');
        $h = $gz ? gzopen($path, 'rb') : fopen($path, 'rb');
        if (! $h) {
            throw new \RuntimeException('The backup file cannot be opened.');
        }
        try {
            yield from self::parse(function () use ($h, $gz) {
                $c = $gz ? gzread($h, self::CHUNK) : fread($h, self::CHUNK);

                return ($c === false || $c === '') ? null : $c;
            });
        } finally {
            $gz ? gzclose($h) : fclose($h);
        }
    }

    /** Statements of a string (tests, small input). @return list<string> */
    public static function fromString(string $sql): array
    {
        $done = false;

        return iterator_to_array(self::parse(function () use ($sql, &$done) {
            if ($done) {
                return null;
            }
            $done = true;

            return $sql;
        }), false);
    }

    /**
     * @param  callable():?string  $next  returns the next piece of text, null at the end
     * @return \Generator<int,string>
     */
    private static function parse(callable $next): \Generator
    {
        $buf = '';
        $quote = null;      // ' " ` while inside a quoted piece
        $comment = null;    // 'line' | 'block'
        $pending = '';      // text read so far that has no decision yet (carry between chunks)

        while (($chunk = $next()) !== null) {
            $s = $pending.$chunk;
            $pending = '';
            $n = strlen($s);
            $i = 0;
            while ($i < $n) {
                $c = $s[$i];

                if ($comment === 'line') {
                    if ($c === "\n") {
                        $comment = null;
                        $buf .= "\n";
                    }
                    $i++;

                    continue;
                }
                if ($comment === 'block') {
                    if ($c === '*') {
                        if ($i + 1 >= $n) {
                            $pending = '*';
                            break;
                        }
                        if ($s[$i + 1] === '/') {
                            $comment = null;
                            $i += 2;

                            continue;
                        }
                    }
                    $i++;

                    continue;
                }

                if ($quote !== null) {
                    if ($c === '\\' && $quote !== '`') {
                        if ($i + 1 >= $n) {
                            $pending = '\\';
                            break;
                        }
                        $buf .= $c.$s[$i + 1];
                        $i += 2;

                        continue;
                    }
                    if ($c === $quote) {
                        if ($quote !== '`' && $i + 1 < $n && $s[$i + 1] === $quote) { // doubled quote stays inside the string
                            $buf .= $c.$c;
                            $i += 2;

                            continue;
                        }
                        if ($quote !== '`' && $i + 1 >= $n) { // maybe a doubled quote: decide with the next chunk
                            $pending = $c;
                            break;
                        }
                        $quote = null;
                    }
                    $buf .= $c;
                    $i++;

                    continue;
                }

                // outside quotes and comments
                if ($c === "'" || $c === '"' || $c === '`') {
                    $quote = $c;
                    $buf .= $c;
                    $i++;

                    continue;
                }
                if ($c === '#') {
                    $comment = 'line';
                    $i++;

                    continue;
                }
                if ($c === '-') {
                    if ($i + 2 >= $n && ($i + 1 >= $n || $s[$i + 1] === '-')) { // need more text to know
                        $pending = substr($s, $i);
                        break;
                    }
                    if ($s[$i + 1] === '-' && ($s[$i + 2] === ' ' || $s[$i + 2] === "\n" || $s[$i + 2] === "\r" || $s[$i + 2] === "\t")) {
                        $comment = 'line';
                        $i += 2;

                        continue;
                    }
                }
                if ($c === '/') {
                    if ($i + 2 >= $n) {
                        $pending = substr($s, $i);
                        break;
                    }
                    // "/*! ... */" and "/*M! ... */" are executable hints: dropped like any block comment (dumps only use them for SET options).
                    if ($s[$i + 1] === '*') {
                        $comment = 'block';
                        $i += 2;

                        continue;
                    }
                }
                if ($c === ';') {
                    $stmt = trim($buf);
                    $buf = '';
                    $i++;
                    if ($stmt !== '') {
                        yield $stmt;
                    }

                    continue;
                }
                $buf .= $c;
                $i++;
            }
        }

        $buf .= $pending;
        $last = trim($buf);
        if ($last !== '' && $quote === null) {
            yield $last;
        }
    }
}
