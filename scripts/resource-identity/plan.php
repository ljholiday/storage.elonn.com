<?php

declare(strict_types=1);

use App\Paint\PreviewImage;
use App\Paint\SourceDocument;
use App\State\ResourceIdentityMigration;
use App\Storage\ResourceIdentity;

require __DIR__ . '/bootstrap.php';
require CHECKOUTS . '/paint.elonn.local/src/Paint/SourceDocument.php';
require CHECKOUTS . '/paint.elonn.local/src/Paint/PreviewImage.php';
require CHECKOUTS . '/world.elonn.local/src/State/ResourceIdentityMigration.php';

function legacyStorage(?string $id): bool {
    return $id !== null && preg_match('/^storage\.elonn:sha256:[0-9a-f]{64}$/D', $id) === 1;
}
function legacyFind(string $id): bool {
    return preg_match('/^(web_result:[0-9a-f]{24}:(source|thumbnail)|resource:(oembed:)?[0-9a-f]{16}:[a-z0-9:_-]+)$/D', $id) === 1;
}
function keyFor(string $id): string {
    $suffix = substr($id, strlen('resource:'));
    return substr($suffix, 0, 2) . '/' . $suffix . '/original';
}
function verifyBytes(string $bytes, array $resource): void {
    if (strlen($bytes) !== (int)$resource['byte_length'] || hash('sha256', $bytes) !== $resource['sha256']) {
        throw new RuntimeException('Resource byte verification failed');
    }
}
function encode(mixed $data): string {
    return json_encode($data, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
}
$config = config('storage');
$root = $config['storage']['resource_path'];
$db = ['storage' => developmentDatabase($config)];
foreach (['api','messages','paint','world'] as $service) $db[$service] = developmentDatabase(config($service));
$rows = array_column($db['storage']->query('SELECT * FROM storage_resources ORDER BY id')->fetchAll(), null, 'id');
$usedIds = array_fill_keys(array_keys($rows), true);
$newId = static function () use (&$usedIds): string {
    do { $id = ResourceIdentity::generate(); } while (isset($usedIds[$id]));
    $usedIds[$id] = true;
    return $id;
};
$plan = ['scope' => 'development', 'legacy' => [], 'changes' => [], 'splits' => [], 'files' => [], 'exceptions' => [], 'find_snapshots' => [], 'provenance_notes' => []];
$addChange = static function (string $service, string $table, ?array $before, ?array $after) use (&$plan): void {
    if ($before !== $after) $plan['changes'][] = compact('service','table','before','after');
};
$mapping = [];
foreach ($rows as $id => $row) if (legacyStorage($id)) $mapping[$id] = $newId();
$plan['legacy'] = $mapping;
foreach ($rows as $id => $before) {
    $after = $before;
    if (isset($mapping[$id])) {
        $after['id'] = $mapping[$id];
        $after['storage_key'] = keyFor($after['id']);
        if ($after['status'] === 'active') {
            $bytes = file_get_contents($root . '/' . $before['storage_key']);
            verifyBytes($bytes, $before);
            $plan['files'][$after['storage_key']] = ['source' => $before['storage_key'], 'sha256' => $before['sha256'], 'length' => $before['byte_length']];
        }
    }
    $predecessor = $before['replaces_resource_id'];
    if ($predecessor !== null) {
        if (!isset($rows[$predecessor])) throw new RuntimeException('Unknown Storage predecessor');
        $after['replaces_resource_id'] = $mapping[$predecessor] ?? $predecessor;
        if (isset($mapping[$predecessor]) && $before['owner'] !== $rows[$predecessor]['owner']) {
            $plan['provenance_notes'][] = [
                'kind' => 'observed_collapsed_predecessor',
                'successor' => $id,
                'predecessor' => $predecessor,
                'evidence' => 'Preserve the recorded edge to its migrated Storage row. The edge documents the observed legacy lineage and does not assert common ownership or share access.',
            ];
        }
    }
    $addChange('storage', 'storage_resources', $before, $after);
}
$legacyApi = (int)$db['api']->query("SELECT COUNT(*) FROM identity_object_references WHERE address LIKE 'storage.elonn:sha256:%'")->fetchColumn();
if ($legacyApi !== 0) $plan['exceptions'][] = ['legacy_api_references'=>$legacyApi];
$staged = static function (array $before, string $id, ?string $recovered = null) use ($root, &$plan): array {
    $after = $before;
    $after['id'] = $id;
    $after['storage_key'] = keyFor($id);
    $bytes = $recovered ?? file_get_contents($root . '/' . $before['storage_key']);
    verifyBytes($bytes, $before);
    $entry = ['sha256' => $before['sha256'], 'length' => $before['byte_length']];
    $plan['files'][$after['storage_key']] = $recovered === null
        ? $entry + ['source' => $before['storage_key']]
        : $entry + ['recovered_base64' => base64_encode($bytes)];
    return $after;
};
$messageAddresses = [];
foreach ($db['messages']->query('SELECT * FROM message_thread_messages ORDER BY created_at, id') as $before) {
    $old = $before['address'];
    if (!legacyStorage($old)) continue;
    $resource = $rows[$old] ?? throw new RuntimeException('Missing Message Resource');
    $after = $before;
    $owner = 'member:' . $before['sender_identity_user_id'];
    if ($resource['status'] !== 'active' || $resource['created_by_service'] !== 'messages.elonn' || $resource['owner'] !== $owner) {
        $plan['exceptions'][] = ['message' => $before['id'], 'reason' => 'Storage owner, provenance, or status differs'];
        continue;
    }
    if (isset($messageAddresses[$old])) {
        $replacement = $staged($resource, $newId());
        $replacement['created_at'] = $before['created_at'];
        $replacement['modified_at'] = $before['updated_at'] ?? $before['created_at'];
        $replacement['replaces_resource_id'] = $mapping[$resource['replaces_resource_id']] ?? $resource['replaces_resource_id'];
        $after['address'] = $replacement['id'];
        $addChange('storage', 'storage_resources', null, $replacement);
        $plan['splits'][] = ['old' => $old, 'new' => $replacement['id'], 'message' => $before['id'], 'reason' => 'Distinct Message creation'];
    } else {
        $after['address'] = $mapping[$old];
    }
    $messageAddresses[$old] = true;
    $addChange('messages', 'message_thread_messages', $before, $after);
}
$paintMappings = [];
$currentPaint = $db['paint']->query('SELECT * FROM paint_documents ORDER BY id')->fetchAll();
foreach ($currentPaint as $before) {
    $after = $before;
    foreach (['source_resource_id','preview_resource_id','graphics_resource_id'] as $field) {
        $old = $before[$field];
        if (!legacyStorage($old)) continue;
        $resource = $rows[$old] ?? throw new RuntimeException('Missing Paint Resource');
        if ($resource['created_by_service'] !== 'paint.elonn') {
            $plan['exceptions'][] = ['paint' => $before['id'], 'field' => $field, 'reason' => 'Unexpected Storage provenance'];
            continue;
        }
        if ($resource['status'] === 'deleted' && $before['deleted_at'] === null) {
            $source = SourceDocument::empty((int)$before['width'], (int)$before['height']);
            $bytes = match ($field) {
                'source_resource_id' => $source,
                'preview_resource_id' => PreviewImage::fromSource($source),
                default => throw new RuntimeException('No verified recovery rule for deleted graphics'),
            };
            $replacement = $staged($resource, $newId(), $bytes);
            $replacement['owner'] = $before['owner'];
            $replacement['status'] = 'active';
            $replacement['deleted_at'] = null;
            $replacement['created_at'] = $before['created_at'];
            $replacement['modified_at'] = $before['modified_at'];
            $replacement['replaces_resource_id'] = null;
            if ($resource['replaces_resource_id'] !== null) {
                $plan['exceptions'][] = ['paint' => $before['id'], 'field' => $field, 'reason' => 'Recovered empty creation has prior lineage requiring review'];
            }
            $after[$field] = $replacement['id'];
            $addChange('storage', 'storage_resources', null, $replacement);
            $plan['splits'][] = ['old' => $old, 'new' => $replacement['id'], 'paint' => $before['id'], 'field' => $field,
                'owner' => $replacement['owner'], 'reason' => 'Independent document creation, exact reproduced bytes'];
        } else {
            if ($resource['owner'] !== $before['owner']) {
                $plan['provenance_notes'][] = ['paint' => $before['id'], 'field' => $field, 'resource' => $old,
                    'reason' => 'Preserve existing Storage owner and Paint owner independently.',
                    'owners' => [$resource['owner'], $before['owner']]];
            }
            $after[$field] = $mapping[$old];
        }
        $paintMappings[$before['id']][$field][$old] = $after[$field];
    }
    $addChange('paint', 'paint_documents', $before, $after);
}
foreach ($db['paint']->query('SELECT * FROM paint_document_search_index ORDER BY document_id') as $before) {
    $after = $before;
    foreach (['source_resource_id','preview_resource_id'] as $field) {
        $old = $before[$field];
        if (!legacyStorage($old)) continue;
        if (!isset($paintMappings[$before['document_id']][$field][$old])) {
            $plan['exceptions'][] = ['paint_index' => $before['document_id'], 'field' => $field, 'reason' => 'Index does not match the document Resource'];
            continue;
        }
        $after[$field] = $paintMappings[$before['document_id']][$field][$old];
    }
    $addChange('paint', 'paint_document_search_index', $before, $after);
}
$demoFile = CHECKOUTS . '/demo.elonn.local/storage/narration-audio-ledger.json';
$demoBefore = file_get_contents($demoFile);
$demo = json_decode($demoBefore, false, 512, JSON_THROW_ON_ERROR);
$countDemo = 0;
foreach ($demo->beats as $beat) {
    $old = $beat->resource_id;
    if (!legacyStorage($old)) continue;
    if (($rows[$old]['created_by_service'] ?? null) !== 'demo.elonn' || $rows[$old]['status'] !== 'active') {
        throw new RuntimeException('Unexpected narration Resource');
    }
    $beat->resource_id = $mapping[$old];
    $countDemo++;
}
$plan['demo'] = ['before' => $demoBefore, 'after' => encode($demo), 'updated_beats' => $countDemo];
foreach (['world_member_state', 'world_member_threads'] as $table) {
    foreach ($db['world']->query("SELECT * FROM $table") as $before) {
        $after = $before;
        $snapshot = json_decode($before['dataset_json'], false, 512, JSON_THROW_ON_ERROR);
        $resourceMap = [];
        $find = [];
        foreach ($snapshot->resources ?? [] as $resource) {
            $old = $resource->id ?? '';
            if (!is_string($old)) throw new RuntimeException('Expected Resource ID in World');
            if (legacyStorage($old)) {
                if (($rows[$old]['created_by_service'] ?? null) !== 'demo.elonn' || $rows[$old]['status'] !== 'active') {
                    throw new RuntimeException('World Storage Resource lacks an authorized mapping');
                }
                $resourceMap[$old] = $mapping[$old];
            } elseif (legacyFind($old)) {
                $find[$old] = $resourceMap[$old] = $newId();
            }
        }
        if ($resourceMap === []) continue;
        if ($find !== []) {
            $plan['find_snapshots'][] = ['table' => $table, 'snapshot' => $before['thread_id'] ?? $before['dataset_id'], 'ids' => $find,
                'reason' => 'Distinct saved interpretations unless copying is evidenced; all references inside a snapshot keep one identity'];
        }
        $after['dataset_json'] = ResourceIdentityMigration::rewrite($before['dataset_json'], $resourceMap);
        if (ResourceIdentityMigration::rewrite($after['dataset_json'], $resourceMap) !== $after['dataset_json']) throw new RuntimeException('World rewrite is not idempotent');
        $addChange('world', $table, $before, $after);
    }
}
echo encode($plan) . PHP_EOL;
