<?php

class GmailAPI {

    private array  $credentials;
    private ?array $token    = null;
    private string $tokenFile;

    public function __construct(string $credentialsFile, string $tokenFile) {
        if (!file_exists($credentialsFile)) {
            throw new RuntimeException('Soubor credentials.json nenalezen: ' . $credentialsFile);
        }
        $data = json_decode(file_get_contents($credentialsFile), true);
        // Podporuje OAuth typ "web" i "installed" (desktop app)
        $this->credentials = $data['web'] ?? $data['installed'] ?? [];
        if (empty($this->credentials['client_id'])) {
            throw new RuntimeException('Neplatný credentials.json – chybí client_id.');
        }
        $this->tokenFile = $tokenFile;
        if (file_exists($tokenFile)) {
            $this->token = json_decode(file_get_contents($tokenFile), true);
        }
    }

    // ── Token ────────────────────────────────────────────────────

    public function hasToken(): bool {
        return !empty($this->token['access_token']);
    }

    public function saveToken(array $token): void {
        if (!isset($token['expires_at'])) {
            $token['expires_at'] = time() + ($token['expires_in'] ?? 3600);
        }
        $this->token = $token;
        file_put_contents($this->tokenFile, json_encode($token, JSON_PRETTY_PRINT));
    }

    private function refreshAccessToken(): void {
        if (empty($this->token['refresh_token'])) {
            throw new RuntimeException('Chybí refresh_token – proveďte autentizaci znovu na google-auth.php.');
        }
        $response = $this->httpPost('https://oauth2.googleapis.com/token', [
            'refresh_token' => $this->token['refresh_token'],
            'client_id'     => $this->credentials['client_id'],
            'client_secret' => $this->credentials['client_secret'],
            'grant_type'    => 'refresh_token',
        ]);
        if (empty($response['access_token'])) {
            throw new RuntimeException('Obnova tokenu selhala: ' . json_encode($response));
        }
        $this->token['access_token'] = $response['access_token'];
        $this->token['expires_at']   = time() + ($response['expires_in'] ?? 3600);
        $this->saveToken($this->token);
    }

    private function accessToken(): string {
        if (!$this->hasToken()) {
            throw new RuntimeException('Token není k dispozici – proveďte autentizaci na google-auth.php.');
        }
        if (time() >= ($this->token['expires_at'] ?? 0) - 60) {
            $this->refreshAccessToken();
        }
        return $this->token['access_token'];
    }

    // ── OAuth flow ───────────────────────────────────────────────

    public function getAuthUrl(string $redirectUri): string {
        return 'https://accounts.google.com/o/oauth2/v2/auth?' . http_build_query([
            'client_id'     => $this->credentials['client_id'],
            'redirect_uri'  => $redirectUri,
            'response_type' => 'code',
            'scope'         => 'https://www.googleapis.com/auth/gmail.readonly',
            'access_type'   => 'offline',
            'prompt'        => 'consent',
        ]);
    }

    public function exchangeCode(string $code, string $redirectUri): void {
        $response = $this->httpPost('https://oauth2.googleapis.com/token', [
            'code'          => $code,
            'client_id'     => $this->credentials['client_id'],
            'client_secret' => $this->credentials['client_secret'],
            'redirect_uri'  => $redirectUri,
            'grant_type'    => 'authorization_code',
        ]);
        if (empty($response['access_token'])) {
            throw new RuntimeException('Výměna auth kódu selhala: ' . json_encode($response));
        }
        $this->saveToken($response);
    }

    // ── HTTP helpers ─────────────────────────────────────────────

    public function apiGet(string $url, array $params = []): array {
        if ($params) {
            $url .= '?' . http_build_query($params);
        }
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER     => ['Authorization: Bearer ' . $this->accessToken()],
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_TIMEOUT        => 30,
        ]);
        $body = curl_exec($ch);
        if ($body === false) {
            throw new RuntimeException('cURL chyba: ' . curl_error($ch));
        }
        curl_close($ch);
        $data = json_decode($body, true);
        if (isset($data['error'])) {
            throw new RuntimeException('Gmail API chyba: ' . ($data['error']['message'] ?? json_encode($data['error'])));
        }
        return $data ?? [];
    }

    private function httpPost(string $url, array $data): array {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => http_build_query($data),
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_TIMEOUT        => 30,
        ]);
        $body = curl_exec($ch);
        curl_close($ch);
        return json_decode($body, true) ?? [];
    }

    // ── Gmail API metody ─────────────────────────────────────────

    public function getLabelId(string $labelName): ?string {
        $data = $this->apiGet('https://gmail.googleapis.com/gmail/v1/users/me/labels');
        foreach (($data['labels'] ?? []) as $label) {
            if (strtolower($label['name']) === strtolower($labelName)) {
                return $label['id'];
            }
        }
        return null;
    }

    public function listMessages(string $labelId, ?string $pageToken = null): array {
        $params = ['labelIds' => $labelId, 'maxResults' => 100];
        if ($pageToken) {
            $params['pageToken'] = $pageToken;
        }
        return $this->apiGet('https://gmail.googleapis.com/gmail/v1/users/me/messages', $params);
    }

    public function getMessage(string $messageId): array {
        return $this->apiGet(
            "https://gmail.googleapis.com/gmail/v1/users/me/messages/{$messageId}",
            ['format' => 'full']
        );
    }

    // ── Parsování těla zprávy ────────────────────────────────────

    /**
     * Rekurzivně extrahuje text/html a text/plain z payload zprávy.
     * Gmail kóduje tělo jako base64url.
     */
    public static function extractBody(array $payload): array {
        $html = '';
        $text = '';

        if (isset($payload['parts'])) {
            foreach ($payload['parts'] as $part) {
                ['html' => $h, 'text' => $t] = self::extractBody($part);
                if (!$html && $h) $html = $h;
                if (!$text && $t) $text = $t;
            }
        } else {
            $data    = $payload['body']['data'] ?? '';
            $decoded = $data ? base64_decode(strtr($data, '-_', '+/')) : '';
            if ($decoded) {
                if (($payload['mimeType'] ?? '') === 'text/html') {
                    $html = $decoded;
                } else {
                    $text = $decoded;
                }
            }
        }

        return ['html' => $html, 'text' => $text];
    }

    /** Vrátí hodnotu záhlaví ze zprávy (case-insensitive). */
    public static function getHeader(array $message, string $name): string {
        foreach ($message['payload']['headers'] ?? [] as $h) {
            if (strtolower($h['name']) === strtolower($name)) {
                return $h['value'];
            }
        }
        return '';
    }
}
