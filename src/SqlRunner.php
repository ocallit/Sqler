<?php
/** @noinspection PhpUnused */
/** @noinspection PhpRedundantOptionalArgumentInspection */

namespace Ocallit\Sqler;

use RuntimeException;

class SqlRunner {
    // Possessive (++, *+): long strings must not exhaust the regex stack
    protected const string SINGLE_QUOTED = "'(?:[^'\\\\]++|\\\\(?s:.)|'')*+'";
    protected const string DOUBLE_QUOTED = '"(?:[^"\\\\]++|\\\\(?s:.)|"")*+"';
    protected const string BACKTICKED    = '`(?:[^`]++|``)*+`';
    protected const string LINE_COMMENT  = '(?:--(?=\\s|\\z)|#)[^\\r\\n]*+';
    // Used in patterns delimited by /. The content of /*! ... */ is executed by the server, it is not skipped
    protected const string SKIP_TOKENS   = '(?:'
    . self::SINGLE_QUOTED . '|'
    . self::DOUBLE_QUOTED . '|'
    . '\\/\\*(?!!)(?s:.*?)\\*\\/|'
    . self::LINE_COMMENT
    . ')(*SKIP)(*F)';
    protected const string TOKEN = '/\\G(?:'
    . '(?<comment>' . self::LINE_COMMENT . '|\\/\\*(?!!)(?s:.*?)\\*\\/)|'
    . '(?<quoted>' . self::SINGLE_QUOTED . '|' . self::DOUBLE_QUOTED . '|' . self::BACKTICKED . '|\\/\\*!(?s:.*?)\\*\\/)|'
    . '(?<unclosed>[\'"`]|\\/\\*)|'
    . '(?<word>END\\s++(?:IF|LOOP|WHILE|REPEAT|CASE)\\b|[\\w\\x80-\\xff]++)|'
    . '(?<space>\\n|[^\\S\\n]++)|'
    . '(?<other>.))/i';

    /** Creates a runner bound to the given SQL executor. */
    public function __construct(protected readonly SqlExecutor $sqlExecutor) {}

    /** Reads a MySQL 8+ SQL file, normalizes it for the target server, and executes each statement. */
    public function runSqlCommands(string $filePath): void {
        $script = file_get_contents($filePath);
        if($script === false) {
            throw new RuntimeException("Could not read SQL file: $filePath");
        }
        $this->runSqlScript($script);
    }

    /** Normalizes a string with one or more MySQL 8+ SQL statements for the target server, and executes each statement. */
    public function runSqlScript(string $script): void {
        $statements = $this->normalizeStatement(
            $script,
            $this->sqlExecutor->collationAiCi(),
            $this->sqlExecutor->serverInfo()
        );
        foreach($statements as $statement) {
            $this->sqlExecutor->query($statement);
        }
    }

    /**
     * Splits into statements without full-line comments, adjusts collations and translates MySQL 8+ DDL for MariaDB when needed.
     *
     * @param array{type: string, version: string, major: int, minor: int, patch: int, raw: string} $serverInfo
     * @return string[]
     */
    protected function normalizeStatement(string $script, string $collation, array $serverInfo): array {
        $statements = [];
        foreach($this->splitStatements($script) as $statement) {
            $statement = $this->convertCollation($statement, $collation);
            $statement = $this->convertGeneratedColumnsToMariaDb($statement, $serverInfo);
            $statements[] = $this->convertJsonColumnsToMariaDb($statement, $serverInfo);
        }
        return $statements;
    }

