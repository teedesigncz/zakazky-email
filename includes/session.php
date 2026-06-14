<?php

function require_login(): void {
    if (session_status() === PHP_SESSION_NONE) {
        session_start();
    }
    if (empty($_SESSION['email_import_auth'])) {
        header('Location: /zakazky-email/index.php');
        exit;
    }
}
