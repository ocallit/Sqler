<?php

use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\CoversClass;
use Ocallit\Sqler\ErrorLog;
use Ocallit\Sqler\SqlExecutor;
use Ocallit\Sqler\SqlRunner;
use Ocallit\Sqler\SqlUtils;

require_once __DIR__ . '/../../vendor/autoload.php';
#[CoversClass(SqlRunner::class)]
class SqlRunnerTest extends TestCase {

    private function normalize(string $script, string $rawVersion = '8.0.46'): array {
        $serverInfo = SqlUtils::parseServerVersion($rawVersion);
        $runner = new SqlRunner(new SqlExecutor([]));
        return new ReflectionMethod($runner, 'normalizeStatement')
            ->invoke($runner, $script, SqlUtils::utf8CharsetAndCollation($serverInfo)['collation'], $serverInfo);
    }

    private function recordingExecutor(): SqlExecutor {
        return new class([]) extends SqlExecutor {
            public array $queries = [];

            public function serverInfo(): array {return SqlUtils::parseServerVersion('5.7.44');}

            public function query(string|mysqli_stmt $query, array $parameters = []): bool|array {
                $this->queries[] = $query;
                return true;
            }
        };
    }

    public function testRunSqlScriptAndRunSqlCommandsRunTheSame(): void {
        $script = "CREATE TABLE x (a INT) COLLATE=utf8mb4_0900_ai_ci;\nINSERT INTO x VALUES (1);\n";
        $expected = ['CREATE TABLE x (a INT) COLLATE=utf8mb4_unicode_520_ci', 'INSERT INTO x VALUES (1)'];

        $executor = $this->recordingExecutor();
        new SqlRunner($executor)->runSqlScript($script);
        $this->assertSame($expected, $executor->queries);

        $executor = $this->recordingExecutor();
        $filePath = tempnam(sys_get_temp_dir(), 'sql');
        file_put_contents($filePath, $script);
        try {
            new SqlRunner($executor)->runSqlCommands($filePath);
        } finally {
            unlink($filePath);
        }
        $this->assertSame($expected, $executor->queries);
    }

    public function testErrorLogCreatesItsTableForTheServer(): void {
        $executor = $this->recordingExecutor();
        $property = new ReflectionProperty(ErrorLog::class, 'sqlExecutor');
        $previous = $property->getValue();
        $property->setValue(null, $executor);
        try {
            new ReflectionMethod(ErrorLog::class, 'tableCreate')->invoke(null);
        } finally {
            $property->setValue(null, $previous);
        }
        $this->assertCount(1, $executor->queries);
        $this->assertStringContainsString('COLLATE=utf8mb4_unicode_520_ci', $executor->queries[0]);
    }

    #[DataProvider('splitProvider')]
    public function testSplit(string $script, array $expected): void {
        $this->assertSame($expected, $this->normalize($script));
    }

    public static function splitProvider(): array {
        $block = "BEGIN\n IF NEW.a > 1 THEN SET NEW.a = CASE WHEN NEW.b THEN 1 ELSE 2 END; END IF;\n CASE NEW.b WHEN 1 THEN SET NEW.a = 3; END CASE;\n SET NEW.end = 1;\nEND";
        $trigger = "CREATE DEFINER=`root`@`localhost` TRIGGER t BEFORE INSERT ON x FOR EACH ROW $block";
        return [
          'one per line' => ["SELECT 1;\nSELECT 2;\n", ['SELECT 1', 'SELECT 2']],
          'windows line ends' => ["SELECT 1;\r\n-- c\r\nSELECT 2;\r\n", ['SELECT 1', 'SELECT 2']],
          'no last delimiter' => ["SELECT 1;\nSELECT 2", ['SELECT 1', 'SELECT 2']],
          'same line' => ["SELECT 1; SELECT 2;", ['SELECT 1', 'SELECT 2']],
          'comment after delimiter' => ["SELECT 1; -- one\nSELECT 2; # two\n/* end */", ['SELECT 1', "-- one\nSELECT 2"]],
          'delimiter in comments' => ["SELECT 1, -- a;\n 2 /* b;\n */ # c;\n;", ["SELECT 1, -- a;\n 2 /* b;\n */ # c;"]],
          'delimiter in strings' => ["SELECT 'a;\nb', \"c;\n\", `d;\n`;\nSELECT 'it''s \\';\n';", ["SELECT 'a;\nb', \"c;\n\", `d;\n`", "SELECT 'it''s \\';\n'"]],
          'full line comments' => ["-- a;\n//b;\n--c;\nSELECT\n  -- d;\n 1;", ["SELECT\n  \n 1"]],
          'comment marks in a string' => ["SELECT 'a\n-- keep\n// keep\n';", ["SELECT 'a\n-- keep\n// keep\n'"]],
          'minus minus is not a comment' => ["SELECT 5--3; SELECT 2;", ['SELECT 5--3', 'SELECT 2']],
          'bom' => ["\xEF\xBB\xBFSELECT 1;", ['SELECT 1']],
          'only comments' => ["-- a\n/* b */;\n# c\n", []],
          'executable comment' => ["/*!40101 SET NAMES utf8mb4 */;\nSELECT 1;", ['/*!40101 SET NAMES utf8mb4 */', 'SELECT 1']],
          'begin end' => ["$trigger;\nSELECT 1;", [$trigger, 'SELECT 1']],
          'delimiter //' => ["DELIMITER //\n$trigger\n//\n$trigger//\n  DELIMITER ;\nSELECT 1;", [$trigger, $trigger, 'SELECT 1']],
          'delimiter $$' => ["delimiter $$\n$trigger$$\ndelimiter ;\nSELECT 1;", [$trigger, 'SELECT 1']],
          'transaction' => ["BEGIN;\nSELECT 1;\nCOMMIT;", ['BEGIN', 'SELECT 1', 'COMMIT']],
          'keywords as columns' => ["CREATE TABLE x (event INT, begin INT,\n delimiter INT);\nSELECT 1;", ["CREATE TABLE x (event INT, begin INT,\n delimiter INT)", 'SELECT 1']],
        ];
    }

