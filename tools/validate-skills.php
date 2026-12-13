<?php

declare(strict_types=1);

/**
 * Validates every skills/<name>/SKILL.md:
 *  - frontmatter exists (--- ... ---)
 *  - `name` matches folder name, kebab-case, <= 64 chars
 *  - `description` is present and <= 1024 chars
 *  - body is not empty
 *
 * Usage: php tools/validate-skills.php [skills-dir]
 */

$dir = $argv[1] ?? __DIR__ . '/../skills';

if (!is_dir($dir)) {
    fwrite(STDERR, "Skills directory not found: {$dir}\n");
    exit(2);
}

$errors = [];
$checked = 0;

foreach (glob(rtrim($dir, '/') . '/*', GLOB_ONLYDIR) ?: [] as $skillDir) {
    $folder = basename($skillDir);
    $file = $skillDir . '/SKILL.md';
    $checked++;

    if (!is_file($file)) {
        $errors[] = "{$folder}: SKILL.md is missing";
        continue;
    }

    $content = file_get_contents($file);

    if (!preg_match('/\A---\R(.*?)\R---\R(.*)\z/s', $content, $m)) {
        $errors[] = "{$folder}: frontmatter block (--- ... ---) not found";
        continue;
    }

    [, $front, $body] = $m;

    $meta = [];
    foreach (preg_split('/\R/', $front) as $line) {
        if (preg_match('/^([A-Za-z_-]+):\s*(.*)$/', $line, $kv)) {
            $meta[$kv[1]] = trim($kv[2]);
        }
    }

    $name = $meta['name'] ?? '';
    $description = $meta['description'] ?? '';

    if ($name === '') {
        $errors[] = "{$folder}: `name` is missing";
    } else {
        if ($name !== $folder) {
            $errors[] = "{$folder}: `name` ({$name}) must match folder name";
        }
        if (!preg_match('/^[a-z0-9]+(-[a-z0-9]+)*$/', $name) || strlen($name) > 64) {
            $errors[] = "{$folder}: `name` must be kebab-case and <= 64 chars";
        }
    }

    if ($description === '') {
        $errors[] = "{$folder}: `description` is missing";
    } elseif (strlen($description) > 1024) {
        $errors[] = "{$folder}: `description` is longer than 1024 chars";
    }

    if (trim($body) === '') {
        $errors[] = "{$folder}: skill body is empty";
    }
}

if ($checked === 0) {
    fwrite(STDERR, "No skills found in {$dir}\n");
    exit(2);
}

if ($errors) {
    fwrite(STDERR, "Validation failed:\n");
    foreach ($errors as $e) {
        fwrite(STDERR, " - {$e}\n");
    }
    exit(1);
}

echo "OK: {$checked} skills validated\n";
