<?php

declare(strict_types=1);

namespace InfraForge;

/**
 * InfraForge SDK client — auth + database query against a project.
 *
 * Example:
 *   $c = new \InfraForge\Client('https://infraforge.example.com', 'my-app', 'if_xxx');
 *   $c->signIn('alice@example.com', 'secret');
 *   $rows = $c->query('SELECT id FROM posts WHERE author_id = current_user_id()');
 */
final class Client
{
    private string $url;
    private string $projectSlug;
    private string $apiKey;
    private float $timeout;
    private ?Session $session = null;

    public function __construct(
        string $url,
        string $projectSlug,
        string $apiKey,
        float $timeout = 30.0,
    ) {
        $this->url = rtrim($url, '/');
        $this->projectSlug = $projectSlug;
        $this->apiKey = $apiKey;
        $this->timeout = $timeout;
    }

    public function getSession(): ?Session
    {
        return $this->session;
    }

    public function getToken(): ?string
    {
        return $this->session?->token;
    }

    /** Manually set a JWT (e.g. received from external OAuth callback). */
    public function setToken(string $token): void
    {
        $parts = explode('.', $token);
        $user = new User('', '', 'authenticated');
        if (count($parts) === 3) {
            $payload = json_decode(self::base64UrlDecode($parts[1]), true);
            if (is_array($payload)) {
                $user = new User(
                    (string) ($payload['sub'] ?? ''),
                    (string) ($payload['email'] ?? ''),
                    (string) ($payload['role'] ?? 'authenticated'),
                );
            }
        }
        $this->session = new Session($user, $token);
    }

    /**
     * Register a new user.
     *
     * @return array{user: ?User, pending: bool, message: ?string}
     * @throws AuthException
     */
    public function signUp(string $email, string $password, ?string $name = null): array
    {
        $body = ['email' => $email, 'password' => $password];
        if ($name !== null) {
            $body['name'] = $name;
        }
        [$status, $data] = $this->request('POST', $this->authUrl('/register'), [], $body);
        if ($status >= 400) {
            throw new AuthException(self::errorMsg($data, $status));
        }
        return [
            'user' => isset($data['user']) ? self::userFromArray($data['user']) : null,
            'pending' => $status === 202,
            'message' => $data['message'] ?? null,
        ];
    }

    /** @throws AuthException */
    public function signIn(string $email, string $password): Session
    {
        [$status, $data] = $this->request(
            'POST',
            $this->authUrl('/login'),
            [],
            ['email' => $email, 'password' => $password],
        );
        if ($status >= 400) {
            $pending = $status === 403;
            throw new AuthException(self::errorMsg($data, $status), pending: $pending);
        }
        if (!isset($data['user'], $data['token'])) {
            throw new AuthException('Malformed login response');
        }
        $sess = new Session(self::userFromArray($data['user']), (string) $data['token']);
        $this->session = $sess;
        return $sess;
    }

    /** @throws AuthException */
    public function getUser(): User
    {
        if ($this->session === null) {
            throw new AuthException('Not authenticated');
        }
        [$status, $data] = $this->request(
            'GET',
            $this->authUrl('/me'),
            ['Authorization: Bearer ' . $this->session->token],
            null,
        );
        if ($status >= 400) {
            if ($status === 401) {
                $this->session = null;
            }
            throw new AuthException(self::errorMsg($data, $status));
        }
        if (!isset($data['user'])) {
            throw new AuthException('Malformed me response');
        }
        $user = self::userFromArray($data['user']);
        $this->session = new Session($user, $this->session->token);
        return $user;
    }

    /** @throws AuthException */
    public function requestPasswordReset(string $email): void
    {
        [$status, $data] = $this->request(
            'POST',
            $this->authUrl('/forgot-password'),
            [],
            ['email' => $email],
        );
        if ($status >= 400) {
            throw new AuthException(self::errorMsg($data, $status));
        }
    }

    public function signOut(): void
    {
        $this->session = null;
    }

    /** Build the OAuth start URL for a browser flow. */
    public function socialLoginUrl(string $provider, string $redirectTo): string
    {
        if (!in_array($provider, ['google', 'github'], true)) {
            throw new \InvalidArgumentException("provider must be 'google' or 'github'");
        }
        return sprintf(
            '%s/oauth/%s/start?redirectTo=%s',
            $this->authUrl(''),
            $provider,
            rawurlencode($redirectTo),
        );
    }

    /**
     * Run a SQL query against the project's database. RLS enforced via current JWT.
     *
     * @param array<int, mixed> $params
     * @return array<int, array<string, mixed>>
     * @throws QueryException
     */
    public function query(string $sql, array $params = []): array
    {
        if ($this->session === null) {
            throw new QueryException('Not authenticated. Call signIn() first.');
        }
        [$status, $data] = $this->request(
            'POST',
            $this->url . '/api/query/' . $this->projectSlug,
            [
                'x-infraforge-key: ' . $this->apiKey,
                'Authorization: Bearer ' . $this->session->token,
            ],
            ['query' => $sql, 'params' => $params],
        );
        if ($status >= 400) {
            throw new QueryException(self::errorMsg($data, $status));
        }
        return is_array($data['data'] ?? null) ? $data['data'] : [];
    }

    // ── internals ───────────────────────────────────────────────────────────

    private function authUrl(string $path): string
    {
        return $this->url . '/api/auth/' . $this->projectSlug . $path;
    }

    /**
     * @param array<int, string> $headers
     * @param mixed $body
     * @return array{0: int, 1: array<string, mixed>}
     */
    private function request(string $method, string $url, array $headers, mixed $body): array
    {
        $ch = curl_init($url);
        $allHeaders = $headers;
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_TIMEOUT => (int) $this->timeout,
            CURLOPT_FOLLOWLOCATION => false,
        ]);
        if ($body !== null) {
            $allHeaders[] = 'Content-Type: application/json';
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body, JSON_THROW_ON_ERROR));
        }
        if (!empty($allHeaders)) {
            curl_setopt($ch, CURLOPT_HTTPHEADER, $allHeaders);
        }
        $resp = curl_exec($ch);
        if ($resp === false) {
            $err = curl_error($ch);
            curl_close($ch);
            throw new \RuntimeException("HTTP request failed: $err");
        }
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        $decoded = json_decode((string) $resp, true);
        return [$status, is_array($decoded) ? $decoded : []];
    }

    /** @param array<string, mixed> $data */
    private static function errorMsg(array $data, int $status): string
    {
        $err = $data['error'] ?? null;
        if (is_string($err) && $err !== '') {
            return $err;
        }
        return "HTTP $status";
    }

    /** @param array<string, mixed> $a */
    private static function userFromArray(array $a): User
    {
        return new User(
            (string) ($a['id'] ?? ''),
            (string) ($a['email'] ?? ''),
            (string) ($a['role'] ?? 'authenticated'),
            isset($a['metadata']) && is_array($a['metadata']) ? $a['metadata'] : null,
            isset($a['created_at']) ? (string) $a['created_at'] : null,
        );
    }

    private static function base64UrlDecode(string $s): string
    {
        $remainder = strlen($s) % 4;
        if ($remainder !== 0) {
            $s .= str_repeat('=', 4 - $remainder);
        }
        return (string) base64_decode(strtr($s, '-_', '+/'), true);
    }
}
