<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

if (isset($_GET['logout'])) {
    session_destroy();
    header('Location: index.php');
    exit;
}

// PIN přihlašování
$pinError = null;
if (empty($_SESSION['email_import_auth'])) {
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['pin'])) {
        require_once __DIR__ . '/config/database.php';
        if ($_POST['pin'] === IMPORT_PIN) {
            $_SESSION['email_import_auth'] = true;
        } else {
            $pinError = 'Nesprávný PIN.';
        }
    }
    if (empty($_SESSION['email_import_auth'])) {
        show_login($pinError);
        exit;
    }
}

require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/db.php';

$pdo = db();

// Statistiky
$statsRaw = $pdo->query("
    SELECT parsing_status, source_platform, COUNT(*) AS cnt
    FROM email_imports
    GROUP BY parsing_status, source_platform
    ORDER BY parsing_status, source_platform
")->fetchAll();

$totalCount = (int)$pdo->query("SELECT COUNT(*) FROM email_imports")->fetchColumn();

$byStatus = [];
foreach ($statsRaw as $r) {
    $byStatus[$r['parsing_status']] = ($byStatus[$r['parsing_status']] ?? 0) + $r['cnt'];
}

// Filtr
$filterStatus   = $_GET['status']   ?? '';
$filterPlatform = $_GET['platform'] ?? '';

$where  = [];
$params = [];
if ($filterStatus)   { $where[] = 'parsing_status = :status';    $params[':status']   = $filterStatus; }
if ($filterPlatform) { $where[] = 'source_platform = :platform'; $params[':platform'] = $filterPlatform; }
$whereSql = $where ? 'WHERE ' . implode(' AND ', $where) : '';

$stmt = $pdo->prepare("
    SELECT id, gmail_message_id, source_platform, order_number, customer_name,
           email_subject, email_from, email_received_at, parsing_status, parsing_error,
           created_at
    FROM email_imports
    $whereSql
    ORDER BY email_received_at DESC
    LIMIT 300
");
$stmt->execute($params);
$emails = $stmt->fetchAll();

$statusColor = [
    'imported'    => '#6c757d',
    'parsed'      => '#28a745',
    'parse_error' => '#dc3545',
    'duplicate'   => '#fd7e14',
    'ignored'     => '#adb5bd',
];

?>
<!DOCTYPE html>
<html lang="cs">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Email Import – TEE Design</title>
<style>
* { box-sizing: border-box; margin: 0; padding: 0; }
body { font-family: system-ui, sans-serif; background: #f0f2f5; color: #222; font-size: 14px; }
header { background: #222; color: #fff; padding: 13px 20px; display: flex; align-items: center; gap: 14px; }
header h1 { font-size: 1rem; font-weight: 600; }
.nav { margin-left: auto; display: flex; gap: 14px; }
.nav a { color: #aaa; text-decoration: none; font-size: 0.85rem; }
.nav a:hover { color: #fff; }
main { max-width: 1300px; margin: 20px auto; padding: 0 14px; }
.stats { display: flex; gap: 10px; flex-wrap: wrap; margin-bottom: 16px; }
.stat { background: #fff; border: 1px solid #e0e0e0; border-radius: 8px; padding: 12px 18px; min-width: 120px; }
.stat .n { font-size: 1.8rem; font-weight: 700; line-height: 1.1; }
.stat .l { font-size: 0.75rem; color: #777; margin-top: 3px; }
.toolbar { display: flex; gap: 8px; align-items: center; margin-bottom: 14px; flex-wrap: wrap; }
.btn { display: inline-block; padding: 8px 16px; border-radius: 6px; font-size: 0.85rem; font-weight: 500; text-decoration: none; border: 1px solid transparent; cursor: pointer; white-space: nowrap; }
.btn-dark { background: #222; color: #fff; border-color: #222; }
.btn-dark:hover { background: #000; }
.btn-out { background: #fff; color: #333; border-color: #ccc; }
.btn-out:hover { background: #f5f5f5; }
.filters { margin-left: auto; display: flex; gap: 8px; }
.filters select { padding: 7px 10px; border: 1px solid #ccc; border-radius: 6px; font-size: 0.83rem; background: #fff; cursor: pointer; }
table { width: 100%; background: #fff; border-radius: 8px; border: 1px solid #e0e0e0; border-collapse: collapse; }
th { padding: 9px 12px; background: #f8f8f8; text-align: left; font-size: 0.8rem; font-weight: 600; border-bottom: 2px solid #e0e0e0; white-space: nowrap; }
td { padding: 8px 12px; border-bottom: 1px solid #f0f0f0; vertical-align: middle; }
tr:last-child td { border-bottom: none; }
tr:hover td { background: #fafafa; }
.badge { display: inline-block; padding: 2px 8px; border-radius: 4px; font-size: 0.72rem; font-weight: 600; color: #fff; text-transform: uppercase; letter-spacing: 0.03em; }
.platform-label { font-size: 0.72rem; font-weight: 700; text-transform: uppercase; color: #888; letter-spacing: 0.05em; }
.subject-cell { max-width: 280px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; color: #333; }
.order-no { font-weight: 600; }
.empty { padding: 48px; text-align: center; color: #aaa; font-size: 0.95rem; }
.err-hint { font-size: 0.72rem; color: #c00; display: block; margin-top: 2px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; max-width: 180px; }
</style>
</head>
<body>

<header>
    <h1>📧 Email Import</h1>
    <div class="nav">
        <a href="google-auth.php">OAuth</a>
        <a href="fetch.php" target="_blank">▶ Importovat</a>
        <a href="?logout=1">Odhlásit</a>
    </div>
</header>

<main>

<div class="stats">
    <div class="stat">
        <div class="n"><?= $totalCount ?></div>
        <div class="l">Celkem emailů</div>
    </div>
    <?php foreach ($byStatus as $status => $cnt):
        $color = $statusColor[$status] ?? '#888';
    ?>
    <div class="stat">
        <div class="n" style="color:<?= $color ?>"><?= $cnt ?></div>
        <div class="l"><?= htmlspecialchars($status) ?></div>
    </div>
    <?php endforeach; ?>
</div>

<div class="toolbar">
    <a href="fetch.php" target="_blank" class="btn btn-dark">▶ Načíst z Gmailu</a>
    <a href="import-to-system.php" target="_blank" class="btn btn-dark" style="background:#28a745;border-color:#28a745;">↗ Importovat do zakázek</a>
    <a href="google-auth.php" class="btn btn-out">🔑 OAuth nastavení</a>
    <div class="filters">
        <form method="get" style="display:contents">
            <select name="status" onchange="this.form.submit()">
                <option value="">Všechny stavy</option>
                <?php foreach (array_keys($statusColor) as $s): ?>
                <option value="<?= $s ?>" <?= $filterStatus === $s ? 'selected' : '' ?>><?= $s ?></option>
                <?php endforeach; ?>
            </select>
            <select name="platform" onchange="this.form.submit()">
                <option value="">Všechny platformy</option>
                <option value="shopify" <?= $filterPlatform === 'shopify' ? 'selected' : '' ?>>Shopify</option>
                <option value="etsy"    <?= $filterPlatform === 'etsy'    ? 'selected' : '' ?>>Etsy</option>
                <option value="unknown" <?= $filterPlatform === 'unknown' ? 'selected' : '' ?>>Unknown</option>
            </select>
        </form>
    </div>
</div>

<?php if (empty($emails)): ?>
<div class="empty">Žádné emaily. Nejprve proveďte autentizaci a spusťte import.</div>
<?php else: ?>

<table>
    <thead>
        <tr>
            <th>ID</th>
            <th>Platforma</th>
            <th>Č. objednávky</th>
            <th>Zákazník</th>
            <th>Předmět</th>
            <th>Odesílatel</th>
            <th>Přijato</th>
            <th>Stav</th>
        </tr>
    </thead>
    <tbody>
    <?php foreach ($emails as $r):
        $color = $statusColor[$r['parsing_status']] ?? '#888';
    ?>
    <tr>
        <td style="font-size:0.78rem;"><a href="detail.php?id=<?= $r['id'] ?>" style="color:#4285f4;text-decoration:none;"><?= $r['id'] ?></a></td>
        <td><span class="platform-label"><?= htmlspecialchars($r['source_platform']) ?></span></td>
        <td class="order-no"><?= htmlspecialchars($r['order_number'] ?? '—') ?></td>
        <td><?= htmlspecialchars($r['customer_name'] ?? '—') ?></td>
        <td class="subject-cell" title="<?= htmlspecialchars($r['email_subject'] ?? '') ?>"><?= htmlspecialchars($r['email_subject'] ?? '—') ?></td>
        <td style="color:#666;font-size:0.8rem;max-width:200px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;" title="<?= htmlspecialchars($r['email_from'] ?? '') ?>"><?= htmlspecialchars($r['email_from'] ?? '—') ?></td>
        <td style="white-space:nowrap;font-size:0.8rem;"><?= $r['email_received_at'] ? date('d.m.Y H:i', strtotime($r['email_received_at'])) : '—' ?></td>
        <td>
            <span class="badge" style="background:<?= $color ?>"><?= htmlspecialchars($r['parsing_status']) ?></span>
            <?php if ($r['parsing_error']): ?>
            <span class="err-hint" title="<?= htmlspecialchars($r['parsing_error']) ?>">⚠ <?= htmlspecialchars(mb_substr($r['parsing_error'], 0, 60)) ?></span>
            <?php endif; ?>
        </td>
    </tr>
    <?php endforeach; ?>
    </tbody>
</table>

<?php endif; ?>

</main>
</body>
</html>
<?php

function show_login(?string $error): void {
    ?>
<!DOCTYPE html>
<html lang="cs">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Email Import – PIN</title>
<style>
* { box-sizing: border-box; margin: 0; padding: 0; }
body { font-family: system-ui, sans-serif; background: #f0f2f5; display: flex; align-items: center; justify-content: center; min-height: 100vh; }
.box { background: #fff; border: 1px solid #e0e0e0; border-radius: 10px; padding: 36px 32px; width: 320px; }
h1 { font-size: 1.1rem; font-weight: 600; margin-bottom: 24px; text-align: center; }
input[type=password] { width: 100%; padding: 11px 14px; font-size: 1.1rem; border: 1px solid #ccc; border-radius: 6px; text-align: center; letter-spacing: 0.2em; margin-bottom: 14px; }
input[type=password]:focus { outline: 2px solid #333; }
button { width: 100%; padding: 11px; background: #222; color: #fff; border: none; border-radius: 6px; font-size: 0.95rem; cursor: pointer; font-weight: 500; }
button:hover { background: #000; }
.err { color: #c00; font-size: 0.85rem; text-align: center; margin-bottom: 12px; }
</style>
</head>
<body>
<div class="box">
    <h1>📧 Email Import</h1>
    <?php if ($error): ?><p class="err"><?= htmlspecialchars($error) ?></p><?php endif; ?>
    <form method="post">
        <input type="password" name="pin" placeholder="PIN" autofocus autocomplete="current-password">
        <button type="submit">Přihlásit</button>
    </form>
</div>
</body>
</html>
    <?php
}
