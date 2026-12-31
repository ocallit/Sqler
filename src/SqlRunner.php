<?php
/** @noinspection PhpUnused */
/** @noinspection PhpRedundantOptionalArgumentInspection */

namespace Ocallit\Sqler;

use RuntimeException;

class SqlRunner {
    protected const string SINGLE_QUOTED = "'(?:\\\\.|''|[^'\\\\])*'";
    protected const string DOUBLE_QUOTED = '"(?:\\\\.|""|[^"\\\\])*"';
    protected const string BACKTICKED    = '`(?:``|[^`])*`';
    protected const string SKIP_TOKENS   = '(?:'
    . self::SINGLE_QUOTED . '|'
    . self::DOUBLE_QUOTED . '|'
    . '/\\*.*?\\*/|'
    . '(?:--|#)[^\\r\\n]*'
    . ')(*SKIP)(*F)';

    /** Creates a runner bound to the given SQL executor. */
    public function __construct(protected readonly SqlExecutor $sqlExecutor) {}

    /** Reads a MySQL 8+ SQL file, normalizes it for the target server, and executes each statement. */
    public function runSqlCommands(string $filePath): void {
        $script = file_get_contents($filePath);
        if($script === false) {
            throw new RuntimeException("Could not read SQL file: $filePath");
        }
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
     * Strips full-line comments, adjusts collations, translates MySQL 8+ DDL for MariaDB when needed, and splits into statements.
     *
     * @param array{type: string, version: string, major: int, minor: int, patch: int, raw: string} $serverInfo
     * @return string[]
     */
    protected function normalizeStatement(string $script, string $collation, array $serverInfo): array {
        // Remove full-line `--` and `//` comments without touching quoted strings (e.g. URLs)
        $script = preg_replace('/^\s*(?:--|\/\/).*$/m', '', $script) ?? $script;

        // Normalize AI/CI collation for the target server
        $script = str_ireplace(['utf8mb4_unicode_ci', 'utf8mb4_0900_ai_ci'], $collation, $script);

        // Adapt MySQL 8+ DDL for MariaDB when needed
        $script = $this->convertGeneratedColumnsToMariaDb($script, $serverInfo);
        $script = $this->convertJsonColumnsToMariaDb($script, $serverInfo);

        $parts = preg_split('/;\s*(?:\n|$)/', $script) ?: [];
        return array_values(array_filter(array_map('trim', $parts)));
    }

    /** Translates MySQL 8+ JSON shorthand operators and generated column syntax for MariaDB. */
    protected function convertGeneratedColumnsToMariaDb(string $sql, array $serverInfo): string {
        if(($serverInfo['type'] ?? 'mysql') !== 'mariadb') {
            return $sql;
        }

        $skip = self::SKIP_TOKENS;
        $sq = self::SINGLE_QUOTED;

        // 1. Replace MySQL JSON shorthand operators outside quoted strings and comments
        $sql = preg_replace(
            "/$skip|(`?[a-zA-Z_][a-zA-Z0-9_]*`?)\\s*->>\\s*($sq)/s",
            'JSON_UNQUOTE(JSON_EXTRACT($1, $2))',
            $sql
        ) ?? $sql;
        $sql = preg_replace(
            "/$skip|(`?[a-zA-Z_][a-zA-Z0-9_]*`?)\\s*->\\s*($sq)/s",
            'JSON_EXTRACT($1, $2)',
            $sql
        ) ?? $sql;

        // 2. For MariaDB < 10.2.0: drop "GENERATED ALWAYS" and rename "STORED" -> "PERSISTENT"
        if(version_compare($serverInfo['version'] ?? '0.0.0', '10.2.0', '<')) {
            $dq = self::DOUBLE_QUOTED;
            $pattern = "/$skip|(?:(\\bGENERATED\\s+ALWAYS\\s+))?\\bAS\\s*(\\((?:[^()'\"]+|$sq|$dq|(?2))*\\))(?:\\s+(VIRTUAL|STORED)\\b)?/is";

            $sql = preg_replace_callback(
                $pattern,
                fn(array $m): string => $this->rewriteLegacyGeneratedColumn($m[0], $m[1], $m[2], $m[3] ?? ''),
                $sql
            ) ?? $sql;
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

        $outerPattern = "/$skip|(?<![\\w`])($bt|[a-zA-Z_][a-zA-Z0-9_]*)\\s+\\bJSON\\b((?:[^,()'\"`]+|$sq|$dq|$bt|(\\((?:[^()'\"`]+|$sq|$dq|$bt|(?3))*\\)))*)/is";

        return preg_replace_callback(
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
        ) ?? $sql;
    }

    /** Rewrites or strips DEFAULT clauses in a JSON column definition while ignoring quoted strings. */
    protected function rewriteJsonColumnDefaults(string $tail, bool $hasJsonFuncs, bool $hasTextDefault): string {
        $sq = self::SINGLE_QUOTED;
        $dq = self::DOUBLE_QUOTED;
        $bt = self::BACKTICKED;

        // Skip quoted strings/identifiers so COMMENT "DEFAULT '[]'" is untouched
        $tailPattern = "/(?:$sq|$dq|$bt)(*SKIP)(*F)|\\s+\\bDEFAULT\\s+(?:(NULL)|(\\((?:[^()'\"`]+|$sq|$dq|$bt|(?2))*\\))|($sq)|($dq)|([a-zA-Z_][a-zA-Z0-9_]*\\s*(\\((?:[^()'\"`]+|$sq|$dq|$bt|(?6))*\\))))/i";

        return preg_replace_callback(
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
        ) ?? $tail;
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