    /**
     * Splits a script at its delimiters, never inside strings, quoted identifiers or comments.
     * Understands the client command DELIMITER, and without it a CREATE TRIGGER, PROCEDURE, FUNCTION or EVENT
     * whose body is a BEGIN ... END block. Full-line `--` and `//` comments are removed.
     *
     * @return string[]
     * @throws RuntimeException on a string, quoted identifier or comment that is never closed
     */
    protected function splitStatements(string $script): array {
        if(str_starts_with($script, "\xEF\xBB\xBF")) {
            $script = substr($script, 3);
        }
        $statements = [];
        $delimiter = ';';
        $statement = '';
        $hasCode = false;
        $isLineStart = true;
        $words = [];
        $depth = 0;
        $length = strlen($script);
        $position = 0;
        while($position < $length) {
            if($depth === 0 && substr_compare($script, $delimiter, $position, strlen($delimiter)) === 0) {
                if($hasCode) {
                    $statements[] = trim($statement);
                }
                $position += strlen($delimiter);
                $statement = '';
                $hasCode = false;
                $isLineStart = false;
                $words = [];
                continue;
            }
            if($isLineStart && preg_match('/\G(?:--|\/\/)[^\r\n]*+/', $script, $match, 0, $position)) {
                $position += strlen($match[0]);
                continue;
            }
            if($isLineStart && !$hasCode && preg_match('/\GDELIMITER[ \t]+(\S+)[^\r\n]*+/i', $script, $match, 0, $position)) {
                $delimiter = $match[1];
                $position += strlen($match[0]);
                continue;
            }

            if(preg_match(self::TOKEN, $script, $match, PREG_UNMATCHED_AS_NULL, $position) !== 1) {
                throw new RuntimeException('Could not parse the SQL script: ' . preg_last_error_msg());
            }
            if($match['unclosed'] !== null) {
                $line = substr_count($script, "\n", 0, $position) + 1;
                throw new RuntimeException("SQL script, line $line: $match[unclosed] is never closed");
            }
            if($match['word'] !== null) {
                $depth = $this->blockDepth($depth, $words, $match['word'], $position > 0 ? $script[$position - 1] : '');
            }
            if($match['space'] === null) {
                $isLineStart = false;
                $hasCode = $hasCode || $match['comment'] === null;
            } elseif($match['space'] === "\n") {
                $isLineStart = true;
            }
            $statement .= $match[0];
            $position += strlen($match[0]);
        }
        if($hasCode) {
            $statements[] = trim($statement);
        }
        return $statements;
    }

    /**
     * How many BEGIN and CASE are open after $word, always 0 outside a stored program.
     *
     * @param int $depth
     * @param string[] $words the statement's first word, and once found the type of object it creates
     * @param string $word
     * @param string $previous character before $word, NEW.end and @begin are not keywords
     * @return int
     */
    protected function blockDepth(int $depth, array &$words, string $word, string $previous): int {
        $word = strtoupper($word);
        if($words === []) {
            $words[] = $word;
            return 0;
        }
        if($words[0] !== 'CREATE') {
            return 0;
        }
        if(count($words) === 1) {
            if(in_array($word, ['TABLE', 'VIEW', 'INDEX', 'DATABASE', 'SCHEMA', 'USER', 'ROLE', 'TRIGGER', 'PROCEDURE', 'FUNCTION', 'EVENT'], true)) {
                $words[] = $word;
            }
            return 0;
        }
        if(!in_array($words[1], ['TRIGGER', 'PROCEDURE', 'FUNCTION', 'EVENT'], true) || in_array($previous, ['.', '@', '$'], true)) {
            return $depth;
        }
        if($word === 'BEGIN' || $word === 'CASE') {
            return $depth + 1;
        }
        // END IF, END LOOP, END WHILE and END REPEAT do not close a BEGIN nor a CASE
        return $word === 'END' || preg_match('/^END\s+CASE$/', $word) ? max(0, $depth - 1) : $depth;
    }

    /** Replaces MySQL's accent and case insensitive collations with the target server's, never inside string values or comments. */
    protected function convertCollation(string $sql, string $collation): string {
        $skip = self::SKIP_TOKENS;
        $names = 'utf8mb4_unicode_ci|utf8mb4_0900_ai_ci';
        // The name may be quoted: COLLATE='utf8mb4_unicode_ci'
        return $this->regexResult(preg_replace(
            "/\\b(?:COLLATE\\s*=?|collation_\\w+\\s*=)\\s*['\"]\\K(?:$names)(?=['\"])|$skip|\\b(?:$names)\\b/i",
            $collation,
            $sql
        ));
    }

    /** A failed regex must stop the script, the statement would run without being translated. */
    protected function regexResult(?string $result): string {
        return $result ?? throw new RuntimeException('Could not translate the SQL statement: ' . preg_last_error_msg());
    }

