<?php

namespace Tests\Modules\Format\CoreSync\Support;

use Okay\Core\Database;
use Aura\SqlQuery\QueryInterface;

/**
 * Database stand-in for the real host container: no connection, answers by the statement text.
 * Every query is recorded, rows are canned per case with rowsWhen(). Anything unmatched is empty.
 */
final class FakeHostDatabase extends Database
{
    public $statements = [];
    private $rules = [];
    private $rows = [];

    public function __construct()
    {
        // No connection, no parent constructor. Okay 4.5.x scans design/<theme>/html while it creates
        // Design, so the host's first theme is the default `theme` setting (later rules take precedence).
        $themes = glob(HostContainer::hostRoot() . '/design/*/html', GLOB_ONLYDIR) ?: [];
        $theme = $themes === [] ? '' : basename(dirname($themes[0]));
        $this->rowsWhen('/`__settings`/', [(object) ['param' => 'theme', 'value' => $theme]]);
    }

    public function __destruct()
    {
    }

    /** @param callable|array $rows rows (objects) or fn(string $statement): array */
    public function rowsWhen(string $pattern, $rows): void
    {
        // Later rules take precedence over earlier ones.
        $this->rules = [$pattern => $rows] + $this->rules;
    }

    public function query(QueryInterface $query, $debug = false)
    {
        $statement = (string) $query->getStatement();
        $this->statements[] = $statement;
        $this->rows = [];
        foreach ($this->rules as $pattern => $rows) {
            if (preg_match($pattern, $statement)) {
                $this->rows = is_callable($rows) ? $rows($statement) : $rows;
                break;
            }
        }

        return true;
    }

    public function results($field = null, $mapped = null)
    {
        $out = [];
        foreach ($this->rows as $row) {
            $value = $field !== null && $field !== '' ? $row->$field : $row;
            if ($mapped !== null && $mapped !== '') {
                $out[$row->$mapped] = $value;
            } else {
                $out[] = $value;
            }
        }

        return $out;
    }

    public function result($field = null)
    {
        $row = $this->rows[0] ?? null;
        if ($row !== null && $field) {
            return $row->$field ?? null;
        }

        return $row;
    }

    public function escape($str)
    {
        return "'" . addslashes((string) $str) . "'";
    }

    public function insertId()
    {
        return 0;
    }
}
