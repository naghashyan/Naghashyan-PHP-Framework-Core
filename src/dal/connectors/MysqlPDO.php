<?php
/**
 * MysqlPDO class
 * Creates and reuses PDO connections to MySQL.
 *
 * @author Naghashyan Solutions
 * @site http://naghashyan.com
 * @mail info@naghashyan.com
 * @year 2009-2026
 * @package ngs.dal.connectors
 * @version 4.2.1
 *
 * @copyright Naghashyan Solutions LLC
 * This file is part of the NGS package. See LICENSE for license information.
 *
 *
 */

namespace ngs\dal\connectors;

use ngs\exceptions\DebugException;
use PDO;
use PDOException;
use PDOStatement;

class MysqlPDO extends PDO
{

    /**
     * Singleton instance of class
     */
    private static array $instances = [];

    /**
     * Tries to connect to a MySQL Server
     * @param string $host
     * @param string $user
     * @param string $password
     * @param string $database
     * @param string $chars
     * @param int|null $port
     */
    public function __construct(string $host, string $user, string $password, string $database, string $chars = 'utf8', ?int $port = null)
    {
        if ($port !== null && ($port < 1 || $port > 65535)) {
            throw new \InvalidArgumentException('MySQL port must be between 1 and 65535.');
        }
        $dsn = 'mysql:dbname=' . $database . ';host=' . $host . ';charset=' . $chars;
        if ($port !== null) {
            $dsn .= ';port=' . $port;
        }
        parent::__construct($dsn, $user, $password);
        $this->setAttribute(PDO::ATTR_EMULATE_PREPARES, false);
        $this->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->setAttribute(PDO::ATTR_STATEMENT_CLASS, [MysqlDBStatement::class]);

    }

    /**
     * Returns an singleton instance of class.
     *
     * @param string $host
     * @param string $user
     * @param string $password
     * @param string $database
     * @param string $chars
     * @param int|null $port
     * @return MysqlPDO
     */
    public static function getInstance(string $host, string $user, string $password, string $database, string $chars = 'utf8', ?int $port = null): MysqlPDO
    {
        $key = hash('sha256', serialize([$host, $user, $password, $database, $chars, $port]));
        if (!isset(self::$instances[$key])) {
            self::$instances[$key] = new MysqlPDO($host, $user, $password, $database, $chars, $port);
        }
        return self::$instances[$key];
    }

    /**
     * @param string $query
     * @param array $options
     * @return PDOStatement|false
     * @throws DebugException
     */
    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        try {
            return parent::prepare($query, $options);
        } catch (PDOException $ex) {
            throw new DebugException($ex->getMessage(), $ex->getCode());
        }
    }


}
