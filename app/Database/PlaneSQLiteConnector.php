<?php

namespace App\Database;

use Illuminate\Database\Connectors\SQLiteConnector;
use PDO;

final class PlaneSQLiteConnector extends SQLiteConnector
{
    public function connect(array $config): PDO
    {
        $pdo = parent::connect($config);
        $pdo->createFunction('backtask_normalize', \App\Backtask\IssueSearch::normalize(...), 1, PDO::SQLITE_DETERMINISTIC);
        $pdo->createFunction('plane_pack_file_text', \App\AttachmentSearch\FoldedBody::pack(...), 1, PDO::SQLITE_DETERMINISTIC);
        $pdo->createFunction('plane_unpack_file_text', \App\AttachmentSearch\FoldedBody::unpack(...), 1, PDO::SQLITE_DETERMINISTIC);
        // The document store uses the same base64 transport for SQLite blobs and PostgreSQL bytea.
        $pdo->createFunction('encode', static fn (?string $bytes, string $format) =>
            $bytes === null ? null : match ($format) { 'base64' => base64_encode($bytes) }, 2);
        $pdo->createFunction('decode', static fn (?string $text, string $format) =>
            $text === null ? null : match ($format) { 'base64' => base64_decode($text, true) }, 2);
        $pdo->createFunction('octet_length', static fn (?string $bytes) => $bytes === null ? null : strlen($bytes), 1);
        return $pdo;
    }
}
