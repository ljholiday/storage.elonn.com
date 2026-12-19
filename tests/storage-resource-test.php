<?php

declare(strict_types=1);

use App\Storage\ResourceStore;
use Dotenv\Dotenv;

define('BASE_PATH', dirname(__DIR__));
require dirname(__DIR__) . '/vendor/autoload.php';

final class StorageResourceTest
{
    private int $passed = 0;
    private int $failed = 0;
    private int $skipped = 0;
    /** @var array<string, mixed>|null */
    private ?array $config = null;

    public function run(): void
    {
        echo "Running storage Resource tests...\n\n";
        $this->testCreateReadMetadataAndContent();
        $this->testReplaceCreatesNewResource();
        $this->testDeleteRemovesActiveContent();
        $this->testCreateAssignsIndependentId();
        $this->testDuplicateContentKeepsIndependentOwners();
        $this->testIdenticalContentAcrossServicesRemainsIndependent();
        $this->testLegacyHashIdIsRejected();
        $this->testReuploadAfterDeleteCreatesNewId();
        $this->testListByOwner();
        $this->testDeliveryGrants();
        $this->report();
    }

    private function testCreateAssignsIndependentId(): void
    {
        echo "Testing Resource id is independent of content... ";
        [$store, $cleanup] = $this->store();
        if ($store === null) {
            $this->skip('Storage database is not configured for integration tests.');
            return;
        }

        try {
            $resource = $store->create('text/plain', 'identity-is-independent', 'member:1', 'storage.test');

            if (preg_match('/^resource:[a-f0-9]{32}$/', $resource['id']) === 1
                && $resource['sha256'] === hash('sha256', 'identity-is-independent')
            ) {
                $this->pass('Resource id is random; SHA-256 remains separate integrity metadata.');
                return;
            }

            $this->fail('Resource id or integrity metadata did not match the contract.');
        } finally {
            $cleanup();
        }
    }

    private function testDuplicateContentKeepsIndependentOwners(): void
    {
        echo "Testing identical content keeps independent Resource identities and owners... ";
        [$store, $cleanup] = $this->store();
        if ($store === null) {
            $this->skip('Storage database is not configured for integration tests.');
            return;
        }

        try {
            $first = $store->create('text/plain', 'same-bytes-twice', 'member:2', 'storage.test');
            $second = $store->create('text/plain', 'same-bytes-twice', 'member:3', 'storage.test');
            $third = $store->create('text/plain', 'same-bytes-twice', 'member:2', 'storage.test');
            $count = (int) $this->pdo($store)
                ->query("SELECT COUNT(*) FROM storage_resources WHERE created_by_service = 'storage.test' AND sha256 = '" . hash('sha256', 'same-bytes-twice') . "'")
                ->fetchColumn();

            if ($first['id'] !== $second['id']
                && $first['id'] !== $third['id']
                && $second['id'] !== $third['id']
                && $first['sha256'] === $second['sha256']
                && $first['sha256'] === $third['sha256']
                && $first['owner'] === 'member:2'
                && $second['owner'] === 'member:3'
                && $third['owner'] === 'member:2'
                && $count === 3
            ) {
                $this->pass('Identical bytes produced distinct Resources for the same and different owners.');
                return;
            }

            $this->fail('Identical bytes shared identity or ownership.');
        } finally {
            $cleanup();
        }
    }

    private function testLegacyHashIdIsRejected(): void
    {
        echo "Testing legacy hash-derived IDs are rejected... ";
        [$store, $cleanup] = $this->store();
        if ($store === null) {
            $this->skip('Storage database is not configured for integration tests.');
            return;
        }

        try {
            $legacyId = 'storage.elonn:sha256:' . hash('sha256', 'legacy-bytes');
            $this->insertLegacyRow($store, $legacyId, 'legacy-bytes');

            $metadata = $store->metadata($legacyId);
            $content = $store->content($legacyId);

            if ($metadata === null && $content === null) {
                $this->pass('Legacy ID cannot retrieve metadata or content.');
                return;
            }

            $this->fail('A legacy ID was accepted after migration.');
        } finally {
            $cleanup();
        }
    }

