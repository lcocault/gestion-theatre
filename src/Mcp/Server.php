<?php

declare(strict_types=1);

namespace App\Mcp;

class Server
{
    public function dispatch(string $body): ?array
    {
        try {
            $request = json_decode($body, false, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return $this->error(null, -32700, 'Parse error');
        }
        if (!is_object($request) || ($request->jsonrpc ?? null) !== '2.0'
            || !isset($request->method) || !is_string($request->method)
            || (isset($request->params) && !is_object($request->params))
            || (property_exists($request, 'id') && !is_string($request->id) && !is_int($request->id) && $request->id !== null)) {
            return $this->error(null, -32600, 'Invalid Request');
        }
        $hasId = property_exists($request, 'id');
        if (!$hasId) {
            return null;
        }
        $id = $request->id;
        $params = $request->params ?? new \stdClass();
        switch ($request->method) {
            case 'initialize':
                $version = $params->protocolVersion ?? '';
                $result = [
                    'protocolVersion' => in_array($version, ['2025-03-26', '2025-06-18'], true) ? $version : '2025-03-26',
                    'capabilities' => ['tools' => new \stdClass()],
                    'serverInfo' => ['name' => 'gestion-theatre', 'version' => '1.0.0'],
                ];
                break;
            case 'ping':
                $result = new \stdClass();
                break;
            case 'tools/list':
                $result = ['tools' => Tools::definitions()];
                break;
            case 'tools/call':
                if (!isset($params->name) || !is_string($params->name)
                    || (isset($params->arguments) && !is_object($params->arguments))) {
                    return $this->error($id, -32602, 'Invalid params');
                }
                try {
                    $value = (new Tools())->call($params->name, (array) ($params->arguments ?? new \stdClass()));
                    $result = ['content' => [['type' => 'text', 'text' => json_encode($value, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)]]];
                } catch (\InvalidArgumentException $e) {
                    $result = ['content' => [['type' => 'text', 'text' => $e->getMessage()]], 'isError' => true];
                } catch (\Throwable) {
                    $result = ['content' => [['type' => 'text', 'text' => 'Opération impossible.']], 'isError' => true];
                }
                break;
            default:
                return $this->error($id, -32601, 'Method not found');
        }
        return ['jsonrpc' => '2.0', 'id' => $id, 'result' => $result];
    }

    private function error(mixed $id, int $code, string $message): array
    {
        return ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $code, 'message' => $message]];
    }
}