    /** Translates MySQL 8+ JSON shorthand operators and generated column syntax for MariaDB. */
    protected function convertGeneratedColumnsToMariaDb(string $sql, array $serverInfo): string {
        if(($serverInfo['type'] ?? 'mysql') !== 'mariadb') {
            return $sql;
        }

        $skip = self::SKIP_TOKENS;
        $sq = self::SINGLE_QUOTED;
        $dq = self::DOUBLE_QUOTED;
        $bt = self::BACKTICKED;
        $name = "(?:$bt|[a-zA-Z_\\x80-\\xff][\\w\\x80-\\xff]*+)";

        // 1. Replace MySQL JSON shorthand operators outside quoted strings and comments: col, table.col or db.table.col
        $sql = $this->regexResult(preg_replace(
            "/$skip|($name(?:\\.$name){0,2})\\s*->>\\s*($sq)/s",
            'JSON_UNQUOTE(JSON_EXTRACT($1, $2))',
            $sql
        ));
        $sql = $this->regexResult(preg_replace(
            "/$skip|($name(?:\\.$name){0,2})\\s*->\\s*($sq)/s",
            'JSON_EXTRACT($1, $2)',
            $sql
        ));

        // 2. MariaDB has no NOT NULL nor NULL on generated columns, dropped: there the column accepts NULL
        $sql = $this->regexResult(preg_replace(
            "/$skip|\\bAS\\s*(\\((?:[^()'\"`]++|$sq|$dq|$bt|(?1))*+\\))((?:\\s+(?:VIRTUAL|STORED|UNIQUE(?:\\s+KEY)?|COMMENT\\s*(?:$sq|$dq)))*+)\\s+(?:NOT\\s+)?NULL\\b/is",
            'AS $1$2',
            $sql
        ));

        // 3. For MariaDB < 10.2.0: drop "GENERATED ALWAYS" and rename "STORED" -> "PERSISTENT"
        if(version_compare($serverInfo['version'] ?? '0.0.0', '10.2.0', '<')) {
            $pattern = "/$skip|(?:(\\bGENERATED\\s+ALWAYS\\s+))?\\bAS\\s*(\\((?:[^()'\"]++|$sq|$dq|(?2))*+\\))(?:\\s+(VIRTUAL|STORED)\\b)?/is";

            $sql = $this->regexResult(preg_replace_callback(
                $pattern,
                fn(array $m): string => $this->rewriteLegacyGeneratedColumn($m[0], $m[1], $m[2], $m[3] ?? ''),
                $sql
            ));
        }

        return $sql;
    }

    /** Drops GENERATED ALWAYS and converts STORED to PERSISTENT for MariaDB versions prior to 10.2.0. */
    protected function rewriteLegacyGeneratedColumn(
        string $fullMatch,
        string $generatedAlways,
        string $expression,
        string $storage
    ): string {
        if($generatedAlways === '' && $storage === '') {
            return $fullMatch; // Ignore non-generated AS (...) blocks like CTEs
        }
        $storage = strtoupper($storage);
        if($storage === 'STORED') {
            $storage = 'PERSISTENT';
        }
        return 'AS ' . $expression . ($storage !== '' ? ' ' . $storage : '');
    }

    /** Translates MySQL 8+ JSON column definitions and their defaults for the target MariaDB version. */
    protected function convertJsonColumnsToMariaDb(string $sql, array $serverInfo): string {
        if(($serverInfo['type'] ?? 'mysql') !== 'mariadb') {
            return $sql;
        }

        $version = $serverInfo['version'] ?? '0.0.0';
        $colType = version_compare($version, '10.2.7', '>=') ? 'JSON' : 'LONGTEXT';
        $hasJsonFuncs = version_compare($version, '10.2.3', '>=');
        $hasTextDefault = version_compare($version, '10.2.1', '>=');

        $skip = self::SKIP_TOKENS;
        $sq = self::SINGLE_QUOTED;
        $dq = self::DOUBLE_QUOTED;
        $bt = self::BACKTICKED;

        $outerPattern = "/$skip|(?<![\\w`])($bt|[a-zA-Z_][a-zA-Z0-9_]*)\\s+\\bJSON\\b((?:[^,()'\"`]++|$sq|$dq|$bt|(\\((?:[^()'\"`]++|$sq|$dq|$bt|(?3))*+\\)))*+)/is";

        return $this->regexResult(preg_replace_callback(
            $outerPattern,
            function(array $m) use ($colType, $hasJsonFuncs, $hasTextDefault): string {
                $col = $m[1];
                // Skip CAST(x AS JSON) and stored routine RETURNS JSON
                if(in_array(strtoupper(trim($col, '`')), ['AS', 'RETURNS', 'RETURN'], true)) {
                    return $m[0];
                }
                $tail = $this->rewriteJsonColumnDefaults($m[2], $hasJsonFuncs, $hasTextDefault);
                return $col . ' ' . $colType . $tail;
            },
            $sql
        ));
    }