    private function testIdenticalContentAcrossServicesRemainsIndependent(): void
    {
        echo "Testing identical uploads across Services remain independent after deletion... ";
        [$store, $cleanup] = $this->store();
        if ($store === null) {
            $this->skip('Storage database is not configured for integration tests.');
            return;
        }

        try {
            $first = $store->create('text/plain', 'shared-bytes-across-services', 'member:5', 'paint.elonn');
            $second = $store->create('text/plain', 'shared-bytes-across-services', 'member:5', 'messages.elonn');
            $stmt = $this->pdo($store)->prepare('SELECT created_by_service FROM storage_resources WHERE id = :id');
            $stmt->execute(['id' => $first['id']]);
            $firstService = $stmt->fetchColumn();
            $stmt->execute(['id' => $second['id']]);
            $secondService = $stmt->fetchColumn();
            $deleted = $store->delete($first['id']);
            $remaining = $store->content($second['id']);

            if ($first['id'] !== $second['id']
                && $firstService === 'paint.elonn'
                && $secondService === 'messages.elonn'
                && $deleted
                && $store->metadata($first['id']) === null
                && $remaining !== null
                && $remaining['bytes'] === 'shared-bytes-across-services'
            ) {
                $this->pass('Distinct Services retained separate Resources and deleting one preserved the other.');
                return;
            }

            $this->fail('Identical Service uploads shared identity, provenance, or deletion lifecycle.');
        } finally {
            $cleanup();
        }
    }

    private function testReuploadAfterDeleteCreatesNewId(): void
    {
        echo "Testing re-upload after delete creates a new Resource identity... ";
        [$store, $cleanup] = $this->store();
        if ($store === null) {
            $this->skip('Storage database is not configured for integration tests.');
            return;
        }

        try {
            $resource = $store->create('text/plain', 'revive-me', 'member:4', 'storage.test');
            $store->delete($resource['id']);

            if ($store->metadata($resource['id']) !== null) {
                $this->fail('Resource remained retrievable immediately after delete.');
                return;
            }

            $newResource = $store->create('text/plain', 'revive-me', 'member:4', 'storage.test');
            $content = $store->content($newResource['id']);

            if ($newResource['id'] !== $resource['id']
                && $newResource['sha256'] === $resource['sha256']
                && $content !== null
                && $content['bytes'] === 'revive-me'
                && $store->metadata($resource['id']) === null
            ) {
                $this->pass('Re-uploading identical bytes created a new Resource.');
                return;
            }

            $this->fail('Re-upload reused a deleted Resource identity or lost its bytes.');
        } finally {
            $cleanup();
        }
    }

    private function testListByOwner(): void
    {
        echo "Testing listByOwner returns only that owner's active Resources... ";
        [$store, $cleanup] = $this->store();
        if ($store === null) {
            $this->skip('Storage database is not configured for integration tests.');
            return;
        }

        try {
            $mine = $store->create('text/plain', 'owner-a-1', 'member:list-a', 'storage.test');
            $store->create('text/plain', 'owner-a-2', 'member:list-a', 'storage.test');
            $other = $store->create('text/plain', 'owner-b-1', 'member:list-b', 'storage.test');
            $deleted = $store->create('text/plain', 'owner-a-3', 'member:list-a', 'storage.test');
            $store->delete($deleted['id']);

            $listed = $store->listByOwner('member:list-a');
            $ids = array_column($listed, 'id');

            if (count($listed) === 2
                && in_array($mine['id'], $ids, true)
                && !in_array($other['id'], $ids, true)
                && !in_array($deleted['id'], $ids, true)
            ) {
                $this->pass('listByOwner returned exactly that owner\'s active Resources.');
                return;
            }

            $this->fail('listByOwner did not scope correctly to owner and active status.');
        } finally {
            $cleanup();
        }
    }

