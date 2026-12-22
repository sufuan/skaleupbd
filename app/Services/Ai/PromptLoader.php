<?php

namespace App\Services\Ai;

use App\Models\PromptVersion;
use Illuminate\Support\Facades\File;
use InvalidArgumentException;

/**
 * Loads versioned prompt templates from the repository's prompts/ folder,
 * hashes them with SHA-256, and records/syncs their immutable snapshots in
 * prompt_versions so every ai_runs row is auditable and replayable.
 */
class PromptLoader
{
    public function pathFor(string $name, string $version = 'v1'): string
    {
        $cleanName = preg_replace('/[^a-z0-9_\-]/i', '', $name);
        $cleanVer = preg_replace('/[^a-z0-9_\-\.]/i', '', $version);

        return base_path("prompts/{$cleanName}/{$cleanVer}.md");
    }

    public function load(string $name, string $version = 'v1'): PromptVersion
    {
        $path = $this->pathFor($name, $version);
        if (! File::exists($path)) {
            throw new InvalidArgumentException("Prompt template not found: {$name}/{$version}");
        }

        $body = trim(File::get($path));
        $sha = hash('sha256', $body);

        $existing = PromptVersion::where('name', $name)
            ->where('version', $version)
            ->first();

        if ($existing) {
            if ($existing->sha256 !== $sha) {
                $existing->sha256 = $sha;
                $existing->body = $body;
                $existing->save();
            }

            return $existing;
        }

        return PromptVersion::create([
            'name' => $name,
            'version' => $version,
            'sha256' => $sha,
            'body' => $body,
            'is_active' => true,
        ]);
    }
}
