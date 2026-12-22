<?php

namespace App\Services\Ai\Eval;

use App\Models\EvalCase;
use Illuminate\Support\Facades\File;
use RuntimeException;

/**
 * Loads, validates, and optionally seeds JSONL evaluation datasets from eval/cases/.
 */
class EvalDatasetLoader
{
    public const REQUIRED_TOP_KEYS = ['case_key', 'category', 'language', 'turns', 'expected'];
    public const REQUIRED_EXPECTED_KEYS = ['intent', 'action', 'language'];

    /**
     * @return array{cases: list<array<string, mixed>>, errors: list<string>}
     */
    public function loadDirectory(?string $dir = null, ?string $categoryFilter = null): array
    {
        $path = $dir ?? base_path('eval/cases');
        if (! File::isDirectory($path)) {
            throw new RuntimeException("Eval dataset directory not found: {$path}");
        }

        $cases = [];
        $errors = [];
        $seenKeys = [];

        foreach (File::glob($path . DIRECTORY_SEPARATOR . '*.jsonl') as $file) {
            $lines = preg_split("/\r\n|\n|\r/", (string) File::get($file));
            foreach ($lines as $idx => $rawLine) {
                $line = trim($rawLine);
                if ($line === '') {
                    continue;
                }
                $lineNo = $idx + 1;
                $decoded = json_decode($line, true);
                if (! is_array($decoded)) {
                    $errors[] = basename($file) . ":{$lineNo} invalid JSON";
                    continue;
                }

                $lineErrors = $this->validateCase($decoded, basename($file) . ":{$lineNo}");
                if ($lineErrors !== []) {
                    $errors = array_merge($errors, $lineErrors);
                    continue;
                }

                $key = (string) $decoded['case_key'];
                if (isset($seenKeys[$key])) {
                    $errors[] = basename($file) . ":{$lineNo} duplicate case_key '{$key}'";
                    continue;
                }
                $seenKeys[$key] = true;

                if ($categoryFilter !== null && $categoryFilter !== '' && $decoded['category'] !== $categoryFilter) {
                    continue;
                }

                $cases[] = $decoded;
            }
        }

        return ['cases' => $cases, 'errors' => $errors];
    }

    /** @param list<array<string, mixed>> $cases */
    public function seedDatabase(array $cases): int
    {
        $count = 0;
        foreach ($cases as $case) {
            EvalCase::updateOrCreate(
                ['case_key' => $case['case_key']],
                [
                    'category' => (string) $case['category'],
                    'language' => (string) $case['language'],
                    'turns_json' => (array) $case['turns'],
                    'summary_json' => $case['summary'] ?? null,
                    'expected_json' => (array) $case['expected'],
                    'is_golden' => (bool) ($case['is_golden'] ?? false),
                ],
            );
            $count++;
        }

        return $count;
    }

    /**
     * @param array<string, mixed> $case
     * @return list<string>
     */
    private function validateCase(array $case, string $ref): array
    {
        $errors = [];
        foreach (self::REQUIRED_TOP_KEYS as $key) {
            if (! array_key_exists($key, $case)) {
                $errors[] = "{$ref} missing required field '{$key}'";
            }
        }
        if (isset($case['turns']) && (! is_array($case['turns']) || $case['turns'] === [])) {
            $errors[] = "{$ref} 'turns' must be a non-empty array";
        }
        if (isset($case['expected']) && is_array($case['expected'])) {
            foreach (self::REQUIRED_EXPECTED_KEYS as $ek) {
                if (! array_key_exists($ek, $case['expected']) || trim((string) $case['expected'][$ek]) === '') {
                    $errors[] = "{$ref} missing expected.{$ek}";
                }
            }
        } else {
            $errors[] = "{$ref} 'expected' must be an object";
        }

        return $errors;
    }
}
