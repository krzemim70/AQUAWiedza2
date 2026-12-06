<?php

use Symfony\Component\Finder\Finder;

it('contains no em dash, en dash or their HTML entities in application and UI source files', function () {
    $root = dirname(__DIR__, 2);
    $directories = [
        'resources/views',
        'resources/js',
        'lang',
        'app',
        'config',
        'routes',
        'database',
    ];
    $singleFiles = [
        'public/manifest.webmanifest',
    ];

    $files = [];
    $existingDirectories = array_values(array_filter(
        array_map(fn (string $dir): string => $root.DIRECTORY_SEPARATOR.$dir, $directories),
        'is_dir',
    ));

    if ($existingDirectories !== []) {
        $finder = Finder::create()
            ->files()
            ->in($existingDirectories)
            ->exclude('vendor')
            ->notPath('#(?:^|/)vendor(?:/|$)#')
            ->notPath('#(?:^|/)tests/Fixtures(?:/|$)#')
            ->sortByName();

        foreach ($finder as $file) {
            $files[] = $file->getPathname();
        }
    }

    foreach ($singleFiles as $relative) {
        $fullPath = $root.DIRECTORY_SEPARATOR.$relative;
        if (is_file($fullPath)) {
            $files[] = $fullPath;
        }
    }

    $pattern = '/\x{2014}|\x{2013}|&(?:m|n)dash;/iu';
    $violations = [];

    foreach ($files as $path) {
        $relative = ltrim(str_replace('\\', '/', substr($path, strlen($root))), '/');
        if (
            str_contains($relative, 'tests/Fixtures/')
            || str_starts_with($relative, 'vendor/')
            || str_contains($relative, '/vendor/')
        ) {
            continue;
        }

        $lines = file($path, FILE_IGNORE_NEW_LINES);
        if ($lines === false) {
            continue;
        }

        foreach ($lines as $index => $line) {
            if (preg_match($pattern, $line) === 1) {
                $violations[] = $relative.':'.($index + 1);
            }
        }
    }

    sort($violations);

    expect($violations)->toBe(
        [],
        "Znaleziono zakazane pauzy (U+2014, U+2013 lub encje HTML):\n".implode("\n", $violations),
    );
});
