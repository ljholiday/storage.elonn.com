<?php

declare(strict_types=1);

final class StorageContractTest
{
    private int $passed = 0;
    private int $failed = 0;

    public function run(): void
    {
        echo "Running storage contract tests...\n\n";
        $this->testReadmeDefinesResourceBoundaries();
        $this->testReadmeDefinesIndependentIdentity();
        $this->report();
    }

    private function testReadmeDefinesResourceBoundaries(): void
    {
        echo "Testing Storage README defines Resource boundaries... ";
        $readme = file_get_contents(dirname(__DIR__) . '/README.md');
        if (is_string($readme)
            && str_contains($readme, 'Storage is the Resource byte service for Elonn.')
            && str_contains($readme, 'Storage does not own Paint documents')
            && str_contains($readme, 'Storage never returns internal filesystem paths')
        ) {
            $this->pass('Storage README defines the Resource boundary.');
            return;
        }

        $this->fail('Storage README did not define the required boundary.');
    }

    private function testReadmeDefinesIndependentIdentity(): void
    {
        echo "Testing Storage README defines independent Resource identity... ";
        $readme = file_get_contents(dirname(__DIR__) . '/README.md');
        if (is_string($readme)
            && str_contains($readme, 'Every independently created Resource receives an independent')
            && str_contains($readme, 'SHA-256 is byte integrity metadata and never determines Resource identity.')
            && str_contains($readme, 'Replacing or reuploading content creates a new Resource.')
        ) {
            $this->pass('Storage README defines independent Resource identity.');
            return;
        }

        $this->fail('Storage README did not define independent Resource identity.');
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

    private function report(): void
    {
        echo "\nPassed: {$this->passed}  Failed: {$this->failed}\n";
        if ($this->failed > 0) {
            exit(1);
        }
    }
}

(new StorageContractTest())->run();
