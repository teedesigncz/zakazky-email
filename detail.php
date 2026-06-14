<?php
require_once __DIR__ . '/includes/session.php';
require_once __DIR__ . '/includes/db.php';

require_login();

$id  = (int)($_GET['id'] ?? 0);
$row = db()->prepare("SELECT * FROM email_imports WHERE id = :id");
$row->execute([':id' => $id]);
$email = $row->fetch();

if (!$email) {
    header('Location: index.php');
    exit;
}

$parsed = $email['parsed_data_json'] ? json_decode($email['parsed_data_json'], true) : null;
?>
<!DOCTYPE html>
<html lang="cs">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Detail emailu #<?= $id ?></title>
<style>
* { box-sizing: border-box; margin: 0; padding: 0; }
body { font-family: system-ui, sans-serif; background: #f0f2f5; color: #222; font-size: 14px; }
header { background: #222; color: #fff; padding: 13px 20px; display: flex; align-items: center; gap: 14px; }
header h1 { font-size: 1rem; font-weight: 600; }
.back { margin-left: auto; color: #aaa; text-decoration: none; font-size: 0.85rem; }
.back:hover { color: #fff; }
main { max-width: 900px; margin: 20px auto; padding: 0 14px; display: flex; flex-direction: column; gap: 16px; }
.card { background: #fff; border: 1px solid #e0e0e0; border-radius: 8px; padding: 20px; }
.card h2 { font-size: 0.9rem; font-weight: 600; color: #666; text-transform: uppercase; letter-spacing: 0.05em; margin-bottom: 14px; }
table.meta { width: 100%; border-collapse: collapse; }
table.meta td { padding: 5px 0; vertical-align: top; }
table.meta td:first-child { color: #888; width: 160px; font-size: 0.83rem; }
table.meta td:last-child { font-weight: 500; }
.badge { display: inline-block; padding: 2px 8px; border-radius: 4px; font-size: 0.72rem; font-weight: 600; color: #fff; }
pre { background: #f4f4f4; border: 1px solid #e0e0e0; border-radius: 6px; padding: 14px; font-size: 0.8rem; overflow-x: auto; white-space: pre-wrap; word-break: break-word; line-height: 1.5; }
.items-table { width: 100%; border-collapse: collapse; }
.items-table th { padding: 7px 10px; background: #f8f8f8; text-align: left; font-size: 0.8rem; border-bottom: 2px solid #e0e0e0; }
.items-table td { padding: 7px 10px; border-bottom: 1px solid #f0f0f0; font-size: 0.85rem; }
.none { color: #bbb; font-style: italic; }
</style>
</head>
<body>

<header>
    <h1>Detail emailu #<?= $id ?></h1>
    <a class="back" href="index.php">← Dashboard</a>
</header>

<main>

<div class="card">
    <h2>Základní informace</h2>
    <table class="meta">
        <tr><td>Platforma</td><td><?= htmlspecialchars($email['source_platform']) ?></td></tr>
        <tr><td>Č. objednávky</td><td><?= htmlspecialchars($email['order_number'] ?? '—') ?></td></tr>
        <tr><td>Zákazník</td><td><?= htmlspecialchars($email['customer_name'] ?? '—') ?></td></tr>
        <tr><td>Email zákazníka</td><td><?= htmlspecialchars($email['customer_email'] ?? '—') ?></td></tr>
        <tr><td>Předmět</td><td><?= htmlspecialchars($email['email_subject'] ?? '—') ?></td></tr>
        <tr><td>Odesílatel</td><td><?= htmlspecialchars($email['email_from'] ?? '—') ?></td></tr>
        <tr><td>Přijato</td><td><?= $email['email_received_at'] ? date('d.m.Y H:i', strtotime($email['email_received_at'])) : '—' ?></td></tr>
        <tr><td>Stav parsování</td><td><span class="badge" style="background:<?= $email['parsing_status'] === 'parsed' ? '#28a745' : '#6c757d' ?>"><?= htmlspecialchars($email['parsing_status']) ?></span></td></tr>
        <?php if ($email['parsing_error']): ?>
        <tr><td>Chyba</td><td style="color:#c00"><?= htmlspecialchars($email['parsing_error']) ?></td></tr>
        <?php endif; ?>
    </table>
</div>

<?php if ($parsed): ?>
<div class="card">
    <h2>Položky objednávky</h2>
    <?php if (!empty($parsed['items'])): ?>
    <table class="items-table">
        <thead>
            <tr><th>Název (raw)</th><th>Množství</th><th>Cena</th></tr>
        </thead>
        <tbody>
        <?php foreach ($parsed['items'] as $item): ?>
        <tr>
            <td><?= htmlspecialchars($item['raw_name'] ?? '—') ?></td>
            <td><?= htmlspecialchars($item['quantity'] ?? '1') ?></td>
            <td><?= htmlspecialchars($item['price'] ?? '—') ?></td>
        </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    <?php else: ?>
    <p class="none">Žádné položky nebyly extrahovány.</p>
    <?php endif; ?>
</div>

<div class="card">
    <h2>Všechna parsovaná data (JSON)</h2>
    <pre><?= htmlspecialchars(json_encode($parsed, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)) ?></pre>
</div>
<?php endif; ?>

<div class="card">
    <h2>Text emailu (plain text)</h2>
    <?php if ($email['raw_email_text']): ?>
    <pre><?= htmlspecialchars(mb_substr($email['raw_email_text'], 0, 3000)) ?></pre>
    <?php else: ?>
    <p class="none">Žádný plain text.</p>
    <?php endif; ?>
</div>

</main>
</body>
</html>
