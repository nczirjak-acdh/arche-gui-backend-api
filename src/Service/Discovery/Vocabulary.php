<?php

declare(strict_types=1);

namespace App\Service\Discovery;

use App\Service\ArcheContext;
use Closure;
use PDO;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

final class Vocabulary
{
    // The materialized views include private records. Keep the concept ID from
    // usage_raw so a private concept on a public record cannot supply a label.
    private const PUBLIC_USAGE = <<<'SQL'
        WITH readable AS NOT MATERIALIZED (
            SELECT r.id FROM resources r
            WHERE r.state = 'active' AND EXISTS (
                SELECT 1 FROM metadata m
                WHERE m.id = r.id AND m.property = :acl AND m.value = :role
            )
        ), visible AS NOT MATERIALIZED (
            SELECT t.id, t.label, t.lang, t.normalized, u.id AS record, u.property, u.concept_id
            FROM gui.terms t
            JOIN gui.usage_raw u USING (label, lang)
            JOIN readable p ON p.id = u.id
            WHERE t.lang IN ('en', 'de') AND trim(t.label) <> ''
              AND (u.concept_id IS NULL OR EXISTS (SELECT 1 FROM readable c WHERE c.id = u.concept_id))
        )
        SQL;

    public function __construct(
        #[AutowireServiceClosure(ArcheContext::class)] private readonly Closure $context,
        private readonly ArcheClient $client,
        private readonly LoggerInterface $logger,
        private readonly CacheInterface $cache,
    ) {
    }

    /** @return array<string, array<string, string>> Queries keyed by language and display label. */
    public function randomExamples(): array
    {
        try {
            $rows = $this->rows(<<<'SQL'
                , candidates AS (
                    SELECT DISTINCT lang, trim(label) AS label FROM visible
                    WHERE char_length(trim(label)) BETWEEN 2 AND 120 AND label ~ '[[:alnum:]]'
                ), ranked AS (
                    SELECT lang, label, row_number() OVER (PARTITION BY lang ORDER BY random()) AS n
                    FROM candidates
                )
                SELECT lang, label FROM ranked WHERE n <= 15 ORDER BY n
                SQL);
        } catch (\RuntimeException $error) {
            $this->unavailable($error);
            return [];
        }

        $queries = [];
        foreach ($rows as $row) {
            $queries[$row['lang']][$row['label']] = $row['label'];
        }
        return $queries;
    }

    public function stats(): ?array
    {
        try {
            return $this->cache->get('discovery.stats.' . sha1($this->client->baseUrl), function (ItemInterface $item): array {
                $item->expiresAfter(300);
                $stats = $this->rows(<<<'SQL'
                    , usages AS MATERIALIZED (
                        SELECT id, record, concept_id FROM visible
                    ), concepts AS (
                        SELECT DISTINCT id, concept_id FROM usages WHERE concept_id IS NOT NULL
                    )
                    SELECT count(DISTINCT id) AS terms,
                           count(*) AS topic_statements,
                           count(DISTINCT record) AS topic_records,
                           (SELECT count(DISTINCT (a.a, a.b)) FROM gui.aliases a
                            JOIN concepts c ON c.id = a.a AND c.concept_id = a.evidence
                            JOIN concepts d ON d.id = a.b AND d.concept_id = a.evidence) AS alias_pairs,
                           (SELECT count(*) FROM (
                               SELECT r.a, r.b FROM gui.related r
                               JOIN usages x ON x.id = r.a
                               JOIN usages y ON y.id = r.b AND y.record = x.record
                               GROUP BY r.a, r.b HAVING count(*) >= 3
                           ) pairs) AS related_pairs
                    FROM usages
                    SQL)[0];

                return $stats + [
                    'source_type' => 'postgresql',
                    'languages' => SearchInput::LANGUAGES,
                    'terms_used_as_subject' => $stats['terms'],
                    'selected_statements' => $stats['topic_statements'],
                    'cooccurrence_skipped_records' => 0,
                    'unresolved_topic_uris' => 0,
                    'builder' => 'postgresql-views',
                    'built_at' => null,
                    'seconds' => null,
                ];
            });
        } catch (\RuntimeException $error) {
            $this->unavailable($error);
            return null;
        }
    }

