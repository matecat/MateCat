<?php


namespace Utils\Url;

use Exception;
use Utils\Registry\AppConfig;
use Utils\Tools\SimpleJWT;
use Utils\Tools\Utils;

class CanonicalRoutes
{

    /**
     * @param array<string, mixed> $requestInfo
     * @param array<string, mixed> $options
     *
     * @return string
     * @throws Exception
     * @throws \TypeError
     */
    public static function inviteToTeamConfirm(array $requestInfo, array $options = []): string
    {
        $host = self::httpHost($options);

        $jwtHandler = new SimpleJWT(
            [
                'invited_by_uid' => $requestInfo['invited_by_uid'],
                'email' => $requestInfo['email'],
                'team_id' => $requestInfo['team_id'],
            ],
            AppConfig::MATECAT_USER_AGENT . AppConfig::$BUILD_NUMBER,
            AppConfig::$AUTHSECRET,
            60 * 60 * 24 * 3 //3 days
        );

        return "$host/api/app/teams/members/invite/$jwtHandler";
    }

    /**
     * @param string $confirmation_token
     * @param array<string, mixed> $options
     *
     * @return string
     * @throws Exception
     */
    public static function passwordReset(string $confirmation_token, array $options = []): string
    {
        $host = self::httpHost($options);

        return "$host/api/app/user/password_reset/$confirmation_token";
    }

    /**
     * @param string $confirmation_token
     * @param array<string, mixed> $options
     *
     * @return string
     * @throws Exception
     */
    public static function signupConfirmation(string $confirmation_token, array $options = []): string
    {
        $host = self::httpHost($options);

        return "$host/api/app/user/confirm/$confirmation_token";
    }

    /**
     * @param string $token
     * @param array<string, mixed> $options
     *
     * @return string
     * @throws Exception
     */
    public static function oauthLinkConfirmation(string $token, array $options = []): string
    {
        $host = self::httpHost($options);

        return "$host/api/app/user/oauth_link/$token";
    }

    /**
     * @param int $id_job
     * @param string $password
     * @param array<string, mixed> $options
     *
     * @return string
     * @throws Exception
     */
    public static function downloadXliff(int $id_job, string $password, array $options = []): string
    {
        $host = self::httpHost($options);

        return "$host/api/v3/jobs/$id_job/$password/xliff";
    }

    /**
     * @param int $id_job
     * @param string $password
     * @param string|null $filename
     * @param string $download_type
     * @param array<string, mixed> $options
     *
     * @return string
     * @throws Exception
     */
    public static function downloadOriginal(int $id_job, string $password, ?string $filename = null, string $download_type = 'all', array $options = []): string
    {
        $host = self::httpHost($options);

        $params = [
            'download_type' => $download_type
        ];

        if (!empty($filename)) {
            $params['filename'] = $filename;
        }

        return "$host/api/v2/original/$id_job/$password?" . http_build_query($params, '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * @param int $id_job
     * @param string $password
     * @param string|null $filename
     * @param string $download_type
     * @param array<string, mixed> $options
     *
     * @return string
     * @throws Exception
     */
    public static function downloadTranslation(int $id_job, string $password, ?string $filename = null, string $download_type = 'all', array $options = []): string
    {
        $host = self::httpHost($options);

        $params = [
            'download_type' => $download_type
        ];

        if (!empty($filename)) {
            $params['filename'] = $filename;
        }

        return "$host/api/v3/jobs/$id_job/$password/translation?" . http_build_query($params, '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * @param string $project_name
     * @param int $id_job
     * @param string $password
     * @param string $source
     * @param string $target
     * @param array<string, mixed> $options
     *
     * @return string
     * @throws Exception
     */
    public static function revise(string $project_name, int $id_job, string $password, string $source, string $target, array $options = []): string
    {
        $host = self::httpHost($options);
        $revise = 'revise';

        if (isset($options['revision_number']) && $options['revision_number'] > 1) {
            $revise .= $options['revision_number'];
        }

        $url = "$host/$revise/" . self::projectSlug($project_name) . "/$source-$target/$id_job-$password";

        if (isset($options['id_segment'])) {
            $url .= '#' . $options['id_segment'];
        }

        return $url;
    }

    /**
     * @param string $project_name
     * @param int $id_job
     * @param string $password
     * @param string $source
     * @param string $target
     * @param array<string, mixed> $options
     *
     * @return string
     * @throws Exception
     */
    public static function translate(string $project_name, int $id_job, string $password, string $source, string $target, array $options = []): string
    {
        $host = self::httpHost($options);

        return "$host/translate/" . self::projectSlug($project_name) . "/$source-$target/$id_job-$password";
    }

    /**
     * @param array<string, mixed> $params
     * @param array<string, mixed> $options
     *
     * @return string
     * @throws Exception
     */
    public static function analyze(array $params, array $options = []): string
    {
        $params = Utils::ensure_keys(
            $params,
            ['project_name', 'id_project', 'password']
        );

        $host = self::httpHost($options);

        return $host . "/analyze/" . self::projectSlug($params['project_name']) . "/" . $params['id_project'] . "-" . $params['password'];
    }

    /**
     * The project name as a path segment of a link.
     *
     * The owner chooses the name, and these links are emailed to translators and revisors as
     * written. Put in the path as typed, `../../gdrive/delete/all?` sends the reader to
     * `/gdrive/delete/all?` on our own host. The slug keeps only letters, digits and dashes, and a
     * name made only of dots, whose slug is still `.` or `..`, becomes `-`.
     */
    private static function projectSlug(string $project_name): string
    {
        $slug = Utils::friendlySlug($project_name);

        return ($slug === '.' || $slug === '..') ? '-' : $slug;
    }

    /**
     * @return string
     * @throws Exception
     */
    public static function manage(): string
    {
        $host = self::httpHost();

        return "$host/manage";
    }

    /**
     * @param array<string, mixed> $options
     *
     * @return string
     * @throws Exception
     */
    public static function appRoot(array $options = []): string
    {
        $query = $options['query'] ?? null;

        $url = self::httpHost($options) . AppConfig::$BASEURL;

        if ($query) {
            $url .= '?' . http_build_query($query);
        }

        return $url;
    }

    /**
     * @param array<string, mixed> $options
     *
     * @return string
     * @throws Exception
     */
    public static function pluginsBase(array $options = []): string
    {
        return self::httpHost($options) . '/plugins';
    }

    /**
     * @param array<string, mixed> $params
     *
     * @return string
     * @throws Exception
     */
    public static function httpHost(array $params = []): string
    {
        $host = AppConfig::$HTTPHOST;

        if (!empty($params['http_host'])) {
            $host = $params['http_host'];
        }

        if (empty($host)) {
            throw new Exception('HTTP_HOST is not set ');
        }

        return $host;
    }

}