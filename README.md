# Sqler - PHP Database Access Library

- A php sql builder, database & query metadata, auditor, helpers and mysqli wrapper.
- A powerful, feature-rich PHP database access layer built on MySQLi, providing intelligent query building, comprehensive error handling, database metadata introspection, and complete audit trail functionality.

## Key Features

- **🔄 Intelligent Error Recovery** - Automatic retry on deadlocks, timeouts, and connection issues
- **🛡️ Robust Error Handling** - Comprehensive exception handling with specific error type detection
- **📊 Multiple Result Formats** - Get data in the shape you need: single values, rows, arrays, key-value pairs
- **🔍 Database Introspection** - Complete metadata access for tables, columns, relationships
- **📝 Audit Trail System** - Full change tracking with diff analysis and user attribution
- **⚡ Smart Query Building** - Parameterized queries with MySQL function recognition
- **🔒 Transaction Management** - Nested transaction support with automatic cleanup
- **📋 Query & Error Logging** - Comprehensive logging for debugging and monitoring

## AI Assistant Documentation

**For AI assistants and comprehensive API reference**: See [Sqler_AI_DOCUMENTATION.md](Sqler_AI_DOCUMENTATION.md) - This contains detailed method signatures, return types, usage patterns, and examples specifically formatted for AI assistance.

## Installation & Quick Start

### Requirements
- PHP 8.2+
- MySQLi extension
- MySQL 5.7+ / MariaDB 10.2+

### Installation via Composer
```bash
composer require ocallit/sqler
```

### Basic Usage

```php
use Ocallit\Sqler\SqlExecutor;
use Ocallit\Sqler\QueryBuilder;
use Ocallit\Sqler\DatabaseMetadata;
use Ocallit\Sqler\Historian;

// Initialize database connection
$sql = new SqlExecutor([
    'hostname' => 'localhost',
    'username' => 'user',
    'password' => 'password',
    'database' => 'mydb'
]);

// Execute queries in different result formats
$userCount = $sql->firstValue("SELECT COUNT(*) FROM users WHERE active = ?", [1]);
$user = $sql->row("SELECT * FROM users WHERE id = ?", [123]);
$users = $sql->array("SELECT * FROM users WHERE department = ?", ['IT']);
$usersByDept = $sql->arrayKeyed("SELECT * FROM users", 'department');

// Build queries safely
$qb = new QueryBuilder();
$insert = $qb->insert('users', [
    'name' => 'John Doe',
    'email' => 'john@example.com',
    'created_at' => 'NOW()',  // MySQL functions recognized
    'active' => 1
], true); // Enable ON DUPLICATE KEY UPDATE

$sql->query($insert['query'], $insert['parameters']);
```

## Core Components

### SqlExecutor - Database Query Engine
The heart of the library, providing multiple ways to execute and retrieve data:

```php
// Different result shapes for different needs
$count = $sql->firstValue("SELECT COUNT(*) FROM orders");           // Single value
$order = $sql->row("SELECT * FROM orders WHERE id = ?", [123]);    // Single row
$orders = $sql->array("SELECT * FROM orders WHERE status = ?", ['pending']); // All rows
$ordersByStatus = $sql->arrayKeyed("SELECT * FROM orders", 'status'); // Keyed by column
$statusList = $sql->vector("SELECT DISTINCT status FROM orders");    // Single column values
$statusCounts = $sql->keyValue("SELECT status, COUNT(*) FROM orders GROUP BY status"); // Key-value pairs
```

**Which server is it (MySQL or MariaDB) and which collation to use:**
```php
$sql->serverType();     // 'mysql' or 'mariadb'
$sql->serverVersion();  // '8.0.36', '10.11.14' (version_compare() friendly)
$sql->serverInfo();     // ['type' => 'mariadb', 'version' => '10.11.14', 'major' => 10, 'minor' => 11, 'patch' => 14, 'raw' => '10.11.14-MariaDB-0ubuntu0.24.04.1']
$sql->collationAiCi();  // utf8mb4 collation that ignores accents and case: utf8mb4_0900_ai_ci on MySQL 8, utf8mb4_uca1400_ai_ci on MariaDB 10.10+, utf8mb4_unicode_520_ci or utf8mb4_unicode_ci on older ones
$sql->serverDefaults(); // ['charset' => ..., 'collation' => ..., 'date_default' => ..., 'datetime_default' => ..., 'useNewOnDuplicate' => bool]
$qb = new QueryBuilder($sql->serverDefaults()['useNewOnDuplicate']); // ON DUPLICATE KEY UPDATE syntax the server understands
$sql->query("CREATE TABLE t (...) DEFAULT CHARSET=utf8mb4 COLLATE=" . $sql->collationAiCi());
```
The server is asked once per connection, the rest is resolved from its version and cached.


