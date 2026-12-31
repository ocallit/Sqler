<?php
/** @noinspection PhpUnused */

namespace Ocallit\Sqler;


use mysqli;
use mysqli_result;
use mysqli_sql_exception;
use mysqli_stmt;
use SensitiveParameter;
use Throwable;
use function array_key_exists;
use function array_merge;
use function count;
use function implode;
use function in_array;
use function is_array;
use function is_string;
use function mysqli_connect_error;
use function mysqli_connect_errno;
use function usleep;

/**
 * SqlExecutor Quick Reference:
 * - firstValue($q, $p): scalar
 * - row($q, $p): [col => val]
 * - array($q, $p): [[col => val], ...]
 * - arrayKeyed($q, $key, $p): [keyVal => [col => val]]
 * - vector($q, $p): [val1, val2, ...]
 * - keyValue($q, $p): [key => val, ...]
 * - multiKey($q, $keys, $p): nested by named keys makes array on multiple values
 * - multiKeyN($q, $n, $p): nested by first N cols
 * - multiKeyLast($q, $p): nested, last col as value, it replaces duplicated values with the last value
 * - multiKeyValue($q, $p): nested, last col accumulated
 */

class SqlExecutor {
    protected mysqli|null $mysqli = null;
    protected string $charset = '';
    protected string $collation = '';

    /** @var array{type: string, version: string, major: int, minor: int, patch: int, raw: string}|null cache of serverInfo(), per connection */
    protected ?array $serverInfo = null;
    protected ?string $collationAiCi = null;
    /** @var array{charset: string, collation: string, date_default: ?string, datetime_default: ?string, useNewOnDuplicate: bool}|null cache of serverDefaults(), per connection */
    protected ?array $serverDefaults = null;

    /**
     * @var array{
     * hostname: ?string,
     * username: ?string,
     * password: ?string,
     * database: ?string,
     * port: ?string,
     * socket: ?string,
     * flags: int,
     * }
     */
    protected array $connect = [
      'hostname' => null,
      'username' => null,
      'password' => null,
      'database' => null,
      'port' => null,
      'socket' => null,
      'flags' => 0,
    ];

    protected array $connectOptions = [
      MYSQLI_INIT_COMMAND => 'SET AUTOCOMMIT = 1',
        //    MYSQLI_OPT_CONNECT_TIMEOUT => 10,
    ];

    protected int $flags = 0;

    protected int $retries = 3;
    protected int $retrySleep = 50;
    protected int $maxLogEntries = 256;

    // Database connection error constants
    protected const int ERROR_CANT_LOCK = 1015;
    protected const int ERROR_LOCK_ABORTED = 1689;
    protected const int ERROR_LOCK_WAIT_TIMEOUT = 1205;
    protected const int ERROR_LOCK_TABLE_FULL = 1206;
    protected const int ERROR_LOCK_DEADLOCK = 1213;
    protected const int ERROR_LOCK_NOWAIT = 3572;
    protected const int ERROR_TRANSACTION_ROLLBACK = 1622;
    protected const int ERROR_XA_DEADLOCK = 1614;
    protected const int ERROR_SERVER_GONE = 2006;
    protected const int ERROR_SERVER_LOST = 2013;
    protected const int ERROR_PROBE_SLAVE_CONNECT = 2024;
    protected const int ERROR_PROBE_MASTER_CONNECT = 2025;
    protected const int ERROR_SSL_CONNECTION = 2026;
    protected const int ERROR_PACKET_TOO_LARGE = 2020;

    // Connection establishment error constants
    protected const int ERROR_TOO_MANY_CONNECTIONS = 1040;
    protected const int ERROR_DB_ACCESS_DENIED = 1044;     // user has no access to the database
    protected const int ERROR_ACCESS_DENIED = 1045;        // bad user or password
    protected const int ERROR_UNKNOWN_DATABASE = 1049;
    protected const int ERROR_HOST_NOT_ALLOWED = 1130;
    protected const int ERROR_CONNECT_FAILED = 2002;       // can't connect through socket / connection refused
    protected const int ERROR_CONN_HOST_ERROR = 2003;      // can't connect to host:port
    protected const int ERROR_UNKNOWN_HOST = 2005;

    // Table and constraint error constants
    protected const int ERROR_TABLE_NOT_FOUND = 1146;
    protected const int ERROR_NO_SUCH_TABLE = 1051;
    protected const int ERROR_UNKNOWN_TABLE = 1109;
    protected const int ERROR_UNIQUE_VIOLATION = 1062;
    protected const int ERROR_PRIMARY_KEY_VIOLATION = 1022;
    protected const int ERROR_FOREIGN_KEY_VIOLATION = 1216;
    protected const int ERROR_FOREIGN_KEY_PARENT_NOT_FOUND = 1452;
    protected const int ERROR_FOREIGN_KEY_CHILD_EXISTS = 1451;
    // bad column name
    protected const int ERROR_UNKNOWN_COLUMN = 1054;   // Unknown column 'column' in 'table'
    protected const int ERROR_BAD_FIELD = 1166;        // Incorrect column name 'column'
    protected const int ERROR_WRONG_FIELD_SPEC = 1063; // Incorrect column specifier for column

