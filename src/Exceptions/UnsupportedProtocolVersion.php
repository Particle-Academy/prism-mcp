<?php

declare(strict_types=1);

namespace Prism\Mcp\Exceptions;

use Prism\Mcp\Enums\ProtocolVersion;
use SensitiveParameter;

/**
 * Naming both sides is the whole point. "Unsupported protocol version" with no
 * numbers in it tells an operator nothing they can act on.
 *
 * What a server names is any text it likes, and a message goes to a log and to
 * a terminal, so the message shows only values in the form of a revision and
 * counts the rest. The whole list is on the exception.
 */
class UnsupportedProtocolVersion extends McpException
{
    /** A revision is a date and nothing after it, a line feed included. */
    private const REVISION = '/\A[0-9]{4}-[0-9]{2}-[0-9]{2}\z/';

    /** The most revisions the message shows. */
    private const SHOWN = 10;

    /** @var list<mixed> */
    protected array $offeredVersions = [];

    /**
     * @param  list<mixed>  $offered
     */
    public static function between(string $server, #[SensitiveParameter] array $offered): self
    {
        $refused = (new self(sprintf(
            'The MCP server [%s] speaks [%s]. This client speaks [%s]. '
            .'Revisions before %s use the removed `initialize` handshake — a different protocol, not an older '
            .'one — so this is a refusal rather than a downgrade.',
            $server,
            self::named($offered),
            implode(', ', ProtocolVersion::spoken()),
            ProtocolVersion::LATEST->value,
        )))->concerning($server);
        $refused->offeredVersions = $offered;

        return $refused;
    }

    /**
     * Everything the server named, as it sent it: any text, of any length and
     * number, and values that are not text. Empty when it named nothing.
     *
     * @return list<mixed>
     */
    public function offeredVersions(): array
    {
        return $this->offeredVersions;
    }

    /**
     * @param  list<mixed>  $offered
     */
    private static function named(array $offered): string
    {
        $revisions = [];

        foreach ($offered as $value) {
            if (count($revisions) < self::SHOWN && is_string($value) && preg_match(self::REVISION, $value) === 1) {
                $revisions[] = $value;
            }
        }

        $others = count($offered) - count($revisions);

        return match (true) {
            $offered === [] => 'nothing it would name',
            $revisions === [] => $others === 1 ? '1 value that is not a protocol revision' : "{$others} values that are not protocol revisions",
            $others === 0 => implode(', ', $revisions),
            default => implode(', ', $revisions)." and {$others} other ".($others === 1 ? 'value' : 'values'),
        };
    }

    /**
     * A server that answers `-32601` for `server/discover`.
     *
     * `2026-07-28` makes `server/discover` a server MUST, so a server reporting
     * the method does not exist is not implementing this revision — almost
     * always because it implements an older one, where discovery did not exist
     * and `initialize` did.
     *
     * The wording reports what happened and names the likely cause rather than
     * asserting it, because -32601 can also come from a proxy or a URL pointing
     * somewhere that is not an MCP endpoint at all. An operator who reads this
     * and finds it was a bad path has still been sent to the right place; one
     * who reads a bare "method not found" goes looking at their own arguments,
     * which is precisely the failure `discover()` exists to prevent.
     */
    public static function notDiscoverable(string $server): self
    {
        return new self(sprintf(
            'The MCP server [%s] answered `server/discover` with JSON-RPC -32601 (method not found). '
            .'That method is a server MUST in %s, so this server is very likely implementing an earlier '
            .'revision — those use the removed `initialize` handshake, which is a different protocol rather '
            .'than an older one, and this client does not speak it. '
            .'(`laravel/mcp` v1.0.0-beta.1 is in exactly this position.) '
            .'If the version is not the cause, check that the URL points at an MCP endpoint.',
            $server,
            ProtocolVersion::LATEST->value,
        ));
    }

    #[\Override]
    public function code(): string
    {
        return 'unsupported_protocol_version';
    }
}