**Error Handling with Smart Recovery:**
```php
try {
    $sql->query("UPDATE inventory SET quantity = quantity - ? WHERE product_id = ?", [5, 123]);
} catch (Exception $e) {
    if ($sql->is_last_error_duplicate_key()) {
        // Handle unique constraint violation
    } elseif ($sql->is_last_error_table_not_found()) {
        // Handle missing table
    }
    // Other specific error checks available
}
```

### QueryBuilder - Safe Query Construction
Build parameterized queries with automatic escaping and MySQL function recognition:

```php
$qb = new QueryBuilder();

// INSERT with ON DUPLICATE KEY UPDATE
$insert = $qb->insert('products', [
    'name' => 'Widget',
    'price' => 29.99,
    'updated_at' => 'NOW()',
    'stock' => 100
], true, ['created_at']); // Update on duplicate, but don't touch created_at

// UPDATE with WHERE conditions
$update = $qb->update('products', 
    ['price' => 34.99, 'updated_at' => 'NOW()'],
    ['category' => 'electronics', 'active' => 1]
);

// Complex WHERE clauses
$where = $qb->where([
    'category' => ['electronics', 'gadgets'],  // IN clause
    'price' => 50,                             // Exact match
    'created_date' => 'CURDATE()',             // MySQL function
    'active' => 1
], 'AND');

$sql->query($update['query'], $update['parameters']);
```

### DatabaseMetadata - Schema Introspection
Get complete information about your database structure:

```php
// Initialize once
DatabaseMetadata::initialize($sql);
$meta = DatabaseMetadata::getInstance();

// Get table structure
$userColumns = $meta->table('users');
foreach ($userColumns as $column) {
    echo "{$column['Field']} - {$column['Type']} - {$column['Key']}\n";
}

// Get relationships
$primaryKeys = $meta->primaryKeys();
$foreignKeys = $meta->getForeignKeys('orders');
$allRelationships = $meta->foreignKeysAll();

// Analyze query results
$queryMeta = $meta->query("SELECT u.name, o.total FROM users u JOIN orders o ON u.id = o.user_id");
// Returns detailed info about each column including source table and type
```

### Historian - Complete Audit Trail
Track all changes with automatic diff analysis:

```php
$historian = new Historian($sql, 'users', ['id']); // Track 'users' table, primary key is 'id'

// Track an INSERT
$sql->query("INSERT INTO users (name, email) VALUES (?, ?)", ['Alice', 'alice@example.com']);
$newUser = $sql->row("SELECT * FROM users WHERE id = ?", [$sql->last_insert_id()]);
$historian->register('insert', ['id' => $newUser['id']], $newUser, 'admin', 'New user registration');

// Track an UPDATE
$sql->query("UPDATE users SET email = ? WHERE id = ?", ['alice.smith@example.com', 123]);
$updatedUser = $sql->row("SELECT * FROM users WHERE id = ?", [123]);
$historian->register('update', ['id' => 123], $updatedUser, 'admin', 'Email change request');

// Track a DELETE
$userToDelete = $sql->row("SELECT * FROM users WHERE id = ?", [123]);
$sql->query("DELETE FROM users WHERE id = ?", [123]);
$historian->register('delete', ['id' => 123], $userToDelete, 'admin', 'Account deactivation');

// Get change history with automatic diff analysis
$changes = $historian->getChanges(['id' => 123]);
foreach ($changes as $change) {
    echo "Action: {$change['action']} by {$change['user_nick']} on {$change['date']}\n";
    foreach ($change['diff'] as $field => $diff) {
        echo "  {$field}: '{$diff['before']}' → '{$diff['after']}'\n";
    }
}

// Every version of the record that changed (oldest first, keyed by history_id)
$records = $historian->getChangedRecords(['id' => 123]);

// Which history rows added, modified or deleted each field:
// ['email' => ['added' => [1], 'modified' => [5, 9], 'deleted' => []], ...]
$fields = $historian->getFieldChanges($records);

// Restrict to some fields (they count even if they are in the ignored fields)
$records = $historian->getChangedRecords(['id' => 123], ['email']);
$fields  = $historian->getFieldChanges($records, ['email']);

// Parent/child (invoice + items, keyed by the line's pk): paths reach the lines' fields
$fields = $historian->getFieldChanges($records, ['items.price']);

// Control how the HTML table is built (nothing is escaped); 'child' lists the line's fields in order
echo $historian->changesAsHTML($changes, [
    'items' => ['label' => 'Lines', 'child' => ['quantity' => [], 'product' => [], 'price' => []]],
]);
```

## Advanced Features

### Transaction Management
```php
// Automatic transaction with retry
$sql->transaction([
    "UPDATE accounts SET balance = balance - 100 WHERE id = 1",
    "UPDATE accounts SET balance = balance + 100 WHERE id = 2",
    "INSERT INTO transactions (from_account, to_account, amount) VALUES (1, 2, 100)"
], 'Money transfer');

// Manual transaction control
$sql->begin('Complex operation');
try {
    $sql->query("UPDATE inventory SET quantity = quantity - ? WHERE id = ?", [5, 123]);
    $sql->query("INSERT INTO orders (product_id, quantity) VALUES (?, ?)", [123, 5]);
    $sql->commit('Complex operation');
} catch (Exception $e) {
    $sql->rollback('Complex operation');
    throw $e;
}
```