    /**
     * $retryOnErrors
     * Mysqli errors on which to retry the transaction or query if not inside a transaction.
     *
     * @var array $retryOnErrors  mysqli errors on which to retry if not inside transaction
     * Error: 1015 SQLSTATE: HY000 (ER_CANT_LOCK) Message: Can't lock file (errno: %d)
     * Error?: 1027 SQLSTATE: HY000 (ER_FILE_USED) Message: '%s' is locked against change
     * Error: 1689 SQLSTATE: HY000 (ER_LOCK_ABORTED) Message: Wait on a lock was aborted due to a pending exclusive lock
     * Error: 1205 SQLSTATE: HY000 (ER_LOCK_WAIT_TIMEOUT) Message: Lock wait timeout exceeded; try restarting transaction
     * Error: 1206 SQLSTATE: HY000 (ER_LOCK_TABLE_FULL) Message: The total number of locks exceeds the lock table size
     * Error: 1213 SQLSTATE: 40001 (ER_LOCK_DEADLOCK) Message: Deadlock found when trying to get lock; try restarting transaction
     * Error: 3572 SQLSTATE: HY000 (ER_LOCK_NOWAIT) Message: Statement aborted because lock(s) could not be acquired immediately and NOWAIT is set. (MySQL 8+)
     * Error: 1622 SQLSTATE: HY000 (ER_WARN_ENGINE_TRANSACTION_ROLLBACK) Message: Storage engine %s does not support rollback for this statement.
     *      Transaction rolled back and must be restarted
     * Error: 1614 SQLSTATE: XA102 (ER_XA_RBDEADLOCK) Message: XA_RBDEADLOCK: Transaction branch was rolled back: deadlock was detected
     * Error: 2006 (CR_SERVER_GONE_ERROR) Message: MySQL server has gone away
     * Error: 2013 (CR_SERVER_LOST) Message: Lost connection to MySQL server during query
     *
     * @see IacMysqli::runSql() IacMysqli::runSql()
     * 
     */
    protected array $retryOnErrors = [
      SqlExecutor::ERROR_CANT_LOCK => 1,
      SqlExecutor::ERROR_LOCK_ABORTED => 1,
      SqlExecutor::ERROR_LOCK_WAIT_TIMEOUT => 1,
      SqlExecutor::ERROR_LOCK_TABLE_FULL => 1,
      SqlExecutor::ERROR_LOCK_DEADLOCK => 1,
      SqlExecutor::ERROR_LOCK_NOWAIT => 1,
      SqlExecutor::ERROR_TRANSACTION_ROLLBACK => 1,
      SqlExecutor::ERROR_XA_DEADLOCK => 1,
      SqlExecutor::ERROR_SERVER_GONE => 1,
      SqlExecutor::ERROR_SERVER_LOST => 1
    ];
    
    /**
     * $reconnectOnErrors
     * Mysqli errors on which to try to reconnect.
     *
     * @var array $reconnectOnErrors mysql error codes on which to reconnect
     *
     * Error: 2006 (CR_SERVER_GONE_ERROR) Message: MySQL server has gone away
     * Error: 2013 (CR_SERVER_LOST) Message: Lost connection to MySQL server during query
     * Error: 2024 (CR_PROBE_SLAVE_CONNECT) Message: Error connecting to slave:
     * Error: 2025 (CR_PROBE_MASTER_CONNECT) Message: Error connecting to master:
     * Error: 2026 (CR_SSL_CONNECTION_ERROR) Message: SSL connection error: %s
     * --
     * Error: 2020 (CR_NET_PACKET_TOO_LARGE) Message: Got packet bigger than 'max_allowed_packet' bytes
     *  On queries larger than max_ a lost connection error may be returned
     *
     * 
     */

    /**
     * $reconnectOnErrors
     * Mysqli errors on which to try to reconnect.
     *
     * @var array $reconnectOnErrors mysql error codes on which to reconnect
     */
    protected array $reconnectOnErrors = [
      SqlExecutor::ERROR_SERVER_GONE => 1,
      SqlExecutor::ERROR_SERVER_LOST => 1
    ];

    public string $lastPreparedQuery = "";


    protected array $log = [];
    protected array $logError = [];
    // Error reported by the latest operation, independent of mysqli cleanup state.
    protected int $lastErrorNumber = 0;

    /**
     * Physical transaction state.
     * Indicates if the connection is effectively inside a transaction from the DB's perspective.
     * Used strictly to prevent unsafe retries of failed queries.
     *
     * @var bool
     */
    protected bool $insideTransaction = false;

    /**
     * True when the most recent COMMIT failed with 2006/2013: the server may or may not have committed.
     * See isCommitOutcomeUnknown().
     */
    protected bool $commitOutcomeUnknown = false;


    /**
     *
     *
     * @param array{hostname: ?string, username: ?string, password: ?string, database: ?string, port: ?string, socket: ?string, flags: int } $connect
     * @param array $connect_options default [MYSQLI_INIT_COMMAND => 'SET AUTOCOMMIT = 1']
     * @param string $charset default '' the best utf8 for the server, see SqlUtils::utf8CharsetAndCollation()
     * @param string $collation default '' the best accent and case insensitive collation for the server.
     *   When provided the caller must ensure the server has them and that they match
     * @param int $flags
     */
    public function __construct(
      #[SensitiveParameter]
      array $connect,
        array $connect_options = [],
        string $charset = '',
        string $collation = '',
        int $flags = 0
    ) {
        $this->connect = array_merge($this->connect, $connect) ;
        $this->connectOptions = array_replace($this->connectOptions, $connect_options);
        $this->charset = $charset;
        $this->collation = $collation;
        $this->flags = $flags;
    }

