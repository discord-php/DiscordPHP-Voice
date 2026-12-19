<?php

declare(strict_types=1);

/*
 * This file is a part of the DiscordPHP project.
 *
 * Copyright (c) 2015-2022 David Cole <david.cole1340@gmail.com>
 * Copyright (c) 2020-present Valithor Obsidion <valithor@discordphp.org>
 * Copyright (c) 2025-present Alexandre Candeias (Sky) <sky@discordphp.org>
 *
 * This file is subject to the MIT license that is bundled
 * with this source code in the LICENSE.md file.
 */

/*
 * Mirrors the agent skills in .agents/skills (read by Codex, OpenCode and
 * GitHub Copilot) into .claude/skills (read by Claude Code).
 *
 *   php scripts/sync-agent-skills.php          copy, and remove stale mirrors
 *   php scripts/sync-agent-skills.php --check  exit 1 if the mirror is out of date
 *
 * Also checks that every SKILL.md has `name` and `description` frontmatter and
 * that `name` matches its directory.
 */

$root = dirname(__DIR__);
$source = $root.'/.agents/skills';
$target = $root.'/.claude/skills';
$check = in_array('--check', $argv, true);

/** @return array<string, string> relative path => absolute path */
function listFiles(string $dir): array
{
    if (! is_dir($dir)) {
        return [];
    }

    $files = [];
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
    foreach ($iterator as $file) {
        if ($file->isFile()) {
            $relative = str_replace('\\', '/', substr($file->getPathname(), strlen($dir) + 1));
            $files[$relative] = $file->getPathname();
        }
    }
    ksort($files);

    return $files;
}

$problems = [];

foreach (glob($source.'/*', GLOB_ONLYDIR) ?: [] as $skillDir) {
    $dirName = basename($skillDir);
    $skillFile = $skillDir.'/SKILL.md';
    if (! is_file($skillFile)) {
        $problems[] = ".agents/skills/{$dirName}: missing SKILL.md";
        continue;
    }

    $contents = str_replace("\r\n", "\n", (string) file_get_contents($skillFile));
    if (! preg_match('/\A---\n(.*?)\n---\n/s', $contents, $match)) {
        $problems[] = ".agents/skills/{$dirName}/SKILL.md: missing YAML frontmatter";
        continue;
    }
    if (! preg_match('/^name:\s*(\S+)\s*$/m', $match[1], $name)) {
        $problems[] = ".agents/skills/{$dirName}/SKILL.md: missing name";
    } elseif ($name[1] !== $dirName) {
        $problems[] = ".agents/skills/{$dirName}/SKILL.md: name '{$name[1]}' does not match directory";
    } elseif (! preg_match('/^[a-z0-9]+(-[a-z0-9]+)*$/', $name[1]) || strlen($name[1]) > 64) {
        $problems[] = ".agents/skills/{$dirName}/SKILL.md: name must be lowercase kebab-case, at most 64 characters";
    }
    if (! preg_match('/^description:\s*\S/m', $match[1])) {
        $problems[] = ".agents/skills/{$dirName}/SKILL.md: missing description";
    }
}

$sourceFiles = listFiles($source);
$targetFiles = listFiles($target);
$changes = [];

foreach ($sourceFiles as $relative => $path) {
    $wanted = (string) file_get_contents($path);
    if (! isset($targetFiles[$relative]) || file_get_contents($targetFiles[$relative]) !== $wanted) {
        $changes[] = "update .claude/skills/{$relative}";
        if (! $check) {
            $destination = $target.'/'.$relative;
            if (! is_dir(dirname($destination))) {
                mkdir(dirname($destination), 0777, true);
            }
            file_put_contents($destination, $wanted);
        }
    }
}

foreach ($targetFiles as $relative => $path) {
    if (! isset($sourceFiles[$relative])) {
        $changes[] = "remove .claude/skills/{$relative}";
        if (! $check) {
            unlink($path);
            $dir = dirname($path);
            while ($dir !== $target && is_dir($dir) && count(scandir($dir)) === 2) {
                rmdir($dir);
                $dir = dirname($dir);
            }
        }
    }
}

foreach ($problems as $problem) {
    fwrite(STDERR, "error: {$problem}\n");
}

if ($check) {
    foreach ($changes as $change) {
        fwrite(STDERR, "out of date: {$change}\n");
    }
    if ($changes !== []) {
        fwrite(STDERR, "Run `php scripts/sync-agent-skills.php` and commit the result.\n");
    }
    exit($problems === [] && $changes === [] ? 0 : 1);
}

foreach ($changes as $change) {
    echo $change, "\n";
}
echo $changes === [] ? "Skills already in sync.\n" : 'Synced '.count($changes)." file(s).\n";

exit($problems === [] ? 0 : 1);
