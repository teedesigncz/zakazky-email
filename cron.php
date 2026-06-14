<?php
// Cron endpoint — bez session, chráněno tajným klíčem
// Volání: https://mpolstudio.cz/zakazky-email/cron.php?key=CRON_KEY
// Cron příkaz: curl -s "https://mpolstudio.cz/zakazky-email/cron.php?key=tee-cron-2026-xK9vRm"

require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/config/database-main.php';
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/gmail.php';
require_once __DIR__ . '/includes/parser_shopify.php';
require_once __DIR__ . '/includes/parser_etsy.php';

// Ověření klíče — funguje z CLI i z HTTP
if (php_sapi_name() === 'cli') {
    $cronKey = '';
    foreach ($argv ?? [] as $arg) {
        if (str_starts_with($arg, 'key=')) {
            $cronKey = substr($arg, 4);
        }
    }
} else {
    $cronKey = $_GET['key'] ?? '';
}

if ($cronKey !== CRON_KEY) {
    if (php_sapi_name() !== 'cli') http_response_code(403);
    echo "Forbidden\n";
    exit;
}

header('Content-Type: text/plain; charset=utf-8');

$credentialsFile = __DIR__ . '/config/credentials.json';
$tokenFile       = __DIR__ . '/storage/token.json';
$labelName       = 'IMPORT_ORDERS';

$log = [];
$log[] = '=== TEE Design Email Cron === ' . date('Y-m-d H:i:s');

// ── KROK 1: Fetch emailů z Gmailu ────────────────────────────────

$log[] = "\n-- Krok 1: Gmail fetch --";