    /**
     * Opens the connection, trying up to $retries times with $retrySleep microseconds between attempts.
     * Under MYSQLI_REPORT_STRICT real_connect() throws instead of returning false, so each attempt is caught here.
     *
     * @return void
     * @throws \Exception
     */
    protected function connect():void {
        $this->serverInfo = null;
        $this->collationAiCi = null;
        $this->serverDefaults = null;
        $this->mysqli = new mysqli();
        foreach($this->connectOptions as $option => $value)
            if(!$this->mysqli->options($option, $value)) {
                throw new mysqli_sql_exception("Setting $option $value failed");
            }
        $attempts = 0;
        /** @var mysqli_sql_exception|null $lastError */
        $lastError = null;
        while(++$attempts <= $this->retries) {
            try {
                $connected = $this->mysqli->real_connect($this->connect['hostname'], $this->connect['username'],
                  $this->connect['password'], $this->connect['database'], $this->connect['port'],
                  $this->connect['socket'], $this->connect['flags']);
            } catch(mysqli_sql_exception $error) {
                $lastError = $error;
                $connected = false;
            }
            if($connected) {
                try {
                    if($this->charset === '' || $this->collation === '') {
                        $defaults = $this->serverDefaults();
                        if($this->charset === '')
                            $this->charset = $defaults['charset'] ?? 'utf8mb4';
                        if($this->collation === '')
                            $this->collation = $defaults['collation'] ?? 'utf8mb4_0900_ai_ci';
                    }
                    $this->mysqli->set_charset($this->charset);
                    $this->query("SET NAMES $this->charset COLLATE $this->collation");
                } catch(Throwable $error) {
                    // Connected but without the charset: the next call would run with the server's default collation.
                    $this->mysqli = null;
                    throw $error;
                }
                return;
            }
            if($attempts < $this->retries)
                usleep($this->retrySleep);
        }
        // A mysqli that never connected is not null: the next call would skip connect() and fail with \Error.
        $this->mysqli = null;
        // Without strict reporting real_connect() returns false: the code must still reach the caller.
        throw $lastError ?? new mysqli_sql_exception(
          'Connect Error (' . mysqli_connect_errno() . ') ' . mysqli_connect_error(), mysqli_connect_errno());
    }

    /**
     * Same as query() but returns the raw result of runSql (mysqli_result is not fetched nor freed).
     *
     * @throws mysqli_sql_exception
     * @throws \Exception
     */
    public function execute(string|mysqli_stmt $query, array $parameters = []): bool|array {
        return $this->runSql($query, $parameters);
    }

    /**
     *
     *
     * @param string|mysqli_stmt $query
     * @param array $parameters
     * @return bool|array<int:array<string:mixed>>
     * @throws mysqli_sql_exception
     */
    public function query(string|mysqli_stmt $query, array $parameters = []): bool|array {
        $result = $this->runSql($query, $parameters);
        if($result instanceof mysqli_result) {
            try {
                for($ret = []; $row = $result->fetch_array(MYSQLI_ASSOC);)
                    $ret[] = $row;
                return empty($ret) ? [] : $ret;
            } finally {
                $this->freeResult($result);
            }
        }
        return $result;
    }

    /**
     * Retrieves the ID of the last inserted auto increment record.
     * use ON DUPLICATE KEY ... primary_key = LAST_INSERT_ID(primary_key);
     * Reminder: with INSERT ... ON DUPLICATE KEY UPDATE, when the row is updated instead of inserted
     * this only returns the key if the UPDATE clause uses LAST_INSERT_ID(id), otherwise it is 0 or stale.
     *
     * @return int The ID of the last inserted record.
     */
    public function last_insert_id(): int {return $this->mysqli?->insert_id ?? 0;}

    public function affected_rows():int {return $this->mysqli?->affected_rows ?? 0;}

    /**
     * return value of the first column in the first row as string or null, $default on not found
     *
     * @param string|mysqli_stmt $query
     * @param array $parameters
     * @param string|null|bool $default returned when no row matches; to tell "no row" from a column value
     *   it must be a value the column can never hold; if nullable use row() and test for [] instead
     * @return string|null|bool value of the first column in the first row as string or null, $default on not found
     * @throws mysqli_sql_exception
     * @throws \Error when $query does not return a result set (INSERT/UPDATE/DELETE/DDL), use query()
     */
    public function firstValue(string|mysqli_stmt $query, array $parameters = [], string|null|bool $default = ""):string|null|bool {
        $this->lastErrorNumber = 0;
        if(empty($query))
            return $default;
        try {
            $result = $this->runSql($query, $parameters);
            $ret = $result->fetch_array(MYSQLI_NUM);
            return empty($ret) ? $default : $ret[0];
        } finally {$this->freeResult($result ?? false);}
    }

    /**
     * return columns (tuple) of the first row only [col1=>value1, ...] $default on not found
     *
     * @param string|mysqli_stmt $query
     * @param array $parameters
     * @param array $default
     * @param int $resultType MYSQLI_ASSOC|MYSQLI_NUM|MYSQLI_BOTH
     * @return array [col1=>value1, ...] columns (tuple) of the first row only $default on not found
     * @throws mysqli_sql_exception
     * @throws \Error when $query does not return a result set (INSERT/UPDATE/DELETE/DDL), use query()
     */
    public function row(string|mysqli_stmt $query, array $parameters = [], array $default =[], int $resultType = MYSQLI_ASSOC): array {
        $this->lastErrorNumber = 0;
        if(empty($query))
            return $default;
        try {
            $result = $this->runSql($query, $parameters);
            $ret = $result->fetch_array($resultType);
            return empty($ret) ? $default : $ret;
        } finally { $this->freeResult($result ?? false); }
    }