    /** Rewrites or strips DEFAULT clauses in a JSON column definition while ignoring quoted strings. */
    protected function rewriteJsonColumnDefaults(string $tail, bool $hasJsonFuncs, bool $hasTextDefault): string {
        $sq = self::SINGLE_QUOTED;
        $dq = self::DOUBLE_QUOTED;
        $bt = self::BACKTICKED;

        // Skip quoted strings/identifiers so COMMENT "DEFAULT '[]'" is untouched
        $tailPattern = "/(?:$sq|$dq|$bt)(*SKIP)(*F)|\\s+\\bDEFAULT\\s+(?:(NULL)|(\\((?:[^()'\"`]++|$sq|$dq|$bt|(?2))*+\\))|($sq)|($dq)|([a-zA-Z_][a-zA-Z0-9_]*\\s*(\\((?:[^()'\"`]++|$sq|$dq|$bt|(?6))*+\\))))/i";

        return $this->regexResult(preg_replace_callback(
            $tailPattern,
            function(array $d) use ($hasJsonFuncs, $hasTextDefault): string {
                if(($d[1] ?? '') !== '') {
                    return ' DEFAULT NULL';
                }
                if(!$hasTextDefault) {
                    return ''; // MariaDB before 10.2.1 forbids non-NULL DEFAULT on LONGTEXT
                }
                if(($d[3] ?? '') !== '' || ($d[4] ?? '') !== '') {
                    return $this->resolveJsonDefault($d[3] !== '' ? $d[3] : $d[4], true, $hasJsonFuncs);
                }
                $expr = ($d[2] ?? '') !== '' ? $d[2] : trim($d[5] ?? '');
                return $this->resolveJsonDefault($expr, false, $hasJsonFuncs);
            },
            $tail
        ));
    }

    /** Resolves a MySQL 8+ JSON default expression or literal into a MariaDB-compatible DEFAULT clause. */
    protected function resolveJsonDefault(string $expr, bool $isLiteral, bool $hasJsonFuncs): string {
        if($isLiteral) {
            return ' DEFAULT ' . $this->normalizeJsonLiteral($expr);
        }

        $expr = $this->unwrapOuterParens($expr);

        if(preg_match('/^JSON_ARRAY\s*\(\s*\)$/i', $expr)) {
            return " DEFAULT '[]'";
        }
        if(preg_match('/^JSON_OBJECT\s*\(\s*\)$/i', $expr)) {
            return " DEFAULT '{}'";
        }

        // mysqldump / SHOW CREATE TABLE: (_utf8mb4'[]') or (CAST(_utf8mb4'{}' AS JSON))
        $litPattern = '/^(?:CAST\s*\(\s*)?(?:_[a-zA-Z0-9_]+)?('
            . self::SINGLE_QUOTED . '|' . self::DOUBLE_QUOTED
            . ')(?:\s+AS\s+JSON\s*\))?$/i';
        if(preg_match($litPattern, $expr, $lit)) {
            return ' DEFAULT ' . $this->normalizeJsonLiteral($lit[1]);
        }

        // Strip unsupported JSON_* functions on MariaDB 10.2.1–10.2.2
        if(!$hasJsonFuncs && preg_match('/\bJSON_/i', $expr)) {
            return '';
        }

        return ' DEFAULT (' . $expr . ')';
    }

    /** Normalizes a quoted JSON string literal to single-quoted SQL form and compacts empty arrays/objects. */
    protected function normalizeJsonLiteral(string $literal): string {
        $quote = $literal[0];
        $inner = substr($literal, 1, -1);

        $inner = $quote === '"'
            ? str_replace(['\\"', '""'], '"', $inner)
            : str_replace(["\\'", "''"], "'", $inner);

        $trimmed = trim($inner);
        if(preg_match('/^\[\s*\]$/', $trimmed)) {
            return "'[]'";
        }
        if(preg_match('/^\{\s*\}$/', $trimmed)) {
            return "'{}'";
        }

        return "'" . str_replace("'", "\\'", $inner) . "'";
    }

    /** Removes redundant balanced outer parentheses wrapping an SQL expression. */
    protected function unwrapOuterParens(string $expr): string {
        $expr = trim($expr);

        while(str_starts_with($expr, '(') && str_ends_with($expr, ')')) {
            $len = strlen($expr);
            $depth = 0;
            $quote = null;
            $wraps = true;

            for($i = 0; $i < $len; $i++) {
                $ch = $expr[$i];
                if($quote !== null) {
                    if($ch === '\\') {
                        $i++;
                    } elseif($ch === $quote) {
                        if($i + 1 < $len && $expr[$i + 1] === $quote) {
                            $i++; // Escaped '' or ""
                        } else {
                            $quote = null;
                        }
                    }
                    continue;
                }

                if($ch === "'" || $ch === '"') {
                    $quote = $ch;
                } elseif($ch === '(') {
                    $depth++;
                } elseif($ch === ')') {
                    $depth--;
                    if($depth === 0 && $i < $len - 1) {
                        $wraps = false; // Closes before the end, e.g. (a) + (b)
                        break;
                    }
                }
            }

            if(!$wraps || $depth !== 0) {
                break;
            }
            $expr = trim(substr($expr, 1, -1));
        }

        return $expr;
    }
}