    public function analyze(string $query): array
    {
        $result = [
            'topics' => [],
            'expansions' => [],
            'evidence' => [],
            'related_suggestions' => [],
            'available' => false,
        ];

        // IDs are row numbers and may change at refresh. Hold one snapshot across all reads.
        $owned = false;
        try {
            $db = ($this->context)()->getPdo();
            if (!$db->inTransaction()) {
                $owned = $db->beginTransaction();
                $db->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
            }
            $matches = $this->matches($query);
            if ($matches) {
                $ids = ['ids' => implode(',', array_keys($matches))];
                $examples = $this->examples($ids);
                $aliases = $this->aliases($ids);
                $relatedByTerm = $this->related($ids);
            }
            if ($owned) {
                $db->commit();
            }
            $result['available'] = true;
        } catch (\RuntimeException $error) {
            $this->unavailable($error);
            return $result;
        } finally {
            if ($owned && $db->inTransaction()) {
                $db->rollBack();
            }
        }

        $suggestions = [];
        $expansions = [];
        foreach ($matches as $term) {
            $id = (int) $term['id'];
            $result['topics'][] = $term['label'];
            $expansions[$term['label']] = true;
            $result['evidence'][] = $term + [
                'matched_via' => 'source_label',
                'provenance' => $examples[$id] ?? ['subject_examples' => [], 'concept_examples' => []],
            ];

            foreach ($aliases[$id] ?? [] as $alias) {
                if (count($expansions) < 12 && mb_strlen($alias['label'], 'UTF-8') <= 120) {
                    $expansions[$alias['label']] = true;
                }
                $result['evidence'][] = $alias + [
                    'matched_via' => 'rdf_alias',
                    'from_term' => $term['label'],
                ];
            }

            foreach ($relatedByTerm[$id] ?? [] as $related) {
                $relatedId = $related['id'];
                if (!isset($matches[$relatedId]) &&
                    $related['shared_records'] > ($suggestions[$relatedId]['shared_records'] ?? 0)) {
                    $suggestions[$relatedId] = $related + [
                        'relation' => 'cooccurrence',
                        'from_term' => $term['label'],
                    ];
                }
            }
        }

        usort($suggestions, static fn (array $a, array $b): int =>
            ($b['shared_records'] <=> $a['shared_records']) ?: ($a['id'] <=> $b['id']));
        $result['topics'] = array_values(array_unique($result['topics']));
        $result['expansions'] = array_slice(array_values(array_filter(
            array_map('strval', array_keys($expansions)),
            static fn (string $term): bool => mb_strlen($term, 'UTF-8') <= 120,
        )), 0, 12);
        $result['evidence'] = array_slice($result['evidence'], 0, 60);
        $result['related_suggestions'] = array_slice($suggestions, 0, 8);
        return $result;
    }

    
    private function matches(string $query): array
    {
        if ($query === '') {
            $this->rows('SELECT 1 FROM visible LIMIT 0');
            return [];
        }
        preg_match_all('/[^\W_]+/u', $query, $tokens);
        $words = array_slice($tokens[0], 0, 40);
        $phrases = [$query];
        for ($start = 0; $start < count($words); ++$start) {
            for ($length = 1; $length <= min(6, count($words) - $start); ++$length) {
                $phrases[] = implode(' ', array_slice($words, $start, $length));
            }
        }

        // Match the exact Unicode normalization used by gui.terms in a single lookup.
        $rows = $this->rows(<<<'SQL'
            , phrases AS (
                SELECT regexp_replace(normalize(replace(translate(lower(trim(phrase)), 'äöü', 'aou'),
                       'ß', 'ss'), NFD), '[\u0300-\u036f]', '', 'g') AS normalized,
                       min(position) AS priority
                FROM json_array_elements_text(:phrases) WITH ORDINALITY AS q(phrase, position)
                GROUP BY 1
            )
            SELECT v.id, v.label, v.lang, count(*) AS record_count
            FROM phrases p JOIN visible v USING (normalized)
            GROUP BY v.id, v.label, v.lang, p.priority
            ORDER BY p.priority, record_count DESC, v.id LIMIT 20
            SQL, ['phrases' => json_encode(array_values(array_unique($phrases)), JSON_THROW_ON_ERROR)]);
        return array_column($rows, null, 'id');
    }
    
