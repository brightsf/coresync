<?php

declare(strict_types=1);

namespace Okay\Modules\Format\CoreSync\Core\Apply;

use Okay\Core\Database;
use Okay\Core\QueryFactory;
use Okay\Modules\Format\CoreSync\Core\Exceptions\CoreSyncException;

class CategoryFeatureSettingsStore
{
    public const TABLE = '__format__coresync_category_feature_settings';
    private $db;
    private $queries;

    public function __construct(Database $db, QueryFactory $queries)
    {
        $this->db = $db;
        $this->queries = $queries;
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
