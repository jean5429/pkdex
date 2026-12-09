<?php

declare(strict_types=1);

final class Database
{
    private PDO $pdo;

    /**
     * @param array{host:string,port:int,name:string,user:string,password:string,charset:string,driver?:string,sqlite_path?:string} $dbConfig
     */
    public function __construct(array $dbConfig)
    {
        $driver = strtolower((string) ($dbConfig['driver'] ?? (getenv('DB_DRIVER') ?: 'mysql')));
        $options = [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ];

        if ($driver === 'sqlite') {
            $sqlitePath = (string) ($dbConfig['sqlite_path'] ?? (getenv('DB_SQLITE_PATH') ?: ':memory:'));
            $this->pdo = new PDO('sqlite:' . $sqlitePath, null, null, $options);
            $this->pdo->exec('PRAGMA foreign_keys = ON');
            return;
        }

        $dsn = sprintf(
            'mysql:host=%s;port=%d;dbname=%s;charset=%s',
            $dbConfig['host'],
            $dbConfig['port'],
            $dbConfig['name'],
            $dbConfig['charset']
        );

        $this->pdo = new PDO($dsn, $dbConfig['user'], $dbConfig['password'], $options);
    }

    public function pdo(): PDO
    {
        return $this->pdo;
    }
}
