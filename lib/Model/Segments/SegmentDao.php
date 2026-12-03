<?php

namespace Model\Segments;

use Exception;
use Model\DataAccess\AbstractDao;
use Model\DataAccess\ShapelessConcreteStruct;
use Model\Files\FileStruct;
use Model\Jobs\JobDao;
use Model\Jobs\JobStruct;
use Model\QualityReport\QualityReportSegmentStruct;
use Model\Translations\WarningDao;
use PDO;
use PDOException;
use ReflectionException;
use Utils\Constants\SegmentSize;
use Utils\Constants\TranslationStatus;
use Utils\Logger\LoggerFactory;

class SegmentDao extends AbstractDao
{
    const string TABLE = 'segments';
    protected static array $auto_increment_field = ['id'];


    const string ISSUE_CATEGORY_ALL = 'all';

    protected static string $queryForGlobalMismatches = " SELECT id_segment, id_job , segment_hash, translation 
                         FROM segment_translations 
                         WHERE id_job = :id_job
                         AND segment_translations.status IN( :st_translated, :st_approved, :st_approved2 )";

    protected static string $queryForLocalMismatches = "
                SELECT
                translation,
                jobs.source as source,
                jobs.target as target,
                COUNT( distinct id_segment ) as TOT,
                GROUP_CONCAT( distinct id_segment ) AS involved_id,
                IF( password = :job_password AND id_segment between job_first_segment AND job_last_segment, 1, 0 ) AS editable
                    FROM segment_translations
                    JOIN jobs ON id_job = id AND id_segment between :job_first_segment AND :job_last_segment
                    WHERE segment_hash = (
                        SELECT segment_hash FROM segments WHERE id = :id_segment
                    )
                    AND segment_translations.status IN( :st_translated, :st_approved, :st_approved2 )
                    AND id_job = :id_job
                    AND id_segment != :id_segment
                    AND translation != (
                        SELECT translation FROM segment_translations where id_segment = :id_segment and id_job=:id_job
                    )
                    GROUP BY translation, id_job
            ";

    /**
     * @throws PDOException
     */
    public function countByFile(FileStruct $file): int
    {
        $conn = $this->database->getConnection();
        $sql = "SELECT COUNT(1) FROM segments WHERE id_file = :id_file ";

        $stmt = $conn->prepare($sql);
        $stmt->execute(['id_file' => $file->id]);

        return (int)$stmt->fetch()[0];
    }

    /**
     * @param int $id_job
     * @param string $password
     * @param int $id_segment
     * @param int $ttl (default 86400 = 24 hours)
     *
     * @return SegmentStruct|null
     * @throws Exception
     * @throws PDOException
     * @throws ReflectionException
     */
    function getByChunkIdAndSegmentId(int $id_job, string $password, int $id_segment, int $ttl = 86400): ?SegmentStruct
    {
        $query = " SELECT segments.* FROM segments " .
            " INNER JOIN files_job fj USING (id_file) " .
            " INNER JOIN jobs ON jobs.id = fj.id_job " .
            " INNER JOIN files f ON f.id = fj.id_file " .
            " WHERE jobs.id = :id_job AND jobs.password = :password" .
            " AND segments.id_file = f.id " .
            " AND segments.id = :id_segment ";

        $conn = $this->database->getConnection();
        $stmt = $conn->prepare($query);

        /**
         * @var SegmentStruct[] $fetched
         */
        $fetched = $this->setCacheTTL($ttl)->_fetchObjectMap($stmt, SegmentStruct::class, [
            'id_job' => $id_job,
            'password' => $password,
            'id_segment' => $id_segment
        ]);

        return $fetched[0] ?? null;
    }

    /**
     * @param int $id_job
     * @param string $password
     *
     * @return SegmentStruct[]
     * @throws PDOException
     */
    function getByChunkId(int $id_job, string $password): array
    {
        $conn = $this->database->getConnection();

        $query = "SELECT segments.* FROM segments
                 INNER JOIN files_job fj USING (id_file)
                 INNER JOIN jobs ON jobs.id = fj.id_job
                 AND jobs.id = :id_job AND jobs.password = :password
                 INNER JOIN files f ON f.id = fj.id_file
                 WHERE jobs.id = :id_job AND jobs.password = :password
                 AND segments.id_file = f.id
                 AND segments.id BETWEEN jobs.job_first_segment AND jobs.job_last_segment
                 ";

        $stmt = $conn->prepare($query);

        $stmt->execute([
            'id_job' => $id_job,
            'password' => $password
        ]);

        $stmt->setFetchMode(PDO::FETCH_CLASS, SegmentStruct::class);

        return $stmt->fetchAll();
    }

    /**
     * @param array{id_before: int, id_segment: int, id_after: int} $id_list
     *
     * @return object
     * @throws Exception
     * @throws ReflectionException
     */
    public function getContextAndSegmentByIDs(array $id_list): object
    {
        $query = "SELECT id, segment FROM segments WHERE id IN( :id_before, :id_segment, :id_after ) ORDER BY id ";
        $stmt = $this->_getStatementForQuery($query);
        /** @var SegmentStruct[] $res */
        $res = $this->_fetchObjectMap(
            $stmt,
            SegmentStruct::class,
            $id_list
        );

        $reverse_id_list = @array_flip($id_list);
        foreach ($res as $element) {
            $id_list[$reverse_id_list[$element->id]] = $element;
        }

        return (object)$id_list;
    }