    #[DataProvider('unclosedProvider')]
    public function testUnclosedThrows(string $script): void {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('line 2');
        $this->normalize($script);
    }

    public static function unclosedProvider(): array {
        return [
          'string' => ["SELECT 1;\nSELECT 'a;\n"],
          'identifier' => ["SELECT 1;\nSELECT `a;\n"],
          'comment' => ["SELECT 1;\n/* a;\n"],
        ];
    }

    #[DataProvider('convertProvider')]
    public function testConvert(string $rawVersion, string $sql, string $expected): void {
        $this->assertSame([$expected], $this->normalize("$sql;\n", $rawVersion));
    }

    public static function convertProvider(): array {
        return [
          'collation' => ['5.7.44', 'CREATE TABLE x (a INT) COLLATE=utf8mb4_0900_ai_ci', 'CREATE TABLE x (a INT) COLLATE=utf8mb4_unicode_520_ci'],
          'collation quoted' => ['5.7.44', "CREATE TABLE x (a INT) COLLATE='utf8mb4_unicode_ci'", "CREATE TABLE x (a INT) COLLATE='utf8mb4_unicode_520_ci'"],
          'collation in executable comment' => ['5.7.44', '/*!50001 SET collation_connection = utf8mb4_0900_ai_ci */', '/*!50001 SET collation_connection = utf8mb4_unicode_520_ci */'],
          'collation as data' => ['5.7.44', "INSERT INTO x VALUES ('utf8mb4_unicode_ci')", "INSERT INTO x VALUES ('utf8mb4_unicode_ci')"],
          'mysql keeps json' => ['8.0.46', "CREATE TABLE x (j JSON, g INT AS (j->>'$.a') STORED)", "CREATE TABLE x (j JSON, g INT AS (j->>'$.a') STORED)"],
          'mariadb ->>' => ['10.11.20-MariaDB', "CREATE TABLE x (j JSON, g INT AS (j->>'$.a') STORED)", "CREATE TABLE x (j JSON, g INT AS (JSON_UNQUOTE(JSON_EXTRACT(j, '$.a'))) STORED)"],
          'mariadb ->' => ['10.11.20-MariaDB', "SELECT `j` -> '$.a', 'k->1' /* j->'$.a' */ FROM x", "SELECT JSON_EXTRACT(`j`, '$.a'), 'k->1' /* j->'$.a' */ FROM x"],
          'mariadb table.col' => ['10.11.20-MariaDB', "SELECT x.j->>'$.a', `d b`.`x`.`j-1` -> '$.b' FROM x", "SELECT JSON_UNQUOTE(JSON_EXTRACT(x.j, '$.a')), JSON_EXTRACT(`d b`.`x`.`j-1`, '$.b') FROM x"],
          'mariadb generated not null' => ['10.11.20-MariaDB', "CREATE TABLE x (a INT NOT NULL, g INT GENERATED ALWAYS AS (f(a)+1) STORED NOT NULL, h INT AS (a) VIRTUAL COMMENT 'AS (a) NOT NULL' NOT NULL, i INT AS (a) NULL, b INT NOT NULL)", "CREATE TABLE x (a INT NOT NULL, g INT GENERATED ALWAYS AS (f(a)+1) STORED, h INT AS (a) VIRTUAL COMMENT 'AS (a) NOT NULL', i INT AS (a), b INT NOT NULL)"],
          'mariadb 5.5 generated not null' => ['5.5.64-MariaDB', "CREATE TABLE x (a INT, g INT GENERATED ALWAYS AS (a+1) STORED NOT NULL)", "CREATE TABLE x (a INT, g INT AS (a+1) PERSISTENT)"],
          'mysql keeps generated not null' => ['8.0.46', "CREATE TABLE x (a INT, g INT AS (a+1) STORED NOT NULL)", "CREATE TABLE x (a INT, g INT AS (a+1) STORED NOT NULL)"],
          'mariadb json default' => ['10.11.20-MariaDB', "CREATE TABLE x (j JSON NOT NULL DEFAULT (JSON_ARRAY()) COMMENT 'DEFAULT (1)')", "CREATE TABLE x (j JSON NOT NULL DEFAULT '[]' COMMENT 'DEFAULT (1)')"],
          'mariadb 5.5' => ['5.5.64-MariaDB', "CREATE TABLE x (j JSON DEFAULT ('{}'), g INT GENERATED ALWAYS AS (a+1) STORED)", "CREATE TABLE x (j LONGTEXT, g INT AS (a+1) PERSISTENT)"],
        ];
    }

    public function testLongStringsDoNotStopTheConversion(): void {
        $long = "'" . str_repeat("it''s \\' long ", 100000) . "'";
        $this->assertSame(
            ["SELECT JSON_UNQUOTE(JSON_EXTRACT(j, '$.a')), $long FROM x"],
            $this->normalize("SELECT j->>'$.a', $long FROM x;", '10.11.20-MariaDB')
        );
    }

    public function testFailedRegexThrows(): void {
        $runner = new SqlRunner(new SqlExecutor([]));
        $this->expectException(RuntimeException::class);
        new ReflectionMethod($runner, 'regexResult')->invoke($runner, null);
    }
}
