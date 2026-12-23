<?php
// `make test-gateway`: every route of every PHP service, sent through the real gateway (Caddy) to fake services
// (fake-service.php): does it reach its own service, with the shop context from authz and never one the client forged?
// Exits 1 on any wrong route.
require '/app/vendor/autoload.php';
use Symfony\Component\Routing\Attribute\Route;
$routes = [];
foreach (['account', 'catalog', 'inventory', 'marketing', 'sales'] as $svc) {
    foreach (glob("/app/services/{$svc}/src/Interfaces/Api/*Controller.php") as $file) {
        $class = 'Gnango\\'.ucfirst($svc).'\\Interfaces\\Api\\'.basename($file, '.php');
        $rc = new ReflectionClass($class);
        $prefix = ($rc->getAttributes(Route::class)[0] ?? null)?->newInstance()->getPath() ?? '';
        foreach ($rc->getMethods() as $m) {
            foreach ($m->getAttributes(Route::class) as $a) {
                $r = $a->newInstance();
                foreach ($r->getMethods() ?: ['GET'] as $verb) {
                    $path = preg_replace('/\{[^}]+\}/', '0192e3a0-0000-7000-8000-0000000000a9', $prefix.$r->getPath());
                    $routes[] = [$verb, $path, $svc];
                }
            }
        }
    }
}
$bad = 0;
$open = '#^/api/v1/((me|meta|admin|authz)(/.*)?|shops/?|invitations/[^/]+/accept/?|public/.*)$#';
foreach ($routes as [$verb, $path, $svc]) {
    if ($path === '/api/v1/authz') { continue; }
    $ch = curl_init('http://127.0.0.1:8099'.$path);
    curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $verb, CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => [
        'Authorization: Bearer good', 'X-Shop-Id: 0192e3a0-0000-7000-8000-0000000000a1', 'X-Gnango-Role: owner', 'X-Gnango-Shop-Id: 0192e3a0-0000-7000-8000-0000000000ff']]);
    $body = json_decode((string) curl_exec($ch), true);
    $got = $body['service'] ?? ('HTTP '.curl_getinfo($ch, CURLINFO_HTTP_CODE));
    $shopRoute = preg_match($open, $path) !== 1 && !str_starts_with($path, '/media/');
    $context = $shopRoute ? [($body['shop'] ?? null) === '0192e3a0-0000-7000-8000-0000000000a1', ($body['role'] ?? null) === 'vendor'] : [($body['shop'] ?? null) === null, ($body['role'] ?? null) === null];
    if ($got !== $svc || in_array(false, $context, true)) {
        ++$bad;
        echo "BAD $verb $path -> $got (want $svc) shop=".json_encode($body['shop'] ?? null).' role='.json_encode($body['role'] ?? null)."\n";
    }
}
echo count($routes)." routes, $bad wrong\n";
$fail = $bad > 0;
// no token on a shop route: refused by account's authz before any service
$ch = curl_init('http://127.0.0.1:8099/api/v1/products'); curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => ['X-Shop-Id: x']]);
curl_exec($ch); $code = curl_getinfo($ch, CURLINFO_HTTP_CODE); echo "no token: $code\n"; $fail = $fail || $code !== 401;
$ch = curl_init('http://127.0.0.1:8099/api/v1/products'); curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CUSTOMREQUEST => 'OPTIONS', CURLOPT_HEADER => true, CURLOPT_HTTPHEADER => ['Origin: http://localhost:5173', 'Access-Control-Request-Method: GET']]);
$h = (string) curl_exec($ch); echo 'preflight: '.curl_getinfo($ch, CURLINFO_HTTP_CODE).' '.(preg_match('/access-control-allow-origin: (\S+)/i', $h, $m) ? $m[1] : 'no ACAO')."\n";
$ch = curl_init('http://127.0.0.1:8099/api/v1/me'); curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_HTTPHEADER => ['Origin: http://localhost:5173', 'Authorization: Bearer good']]);
$h = (string) curl_exec($ch); echo 'cors on answer: '.(preg_match('/access-control-allow-origin: (\S+)/i', $h, $m) ? $m[1] : 'none').' expose='.(preg_match('/access-control-expose-headers: ([^\r]+)/i', $h, $m) ? $m[1] : 'none')."\n";
$ch = curl_init('http://127.0.0.1:8099/api/v1/me'); curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_HTTPHEADER => ['Origin: https://evil.example', 'Authorization: Bearer good']]);
$h = (string) curl_exec($ch); $foreign = preg_match('/access-control-allow-origin/i', $h) === 1;
echo 'foreign origin: '.($foreign ? 'ALLOWED' : 'refused')."\n";
exit($fail || $foreign ? 1 : 0);