    /**
     * return [$key1=>[col1=>value1],$key2=>[]], $default on not found
     *
     * @param string|mysqli_stmt $query
     * @param string $key the column's value to use as key
     * @param array $parameters
     * @param array $default
     * @param int $resultType MYSQLI_ASSOC|MYSQLI_NUM|MYSQLI_BOTH
     * @return array [$key1=>[col1=>value1],$key2=>[]]
     * @throws mysqli_sql_exception
     * @throws \Error when $query does not return a result set (INSERT/UPDATE/DELETE/DDL), use query()
     */
    public function arrayKeyed(string|mysqli_stmt $query, string $key, array $parameters = [], array $default =[], int $resultType = MYSQLI_ASSOC): array {
        $this->lastErrorNumber = 0;
        if(empty($query))
            return $default;
        try {
            $result = $this->runSql($query, $parameters);
            for($ret = []; $tmp = $result->fetch_array($resultType);)
                $ret[$tmp[$key]] = $tmp;
            return empty($ret) ? $default : $ret;
        } finally { $this->freeResult($result ?? false); }
    }

    /**
     * return [[colName1=>value1, colName2=>value2, ...],[]], $default on not found
     *
     * @param string|mysqli_stmt $query
     * @param array $parameters
     * @param array $default
     * @param int $resultType MYSQLI_ASSOC|MYSQLI_NUM|MYSQLI_BOTH
     * @return array [[colName1=>value1, colName2=>value2, ...],[]], $default on not found
     * @throws mysqli_sql_exception
     * @throws \Error when $query does not return a result set (INSERT/UPDATE/DELETE/DDL), use query()
     */
    public function array(string|mysqli_stmt $query, array $parameters = [], array $default =[], int $resultType = MYSQLI_ASSOC): array {
        $this->lastErrorNumber = 0;
        if(empty($query))
            return $default;
        try {
            $result = $this->runSql($query, $parameters);
            for($ret = []; $tmp = $result->fetch_array($resultType);)
                $ret[] = $tmp;
            return empty($ret) ? $default : $ret;
        } finally { $this->freeResult($result ?? false); }
    }

    /**
     * Multidimensional array keyed by specified columns in $keys, the rest of the column sin a key:value array
     *
     * @param string|mysqli_stmt $query
     * @param array $keys
     * @param array $parameters
     * @param array $default
     * @return array Multidimensional array keyed by specified columns in $keys, the rest of the column sin a key:value array
     * @throws mysqli_sql_exception
     * @throws \Error when $query does not return a result set (INSERT/UPDATE/DELETE/DDL), use query()
     */
    public function multiKey(string|mysqli_stmt $query, array $keys, array $parameters = [], array $default = []): array {
        $this->lastErrorNumber = 0;
        if(empty($query))
            return $default;
        try {
            $result = $this->runSql($query, $parameters);
            for($ret = []; $tmp = $result->fetch_array(MYSQLI_ASSOC);) {
                $r = &$ret;
                foreach($keys as $v) {
                    $key = $tmp[$v] ?? $v;
                    if(!array_key_exists($key, $r))
                        $r[$key] = [];
                    $r = &$r[$key];
                }
                $r = $tmp;
            }
            return empty($ret) ? $default : $ret;
        } finally { $this->freeResult($result ?? false); }
    }

    /**
     * Multi-dimensional array keyed by specified columns number 1 to $numFields the rest of the columns in a key:value array
     *
     * @param string|mysqli_stmt $query
     * @param int $numFields Number of fields to use as keys
     * @param array $parameters
     * @param array $default
     * @return array
     * @throws mysqli_sql_exception
     * @throws \Error when $query does not return a result set (INSERT/UPDATE/DELETE/DDL), use query()
     */
    public function multiKeyN(string|mysqli_stmt $query, int $numFields, array $parameters = [], array $default = []): array {
        $this->lastErrorNumber = 0;
        if(empty($query))
            return $default;
        try {
            $result = $this->runSql($query, $parameters);
            for($ret = []; $tmp = $result->fetch_array(MYSQLI_ASSOC);) {
                $r = &$ret;
                if(!isset($keys))
                    $keys = array_slice(array_keys($tmp), 0, $numFields);
                foreach($keys as $v) {
                    $key = $tmp[$v] ?? $v;
                    if(!array_key_exists($key, $r)) {
                        $r[$key] = [];
                    }
                    $r = &$r[$key];
                }
                $r = $tmp;
            }
            return empty($ret) ? $default : $ret;
        } finally {
            $this->freeResult($result ?? false);
        }
    }

    /**
     * Multi-dimensional array using all but last column as keys, last column as values
     * 
     * For example, with a result set:
     * Row 1: ['A', 'B', 'Value1']
     * Row 2: ['A', 'C', 'Value2']
     * Row 3: ['A', 'C', 'Value3']
     *
     * The result would be:
     * [
     *   'A' => [
     *     'B' => 'Value1',
     *     'C' => 'Value3'
     *   ]
     * ]
     * This method allows for a flexible structure where the last column can be a primitive sql type.
     * IMPORTANT NOTE: If multiple rows have the same key structure, **later rows will overwrite earlier ones**
     *                 Path $parameters is assumed unique! Compare the difference with method multiKeyValue
     *
     * @param string|mysqli_stmt $query
     * @param array $parameters
     * @param array $default
     * @return array Multi-dimensional array using all but last column as keys, last column as values
     * @throws mysqli_sql_exception
     * @throws \Error when $query does not return a result set (INSERT/UPDATE/DELETE/DDL), use query()
     */
    public function multiKeyLast(string|mysqli_stmt $query, array $parameters = [], array $default = []): array {
       $this->lastErrorNumber = 0;
       if(empty($query))
           return $default;
        try {
            $result = $this->runSql($query, $parameters);
            $numFields = $result->field_count;
            $keyedFields = $numFields - 1;
            for($ret = []; $tmp = $result->fetch_array(MYSQLI_NUM);) {
                $r = &$ret;
                for($iField = 0; $iField < $keyedFields; ++$iField) {
                    $key = $tmp[$iField];
                    if(!array_key_exists($key, $r))
                        $r[$key] = [];
                    $r = &$r[$key];
                }
                $r = $tmp[$keyedFields];
            }
            return empty($ret) ? $default : $ret;
        } finally {
            $this->freeResult($result ?? false);
        }
    }