### Error Recovery & Logging
```php
// The library automatically retries on:
// - Deadlocks (1213)
// - Lock wait timeouts (1205) 
// - Row locked on FOR UPDATE NOWAIT (3572, MySQL 8+)
// - Connection lost errors (2006, 2013)
// - Other transient errors

// Access logs for debugging
$queryLog = $sql->getLog();        // All executed queries
$errorLog = $sql->getErrorLog();   // All errors with retry attempts

// Specific error type checking
if ($sql->is_last_error_invalid_foreign_key()) {
    echo "Referenced record doesn't exist";
} elseif ($sql->is_last_error_child_records_exist()) {
    echo "Cannot delete: child records exist";
}
```

## Configuration Options

### SqlExecutor Configuration
```php
$sql = new SqlExecutor(
    connect: [
        'hostname' => 'localhost',
        'username' => 'user', 
        'password' => 'pass',
        'database' => 'mydb',
        'port' => 3306,
        'socket' => null,
        'flags' => 0
    ],
    connect_options: [
        MYSQLI_INIT_COMMAND => 'SET AUTOCOMMIT = 1',
        MYSQLI_OPT_CONNECT_TIMEOUT => 10
    ],
    charset: '',   // '' (default): the best utf8 the server has
    collation: ''  // '' (default): the best accent and case insensitive collation the server has
);
```

### QueryBuilder Options
```php
$qb = new QueryBuilder(
    useNewOnDuplicate: true  // Use MySQL 8.0.19+ syntax for ON DUPLICATE KEY UPDATE
);
```

## Best Practices

1. **Always use parameterized queries** - The library handles this automatically
2. **Initialize DatabaseMetadata once** at application startup
3. **Use appropriate result methods** based on expected data shape
4. **Implement proper error handling** with specific error type checking
5. **Close connections properly** in finally blocks
6. **Use transactions for multi-query operations**
7. **Leverage audit trails** for compliance and debugging

## Error Handling Reference

The library provides specific error detection methods:

- `is_last_error_table_not_found()` - Missing tables
- `is_last_error_duplicate_key()` - Unique constraint violations
- `is_last_error_invalid_foreign_key()` - Invalid foreign key references
- `is_last_error_child_records_exist()` - Cannot delete parent with children
- `is_last_error_column_not_found()` - Invalid column names

### Recommended catch shape

Every database, connect and option failure is a `mysqli_sql_exception`.
Assumes PHP 8.3+ with `MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT` (the PHP default).


```php
try {
    $sql->query($query, $params);
} catch (mysqli_sql_exception $e) {
    // Check right away: the next call resets getLastErrorNumber(). $e->getCode() is the same code.
    if ($sql->isCommitOutcomeUnknown()) {
        // error during commit: it may or may not have been committed, check the database before re-running
    } elseif ($sql->is_last_error_duplicate_key()) {
        // business: already exists
    } elseif ($sql->is_last_error_invalid_foreign_key()) {
        // business: parent row missing
    } elseif ($sql->is_last_error_child_records_exist()) {
        // business: cannot delete, children exist
    } else {
        throw $e; // schema, syntax, connection, deadlock after retries...
    }
}
// \Error, \TypeError and \ValueError are programming bugs: do not catch them,
// let them reach the global handler.
```

Things the caller must know:

- `firstValue()` returns a scalar, and `$default` when no row matches. To tell "no row" from an empty
  or NULL value, pass a `$default` that the column can never hold. If the column is nullable and
  allows every value, use `row()` and test for `[]` instead.
- `firstValue`, `row`, `array`, `arrayKeyed`, `multiKey*`, `keyValue` and `vector` need a statement that
  returns a result set (SELECT). Calling them with INSERT/UPDATE/DELETE/DDL throws `\Error`; use `query()`.
- `query()` returns `true` for DML. An UPDATE matching 0 rows is not an error: check `affected_rows()`.
- `last_insert_id()` is `0` when nothing was inserted. With `ON DUPLICATE KEY UPDATE` it only returns
  the key if you use `id = LAST_INSERT_ID(id)`.
- Code 2006/2013 thrown while `COMMIT` ran means the outcome is unknown: `isCommitOutcomeUnknown()` is true
  and the transaction was not retried. Check the database before running it again. `rollback()` does not clear it.
- Parameters must be a list array (`[1, 'a']`), not named keys, or `\ValueError` is thrown.

## License

MIT License - see LICENSE file for details.

## Contributing

Contributions are welcome! Please ensure:
- PHP 8.2+ compatibility
- Comprehensive error handling
- Unit tests for new features
- Documentation updates

## Support

For issues, feature requests, or questions, please use the GitHub issue tracker.



