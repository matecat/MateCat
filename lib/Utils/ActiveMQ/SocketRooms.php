<?php

namespace Utils\ActiveMQ;

use Model\Jobs\JobStruct;

/**
 * Names of the socket rooms PHP addresses. The node server builds the same names from the claims
 * of the socket token, so the two sides must agree on them.
 *
 * A chunk is named by its job id and first segment, never by its password: room names show up in
 * the node server's logs, and the first segment is as unique within a job as the password is.
 */
final class SocketRooms
{
    public static function chunk(JobStruct $chunk): string
    {
        return 'chunk:' . $chunk->id . ':' . $chunk->job_first_segment;
    }
}
