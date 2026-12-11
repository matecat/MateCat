<?php

namespace Utils\ActiveMQ;

use Utils\Registry\AppConfig;

/**
 * Names of the socket rooms PHP addresses. The node server joins a socket to a room only when the
 * socket token names it, and LoginController::socketToken() names it only after the tab has proved
 * one of the job's passwords. Node never computes a name, so the two sides cannot disagree.
 *
 * There is one room per job: every chunk and every translate and revise page of a job hears the
 * same notifications, so the name carries no password, and a message for that room must not carry
 * one either: it names its chunk by `job_first_segment` / `job_last_segment` instead.
 * The name is keyed with the server secret, so nobody can guess it from a job id.
 */
final class SocketRooms
{
    public static function job(int $idJob): string
    {
        return strtoupper(hash_hmac('sha256', $idJob . AppConfig::$AUTHSECRET, AppConfig::$AUTHSECRET));
    }
}