    /**
     * Turn a filter value into a list of non-empty strings.
     *
     * A filter field takes one value (the original API form) or a list of them (a multi-select in
     * the UI). Anything that is not a scalar, and every empty string, is dropped. Values are kept
     * as sent, untrimmed: they are compared for equality with stored labels.
     *
     * @param mixed $value
     *
     * @return list<string>
     */
    private static function normalizeFilterList(mixed $value): array
    {
        $list = [];
        foreach ((array)$value as $item) {
            if (!is_scalar($item)) {
                continue;
            }
            $item = (string)$item;
            if ($item !== '') {
                $list[] = $item;
            }
        }

        return array_values(array_unique($list));
    }

    /**
     * Build the qa_entries join and the conditions for the issue category and severity filters.
     *
     * Within a field the values are alternatives (IN), across fields they all apply (AND). With
     * neither filter set, no join is added.
     *
     * @param mixed $issueCategory one id, a list of ids, or ISSUE_CATEGORY_ALL
     * @param mixed $severity one label or a list of labels
     * @param array<string, mixed> $bindings receives the values to bind
     *
     * @return array{0: string, 1: string} the join, then the conditions
     */
    private static function issueFilterClauses(mixed $issueCategory, mixed $severity, array &$bindings): array
    {
        $issueCategory = self::normalizeCategoryFilter($issueCategory);
        $severities = self::normalizeFilterList($severity);

        if ($issueCategory === null && empty($severities)) {
            return ['', ''];
        }

        $join = " LEFT JOIN qa_entries e ON e.id_segment = st.id_segment AND e.id_job = st.id_job AND e.deleted_at IS NULL ";
        $conditions = '';

        if ($issueCategory === self::ISSUE_CATEGORY_ALL) {
            $conditions .= " AND e.id_category IS NOT NULL ";
        } elseif (is_array($issueCategory)) {
            // Case for AbstractRevisionFeature: a parent category expanded to its subcategories,
            // or several categories picked in the filter.
            $conditions .= " AND e.id_category IN ( " . self::bindList('issue_category', $issueCategory, $bindings) . " ) ";
        } elseif ($issueCategory !== null) {
            $conditions .= " AND e.id_category = :id_category ";
            $bindings['id_category'] = $issueCategory;
        }

        if (!empty($severities)) {
            $conditions .= " AND e.severity IN ( " . self::bindList('severity', $severities, $bindings) . " ) ";
        }

        return [$join, $conditions];
    }

    /**
     * Reduce the category filter to null (no filter), ISSUE_CATEGORY_ALL, one value or a list.
     *
     * "Any" next to specific categories still means any category.
     *
     * @param mixed $issueCategory
     *
     * @return string|int|list<string>|null
     */
    private static function normalizeCategoryFilter(mixed $issueCategory): string|int|array|null
    {
        if (!is_array($issueCategory)) {
            if (!is_scalar($issueCategory) || $issueCategory === '') {
                return null;
            }

            return is_int($issueCategory) ? $issueCategory : (string)$issueCategory;
        }

        $list = self::normalizeFilterList($issueCategory);
        if (in_array(self::ISSUE_CATEGORY_ALL, $list, true)) {
            return self::ISSUE_CATEGORY_ALL;
        }

        return $list ?: null;
    }

    /**
     * Add one numbered placeholder per value to $bindings and return them comma-separated.
     *
     * The placeholders are named by position, never by value: a severity label is free text, and a
     * placeholder named after it would be invalid SQL.
     *
     * @param string $prefix
     * @param list<string> $values
     * @param array<string, mixed> $bindings
     *
     * @return string
     */
    private static function bindList(string $prefix, array $values, array &$bindings): string
    {
        $placeholders = [];
        foreach ($values as $index => $value) {
            $name = $prefix . '_' . $index;
            $placeholders[] = ':' . $name;
            $bindings[$name] = $value;
        }

        return implode(', ', $placeholders);
    }

    /**
     * Build the join or the condition for the issues_in_r filter.
     *
     * Revision, category and severity must all hold on the same issue: a segment with a minor in R1
     * and a polish in R2 is not a "minor in R2". When the issue filters already join qa_entries, the
     * revision is one more condition on that join; otherwise it gets a join of its own.
     *
     * @param int|null $issuesInRevision 1 or 2, or null for no revision filter
     * @param bool $hasIssueJoin whether issueFilterClauses() joined qa_entries as `e`
     * @param array<string, mixed> $bindings receives the value to bind
     *
     * @return array{0: string, 1: string} the join, then the conditions
     */
    private static function revisionFilterClauses(?int $issuesInRevision, bool $hasIssueJoin, array &$bindings): array
    {
        if ($issuesInRevision === null) {
            return ['', ''];
        }

        $bindings['source_page'] = $issuesInRevision + 1;

        if ($hasIssueJoin) {
            return ['', " AND e.source_page = :source_page "];
        }

        return [" INNER JOIN qa_entries en ON en.id_segment = st.id_segment AND en.source_page = :source_page AND en.id_job = st.id_job AND en.deleted_at IS NULL ", ''];
    }

    /**
     * A quality report revision filter value as 1 or 2; anything else means "no revision".
     */
    private static function revisionFilterValue(mixed $value): ?int
    {
        $revision = filter_var($value, FILTER_VALIDATE_INT);

        return $revision === 1 || $revision === 2 ? $revision : null;
    }

