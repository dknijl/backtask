<?php
/** Run inside the native image with the synthetic legacy-domain fixture and a disposable S3 bucket. */
use Aws\S3\S3Client;
use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;
use GuzzleHttp\Promise\Utils;

require getcwd().'/vendor/autoload.php';
function check(bool $result, string $message): void {
    if (!$result) {
        throw new RuntimeException($message);
    }
}
$database = getenv('DB_DATABASE');
$bucket = getenv('AWS_S3_BUCKET_NAME');
check(str_starts_with($database, 'rewrite_') && str_starts_with($bucket, 'rewrite-'), 'A disposable fixture database and bucket are required.');
$db = new PDO('pgsql:host='.getenv('DB_HOST').';dbname='.$database, getenv('DB_USERNAME'), getenv('DB_PASSWORD'));
$s3 = new S3Client(['version' => 'latest', 'region' => getenv('AWS_REGION'), 'endpoint' => getenv('AWS_S3_ENDPOINT_URL'), 'use_path_style_endpoint' => true]);
if (!$s3->doesBucketExistV2($bucket)) {
    $s3->createBucket(['Bucket' => $bucket]);
}
$client = new Client(['base_uri' => getenv('APP_URL'), 'cookies' => new CookieJar(), 'allow_redirects' => false, 'http_errors' => false, 'timeout' => 15]);
$csrf = json_decode($client->get('/auth/get-csrf-token/')->getBody(), true, flags: JSON_THROW_ON_ERROR)['csrf_token'];
$headers = ['X-CSRFToken' => $csrf, 'Accept' => 'application/json'];
$login = $client->post('/auth/sign-in/', ['headers' => $headers, 'form_params' => ['email' => 'owner@example.test', 'password' => 'synthetic-fixture-password']]);
check($login->getStatusCode() === 302 && $client->get('/api/users/me/')->getStatusCode() === 200, 'Member login failed.');
$project = '00000000-0000-0000-0000-000000000014';
$issue = '00000000-0000-0000-0000-00000000001e';
$base = '/api/assets/v2/workspaces/rewrite-fixture/projects/'.$project.'/';
$bytes = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+j908AAAAASUVORK5CYII=');
$response = $client->post($base, ['headers' => $headers, 'json' => ['entity_type' => 'ISSUE_ATTACHMENT', 'entity_identifier' => $issue,
    'name' => 'legacy-互換.png', 'size' => strlen($bytes), 'type' => 'image/png']]);
check($response->getStatusCode() === 200, 'Could not issue the upload.');
$asset = json_decode($response->getBody(), true, flags: JSON_THROW_ON_ERROR);
$upload = $asset['upload_data'];
$response = $client->post($upload['url'], ['multipart' => [
    ['name' => 'key', 'contents' => $upload['fields']['key']],
    ['name' => 'file', 'filename' => 'image.png', 'contents' => $bytes],
]]);
check($response->getStatusCode() === 204, 'S3 upload failed with HTTP '.$response->getStatusCode());
check((string) $s3->getObject(['Bucket' => $bucket, 'Key' => $upload['fields']['key']])['Body'] === $bytes, 'Stored object bytes changed.');
check($client->patch($asset['asset_url'], ['headers' => $headers])->getStatusCode() === 204, 'Could not confirm the object.');
$read = $client->get($asset['asset_url']);
check($read->getStatusCode() === 302, 'The legacy download redirect is missing.');
$signed = $read->getHeaderLine('Location');
$content = $client->get($signed);
check($content->getStatusCode() === 200 && (string) $content->getBody() === $bytes && str_contains($content->getHeaderLine('Content-Disposition'), 'attachment'), 'Download bytes or headers differ.');
echo "Confirmed protected upload and signed download via HTTP and independent S3 object read.\n";

$list = "/api/v1/workspaces/rewrite-fixture/projects/$project/work-items/";
$prefix = 'concurrency-'.bin2hex(random_bytes(5));
$promises = [];
for ($n = 0; $n < 8; $n++) {
    $promises[] = $client->postAsync($list, ['headers' => ['X-Api-Key' => 'fixture-key-owner'], 'json' => ['name' => "$prefix-$n"]]);
}
$numbers = [];
foreach (Utils::unwrap($promises) as $created) {
    check($created->getStatusCode() === 201, 'Concurrent issue creation failed with HTTP '.$created->getStatusCode());
    $numbers[] = json_decode($created->getBody(), true, flags: JSON_THROW_ON_ERROR)['sequence_id'];
}
sort($numbers);
check($numbers === range($numbers[0], $numbers[0] + 7), 'Concurrent issue sequence allocation differs.');
$query = $db->prepare('SELECT count(*) FROM issues i JOIN issue_sequences s ON s.issue_id=i.id AND s.sequence=i.sequence_id JOIN issue_activities a ON a.issue_id=i.id WHERE i.name LIKE ? AND i.project_id=?');
$query->execute([$prefix.'-%', $project]);
check((int) $query->fetchColumn() === 8, 'Concurrent writes lost their sequence or history.');
echo "Eight concurrent HTTP creates committed contiguous numbers and eight matching activity rows.\n";

$db->beginTransaction();
// A separate HTTP request must observe the committed revocation.
$membership = $db->prepare("UPDATE project_members SET is_active=? WHERE member_id='00000000-0000-0000-0000-000000000001' AND project_id=?");
$membership->execute(['false', $project]);
$db->commit();
try {
    check($client->get($signed)->getStatusCode() === 403, 'Revoked member can still read the protected download.');
    echo "Revocation denied the previously issued signed URL.\n";
} finally {
    $membership->execute(['true', $project]);
}