    private function testDeliveryGrants(): void
    {
        echo "Testing scoped release grants... ";
        [$store, $cleanup] = $this->store();
        if ($store === null) {
            $this->skip('Storage database is not configured for integration tests.');
            return;
        }

        try {
            $resource = $store->create('text/plain', 'verified bytes', 'member:fixture', 'gallery.test');
            $id = $resource['id'];
            $creatorStream = $store->openContent($id, 'gallery.test');
            $creatorCanRead = $creatorStream !== null && stream_get_contents($creatorStream['file']) === 'verified bytes';
            if ($creatorStream !== null) {
                fclose($creatorStream['file']);
            }
            $denied = $store->openContent($id, 'sharing.test') === null;
            $foreignGrant = $store->setDeliveryGrant($id, 'foreign.test', 'sharing.test', true);
            $granted = $store->setDeliveryGrant($id, 'gallery.test', 'sharing.test', true);
            $grantedStream = $store->openContent($id, 'sharing.test');
            if ($grantedStream !== null) {
                fclose($grantedStream['file']);
            }
            $revoked = $store->setDeliveryGrant($id, 'gallery.test', 'sharing.test', false);
            if ($creatorCanRead && $denied && !$foreignGrant && $granted && $grantedStream !== null
                && $revoked && $store->openContent($id, 'sharing.test') === null) {
                $this->pass('Only the creator can grant release and revocation takes effect on the next retrieval.');
            } else {
                $this->fail('Custody grant boundaries were not preserved.');
            }
        } finally {
            $cleanup();
        }
    }

    private function insertLegacyRow(ResourceStore $store, string $id, string $bytes): void
    {
        $pdo = $this->pdo($store);
        $key = substr($id, strrpos($id, ':') + 1);
        $storageKey = substr($key, 0, 2) . '/' . $key . '/original';
        $root = $this->rootFor($store);
        $path = rtrim($root, '/') . '/' . $storageKey;
        @mkdir(dirname($path), 0775, true);
        file_put_contents($path, $bytes);

        $now = gmdate('Y-m-d H:i:s');
        $stmt = $pdo->prepare(
            'INSERT INTO storage_resources
                (id, media_type, byte_length, sha256, owner, created_by_service, replaces_resource_id, storage_key, status, created_at, modified_at, deleted_at)
             VALUES
                (:id, :media_type, :byte_length, :sha256, :owner, :created_by_service, NULL, :storage_key, :status, :created_at, :modified_at, NULL)'
        );
        $stmt->execute([
            'id' => $id,
            'media_type' => 'text/plain',
            'byte_length' => strlen($bytes),
            'sha256' => hash('sha256', $bytes),
            'owner' => 'member:legacy',
            'created_by_service' => 'storage.test',
            'storage_key' => $storageKey,
            'status' => 'active',
            'created_at' => $now,
            'modified_at' => $now,
        ]);
    }

    private function pdo(ResourceStore $store): \PDO
    {
        $property = new \ReflectionProperty(ResourceStore::class, 'pdo');
        $property->setAccessible(true);

        return $property->getValue($store);
    }

    private function rootFor(ResourceStore $store): string
    {
        $property = new \ReflectionProperty(ResourceStore::class, 'resourcePath');
        $property->setAccessible(true);

        return $property->getValue($store);
    }

    private function testCreateReadMetadataAndContent(): void
    {
        echo "Testing Resource create, metadata, and content... ";
        [$store, $cleanup] = $this->store();
        if ($store === null) {
            $this->skip('Storage database is not configured for integration tests.');
            return;
        }

        try {
            $resource = $store->create('image/png; charset=binary', 'png-bytes', '123', 'storage.test');
            $content = $store->content($resource['id']);

            if ($content !== null
                && $content['bytes'] === 'png-bytes'
                && $resource['type'] === 'image/png'
                && $resource['length'] === 9
                && $resource['sha256'] === hash('sha256', 'png-bytes')
                && $resource['owner'] === 'member:123'
                && !array_key_exists('path', $resource)
                && !array_key_exists('storage_key', $resource)
            ) {
                $this->pass('Resource metadata and bytes matched canonical shape.');
                return;
            }

            $this->fail('Resource metadata or content did not match expected values.');
        } finally {
            $cleanup();
        }
    }

