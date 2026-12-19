<?php

declare(strict_types=1);

/** Rehearse or apply a reviewed Resource identity manifest. */
require __DIR__ . '/bootstrap.php';

$mode = $argv[1] ?? '';
$planPath = $argv[2] ?? '';
if (!in_array($mode, ['rehearse', 'apply-development', 'rollback-development', 'verify-development',
    'apply-production', 'rollback-production', 'verify-production'], true)
    || !is_file($planPath) || (fileperms($planPath) & 0077) !== 0) {
    throw new RuntimeException('Use a private manifest with a supported migration mode.');
}
$plan = json_decode(file_get_contents($planPath), true, 512, JSON_THROW_ON_ERROR);
$scope = $plan['scope'];
if (!in_array($scope, ['development', 'production'], true) || $plan['exceptions'] !== []
    || ($mode !== 'rehearse' && !str_ends_with($mode, '-' . $scope))) {
    throw new RuntimeException('Manifest scope differs or the manifest has unresolved exceptions.');
}

$databases = [];
if ($mode === 'rehearse') {
    $root = $argv[3] ?? '';
    $socket = $root . '/db.sock';
    if (!is_dir($root . '/resources') || !file_exists($root . '/demo-ledger.json') || filetype($socket) !== 'socket') {
        throw new RuntimeException('Expected an isolated restore directory.');
    }
    $resourceRoot = $root . '/resources';
    $demoFile = $root . '/demo-ledger.json';
    foreach (['storage', 'api', 'messages', 'world', 'paint'] as $service) {
        $databases[$service] = new PDO("mysql:unix_socket=$socket;dbname=rehearsal_$service;charset=utf8mb4", 'root', '', [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        if ($scope === 'production') {
            $databases[$service]->exec("SET SESSION time_zone = '+00:00'");
        }
    }
} else {
    $suffix = $scope === 'production' ? 'com' : 'local';
    $prefix = $scope === 'production' ? 'ljholida_elonn_' : 'elonn_';
    $configuration = config('storage', $suffix);
    $resourceRoot = $configuration['storage']['resource_path'];
    $demoFile = CHECKOUTS . "/demo.elonn.$suffix/storage/narration-audio-ledger.json";
    $databases['storage'] = migrationDatabase($configuration, $prefix, false);
    foreach (['api', 'messages', 'world', 'paint'] as $service) {
        $databases[$service] = migrationDatabase(config($service, $suffix), $prefix, false);
    }
    foreach (['storage', 'api', 'messages', 'world', 'paint', 'demo'] as $service) {
        if (!str_starts_with($mode, 'verify-')
            && !is_file(CHECKOUTS . "/$service.elonn.$suffix/public/.resource-migration-pause")) {
            throw new RuntimeException('Pause web writes before migration.');
        }
    }
}
if (!is_dir($resourceRoot) || !is_file($demoFile)) {
    throw new RuntimeException('Resource storage and the Demo ledger must be present.');
}
$lock = fopen($planPath . '.lock', 'c');
if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
    throw new RuntimeException('This manifest is in use.');
}
$identity = [
    'storage_resources' => ['id'],
    'message_thread_messages' => ['id'],
    'paint_documents' => ['id'],
    'paint_document_search_index' => ['document_id'],
    'world_member_state' => ['member_id','runtime','hostname'],
    'world_member_threads' => ['thread_id'],
    'identity_object_references' => ['id'],
];
$tables = [
    'storage_resources' => 'storage',
    'message_thread_messages' => 'messages',
    'paint_documents' => 'paint',
    'paint_document_search_index' => 'paint',
    'world_member_state' => 'world',
    'world_member_threads' => 'world',
    'identity_object_references' => 'api',
];
foreach ($plan['api_archive'] ?? [] as $archive) {
    if ($archive['messages'] === [] || count($archive['messages']) !== count($archive['current_references'])) {
        throw new RuntimeException('Legacy API archive requires evidence of current Message access.');
    }
    $plan['changes'][] = [
        'service' => 'api', 'table' => 'identity_object_references',
        'before' => $archive['original'], 'after' => null,
    ];
}
function column(string $field): string {
    if (!preg_match('/^[a-z][a-z_0-9]*$/D', $field)) throw new RuntimeException('Unexpected SQL identifier');
    return "`$field`";
}
function keysFor(array $row, array $keyFields): array {
    return array_map(static fn($name) => $row[$name], $keyFields);
}
function writeIfChanged(PDO $pdo, array $change, array $identity, array $tables, bool $inverse): bool {
    $table = $change['table'];
    $service = $tables[$table] ?? throw new RuntimeException('Unknown table');
    if ($service !== $change['service']) throw new RuntimeException('Unknown table owner');
    $sqlTable = column($table);
    $from = $change[$inverse ? 'after' : 'before'];
    $to = $change[$inverse ? 'before' : 'after'];
    $fields = $identity[$table];
    $where = implode(' AND ', array_map(static fn($key) => column($key) . ' = ?', $fields));
    $get = $pdo->prepare("SELECT * FROM $sqlTable WHERE $where FOR UPDATE");
    $fromKey = keysFor($from ?? $to, $fields);
    $toKey = keysFor($to ?? $from, $fields);
    $get->execute($fromKey);
    $actual = $get->fetch() ?: null;
    if ($fromKey !== $toKey) {
        $get->execute($toKey);
        $destination = $get->fetch() ?: null;
        if ($actual === null && $destination === $to) return false;
        if ($destination !== null) throw new RuntimeException("Destination collision in $table");
    } elseif ($actual === $to) {
        return false;
    }
    if ($actual !== $from) throw new RuntimeException("Source row has changed in $table");
    if ($from === null) {
        $columns = implode(', ', array_map('column', array_keys($to)));
        $values = implode(', ', array_fill(0, count($to), '?'));
        $pdo->prepare("INSERT INTO $sqlTable ($columns) VALUES ($values)")->execute(array_values($to));
    } elseif ($to === null) {
        $pdo->prepare("DELETE FROM $sqlTable WHERE $where")->execute($fromKey);
    } else {
        $assignments = implode(', ', array_map(static fn($key) => column($key) . ' = ?', array_keys($to)));
        $pdo->prepare("UPDATE $sqlTable SET $assignments WHERE $where")->execute([...array_values($to), ...$fromKey]);
    }
    $get->execute($toKey);
    if (($get->fetch() ?: null) !== $to) throw new RuntimeException("Row verification failed for $table");
    return true;
}
function resourcePath(string $root, string $key): string {
    if (!preg_match('#^[a-f0-9]{2}/[a-f0-9]{32,64}/original$#D', $key)) throw new RuntimeException('Unexpected byte path');
    return "$root/$key";
}
function validateFile(string $bytes, array $file): void {
    if (strlen($bytes) !== (int)$file['length'] || hash('sha256', $bytes) !== $file['sha256']) {
        throw new RuntimeException('Byte verification failed');
    }
}
function migrate(array $databases, array $plan, string $root, string $demoFile, array $identity, array $tables, bool $inverse): array {
    $changes = 0;
    $files = 0;
    if (!$inverse) {
        foreach ($plan['files'] as $key => $file) {
            $path = resourcePath($root, $key);
            if (is_file($path)) {
                validateFile(file_get_contents($path), $file);
                continue;
            }
            $bytes = isset($file['source']) ? file_get_contents(resourcePath($root, $file['source']))
                : base64_decode($file['recovered_base64'], true);
            validateFile($bytes, $file);
            if (!is_dir(dirname($path)) && !mkdir(dirname($path), 0775, true)) throw new RuntimeException('Cannot stage file');
            if (file_put_contents($path, $bytes, LOCK_EX) !== strlen($bytes)) throw new RuntimeException('Cannot write byte file');
            chmod($path, 0664);
            validateFile(file_get_contents($path), $file);
            $files++;
        }
    }
    try {
        foreach ($databases as $pdo) $pdo->beginTransaction();
        $currentReference = $databases['api']->prepare('SELECT * FROM identity_object_references WHERE id = ? FOR UPDATE');
        foreach ($plan['api_archive'] ?? [] as $entry) {
            foreach ($entry['current_references'] as $reference) {
                $currentReference->execute([$reference['id']]);
                if ($currentReference->fetch() !== $reference) {
                    throw new RuntimeException('Current API access evidence changed.');
                }
            }
        }
        $items = $inverse ? array_reverse($plan['changes']) : $plan['changes'];
        foreach ($items as $item) {
            $changes += writeIfChanged($databases[$item['service']], $item, $identity, $tables, $inverse) ? 1 : 0;
        }
        $demoBefore = $plan['demo'][$inverse ? 'after' : 'before'];
        $demoAfter = $plan['demo'][$inverse ? 'before' : 'after'];
        $current = file_get_contents($demoFile);
        if ($current !== $demoAfter) {
            if ($current !== $demoBefore) throw new RuntimeException('Demo ledger changed');
            replaceLedger($demoFile, $demoAfter);
            $changes++;
        }
        foreach ($databases as $pdo) $pdo->commit();
    } catch (Throwable $cause) {
        foreach ($databases as $pdo) if ($pdo->inTransaction()) $pdo->rollBack();
        throw $cause;
    }
    if ($inverse) {
        foreach ($plan['files'] as $key => $file) {
            $path = resourcePath($root, $key);
            if (is_file($path)) {
                validateFile(file_get_contents($path), $file);
                if (!unlink($path)) throw new RuntimeException('Cannot remove rehearsal file');
                $files++;
            }
        }
    }
    return ['rows_and_demo_ledger' => $changes, 'files' => $files];
}
function verify(array $databases, array $plan, string $root, bool $after): array {
    $pdo = $databases['storage'];
    $storage = $pdo->query("SELECT * FROM storage_resources WHERE status='active'")->fetchAll();
    foreach ($storage as $row) validateFile(file_get_contents(resourcePath($root, $row['storage_key'])),
        ['length'=>$row['byte_length'],'sha256'=>$row['sha256']]);
    $countLegacy = (int)$pdo->query("SELECT COUNT(*) FROM storage_resources WHERE id LIKE 'storage.elonn:sha256:%'")->fetchColumn();
    if ($countLegacy !== ($after ? 0 : count($plan['legacy']))) throw new RuntimeException('Legacy Storage count differs');
    if ($after) {
        foreach ([
            ['api', 'identity_object_references', 'address'],
            ['storage', 'storage_resources','replaces_resource_id'],
            ['messages', 'message_thread_messages','address'],
            ['paint', 'paint_documents','source_resource_id'],
            ['paint', 'paint_documents','preview_resource_id'],
            ['paint', 'paint_documents','graphics_resource_id'],
            ['paint', 'paint_document_search_index','source_resource_id'],
            ['paint', 'paint_document_search_index','preview_resource_id'],
        ] as [$service, $table, $column]) {
            if ((int)$databases[$service]->query("SELECT COUNT(*) FROM $table WHERE $column LIKE 'storage.elonn:sha256:%'")->fetchColumn() !== 0) {
                throw new RuntimeException('Legacy relation remains');
            }
        }
        $restored = 0;
        foreach ($plan['splits'] as $entry) {
            if (!isset($entry['paint'])) continue;
            $field = column($entry['field']);
            $query = $databases['paint']->prepare("SELECT id FROM paint_documents WHERE owner = ? AND id = ? AND $field = ?");
            $query->execute([$entry['owner'], $entry['paint'], $entry['new']]);
            $resource = $pdo->prepare("SELECT id FROM storage_resources WHERE owner = ? AND id = ? AND status = 'active'");
            $resource->execute([$entry['owner'], $entry['new']]);
            if ($query->fetchColumn() !== $entry['paint'] || $resource->fetchColumn() !== $entry['new']) {
                throw new RuntimeException('Recovered Paint ownership or access differs');
            }
            $restored++;
        }
    }
    return ['active_files_verified' => count($storage), 'legacy_resources' => $countLegacy, 'paint_fields_restored' => $restored ?? 0];
}
function replaceLedger(string $file, string $contents): void
{
    $temporary = tempnam(dirname($file), 'resource-migration-');
    if ($temporary === false) throw new RuntimeException('Cannot stage Demo ledger');
    try {
        if (file_put_contents($temporary, $contents) !== strlen($contents)
            || !chmod($temporary, fileperms($file) & 0777)
            || file_get_contents($temporary) !== $contents
            || !rename($temporary, $file)) {
            throw new RuntimeException('Cannot replace Demo ledger');
        }
    } finally {
        if (is_file($temporary)) unlink($temporary);
    }
}

switch ($mode) {
    case 'rehearse':
        $before = verify($databases, $plan, $resourceRoot, false);
        $applied = migrate($databases, $plan, $resourceRoot, $demoFile, $identity, $tables, false);
        $after = verify($databases, $plan, $resourceRoot, true);
        $rerun = migrate($databases, $plan, $resourceRoot, $demoFile, $identity, $tables, false);
        if (array_sum($rerun) !== 0) throw new RuntimeException('Rerun changed migrated state');
        $rollback = migrate($databases, $plan, $resourceRoot, $demoFile, $identity, $tables, true);
        $rolledBack = verify($databases, $plan, $resourceRoot, false);
        if ($before !== $rolledBack || $applied !== $rollback) throw new RuntimeException('Rollback result differs');
        $result = compact('before','applied','after','rerun','rollback','rolledBack');
        break;
    case 'verify-development':
    case 'verify-production':
        $result = verify($databases, $plan, $resourceRoot, true);
        break;
    default:
        $inverse = str_starts_with($mode, 'rollback-');
        $result = [
            'changes' => migrate($databases, $plan, $resourceRoot, $demoFile, $identity, $tables, $inverse),
            'verified' => verify($databases, $plan, $resourceRoot, !$inverse),
        ];
}
echo json_encode($result, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . PHP_EOL;