    /**
     * @param JobStruct $chunk
     * @param int $step
     * @param int $ref_segment
     * @param string $where
     *
     * @param array{
     *     filter?: array{
     *         status?: string,
     *         issues_in_r?: int,
     *         issue_category?: string|list<int|string>,
     *         severity?: string|list<string>,
     *         id_segment?: int
     *     }
     * } $options
     *
     * @return list<int>
     * @throws Exception
     * @internal param $jid
     * @internal param $password
     */
    public function getSegmentsIdForQR(JobStruct $chunk, int $step, int $ref_segment, string $where = "after", array $options = []): array
    {
        $db = $this->database->getConnection();

        $options_conditions_query = "";
        $options_join_query = "";
        $options_conditions_values = [];
        $statuses = array_merge(
            TranslationStatus::$INITIAL_STATUSES,
            TranslationStatus::$TRANSLATION_STATUSES,
            TranslationStatus::$REVISION_STATUSES
        );

        //
        // Note 2020-01-14
        // --------------------------------
        // We added a UNION to this query to include also the unmodified ICE segments translation in R1
        //
        if (isset($options['filter']['status']) && in_array($options['filter']['status'], $statuses)) {
            $options_conditions_query .= " AND st.status = :status ";
            $options_conditions_values['status'] = $options['filter']['status'];

            // The limit is substituted here rather than left as a conversion specifier for the
            // caller's sprintf() below. This fragment is interpolated into those format strings, so
            // a specifier inside it silently changed how many conversions they had — and with it
            // which argument every later one received. The 'center' arm was built for the count
            // this fragment produced when present, so without a status filter its second block's
            // join placeholder took the step instead, emitting a bare number where a JOIN clause
            // belongs and making MySQL reject the whole statement. A fragment that carries no
            // specifiers cannot shift anything.
            $union_ice = sprintf(
                "UNION
                (SELECT distinct(s.id) AS __sid
                    FROM segments s
                    JOIN segment_translations st ON s.id = st.id_segment
                    JOIN jobs j ON j.id = st.id_job
                    AND j.id = :id_job
                    AND j.password = :password
                    AND s.id BETWEEN j.job_first_segment AND j.job_last_segment
                    AND st.status = :status
                    AND st.version_number = 0 AND st.match_type = 'ICE' AND st.translation_date IS NULL
                    ORDER BY __sid DESC
                LIMIT %u)",
                $step
            );
        } else {
            $union_ice = "";
        }

        [$issueJoin, $issueConditions] = self::issueFilterClauses(
            $options['filter']['issue_category'] ?? null,
            $options['filter']['severity'] ?? null,
            $options_conditions_values
        );

        // issues_in_r keeps only the segments with issues in R1 or R2, on the same issue as the filters above.
        [$revisionJoin, $revisionConditions] = self::revisionFilterClauses(
            self::revisionFilterValue($options['filter']['issues_in_r'] ?? null),
            $issueJoin !== '',
            $options_conditions_values
        );

        $options_join_query .= $revisionJoin . $issueJoin;
        $options_conditions_query .= $issueConditions . $revisionConditions;

        if (!empty($options['filter']['id_segment'])) {
            $options_conditions_query .= " AND s.id = :id_segment ";
            $options_conditions_values['id_segment'] = $options['filter']['id_segment'];
        }

        // A LIMIT without an ORDER BY lets MySQL pick any rows: with the qa_entries join it did not
        // return the lowest ids, and the next page, which starts after the highest id returned,
        // skipped the ones left out. Each half reading forward is ordered ascending, as the
        // backward halves already are descending.
        $queryAfter = "
                SELECT * FROM (
                    (SELECT distinct(s.id) AS __sid
                    FROM segments s
                    JOIN segment_translations st ON s.id = st.id_segment
                    JOIN jobs j ON j.id = st.id_job
                    %s 
                    WHERE st.id_job = :id_job
                        AND j.password = :password
                        AND s.show_in_cattool = 1
                        AND s.id > :ref_segment
                        AND s.id BETWEEN j.job_first_segment AND j.job_last_segment
                        %s
                    ORDER BY __sid ASC
                    LIMIT %u)
                    $union_ice
                ) AS TT1
                ORDER BY __sid ASC";

        $queryBefore = "
                SELECT * FROM (
                    (SELECT distinct(s.id) AS __sid
                    FROM segments s
                    JOIN segment_translations st ON s.id = st.id_segment
                    JOIN jobs j ON j.id = st.id_job
                    %s
                    WHERE st.id_job = :id_job
                        AND j.password = :password
                        AND s.show_in_cattool = 1
                        AND s.id < :ref_segment
                        AND s.id BETWEEN j.job_first_segment AND j.job_last_segment
                        %s
                    ORDER BY __sid DESC
                    LIMIT %u)
                    $union_ice
                ) as TT2";

        /*
         * This query is a union of the last two queries with only one difference:
         * the queryAfter parts differ for the equal sign.
         *
         */
        $queryCenter = "
                  SELECT * FROM ( 
                        (SELECT DISTINCT(s.id) AS __sid
                        FROM segments s
                        JOIN segment_translations st ON s.id = st.id_segment
                        JOIN jobs j ON j.id = st.id_job
                        %s
                        WHERE st.id_job = :id_job
                            AND j.password = :password
                            AND s.show_in_cattool = 1
                            AND s.id >= :ref_segment
                            %s
                        ORDER BY __sid ASC
                        LIMIT %u )
                        $union_ice
                  ) AS TT1
                  UNION
                  SELECT * FROM (
                        SELECT DISTINCT(s.id) AS __sid
                        FROM segments s
                        JOIN segment_translations st ON s.id = st.id_segment
                        JOIN jobs j ON j.id = st.id_job
                        %s
                        WHERE st.id_job = :id_job
                            AND j.password = :password
                            AND s.show_in_cattool = 1
                            AND s.id < :ref_segment
                            %s
                        ORDER BY __sid DESC
                        LIMIT %u
                  ) AS TT2";

        // One argument per conversion, and the count no longer depends on whether a status filter
        // added the ICE union: that fragment is fully substituted before it reaches these formats.
        $subQuery = match ($where) {
            'after' => sprintf($queryAfter, $options_join_query, $options_conditions_query, $step),
            'before' => sprintf($queryBefore, $options_join_query, $options_conditions_query, $step),
            'center' => sprintf($queryCenter, $options_join_query, $options_conditions_query, $step, $options_join_query, $options_conditions_query, $step),
            default => throw new Exception("No direction selected"),
        };

        $stmt = $db->prepare($subQuery);
        $conditions_values = array_merge([
            'id_job' => $chunk->id,
            'password' => $chunk->password,
            'ref_segment' => $ref_segment
        ], $options_conditions_values);

        $stmt->execute($conditions_values);
        $segments_id = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return array_values(array_map(function ($segment_row) {
            return $segment_row['__sid'];
        }, $segments_id));
    }