    private function testReplaceCreatesNewResource(): void
    {
        echo "Testing Resource replacement preserves immutable content... ";
        [$store, $cleanup] = $this->store();
        if ($store === null) {
            $this->skip('Storage database is not configured for integration tests.');
            return;
        }

        try {
            $original = $store->create('text/plain', 'first', 'member:7', 'storage.test');
            $replacement = $store->replace($original['id'], 'text/plain', 'second', 'member:7', 'storage.test');
            $sameBytesReplacement = $store->replace($original['id'], 'text/plain', 'first', 'member:7', 'storage.test');
            $originalContent = $store->content($original['id']);
            $replacementContent = $store->content($replacement['id']);

            if ($original['id'] !== $replacement['id']
                && $original['id'] !== $sameBytesReplacement['id']
                && $sameBytesReplacement['replaces'] === $original['id']
                && $replacement['replaces'] === $original['id']
                && $originalContent !== null
                && $replacementContent !== null
                && $originalContent['bytes'] === 'first'
                && $replacementContent['bytes'] === 'second'
            ) {
                $this->pass('Replacement created a new Resource without mutating the original.');
                return;
            }

            $this->fail('Replacement mutated the original or omitted replacement metadata.');
        } finally {
            $cleanup();
        }
    }

    private function testDeleteRemovesActiveContent(): void
    {
        echo "Testing Resource delete removes active retrieval... ";
        [$store, $cleanup] = $this->store();
        if ($store === null) {
            $this->skip('Storage database is not configured for integration tests.');
            return;
        }

        try {
            $resource = $store->create('text/plain', 'delete-me', 'member:9', 'storage.test');
            $deleted = $store->delete($resource['id']);

            if ($deleted && $store->metadata($resource['id']) === null && $store->content($resource['id']) === null) {
                $this->pass('Deleted Resource is no longer retrievable.');
                return;
            }

            $this->fail('Deleted Resource remained active.');
        } finally {
            $cleanup();
        }
    }

    /**
     * @return array{0:ResourceStore|null,1:callable():void}
     */
    private function store(): array
    {
        $root = sys_get_temp_dir() . '/elonn-storage-test-' . bin2hex(random_bytes(8));
        mkdir($root, 0775, true);
        $config = $this->config();

        try {
            $database = $config['database'];
            $dsn = sprintf(
                'mysql:host=%s;port=%d;dbname=%s;charset=%s',
                $database['host'],
                $database['port'],
                $database['name'],
                $database['charset']
            );
            $pdo = new PDO($dsn, $database['username'], $database['password'], [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            ]);
            foreach (['001_create_storage_resources.sql', '002_widen_resource_id_columns.sql'] as $file) {
                $migration = file_get_contents(BASE_PATH . '/migrations/' . $file);
                if (is_string($migration)) {
                    $pdo->exec($migration);
                }
            }
            $pdo->beginTransaction();
        } catch (Throwable) {
            $this->removeDirectory($root);
            return [null, static function (): void {
            }];
        }

        return [
            new ResourceStore($pdo, $root),
            function () use ($root, $pdo): void {
                $pdo->rollBack();
                $this->removeDirectory($root);
            },
        ];
    }

    /** @return array<string, mixed> */
    private function config(): array
    {
        if ($this->config === null) {
            Dotenv::createImmutable(BASE_PATH)->safeLoad();
            $this->config = require BASE_PATH . '/config/config.php';
        }

        return $this->config;
    }

    private function removeDirectory(string $root): void
    {
        if (!is_dir($root)) {
            return;
        }
        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($files as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($root);
    }

    private function pass(string $message): void
    {
        $this->passed++;
        echo "PASS: {$message}\n";
    }

    private function fail(string $message): void
    {
        $this->failed++;
        echo "FAIL: {$message}\n";
    }

    private function skip(string $message): void
    {
        $this->skipped++;
        echo "SKIP: {$message}\n";
    }

    private function report(): void
    {
        echo "\nPassed: {$this->passed}  Failed: {$this->failed}  Skipped: {$this->skipped}\n";
        if ($this->failed > 0) {
            exit(1);
        }
    }
}

(new StorageResourceTest())->run();