    /**
     * Multidimensional array using all but last TWO columns as keys,
     * next-to-last column as key, last column as value in an array
     *
     * Example with result set:
     * Row 1: ['A', 'B', 'key1', 'value1']
     * Row 2: ['A', 'B', 'key1', 'value2']
     * Row 3: ['A', 'B', 'key2', 'value3']
     *
     * Result:
     * [
     *   'A' => [
     *     'B' => [
     *       'key1' => ['value1', 'value2'],
     *       'key2' => ['value3']
     *     ]
     *   ]
     * ]
     *
     * @param string|mysqli_stmt $query
     * @param array $parameters
     * @param array $default
     * @return array Multi-dimensional array with last field values accumulated in arrays
     * @throws mysqli_sql_exception
     * @throws \Error when $query does not return a result set (INSERT/UPDATE/DELETE/DDL), use query()
     */
    public function multiKeyValue(string|mysqli_stmt $query, array $parameters = [], array $default = []): array {
        $this->lastErrorNumber = 0;
        if(empty($query))
            return $default;
        try {
            $result = $this->runSql($query, $parameters);
            $numFields = $result->field_count;

            if($numFields < 2) {
                throw new mysqli_sql_exception("Query must return at least 2 columns for multiKeyValue");
            }

            $keyedFields = $numFields - 2;  // All but last two columns
            $ret = [];

            while($tmp = $result->fetch_array(MYSQLI_NUM)) {
                $r = &$ret;

                // Navigate through the nested structure using all but last 2 fields
                for($iField = 0; $iField < $keyedFields; ++$iField) {
                    $key = $tmp[$iField];
                    if(!array_key_exists($key, $r))
                        $r[$key] = [];
                    $r = &$r[$key];
                }

                // Next-to-last field is the final key
                $finalKey = $tmp[$numFields - 2];
                if(!array_key_exists($finalKey, $r))
                    $r[$finalKey] = [];

                // Last field is accumulated as value
                $r[$finalKey][] = $tmp[$numFields - 1];
            }

            return empty($ret) ? $default : $ret;
        } finally {
            $this->freeResult($result ?? false);
        }
    }

    /**
     * return [row1.col1 => row1.col2, row2.col1 => row2.col2, ...] a key => value array, $default on not found
     *
     * @param string|mysqli_stmt $query
     * @param array $parameters
     * @param array $default
     * @return array [row1.col1 => row1.col2, row2.col1 => row2.col2, ...] a key => value array, $default on not found
     * @throws mysqli_sql_exception
     * @throws \Error when $query does not return a result set (INSERT/UPDATE/DELETE/DDL), use query()
     */
    public function keyValue(string|mysqli_stmt $query, array $parameters = [], array $default =[]): array {
        $this->lastErrorNumber = 0;
        if(empty($query))
            return $default;
        try {
            $result = $this->runSql($query, $parameters);
            for($ret = []; $tmp = $result->fetch_array(MYSQLI_NUM);)
                $ret[$tmp[0]] = $tmp[1] ?? null;
            return empty($ret) ? $default : $ret;
        } finally { $this->freeResult($result ?? false); }
    }

    /**
     * return the first column of every row [row1.col1, row2.col1, ], $default on not found
     *
     * @param string|mysqli_stmt  $query
     * @param array $parameters
     * @param array $default
     * @return array [row1.col1, row2.col1, ] the first column of every row , $default on not found
     * @throws mysqli_sql_exception
     * @throws \Error when $query does not return a result set (INSERT/UPDATE/DELETE/DDL), use query()
     */
    public function vector(string|mysqli_stmt $query, array $parameters = [], array $default =[]): array {
        $this->lastErrorNumber = 0;
        if(empty($query))
            return $default;
        try {
            $result = $this->runSql($query, $parameters);
            for($ret = []; $tmp = $result->fetch_array(MYSQLI_NUM);)
                $ret[] = $tmp[0];
            return empty($ret) ? $default : $ret;
        } finally { $this->freeResult($result ?? false); }
    }

    /**
     * Returns mysqli_result without freeing it. Caller is responsible for cleanup.
     *
     * @param string|mysqli_stmt $query
     * @param array $parameters
     * @return mysqli_result|bool
     * @throws mysqli_sql_exception
     */
    public function result(string|mysqli_stmt $query, array $parameters = []): mysqli_result|bool {
        $this->lastErrorNumber = 0;
        if(empty($query))
            return $this->runSql("SELECT /*" . __METHOD__ . "*/ NULL FROM DUAL LIMIT 0");
        return $this->runSql($query, $parameters);
    }