    /**
     * @param list<int> $segments_id
     * @param int $job_id
     * @param string $job_password
     *
     * @return list<QualityReportSegmentStruct>
     * @throws PDOException
     */

    public function getSegmentsForQr(array $segments_id, int $job_id, string $job_password): array
    {
        $db = $this->database->getConnection();

        $prepare_str_segments_id = str_repeat('UNION SELECT ? ', count($segments_id) - 1);

        reset($segments_id);
        $min = current($segments_id);
        $max = end($segments_id);

        $query = "SELECT 
                s.id AS sid,
                s.segment,
                j.target,
                fj.id_file,
                f.filename,
                s.raw_word_count,
                IF (st.status='NEW',NULL,st.translation) AS translation,
                UNIX_TIMESTAMP(st.translation_date) AS version,
                st.status,
                COALESCE(time_to_edit, 0) AS time_to_edit,
                st.warning,
                st.suggestion_match as suggestion_match,
                st.suggestion_source,
                st.suggestion,
                st.suggestions_array,
                st.suggestion_position,
                st.edit_distance,
                st.locked,
                st.match_type,
                st.version_number,
                st.tm_analysis_status,
                ste.source_page
                
                FROM segments s
                RIGHT JOIN segment_translations st ON st.id_segment = s.id
                RIGHT JOIN jobs j ON j.id = st.id_job
                RIGHT JOIN files_job fj ON fj.id_job = j.id
                RIGHT JOIN files f ON f.id = fj.id_file AND s.id_file = f.id

                LEFT JOIN (
                
                	SELECT id_segment as ste_id_segment, source_page 
                    FROM  segment_translation_events 
                    JOIN ( 
                        SELECT max(id) as _m_id FROM segment_translation_events
                            WHERE id_job = ?
                            AND id_segment BETWEEN ? AND ?
                            GROUP BY id_segment 
                        ) AS X ON _m_id = segment_translation_events.id
                    ORDER BY id_segment

                ) ste ON ste.ste_id_segment = s.id

                JOIN (
                    SELECT ? as id_segment
                    " . $prepare_str_segments_id . "
                 ) AS SLIST USING( id_segment )

                 WHERE j.id = ? AND j.password = ?

            ORDER BY sid";

        $stmt = $db->prepare($query);
        $stmt->setFetchMode(PDO::FETCH_CLASS, QualityReportSegmentStruct::class);
        $stmt->execute(array_merge([$job_id, $min, $max], $segments_id, [$job_id, $job_password]));

        return array_values($stmt->fetchAll());
    }

    /**
     * @param SegmentStruct[] $obj_arr
     *
     * @throws Exception
     */
    public function createList(array $obj_arr): void
    {
        $obj_arr = array_chunk($obj_arr, 100);

        $baseQuery = "INSERT INTO segments ( 
                            id, 
                            internal_id, 
                            id_file,
                            id_file_part,
                            segment, 
                            segment_hash, 
                            raw_word_count, 
                            xliff_mrk_id, 
                            xliff_ext_prec_tags, 
                            xliff_ext_succ_tags, 
                            show_in_cattool,
                            xliff_mrk_ext_prec_tags,
                            xliff_mrk_ext_succ_tags
                            ) VALUES ";


        LoggerFactory::getLogger('project_manager')->debug("Segments: Total Queries to execute: " . count($obj_arr));

        $tuple_marks = "( " . rtrim(str_repeat("?,  ", 13), ", ") . " )";  //set to 13 when implements id_project

