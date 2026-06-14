<?php
require_once __DIR__ . '/includes/session.php';
require_once __DIR__ . '/includes/db.php';          // email DB → db()
require_once __DIR__ . '/includes/parser_shopify.php';
require_once __DIR__ . '/config/database-main.php'; // hlavní DB konstanty

require_login();

header('Content-Type: text/plain; charset=utf-8');
if (ob_get_level()) ob_end_flush();

// ── Připojení k hlavní DB ────────────────────────────────────────

function db_main(): PDO {
    static $pdo = null;
    if ($pdo === null) {
        $dsn = sprintf('mysql:host=%s;dbname=%s;charset=%s', MAIN_DB_HOST, MAIN_DB_NAME, MAIN_DB_CHARSET);
        $pdo = new PDO($dsn, MAIN_DB_USER, MAIN_DB_PASS, [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]);
    }
    return $pdo;
}

function generate_order_number(): string {
    $year = date('Y');
    $stmt = db_main()->prepare("
        SELECT COALESCE(MAX(CAST(SUBSTRING(order_number, 6) AS UNSIGNED)), 0) + 1
        FROM orders WHERE order_number LIKE ?
    ");
    $stmt->execute([$year . '-%']);
    return $year . '-' . str_pad((int)$stmt->fetchColumn(), 4, '0', STR_PAD_LEFT);
}

// Klíčová slova pro detekci typu produktu (zkráceno z import.php v zakazky-admin)
function detect_product_type(string $name): string {
    $name = mb_strtolower($name);
    $map = [
        'crop top'         => 'Crop Top',
        'baby tee'         => 'Baby Tee',
        'kšiltovka'        => 'Kšiltovka',
        'mikina'           => 'Mikina',
        'podložka pod myš' => 'Podložka pod myš',
        'tílko'            => 'Tílko',
        'taška'            => 'Taška',
        'shopper'          => 'Taška',
        'tričko'           => 'Tričko',
        't-shirt'          => 'Tričko',
        'tshirt'           => 'Tričko',
    ];
    foreach ($map as $keyword => $type) {
        if (str_contains($name, $keyword)) return $type;
    }
    return 'Tričko'; // výchozí
}

echo "=== Import ze email_imports → zakázkový systém ===\n";
echo date('Y-m-d H:i:s') . "\n\n";

// ── Načti zparsované emaily které ještě nebyly importovány ──────

$emailDb = db();
$emails  = $emailDb->query("
    SELECT * FROM email_imports
    WHERE source_platform IN ('shopify', 'etsy')
      AND parsing_status = 'parsed'
      AND imported_to_system_at IS NULL
    ORDER BY email_received_at ASC
")->fetchAll();

echo "Ke zpracování: " . count($emails) . " emailů\n\n";

if (empty($emails)) {
    echo "Nic k importu.\n";
    exit(0);
}

// ── Zkontroluj existující source_order_id v hlavní DB ──────────

$existingRows = db_main()->query("
    SELECT source, source_order_id FROM orders WHERE source IN ('shopify', 'etsy')
")->fetchAll();
$existingOrders = [];
foreach ($existingRows as $row) {
    $existingOrders[$row['source'] . ':' . $row['source_order_id']] = true;
}

// ── Připrav SQL ─────────────────────────────────────────────────

$insertOrder = db_main()->prepare("
    INSERT INTO orders (order_number, source, source_order_id, order_date, customer_name, customer_email)
    VALUES (:order_number, :source, :source_order_id, :order_date, :customer_name, :customer_email)
");

$insertItem = db_main()->prepare("
    INSERT INTO order_items (order_id, product_type, design_name, quantity, color, size, raw_variant, status)
    VALUES (:order_id, :product_type, :design_name, :quantity, :color, :size, :raw_variant, 'nova')
");

$markImported = $emailDb->prepare("
    UPDATE email_imports
    SET system_order_id = :order_id, imported_to_system_at = NOW()
    WHERE id = :id
");

$imported = 0;
$skipped  = 0;
$errors   = 0;

foreach ($emails as $email) {
    $parsed      = json_decode($email['parsed_data_json'], true) ?? [];
    $orderNumber = $email['order_number'] ?? null;
    $platform    = $email['source_platform'];

    echo "Email ID {$email['id']} – " . ucfirst($platform) . " #{$orderNumber} ... ";

    if (!$orderNumber) {
        echo "PŘESKOČENO (chybí číslo objednávky)\n";
        $skipped++;
        continue;
    }

    // Deduplikace per platform
    if (isset($existingOrders[$platform . ':' . $orderNumber])) {
        echo "PŘESKOČENO (already exists in system)\n";
        $skipped++;
        continue;
    }

    // Položky (bez prázdných)
    $items = array_filter($parsed['items'] ?? [], fn($i) => !empty($i['product_name']));
    if (empty($items)) {
        echo "PŘESKOČENO (žádné položky)\n";
        $skipped++;
        continue;
    }

    try {
        db_main()->beginTransaction();

        // Vygeneruj číslo zakázky
        $newOrderNumber = generate_order_number();

        // Vlož zakázku
        $insertOrder->execute([
            ':order_number'    => $newOrderNumber,
            ':source'          => $platform,
            ':source_order_id' => $orderNumber,
            ':order_date'      => $email['email_received_at'],
            ':customer_name'   => $email['customer_name'] ?: null,
            ':customer_email'  => null,
        ]);
        $orderId = (int)db_main()->lastInsertId();

        // Vlož položky
        foreach ($items as $item) {
            $productName = $item['product_name'] ?? '';
            $insertItem->execute([
                ':order_id'    => $orderId,
                ':product_type' => detect_product_type($productName),
                ':design_name' => $productName,
                ':quantity'    => (int)($item['quantity'] ?? 1),
                ':color'       => $item['color'] ?? null,
                ':size'        => $item['size'] ?? null,
                ':raw_variant' => mb_substr($item['raw_name'] ?? '', 0, 500),
            ]);
        }

        db_main()->commit();

        // Označ email jako importovaný
        $markImported->execute([':order_id' => $orderId, ':id' => $email['id']]);
        $existingOrders[$platform . ':' . $orderNumber] = true;

        echo "OK → zakázka $newOrderNumber (ID $orderId), " . count(array_values($items)) . " položek\n";
        $imported++;

    } catch (Exception $e) {
        db_main()->rollBack();
        echo "CHYBA: " . $e->getMessage() . "\n";
        $errors++;
    }
}

echo "\n=== Hotovo ===\n";
echo "Importováno:  $imported\n";
echo "Přeskočeno:   $skipped\n";
echo "Chyby:        $errors\n";
