<?php
require_once __DIR__ . '/includes/session.php';
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/gmail.php';
require_once __DIR__ . '/includes/parser_shopify.php';
require_once __DIR__ . '/includes/parser_etsy.php';

require_login();

// Výstup jako plain text — snazší ladění v prohlížeči
header('Content-Type: text/plain; charset=utf-8');

// Vypiš průběh ihned (bez output buffering)
if (ob_get_level()) ob_end_flush();

$credentialsFile = __DIR__ . '/config/credentials.json';
$tokenFile       = __DIR__ . '/storage/token.json';
$labelName       = 'IMPORT_ORDERS';

echo "=== TEE Design – Import emailů ze Gmailu ===\n";
echo date('Y-m-d H:i:s') . "\n\n";

try {
    $gmail = new GmailAPI($credentialsFile, $tokenFile);
} catch (Exception $e) {
    echo "CHYBA (credentials): " . $e->getMessage() . "\n";
    exit(1);
}

if (!$gmail->hasToken()) {
    echo "CHYBA: Token není k dispozici.\n";
    echo "Proveďte autentizaci na: google-auth.php\n";
    exit(1);
}

// ── 1. Najdi labelId ────────────────────────────────────────────

echo "Hledám štítek '$labelName'... ";
try {
    $labelId = $gmail->getLabelId($labelName);
} catch (Exception $e) {
    echo "\nCHYBA: " . $e->getMessage() . "\n";
    exit(1);
}

if (!$labelId) {
    echo "\nCHYBA: Štítek '$labelName' nenalezen v Gmailu.\n";
    echo "Zkontrolujte, že štítek existuje a filtr emailů funguje.\n";
    exit(1);
}
echo "OK (ID: $labelId)\n\n";

// ── 2. Načti seznam všech zpráv ─────────────────────────────────

echo "Načítám seznam zpráv...\n";
$allMessageIds = [];
$pageToken     = null;

do {
    try {
        $response = $gmail->listMessages($labelId, $pageToken);
    } catch (Exception $e) {
        echo "CHYBA při načítání stránky: " . $e->getMessage() . "\n";
        break;
    }
    foreach (($response['messages'] ?? []) as $msg) {
        $allMessageIds[] = $msg['id'];
    }
    $pageToken = $response['nextPageToken'] ?? null;
} while ($pageToken);

$total = count($allMessageIds);
echo "Gmail: nalezeno zpráv se štítkem: $total\n";

if ($total === 0) {
    echo "Žádné zprávy k importu.\n";
    exit(0);
}

// ── 3. Zjisti, co už je v DB ────────────────────────────────────

$pdo = db();

// ?reparse=1 — znovu zpracuje emaily se stavem "imported" (nezměněné stahování z Gmailu)
$reparse = isset($_GET['reparse']);

if ($reparse) {
    echo "Režim: přeparsování existujících emailů (všechny platformy)\n\n";
    $rows = $pdo->query("
        SELECT gmail_message_id FROM email_imports
        WHERE source_platform IN ('shopify', 'etsy') OR parsing_status IN ('imported', 'parse_error')
    ")->fetchAll(PDO::FETCH_COLUMN);
    $toFetch  = array_intersect($allMessageIds, $rows);
    $newCount = count($toFetch);
    echo "K přeparsování: $newCount\n\n";
} else {
    $rows = $pdo->query("SELECT gmail_message_id FROM email_imports")->fetchAll(PDO::FETCH_COLUMN);
    $existingIds = array_flip($rows);
    $toFetch  = array_filter($allMessageIds, fn($id) => !isset($existingIds[$id]));
    $newCount = count($toFetch);
    echo "Již v DB:  " . count($existingIds) . "\n";
    echo "Nové:      $newCount\n\n";
}

if ($newCount === 0) {
    echo "Nic k dělání.\n";
    exit(0);
}

// ── 4. Importuj nové zprávy ─────────────────────────────────────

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
        source_platform   = VALUES(source_platform),
        order_number      = VALUES(order_number),
        customer_name     = VALUES(customer_name),
        customer_email    = VALUES(customer_email),
        parsed_data_json  = VALUES(parsed_data_json),
        parsing_status    = VALUES(parsing_status),
        parsing_error     = VALUES(parsing_error)
");

$imported = 0;
$errors   = 0;
$i        = 0;

foreach ($toFetch as $messageId) {
    $i++;
    echo "[$i/$newCount] $messageId ... ";

    try {
        $message = $gmail->getMessage($messageId);

        $subject    = GmailAPI::getHeader($message, 'Subject');
        $from       = GmailAPI::getHeader($message, 'From');
        $to         = GmailAPI::getHeader($message, 'To');
        $threadId   = $message['threadId'] ?? '';

        $receivedAt = null;
        if (!empty($message['internalDate'])) {
            $receivedAt = date('Y-m-d H:i:s', (int)($message['internalDate'] / 1000));
        }

        ['html' => $html, 'text' => $text] = GmailAPI::extractBody($message['payload'] ?? []);

        // Detekce platformy a parsování
        $platform      = 'unknown';
        $parsedData    = null;
        $parsingStatus = 'imported';
        $parsingError  = null;
        $orderNumber   = null;
        $customerName  = null;
        $customerEmail = null;

        try {
            if (ShopifyParser::detect($subject, $from)) {
                $platform = 'shopify';
                $parsed   = ShopifyParser::parse($subject, $html, $text);
            } elseif (EtsyParser::detect($subject, $from)) {
                $platform = 'etsy';
                $parsed   = EtsyParser::parse($subject, $html, $text);
            }

            if (isset($parsed)) {
                $parsedData    = json_encode($parsed, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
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
            ':order_number'      => $orderNumber ? mb_substr($orderNumber, 0, 50)     : null,
            ':customer_name'     => $customerName  ? mb_substr($customerName, 0, 255)  : null,
            ':customer_email'    => $customerEmail  ? mb_substr($customerEmail, 0, 255) : null,
            ':email_subject'     => mb_substr($subject, 0, 1000),
            ':email_from'        => mb_substr($from, 0, 500),
            ':email_to'          => mb_substr($to, 0, 500),
            ':email_received_at' => $receivedAt,
            ':raw_email_html'    => $html  ?: null,
            ':raw_email_text'    => $text  ?: null,
            ':parsed_data_json'  => $parsedData,
            ':parsing_status'    => $parsingStatus,
            ':parsing_error'     => $parsingError,
        ]);

        echo "OK [$platform / $parsingStatus]" . ($orderNumber ? " – $orderNumber" : '') . "\n";
        $imported++;

    } catch (Exception $e) {
        echo "CHYBA: " . $e->getMessage() . "\n";
        $errors++;
    }

    // 200ms pauza – Gmail API rate limit
    usleep(200_000);
}

echo "\n=== Hotovo ===\n";
echo "Importováno:  $imported\n";
echo "Chyby:        $errors\n";
echo "Celkem v DB:  " . (count($existingIds) + $imported) . "\n";