    /**
     * Provide the example tags for the discovery search
     * @param array $ids
     * @return array
     */
    private function examples(array $ids): array
    {
        $rows = $this->rows(<<<'SQL'
            , matched AS (
                SELECT * FROM visible WHERE id = ANY(string_to_array(:ids, ',')::bigint[])
            ), samples AS (
                SELECT DISTINCT m.id, u.record, u.property
                FROM matched m JOIN gui.usage u ON u.term_id = m.id
                    AND u.record = m.record AND u.property = m.property
            ), concepts AS (
                SELECT DISTINCT m.id, m.concept_id, l.property
                FROM matched m JOIN metadata l ON l.id = m.concept_id
                    AND l.lang = m.lang AND l.value = m.label
                WHERE l.property IN ('http://www.w3.org/2004/02/skos/core#prefLabel',
                                     'http://www.w3.org/2004/02/skos/core#altLabel')
            )
            SELECT id, record, property, false AS concept FROM (
                SELECT *, row_number() OVER (PARTITION BY id ORDER BY record, property) AS n FROM samples
            ) s WHERE n <= 3
            UNION ALL
            SELECT id, concept_id, property, true FROM (
                SELECT *, row_number() OVER (PARTITION BY id ORDER BY concept_id, property) AS n FROM concepts
            ) c WHERE n <= 3
            ORDER BY id, record, property
            SQL, $ids);

        $examples = [];
        foreach ($rows as $row) {
            $id = $row['id'];
            $examples[$id] ??= ['subject_examples' => [], 'concept_examples' => []];
            $uri = $this->client->baseUrl . '/' . $row['record'];
            if ($row['concept']) {
                $examples[$id]['concept_examples'][] = ['uri' => $uri, 'label_property' => $row['property']];
            } else {
                $examples[$id]['subject_examples'][] = [
                    'record' => $uri,
                    'property' => SearchService::SCHEMA . $row['property'],
                    'topic_uri' => '',
                ];
            }
        }
        return $examples;
    }

    private function aliases(array $ids): array
    {
        return $this->rows(<<<'SQL'
            , pairs AS (
                SELECT DISTINCT m.id AS origin, a.evidence,
                       CASE WHEN a.a = m.id THEN a.b ELSE a.a END AS other
                FROM visible m JOIN gui.aliases a ON (a.a = m.id OR a.b = m.id)
                    AND a.evidence = m.concept_id
                WHERE m.id = ANY(string_to_array(:ids, ',')::bigint[])
            ), ranked AS (
                SELECT p.origin, v.id, v.label, v.lang, count(*) AS record_count, p.evidence,
                       row_number() OVER (PARTITION BY p.origin ORDER BY count(*) DESC, v.id, p.evidence) AS n
                FROM pairs p JOIN visible v ON v.id = p.other
                GROUP BY p.origin, v.id, v.label, v.lang, p.evidence
                HAVING bool_or(v.concept_id = p.evidence)
            )
            SELECT origin, id, label, lang, record_count, 'same_concept' AS kind,
                   :base || '/' || evidence AS evidence
            FROM ranked WHERE n <= 20 ORDER BY origin, n
            SQL, $ids + ['base' => $this->client->baseUrl], PDO::FETCH_GROUP);
    }

    private function related(array $ids): array
    {
        // gui.related has an unnamed score column. Recalculate it for public usages only.
        return $this->rows(<<<'SQL'
            , matched AS (
                SELECT id, record, count(*) OVER (PARTITION BY id) AS total
                FROM visible WHERE id = ANY(string_to_array(:ids, ',')::bigint[])
            ), pairs AS (
                SELECT m.id AS origin, v.id, m.total, count(*) AS shared_records
                FROM matched m JOIN gui.related r ON r.a = m.id OR r.b = m.id
                JOIN visible v ON v.id = CASE WHEN r.a = m.id THEN r.b ELSE r.a END
                    AND v.record = m.record
                GROUP BY m.id, v.id, m.total HAVING count(*) >= 3
            ), counts AS (
                SELECT id, label, lang, count(*) AS record_count
                FROM visible WHERE id IN (SELECT id FROM pairs) GROUP BY id, label, lang
            ), scores AS (
                SELECT p.origin, c.*, p.shared_records,
                       p.shared_records::double precision / least(p.total, c.record_count) AS confidence
                FROM pairs p JOIN counts c USING (id)
            )
            SELECT origin, id, label, lang, record_count, shared_records, confidence FROM (
                SELECT *, row_number() OVER (
                    PARTITION BY origin ORDER BY confidence DESC, shared_records DESC, id
                ) AS n FROM scores
            ) ranked WHERE n <= 8 ORDER BY origin, n
            SQL, $ids, PDO::FETCH_GROUP);
    }

    private function rows(string $sql, array $parameters = [], int $mode = 0): array
    {
        $context = ($this->context)();
        $config = $context->getConfig()->asArray();
        $acl = $config['accessControl']['schema']['read'] ?? $config['schema']['aclRead'] ?? null;
        $role = $config['accessControl']['publicRole'] ?? $config['publicRole'] ?? null;
        if (!is_string($acl) || trim($acl) === '' || !is_string($role) || trim($role) === '') {
            throw new \RuntimeException('Missing public read configuration.');
        }
        $statement = $context->getPdo()->prepare(self::PUBLIC_USAGE . "\n" . $sql);
        $statement->execute($parameters + ['acl' => $acl, 'role' => $role]);
        return $statement->fetchAll(PDO::FETCH_ASSOC | $mode);
    }

    private function unavailable(\RuntimeException $error): void
    {
        $this->logger->warning('Discovery vocabulary unavailable.', ['code' => $error->getCode()]);
    }
}
