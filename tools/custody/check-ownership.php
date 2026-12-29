<?php

// Read-only checks of the migrated isolated clone. No record values are reported.
declare(strict_types=1);
ini_set('display_errors', '0');
ini_set('log_errors', '0');
require __DIR__.'/isolated.php';

try {
    if ($argc !== 2) throw new RuntimeException('guard');
    [$config, , $db, $driver] = isolatedConnection($argv[1], true);
    $db->beginTransaction();
    $count = static fn (string $sql): int => (int) $db->query($sql)->fetchColumn();
    $stmt = $db->prepare('SELECT id FROM tenants WHERE public_id = ?');
    $stmt->execute([$config['tenant_public_id']]);
    $tenant = $stmt->fetchColumn();
    if (!$tenant || $count('SELECT COUNT(*) FROM tenants') !== 1) throw new RuntimeException('tenant');
    $tables = ['clients', 'loans', 'payments', 'loan_ledger_entries', 'loan_refinances', 'loan_adjustments', 'sms_notifications', 'settings'];
    foreach ($tables as $table) {
        $stmt = $db->prepare("SELECT COUNT(*) FROM `$table` WHERE tenant_id IS NULL OR tenant_id <> ?");
        $stmt->execute([$tenant]);
        if ((int) $stmt->fetchColumn() !== 0) throw new RuntimeException('ownership');
    }
    $links = [
        ['loans','client_id','clients'], ['loans','consolidated_into_loan_id','loans'],
        ['payments','loan_id','loans'], ['payments','client_id','clients'],
        ['loan_ledger_entries','loan_id','loans'], ['loan_ledger_entries','payment_id','payments'],
        ['loan_ledger_entries','triggered_by_payment_id','payments'], ['loan_refinances','old_loan_id','loans'],
        ['loan_refinances','new_loan_id','loans'], ['loan_refinances','client_id','clients'],
        ['loan_adjustments','loan_id','loans'], ['sms_notifications','client_id','clients'], ['sms_notifications','loan_id','loans'],
    ];
    foreach ($links as [$child, $field, $parent]) {
        if ($count("SELECT COUNT(*) FROM `$child` c LEFT JOIN `$parent` p ON c.`$field` = p.id WHERE c.`$field` IS NOT NULL AND (p.id IS NULL OR p.tenant_id IS NULL OR c.tenant_id <> p.tenant_id)")) {
            throw new RuntimeException('relation');
        }
    }
    foreach ([['payments','loan_id','client_id'], ['sms_notifications','loan_id','client_id'],
        ['loans','consolidated_into_loan_id','client_id'], ['loan_refinances','old_loan_id','client_id'],
        ['loan_refinances','new_loan_id','client_id']] as [$child, $field, $client]) {
        if ($count("SELECT COUNT(*) FROM `$child` c JOIN loans l ON c.`$field` = l.id WHERE c.`$client` IS NOT NULL AND c.`$client` <> l.client_id")) {
            throw new RuntimeException('client_relation');
        }
    }
    foreach (['payment_id', 'triggered_by_payment_id'] as $field) {
        if ($count("SELECT COUNT(*) FROM loan_ledger_entries e JOIN payments p ON e.`$field` = p.id WHERE e.loan_id <> p.loan_id")) {
            throw new RuntimeException('payment_relation');
        }
    }
    $stmt = $db->prepare("SELECT COUNT(*) FROM tenant_memberships WHERE tenant_id = ? AND user_id = ? AND role = 'owner' AND status = 'active'");
    $stmt->execute([$tenant, $config['legacy_owner_id']]);
    if ((int) $stmt->fetchColumn() !== 1 || $count('SELECT COUNT(*) FROM users WHERE password IS NOT NULL OR remember_token IS NOT NULL OR caona_user_id IS NOT NULL')
        || $count('SELECT COUNT(*) FROM tenant_commercial_accounts')) throw new RuntimeException('identity');
    if ($driver === 'mysql') {
        $keys = $db->query('SELECT TABLE_NAME, CONSTRAINT_NAME, COLUMN_NAME, REFERENCED_TABLE_NAME, REFERENCED_COLUMN_NAME, REFERENCED_TABLE_SCHEMA = DATABASE() AS local_ref FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA = DATABASE() AND REFERENCED_TABLE_NAME IS NOT NULL ORDER BY TABLE_NAME, CONSTRAINT_NAME, ORDINAL_POSITION')->fetchAll(PDO::FETCH_ASSOC);
        $groups = [];
        foreach ($keys as $key) {
            if (!$key['local_ref']) throw new RuntimeException('external_fk');
            foreach (['TABLE_NAME', 'COLUMN_NAME', 'REFERENCED_TABLE_NAME', 'REFERENCED_COLUMN_NAME'] as $field) {
                if (!preg_match('/\A[a-zA-Z0-9_]+\z/D', $key[$field])) throw new RuntimeException('identifier');
            }
            $groups[$key['TABLE_NAME'].'.'.$key['CONSTRAINT_NAME']][] = $key;
        }
        foreach ($groups as $parts) {
            $child = $parts[0]['TABLE_NAME']; $parent = $parts[0]['REFERENCED_TABLE_NAME'];
            $on = $present = [];
            foreach ($parts as $part) {
                $on[] = "c.`{$part['COLUMN_NAME']}` = p.`{$part['REFERENCED_COLUMN_NAME']}`";
                $present[] = "c.`{$part['COLUMN_NAME']}` IS NOT NULL";
            }
            $join = implode(' AND ', $on); $condition = implode(' AND ', $present);
            $reference = $parts[0]['REFERENCED_COLUMN_NAME'];
            if ($count("SELECT COUNT(*) FROM `$child` c LEFT JOIN `$parent` p ON $join WHERE $condition AND p.`$reference` IS NULL")) {
                throw new RuntimeException('foreign_key');
            }
        }
    }
    if ($driver === 'sqlite' && $db->query('PRAGMA foreign_key_check')->fetch()) throw new RuntimeException('foreign_key');
    $db->rollBack();
    echo "Isolated ownership and identity checks passed.\n";
} catch (Throwable $error) {
    fwrite(STDERR, "Isolated ownership checks failed; inspect privately.\n");
    exit(1);
}
