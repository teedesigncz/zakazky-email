<?php
// Zkopíruj jako database.php a vyplň přihlašovací údaje.
// database.php je v .gitignore — NIKDY ho necommituj!
// Používá stejnou DB jako zakazky-admin.

define('DB_HOST',    'localhost');
define('DB_NAME',    'nazev_databaze');
define('DB_USER',    'uzivatel_db');
define('DB_PASS',    'heslo_db');
define('DB_CHARSET', 'utf8mb4');

// PIN pro přístup k email-import modulu
define('IMPORT_PIN', 'zmenme');
