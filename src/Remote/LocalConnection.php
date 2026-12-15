<?php

namespace Overthink\DbSnapshot\Remote;

/**
 * Runs scripts on this machine, for a source database its client tools can reach directly.
 */
final class LocalConnection implements Connection
{
    public function command(string $script): string
    {
        return 'bash -c '.escapeshellarg('set -o pipefail; '.$script);
    }
}
