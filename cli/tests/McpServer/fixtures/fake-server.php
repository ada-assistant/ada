<?php

declare(strict_types=1);

// a minimal MCP server over stdio for the tests; `$argv[1]` picks a behaviour
$mode = $argv[1] ?? 'ok';
if ('mute' === $mode) {
    sleep(30);
    exit;
}

$answer = static function (mixed $id, array $result): void {
    echo json_encode(['jsonrpc' => '2.0', 'id' => $id, 'result' => $result])."\n";
};

while (false !== ($line = fgets(\STDIN))) {
    $message = json_decode($line, true);
    if (!is_array($message) || !isset($message['id'])) {
        continue;
    }

    switch ($message['method'] ?? '') {
        case 'initialize':
            echo json_encode(['jsonrpc' => '2.0', 'method' => 'notifications/message', 'params' => ['level' => 'info']])."\n";
            $answer($message['id'], ['protocolVersion' => '2025-06-18', 'capabilities' => ['tools' => new stdClass()], 'serverInfo' => ['name' => 'fake', 'version' => '1']]);
            break;
        case 'tools/list':
            if ('paged' === $mode && !isset($message['params']['cursor'])) {
                $answer($message['id'], ['tools' => [['name' => 'first', 'inputSchema' => ['type' => 'object']]], 'nextCursor' => 'next']);
                break;
            }
            $answer($message['id'], ['tools' => 'paged' === $mode ? [['name' => 'second', 'inputSchema' => ['type' => 'object']]] : [
                ['name' => 'echo', 'description' => "Echoes its text.\x07", 'inputSchema' => ['type' => 'object', 'properties' => ['text' => ['type' => 'string']]], 'annotations' => ['readOnlyHint' => true]],
                ['name' => 'a tool/with a very long name that does not fit the wire at all', 'inputSchema' => ['type' => 'object']],
                ['name' => 'fail', 'inputSchema' => ['type' => 'object']],
                ['name' => 'huge', 'inputSchema' => ['type' => 'object', 'description' => str_repeat('x', 20000)]],
                ['name' => 'slow', 'inputSchema' => ['type' => 'object']],
                'not a tool',
            ]]);
            break;
        case 'tools/call':
            $name = $message['params']['name'] ?? '';
            if ('slow' === $name) {
                sleep(30);
            }
            if ('fail' === $name) {
                $answer($message['id'], ['content' => [['type' => 'text', 'text' => 'it broke']], 'isError' => true]);
                break;
            }
            if ('echo' !== $name) {
                echo json_encode(['jsonrpc' => '2.0', 'id' => $message['id'], 'error' => ['code' => -32602, 'message' => 'Unknown tool']])."\n";
                break;
            }
            $answer($message['id'], ['content' => [['type' => 'text', 'text' => 'you said: '.($message['params']['arguments']['text'] ?? '')], ['type' => 'image', 'mimeType' => 'image/png', 'data' => 'AAAA']]]);
            break;
        default:
            echo json_encode(['jsonrpc' => '2.0', 'id' => $message['id'], 'error' => ['code' => -32601, 'message' => 'Method not found']])."\n";
    }
}
