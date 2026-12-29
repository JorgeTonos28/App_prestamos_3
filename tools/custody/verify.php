<?php

// Offline, read-only verification of an isolated restored clone. Never use on the source.
declare(strict_types=1);

ini_set('display_errors', '0');
ini_set('log_errors', '0');
require __DIR__.'/isolated.php';

function fail(): never
{
    $trace = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 2);
    throw new RuntimeException('check '.($trace[0]['line'] ?? 0));
}
function identifier(string $name): string
{
    if (!preg_match('/\A[a-zA-Z0-9_]+\z/D', $name)) fail();
    return '`'.$name.'`';
}
function minor(string $value, int $scale): int
{
    if ($scale < 0 || $scale > 8 || !preg_match('/\A(-?)(\d+)(?:\.(\d+))?\z/D', $value, $m)) fail();
    $fraction = $m[3] ?? '';
    if (strlen($fraction) > $scale) fail();
    $digits = ltrim($m[2].str_pad($fraction, $scale, '0'), '0') ?: '0';
    $max = (string) PHP_INT_MAX;
    if (strlen($digits) > strlen($max) || (strlen($digits) === strlen($max) && strcmp($digits, $max) > 0)) fail();
    return ($m[1] === '-' ? -1 : 1) * (int) $digits;
}
function addExact(int $a, int $b): int
{
    $sum = $a + $b;
    if (!is_int($sum)) fail();
    return $sum;
}

try {
    if (count($argv) < 3 || count($argv) > 4) fail();
    [$config, $root, $db, $driver] = isolatedConnection($argv[1], true);
    $key = file_get_contents(privateFile($config['key_file']));
    if ($key === false || strlen($key) < 32) fail();
    $db->beginTransaction();
    $output = $argv[2];
    if (realpath(dirname($output)) !== $root || file_exists($output) || is_link($output)) fail();
    $baseline = isset($argv[3]) ? json_decode(file_get_contents(privateFile($argv[3])), true, flags: JSON_THROW_ON_ERROR) : null;
    $tables = ['users', 'clients', 'loans', 'payments', 'loan_ledger_entries', 'loan_refinances', 'loan_adjustments', 'sms_notifications'];
    // SQLite synthetic fixtures use NUMERIC without a declared scale. MariaDB must expose DECIMAL(p,s).
    $syntheticScales = [
        'loans' => array_fill_keys(['monthly_rate', 'installment_amount', 'principal_initial', 'principal_outstanding',
            'interest_accrued', 'fees_accrued', 'balance_total', 'late_fee_daily_amount', 'legal_fee_amount', 'legal_entry_fee_amount'], 2),
        'payments' => array_fill_keys(['amount', 'applied_principal', 'applied_interest', 'applied_fees'], 2),
        'loan_ledger_entries' => array_fill_keys(['amount', 'principal_delta', 'interest_delta', 'fees_delta', 'balance_after'], 2),
        'loan_refinances' => ['payoff_amount' => 2],
        'sms_notifications' => ['credits_used' => 4, 'estimated_cost' => 4],
    ];
    $result = [];
    foreach ($tables as $table) {
        $quoted = identifier($table);
        if ($driver === 'mysql') {
            $columns = [];
            foreach ($db->query("SHOW COLUMNS FROM $quoted") as $column) $columns[$column['Field']] = strtolower($column['Type']);
            $primary = $db->query("SHOW KEYS FROM $quoted WHERE Key_name = 'PRIMARY'")->fetchAll(PDO::FETCH_ASSOC);
            if (count($primary) !== 1 || $primary[0]['Column_name'] !== 'id') fail();
        } else {
            $columns = []; $primary = [];
            foreach ($db->query("PRAGMA table_info($quoted)") as $column) {
                $columns[$column['name']] = strtolower($column['type']);
                if ($column['pk']) $primary[] = $column['name'];
            }
            if ($primary !== ['id']) fail();
        }
        $projection = $baseline[$table]['columns'] ?? ($table === 'users' ? ['id' => $columns['id'] ?? ''] : array_diff_key($columns, ['tenant_id' => true]));
        if (!$projection || !isset($projection['id'])) fail();
        $select = []; $scales = [];
        foreach ($projection as $name => $type) {
            if (!isset($columns[$name]) || $columns[$name] !== $type) fail();
            $quotedColumn = identifier($name);
            $scale = null;
            if (preg_match('/\A(?:decimal|numeric)\(\d+,\s*(\d+)\)/i', $type, $m)) $scale = (int) $m[1];
            elseif ($driver === 'sqlite' && $type === 'numeric') $scale = $syntheticScales[$table][$name] ?? null;
            if ($scale !== null) {
                $scales[$name] = $scale;
                $select[] = 'CAST('.$quotedColumn.' AS '.($driver === 'mysql' ? 'CHAR' : 'TEXT').') AS '.$quotedColumn;
            } else $select[] = $quotedColumn;
        }
        $hash = hash_init('sha256', HASH_HMAC, $key); $count = 0; $totals = [];
        $sql = 'SELECT '.implode(', ', $select)." FROM $quoted ORDER BY `id`";
        foreach ($db->query($sql) as $row) {
            $canonical = [];
            foreach ($projection as $name => $type) {
                $value = $row[$name];
                if (is_float($value)) fail();
                if ($value !== null && isset($scales[$name])) {
                    $value = minor((string) $value, $scales[$name]);
                    $loan = $table === 'loans' ? $row['id'] : ($row['loan_id'] ?? $row['old_loan_id'] ?? null);
                    if ($loan !== null) {
                        $tag = hash_hmac('sha256', (string) $loan, $key);
                        $totals[$tag][$name] = addExact($totals[$tag][$name] ?? 0, $value);
                    }
                } elseif ($value !== null) $value = (string) $value;
                $canonical[$name] = $value;
            }
            $bytes = serialize($canonical);
            hash_update($hash, strlen($bytes).':'.$bytes); $count++;
        }
        ksort($totals);
        $result[$table] = ['columns' => $projection, 'count' => $count, 'rows_hmac' => hash_final($hash),
            'loan_totals_hmac' => hash_hmac('sha256', serialize($totals), $key)];
    }
    $db->rollBack();
    $stream = fopen($output, 'xb');
    if (!$stream) fail();
    chmod($output, 0600);
    $json = json_encode($result, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT).PHP_EOL;
    if (fwrite($stream, $json) !== strlen($json)) fail();
    fclose($stream);
    if ($baseline !== null && $result !== $baseline) fail();
    echo "Isolated verification complete.\n";
} catch (Throwable $error) {
    $check = $error instanceof RuntimeException && preg_match('/\Acheck \d+\z/D', $error->getMessage())
        ? $error->getMessage() : 'line '.$error->getLine();
    fwrite(STDERR, 'Isolated verification failed at '.$check."; details withheld.\n");
    exit(1);
}