        foreach ($obj_arr as $i => $chunk) {
            $query = $baseQuery . rtrim(str_repeat($tuple_marks . ", ", count($chunk)), ", ");

            $values = [];
            foreach ($chunk as $segStruct) {
                if (strlen($segStruct->segment) > SegmentSize::LIMIT) {
                    throw new Exception("Segment size limit reached. One or more segments in the uploaded file(s) are larger than 65kb.", -2);
                }

                $values[] = $segStruct->id;
                $values[] = $segStruct->internal_id;
                $values[] = $segStruct->id_file;
                $values[] = $segStruct->id_file_part;
                $values[] = $segStruct->segment;
                $values[] = $segStruct->segment_hash;
                $values[] = $segStruct->raw_word_count;
                $values[] = $segStruct->xliff_mrk_id;
                $values[] = $segStruct->xliff_ext_prec_tags;
                $values[] = $segStruct->xliff_ext_succ_tags;
                $values[] = $segStruct->show_in_cattool;
                $values[] = $segStruct->xliff_mrk_ext_prec_tags;
                $values[] = $segStruct->xliff_mrk_ext_succ_tags;
            }

            try {
                $stm = $this->database->getConnection()->prepare($query);
                $stm->execute($values);
                LoggerFactory::getLogger('project_manager')->debug("Segments: Executed Query " . ($i + 1));
            } catch (PDOException $e) {
                LoggerFactory::getLogger('project_manager')->error("Segment import - DB error: " . $e->getMessage());
                throw new Exception("Segment import - DB error: " . $e->getMessage() . " - " . var_export($chunk, true), -2);
            }
        }
    }

    /**
     * @param JobStruct $jStruct
     * @param int $step
     * @param int $ref_segment
     * @param string|null $where
     * @param array{optional_fields?: list<string>} $options
     *
     * @return list<SegmentUIStruct>
     * @throws Exception
     * @throws PDOException
     * @throws ReflectionException
     */
    public function getPaginationSegments(JobStruct $jStruct, int $step, int $ref_segment, ?string $where = 'center', array $options = []): array
    {
        switch ($where) {
            case 'after':
                $step = $step * 2;
                $subQuery = "
                SELECT * FROM (
                    SELECT segments.id AS __sid
                    FROM segments
                    JOIN segment_translations ON id = id_segment
                    JOIN jobs ON jobs.id = id_job
                    WHERE id_job = :id_job
                        AND password = :password
                        AND show_in_cattool = 1
                        AND segments.id > :ref_segment
                    LIMIT $step
                ) AS TT1
                ";
                break;
            case 'before':
                $step = $step * 2;
                $subQuery = "
                SELECT * FROM (
                    SELECT  segments.id AS __sid
                    FROM segments
                    JOIN segment_translations ON id = id_segment
                    JOIN jobs ON jobs.id =  id_job
                    WHERE id_job = :id_job
                        AND password = :password
                        AND show_in_cattool = 1
                        AND segments.id < :ref_segment
                    ORDER BY __sid DESC
                    LIMIT $step
                ) as TT2
                ";
                break;
            case 'center':
            default:
                $subQuery = "
                  SELECT * FROM ( 
                        SELECT segments.id AS __sid
                        FROM segments
                        JOIN segment_translations ON id = id_segment
                        JOIN jobs ON jobs.id = id_job
                        WHERE id_job = :id_job
                            AND password = :password
                            AND show_in_cattool = 1
                            AND segments.id >= :ref_segment
                        LIMIT $step
                  ) AS TT1
                  UNION
                  SELECT * FROM (
                        SELECT  segments.id AS __sid
                        FROM segments
                        JOIN segment_translations ON id = id_segment
                        JOIN jobs ON jobs.id =  id_job
                        WHERE id_job = :id_job
                            AND password = :password
                            AND show_in_cattool = 1
                            AND segments.id < :ref_segment
                        ORDER BY __sid DESC
                        LIMIT $step
                  ) AS TT2
    ";
                break;
        }

        $optional_fields = "";
        if (!empty($options['optional_fields'])) {
            $optional_fields = ', ' . implode(', ', $options['optional_fields']);
        }

        $query = "SELECT j.id AS jid,
                s.id_file,
                s.id_file_part,
                files.filename,
                s.id AS sid,
                s.segment,
                TO_BASE64(CONCAT(s.id_file_part, '_', s.internal_id)) as internal_id,
                s.segment_hash,
                IF ( st.status='NEW', NULL, st.translation ) AS translation,
                COALESCE( st.locked, 0 ) AS locked,
                st.status,
                COALESCE( time_to_edit, 0 ) AS time_to_edit,
                st.warning,
                sts.source_chunk_lengths,
                sts.target_chunk_lengths,
                sod.map AS data_ref_map,
                IF( ( s.id BETWEEN j.job_first_segment AND j.job_last_segment ) , 0, 1 ) AS readonly
                , COALESCE( autopropagated_from, 0 ) as autopropagated_from
                ,( SELECT COUNT( segment_hash )
                          FROM segment_translations
                          WHERE segment_hash = s.segment_hash
                          AND id_job =  j.id
                ) repetitions_in_chunk

                $optional_fields

                FROM segments s
                JOIN files ON files.id = s.id_file
                JOIN segment_translations st ON st.id_segment = s.id
                JOIN jobs j ON j.id = st.id_job
                LEFT JOIN segment_translations_splits sts ON sts.id_segment = s.id AND sts.id_job = :id_job
                LEFT JOIN segment_original_data sod ON sod.id_segment = s.id
                JOIN (

                  $subQuery

                ) AS TEMP ON TEMP.__sid = s.id

            WHERE j.id = :id_job
            AND j.password = :password
            ORDER BY sid
";

        $bind_keys = [
            'id_job' => $jStruct->id,
            'password' => $jStruct->password,
            'ref_segment' => $ref_segment
        ];

        $stm = $this->getDatabaseHandler()->getConnection()->prepare($query);

        return array_values($this->_fetchObjectMap($stm, SegmentUIStruct::class, $bind_keys));
    }

    /**
     * Reads the given segments of a chunk in the shape get-segments reads them, for a live
     * notification of their committed state. Ids outside the chunk are left out.
     *
     * Never cached: it runs right after a write, and a cached copy would predate it. Call it inside
     * a transaction, so the read goes to the primary and not to a replica that may lag the commit.
     *
     * @param JobStruct $chunk
     * @param list<int> $segmentIds
     *
     * @return list<SegmentUIStruct>
     * @throws Exception
     * @throws PDOException
     * @throws ReflectionException
     */
    public function getForNotification(JobStruct $chunk, array $segmentIds): array
    {
        if (empty($segmentIds)) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($segmentIds), '?'));

        $query = "SELECT
                s.id AS sid,
                s.segment,
                IF ( st.status='NEW', NULL, st.translation ) AS translation,
                COALESCE( st.locked, 0 ) AS locked,
                st.status,
                st.warning,
                st.version_number,
                sts.source_chunk_lengths,
                sts.target_chunk_lengths,
                sod.map AS data_ref_map,
                COALESCE( st.autopropagated_from, 0 ) AS autopropagated_from
            FROM segments s
            JOIN segment_translations st ON st.id_segment = s.id
            JOIN jobs j ON j.id = st.id_job
            LEFT JOIN segment_translations_splits sts ON sts.id_segment = s.id AND sts.id_job = j.id
            LEFT JOIN segment_original_data sod ON sod.id_segment = s.id
            WHERE j.id = ?
              AND j.password = ?
              AND s.id BETWEEN j.job_first_segment AND j.job_last_segment
              AND s.show_in_cattool = 1
              AND s.id IN ( $placeholders )
            ORDER BY s.id";

        $stm = $this->getDatabaseHandler()->getConnection()->prepare($query);

        return array_values($this->_fetchObjectMap(
            $stm,
            SegmentUIStruct::class,
            array_merge([$chunk->id, $chunk->password], array_map('intval', $segmentIds))
        ));
    }

    /**
     * @param JobStruct $jStruct
     * @param int $id_file
     *
     * @return list<array<string, scalar|null>>
     * @throws PDOException
     */
    public function getSegmentsDownload(JobStruct $jStruct, int $id_file): array
    {
        $query = "SELECT
            s.id AS sid, 
            s.segment, 
            s.internal_id,
            s.xliff_mrk_id AS mrk_id, 
            s.xliff_ext_prec_tags AS prev_tags, 
            s.xliff_ext_succ_tags AS succ_tags,
            s.xliff_mrk_ext_prec_tags AS mrk_prev_tags, 
            s.xliff_mrk_ext_succ_tags AS mrk_succ_tags,
            st.translation, 
            st.status,
            st.serialized_errors_list AS error,
            st.eq_word_count,
            s.raw_word_count,
            ste.source_page,
            IF( LOCATE( '3', ste.source_page ) > 0, 1, null ) AS r2,
            od.map as data_ref_map
        FROM files 
        JOIN segments s ON s.id_file = files.id
        LEFT JOIN segment_translations st ON s.id = st.id_segment AND st.id_job = :id_job
        LEFT JOIN segment_original_data od ON s.id = od.id_segment
        LEFT JOIN segment_translation_events ste ON s.id = ste.id_segment 
				AND ste.id_job = st.id_job
				AND ste.source_page = 3
				AND ste.version_number = st.version_number
				AND ste.final_revision = 1
        WHERE files.id = :id_file group by sid
";

        $bind_keys = [
            'id_job' => $jStruct->id,
            'id_file' => $id_file
        ];

        $stm = $this->getDatabaseHandler()->getConnection()->prepare($query);

        $stm->setFetchMode(PDO::FETCH_ASSOC);
        $stm->execute($bind_keys);

        return array_values($stm->fetchAll());
    }

    /**
     * @param int $jid
     * @param string $jpassword
     * @param int|null $sid
     *
     * @return list<ShapelessConcreteStruct|array{total_sources: int, first_of_my_job: int|null, translations_available: int}>
     * @throws Exception
     * @throws ReflectionException
     */
    public function getTranslationsMismatches(int $jid, string $jpassword, int $sid = null): array
    {
        // The global list is cached under the job's warnings map, which split/merge and every translation
        // write evict; the chunk list is not, so it is read fresh to never pair those rows with stale ranges.
        $jStructs = (new JobDao($this->database))->getNotDeletedById($jid, $sid === null ? 0 : $this->cacheTTL);
        $filtered = array_filter($jStructs, function ($item) use ($jpassword) {
            return $item->password == $jpassword;
        });

        $currentJob = array_pop($filtered);

        if (empty($currentJob) || empty($currentJob->id)) {
            return [];
        }

        /**
         * Get all the available translations for this segment id,
         * the number of equal translations,
         * a list of id,
         * and an editable boolean field identifying if jobs are mine or not
         *
         * ---------------------------------------
         * NOTE 2020-07-07
         * ---------------------------------------
         * A more strict condition was added to check the translation mismatch
         *
         */
        if ($sid != null) {
            $stmt = $this->_getStatementForQuery(self::$queryForLocalMismatches);

            $lastChunk = end($jStructs);
            if ($lastChunk === false) {
                return [];
            }

            return $this->_fetchObjectMap($stmt, ShapelessConcreteStruct::class, [
                    'job_first_segment' => $jStructs[0]->job_first_segment,
                    'job_last_segment' => $lastChunk->job_last_segment,
                    'job_password' => $currentJob->password,
                    'st_approved' => TranslationStatus::STATUS_APPROVED,
                    'st_approved2' => TranslationStatus::STATUS_APPROVED2,
                    'st_translated' => TranslationStatus::STATUS_TRANSLATED,
                    'id_job' => $jStructs[0]->id,
                    'id_segment' => $sid
                ]
            );
        } else {
            /*
             * This block of code makes the same of this query, but it is ~10 times faster for jobs that are split in a big number of chunks.
             * From 10s to 1,5s
             *
             *            $query = "
             *                SELECT
             *                COUNT( segment_hash ) AS total_sources,
             *                COUNT( DISTINCT translation ) AS translations_available,
             *                MIN( IF( password = :chunk_password AND id_segment between :chunk_first_segment AND :chunk_last_segment,  id_segment , NULL ) ) AS first_of_my_job
             *                    FROM segment_translations
             *                    JOIN jobs ON id_job = id AND id_segment between :job_first_segment AND :job_last_segment
             *                    WHERE id_job = :id_job
             *                    AND segment_translations.status IN( :st_translated , :st_approved )
             *                    GROUP BY segment_hash, CONCAT( id_job, '-', password )
             *                    HAVING translations_available > 1
             *            ";
             */
            $stmt = $this->_getStatementForQuery(self::$queryForGlobalMismatches);
            $list = $this->_fetchObjectMap($stmt, ShapelessConcreteStruct::class, [
                    'id_job' => $currentJob->id,
                    'st_approved' => TranslationStatus::STATUS_APPROVED,
                    'st_approved2' => TranslationStatus::STATUS_APPROVED2,
                    'st_translated' => TranslationStatus::STATUS_TRANSLATED,
                ],
                WarningDao::warningsKeyMap((int)$currentJob->id)
            );

            // create a specific array with segment id as a key
            $segment_list = [];
            array_walk($list, function ($element) use (&$segment_list) {
                $segment_list[$element['id_segment']] = $element;
            });
            unset($list);


            $twin_segments = [];
            $reverse_translation_index = [];
            foreach ($jStructs as $job) {
                for ($i = $job->job_first_segment; $i <= $job->job_last_segment; $i++) { // iterate only the job contained segments to avoid O( N^2 )

                    // segment_translations do not hold all the segments if they are not translatable, skip
                    if (!isset($segment_list[$i])) {
                        continue;
                    }

                    $segment_hash = $segment_list[$i]['segment_hash'];
                    $translation = $segment_list[$i]['translation'];
                    $unique_key = md5($translation . $segment_hash);

                    if (!isset($twin_segments[$segment_hash])) {
                        $twin_segments[$segment_hash] = [
                            'total_sources' => 0,
                            'translations' => [],
                            'first_of_my_job' => null,
                            'translations_available' => 0
                        ];
                    }

                    $twin_segments[$segment_hash]['total_sources'] += 1;

                    // array_unique: the translation related to a specific segment_hash
                    if (!isset($reverse_translation_index[$unique_key])) {
                        $twin_segments[$segment_hash]['translations'][] = $translation;
                    }

                    $reverse_translation_index[$unique_key] = $segment_hash;

                    if ($job->password == $currentJob->password && !isset($twin_segments[$segment_hash]['first_of_my_job'])) {
                        $twin_segments[$segment_hash]['first_of_my_job'] = $i;
                    }
                }
            }

            unset($reverse_translation_index);
            unset($segment_list);

            foreach ($twin_segments as $segment_hash => $element) {
                if ($element['total_sources'] > 1 && count($element['translations']) > 1 && isset($element['first_of_my_job'])) {
                    $twin_segments[$segment_hash]['translations_available'] = count($element['translations']);
                    unset($twin_segments[$segment_hash]['translations']); // free memory
                } else {
                    unset($twin_segments[$segment_hash]); // remove unwanted segments
                }
            }

            return array_values($twin_segments);
        }
    }

    /**
     * @param int $sid
     * @param int $jid
     * @param string $password
     * @param bool $getTranslatedInstead
     *
     * @return list<array{id: int, status: string|null}>
     * @throws PDOException
     */
    public function getNextSegment(int $sid, int $jid, string $password = '', bool $getTranslatedInstead = false): array
    {
        if (!$getTranslatedInstead) {
            $translationStatus = " ( st.status IN (
                '" . TranslationStatus::STATUS_NEW . "',
                '" . TranslationStatus::STATUS_DRAFT . "',
                '" . TranslationStatus::STATUS_REJECTED . "'
            ) OR st.status IS NULL )"; //status NULL isn't possible
        } else {
            $translationStatus = " st.status IN(
            '" . TranslationStatus::STATUS_TRANSLATED . "',
            '" . TranslationStatus::STATUS_APPROVED . "'
        )";
        }

        $bind_values = [
            'jid' => $jid,
            'sid' => $sid,
            'password' => $password
        ];

        $query = "SELECT s.id, st.status
		FROM segments AS s
		JOIN segment_translations st ON st.id_segment = s.id
		JOIN jobs ON jobs.id = st.id_job
		WHERE jobs.id = :jid
		AND jobs.password = :password
		AND $translationStatus
		AND s.show_in_cattool = 1
		AND s.id <> :sid
		AND s.id BETWEEN jobs.job_first_segment AND jobs.job_last_segment
		";

        $stmt = $this->database->getConnection()->prepare($query);
        $stmt->setFetchMode(PDO::FETCH_ASSOC);
        $stmt->execute($bind_values);

        return array_values($stmt->fetchAll());
    }

    /**
     * @param int $idJob
     * @param string $password
     * @param int $limit
     * @param int $offset
     * @param int $ttl
     *
     * @return ShapelessConcreteStruct[]
     * @throws Exception
     * @throws PDOException
     * @throws ReflectionException
     */
    public function getSegmentsForAnalysisFromIdJobAndPassword(int $idJob, string $password, int $limit, int $offset, int $ttl = 0): array
    {
        $conn = $this->database->getConnection();
        $query = "
            SELECT
                p.name as project_name,
                s.id,
                j.id as id_job,
                j.password as job_password,
                j.source,
                j.target,
                s.segment,
                st.translation,
                st.status,
                s.raw_word_count,
                st.eq_word_count,
                st.match_type,
                ste.source_page,
                ste.create_date as last_edit,
                f.filename,
                fp.tag_key,
                fp.tag_value,
                IF( LOCATE( '1', _page ) > 0, 1, null ) AS has_t,
                IF( LOCATE( '2', _page ) > 0, 2, null ) AS has_r1,
                IF( LOCATE( '3', _page ) > 0, 3, null ) AS has_r2
            FROM
                jobs j
            JOIN
                projects p ON p.id = j.id_project
            JOIN
                segment_translations st ON j.id = st.id_job AND st.id_segment BETWEEN j.job_first_segment AND j.job_last_segment
            JOIN
                segments s on s.id = st.id_segment
            LEFT JOIN
                files f ON s.id_file = f.id
            LEFT JOIN
                files_parts fp ON fp.id = s.id_file_part
            LEFT JOIN (
                SELECT id_job, id_segment, group_concat( distinct source_page )  as _page
                FROM segment_translation_events stex
                JOIN
                    jobs j ON stex.id_job = j.id
                WHERE stex.id_job = j.id
                    AND j.id = :id_job
                    AND j.password = :password
                GROUP BY stex.id_segment
            ) AS XX ON XX.id_segment = st.id_segment
            LEFT JOIN
                (
                    SELECT
                       id_segment AS ste_id_segment, source_page, create_date
                    FROM
                        segment_translation_events
                    JOIN (
                        SELECT
                            MAX(ste.id) AS _m_id
                                FROM
                            segment_translation_events ste
                        JOIN
                            jobs j ON ste.id_job = j.id
                        JOIN
                            projects p ON p.id = j.id_project
                        WHERE
                            j.id = :id_job
                        AND
                            j.password = :password
                        AND id_segment BETWEEN (j.job_first_segment + " . $offset . ") AND ( j.job_first_segment + " . ($limit + $offset) . " )
                            GROUP BY id_segment
                            LIMIT " . $limit . "
                        ) AS X ON _m_id = segment_translation_events.id
                ) ste ON ste.ste_id_segment = st.id_segment
            WHERE
                j.id = :id_job
            AND
                j.password = :password
            LIMIT " . $limit . " offset " . $offset;

        $stmt = $conn->prepare($query);

        return $this->setCacheTTL($ttl)->_fetchObjectMap($stmt, ShapelessConcreteStruct::class, [
            'id_job' => $idJob,
            'password' => $password,
        ]);
    }

    /**
     * @param int $idProject
     * @param string $password
     * @param int $limit
     * @param int $offset
     * @param int $ttl
     *
     * @return ShapelessConcreteStruct[]
     * @throws Exception
     * @throws PDOException
     * @throws ReflectionException
     */
    public function getSegmentsForAnalysisFromIdProjectAndPassword(int $idProject, string $password, int $limit, int $offset, int $ttl = 0): array
    {
        $conn = $this->database->getConnection();
        $query = "
            SELECT
                p.name as project_name,
                s.id,
                j.id as id_job,
                j.password as job_password,
                j.source,
                j.target,
                s.segment,
                st.translation,
                st.status,
                s.raw_word_count,
                st.eq_word_count,
                st.match_type,
                ste.source_page,
                ste.create_date as last_edit,
                f.filename,
                fp.tag_key,
                fp.tag_value,
                IF( LOCATE( '1', _page ) > 0, 1, null ) AS has_t,
                IF( LOCATE( '2', _page ) > 0, 2, null ) AS has_r1,
                IF( LOCATE( '3', _page ) > 0, 3, null ) AS has_r2
            FROM
                jobs j
            JOIN
                projects p ON p.id = j.id_project
            JOIN
                segment_translations st ON j.id = st.id_job AND st.id_segment BETWEEN j.job_first_segment AND j.job_last_segment
            JOIN
                segments s on s.id = st.id_segment
            LEFT JOIN
                files f ON s.id_file = f.id
            LEFT JOIN
                files_parts fp ON fp.id = s.id_file_part
            LEFT JOIN (
                SELECT id_job, id_segment, group_concat( distinct source_page )  as _page
                FROM segment_translation_events stex
                JOIN
                    jobs j ON stex.id_job = j.id
                WHERE stex.id_job = j.id
                    AND id_project = :id_project
                GROUP BY stex.id_segment
            ) AS XX ON XX.id_segment = st.id_segment
            LEFT JOIN
                (
                    SELECT
                       id_segment AS ste_id_segment, source_page, create_date
                    FROM
                        segment_translation_events
                    JOIN (
                        SELECT
                            MAX(ste.id) AS _m_id
                                FROM
                            segment_translation_events ste
                        JOIN
                            jobs j ON ste.id_job = j.id
                        JOIN
                            projects p ON p.id = j.id_project
                        WHERE
                            p.id = :id_project
                        AND id_segment BETWEEN (j.job_first_segment + " . $offset . ") AND ( j.job_first_segment + " . ($limit + $offset) . " )
                            GROUP BY id_segment
                            LIMIT " . $limit . "
                        ) AS X ON _m_id = segment_translation_events.id
                ) ste ON ste.ste_id_segment = st.id_segment
            WHERE
                p.id = :id_project
            AND
                p.password = :password
            LIMIT " . $limit . " offset " . $offset;

        $stmt = $conn->prepare($query);

        return $this->setCacheTTL($ttl)->_fetchObjectMap($stmt, ShapelessConcreteStruct::class, [
            'id_project' => $idProject,
            'password' => $password,
        ]);
    }
}
