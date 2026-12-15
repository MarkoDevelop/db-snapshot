<?php

namespace Overthink\DbSnapshot\Remote;

/**
 * Turns a shell script into the local command that runs it where the database's client tools run.
 */
interface Connection
{
    /**
     * The local command that runs $script with bash (pipefail on).
     */
    public function command(string $script): string;
}
