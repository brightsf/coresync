<?php

declare(strict_types=1);

namespace Okay\Modules\Format\CoreSync\Core\Apply;

use Aura\Sql\ExtendedPdo;
use Okay\Core\Config;
use Okay\Core\ServiceLocator;
use Okay\Core\Database;
use Okay\Core\QueryFactory;
use Okay\Modules\Format\CoreSync\Core\Exceptions\CoreSyncException;

class CategoryFeatureSettingsStore
{
    public const TABLE = '__format__coresync_category_feature_settings';
    private $db;
    private $queries;
    private $pdo;
    private $config;

    public function __construct(Database $db, QueryFactory $queries, ?ExtendedPdo $pdo = null, ?Config $config = null)
    {
        $this->db = $db;
        $this->queries = $queries;
        $this->pdo = $pdo;
        $this->config = $config;
    }

    public function generation(string $scope): ?array
    {
        $this->query('SELECT snapshot_version, projection FROM ' . self::TABLE . ' WHERE scope_key = :scope',
            ['scope' => $scope]);
        $row = $this->db->result();
        if (!$row) {
            return null;
        }

        return [
            'version' => (int) $row->snapshot_version,
            'categories' => json_decode($row->projection, true, 512, JSON_THROW_ON_ERROR),
        ];
    }

    public function publish(string $scope, int $version, array $categories): void
    {
        $expected = ['version' => $version, 'categories' => $categories];
        if ($this->generation($scope) === $expected) {
            return;
        }

        // A single row is the entire scope. Readers can never observe half of a generation.
        // When racing an older writer, the stored version wins atomically.
        $this->query(
            'INSERT INTO ' . self::TABLE . ' (scope_key, snapshot_version, projection)'
            . ' VALUES (:scope, :version, :projection) ON DUPLICATE KEY UPDATE'
            . ' projection = IF(snapshot_version < VALUES(snapshot_version), VALUES(projection), projection),'
            . ' snapshot_version = GREATEST(snapshot_version, VALUES(snapshot_version))',
            ['scope' => $scope, 'version' => $version, 'projection' => json_encode($categories, JSON_THROW_ON_ERROR)]
        );
        if ($this->generation($scope) !== $expected) {
            throw new CoreSyncException('Category feature settings generation changed or did not persist');
        }
    }

    /** The SeoFilter API joins this same PDO transaction instead of committing its rows. */
    public function transaction(callable $apply): void
    {
        $services = ServiceLocator::getInstance();
        $pdo = $this->pdo ?? $services->getService(ExtendedPdo::class);
        $config = $this->config ?? $services->getService(Config::class);
        $tables = array_map(static function (string $suffix) use ($config): string {
            return (string)$config->get('db_prefix') . $suffix;
        }, ['format__coresync_category_feature_settings', 'format__coresync_map',
            'format__seo_pages', 'lang_format__seo_pages', 'format__seo_pages_features',
            'format__seo_page_redirects', 'format__seo_meta', 'lang_format__seo_meta', 'format__seo_meta_categories']);
        $this->query('SELECT TABLE_NAME, ENGINE FROM information_schema.TABLES'
            . ' WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN (:tables)', ['tables' => $tables]);
        $rows = $this->db->results();
        if (count($rows) !== count($tables)) {
            throw new CoreSyncException('Deferred filter SEO requires all transactional tables');
        }
        foreach ($rows as $row) {
            if (strtolower((string)$row->ENGINE) !== 'innodb') {
                throw new CoreSyncException('Deferred filter SEO requires InnoDB tables');
            }
        }
        if ($pdo->inTransaction() || !$pdo->beginTransaction()) {
            throw new CoreSyncException('Deferred filter SEO cannot start an exclusive transaction');
        }
        try {
            $apply();
            if (!$pdo->commit()) { throw new CoreSyncException('Deferred filter SEO commit failed'); }
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) { $pdo->rollBack(); }
            throw $e;
        }
    }

    private function query(string $statement, array $values): void
    {
        $query = $this->queries->newSqlQuery();
        $query->setStatement($statement);
        $query->bindValues($values);
        if ($this->db->query($query) === false) {
            throw new CoreSyncException('Category feature settings database operation failed');
        }
    }
}
