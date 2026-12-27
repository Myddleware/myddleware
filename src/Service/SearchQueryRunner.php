<?php
/*********************************************************************************
 * This file is part of Myddleware.

 * @package Myddleware
 * @copyright Copyright (C) 2013 - 2015  Stéphane Faure - CRMconsult EURL
 * @copyright Copyright (C) 2015 - 2016  Stéphane Faure - Myddleware ltd - contact@myddleware.com
 * @link http://www.myddleware.com

 This file is part of Myddleware.

 Myddleware is free software: you can redistribute it and/or modify
 it under the terms of the GNU General Public License as published by
 the Free Software Foundation, either version 3 of the License, or
 (at your option) any later version.

 Myddleware is distributed in the hope that it will be useful,
 but WITHOUT ANY WARRANTY; without even the implied warranty of
 MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 GNU General Public License for more details.

 You should have received a copy of the GNU General Public License
 along with Myddleware.  If not, see <http://www.gnu.org/licenses/>.
*********************************************************************************/

namespace App\Service;

use App\Repository\ConfigRepository;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;

/**
 * Runs the SELECT queries of a search and lets the database stop them when the time allowed
 * (config search_timeout, in seconds, 0 = no limit) is over.
 * The time is shared by all the queries run since the last call to start().
 */
class SearchQueryRunner
{
    // Error codes returned when the maximum execution time is reached
    private const ERROR_MYSQL_TIMEOUT = 3024;
    private const ERROR_MARIADB_TIMEOUT = 1969;

    private ?int $timeout = null;
    private float $startTime = 0;
    private ?bool $isMariaDb = null;

    public function __construct(
        private Connection $connection,
        private ConfigRepository $configRepository
    ) {
    }

    // Start (or restart) the time allowed to the search
    public function start(): void
    {
        $this->timeout = $this->configRepository->getSearchTimeout();
        $this->startTime = microtime(true);
    }

    /**
     * @param string $query  a query starting with SELECT
     * @param array  $params named parameters, without the colon
     *
     * @throws SearchTimeoutException
     */
    public function fetchAllAssociative(string $query, array $params = []): array
    {
        if (null === $this->timeout) {
            $this->start();
        }

        try {
            return $this->connection->executeQuery($this->addTimeLimit(ltrim($query)), $params)->fetchAllAssociative();
        } catch (DriverException $e) {
            if ($this->isTimeout($e)) {
                throw new SearchTimeoutException('The search has been stopped after '.$this->timeout.' seconds.', 0, $e);
            }
            throw $e;
        }
    }

    private function addTimeLimit(string $query): string
    {
        if ($this->timeout <= 0) {
            return $query;
        }

        $remainingMs = (int) (($this->timeout - (microtime(true) - $this->startTime)) * 1000);
        // 0 means no limit for the database
        if ($remainingMs < 1) {
            throw new SearchTimeoutException('The search has been stopped after '.$this->timeout.' seconds.');
        }

        // The limit is set in the query itself, so the other queries of the session are not impacted
        if ($this->isMariaDb()) {
            return sprintf('SET STATEMENT max_statement_time=%.3F FOR %s', $remainingMs / 1000, $query);
        }

        return preg_replace('/^SELECT\b/i', 'SELECT /*+ MAX_EXECUTION_TIME('.$remainingMs.') */', $query, 1);
    }

    private function isMariaDb(): bool
    {
        // The Doctrine platform can't be used because server_version is fixed in the configuration
        return $this->isMariaDb ??= false !== stripos((string) $this->connection->fetchOne('SELECT VERSION()'), 'mariadb');
    }

    private function isTimeout(DriverException $e): bool
    {
        // The error code can be different when the query is stopped during a sort, but the message is still specific
        return in_array($e->getCode(), [self::ERROR_MYSQL_TIMEOUT, self::ERROR_MARIADB_TIMEOUT], true)
            || false !== stripos($e->getMessage(), 'maximum statement execution time exceeded')
            || false !== stripos($e->getMessage(), 'max_statement_time exceeded');
    }
}
