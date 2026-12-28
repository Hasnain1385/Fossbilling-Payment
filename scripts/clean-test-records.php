<?php

declare(strict_types=1);

/**
 * PakPay Test Record Cleanup Script (CLI ONLY)
 *
 * Safely inspects and removes selected PakPay test transaction records
 * (and their uploaded receipt files) without touching bank accounts.
 *
 * Dry-run by default: pass --confirm to actually delete.
 *
 * Run interactively (auto menu + preview + confirm):
 *   php scripts/clean-test-records.php --root=/home/nainbaig/web/billing.nexpk.com/public_html
 *
 * Or non-interactively with flags:
 *   php scripts/clean-test-records.php --root=/path/to/fossbilling --list
 *   php scripts/clean-test-records.php --root=/path/to/fossbilling --ids=1,2 --also-core-tx --confirm
 *   php scripts/clean-test-records.php --root=/path/to/fossbilling --invoice=42 --also-core-tx --confirm
 *   php scripts/clean-test-records.php --root=/path/to/fossbilling --trx=TEST123 --confirm
 *   php scripts/clean-test-records.php --root=/path/to/fossbilling --status=declined --confirm
 *   php scripts/clean-test-records.php --root=/path/to/fossbilling --all --also-core-tx --confirm
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("This script can only be run from the command line.\n");
}

$opts = getopt('', [
    'root:',
    'list',
    'ids:',
    'invoice:',
    'trx:',
    'status:',
    'all',
    'also-core-tx',
    'reset-invoice',
    'confirm',
    'help',
]);

if (isset($opts['help'])) {
    echo <<<'TXT'
PakPay Test Record Cleanup Script (CLI ONLY)

Usage:
  Interactive mode (guided menu):
    php scripts/clean-test-records.php [--root=/path/to/fossbilling]

  Flag mode (non-interactive):
    php scripts/clean-test-records.php --root=/path/to/fossbilling [filter] [options]

Filters:
  --list               Show all PakPay transaction records
  --ids=1,2,3          Select specific pakpay_transactions IDs
  --invoice=42         Select all records for an invoice ID
  --trx=REFERENCE      Select records matching exact transaction_id
  --status=STATUS      Select by status (pending_verification|verified|declined|flagged)
  --all                Select ALL records in pakpay_transactions

Options:
  --also-core-tx       Also delete linked rows in FOSSBilling's `transaction` table
  --reset-invoice      Reset affected `pending_verification` invoices back to `unpaid`
  --confirm            Execute deletions (without this flag, runs in safe DRY-RUN mode)
  --help               Show this help text

TXT;
    exit(0);
}

function promptLine(string $label): string
{
    echo $label;
    $line = fgets(STDIN);

    return $line === false ? '' : trim($line);
}

// Auto-detect FOSSBilling root if --root not passed
$root = isset($opts['root']) ? rtrim((string) $opts['root'], '/\\') : '';
if ($root === '') {
    $candidates = [
        getcwd() ?: '',
        dirname(__DIR__),
        dirname(__DIR__, 2),
        '/var/www/fossbilling',
        '/var/www/html',
    ];
    foreach ($candidates as $candidate) {
        if ($candidate !== '' && is_file($candidate . '/config.php')) {
            $root = rtrim($candidate, '/\\');
            break;
        }
    }
}
if ($root === '' || !is_file($root . '/config.php')) {
    $entered = promptLine('Enter FOSSBilling root path (containing config.php): ');
    $root = rtrim($entered, '/\\');
}

$configFile = $root . '/config.php';
if ($root === '' || !is_file($configFile)) {
    fwrite(STDERR, "Error: FOSSBilling config.php not found at {$configFile}\n");
    exit(1);
}

$config = require $configFile;
if (!is_array($config) || !isset($config['db']) || !is_array($config['db'])) {
    fwrite(STDERR, "Error: Invalid database configuration in {$configFile}\n");
    exit(1);
}

$db = $config['db'];
$host = (string) ($db['host'] ?? '127.0.0.1');
$port = isset($db['port']) ? (string) $db['port'] : '3306';
$name = (string) ($db['name'] ?? ($db['dbname'] ?? ''));
$user = (string) ($db['user'] ?? '');
$pass = (string) ($db['password'] ?? '');

if ($name === '') {
    fwrite(STDERR, "Error: Database name is missing in config.php\n");
    exit(1);
}

$dsn = "mysql:host={$host};port={$port};dbname={$name};charset=utf8mb4";
try {
    $pdo = new PDO($dsn, $user, $pass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
} catch (Throwable $e) {
    fwrite(STDERR, 'Database connection failed: ' . $e->getMessage() . "\n");
    exit(1);
}

$dataDir = isset($config['path_data']) && is_string($config['path_data']) && $config['path_data'] !== ''
    ? rtrim($config['path_data'], '/\\')
    : $root . '/data';
$proofsDir = realpath($dataDir . '/pakpay/proofs');

function printRows(array $rows): void
{
    if (empty($rows)) {
        echo "No matching PakPay transaction records found.\n";
        return;
    }

    printf("%-5s %-8s %-22s %-14s %-20s %-18s %-19s %s\n", 'ID', 'INVOICE', 'STATUS', 'AMOUNT', 'TRX ID', 'SENDER', 'CREATED AT', 'PROOF');
    echo str_repeat('-', 120) . "\n";
    foreach ($rows as $r) {
        $amt = ($r['currency'] ?: 'PKR') . ' ' . number_format((float) $r['amount'], 2);
        $proof = !empty($r['proof_image']) ? (string) $r['proof_image'] : '-';
        printf(
            "%-5d %-8d %-22s %-14s %-20s %-18s %-19s %s\n",
            (int) $r['id'],
            (int) $r['invoice_id'],
            substr((string) $r['status'], 0, 22),
            substr($amt, 0, 14),
            substr((string) $r['transaction_id'], 0, 20),
            substr((string) $r['sender_name'], 0, 18),
            substr((string) $r['created_at'], 0, 19),
            $proof
        );
    }
    echo "\nTotal matched: " . count($rows) . "\n";
}

/**
 * Execute cleanup for the selected rows and print a summary.
 *
 * @param array<int, array<string, mixed>> $rows
 */
