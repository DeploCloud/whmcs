<?php

namespace Deplo\Whmcs;

/** Calls the provisioning API v1 of one Deplo and writes every call in the module log of WHMCS. */
final class Client
{
    private const PATH = '/api/extensions/hosting/hooks/billing/v1';
    private const HINTS = ['billing' => 'Fix it in WHMCS.', 'provider' => 'Fix it in Deplo.', 'deplo' => 'Try again later.'];

    /** Seconds this run of WHMCS has waited for a busy Deplo. */
    private static int $waited = 0;

    private string $base;
    private string $key;

    /** @param ?int $timeout seconds, when someone is looking at a page; Deplo itself answers within about 10 */
    public function __construct(array $params, private ?int $timeout = null)
    {
        $host = preg_replace('~^https?://|/.*$~', '', trim(($params['serverhostname'] ?? '') ?: ($params['serverip'] ?? '')));
        // WHMCS fills its own port in by default: the one typed in the hostname wins.
        $port = (string) ($params['serverport'] ?? '');
        if (preg_match('~^(.+):(\d+)$~', $host, $typed) && (!str_contains($typed[1], ':') || str_ends_with($typed[1], ']'))) {
            [, $host, $port] = $typed;
        }
        $this->key = trim($params['serverpassword'] ?? '');
        if ($host === '' || $this->key === '') {
            throw new DeploError('Fill in the hostname and the password (the Deplo key) of the server in WHMCS.');
        }
        $secure = !empty($params['serversecure']);
        if (!$secure && !in_array($host, ['localhost', '127.0.0.1'], true)) {
            throw new DeploError('Tick "Secure" in the server settings of WHMCS: the key must not travel without SSL.');
        }
        $this->base = ($secure ? 'https://' : 'http://') . $host . ($port === '' ? '' : ":$port") . self::PATH;
    }

    /**
     * @param string $expected a field every good answer has: anything else is not the API
     * @throws DeploError
     */
    public function call(string $action, string $expected, string $method, string $path, ?array $body = null): array
    {
        $json = $body === null ? '' : json_encode((object) $body, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        // The night job of WHMCS can wait a full minute, but not for every service. A person cannot.
        $patience = fn (): int => $this->timeout !== null ? 0 : (PHP_SAPI === 'cli' ? 60 : 10) - self::$waited;
        for ($attempt = 1; ; $attempt++) {
            [$status, $answer, $retryAfter, $failure] = $this->send($method, $path, $json);
            $this->log($action, "$method {$this->base}$path\n$json", $status ? "HTTP $status\n$answer" : $failure, str_ends_with($path, '-link'));
            if (!in_array($status, [429, 503], true) || $attempt === ($status === 429 ? 10 : 3) || $retryAfter < 1 || $retryAfter > $patience()) {
                break;
            }
            self::$waited += $retryAfter;
            sleep($retryAfter);
        }
        if ($status === 0) {
            throw new DeploError($failure);
        }
        $data = json_decode($answer, true);
        if ($status >= 200 && $status < 300 && is_array($data) && array_key_exists($expected, $data)) {
            return $data;
        }
        throw $this->refusal($status, is_array($data) ? $data['error'] ?? null : null);
    }

    private function refusal(int $status, mixed $error): DeploError
    {
        // Outside the extension Deplo answers {"error": "text"}, for example when it is paused.
        $error = is_string($error) ? ['message' => $error, 'owner' => 'deplo'] : $error;
        if (!is_array($error) || !is_string($error['message'] ?? null)) {
            if ($status >= 500) {
                return new DeploError("Deplo could not answer (HTTP $status). It may still finish the work: try again in a minute, repeating is safe.");
            }
            return new DeploError("Deplo sent an answer this module cannot read (HTTP $status). Check the server address in WHMCS, then try again.");
        }
        $hint = self::HINTS[$error['owner'] ?? ''] ?? '';
        return new DeploError($this->hide(rtrim($error['message'], '. ') . ". $hint"), (string) ($error['code'] ?? ''));
    }

    /** @return array{int, string, int, string} status (0 = no answer), body, Retry-After, what went wrong */
    private function send(string $method, string $path, string $json): array
    {
        $retryAfter = 0;
        $http = curl_init($this->base . $path);
        curl_setopt_array($http, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => $this->timeout ?? 15,
            CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $this->key, 'Accept: application/json', 'Content-Type: application/json'],
            CURLOPT_HEADERFUNCTION => function ($http, string $line) use (&$retryAfter): int {
                if (preg_match('~^Retry-After:\s*(\d+)~i', $line, $found)) {
                    $retryAfter = (int) $found[1];
                }
                return strlen($line);
            },
        ]);
        if ($json !== '') {
            curl_setopt($http, CURLOPT_POSTFIELDS, $json);
        }
        $answer = curl_exec($http);
        if ($answer !== false) {
            return [curl_getinfo($http, CURLINFO_RESPONSE_CODE), $answer, $retryAfter, ''];
        }
        // No connection in time: nothing was sent, so nothing is under way.
        $sent = curl_getinfo($http, CURLINFO_PRETRANSFER_TIME) > 0;
        return [0, '', 0, match (curl_errno($http)) {
            $sent ? CURLE_OPERATION_TIMEDOUT : -1 => 'Deplo took too long to answer. It may still finish the work: try again in a minute, repeating is safe.',
            CURLE_SSL_CACERT, CURLE_SSL_PEER_CERTIFICATE => 'The certificate of the Deplo panel is not valid. Fix it, then try again.',
            default => 'Deplo does not answer. Check the server address in WHMCS and that Deplo is running, then try again.',
        }];
    }

    private function log(string $action, string $request, string $answer, bool $hasLink): void
    {
        if ($hasLink) {
            $answer = self::hideLinks($answer);
        }
        logModuleCall('deplo', $action, self::savable($this->hide($request)), self::savable($this->hide($answer)), '', [$this->key]);
    }

    private function hide(string $text): string
    {
        return str_replace($this->key, '[hidden]', $text);
    }

    /** The tables of WHMCS cannot hold an emoji: they cut the text there, or refuse it. */
    public static function savable(string $text): string
    {
        return preg_replace('~[\x{10000}-\x{10FFFF}]~u', '?', $text) ?? $text;
    }

    /** A login or activation link opens an account: it must not stay in a log. */
    public static function hideLinks(string $json): string
    {
        return preg_replace('~("(?:activation_)?url"\s*:\s*)"[^"]*"~', '$1"[hidden]"', $json);
    }
}
