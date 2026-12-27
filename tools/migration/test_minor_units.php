<?php

declare(strict_types=1);
require __DIR__.'/MinorUnits.php';

$checks = 0;
function checkMinor(bool $condition): void
{
    global $checks;
    if (!$condition) throw new RuntimeException('Minor-unit test failed.');
    $checks++;
}
function rejectsMinor(callable $operation, string $exception): void
{
    try { $operation(); } catch (Throwable $e) { checkMinor($e instanceof $exception); return; }
    throw new RuntimeException('Expected rejection.');
}

foreach ([['0', 0], ['0.01', 1], ['-0.01', -1], ['12.3', 1230], ['00012.30', 1230],
    ['999999999999.99', 99999999999999], ['-999999999999.99', -99999999999999]] as [$input, $expected]) {
    checkMinor(MinorUnits::parse($input) === $expected);
}
checkMinor(MinorUnits::parse('0.0125', 4) === 125);
checkMinor(MinorUnits::parse('-1.2500', 4) === -12500);
checkMinor(MinorUnits::sum(MinorUnits::parse('0.10'), MinorUnits::parse('0.20')) === 30);
checkMinor(MinorUnits::sum(100, -99, -1) === 0);
foreach ([null, 1, 0.1, '1.001', '1.000', '1e2', ' 1.00', '+1.00', 'NaN', '1,20'] as $input) {
    rejectsMinor(fn () => MinorUnits::parse($input), InvalidArgumentException::class);
}
rejectsMinor(fn () => MinorUnits::parse('999999999999999999999.00'), OverflowException::class);
rejectsMinor(fn () => MinorUnits::sum(PHP_INT_MAX, 1), OverflowException::class);
rejectsMinor(fn () => MinorUnits::sum(PHP_INT_MIN, -1), OverflowException::class);

// SQLite stores NUMERIC values by affinity. Cast at the database boundary and reject excess scale.
$db = new PDO('sqlite::memory:');
$db->exec('CREATE TABLE amounts (value DECIMAL(14,2))');
$insert = $db->prepare('INSERT INTO amounts VALUES (?)');
foreach (['0.10', '0.20', '999999999999.99', '1.001'] as $value) $insert->execute([$value]);
$rows = $db->query('SELECT CAST(value AS TEXT) FROM amounts ORDER BY rowid')->fetchAll(PDO::FETCH_COLUMN);
checkMinor(MinorUnits::sum(MinorUnits::parse($rows[0]), MinorUnits::parse($rows[1])) === 30);
checkMinor(MinorUnits::parse($rows[2]) === 99999999999999);
rejectsMinor(fn () => MinorUnits::parse($rows[3]), InvalidArgumentException::class);
echo "Minor-unit checks passed: $checks\n";
