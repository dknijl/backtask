<?php
/** Compare the frozen URL dispatch inventory with the native router without executing any controllers. */
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

$root = dirname(__DIR__, 2);
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (config('plane.runtime') !== 'native') {
    throw new RuntimeException('Select the native application for the route inventory.');
}
$routes = app('router')->getRoutes();
$source = fopen($root.'/docs/rewrite-inventory/backend.csv', 'r');
$header = fgetcsv($source, escape: '');
$details = in_array('--details', $argv, true);
$referenceFile = fopen($root.'/docs/rewrite-inventory/reference-methods.csv', 'r');
$referenceHeader = fgetcsv($referenceFile, escape: '');
$reference = [];
while (($values = fgetcsv($referenceFile, escape: '')) !== false) {
    $entry = array_combine($referenceHeader, $values);
    $reference[$entry['package']][$entry['pattern']][$entry['method']] = $entry;
}
fclose($referenceFile);
$missing = [];

if ($details) {
    fputcsv(STDOUT, ['package', 'pattern', 'method', 'matched_action', 'reference_dispatch', 'reference_handler', 'sample_method'], escape: '');
}
$matched = $probes = 0;
while (($record = fgetcsv($source, escape: '')) !== false) {
    $row = array_combine($header, $record);
    if (!str_starts_with($row['kind'], 'route:')) {
        continue;
    }
    $pattern = str_replace(['(?P<pk>[^/.]+)', '(?P<format>[a-z0-9]+)', '\\.', '/?$', '/$'],
        ['<uuid:pk>', '<format>', '.', '/', '/'], $row['contract']);
    $path = preg_replace_callback('/<([^>]+)>/', static function ($match): string {
        $variable = $match[1];
        return match (true) {
            str_starts_with($variable, 'uuid:'), in_array($variable, ['pk','estimate_point_id'], true) => '00000000-0000-4000-8000-000000000001',
            $variable === 'str:issue_identifier' => '1',
            $variable === 'drf_format_suffix:format' => '.json',
            str_contains($variable, 'format') => 'json',
            default => 'fixture',
        };
    }, $pattern);
    foreach (array_diff(explode('|', $row['methods_or_trigger']), ['HEAD', 'OPTIONS']) as $method) {
        $probes++;
        $entry = $reference[$row['work_package']][$row['contract']][$method] ?? throw new RuntimeException('Regenerate reference-methods.csv from the retained Django routes.');
        $sample = str_starts_with($method, 'ANY ') ? 'GET' : $method;
        try {
            $request = Request::create($path, $sample);
            $action = $routes->match($request)->getActionName();
            $matched++;
        } catch (MethodNotAllowedHttpException|NotFoundHttpException) {
            $action = '';
            $missing[$entry['reference_dispatch']] = 1 + ($missing[$entry['reference_dispatch']] ?? 0);
        }
        if ($details) {
            fputcsv(STDOUT, [$row['work_package'], $row['contract'], $method, $action, $entry['reference_dispatch'], $entry['reference_handler'], $sample], escape: '');
        }
    }
}
fclose($source);
fwrite(STDERR, sprintf("Reference method/path probes %d, native dispatch matches %d, unmatched %d.\n", $probes, $matched, $probes - $matched));
ksort($missing);
foreach ($missing as $classification => $count) {
    fwrite(STDERR, sprintf("  %s: %d unmatched.\n", $classification, $count));
}
