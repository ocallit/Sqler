<?php
/** @noinspection PhpUnused */

namespace Ocallit\Sqler;

use InvalidArgumentException;
use RuntimeException;
use Stringable;
use function explode;
use function str_replace;
use function chr;

class SqlUtils {
    const int JSON_MYSQL_OPTIONS = JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_IGNORE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_BIGINT_AS_STRING;

    protected function __construct() {}

    /**
     * What a server is and its version, from the string it reports (SELECT VERSION(), mysqli::$server_info).
     * MariaDB: "10.11.14-MariaDB-0ubuntu0.24.04.1", behind a proxy or replication "5.5.5-10.6.12-MariaDB" (the 5.5.5- is dropped).
     * MySQL and the servers that speak like it: "8.0.36", "5.7.44-log", "8.0.mysql_aurora.3.04.0" (missing numbers are 0).
     *
     * @pure
     * @param string $raw
     * @return array{type: string, version: string, major: int, minor: int, patch: int, raw: string}
     *   type is 'mariadb' or 'mysql', version is "major.minor.patch" for version_compare()
     */
    public static function parseServerVersion(string $raw, string $comment = ''): array {
        $raw = trim($raw);
        $hasMariaPrefix = (bool)preg_match('/^5\.5\.5-(?=\d)/', $raw);
        $isMariaDb = $hasMariaPrefix
            || stripos($raw, 'mariadb') !== false
            || stripos($comment, 'mariadb') !== false;

        $numbers = $hasMariaPrefix ? substr($raw, 6) : $raw;
        preg_match('/^(\d+)(?:\.(\d+))?(?:\.(\d+))?/', $numbers, $match);

        $major = (int)($match[1] ?? 0);
        $minor = (int)($match[2] ?? 0);
        $patch = (int)($match[3] ?? 0);

        return [
            'type' => $isMariaDb ? 'mariadb' : 'mysql',
            'version' => "$major.$minor.$patch",
            'major' => $major,
            'minor' => $minor,
            'patch' => $patch,
            'raw' => $raw,
        ];
    }

    /**
     * Returns the recommended charset, AI/CI collation, DATE/DATETIME defaults, and QueryBuilder's $useNewOnDuplicate for the parsed server version.
     *
     * @param array{type: string, version: string, major: int, minor: int, patch: int, raw: string} $serverInfo
     * @return array{charset: string, collation: string, date_default: ?string, datetime_default: ?string, useNewOnDuplicate: bool}
     */
    public static function utf8CharsetAndCollation(array $serverInfo): array {
        $type = $serverInfo['type'] ?? 'mysql';
        $version = $serverInfo['version'] ?? '0.0.0';

        if($type === 'mariadb') {
            $charset = version_compare($version, '5.5.0', '<') ? 'utf8' : 'utf8mb4';
            if($charset === 'utf8') {
                $collation = 'utf8_unicode_ci';
            } elseif(version_compare($version, '10.10.0', '>=')) {
                $collation = 'utf8mb4_uca1400_ai_ci';
            } elseif(version_compare($version, '10.0.2', '>=')) {
                $collation = 'utf8mb4_unicode_520_ci';
            } else {
                $collation = 'utf8mb4_unicode_ci';
            }

            return [
                'charset'          => $charset,
                'collation'        => $collation,
                'date_default'     => version_compare($version, '10.2.1', '>=') ? '(CURRENT_DATE)' : null,
                'datetime_default' => version_compare($version, '10.0.1', '>=') ? 'CURRENT_TIMESTAMP' : null,
                'useNewOnDuplicate' => false, // MariaDB has no INSERT ... AS new
            ];
        }

        // MySQL
        $charset = version_compare($version, '5.5.3', '<') ? 'utf8' : 'utf8mb4';
        if($charset === 'utf8') {
            $collation = 'utf8_unicode_ci';
        } elseif(version_compare($version, '8.0.0', '>=')) {
            $collation = 'utf8mb4_0900_ai_ci';
        } elseif(version_compare($version, '5.6.1', '>=')) {
            $collation = 'utf8mb4_unicode_520_ci';
        } else {
            $collation = 'utf8mb4_unicode_ci';
        }

        return [
            'charset'          => $charset,
            'collation'        => $collation,
            'date_default'     => version_compare($version, '8.0.13', '>=') ? '(CURRENT_DATE)' : null,
            'datetime_default' => version_compare($version, '5.6.5', '>=') ? 'CURRENT_TIMESTAMP' : null,
            'useNewOnDuplicate' => version_compare($version, '8.0.19', '>='),
        ];
    }


