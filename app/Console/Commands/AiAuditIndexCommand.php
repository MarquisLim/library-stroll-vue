<?php

namespace App\Console\Commands;

use App\Services\AiService\IndexInventory;
use Illuminate\Console\Command;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use UnexpectedValueException;

class AiAuditIndexCommand extends Command
{
    protected $signature = 'ai:audit-index {--from=sql : sql or qdrant}
        {--limit=10 : Up to 25 SQL rows or 100 points}
        {--cursor= : Pass next_cursor from the previous page of the same source}';

    protected $description = 'Read one page of SQL or Qdrant index identities without changing either store';

    public function handle(IndexInventory $inventory): int
    {
        $source = $this->option('from');
        $cursor = $this->option('cursor');
        $sql = $source === 'sql';
        $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1, 'max_range' => $sql ? 25 : 100],
        ]);
        if (! in_array($source, ['sql', 'qdrant'], true) || ! $limit
            || ($cursor !== null && ($sql ? ! filter_var($cursor, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
                : ! IndexInventory::validPointId($cursor)))) {
            $this->error('Invalid source, limit or cursor. See ai:audit-index --help.');

            return self::INVALID;
        }
        if (! config('ai.enabled') || blank(config('ai.api_key'))) {
            $this->error('Enable AI and configure a service key before auditing.');

            return self::FAILURE;
        }
        try {
            $page = $sql ? $inventory->fromSql($limit, $cursor) : $inventory->fromQdrant($limit, $cursor);
        } catch (ConnectionException|RequestException|UnexpectedValueException) {
            $this->error('Inventory incomplete. Check the service, key and collection, then retry the same cursor.');

            return self::FAILURE;
        }

        $this->line(json_encode([
            'source' => $source, 'read_only' => true, 'count' => count($page['rows']),
            'states' => (object) array_count_values(array_column($page['rows'], 'state')), ...$page,
        ], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));

        return self::SUCCESS;
    }
}
