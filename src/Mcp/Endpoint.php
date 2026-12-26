<?php

declare(strict_types=1);

namespace App\Mcp;

class Endpoint
{
    public function handle(): void
    {
        header('Cache-Control: no-store');
        $password = getenv('MCP_PASSWORD');
        $authorization = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
        if (!is_string($password) || $password === '' || !str_starts_with($authorization, 'Bearer ')
            || !hash_equals($password, substr($authorization, 7))) {
            http_response_code(401);
            header('WWW-Authenticate: Bearer');
            return;
        }

        $origin = $_SERVER['HTTP_ORIGIN'] ?? null;
        if ($origin !== null) {
            $app = parse_url(APP_URL);
            $allowed = ($app['scheme'] ?? '') . '://' . ($app['host'] ?? '')
                . (isset($app['port']) ? ':' . $app['port'] : '');
            if ($origin !== $allowed) {
                http_response_code(403);
                return;
            }
        }

        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
            header('Allow: POST');
            http_response_code(405);
            return;
        }
        $version = $_SERVER['HTTP_MCP_PROTOCOL_VERSION'] ?? null;
        if ($version !== null && !in_array($version, ['2025-03-26', '2025-06-18'], true)) {
            http_response_code(400);
            return;
        }
        if (strtolower(trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '')[0])) !== 'application/json') {
            http_response_code(415);
            return;
        }
        $body = file_get_contents('php://input', false, null, 0, 1048577);
        if ($body === false || strlen($body) > 1048576) {
            http_response_code(413);
            return;
        }
        $response = (new Server())->dispatch($body);
        if ($response === null) {
            http_response_code(202);
            return;
        }
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($response, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    }
}