    /**
     * Runs the queries in one transaction. On a deadlock, a lock wait timeout or a lost connection the
     * transaction is rolled back and restarted from the first query, after a short pause. Any other error
     * is thrown at once.
     *
     * If it throws and isCommitOutcomeUnknown() is true, the transaction was NOT retried and may have been committed.
     * Transaction support is only offered through begin()/commit()/rollback() and this method: a raw
     * query("START TRANSACTION") is outside the contract (COMMIT could be rerun on a fresh connection).
     *
     * getLastErrorNumber() contract, DO NOT "simplify" (rollback() runs through runSql, which resets it to 0):
     *  - success: 0, even when earlier attempts failed and were retried; those errors live only in getErrorLog().
     *    Every attempt starts clean: the reset at the top and in begin() are intentional.
     *  - failure: the code of the final mysqli_sql_exception, assigned again right before the throw because the
     *    ROLLBACK that preceded it wiped it. Removing that assignment makes the failure report 0.
     *  - a non mysqli_sql_exception Throwable is rethrown as is and leaves 0; do not read it then.
     *
     * @param array $queries each item: a SQL string, a mysqli_stmt, or ['query' => string, 'parameters' => array]
     * @param string|int $comment
     * @param bool $consistentSnapshot
     * @param bool|null $readOnly false: READ WRITE (default), true: READ ONLY, null: no clause, the session default applies
     * @return void
     * @throws \Random\RandomException if random_int() finds no entropy for the retry pause
     * @throws \Throwable any non mysqli_sql_exception raised by a query is rethrown after ROLLBACK, getLastErrorNumber() is 0
     * @throws mysqli_sql_exception when it fails, getLastErrorNumber() holds the code.
     *   Code 2006 or 2013 with the transaction not retried means the connection was lost while COMMIT ran:
     *   the server may or may not have committed, a caller that cares must check before running it again.
     */
    public function transaction(array $queries, string|int $comment = '', bool $consistentSnapshot = false, ?bool $readOnly = false):void {
        $this->lastErrorNumber = 0;
        $this->commitOutcomeUnknown = false;
        $attempts = 0;
        /** @var mysqli_sql_exception|null $lastError */
        $lastError = null;
        while(++$attempts <= $this->retries) {
            $committing = false;
            try {
                $this->begin($comment, $consistentSnapshot, $readOnly);
                foreach($queries as $query)
                    if(is_array($query))
                        $this->query($query["query"], $query["parameters"] ?? []);
                    else
                        $this->query($query);
                $committing = true;
                $this->commit($comment);
                $this->lastErrorNumber = 0;
                return;
            } catch(Throwable $e) {
                try { $this->rollback($comment); } catch(mysqli_sql_exception) {}
                if(!($e instanceof mysqli_sql_exception))
                    throw $e;
                $lastError = $e;
                if($this->giveUpTransaction($e, $committing))
                    break;
                // A lock wait timeout already waited long enough, the other errors need the competitor
                // to finish or the server to come back. Jitter keeps two deadlocked clients from colliding again.
                if($attempts < $this->retries && $e->getCode() !== self::ERROR_LOCK_WAIT_TIMEOUT)
                    usleep(random_int(10000, 30000) * $attempts);
            }
        }
        $lastError ??= new mysqli_sql_exception("Transaction failed after $attempts attempts");
        // A successful ROLLBACK clears connection errno, but not the failure we report.
        $this->lastErrorNumber = $lastError->getCode();
        throw $lastError;
    }

    /**
     * Decides if a failed transaction must give up or be restarted.
     *
     * @param mysqli_sql_exception $error
     * @param bool $committing true when the error was raised by COMMIT itself
     * @return bool true give up and throw, false rollback done, restart and retry
     */
    protected function giveUpTransaction(mysqli_sql_exception $error, bool $committing = false): bool {
        $code = $error->getCode();
        // The connection dropped while COMMIT ran: the server may have committed before the reply was lost,
        // restarting the transaction could apply it twice.
        if($committing && ($code === self::ERROR_SERVER_GONE || $code === self::ERROR_SERVER_LOST))
            return true;
        return !array_key_exists($code, $this->retryOnErrors);
    }

    /**
     * Start a new transaction
     * Per MySQL behavior, calling begin() while a transaction is open will IMPLICITLY COMMIT the previous transaction and start a new one.
     *
     * @param string|int $comment
     * @param bool $consistentSnapshot
     * @param bool|null $readOnly false: READ WRITE (default), true: READ ONLY, null: no clause, the session default applies
     * @return void
     * @throws mysqli_sql_exception
     */
    public function begin(string|int $comment = '', bool $consistentSnapshot = false, ?bool $readOnly = false): void {
        $result = true;
        $this->commitOutcomeUnknown = false;
        try {
            $modes = [];
            if ($consistentSnapshot)
                $modes[] = "WITH CONSISTENT SNAPSHOT";
            if ($readOnly !== null)
                $modes[] = $readOnly ? "READ ONLY" : "READ WRITE";
            $comment = SqlUtils::commentIt($comment);
            $result = $this->runSql("START TRANSACTION /*$comment*/ " . implode(", ", $modes));
            $this->insideTransaction = true;
        } catch (mysqli_sql_exception $e) {
            $this->insideTransaction = false;
            throw $e;
        } finally {
            $this->freeResult($result);
        }
    }

    /**
     * Commit the current transaction.
     *
     * @param string|int $comment
     * @return void
     * @throws mysqli_sql_exception
     */
    public function commit(string|int $comment = ''): void {
        $result = true;
        $comment = SqlUtils::commentIt($comment);
        $this->commitOutcomeUnknown = false;
        try {
            $result = $this->runSql("COMMIT /*$comment*/");
        } catch(mysqli_sql_exception $e) {
            $this->commitOutcomeUnknown = $e->getCode() === self::ERROR_SERVER_GONE
              || $e->getCode() === self::ERROR_SERVER_LOST;
            throw $e;
        } finally {
            // State reset happens regardless of exception
            $this->insideTransaction = false;
            $this->freeResult($result);
        }
    }

