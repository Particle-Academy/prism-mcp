<?php

declare(strict_types=1);

it('reports the version of the newest changelog entry as its own', function (): void {
    preg_match('/^## (\d+\.\d+\.\d+)$/m', (string) file_get_contents(__DIR__.'/../../CHANGELOG.md'), $newest);

    expect(config('prism-mcp.client.version'))->toBe($newest[1]);
});
