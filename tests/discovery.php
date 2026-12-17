<?php

declare(strict_types=1);

use App\Kernel;
use App\Service\Discovery\ArcheClient;
use App\Service\Discovery\ArcheConfiguration;
use App\Service\ArcheContext;
use App\Service\Discovery\SearchService;
use acdhOeaw\arche\lib\Config;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Request;

require dirname(__DIR__) . '/vendor/autoload.php';

function checkDiscovery(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$directory = sys_get_temp_dir() . '/arche-discovery-test-' . bin2hex(random_bytes(6));
mkdir($directory, 0700);
$kernel = new class('test', false, $directory) extends Kernel {
    public function __construct(string $environment, bool $debug, private readonly string $directory)
    {
        parent::__construct($environment, $debug);
    }

    public function getCacheDir(): string
    {
        return $this->directory . '/cache';
    }

    public function getLogDir(): string
    {
        return $this->directory . '/log';
    }

    protected function build(ContainerBuilder $container): void
    {
        $container->addCompilerPass(new class implements CompilerPassInterface {
            public function process(ContainerBuilder $container): void
            {
                $container->getDefinition(ArcheContext::class)->setSynthetic(true)->setPublic(true);
                $container->getDefinition(ArcheClient::class)->setPublic(true);
            }
        });
    }
};

try {
    $dsn = getenv('DISCOVERY_TEST_DSN');
    foreach ([
        'APP_SECRET' => 'discovery-test',
        'DEFAULT_URI' => 'http://localhost',
        'CORS_ALLOW_ORIGIN' => '^http://localhost:5173$',
    ] as $key => $value) {
        $_SERVER[$key] = $_ENV[$key] = $value;
    }

    $db = $dsn ? new PDO($dsn) : null;
    if ($db) {
        $db->beginTransaction();
        $db->exec(file_get_contents(__DIR__ . '/fixtures/discovery-views.sql'));
    } else {
        echo "Set DISCOVERY_TEST_DSN to an empty PostgreSQL database for vocabulary checks.\n";
    }

    mkdir($directory . '/src/arche-config', 0700, true);
    file_put_contents($directory . '/src/arche-config/config-gui.yaml', <<<'YAML'
        rest:
            urlBase: 'https://arche.example.test/'
            pathBase: '/configured/api/'
        YAML);
    $baseUrl = 'https://arche.example.test/configured/api';
    $fixture = file_get_contents(__DIR__ . '/fixtures/discovery-search.nt');
    $longDescription = str_repeat('Documentation for archaeological objects. ', 400);
    $fixture .= sprintf(
        <<<'NT'

        <%s/2> <%shasDescription> "%s\nSource quoted as \"text\"."@de .

        NT,
        $baseUrl,
        SearchService::SCHEMA,
        $longDescription,
    );
    $emptyFixture = sprintf('<%s/> <search://count> "0" .', $baseUrl);
    $history = [];
    $handler = HandlerStack::create(new MockHandler([
        new Response(200, [], $fixture),
        new Response(200, [], $fixture),
        new Response(200, [], $emptyFixture),
        new Response(404),
        new Response(429),
        new Response(200, [], '<html>Unusable upstream response</html>'),
        new Response(200, [], $emptyFixture),
        new Response(200, [], $fixture),
        new Response(200, [], $emptyFixture),
    ]));
    $handler->push(Middleware::history($history));
    $kernel->boot();
    $context = new class($db) extends ArcheContext {
        public function __construct(public ?PDO $database) {}

        public function getPdo(): PDO
        {
            return $this->database ?? throw new PDOException('Test database unavailable');
        }

        public function getConfig(): Config
        {
            return new Config((object) ['schema' => ['aclRead' => 'acl'], 'publicRole' => 'public']);
        }
    };
    $kernel->getContainer()->set(ArcheContext::class, $context);
    $kernel->getContainer()->set(
        ArcheClient::class,
        new ArcheClient(new ArcheConfiguration($directory), new Client(['handler' => $handler])),
    );

    $request = static function (string $path, int $status = 200, string $method = 'GET', ?string $body = null, string $type = 'application/json') use ($kernel): array {
        $request = Request::create('/api/discovery' . $path, $method, server: [
            'CONTENT_TYPE' => $type,
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_ORIGIN' => 'http://localhost:5173',
        ], content: $body);
        $response = $kernel->handle($request);
        $kernel->terminate($request, $response);
        checkDiscovery($response->getStatusCode() === $status, sprintf(
            '%s %s expected HTTP %d, got HTTP %d. %s',
            $method, $path, $status, $response->getStatusCode(), substr($response->getContent(), 0, 300),
        ));
        checkDiscovery($response->headers->get('Access-Control-Allow-Origin') === 'http://localhost:5173', 'CORS header missing.');
        return json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR);
    };

    $status = $request('/status');
    checkDiscovery($status['endpoint'] === $baseUrl . '/search', 'Status did not report the configured search URL.');
    checkDiscovery(
        $status['date_types'] === ['coverage', 'created', 'original'] && $status['default_date_type'] === 'coverage',
        'Date filter options are missing from status.',
    );
    checkDiscovery($status['languages'] === ['en', 'de'], 'Status configuration is incorrect.');
    checkDiscovery(!isset($status['vocabulary']['source']), 'Status exposed a local filesystem path.');
    $examples = $request('/examples')['examples'];
    checkDiscovery(count($examples) === 15 && count(array_unique(array_column($examples, 'q'))) === 15,
        'Expected 15 distinct example queries.');
    $languages = array_count_values(array_column($examples, 'lang'));
    checkDiscovery($languages['en'] === 8 && $languages['de'] === 7, 'Incorrect example language mix.');
    foreach ($examples as $example) {
        checkDiscovery(array_keys($example) === ['label', 'q', 'lang'] && is_string($example['label'])
            && is_string($example['q']) && $example['q'] !== '', 'Invalid example format.');
    }

    if ($db) {
        $queries = array_column($examples, 'q');
        checkDiscovery(!array_diff(['Letters', 'Archives', 'Briefe', 'Café'], $queries)
            && !array_intersect(['Private', 'Hidden', 'Deleted', 'Lettres'], $queries),
            'Examples must use public vocabulary terms only.');
        $stats = $status['vocabulary'];
        $emptyQuery = $request('/vocabulary');
        checkDiscovery($emptyQuery['stats'] === $stats && $emptyQuery['analysis']['available']
            && $emptyQuery['analysis']['topics'] === [], 'Empty vocabulary lookup failed.');
        checkDiscovery($stats['terms'] === 4 && $stats['alias_pairs'] === 1 && $stats['related_pairs'] === 3
            && $stats['topic_records'] === 3 && $stats['topic_statements'] === 10, 'Public counts incorrect.');
        $vocabulary = $request('/vocabulary?q=Letters')['analysis'];
        checkDiscovery(in_array('Briefe', $vocabulary['expansions'], true), 'The German alias was not found.');
        checkDiscovery(in_array('Archives', array_column($vocabulary['related_suggestions'], 'label'), true), 'Related vocabulary is missing.');
        checkDiscovery(!in_array('Archives', $vocabulary['expansions'], true), 'Related terms must not expand the query.');
        $source = $vocabulary['evidence'][0];
        $alias = $vocabulary['evidence'][1];
        checkDiscovery($source['record_count'] === 3 && is_int($source['id'])
            && $source['provenance']['subject_examples'][0] === [
                'record' => $baseUrl . '/1', 'property' => SearchService::SCHEMA . 'hasCategory', 'topic_uri' => '',
            ] && $source['provenance']['concept_examples'] === [[
                'uri' => $baseUrl . '/6', 'label_property' => 'http://www.w3.org/2004/02/skos/core#prefLabel',
            ]], 'Incorrect vocabulary provenance.');
        checkDiscovery($alias['kind'] === 'same_concept' && $alias['evidence'] === $baseUrl . '/6'
            && $alias['label'] === 'Briefe' && count($vocabulary['evidence']) === 2, 'Incorrect alias evidence.');
        $related = $vocabulary['related_suggestions'][0];
        checkDiscovery($related['shared_records'] === 3 && $related['confidence'] == 1, 'Wrong public confidence.');
        checkDiscovery($request('/vocabulary?q=Private%20Deleted%20Hidden%20Lettres')['analysis']['topics'] === [],
            'Restricted, deleted or unsupported terms exposed.');
        checkDiscovery($request('/vocabulary?q=cafe')['analysis']['topics'] === ['Café'], 'Normalization mismatch.');
        checkDiscovery(in_array('Letters', $request('/vocabulary?q=Briefe')['analysis']['expansions'], true),
            'Missing reverse alias.');
        $multiple = $request('/vocabulary?q=Letters%20Archives')['analysis'];
        checkDiscovery($multiple['topics'] === ['Letters', 'Archives']
            && $multiple['evidence'][2]['provenance']['subject_examples'][0]['property'] === SearchService::SCHEMA . 'hasTag'
            && !in_array('Archives', array_column($multiple['related_suggestions'], 'label'), true),
            'Multi-term matching lost provenance or suggested an existing match.');
    }

    $result = $request('/search?q=Letters&lang=de&page=2&kind=TopCollection&scope=main');
    checkDiscovery($result['total'] === 41 && $result['has_next'] && $result['has_previous'], 'Search pagination is incorrect.');
    checkDiscovery(array_column($result['results'], 'id') === ['1', '2'], 'Search returned non-matches or incorrect order.');
    checkDiscovery($result['results'][1]['title'] === 'Zweite Sammlung', 'The German title was not selected.');
    checkDiscovery(
        $result['results'][1]['description'] === $longDescription . "\n" . 'Source quoted as "text".',
        'A long RDF description must parse and preserve escaped newlines and quotes.',
    );
    checkDiscovery(str_contains($result['results'][0]['description'], '"quotes", é and 😀'), 'RDF literal escaping or Unicode was lost.');
    checkDiscovery($result['results'][0]['matches'][0]['value'] === 'Letters with quotes', 'Match snippet contains highlight markup.');
    $parent = array_values(array_filter($result['results'][1]['facts'], static fn (array $fact): bool =>
        $fact['property'] === SearchService::SCHEMA . 'isPartOf'))[0];
    checkDiscovery($parent['label'] === 'Related record only' && $parent['is_uri'], 'Linked metadata was not resolved.');

    $upstream = $history[0]['request'];
    parse_str((string) $upstream->getBody(), $parameters);
    checkDiscovery(
        $upstream->getMethod() === 'POST' && (string) $upstream->getUri() === $baseUrl . '/search',
        'The search request did not use the configured ARCHE URL.',
    );
    checkDiscovery(in_array(SearchService::SCHEMA . 'hasTag', $parameters['property'][0], true) && $parameters['offset'] === '20', 'Incorrect upstream scope or offset.');
    checkDiscovery($parameters['value'][1] === SearchService::SCHEMA . 'TopCollection', 'Record type was not sent to ARCHE.');
    if ($db) {
        checkDiscovery($result['vocabulary'] === $vocabulary && str_contains($parameters['value'][0], '"Briefe"'),
            'Vocabulary expansion was not sent to ARCHE.');
    }

    $record = $request('/records/2?lang=en');
    checkDiscovery($record['title'] === 'Second collection' && $record['id'] === '2', 'English record metadata was not returned.');
    $metadataUri = $history[1]['request']->getUri()->withQuery('');
    checkDiscovery((string) $metadataUri === $baseUrl . '/2/metadata', 'Incorrect upstream metadata endpoint.');

    $empty = $request('/search', 200, 'POST', '{"q":"Letters OR Maps","mode":"original","scope":"title"}');
    checkDiscovery($empty['results'] === [] && $empty['pages'] === 0 && $empty['expression'] === 'Letters OR Maps', 'Original mode or empty result handling is incorrect.');
    $request('/search?lang=fr&q=Letters', 400);
    $request('/search?q=Letters&page=1001', 400);
    $request('/search', 400, 'POST', '{');
    $request('/search', 415, 'POST', 'q=Letters', 'application/x-www-form-urlencoded');
    $request('/records/not-an-id', 400);
    $request('/records/999', 404);
    $request('/search?q=Letters', 503);
    $request('/search?q=Letters', 502);

    if ($db) {
        $db->exec(<<<'SQL'
            INSERT INTO metadata
            SELECT 1, 'https://vocabs.acdh.oeaw.ac.at/schema#hasTag', lang || ' sample ' || i, lang
            FROM generate_series(1, 50) i CROSS JOIN (VALUES ('en'), ('de')) AS languages(lang);
            REFRESH MATERIALIZED VIEW gui.usage_raw;
            REFRESH MATERIALIZED VIEW gui.terms;
            SQL);
        $first = array_column($request('/examples')['examples'], 'q');
        $second = array_column($request('/examples')['examples'], 'q');
        checkDiscovery(count($first) === 15 && count($second) === 15 && array_diff($first, $second),
            'Requests must sample different terms, not just shuffle their order.');
    }
    if ($db) {
        $db->rollBack();
        // Now exercise a missing schema without an enclosing test transaction.
    }
    $kernel->getContainer()->get('cache.app')->clear();
    $missing = $request('/vocabulary?q=Letters');
    checkDiscovery($missing['stats'] === null && !$missing['analysis']['available'], 'An unavailable database did not degrade gracefully.');

    checkDiscovery(!$db || !$db->inTransaction(), 'A failed lookup left the shared connection in a transaction.');
    $context->database = null;
    $fallback = $request('/search?q=Letters');
    checkDiscovery(!$fallback['vocabulary']['available'] && $fallback['expression'] === '"Letters"', 'Search must work without the vocabulary views.');

    checkDiscovery($fallback['date_filter'] === null, 'A regular text search must leave the date filter inactive.');
    $request('/search', 400);
    $request('/search?q=Letters&date_from=2023-02-29', 400);
    $request('/search?q=Letters&date_from=-0100&date_to=-0200', 400);
    $request('/search?q=Letters&date_to=0000', 400);
    $request('/search?q=Letters&date_from=1800&date_type=unknown', 400);

    $dated = $request('/search?q=Letters&scope=title&kind=TopCollection&date_from=1500&date_to=1600');
    $searchRequest = end($history)['request'];
    parse_str((string) $searchRequest->getBody(), $datedParameters);
    $schema = SearchService::SCHEMA;
    $coverage = [$schema . 'hasCoverageStartDate', $schema . 'hasCoverageEndDate'];
    $xsdDate = 'http://www.w3.org/2001/XMLSchema#date';
    checkDiscovery(
        $dated['date_filter'] === ['type' => 'coverage', 'from' => '1500-01-01', 'to' => '1600-12-31']
            && $datedParameters['operator'] === ['@@', '=', '>=', '<=']
            && $datedParameters['value'] === ['"Letters"', $schema . 'TopCollection', '1500-01-01', '1600-12-31']
            && $datedParameters['property'][2] === $coverage && $datedParameters['property'][3] === $coverage
            && $datedParameters['type'] === [2 => $xsdDate, 3 => $xsdDate],
        'Both inclusive date bounds must be sent as typed ARCHE conditions alongside text and record type.',
    );

    $dateOnly = $request(
        '/search',
        200,
        'POST',
        '{"date_to":"-0200","date_type":"original","kind":"Resource"}',
    );
    $dateOnlyRequest = end($history)['request'];
    parse_str((string) $dateOnlyRequest->getBody(), $dateOnlyParameters);
    checkDiscovery(
        $dateOnly['expression'] === '' && $dateOnly['searched_properties'] === []
            && $dateOnly['date_filter'] === ['type' => 'original', 'from' => null, 'to' => '-0200-12-31']
            && $dateOnlyParameters['operator'] === ['=', '<=']
            && $dateOnlyParameters['value'][1] === '-0200-12-31'
            && $dateOnlyParameters['property'][1] === [$schema . 'hasCreatedStartDateOriginal', $schema . 'hasCreatedEndDateOriginal']
            && $dateOnlyParameters['type'] === [1 => $xsdDate],
        'A one-sided BCE date filter must work without a text query.',
    );

    echo "Discovery API checks passed.\n";
} finally {
    if (isset($db) && $db->inTransaction()) {
        $db->rollBack();
    }
    $kernel->shutdown();
    (new Filesystem())->remove($directory);
}