    /**
     * Rollback current transaction.
     *
     * @param string|int $comment
     * @return void
     * @throws mysqli_sql_exception If the rollback fails.
     */
    public function rollback(string|int $comment = ''): void {
        $result = false;
        $comment = SqlUtils::commentIt($comment);
        try {
            $result = $this->runSql("ROLLBACK /*$comment*/");
        } finally {
            $this->insideTransaction = false;
            $this->freeResult($result);
        }
    }

    /**
     * True when the most recent COMMIT failed with 2006/2013: the server may or may not have committed.
     * Describes that COMMIT only. rollback() does not clear it (the rollback ran on a dead connection and proves
     * nothing, and transaction() rolls back before throwing). begin(), commit() and transaction() reset it.
     * The caller must check the database before running the work again.
     *
     * @pure
     * @return bool
     */
    public function isCommitOutcomeUnknown(): bool {
        return $this->commitOutcomeUnknown;
    }

    /**
     * Return the last reported SQL error code, or 0 after a successful operation.
     *
     * @pure
     * @return int
     */
    public function getLastErrorNumber(): int {
        return $this->lastErrorNumber;
    }

    /**
     * Checks if the last error was a failure to establish the connection: refused, unknown host,
     * bad credentials, unknown database, too many connections.
     * 2006 and 2013 (connection lost while running) are NOT included, they are retried by this class.
     * @pure
     * @return bool True if the last error was a connect error
     */
    public function is_last_error_connect(): bool {
        return in_array($this->lastErrorNumber, [
          SqlExecutor::ERROR_TOO_MANY_CONNECTIONS,
          SqlExecutor::ERROR_DB_ACCESS_DENIED,
          SqlExecutor::ERROR_ACCESS_DENIED,
          SqlExecutor::ERROR_UNKNOWN_DATABASE,
          SqlExecutor::ERROR_HOST_NOT_ALLOWED,
          SqlExecutor::ERROR_CONNECT_FAILED,
          SqlExecutor::ERROR_CONN_HOST_ERROR,
          SqlExecutor::ERROR_UNKNOWN_HOST
        ], true);
    }

    /**
     * What the server is and its version, asked once per connection (SELECT VERSION()).
     *
     * @return array{type: string, version: string, major: int, minor: int, patch: int, raw: string}
     *   type is 'mysql' or 'mariadb', version is "major.minor.patch" (8.0.36, 10.11.14), raw is what the server said
     * @throws mysqli_sql_exception
     */
    public function serverInfo(): array {
        if($this->serverInfo !== null) {
            return $this->serverInfo;
        }
        $row = $this->row('SELECT VERSION() AS version, @@version_comment AS comment');
        return $this->serverInfo = SqlUtils::parseServerVersion(
            (string)($row['version'] ?? ''),
            (string)($row['comment'] ?? '')
        );
    }

    /** @return string 'mysql' or 'mariadb' */
    public function serverType(): string {
        return $this->serverInfo()['type'];
    }

    /** @return string "major.minor.patch" of the server, e.g. 8.0.36 or 10.11.14 */
    public function serverVersion(): string {
        return $this->serverInfo()['version'];
    }

    /**
     * SqlUtils::utf8CharsetAndCollation() for this server, resolved once per connection.
     * new QueryBuilder($sql->serverDefaults()['useNewOnDuplicate'])
     *
     * @return array{charset: string, collation: string, date_default: ?string, datetime_default: ?string, useNewOnDuplicate: bool}
     * @throws mysqli_sql_exception
     */
    public function serverDefaults(): array {
        return $this->serverDefaults ??= SqlUtils::utf8CharsetAndCollation($this->serverInfo());
    }

    public function collationAiCi(): string {
        return $this->serverDefaults()['collation'];
    }

    /**
     * Checks if the last error was a "table not found" error
     * This includes ERROR_TABLE_NOT_FOUND, ERROR_NO_SUCH_TABLE, and ERROR_UNKNOWN_TABLE
     * @pure
     * @return bool True if the last error was a table not found error
     */
    public function is_last_error_table_not_found(): bool {
        return in_array($this->lastErrorNumber, [
          SqlExecutor::ERROR_TABLE_NOT_FOUND,
          SqlExecutor::ERROR_NO_SUCH_TABLE,
          SqlExecutor::ERROR_UNKNOWN_TABLE
        ], true);
    }

    /**
     * Checks if the last error was a duplicate/unique key violation
     * This includes both unique key and primary key violations
     * @pure
     * @return bool True if the last error was a duplicate key error
     */
    public function is_last_error_duplicate_key(): bool {


        return in_array($this->lastErrorNumber, [
          SqlExecutor::ERROR_UNIQUE_VIOLATION,
          SqlExecutor::ERROR_PRIMARY_KEY_VIOLATION
        ], true);
    }

    /**
     * Checks if the last error was a foreign key violation
     * This checks for invalid foreign key references
     * @pure
     * @return bool True if the last error was a foreign key violation
     */
    public function is_last_error_invalid_foreign_key(): bool {


        return in_array($this->lastErrorNumber, [
          SqlExecutor::ERROR_FOREIGN_KEY_VIOLATION,
          SqlExecutor::ERROR_FOREIGN_KEY_PARENT_NOT_FOUND
        ], true);
    }

    /**
     * Checks if the last error was due to existing child records
     * This occurs when trying to delete a parent record that has child records
     * @pure
     * @return bool True if the last error was due to existing child records
     */
    public function is_last_error_child_records_exist(): bool {


        return $this->lastErrorNumber === SqlExecutor::ERROR_FOREIGN_KEY_CHILD_EXISTS;
    }
    