    /**
     * Changes a column name to a nice label or title
     *
     * @phpstan-pure
     * @param string $fieldName
     * @return string
     */
    public static function toLabel(string $fieldName): string {
        $snake = mb_strtolower(preg_replace('/(?<=[a-z0-9])(?=[A-Z])/', '_', $fieldName));
        return mb_convert_case(str_replace('_', ' ', $snake), MB_CASE_TITLE, 'UTF-8');
    }

    /**
     * Redondea (mitad hacia arriba, lejos de cero) y pone comas a un numero sin usar floats ni bcmath, no numericos los regresa
     * Notacion cientifica (E o e): si el valor absoluto es menor a diez millones se expande y se redondea como cualquier numero (1234.5E3 -> 1,234,500.00);
     * si no, no se expande ni se redondea: a la mantisa se le ponen comas y el exponente se deja como esta (-3.141592E9 -> -3.141592E9)
     *
     * @param string|int|float|null|bool $num string numerico exacto, un float se usa como lo imprime PHP (digitos mas cortos que lo identifican)
     * @param string|int $decimals decimales, si es menor que 0 usa 0
     * @return string el $num con comas y redondeado al $decimals decimales, null: '', no numerico: el mismo $num
     */
    public static function bcformat(string|int|float|null|bool $num, string|int $decimals=2, string $separator=',', string $decimalPoint='.'):string {
        if($num === null)
            return '';
        $num = trim((string)$num);
        if($num === '' || !is_numeric($num))
            return $num;

        $sign = $num[0];
        if($sign === '-' || $sign === '+')
            $num = substr($num, 1);
        $exponent = '';
        if(($e = stripos($num, 'e')) !== false) {
            $exponent = substr($num, $e);
            $num = substr($num, 0, $e);
        }
        [$int, $frac] = explode('.', $num, 2) + [1 => ''];

        $decimals = max(0, (int)$decimals);
        if($exponent !== '') {
            $exp = max(-100000, min(100000, (int)substr($exponent, 1)));
            $digits = $int . $frac;
            $lead = strspn($digits, '0'); // leading zeros of the digits
            $point = strlen($int) + $exp; // where the decimal point is in $digits
            if($lead === strlen($digits)) { // zero
                $int = '0';
                $frac = $exponent = '';
            } elseif($point - $lead > 7) // ten million or more: not expanded, not rounded
                $decimals = strlen($frac);
            else {
                $exponent = '';
                if($point - $lead < -$decimals) // rounds to zero
                    $int = $frac = '';
                else {
                    if($point <= 0) {
                        $digits = str_repeat('0', -$point) . $digits;
                        $point = 0;
                    } elseif($point > strlen($digits))
                        $digits .= str_repeat('0', $point - strlen($digits));
                    $int = substr($digits, 0, $point);
                    $frac = substr($digits, $point);
                }
            }
        }
        if(strlen($frac) > $decimals) {
            $roundUp = $frac[$decimals] >= '5';
            $all = $int . substr($frac, 0, $decimals);
            if($roundUp) {
                $i = strlen($all) - 1;
                while($i >= 0 && $all[$i] === '9')
                    $all[$i--] = '0';
                if($i < 0)
                    $all = '1' . $all;
                else
                    $all[$i] = chr(ord($all[$i]) + 1);
            }
            $int = substr($all, 0, strlen($all) - $decimals);
            $frac = $decimals > 0 ? substr($all, -$decimals) : '';
        } else
            $frac = str_pad($frac, $decimals, '0');

        $int = ltrim($int, '0');
        $isZero = $int === '' && trim($frac, '0') === '';
        if($int === '')
            $int = '0';
        $length = strlen($int);
        if($length > 3) {
            $head = $length % 3;
            $groups = str_split(substr($int, $head), 3);
            if($head > 0)
                array_unshift($groups, substr($int, 0, $head));
            $int = implode($separator, $groups);
        }
        return ($sign === '-' && !$isZero ? '-' : '') . $int . ($decimals > 0 ? $decimalPoint . $frac : '') . $exponent;
    }

    /**
     * Protect with ` backticks for column name to column name respecting . table.column to `table`.`column`
     *
     * @phpstan-pure
     * @param string $fieldName
     * @return string The protected field name (e.g., '`table`.`column`').
     * @phpstan-pure
     */
    public static function fieldIt(string $fieldName): string {
        $protected = [];
        foreach(explode('.', $fieldName) as $field)
            if(preg_match('/^`[^`]*`$/S', $field))
                $protected[] = $field;
            else
                $protected[] = '`' . str_replace('`', '', $field) . '`';
        return implode('.', $protected);
    }

    /**
     * Trim and make multiple spaces with a single space
     * @phpstan-pure
     * @param string|int|float|bool|null|Stringable $s
     * @return string
     */
    public static function sTrim(string|int|float|bool|null|Stringable $s):string {
        if($s === NULL)
            return '';
        return trim( preg_replace('/\s\s+/', ' ', (string)$s));
    }

