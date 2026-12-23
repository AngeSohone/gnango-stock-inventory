<?php
// A fake service for `make test-gateway`: says who it is and what the gateway forwarded. As account it also plays
// /api/v1/authz: the token `good` is a vendor of the shop named by X-Shop-Id, anything else is refused.
$service = getenv('SVC');
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if ($service === 'account' && $path === '/api/v1/authz') {
    if (($_SERVER['HTTP_AUTHORIZATION'] ?? '') !== 'Bearer good') { http_response_code(401); echo '{"code":"UNAUTHENTICATED"}'; return; }
    $shop = $_SERVER['HTTP_X_SHOP_ID'] ?? '';
    if ($shop === '') { http_response_code(422); echo '{"code":"INVALID_VALUE"}'; return; }
    header('X-Gnango-Shop-Id: '.$shop); header('X-Gnango-Role: vendor'); echo '{"role":"vendor"}'; return;
}
header('Content-Type: application/json');
echo json_encode(['service' => $service, 'path' => $path, 'shop' => $_SERVER['HTTP_X_GNANGO_SHOP_ID'] ?? null, 'role' => $_SERVER['HTTP_X_GNANGO_ROLE'] ?? null, 'auth' => $_SERVER['HTTP_AUTHORIZATION'] ?? null]);
