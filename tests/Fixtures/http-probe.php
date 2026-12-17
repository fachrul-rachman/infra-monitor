<?php

$path = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH);

switch ($path) {
    case '/redirect':
        header('Location: /healthy', true, 302);
        break;
    case '/unavailable':
        http_response_code(503);
        break;
    case '/slow':
        usleep(180_000);
        echo 'Controlled slow response.';
        break;
    case '/large':
        echo str_repeat('x', 80_000);
        break;
    case '/healthy':
        echo 'Controlled response.';
        break;
    default:
        http_response_code(404);
}
