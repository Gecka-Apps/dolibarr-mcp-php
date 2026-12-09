<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Dolibarr\Sql;

use InvalidArgumentException;

/**
 * Accepts a single SELECT statement and nothing else.
 *
 * String literals, quoted identifiers and comments are blanked out before
 * the statement is inspected, so a keyword or a semicolon inside them does
 * not count. Executable comments (/*! ... *\/ and /*M! ... *\/) run their
 * content on MySQL and MariaDB and are refused. SELECT ... INTO writes to
 * files or variables and locking reads hold row locks on the live
 * database: both are refused too.
 *
 * Strings are scanned with backslash escapes, matching a session without
 * NO_BACKSLASH_ESCAPES, which is how the gateway opens its connection.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
class SelectGuard
{
    /** Clauses refused anywhere in the statement. */
    protected const string FORBIDDEN_CLAUSES = '/\b(?:INTO|FOR\s+UPDATE|FOR\s+SHARE|LOCK\s+IN\s+SHARE\s+MODE)\b/i';

    /**
     * Throw unless the SQL is a single SELECT statement.
     *
     * @throws InvalidArgumentException
     */
    public static function assert(string $sql): void
    {
        $code = trim(self::blankLiterals($sql));

        if (str_ends_with($code, ';')) {
            $code = rtrim(substr($code, 0, -1));
        }

        if ($code === '') {
            throw new InvalidArgumentException('The SQL statement is empty.');
        }

        if (str_contains($code, ';')) {
            throw new InvalidArgumentException('Only a single SQL statement is allowed.');
        }

        if (preg_match('/^\(*\s*SELECT\b/i', $code) !== 1) {
            throw new InvalidArgumentException('Only SELECT statements are allowed.');
        }

        if (preg_match(self::FORBIDDEN_CLAUSES, $code, $match) === 1) {
            throw new InvalidArgumentException("SELECT statements may not use {$match[0]}.");
        }
    }

    /**
     * The SQL with every string literal, quoted identifier and comment
     * replaced by a space.
     *
     * @throws InvalidArgumentException on an unterminated literal or comment, or an executable comment
     */
    protected static function blankLiterals(string $sql): string
    {
        $out = '';
        $length = strlen($sql);
        $i = 0;

        while ($i < $length) {
            $char = $sql[$i];
            $next = $sql[$i + 1] ?? '';

            if ($char === "'" || $char === '"' || $char === '`') {
                $i = self::skipQuoted($sql, $i, $char);
                $out .= ' ';

                continue;
            }

            if ($char === '#' || ($char === '-' && $next === '-' && ($i + 2 >= $length || ctype_space($sql[$i + 2]) || ctype_cntrl($sql[$i + 2])))) {
                $end = strpos($sql, "\n", $i);
                $i = $end === false ? $length : $end + 1;
                $out .= ' ';

                continue;
            }

            if ($char === '/' && $next === '*') {
                if (($sql[$i + 2] ?? '') === '!' || substr($sql, $i + 2, 2) === 'M!') {
                    throw new InvalidArgumentException('Executable comments are not allowed.');
                }

                $end = strpos($sql, '*/', $i + 2);
                if ($end === false) {
                    throw new InvalidArgumentException('The SQL statement has an unterminated comment.');
                }

                $i = $end + 2;
                $out .= ' ';

                continue;
            }

            $out .= $char;
            $i++;
        }

        return $out;
    }

    /**
     * Offset just past the quoted token opening at $start. A doubled quote
     * escapes itself; a backslash escapes the next character inside string
     * literals but not inside backtick identifiers.
     *
     * @throws InvalidArgumentException on an unterminated token
     */
    protected static function skipQuoted(string $sql, int $start, string $quote): int
    {
        $length = strlen($sql);
        $i = $start + 1;

        while ($i < $length) {
            $char = $sql[$i];

            if ($char === '\\' && $quote !== '`') {
                $i += 2;

                continue;
            }

            if ($char === $quote) {
                if (($sql[$i + 1] ?? '') === $quote) {
                    $i += 2;

                    continue;
                }

                return $i + 1;
            }

            $i++;
        }

        throw new InvalidArgumentException('The SQL statement has an unterminated quoted string or identifier.');
    }
}
