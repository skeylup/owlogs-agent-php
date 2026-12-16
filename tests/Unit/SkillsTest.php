<?php

declare(strict_types=1);

/*
 * The skills Laravel Boost installs from this package must follow the code: every
 * automatic line documented, valid front matter, links that resolve, MCP tools that exist.
 */

function skillsPath(string $path = ''): string
{
    return dirname(__DIR__, 2).'/resources/boost/skills'.($path === '' ? '' : '/'.$path);
}

/** @return list<string> */
function skillFiles(): array
{
    $files = [];
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(skillsPath(), FilesystemIterator::SKIP_DOTS));
    foreach ($iterator as $file) {
        if ($file->getExtension() === 'md') {
            $files[] = $file->getPathname();
        }
    }
    sort($files);

    return $files;
}

it('ships the setup, agent and MCP skills, each with a name matching its folder and a description', function (): void {
    $names = array_map('basename', glob(skillsPath('*'), GLOB_ONLYDIR));
    sort($names);

    expect($names)->toBe(['owlogs-agent', 'owlogs-mcp', 'owlogs-setup']);

    foreach ($names as $name) {
        $content = (string) file_get_contents(skillsPath($name.'/SKILL.md'));

        expect(preg_match('/\A---\nname: ([a-z0-9-]+)\ndescription: \'(.+)\'\n.*?\n---\n/s', $content, $front))->toBe(1, $name)
            ->and($front[1])->toBe($name)
            ->and(strlen($front[2]))->toBeGreaterThan(100);
    }
});

it('documents every auto_log setting in the setup skill', function (): void {
    $doc = (string) file_get_contents(skillsPath('owlogs-setup/references/auto-collection.md'));

    $missing = array_values(array_filter(
        array_keys(config('owlogs.auto_log')),
        fn (string $key): bool => ! str_contains($doc, "`{$key}`"),
    ));

    expect($missing)->toBe([]);
});

it('only links to files that exist', function (): void {
    $broken = [];
    foreach (skillFiles() as $file) {
        preg_match_all('/\]\(([^)#\s]+\.md)\)/', (string) file_get_contents($file), $links);
        foreach ($links[1] as $link) {
            if (! str_starts_with($link, 'http') && ! is_file(dirname($file).'/'.$link)) {
                $broken[] = basename(dirname($file)).'/'.basename($file).' → '.$link;
            }
        }
    }

    expect($broken)->toBe([]);
});

it('names only MCP tools the MCP skill knows, in their kebab-case form', function (): void {
    $mcp = (string) file_get_contents(skillsPath('owlogs-mcp/SKILL.md'));
    $unknown = [];
    $snakeCase = [];

    foreach (skillFiles() as $file) {
        $content = (string) file_get_contents($file);
        preg_match_all('/`([a-z]+(?:-[a-z]+)*-tool)`/', $content, $tools);
        foreach (array_unique($tools[1]) as $tool) {
            if (! str_contains($mcp, "`{$tool}")) {
                $unknown[] = $tool;
            }
        }
        if (preg_match_all('/`((?:(?:list|get|search|analyze|summarize|count|tail|build|compare|extract)_[a-z_]+|who_am_i|traffic_overview|top_messages))`/', $content, $old) > 0) {
            array_push($snakeCase, ...$old[1]);
        }
    }

    expect($unknown)->toBe([])->and($snakeCase)->toBe([]);
});
