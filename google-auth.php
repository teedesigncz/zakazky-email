<?php
require_once __DIR__ . '/includes/session.php';
require_once __DIR__ . '/includes/gmail.php';
require_once __DIR__ . '/config/database.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// PIN guard — přesměruje na index.php kde je PIN formulář
require_login();

$credentialsFile = __DIR__ . '/config/credentials.json';
$tokenFile       = __DIR__ . '/storage/token.json';

// Redirect URI = tato stránka (bez query stringu)
$proto       = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
$redirectUri = $proto . '://' . $_SERVER['HTTP_HOST'] . strtok($_SERVER['REQUEST_URI'], '?');

$gmail   = null;
$error   = null;
$success = null;

try {
    $gmail = new GmailAPI($credentialsFile, $tokenFile);
} catch (Exception $e) {
    $error = 'Nelze načíst credentials.json: ' . $e->getMessage();
}

// Callback z Google OAuth — přijde ?code=...
if ($gmail && isset($_GET['code'])) {
    try {
        $gmail->exchangeCode($_GET['code'], $redirectUri);
        $success = 'Autentizace proběhla úspěšně. Token byl uložen.';
    } catch (Exception $e) {
        $error = 'Výměna kódu selhala: ' . $e->getMessage();
    }
}

$authUrl    = $gmail ? $gmail->getAuthUrl($redirectUri) : '#';
$tokenReady = $gmail && $gmail->hasToken();

?>
<!DOCTYPE html>
<html lang="cs">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Gmail OAuth – TEE Design Email Import</title>
<style>
* { box-sizing: border-box; margin: 0; padding: 0; }
body { font-family: system-ui, sans-serif; background: #f0f2f5; color: #222; }
header { background: #222; color: #fff; padding: 14px 24px; display: flex; align-items: center; gap: 16px; }
header h1 { font-size: 1.1rem; font-weight: 600; }
.back { margin-left: auto; color: #aaa; text-decoration: none; font-size: 0.9rem; }
.back:hover { color: #fff; }
main { max-width: 680px; margin: 32px auto; padding: 0 16px; display: flex; flex-direction: column; gap: 20px; }
.card { background: #fff; border: 1px solid #e0e0e0; border-radius: 8px; padding: 24px; }
.card h2 { font-size: 1rem; font-weight: 600; margin-bottom: 16px; }
.alert { padding: 12px 16px; border-radius: 6px; margin-bottom: 16px; font-size: 0.9rem; }
.alert-ok   { background: #d4edda; color: #155724; border: 1px solid #c3e6cb; }
.alert-err  { background: #f8d7da; color: #721c24; border: 1px solid #f5c6cb; }
.alert-warn { background: #fff3cd; color: #856404; border: 1px solid #ffeeba; }
.btn { display: inline-block; padding: 10px 20px; border-radius: 6px; font-size: 0.9rem; font-weight: 500; text-decoration: none; border: none; cursor: pointer; }
.btn-google { background: #4285f4; color: #fff; }
.btn-google:hover { background: #3367d6; }
.btn-outline { background: #fff; color: #333; border: 1px solid #ccc; margin-top: 12px; }
.btn-outline:hover { background: #f5f5f5; }
code { background: #eee; padding: 2px 6px; border-radius: 3px; font-size: 0.82rem; word-break: break-all; }
p { margin-bottom: 10px; line-height: 1.5; font-size: 0.9rem; }
ol { padding-left: 1.3em; font-size: 0.88rem; line-height: 1.8; }
</style>
</head>
<body>

<header>
    <h1>🔑 Gmail OAuth</h1>
    <a class="back" href="index.php">← Dashboard</a>
</header>

<main>

<?php if ($error): ?>
<div class="alert alert-err">⚠ <?= htmlspecialchars($error) ?></div>
<?php endif; ?>

<?php if ($success): ?>
<div class="alert alert-ok">✓ <?= htmlspecialchars($success) ?></div>
<?php endif; ?>

<div class="card">
    <h2>Stav autentizace</h2>
    <?php if ($tokenReady): ?>
        <div class="alert alert-ok">✓ Token je uložen a aktivní. Gmail API je připraveno.</div>
        <p>Můžete <a href="fetch.php">spustit import emailů</a> nebo přejít na <a href="index.php">dashboard</a>.</p>
        <a href="?reauth=1" class="btn btn-outline">Provést autentizaci znovu</a>
    <?php else: ?>
        <div class="alert alert-warn">Token není k dispozici – je nutná autentizace.</div>
    <?php endif; ?>
</div>

<?php if (!$tokenReady || isset($_GET['reauth'])): ?>
<div class="card">
    <h2>Přihlásit se přes Google</h2>
    <p>Klikněte na tlačítko a povolte přístup ke Gmail API (jen čtení) pro načítání emailů se štítkem <code>IMPORT_ORDERS</code>.</p>
    <p><strong>Přihlaste se jako:</strong> <code>info@teedesign.cz</code> (účet s aliasem orders-import@teedesign.cz)</p>
    <?php if ($gmail): ?>
    <a href="<?= htmlspecialchars($authUrl) ?>" class="btn btn-google">Přihlásit se přes Google</a>
    <?php else: ?>
    <p style="color:#c00;">Nelze vygenerovat auth URL – zkontrolujte credentials.json.</p>
    <?php endif; ?>
    <p style="margin-top:16px;font-size:0.8rem;color:#666;">
        Redirect URI (musí být v Google Cloud Console → OAuth → Authorized redirect URIs):<br>
        <code><?= htmlspecialchars($redirectUri) ?></code>
    </p>
</div>

<div class="card">
    <h2>Postup nastavení</h2>
    <ol>
        <li>V <strong>Google Cloud Console</strong> smažte starý OAuth klient a vytvořte nový typu <em>Web Application</em>.</li>
        <li>Do pole <em>Authorized redirect URIs</em> přidejte:<br><code><?= htmlspecialchars($redirectUri) ?></code></li>
        <li>Stáhněte <code>credentials.json</code> a nahrajte ho na server do:<br><code>zakazky-email/config/credentials.json</code></li>
        <li>Klikněte na tlačítko výše a dokončete autorizaci.</li>
    </ol>
</div>
<?php endif; ?>

</main>
</body>
</html>