    /**
     *
     * @phpstan-pure
     * @param string $comment
     * @return string
     */
    public static function commentIt(string $comment):string {
        if(empty($comment))
            return "";
        return  str_replace("*/", "*", $comment);
    }

    /**
     * @phpstan-pure
     * @psalm-pure
     */
    public static function strIt(string|null $str): string {
        if($str === NULL)
            return 'NULL';
        if($str === '0') return "'0'";
        return empty($str) ? "''" :
          "'" . str_replace(["\\", chr(8), chr(0), chr(26), chr(27)],
            ["\\\\", '', '', '', ''],
            str_replace("'", "''", "$str")
          ) . "'";
    }

    /**
     * Creates a template from a SQL query string by replacing literals with '?'.
     * This is a simplified approach for logging or comparison, not a full SQL parser.
     *
     * @phpstan-pure
     * @param string $sql The SQL query string.
     * @return string The templated SQL query string.
     */
    public static function createQueryTemplate(string $sql): string {

        $templatedSql = preg_replace("/\s+/", ' ', $sql);
        $sql = $templatedSql !== NULL ? trim($templatedSql) : trim($sql);

        // Pattern for single-quoted strings (handles MySQL's backslash escapes)
        $singleQuotedStringPattern = "/'([^'\\\\]|\\\\.)*'/S";
        // Pattern for double-quoted strings (handles MySQL's backslash escapes)
        // Note: Double quotes are standard for identifiers, but MySQL can use them for strings if ANSI_QUOTES mode is set.
        $doubleQuotedStringPattern = '/"([^"\\\\]|\\\\.)*"/S';

        // Replace string literals first to avoid replacing numbers inside strings
        $templatedSql = preg_replace($singleQuotedStringPattern, '?', $sql);
        if($templatedSql !== NULL) {
            $sql = $templatedSql;
        }
        $templatedSql = preg_replace($doubleQuotedStringPattern, '?', $sql);
        if($templatedSql !== NULL) {
            $sql = $templatedSql;
        }
        // Pattern for numeric literals
        // Matches decimal numbers (e.g., 123.45, .5)
        $decimalPattern = '/\b\d+\.\d+\b/';
        // Matches integer numbers (e.g., 123)
        // \b ensures word boundaries, so it doesn't match numbers within identifiers (e.g., column1)
        $integerPattern = '/\b\d+\b/';

        // Replace decimal numbers
        $templatedSql = preg_replace($decimalPattern, '?', $sql);
        if($templatedSql !== NULL) {
            $sql = $templatedSql;
        }
        // Replace integer numbers
        $templatedSql = preg_replace($integerPattern, '?', $sql);
        if($templatedSql !== NULL) {
            $sql = $templatedSql;
        }
        // Normalize whitespace (multiple spaces to one, trim) for further consistency
        $templatedSql = preg_replace('/\s+/', ' ', trim($sql));
        if($templatedSql !== NULL) {
            $sql = $templatedSql;
        }

        return $sql;
    }

    /**
     * Convert named SQL placeholders to mysqli positional placeholders.
     *
     * Supports :name, :key#, and :{arbitrary key}.
     * Ignores placeholders inside quotes, backticks, and SQL comments.
     *
     * @phpstan-pure
     * @return array{string, array}
     * @throws InvalidArgumentException If a parameter is missing.
     */
    public static function  namedToPositional(string $query, array $params): array {
        $values = [];

        /** @noinspection RegExpRedundantEscape */
        /** @noinspection RegExpDuplicateCharacterInClass */
        $pattern = <<<'REGEX'
~('(?:\\.|''|[^'\\])*'|"(?:\\.|""|[^"\\])*"|`(?:``|[^`])*`|--[ \t][^\r\n]*|\#[^\r\n]*|/\*[\s\S]*?\*/)|:\{([^{}]+)\}|:([A-Za-z0-9_#]+)~
REGEX;

        $sql = preg_replace_callback(
          $pattern,
          static function(array $match) use ($params, &$values): string {
              // Preserve quoted strings, identifiers, and comments.
              if($match[1] !== '') {
                  return $match[0];
              }

              $key = $match[2] !== '' ? $match[2] : $match[3];

              if(!array_key_exists($key, $params)) {
                  throw new InvalidArgumentException(
                    "Missing SQL parameter: $key"
                  );
              }

              $values[] = $params[$key];

              return '?';
          },
          $query
        );

        if($sql === NULL)
            throw new RuntimeException('Could not parse SQL placeholders.');

        return [$sql, $values];
    }

}