function runCleanup(PDO $pdo, array $rows, string|false $proofsDir, bool $alsoCoreTx): void
{
    $txIds = array_map(static fn (array $r): int => (int) $r['id'], $rows);
    $coreTxIds = array_values(array_unique(array_filter(array_map(static fn (array $r): int => (int) ($r['fb_transaction_id'] ?? 0), $rows), static fn (int $v): bool => $v > 0)));
    $invoiceIds = array_values(array_unique(array_map(static fn (array $r): int => (int) $r['invoice_id'], $rows)));

    $deletedFiles = 0;
    $deletedCore = 0;
    $resetCount = 0;

    $pdo->beginTransaction();
    try {
        $ph = implode(',', array_fill(0, count($txIds), '?'));
        $delStmt = $pdo->prepare("DELETE FROM `pakpay_transactions` WHERE `id` IN ({$ph})");
        $delStmt->execute($txIds);
        $deletedPakpay = $delStmt->rowCount();

        if ($alsoCoreTx && !empty($coreTxIds)) {
            $cph = implode(',', array_fill(0, count($coreTxIds), '?'));
            $coreStmt = $pdo->prepare("DELETE FROM `transaction` WHERE `id` IN ({$cph})");
            $coreStmt->execute($coreTxIds);
            $deletedCore = $coreStmt->rowCount();
        }

        if (!empty($invoiceIds)) {
            $cntStmt = $pdo->prepare("SELECT COUNT(*) FROM `pakpay_transactions` WHERE `invoice_id` = ? AND `status` IN ('pending_verification', 'pending', 'under_review')");
            $invStmt = $pdo->prepare("UPDATE `invoice` SET `status` = 'unpaid', `updated_at` = ? WHERE `id` = ? AND `status` = 'pending_verification'");
            $now = date('Y-m-d H:i:s');
            foreach ($invoiceIds as $invId) {
                $cntStmt->execute([$invId]);
                $remainingPending = (int) $cntStmt->fetchColumn();
                if ($remainingPending === 0) {
                    $invStmt->execute([$now, $invId]);
                    $resetCount += $invStmt->rowCount();
                }
            }
        }

        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        fwrite(STDERR, 'Cleanup failed (rolled back): ' . $e->getMessage() . "\n");
        return;
    }

    if ($proofsDir !== false && is_dir($proofsDir)) {
        foreach ($rows as $r) {
            $fname = (string) ($r['proof_image'] ?? '');
            if ($fname === '' || str_contains($fname, '..')) {
                continue;
            }
            $clean = basename(str_replace('\\', '/', $fname));
            $candidate = realpath($proofsDir . '/' . $clean);
            if ($candidate !== false && str_starts_with($candidate, $proofsDir . DIRECTORY_SEPARATOR) && is_file($candidate)) {
                if (@unlink($candidate)) {
                    $deletedFiles++;
                }
            }
        }
    }

    echo "\nCleanup complete:\n";
    echo "  - Deleted pakpay_transactions: {$deletedPakpay}\n";
    echo "  - Deleted receipt files:       {$deletedFiles}\n";
    if ($alsoCoreTx) {
        echo "  - Deleted core transactions:   {$deletedCore}\n";
    }
    echo "  - Invoices reset to unpaid:    {$resetCount}\n";
    echo "Note: Already-paid invoices are never auto-reverted; adjust them in FOSSBilling Admin if needed.\n\n";
}

