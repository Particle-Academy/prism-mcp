<?php

declare(strict_types=1);

require_once __DIR__.'/../Support/RedirectLoopback.php';

/*
 * The loopback server the redirect tests read their requests from. A test that
 * counts requests is only right when the listener it called is the one it
 * reads.
 */

it('does not take another listener on its port for the server it started', function (): void {
    $other = stream_socket_server('tcp://127.0.0.1:0');
    $port = (int) substr((string) strrchr((string) stream_socket_get_name($other, false), ':'), 1);

    try {
        expect(fn () => RedirectLoopback::start('127.0.0.1', $port)->stop())
            ->toThrow(RuntimeException::class, "The server on 127.0.0.1:{$port} did not answer as the one this test started");
    } finally {
        fclose($other);
    }
});