try {
    $gmail = new GmailAPI($credentialsFile, $tokenFile);

    if (!$gmail->hasToken()) {
        $log[] = "CHYBA: Token není k dispozici. Proveďte autentizaci na google-auth.php.";
        echo implode("\n", $log);
        exit(1);
    }

    $labelId = $gmail->getLabelId($labelName);
    if (!$labelId) {
        $log[] = "CHYBA: Štítek '$labelName' nenalezen.";
        echo implode("\n", $log);
        exit(1);
    }

    // Načti všechny zprávy se štítkem
    $allMessageIds = [];
    $pageToken     = null;
    do {
        $response  = $gmail->listMessages($labelId, $pageToken);
        foreach (($response['messages'] ?? []) as $msg) {
            $allMessageIds[] = $msg['id'];
        }
        $pageToken = $response['nextPageToken'] ?? null;
    } while ($pageToken);

    // Zjisti co už je v DB
    $pdo         = db();
    $existing    = array_flip($pdo->query("SELECT gmail_message_id FROM email_imports")->fetchAll(PDO::FETCH_COLUMN));
    $toFetch     = array_filter($allMessageIds, fn($id) => !isset($existing[$id]));
    $newCount    = count($toFetch);

    $log[] = "Gmail zprávy: " . count($allMessageIds) . ", nové: $newCount";

    $insert = $pdo->prepare("
        INSERT INTO email_imports
            (gmail_message_id, gmail_thread_id, source_platform, order_number, customer_name,
             customer_email, email_subject, email_from, email_to, email_received_at,
             raw_email_html, raw_email_text, parsed_data_json, parsing_status, parsing_error)
        VALUES
            (:gmail_message_id, :gmail_thread_id, :source_platform, :order_number, :customer_name,
             :customer_email, :email_subject, :email_from, :email_to, :email_received_at,
             :raw_email_html, :raw_email_text, :parsed_data_json, :parsing_status, :parsing_error)
        ON DUPLICATE KEY UPDATE
            source_platform  = VALUES(source_platform),
            order_number     = VALUES(order_number),
            customer_name    = VALUES(customer_name),
            customer_email   = VALUES(customer_email),
            parsed_data_json = VALUES(parsed_data_json),
            parsing_status   = VALUES(parsing_status),
            parsing_error    = VALUES(parsing_error)
    ");

    $fetched = 0;
    foreach ($toFetch as $messageId) {
        try {
            $message    = $gmail->getMessage($messageId);
            $subject    = GmailAPI::getHeader($message, 'Subject');
            $from       = GmailAPI::getHeader($message, 'From');
            $to         = GmailAPI::getHeader($message, 'To');
            $threadId   = $message['threadId'] ?? '';
            $receivedAt = !empty($message['internalDate'])
                ? date('Y-m-d H:i:s', (int)($message['internalDate'] / 1000))
                : null;

            ['html' => $html, 'text' => $text] = GmailAPI::extractBody($message['payload'] ?? []);

            $platform = 'unknown'; $parsedData = null;
            $parsingStatus = 'imported'; $parsingError = null;
            $orderNumber = null; $customerName = null; $customerEmail = null;

            try {
                if (ShopifyParser::detect($subject, $from)) {
                    $platform = 'shopify';
                    $parsed   = ShopifyParser::parse($subject, $html, $text);
                } elseif (EtsyParser::detect($subject, $from)) {
                    $platform = 'etsy';
                    $parsed   = EtsyParser::parse($subject, $html, $text);
                }

                if (isset($parsed)) {
                    $parsedData    = json_encode($parsed, JSON_UNESCAPED_UNICODE);
                    $parsingStatus = 'parsed';
                    $orderNumber   = $parsed['order_number'];
                    $customerName  = $parsed['customer_name'];
                    $customerEmail = $parsed['customer_email'];
                }
            } catch (Exception $e) {
                $parsingStatus = 'parse_error';
                $parsingError  = $e->getMessage();
            }

            $insert->execute([
                ':gmail_message_id'  => $messageId,
                ':gmail_thread_id'   => $threadId,
                ':source_platform'   => $platform,
                ':order_number'      => $orderNumber  ? mb_substr($orderNumber, 0, 50)    : null,
                ':customer_name'     => $customerName ? mb_substr($customerName, 0, 255)  : null,
                ':customer_email'    => $customerEmail ? mb_substr($customerEmail, 0, 255) : null,
                ':email_subject'     => mb_substr($subject, 0, 1000),
                ':email_from'        => mb_substr($from, 0, 500),
                ':email_to'          => mb_substr($to, 0, 500),
                ':email_received_at' => $receivedAt,
                ':raw_email_html'    => $html ?: null,
                ':raw_email_text'    => $text ?: null,
                ':parsed_data_json'  => $parsedData,
                ':parsing_status'    => $parsingStatus,
                ':parsing_error'     => $parsingError,
            ]);

            $log[] = "  + $messageId [$platform/$parsingStatus]" . ($orderNumber ? " #{$orderNumber}" : '');
            $fetched++;
            usleep(200_000);

        } catch (Exception $e) {
            $log[] = "  ! $messageId CHYBA: " . $e->getMessage();
        }
    }

    $log[] = "Fetch hotovo: $fetched nových emailů";

} catch (Exception $e) {
    $log[] = "CHYBA (fetch): " . $e->getMessage();
}

// ── KROK 2: Import do zakázkového systému ────────────────────────

$log[] = "\n-- Krok 2: Import do systému --";

try {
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
        $stmt = db_main()->prepare("SELECT COALESCE(MAX(CAST(SUBSTRING(order_number, 6) AS UNSIGNED)), 0) + 1 FROM orders WHERE order_number LIKE ?");
        $stmt->execute([$year . '-%']);
        return $year . '-' . str_pad((int)$stmt->fetchColumn(), 4, '0', STR_PAD_LEFT);
    }

    function detect_product_type(string $name): string {
        $n = mb_strtolower($name);
        foreach (['crop top' => 'Crop Top', 'baby tee' => 'Baby Tee', 'kšiltovka' => 'Kšiltovka',
                  'mikina' => 'Mikina', 'tílko' => 'Tílko', 'taška' => 'Taška',
                  'shopper' => 'Taška', 'tričko' => 'Tričko', 't-shirt' => 'Tričko'] as $kw => $type) {
            if (str_contains($n, $kw)) return $type;
        }
        return 'Tričko';
    }

    $pdo    = db();
    $emails = $pdo->query("
        SELECT * FROM email_imports
        WHERE source_platform IN ('shopify', 'etsy') AND parsing_status = 'parsed' AND imported_to_system_at IS NULL
        ORDER BY email_received_at ASC
    ")->fetchAll();

    $log[] = "Ke zpracování: " . count($emails) . " emailů";

    $existingRows = db_main()->query("SELECT source, source_order_id FROM orders WHERE source IN ('shopify', 'etsy')")->fetchAll();
    $existing = [];
    foreach ($existingRows as $row) {
        $existing[$row['source'] . ':' . $row['source_order_id']] = true;
    }

    $insertOrder = db_main()->prepare("INSERT INTO orders (order_number, source, source_order_id, order_date, customer_name, customer_email) VALUES (:order_number, :source, :source_order_id, :order_date, :customer_name, :customer_email)");
    $insertItem  = db_main()->prepare("INSERT INTO order_items (order_id, product_type, design_name, quantity, color, size, raw_variant, status) VALUES (:order_id, :product_type, :design_name, :quantity, :color, :size, :raw_variant, 'nova')");
    $markDone    = $pdo->prepare("UPDATE email_imports SET system_order_id = :oid, imported_to_system_at = NOW() WHERE id = :id");

    $imported = 0;
    foreach ($emails as $email) {
        $parsed      = json_decode($email['parsed_data_json'], true) ?? [];
        $orderNumber = $email['order_number'];
        $platform    = $email['source_platform'];
        $key         = $platform . ':' . $orderNumber;

        if (!$orderNumber) {
            $log[] = "  ~ email ID {$email['id']} přeskočeno (chybí číslo objednávky)";
            continue;
        }

        if (isset($existing[$key])) {
            $log[] = "  ~ [{$platform}] #{$orderNumber} přeskočeno (existuje)";
            continue;
        }

        $items = array_filter($parsed['items'] ?? [], fn($i) => !empty($i['product_name']));
        if (empty($items)) {
            $log[] = "  ~ email ID {$email['id']} přeskočeno (žádné položky)";
            continue;
        }

        try {
            db_main()->beginTransaction();
            $newNum = generate_order_number();
            $insertOrder->execute([':order_number' => $newNum, ':source' => $platform, ':source_order_id' => $orderNumber, ':order_date' => $email['email_received_at'], ':customer_name' => $email['customer_name'], ':customer_email' => null]);
            $orderId = (int)db_main()->lastInsertId();
            foreach ($items as $item) {
                $insertItem->execute([':order_id' => $orderId, ':product_type' => detect_product_type($item['product_name'] ?? ''), ':design_name' => $item['product_name'] ?? '', ':quantity' => (int)($item['quantity'] ?? 1), ':color' => $item['color'] ?? null, ':size' => $item['size'] ?? null, ':raw_variant' => mb_substr($item['raw_name'] ?? '', 0, 500)]);
            }
            db_main()->commit();
            $markDone->execute([':oid' => $orderId, ':id' => $email['id']]);
            $existing[$key] = true;
            $log[] = "  + [{$platform}] #{$orderNumber} → zakázka $newNum";
            $imported++;
        } catch (Exception $e) {
            db_main()->rollBack();
            $log[] = "  ! #{$orderNumber} CHYBA: " . $e->getMessage();
        }
    }

    $log[] = "Import hotovo: $imported zakázek";

} catch (Exception $e) {
    $log[] = "CHYBA (import): " . $e->getMessage();
}

$log[] = "\n=== Konec " . date('Y-m-d H:i:s') . " ===";
echo implode("\n", $log) . "\n";
