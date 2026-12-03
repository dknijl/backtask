<?php
/**
 * Print every frozen UI contract against the three built reference manifests and today's native route collection.
 * This check boots the router without dispatching controllers or connecting to the database.
 */
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

$root = dirname(__DIR__, 2);
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (config('plane.runtime') !== 'native') {
    throw new RuntimeException('This audit requires the native runtime.');
}
$routes = app('router')->getRoutes();
$surfaces = ['web_route' => ['web', ''], 'space_route' => ['space', '/spaces'], 'admin_react_reference_route' => ['admin', '/god-mode']];
$references = [];
foreach ($surfaces as $kind => [$name, $prefix]) {
    $files = glob($root.'/apps/'.$name.'/build/client/assets/manifest-*.js');
    if (count($files) !== 1) {
        throw new RuntimeException("Build the reference {$name} client first.");
    }
    $text = file_get_contents($files[0]);
    $manifest = json_decode(rtrim(substr($text, strpos($text, '=') + 1), ";\r\n "), true, flags: JSON_THROW_ON_ERROR);
    foreach ($manifest['routes'] as $key => $route) {
        if ($key === 'root' || (!isset($route['path']) && empty($route['index']))) {
            continue;
        }
        $references[$kind][$prefix.'/'.ltrim($route['path'] ?? '', '/')] = $key;
    }
}

function variants(string $contract): array
{
    $uuid = '00000000-0000-4000-8000-000000000001';
    $values = ['workspaceSlug' => ['reference-team'], 'tabId' => ['overview', 'work-items'], 'profileViewId' => ['assigned','created','subscribed'], 'workItem' => ['REF-1'],
        'profileTabId' => ['general', 'preferences', 'security', 'notifications', 'api-tokens'],
        'globalViewId' => ['all-issues', 'assigned', 'created', 'subscribed', $uuid], 'section' => ['authentication', 'email', 'ai', 'image'],
        'provider' => ['github', 'gitlab', 'gitea', 'google'], 'anchor' => ['ref-board']];
    $paths = [$contract];
    preg_match_all('/:(\w+)/', $contract, $matches);
    foreach ($matches[1] as $field) {
        $next = [];
        foreach ($paths as $path) {
            foreach ($values[$field] ?? [$uuid] as $value) {
                $next[] = str_replace(':'.$field, $value, $path);
            }
        }
        $paths = $next;
    }
    return array_map(fn ($path) => str_replace('*', 'missing/deep', $path), $paths);
}

$source = fopen($root.'/docs/rewrite-inventory/frontend.csv', 'r');
$header = fgetcsv($source, escape: '');
fputcsv(STDOUT, ['kind', 'contract', 'source', 'reference_manifest_route', 'native_dispatch', 'native_route_names_or_patterns', 'unmatched_samples'], escape: '');
$seen = [];
while (($line = fgetcsv($source, escape: '')) !== false) {
    $row = array_combine($header, $line);
    ['kind' => $kind, 'contract' => $contract, 'current_source' => $file] = $row;
    if (!is_file($root.'/'.$file)) {
        throw new RuntimeException('Missing reference source '.$file);
    }
    $ref = $references[$kind][$contract] ?? '';
    if (isset($surfaces[$kind]) && !$ref) {
        throw new RuntimeException("Missing built reference route {$kind} {$contract}");
    }
    $seen[$kind][$contract] = true;
    $hits = $misses = [];
    $samples = variants($contract);
    foreach ($samples as $path) {
        if ($kind === 'live_controller') {
            // Live traffic is multiplexed by the managed HTTP gateway before Laravel dispatch.
            continue;
        }
        try {
            $matched = $routes->match(Request::create($path));
            $pattern = $matched->uri();
            if ($pattern === '{workspaceSlug}' && $contract !== '/:workspaceSlug') {
                $misses[] = $path.' (matched workspace slug)';
            } elseif (($matched->isFallback || $matched->getName() === 'web.not-found') && !str_contains($contract, '*')) {
                $misses[] = $path.' (generic fallback)';
            } else {
                $hits[] = $matched->getName() ?: $pattern;
            }
        } catch (NotFoundHttpException|MethodNotAllowedHttpException) {
            $misses[] = $path;
        }
    }
    $status = $kind === 'live_controller' ? 'gateway: separate probe' : (!$hits ? 'missing' : ($misses ? 'partial' : 'matched'));
    fputcsv(STDOUT, [$kind, $contract, $file, $ref, $status, implode('|', array_unique($hits)), implode('|', $misses)], escape: '');
}
foreach ($references as $kind => $paths) {
    if ($extra = array_diff_key($paths, $seen[$kind])) {
        throw new RuntimeException('Uninventoried reference URLs in '.$kind.': '.implode(', ', array_keys($extra)));
    }
}
