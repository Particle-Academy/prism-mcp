<?php

declare(strict_types=1);

namespace Prism\Mcp\Console\Commands;

use Illuminate\Console\Command;
use Prism\Mcp\Exceptions\McpException;
use Prism\Mcp\Exceptions\ProtocolFailure;
use Prism\Mcp\McpManager;
use Prism\Mcp\Support\ToolDefinition;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * `prism-mcp:pins` — read a server's tool definitions and print their digests.
 *
 * This replaces a `tinker` loop the README used to ask people to type out. The
 * loop worked, but pinning is the one defence against a tool being rewritten
 * under you that actually holds, and a defence whose first step is "open a REPL
 * and write a foreach" is one people skip.
 *
 * IT DOES NOT OFFER ANYTHING TO A MODEL. It reads definitions through the raw
 * client, deliberately: you run this BEFORE the tools are trusted, in order to
 * decide what to trust. Requiring a trust declaration first would make the
 * command useless for its only purpose.
 */
#[AsCommand(
    name: 'prism-mcp:pins',
    description: 'Show a configured MCP server\'s tool digests, ready to paste into a trust block'
)]
class PinsCommand extends Command
{
    /**
     * @var string
     */
    protected $signature = 'prism-mcp:pins
                            {server : The server name, as configured under prism-mcp.servers}
                            {--tool=* : Limit output to these tool names}
                            {--json : Emit machine-readable JSON instead of a table}';

    public function handle(McpManager $mcp): int
    {
        $server = (string) $this->argument('server');

        try {
            $definitions = $mcp->server($server)->client()->definitions();
        } catch (McpException $e) {
            // The message can carry a version or a name the server chose.
            $this->components->error($this->text($e->getMessage()));

            return self::FAILURE;
        }

        /** @var list<string> $only */
        $only = (array) $this->option('tool');

        if ($only !== []) {
            $definitions = array_values(array_filter(
                $definitions,
                fn (ToolDefinition $d): bool => in_array($d->name, $only, true),
            ));

            foreach (array_diff($only, array_map(fn (ToolDefinition $d): string => $d->name, $definitions)) as $missing) {
                // Named and not found is worth saying. Silently returning fewer
                // rows than were asked for is how somebody pins three of four
                // tools and believes they pinned all of them.
                $this->components->warn("The server [{$server}] does not publish a tool named [{$this->text($missing)}].");
            }
        }

        if ($definitions === []) {
            $this->components->warn("The server [{$server}] published no tools.");

            return self::SUCCESS;
        }

        $digests = array_map($this->digestOf(...), $definitions);

        if ($this->option('json')) {
            $this->raw((string) json_encode(
                array_combine(
                    array_map(fn (ToolDefinition $d): string => $d->name, $definitions),
                    $digests,
                ),
                JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES,
            ));

            return self::SUCCESS;
        }

        $this->newLine();
        $this->table(
            ['Tool', 'Digest', 'Description'],
            array_map(fn (ToolDefinition $d, ?string $digest): array => [
                $this->text($d->name),
                $digest ?? '(none)',
                $this->text(mb_strimwidth($d->description, 0, 60, '…')),
            ], $definitions, $digests),
        );

        foreach ($definitions as $index => $definition) {
            if ($digests[$index] === null) {
                $this->components->warn("The tool [{$this->text($definition->name)}] has no digest: its definition cannot be encoded as JSON. It cannot be pinned and is left out below.");
            }
        }

        $definitions = array_values(array_filter($definitions, fn (int $index): bool => $digests[$index] !== null, ARRAY_FILTER_USE_KEY));

        if ($definitions === []) {
            return self::FAILURE;
        }

        $this->components->info('Paste into config/prism-mcp.php under this server:');
        $this->newLine();

        $this->raw("        'trust' => [");
        $this->raw('            '."'tools' => [".implode(', ', array_map(
            fn (ToolDefinition $d): string => $this->literal($d->name),
            $definitions,
        )).'],');
        $this->raw("            'pins' => [");

        foreach ($definitions as $definition) {
            $this->raw(sprintf(
                "                %s => '%s',",
                $this->literal($definition->name),
                $definition->digest(),
            ));
        }

        $this->raw('            ],');
        $this->raw('        ],');
        $this->newLine();

        $this->components->warn(
            'Read a description before you pin it. A digest records that a definition has not '
            .'changed; it says nothing about whether it was safe to begin with.'
        );

        return self::SUCCESS;
    }

    /** Text for the console's own output, in which a tag stays text. */
    protected function text(string $value): string
    {
        return OutputFormatter::escape($this->clean($value));
    }

    /** One line without the console's own markup, so a tag in a name stays text. */
    protected function raw(string $line): void
    {
        $this->output->writeln($line, OutputInterface::OUTPUT_RAW);
    }

    /**
     * A name as a PHP string literal: exactly that name, and nothing but a
     * string. Control, format, private-use and unassigned characters and the
     * two line separators are written as escapes rather than dropped, since a
     * pin for a shortened name belongs to no tool.
     */
    protected function literal(string $value): string
    {
        if (preg_match('/[\p{C}\x{2028}\x{2029}]/u', $value) !== 1) {
            return "'".addcslashes($value, "'\\")."'";
        }

        return '"'.preg_replace_callback(
            '/["\\\\$]|[\p{C}\x{2028}\x{2029}]/u',
            fn (array $match): string => preg_match('/\A[\x20-\x7E]\z/', $match[0]) === 1
                ? '\\'.$match[0]
                : sprintf('\u{%X}', mb_ord($match[0], 'UTF-8')),
            $value,
        ).'"';
    }

    /** The digest, or null for a definition that has none. */
    protected function digestOf(ToolDefinition $definition): ?string
    {
        try {
            return $definition->digest();
        } catch (ProtocolFailure) {
            return null;
        }
    }

    /**
     * Strip control characters from server-authored text before it reaches a terminal.
     *
     * Everything printed here except the digest was written by whoever operates
     * that server, and this package's whole premise is that they are not
     * trusted. A terminal renders ANSI escapes, so a description carrying them
     * could repaint this table — moving the cursor, recolouring a line, hiding
     * a row. The output of a command whose entire job is "look at this before
     * you trust it" must not be paintable by the party being inspected.
     */
    protected function clean(string $value): string
    {
        return (string) preg_replace('/[\p{Cc}\p{Cf}]/u', '', $value);
    }
}