// List mode
if (isset($opts['list'])) {
    $rows = $pdo->query('SELECT * FROM `pakpay_transactions` ORDER BY `id` DESC')->fetchAll();
    printRows($rows);
    exit(0);
}

$hasFilterFlag = isset($opts['ids']) || isset($opts['invoice']) || isset($opts['trx']) || isset($opts['status']) || isset($opts['all']);

// Automatic interactive mode when no filter flag is given
if (!$hasFilterFlag) {
    echo "=== PakPay Test Record Cleanup (Automated Mode) ===\n";
    echo "FOSSBilling root: {$root}\n\n";

    while (true) {
        $allRows = $pdo->query('SELECT * FROM `pakpay_transactions` ORDER BY `id` DESC')->fetchAll();
        printRows($allRows);
        if (empty($allRows)) {
            exit(0);
        }

        echo "\nChoose what to clean:\n";
        echo "  1) Delete selected ID(s) (e.g. 1,2,3)\n";
        echo "  2) Delete by Invoice ID\n";
        echo "  3) Delete by Transaction (TRX) ID\n";
        echo "  4) Delete all Declined records\n";
        echo "  5) Delete all Pending Verification records\n";
        echo "  6) Delete ALL PakPay records (keeps bank accounts)\n";
        echo "  0) Exit\n";

        $choice = promptLine("\nSelection [0-6]: ");
        if ($choice === '' || $choice === '0') {
            echo "Exited without further changes.\n";
            exit(0);
        }

        $selected = [];
        switch ($choice) {
            case '1':
                $rawIds = promptLine('Enter record ID(s) separated by commas: ');
                $ids = array_values(array_unique(array_filter(array_map('intval', explode(',', $rawIds)), static fn (int $v): bool => $v > 0)));
                if (empty($ids)) {
                    echo "No valid IDs entered.\n\n";
                    continue 2;
                }
                $ph = implode(',', array_fill(0, count($ids), '?'));
                $s = $pdo->prepare("SELECT * FROM `pakpay_transactions` WHERE `id` IN ({$ph}) ORDER BY `id` ASC");
                $s->execute($ids);
                $selected = $s->fetchAll();
                break;

            case '2':
                $invId = (int) promptLine('Enter Invoice ID: ');
                if ($invId <= 0) {
                    echo "Invalid Invoice ID.\n\n";
                    continue 2;
                }
                $s = $pdo->prepare('SELECT * FROM `pakpay_transactions` WHERE `invoice_id` = ? ORDER BY `id` ASC');
                $s->execute([$invId]);
                $selected = $s->fetchAll();
                break;

            case '3':
                $trx = promptLine('Enter exact Transaction (TRX) ID: ');
                if ($trx === '') {
                    echo "Empty TRX ID.\n\n";
                    continue 2;
                }
                $s = $pdo->prepare('SELECT * FROM `pakpay_transactions` WHERE `transaction_id` = ? ORDER BY `id` ASC');
                $s->execute([$trx]);
                $selected = $s->fetchAll();
                break;

            case '4':
                $s = $pdo->query("SELECT * FROM `pakpay_transactions` WHERE `status` = 'declined' ORDER BY `id` ASC");
                $selected = $s->fetchAll();
                break;

            case '5':
                $s = $pdo->query("SELECT * FROM `pakpay_transactions` WHERE `status` IN ('pending_verification', 'pending', 'under_review') ORDER BY `id` ASC");
                $selected = $s->fetchAll();
                break;

            case '6':
                $selected = $pdo->query('SELECT * FROM `pakpay_transactions` ORDER BY `id` ASC')->fetchAll();
                break;

            default:
                echo "Invalid option.\n\n";
                continue 2;
        }

        echo "\n--- Preview of records to delete ---\n";
        printRows($selected);
        if (empty($selected)) {
            continue;
        }

        $linkedCore = count(array_filter($selected, static fn (array $r): bool => !empty($r['fb_transaction_id'])));
        $alsoCore = false;
        if ($linkedCore > 0) {
            $ans = strtolower(promptLine("Also delete {$linkedCore} linked row(s) from FOSSBilling `transaction` table? [Y/n]: "));
            $alsoCore = ($ans === '' || $ans === 'y' || $ans === 'yes');
        }

        $confirmWord = promptLine('Type YES to confirm deletion (anything else cancels): ');
        if ($confirmWord !== 'YES') {
            echo "Cancelled.\n\n";
            continue;
        }

        runCleanup($pdo, $selected, $proofsDir, $alsoCore);
    }
}