    /**
     * Checks if the last error was related to a non-existent column
     * This includes unknown column and incorrect column name errors
     * @pure
     * @return bool True if the last error was a column not found error
     */
    public function is_last_error_column_not_found(): bool {


        return in_array($this->lastErrorNumber, [
          SqlExecutor::ERROR_UNKNOWN_COLUMN,
          SqlExecutor::ERROR_BAD_FIELD,
          SqlExecutor::ERROR_WRONG_FIELD_SPEC
        ], true);
    }

    /**
     * @return array
     * @pure
     */
    public function getLog(): array {return $this->log;}

    /**
     * @return array
     * @pure
     */
    public function getErrorLog(): array {return $this->logError;}

    /**
     * Closes the current connection $this->insideTransaction;
     */
    public function closeConnection(): void {
        if($this->mysqli instanceof mysqli) {
            try {
                if($this->insideTransaction) {
                    try {
                        $this->logErrorAdd(
                          0,
                          "Unclosed transaction detected during cleanup",
                          "",
                          [],
                          0
                        );
                        $this->mysqli->rollback();
                    } catch (mysqli_sql_exception $e) {
                        $this->logErrorAdd(
                          $e->getCode(),
                          "Rollback failed during cleanup: " . $e->getMessage(),
                          "",
                          [],
                          0
                        );
                    }
                }
                $this->mysqli->close();
            } catch (mysqli_sql_exception $e) {
                $this->logErrorAdd(
                  $e->getCode(),
                  "Error during connection close: " . $e->getMessage(),
                  "",
                  [],
                  0
                );
            } finally {
                $this->mysqli = null;
                $this->insideTransaction = false;
            }
        }
    }

    /**
     * @param string|mysqli_stmt $query
     * @param array $parameters
     * @return bool|mysqli_result
     * @throws mysqli_sql_exception
     * @throws \Exception
     */
    protected function runSql(string|mysqli_stmt $query, array $parameters = []):bool|mysqli_result {
        $this->lastErrorNumber = 0;
        try {
            $result = $this->executeSql($query, $parameters);
            $this->lastErrorNumber = $result === false ? ($this->mysqli->errno ?? 0) : 0;
            return $result;
        } catch(mysqli_sql_exception $error) {
            $this->lastErrorNumber = $error->getCode();
            throw $error;
        }
    }

    /** Execute SQL with retries; runSql owns the final reported error state.
     * @throws \Exception
     * @throws \mysqli_sql_exception
     */
    protected function executeSql(string|mysqli_stmt $query, array $parameters = []):bool|mysqli_result {
        if(empty($this->mysqli))
            $this->connect();
        $this->logAdd($query, $parameters);
        /** @var mysqli_sql_exception $lastError */
        $lastError = null;
        $attempts = 0;
        while(++$attempts <= $this->retries) {
            $lastError = null;
            try {
                if(is_string($query)) {
                    if(empty($parameters))
                        return $this->mysqli->query($query);
                    return $this->mysqli->execute_query($query, $parameters);
                }
                $query->execute();
                $result = $query->get_result();
                $query->store_result();
                return $result;
            } catch(mysqli_sql_exception $error) {
                $this->lastErrorNumber = $error->getCode();
                $this->logErrorAdd($error->getCode(), $error->getMessage(), $query, $parameters, $attempts);
                if(!$this->retryQuery($error->getCode()))
                    throw $error;
                /** @var mysqli_sql_exception $lastError */
                $lastError = $error;
                usleep($this->retrySleep);
            }
        }
        throw $lastError === null ? new mysqli_sql_exception("Unknown Error") : $lastError;
    }

    protected function freeResult(mysqli_result|bool $result): void {
        try {
            if($result instanceof mysqli_result)
                $result->free();
        }catch(mysqli_sql_exception $error) {
            $this->logErrorAdd($error->getCode(), $error->getMessage(), "", [], 0);
        } catch(Throwable) {}
    }

    /**
     * @param int $errorNumber
     * @return bool
     * @throws \Exception
     */
    protected function retryQuery(int $errorNumber):bool {
        if($this->insideTransaction)
            return false;
        if(array_key_exists($errorNumber, $this->reconnectOnErrors))
            $this->connect();
        return array_key_exists($errorNumber, $this->retryOnErrors);
    }

    protected function logAdd($query, $parameters =[]):void {
        if(count($this->log) > $this->maxLogEntries)
            return;
        $logEntry = is_string($query) ? $query : $this->lastPreparedQuery;
        if(!empty($parameters) && is_array($parameters))
            $logEntry .= " -- (" . implode(", ", $parameters) . ")";
        $this->log[] = $logEntry;
    }

    protected function logErrorAdd(int $errorNumber, string $errorMessage, string|mysqli_stmt $query, array $parameters, $attempt):void {
        if(count($this->logError) > $this->maxLogEntries)
            return;
        if($query instanceof mysqli_stmt)
            $template = "Error $errorNumber from mysqli_stmt";
        else
            $template = SqlUtils::createQueryTemplate($query);
        $hash = hash('xxh3', $template);
        if(array_key_exists($hash, $this->logError))
            return;

        $this->logError[$hash] = [
          "error" => $errorNumber,
          "error_message" => $errorMessage,
          "query" => $query,
          "parameters" => $parameters,
          "attempt" => $attempt,
          "template" => $template,
          "stack_trace" => $this->callerFrames(),
        ];
    }

    /**
     * @return array the stack frames from the caller of this class on, so file and line point
     *   to the code that asked for the query, not to this file
     */
    protected function callerFrames(): array {
        $frames = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 11);
        foreach($frames as $index => $frame)
            if(($frame['file'] ?? '') !== __FILE__)
                return array_slice($frames, $index);
        return $frames;
    }

}