// Build non-interactive filter
$where = [];
$params = [];

if (isset($opts['ids'])) {
    $ids = array_values(array_unique(array_filter(array_map('intval', explode(',', (string) $opts['ids'])), static fn (int $v): bool => $v > 0)));
    if (empty($ids)) {
        fwrite(STDERR, "Error: --ids must contain positive integers (e.g. --ids=1,2,3)\n");
        exit(1);
    }
    $where[] = '`id` IN (' . implode(',', array_fill(0, count($ids), '?')) . ')';
    array_push($params, ...$ids);
}

if (isset($opts['invoice'])) {
    $invId = (int) $opts['invoice'];
    if ($invId <= 0) {
        fwrite(STDERR, "Error: --invoice must be a positive integer\n");
        exit(1);
    }
    $where[] = '`invoice_id` = ?';
    $params[] = $invId;
}

if (isset($opts['trx'])) {
    $trx = trim((string) $opts['trx']);
    if ($trx === '') {
        fwrite(STDERR, "Error: --trx cannot be empty\n");
        exit(1);
    }
    $where[] = '`transaction_id` = ?';
    $params[] = $trx;
}

if (isset($opts['status'])) {
    $status = strtolower(trim((string) $opts['status']));
    $allowed = ['pending_verification', 'pending', 'under_review', 'verified', 'approved', 'paid', 'declined', 'flagged'];
    if (!in_array($status, $allowed, true)) {
        fwrite(STDERR, "Error: Invalid --status value: {$status}\n");
        exit(1);
    }
    $where[] = '`status` = ?';
    $params[] = $status;
}

$selectAll = isset($opts['all']);
if (!$selectAll && empty($where)) {
    fwrite(STDERR, "Error: Specify at least one filter (--ids, --invoice, --trx, --status, or --all), or use --list.\n");
    exit(1);
}

$sql = 'SELECT * FROM `pakpay_transactions`';
if (!$selectAll) {
    $sql .= ' WHERE ' . implode(' AND ', $where);
}
$sql .= ' ORDER BY `id` ASC';

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$rows = $stmt->fetchAll();

printRows($rows);
if (empty($rows)) {
    exit(0);
}

$confirm = isset($opts['confirm']);
$alsoCoreTx = isset($opts['also-core-tx']);
$resetInvoice = isset($opts['reset-invoice']);

if (!$confirm) {
    echo "\n[DRY-RUN] No records were deleted. Re-run with --confirm to execute.\n";
    if ($alsoCoreTx) {
        $coreCount = count(array_filter($rows, static fn (array $r): bool => !empty($r['fb_transaction_id'])));
        echo "[DRY-RUN] Would also delete {$coreCount} linked row(s) from FOSSBilling `transaction` table.\n";
    }
    if ($resetInvoice) {
        $invIds = array_values(array_unique(array_map(static fn (array $r): int => (int) $r['invoice_id'], $rows)));
        echo '[DRY-RUN] Would reset pending_verification invoice(s) back to unpaid: ' . implode(', ', $invIds) . "\n";
    }
    exit(0);
}

runCleanup($pdo, $rows, $proofsDir, $alsoCoreTx);
